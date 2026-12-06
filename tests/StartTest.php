<?php

/*
 * How swerve starts: with ext-phasync and ext-swerve loaded it runs; without them it installs them
 * into the project through charm/composer-pie (vendor/bin/pie) and starts over through
 * vendor/bin/php, or says what to install. The project's vendor/bin is replaced here by a
 * directory of stubs that record what they were asked to do.
 */

/** Run bin/swerve.php on a PHP without the extensions: [exit code, stderr, stub directory]. */
function swerve_bare(array $env, array $argv = ['--http=127.0.0.1:1', 'x.php'], array $php = []): array
{
    $cwd = temp_path(true);
    touch("$cwd/x.php"); // the command line is checked before the extensions: the app must exist
    $proc = proc_open([PHP_BINARY, ...$php, '-n', ...php_own_ext_flags(), __DIR__ . '/../bin/swerve.php', ...$argv], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $cwd, $env + getenv());
    $out  = stream_get_contents($pipes[1]);
    $err  = stream_get_contents($pipes[2]);

    return [proc_close($proc), $err . $out];
}

/** A vendor/bin of stubs: `pie` logs its arguments, `php` answers the probe with $probe and logs anything else. */
function stub_bin(string $probe = ''): string
{
    $dir = temp_path(true);
    file_put_contents("$dir/pie", "#!/bin/sh\necho \"pie \$*\" >> \"$dir/log\"\n");
    file_put_contents("$dir/php", "#!/bin/sh\nif [ \"\$1\" = -r ]; then printf '%s' '$probe'; exit 0; fi\necho \"php \$*\" >> \"$dir/log\"\n");
    chmod("$dir/pie", 0755);
    chmod("$dir/php", 0755);

    return $dir;
}

test('without the extensions and without a project bin directory, swerve names what to install and exits 1', function () {
    [$code, $out] = swerve_bare(['COMPOSER_RUNTIME_BIN_DIR' => '/nonexistent']);

    expect($code)->toBe(1)
        ->and($out)->toContain('phasync and swerve extensions')->toContain('vendor/bin/pie install phasync/ext-swerve');
});

test('without the extensions, swerve installs them with vendor/bin/pie and starts over through vendor/bin/php with its flags and arguments', function () {
    $bin = stub_bin();
    [$code, $out] = swerve_bare(['COMPOSER_RUNTIME_BIN_DIR' => $bin], ['--http=127.0.0.1:1', 'x.php'], ['-d', 'memory_limit=77M']);
    $log = file($bin . '/log', FILE_IGNORE_NEW_LINES);

    expect($log[0])->toBe('pie install phasync/ext-phasync')
        ->and($log[1])->toBe('pie install phasync/ext-swerve')
        ->and($log[2])->toBe('php -d memory_limit=77M ' . __DIR__ . '/../bin/swerve.php' . ' --http=127.0.0.1:1 x.php')
        ->and($out)->toContain('running `vendor/bin/pie install phasync/ext-phasync`');
})->skip(!is_readable('/proc/self/cmdline'));

test('an extension the project already has is not installed again', function () {
    $bin = stub_bin('2.1.0|0.1.0');
    swerve_bare(['COMPOSER_RUNTIME_BIN_DIR' => $bin]);
    $log = file($bin . '/log', FILE_IGNORE_NEW_LINES);

    expect($log)->toHaveCount(1)->and($log[0])->toStartWith('php ');
});

test('a swerve already started over that still lacks the extensions says so and exits 1, instead of starting over forever (#94)', function () {
    $bin = stub_bin();
    [$code, $out] = swerve_bare(['COMPOSER_RUNTIME_BIN_DIR' => $bin, 'SWERVE_STARTED_OVER' => '1']);

    expect($code)->toBe(1)
        ->and($out)->toContain('the project\'s PHP still lacks')
        ->and(is_file("$bin/log"))->toBeFalse();
});

test('a failing install makes swerve exit 1 without starting over', function () {
    $bin = stub_bin();
    file_put_contents("$bin/pie", "#!/bin/sh\nexit 3\n");
    [$code, $out] = swerve_bare(['COMPOSER_RUNTIME_BIN_DIR' => $bin]);

    expect($code)->toBe(1)->and($out)->toContain('installing ext-phasync failed')->and(is_file("$bin/log"))->toBeFalse();
});

test('swerve starts with both extensions loaded', function () {
    [$process, $addr] = native_start('realtime.php', [], 1);

    expect(probe($addr, '/ext'))->toBe('1');
    native_stop($process);
});
