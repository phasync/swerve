<?php

/*
 * `swerve init`: a minimal working project in the current directory (a Composer project that
 * requires phasync/swerve): swerve.php, public/index.php, a Dockerfile that builds an image with
 * the extensions already installed, .dockerignore and a README. A file that exists is kept as it
 * is, never overwritten.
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
        : "RUN pecl install apcu && docker-php-ext-enable apcu\n";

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
            vendor/bin/swerve --watch          # http://127.0.0.1:8080, reloads when a PHP file changes
            ```

            `swerve.php` is what each worker runs; `public/` holds the files served as they are, and
            `public/index.php` answers every other request.

            In Docker, with the extensions installed as the image builds:

            ```bash
            docker build -t my-app .
            docker run --rm -p 8080:8080 my-app
            ```

            Swerve's documentation: https://phasync.github.io/swerve/

            MD,
    ];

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
    echo "Next: vendor/bin/swerve, then open http://127.0.0.1:8080\n";

    return 0;
};
