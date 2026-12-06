<?php

/*
 * swerve's master: listens, accepts every connection, and hands each request to a worker
 * (Swerve\Lot\Lot). The workers are forked from it, as php-fpm's are, so they share its
 * opcache and APCu memory; each runs inc/worker.php, and through it the application's
 * swerve.php, again and again (run_next()). A worker that exits is replaced. The WebSockets
 * of short-lived lifecycles (WordPress's) move to WebSocket workers, started as they are needed.
 *
 *     swerve [--http=127.0.0.1:8080|unix:/path] [--workers=N] [--log=FILE] [--grace=SECONDS] [--watch] [--pubsub-ring=N] [swerve.php | -S [dir] [router.php]]
 *     swerve init     (writes a minimal project into the current directory: inc/init.php)
 */

use Swerve\ext;
use Psr\Log\LogLevel;
use Swerve\Lot\Lot;
use Swerve\Lot\Supervisor;
use Swerve\Util\SharedLog;
use Swerve\Util\Logger;
use Swerve\Util\System;
use Swerve\Util\ExtInstall;

$autoload = $GLOBALS['_composer_autoload_path']
    ?? (\is_file(__DIR__ . '/../vendor/autoload.php') ? __DIR__ . '/../vendor/autoload.php' : __DIR__ . '/../../../autoload.php');
require $autoload;

// `swerve init`: a minimal project to start from (inc/init.php); needs no extension
if ('init' === ($argv[1] ?? null)) {
    exit((require __DIR__ . '/../inc/init.php')((string) \getcwd()));
}

