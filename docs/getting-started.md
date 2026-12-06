# Getting started

## Requirements

Linux, PHP 8.3 to 8.6, with the `pcntl`, `posix` and `sockets` extensions. `composer require
phasync/swerve` refuses to install without them. APCu is optional: the first run works without
it, and only `Swerve::cache()`, limits in the container and publish/subscribe need it (they say so
when it is missing). On macOS, run Swerve in Docker for now: it reads `/proc`.

With the current releases (Swerve 0.3.0 with ext-swerve 0.1.0), PHP 8.3 needs 8.3.36 or later:
on 8.3.0 to 8.3.35 a form POST ends the worker (`undefined symbol: sapi_read_post_data` in the log),
which ext-swerve 0.1.1 fixes. PHP 8.4, 8.5 and 8.6 work on any patch release. PHP 8.3.36, 8.4.27, 8.5.12 and later are recommended: before them,
PHP can leave state behind after a memory-exhaustion error, and a worker's next requests may then not
run their shutdown functions (from the next release, Swerve says so as it starts). On PHP 8.3.0-8.3.35 and 8.4.0-8.4.26,
PHP's own stat cache can also answer stale results right after a write; Swerve's stat cache answers
as PHP does, no better.

```bash
# Official Docker images php:8.3-cli, php:8.4-cli and php:8.5-cli (php:8.6-cli: see below); posix is built in. git and unzip:
# Composer and PIE need them to download and unpack packages
apt-get update && apt-get install -y git unzip
docker-php-ext-install pcntl sockets
pecl install apcu && docker-php-ext-enable apcu          # optional

# Official Docker image php:8.6-cli: no pecl, and APCu 5.1.28 does not build on PHP 8.6
# (krakjoe/apcu#634, release pending); its master branch does:
apt-get update && apt-get install -y git unzip
docker-php-ext-install pcntl sockets
docker-php-source extract \
  && git clone --depth 1 https://github.com/krakjoe/apcu /usr/src/php/ext/apcu \
  && docker-php-ext-install apcu                         # optional

# Debian, Ubuntu (pcntl, posix and sockets come with php-cli; use your PHP version)
apt install php8.3-cli php8.3-apcu
```

Swerve runs on two PHP extensions of its own, ext-phasync (the event loop) and ext-swerve (request
lifecycles), and installs them into the project the first time it starts, as prebuilt binaries
(through [charm/composer-pie](https://github.com/charm-php/composer-pie)), then runs on
`vendor/bin/php`: the same PHP, with the project's extensions loaded. composer-pie records them in
`composer.json` (`config.platform`, so Composer accepts packages that require them) and refreshes
`composer.lock`'s hash: commit both. To install them yourself,
`vendor/bin/pie install phasync/ext-phasync` and `vendor/bin/pie install phasync/ext-swerve`, or
system-wide with [PIE](https://github.com/php/pie): `pie install phasync/ext-phasync` and
`pie install phasync/ext-swerve`.

GitHub allows 60 anonymous API requests an hour per IP address, and the first start uses a few
to install the extensions. Behind a shared address (an office, CI, a cloud host), give Composer and
PIE a GitHub token first (any token, no scopes needed: https://github.com/settings/tokens):

```bash
composer config -g github-oauth.github.com <token>
# or, for one command: COMPOSER_AUTH='{"github-oauth":{"github.com":"<token>"}}' vendor/bin/swerve
```

## Install

```bash
composer require phasync/swerve
```

Then serve a directory as below, or write a `swerve.php` (below) and run `vendor/bin/swerve`.

From the next release, `vendor/bin/swerve init` writes a new project for you (0.3.0 doesn't have it yet:
it installs the extensions, then says "swerve: init not found" and prints its usage): it writes a project that runs: `swerve.php`, `public/index.php`, a `Dockerfile` (the
official PHP image, pcntl, sockets and APCu, and the extensions installed as the image builds),
`.dockerignore` and a `README.md`. A file that already exists is kept as it is. `vendor/bin/swerve`
then serves it on `http://127.0.0.1:8080`. In a Laravel, Symfony or Slim project it recognises the
framework from `composer.json`, says so, and writes the `swerve.php` of
[Running an existing application](applications.md#boot-once) instead of the plain one. Laravel's
needs `composer require laravel/octane` first (init ends with that line); without it `swerve.php`
stops at start and says so, also in the Docker image.

See [Production](production.md#ext-phasync-and-ext-swerve) for the extensions in a Docker build or CI.

## A directory, as php -S serves it

```bash
vendor/bin/swerve -S public
```

serves the files in `public/`, runs its PHP files, and sends every other request to
`public/index.php`, as `php -S localhost:8080 -t public` does. It listens on `http://127.0.0.1:8080`
(`--http=0.0.0.0:8080` to reach it from other machines) and starts one worker per CPU thread;
`--workers=2` is plenty to try it out. Each request runs as under
php-fpm: a fresh main script, its own superglobals, `header()` and `echo` for the response. A
WordPress site runs this way unchanged.

## A first swerve.php

For more than that, write a `swerve.php`. A worker runs it, and it takes requests with
`Swerve::accept()`: the directory of static files (it must exist; `null` for none), and the handler
for the rest.

```php
<?php // swerve.php

use Swerve\Swerve;

while (Swerve::accept(null, function () {
    header('Content-Type: text/plain');
    echo 'Hello, ', $_GET['name'] ?? 'World', "\n";
})) {
}
```

`vendor/bin/swerve` runs it, and `curl http://127.0.0.1:8080/` gets:

<!-- output -->
```
Hello, World
```

With a `public/` directory (`mkdir public`), `Swerve::accept('public/', ...)` serves its files as
they are and calls the handler for the rest.

Each call takes one request and serves it in a coroutine of its own, so the loop serves every
request as it comes, many at once. Code before the loop (creating the app, reading configuration)
runs once per worker, and the application stays loaded between requests. `swerve.php` may also
start background coroutines and servers of its own: see [swerve.php as bootstrap](bootstrap.md).

The handler is one of:

- a closure without parameters, as above: superglobals and `php://input` in, `header()`,
  `http_response_code()` and `echo` out;
- a closure taking a PSR-7 `ServerRequestInterface`, returning a `ResponseInterface`;
- a script's path, run as a fresh main script for each request, its variables globals:
  `Swerve::accept('public/', 'public/index.php')`.

A request that waits lets the worker serve others meanwhile, so a response may take as long as it
likes. One that stays open hands its connection to a closure with `Swerve::upgrade()`:

```php
while (Swerve::accept(null, function () {
    if ('/events' === $_SERVER['REQUEST_URI']) {
        Swerve::upgrade(static function (Swerve\ServerSentEvents $events): void {
            for ($n = 1; ; ++$n) {
                $events->send((string) $n);   // throws once the client left
                phasync::sleep(1);            // other requests run meanwhile
            }
        });

        return;
    }
    echo "Hello\n";
})) {
}
```

[Requests and responses](requests-and-responses.md) is the reference.

## Run it

```bash
vendor/bin/swerve                         # ./swerve.php on http://127.0.0.1:8080, a worker per core
vendor/bin/swerve --watch                 # during development: reload when a PHP file changes
vendor/bin/swerve --workers=1 app.php     # one worker, another file
```

swerve logs notices and up: a reload, a worker that exited, an error of the application.
Ctrl+C stops it: requests in flight finish first.

`--watch` reloads when a file changes: new workers start on the new code, and each old one stops
once its replacement is ready, after finishing its requests. A syntax error in a changed file is
logged, and the old workers serve until it is fixed.

Next: [How swerve runs your application](how-it-runs.md).
