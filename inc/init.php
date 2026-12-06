<?php

/*
 * `swerve init`: a minimal working project in the current directory (a Composer project that
 * requires phasync/swerve): swerve.php, public/index.php, a Dockerfile that builds an image with
 * the extensions already installed, .dockerignore and a README. A file that exists is kept as it
 * is, never overwritten.
 *
 * In an existing Laravel, Symfony or Slim project (by its composer.json's require), swerve.php is
 * instead the one in examples/frameworks/ that keeps the framework booted in each worker, with that
 * directory's other files (Slim's app.php and public/index.php), the Dockerfile and .dockerignore.
 */

return static function (string $dir): int {
    if (!\is_file("$dir/composer.json")) {
        \fwrite(\STDERR, "swerve init: no composer.json in $dir. Run it in your project's root, after `composer require phasync/swerve`.\n");

        return 1;
    }
    // The image's PHP: the one running this, within what Swerve supports
    $php = \max('8.3', \min('8.6', \PHP_MAJOR_VERSION . '.' . \PHP_MINOR_VERSION));
    $apcu = '8.6' === $php
        ? "# APCu (optional: Swerve::cache(), publish/subscribe) has no release that builds on PHP 8.6 yet;\n# see Swerve's docs/getting-started.md for building it from its master branch.\n"
        : "# APCu (optional: Swerve::cache(), publish/subscribe). The php:8.6 images have no pecl: changing\n# FROM to 8.6 by hand, drop this line (see Swerve's docs/getting-started.md)\nRUN pecl install apcu && docker-php-ext-enable apcu\n";

    // An existing framework project: the swerve.php of examples/frameworks/<name>, the same files
    // docs/applications.md shows and frameworks.yml serves a page with
    $require   = (\json_decode((string) \file_get_contents("$dir/composer.json"), true) ?: [])['require'] ?? [];
    $framework = null;
    foreach (['laravel/framework' => 'Laravel', 'symfony/framework-bundle' => 'Symfony', 'slim/slim' => 'Slim'] as $package => $name) {
        if (isset($require[$package])) {
            $framework = [$name, $package];
            break;
        }
    }

    $files = [
        'swerve.php' => <<<'PHP'
            <?php // swerve.php: each Swerve worker runs this, and runs it again after each request

            use Swerve\Swerve;

            // The files in public/ as they are; every other request runs public/index.php as a fresh
            // script, as under PHP-FPM. To keep an application loaded between requests instead, see
            // https://github.com/phasync/swerve/blob/main/docs/getting-started.md
            phasync::await(Swerve::accept('public/', 'public/index.php'));

            PHP,
        'public/index.php' => <<<'PHP'
            <?php

            header('Content-Type: text/plain');
            echo 'Hello, ', $_GET['name'] ?? 'World', "!\n";

            PHP,
        'Dockerfile' => <<<DOCKER
            FROM php:$php-cli

            # Swerve needs pcntl and sockets (posix is built in); unzip lets Composer and PIE unpack archives
            RUN apt-get update && apt-get install -y --no-install-recommends unzip \\
                && rm -rf /var/lib/apt/lists/* \\
                && docker-php-ext-install pcntl sockets
            $apcu
            COPY --from=composer:2 /usr/bin/composer /usr/bin/composer
            WORKDIR /app

            COPY composer.json composer.lock ./
            RUN composer install --no-dev --no-interaction --no-progress --no-autoloader
            # The extensions into the image, so a container does not download them as it starts
            RUN vendor/bin/pie install phasync/ext-phasync && vendor/bin/pie install phasync/ext-swerve
            # Behind a busy IP address GitHub can refuse the downloads ("Could not authenticate against
            # github.com"). With BuildKit (docker buildx), replace the RUN line above with these, and build
            # with `docker build --secret id=github_token,env=GITHUB_TOKEN .`: the token stays out of the image.
            # RUN --mount=type=secret,id=github_token \\
            #     if [ -s /run/secrets/github_token ]; then \\
            #         export COMPOSER_AUTH="{\\"github-oauth\\":{\\"github.com\\":\\"\$(cat /run/secrets/github_token)\\"}}"; \\
            #     fi \\
            #     && vendor/bin/pie install phasync/ext-phasync && vendor/bin/pie install phasync/ext-swerve

            COPY . .
            RUN composer dump-autoload --no-dev --optimize

            EXPOSE 8080
            CMD ["vendor/bin/swerve", "--http=0.0.0.0:8080"]

            DOCKER,
        '.dockerignore' => <<<'TXT'
            vendor/
            .git/

            TXT,
        'README.md' => <<<'MD'
            # A Swerve application

            ```bash
            vendor/bin/swerve --watch --workers=2   # http://127.0.0.1:8080, reloads when a PHP file changes
            ```

            Without `--workers`, Swerve starts one worker per CPU it may use.

            `swerve.php` is what each worker runs; `public/` holds the files served as they are, and
            `public/index.php` answers every other request.

            In Docker, with the extensions installed as the image builds:

            ```bash
            docker build -t my-app .
            docker run --rm -p 8080:8080 my-app
            ```

            The Dockerfile builds with either builder, the legacy one or BuildKit. If the build says "Could
            not authenticate against github.com" (GitHub's limit for anonymous downloads, 60 an hour per IP
            address), give it a GitHub token (any token, no scopes needed) as a build secret, which is not
            stored in the image. That needs BuildKit (`docker buildx`, the default builder since Docker 23):
            in the Dockerfile, replace the `RUN vendor/bin/pie install ...` line with the commented
            `RUN --mount=type=secret,...` lines below it, then:

            ```bash
            GITHUB_TOKEN=<token> docker build --secret id=github_token,env=GITHUB_TOKEN -t my-app .
            ```

            Swerve's documentation: https://phasync.github.io/swerve/

            MD,
    ];

    if (null !== $framework) {
        [$name, $package] = $framework;
        $example = \dirname(__DIR__) . '/examples/frameworks/' . \strtolower($name);
        echo "Detected $name ($package in composer.json): swerve.php keeps it booted in each worker (examples/frameworks/" . \strtolower($name) . ").\n";
        $files = \array_intersect_key($files, ['Dockerfile' => 1, '.dockerignore' => 1]);
        $it    = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($example, \FilesystemIterator::SKIP_DOTS));
        foreach ($it as $file) {
            $files[\substr($file->getPathname(), \strlen($example) + 1)] = (string) \file_get_contents($file->getPathname());
        }
        \ksort($files);
    }

    $kept = [];
    foreach ($files as $name => $content) {
        $path = "$dir/$name";
        if (\file_exists($path)) {
            $kept[] = $name;

            continue;
        }
        \is_dir(\dirname($path)) || \mkdir(\dirname($path), 0o777, true);
        \file_put_contents($path, $content);
        echo "  wrote $name\n";
    }
    foreach ($kept as $name) {
        echo "  kept  $name (it exists)\n";
    }
    if ('Slim' === ($framework[0] ?? null) && !\in_array('app.php', $kept, true)) {
        echo "app.php is an example: make it return your Slim application\n";
    }
    if ('Laravel' === ($framework[0] ?? null) && !isset($require['laravel/octane'])) {
        // last, where it is seen: without it swerve.php stops at start, also in the Docker image
        echo "Next: composer require laravel/octane (swerve.php uses its reset listeners; its servers and octane:install are not needed),\n";
        echo "then vendor/bin/swerve --workers=2 and open http://127.0.0.1:8080\n";
    } else {
        echo "Next: vendor/bin/swerve --workers=2, then open http://127.0.0.1:8080\n";
    }

    return 0;
};