(static function (string $autoload, array $argv): void {
    // The -d flags PHP was started with (php -d ... vendor/bin/swerve): kept when it starts over
    $cmd   = \explode("\0", \rtrim((string) \file_get_contents('/proc/self/cmdline'), "\0"));
    $flags = [];
    for ($i = 1; $i < \count($cmd) && \str_starts_with($cmd[$i], '-d'); ++$i) {
        $flags[] = $cmd[$i];
        if ('-d' === $cmd[$i]) {
            $flags[] = $cmd[++$i];
        }
    }
    $http    = '127.0.0.1:8080';
    $workers = System::getCPUCount();
    $log     = null;
    $grace   = 10.0;
    $watch   = false;
    $ring    = SharedLog::DEFAULT_RING;
    $serve   = false;
    $paths   = [];
    foreach (\array_slice($argv, 1) as $arg) {
        match (true) {
            \str_starts_with($arg, '--http=')    => $http    = \substr($arg, 7),
            \str_starts_with($arg, '--workers=') => $workers = (int) \substr($arg, 10),
            \str_starts_with($arg, '--log=')     => $log     = \substr($arg, 6),
            \str_starts_with($arg, '--grace=')   => $grace   = (float) \substr($arg, 8),
            '--watch' === $arg                   => $watch   = true,
            \str_starts_with($arg, '--pubsub-ring=') => $ring = (int) \substr($arg, 14),
            '-S' === $arg                        => $serve   = true,
            \str_starts_with($arg, '-')          => $unknown = $arg,
            default                              => $paths[] = $arg,
        };
    }
    $fail = static function (string $message): never {
        \fwrite(\STDERR, "swerve: $message\nusage: swerve [--http=127.0.0.1:8080|unix:/path] [--workers=N] [--log=FILE] [--grace=SECONDS] [--watch] [--pubsub-ring=N] [swerve.php | -S [dir] [router.php]]\n       swerve init\n");
        exit(1);
    };
    if (isset($unknown)) {
        $fail("unknown option $unknown");
    }
    if ($ring < 16) {
        $fail('--pubsub-ring is at least 16 messages');
    }
    $env = [];
    if ($serve) {
        // php -S's way: the files of a directory, its PHP files run, and the rest to the router
        // (by default the directory's index.php; without one, a 404)
        if (\count($paths) > 2) {
            $fail('-S takes a directory and a router, and no swerve.php');
        }
        $dir = \realpath($paths[0] ?? '.');
        if (false === $dir || !\is_dir($dir)) {
            $fail(($paths[0] ?? '.') . ' is not a directory');
        }
        $router = isset($paths[1]) ? \realpath($paths[1]) : (\is_file("$dir/index.php") ? "$dir/index.php" : null);
        if (false === $router || null !== $router && !\is_file($router)) {
            $fail("{$paths[1]} not found");
        }
        $appFile = \realpath(__DIR__ . '/../inc/serve.php');
        $workDir = $dir;
        $env     = ['SWERVE_DIR' => $dir, 'SWERVE_ROUTER' => $router ?? ''];
    } else {
        if (\count($paths) > 1) {
            $fail('one swerve.php at most');
        }
        $app     = $paths[0] ?? './swerve.php';
        $appFile = \realpath($app);
        if (false === $appFile) {
            // a bare word is a command that does not exist (swerve frobnicate), not a missing file
            $fail(\preg_match('/^[a-z][a-z0-9-]*$/i', $app) ? "unknown command $app (the commands: init; or run a swerve.php)" : "$app not found");
        }
        $workDir = \dirname($appFile);
    }
    // PHP's own extensions swerve needs: said before any download, as a later start over (pcntl_exec())
    // or the workers (pcntl_fork(), sockets) would fail with an undefined function
    $missing = \array_values(\array_filter(['pcntl', 'posix', 'sockets'], static fn ($e) => !\extension_loaded($e)));
    if ($missing) {
        $list = \implode(' ', $missing);
        \fwrite(\STDERR, 'swerve: needs PHP\'s ' . \implode(' and ', $missing) . ' extension' . (\count($missing) > 1 ? 's' : '') . ', which this PHP (' . \PHP_BINARY . ') lacks. '
            . "On the official Docker images: `docker-php-ext-install $list`; elsewhere they come with PHP's packages (Debian and Ubuntu: php" . \PHP_MAJOR_VERSION . '.' . \PHP_MINOR_VERSION . '-cli and php' . \PHP_MAJOR_VERSION . '.' . \PHP_MINOR_VERSION . "-common).\n");
        exit(1);
    }
    // Only now the extensions, so a mistake on the command line is said before they are installed.
    // swerve runs on ext-phasync (the event loop) and ext-swerve (request lifecycles)
    $needs  = ['phasync' => '2.1.0', 'swerve' => '0.1.0'];
    $absent = $old = [];
    foreach ($needs as $name => $min) {
        $version = \phpversion($name);
        if (false === $version) {
            $absent[] = $name;
        } elseif (\version_compare($version, $min, '<')) {
            $old[] = "the $name extension $version is loaded, swerve needs $min or later: `vendor/bin/pie install phasync/ext-$name` (or `pie install` system-wide) updates it";
        }
    }
    if ($old) {
        \fwrite(\STDERR, 'swerve: ' . \implode("\nswerve: ", $old) . "\n");
        exit(1);
    }
    if ($absent) {
        $bin = $GLOBALS['_composer_bin_dir'] ?? \getenv('COMPOSER_RUNTIME_BIN_DIR') ?: \dirname($autoload) . '/bin';
        $php = "$bin/php";
        $pie = "$bin/pie";
        if (!\getenv('SWERVE_STARTED_OVER') && \is_executable($php) && \is_executable($pie)) {
            // Plain PHP (vendor/bin/swerve's shebang): install the extensions into the project, then
            // start over through charm/composer-pie's vendor/bin/php, which loads them
            $installed = \explode('|', (string) \shell_exec(\escapeshellarg($php) . ' -r \'echo phpversion("phasync"), "|", phpversion("swerve");\' 2>/dev/null'));
            foreach ($absent as $name) {
                if (!($installed[(int) ('swerve' === $name)] ?? '')) {
                    \fwrite(\STDERR, "swerve: the $name extension is not installed in this project: running `vendor/bin/pie install phasync/ext-$name`\n");
                    // PIE's whole output goes to a log: on failure it ends in PIE's usage text, and
                    // what to do is one line, below. Not interactive: composer-pie says what it would ask.
                    $log = \dirname($autoload) . "/php-ext/install-ext-$name.log";
                    \is_dir(\dirname($log)) || @\mkdir(\dirname($log), 0o777, true);
                    $process = \proc_open([$pie, 'install', "phasync/ext-$name"], [['file', '/dev/null', 'r'], ['file', $log, 'w'], ['redirect', 1]], $pipes);
                    $code    = false === $process ? 1 : \proc_close($process);
                    if (0 !== $code) {
                        $output = (string) @\file_get_contents($log);
                        \fwrite(\STDERR, "swerve: installing ext-$name failed. " . (ExtInstall::explain($output) ?? 'PIE says why in the log below.')
                            . "\n  PIE's full output: $log\n  More: " . ExtInstall::TROUBLESHOOTING . "\n");
                        exit(1);
                    }
                    \preg_match('/installed (\S+) \(([^)]*)\)/', (string) @\file_get_contents($log), $m);
                    \fwrite(\STDERR, 'swerve: installed ' . ($m[1] ?? "phasync/ext-$name") . (isset($m[2]) ? " ($m[2])" : '') . "\n");
                }
            }
            \putenv('SWERVE_STARTED_OVER=1');
            \pcntl_exec($php, [...$flags, ...$argv]);
            \fwrite(\STDERR, "swerve: could not start over through $php\n");
            exit(1);
        }
        \fwrite(\STDERR, 'swerve: needs the ' . \implode(' and ', $absent) . ' extension' . (\count($absent) > 1 ? 's' : '') . ', which '
            . (\getenv('SWERVE_STARTED_OVER') ? 'the project\'s PHP still lacks' : 'this PHP lacks')
            . ". Install: `vendor/bin/pie install phasync/ext-swerve` (and phasync/ext-phasync) in your project, or system-wide with `pie install`.\n");
        exit(1);
    }
    \putenv('SWERVE_STARTED_OVER');
    // PHP fixed state left behind by a fatal error deep in a call (php-src 3584a98bda) only in these
    // patch releases: before them, a worker's later requests may skip their shutdown functions
    $fixed = ['8.3' => 80336, '8.4' => 80427, '8.5' => 80512][\PHP_MAJOR_VERSION . '.' . \PHP_MINOR_VERSION] ?? 0;
    if (\PHP_VERSION_ID < $fixed) {
        \fwrite(\STDERR, 'swerve: note: PHP ' . \PHP_VERSION . ' predates ' . \intdiv($fixed, 10000) . '.' . \intdiv($fixed, 100) % 100 . '.' . $fixed % 100
            . ', which fixed state a memory-exhaustion error leaves behind: after one, a worker\'s next requests may not run their shutdown functions. Upgrading PHP is recommended.' . "\n");
    }
    // The workers are forked from this process, so the settings PHP reads only as it starts are
    // this process's: it starts itself over with them, once. A long-running server, like Node.js:
    // php.ini's limits for shared hosting don't apply. Each worker may use a quarter of the memory,
    // at most 4 GiB, as V8 sizes Node's heap; a worker that reaches it dies and another starts.
    // Code changes reach the workers by a restart, so nothing checks timestamps. An explicit -d
    // on the command line wins.
    if (false === \getenv('SWERVE_MASTER')) {
        $ini = [
            'memory_limit'                          => \intdiv(\min(System::getMemorySize() >> 2, 4 << 30), 1 << 20) . 'M',
            'max_execution_time'                    => '0',
            'max_input_time'                        => '-1',
            'open_basedir'                          => '',
            'disable_functions'                     => '',
            'disable_classes'                       => '',
            'auto_prepend_file'                     => '',
            'auto_append_file'                      => '',
            'realpath_cache_size'                   => '64M',
            'realpath_cache_ttl'                    => '86400',
            'opcache.enable_cli'                    => '1',
            'opcache.jit'                           => '1054', // not tracing: ext-phasync#47
            'opcache.jit_buffer_size'               => '64M',
            'opcache.memory_consumption'            => '4096',
            'opcache.interned_strings_buffer'       => '64',
            'opcache.max_accelerated_files'         => '100000',
            'opcache.max_file_size'                 => '0',
            'opcache.validate_timestamps'           => '0',
            'opcache.file_update_protection'        => '0',
            'opcache.enable_file_override'          => '1',
            'opcache.save_comments'                 => '1',
            'opcache.file_cache'                    => '',
            'opcache.file_cache_consistency_checks' => '0',
            'opcache.consistency_checks'            => '0',
            'opcache.protect_memory'                => '0',
            'opcache.preload'                       => '',
            'apc.enable_cli'                        => '1',
            'apc.shm_size'                          => '256M', // address space: pages take memory as they fill
        ];
        $php = \extension_loaded('Zend OPcache') ? [] : ['-d', 'zend_extension=opcache'];
        foreach ($ini as $name => $value) {
            \array_push($php, '-d', "$name=$value");
        }
        \array_push($php, ...$flags);
        // The environment, not putenv(): PHP undoes putenv() when a request ends, and the
        // workers' lifecycles are requests
        $env += ['SWERVE_PUBSUB_RING' => (string) $ring, 'SWERVE_MASTER' => '1', 'SWERVE_AUTOLOAD' => \realpath($autoload), 'SWERVE_APP' => $appFile];
        // Read once, not by every worker lifecycle
        $env += ['SWERVE_OUTPUT_BUFFERING' => (string) Swerve\Http\SapiRequest::outputBuffering()];
        if (\extension_loaded('grpc') && false === \getenv('GRPC_ENABLE_FORK_SUPPORT')) {
            // The workers are forked: without this, grpc's threads keep a forked worker from exiting
            $env['GRPC_ENABLE_FORK_SUPPORT'] = '1';
        }
        // Descriptors 3 and 4 are the children's channels (see below): taken here, so the PHP
        // that starts opens its own files (the script, opcache's lock) above them
        $null = \fopen('/dev/null', 'r');
        ext\dup2($null, 3);
        ext\dup2($null, 4);
        \pcntl_exec(\PHP_BINARY, [...$php, ...$argv], $env + \getenv());
        \fwrite(\STDERR, "swerve: could not start over with its settings\n");
        exit(1);
    }
    $out    = null === $log ? \STDERR : \fopen($log, 'a');
    $logger = new Logger($out, 'master', LogLevel::NOTICE);

    $address = "tcp://$http";
    $socket  = null; // a unix: address's file, removed as swerve stops
    if (\str_starts_with($http, 'unix:') || \str_starts_with($http, '/')) {
        $path    = \preg_replace('#^unix:(?://)?#', '', $http);
        $address = "unix://$path";
        // A socket file nobody listens on is a stale one of ours; anything else is not ours to remove
        if ('socket' === @\filetype($path) && false === @\stream_socket_client($address)) {
            \unlink($path);
        }
    }
    // A burst of connections waits in the kernel's queue, not for SYN retries: as long a queue as
    // the kernel allows (somaxconn caps it)
    $listener = @\stream_socket_server($address, $errno, $error, context: \stream_context_create(['socket' => ['backlog' => 65535]]));
    if (false !== $listener && isset($path)) {
        $socket = $path;
        \chmod($path, 0o666); // a front server running as another user connects to it, as to php-fpm's
    }
    if (false === $listener) {
        $logger->critical('Cannot listen on {address}: {error}', ['address' => $http, 'error' => $error ?: \error_get_last()['message'] ?? '']);
        exit(1);
    }

    // As `php -S` says where it serves: the bound address, so port 0 shows the port it got. Said
    // once the first worker asks for a request: before that, the application may still fail
    $url        = isset($path) ? "unix:$path" : 'http://' . \stream_socket_get_name($listener, false);
    $supervisor = new Supervisor(new Lot($listener, $logger), $logger, $workers, \dirname(__DIR__) . '/inc', $out, $workDir, $grace, $watch ? $workDir : null, static fn () => $logger->notice(
        1 === $workers ? 'Listening on {url} (1 worker)' : "Listening on {url} ($workers workers)",
        ['url' => $url],
    ));
    try {
        phasync::run($supervisor->run(...));
    } finally {
        if (null !== $socket) {
            @\unlink($socket);
        }
    }
    if ($supervisor->failed) {
        exit(1);
    }
})($autoload, $argv);
