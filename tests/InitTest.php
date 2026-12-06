<?php

// `swerve init`: a minimal working project, written into the current directory, never over a file.

function swerve_init(string $dir): array
{
    $process = proc_open([PHP_BINARY, __DIR__ . '/../bin/swerve.php', 'init'], [1 => ['pipe', 'w'], 2 => ['redirect', 1]], $pipes, $dir);
    $output  = stream_get_contents($pipes[1]);
    fclose($pipes[1]);

    return [proc_close($process), $output];
}

it('writes swerve.php, public/index.php, a Dockerfile, .dockerignore and a README into a Composer project', function () {
    $dir = temp_path(true);
    file_put_contents("$dir/composer.json", '{}');
    [$code, $output] = swerve_init($dir);
    expect($code)->toBe(0, $output);
    foreach (['swerve.php', 'public/index.php', 'Dockerfile', '.dockerignore', 'README.md'] as $file) {
        expect("$dir/$file")->toBeFile();
    }
    expect(file_get_contents("$dir/Dockerfile"))->toContain('FROM php:' . max('8.3', min('8.6', PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION)) . '-cli')
        ->toContain('docker-php-ext-install pcntl sockets')
        ->toContain('vendor/bin/pie install phasync/ext-phasync && vendor/bin/pie install phasync/ext-swerve')
        // the legacy builder refuses RUN --mount: the BuildKit variant with a token is there, commented
        ->not->toMatch('/^RUN --mount/m')->toContain('# RUN --mount=type=secret,id=github_token')
        ->not->toContain('# syntax=');
    expect(file_get_contents("$dir/README.md"))->toContain('--secret id=github_token,env=GITHUB_TOKEN')->toContain('--workers=2')
        ->toContain('either builder');
    exec(escapeshellarg(PHP_BINARY) . ' -l ' . escapeshellarg("$dir/swerve.php") . ' && ' . escapeshellarg(PHP_BINARY) . ' -l ' . escapeshellarg("$dir/public/index.php"), $out, $lint);
    expect($lint)->toBe(0);
});

it('never overwrites a file, and refuses a directory without composer.json', function () {
    $dir = temp_path(true);
    file_put_contents("$dir/composer.json", '{}');
    file_put_contents("$dir/README.md", "mine\n");
    [$code, $output] = swerve_init($dir);
    expect($code)->toBe(0)
        ->and(file_get_contents("$dir/README.md"))->toBe("mine\n")
        ->and($output)->toContain('kept  README.md (it exists)');

    $empty = temp_path(true);
    [$code, $output] = swerve_init($empty);
    expect($code)->toBe(1)
        ->and($output)->toContain('no composer.json')
        ->and(glob("$empty/*"))->toBe([]);
});

it('writes a project that serves', function () {
    $dir = temp_path(true);
    file_put_contents("$dir/composer.json", '{}');
    swerve_init($dir);
    $addr    = free_address();
    $log     = temp_path();
    $process = proc_open(
        ['setsid', PHP_BINARY, ...ext_flags(), __DIR__ . '/../bin/swerve.php', "--http=$addr", '--workers=1', "--log=$log", "$dir/swerve.php"],
        [1 => ['file', '/dev/null', 'w'], 2 => ['file', $log, 'a']],
        $pipes,
        $dir,
    );
    track_group($process);
    $deadline = microtime(true) + 10;
    while (null === ($body = probe($addr, '/?name=init')) && microtime(true) < $deadline && proc_get_status($process)['running']) {
        usleep(20000);
    }
    expect($body)->toBe("Hello, init!\n", (string) file_get_contents($log));
});

// Builds the image (from the released packages on Packagist, composer-pie's main, and the official PHP
// image) with whichever builder docker has (the legacy one included) and serves from it: network and minutes, so only with SWERVE_DOCKER_TEST=1
it('writes a Dockerfile whose image serves with the extensions installed as it was built', function () {
    $dir = temp_path(true);
    file_put_contents("$dir/composer.json", '{"name": "test/app"}');
    // composer-pie main: its public-URL fallback (0.1.2) is what a build without a token relies on behind GitHub's limit
    exec('cd ' . escapeshellarg($dir) . ' && composer require -q --no-interaction --ignore-platform-reqs phasync/swerve charm/composer-pie:dev-main 2>&1', $out, $code);
    expect($code)->toBe(0, implode("\n", $out));
    swerve_init($dir);
    $tag = 'swerve-init-test-' . getmypid();
    exec('docker build -q -t ' . $tag . ' ' . escapeshellarg($dir) . ' 2>&1', $out, $code);
    expect($code)->toBe(0, implode("\n", $out));
    $port = (int) explode(':', free_address())[1];
    $id   = trim((string) shell_exec("docker run -d --rm -p 127.0.0.1:$port:8080 $tag"));
    try {
        $deadline = microtime(true) + 30;
        while (null === ($body = probe("127.0.0.1:$port", '/')) && microtime(true) < $deadline) {
            usleep(200000);
        }
        $logs = (string) shell_exec("docker logs $id 2>&1");
        expect($body)->toBe("Hello, World!\n", $logs)
            ->and($logs)->not->toContain('pie install'); // nothing downloaded as the container started
    } finally {
        exec("docker stop -t 2 $id 2>&1; docker rmi -f $tag 2>&1");
    }
})->skip(!getenv('SWERVE_DOCKER_TEST'), 'builds a Docker image from the network: set SWERVE_DOCKER_TEST=1');

it('writes the Dockerfile docs/production.md shows: the same instructions, the PHP version and APCu aside', function () {
    // Regression (blind test 4A): the deploy page's Dockerfile had no unzip, no composer install and did not build
    $dir = temp_path(true);
    file_put_contents("$dir/composer.json", '{}');
    swerve_init($dir);
    preg_match('/^```dockerfile\n(.*?)^```/ms', (string) file_get_contents(__DIR__ . '/../docs/production.md'), $doc);
    $steps = fn (string $dockerfile) => array_values(array_filter(
        array_map('trim', explode("\n", $dockerfile)),
        fn ($l) => '' !== $l && !str_starts_with($l, '#') && !str_starts_with($l, 'FROM ') && !str_contains($l, 'apcu'),
    ));
    expect($steps($doc[1]))->toBe($steps((string) file_get_contents("$dir/Dockerfile")));
});

it('writes the swerve.php of examples/frameworks/ in a Laravel, Symfony or Slim project, and says which it detected', function (string $package, string $name, array $files, string $hint) {
    $dir = temp_path(true);
    file_put_contents("$dir/composer.json", json_encode(['require' => ['php' => '^8.3', $package => '*']]));
    [$code, $output] = swerve_init($dir);
    $example = __DIR__ . '/../examples/frameworks/' . strtolower($name);
    expect($code)->toBe(0, $output)
        ->and($output)->toContain("Detected $name ($package in composer.json)")->toContain($hint);
    foreach ($files as $file) {
        expect(file_get_contents("$dir/$file"))->toBe(file_get_contents("$example/$file"));
    }
    // the framework's own README and front controller are not ours to add; the Dockerfile still is
    expect("$dir/Dockerfile")->toBeFile()->and("$dir/.dockerignore")->toBeFile()->and("$dir/README.md")->not->toBeFile();
    if ('Slim' !== $name) {
        expect("$dir/public/index.php")->not->toBeFile();
    }
})->with([
    'Laravel' => ['laravel/framework', 'Laravel', ['swerve.php'], 'composer require laravel/octane'],
    'Symfony' => ['symfony/framework-bundle', 'Symfony', ['swerve.php'], 'Next: vendor/bin/swerve'],
    'Slim'    => ['slim/slim', 'Slim', ['swerve.php', 'app.php', 'public/index.php'], 'app.php is an example'],
]);

it('ends with requiring laravel/octane when a Laravel project lacks it, and its swerve.php says so in one line', function () {
    $dir = temp_path(true);
    file_put_contents("$dir/composer.json", json_encode(['require' => ['laravel/framework' => '*']]));
    [$code, $output] = swerve_init($dir);
    expect($code)->toBe(0, $output)
        ->and(trim($output))->toEndWith("Next: composer require laravel/octane (swerve.php uses its reset listeners; its servers and octane:install are not needed),\nthen vendor/bin/swerve --workers=2 and open http://127.0.0.1:8080");

    // without Octane the worker stops at start with the fix, not with a class-not-found trace
    $process = proc_open([PHP_BINARY, "$dir/swerve.php"], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $dir);
    $stdout  = stream_get_contents($pipes[1]);
    $stderr  = stream_get_contents($pipes[2]);
    expect(proc_close($process))->toBe(1)
        ->and($stdout)->toBe('')
        ->and($stderr)->toBe("swerve.php: Laravel needs laravel/octane for its reset listeners: composer require laravel/octane\n");
});

it('keeps a framework project\'s own files, and leaves a plain project as it was', function () {
    $dir = temp_path(true);
    file_put_contents("$dir/composer.json", json_encode(['require' => ['laravel/framework' => '*', 'laravel/octane' => '*']]));
    file_put_contents("$dir/swerve.php", "<?php // mine\n");
    [, $output] = swerve_init($dir);
    expect(file_get_contents("$dir/swerve.php"))->toBe("<?php // mine\n")
        ->and($output)->toContain('kept  swerve.php (it exists)')->not->toContain('laravel/octane:');

    $plain = temp_path(true);
    file_put_contents("$plain/composer.json", json_encode(['require' => ['phasync/swerve' => '*']]));
    [, $output] = swerve_init($plain);
    expect($output)->not->toContain('Detected')
        ->and(file_get_contents("$plain/swerve.php"))->toContain("Swerve::accept('public/', 'public/index.php')")
        ->and("$plain/README.md")->toBeFile();
});
