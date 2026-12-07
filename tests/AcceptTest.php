<?php

// Swerve 0.2: the master accepts every connection, hands a readable one to a worker, and takes
// it back after each kept-alive response; workers loop worker.php through run_next(), each
// running the app's swerve.php, whose Swerve::accept() calls serve the requests.

function accept_start(string $fixture, int $workers = 2, array $env = [], array $php = [], array $wrap = []): array
{
    $addr    = free_address();
    $log     = temp_path();
    $process = proc_open(
        ['setsid', ...$wrap, PHP_BINARY, ...ext_flags(), ...$php, __DIR__ . '/../bin/swerve.php', "--http=$addr", "--workers=$workers", "--log=$log", __DIR__ . "/Fixtures/accept/$fixture"],
        [1 => ['file', '/dev/null', 'w'], 2 => ['file', $log, 'a']],
        $pipes,
        __DIR__ . '/Fixtures/accept',
        $env ? $env + getenv() : null,
    );
    track_group($process);
    $deadline                   = microtime(true) + 10;
    while (null === probe($addr, '/hello')) {
        if (microtime(true) > $deadline || !proc_get_status($process)['running']) {
            throw new RuntimeException("swerve did not start serving on $addr:\n" . file_get_contents($log));
        }
        usleep(20000);
    }

    return [$process, $addr, $log];
}

/** A request on an open connection: the response, or null when the connection ended first. */
function accept_request($conn, string $path, string $extra = ''): ?array
{
    fwrite($conn, "GET $path HTTP/1.1\r\nHost: test\r\n$extra\r\n");

    return native_read_response($conn);
}

it('serves a closure from a while (accept()) loop in every worker', function () {
    [, $addr] = accept_start('hello.php', 2);
    $pids     = [];
    for ($i = 0; $i < 40; ++$i) {
        $body = probe($addr, '/');
        expect($body)->toMatch('/^Hello from \d+\n$/');
        $pids[$body] = true;
    }
    expect(count($pids))->toBe(2);
});

it('says where it listens as it starts, as php -S does', function () {
    [, $addr, $log] = accept_start('hello.php', 1);
    expect(file_get_contents($log))->toContain("Listening on http://$addr (1 worker)");
});

it('stops with exit status 1 and says why when no worker starts, with the error once, instead of claiming to listen', function () {
    $addr    = free_address();
    $log     = temp_path();
    // Four workers, and display_errors on as PHP has it without a php.ini (the official images):
    // the error was printed twice per worker
    $process = proc_open(
        ['setsid', PHP_BINARY, ...ext_flags(), '-d', 'display_errors=1', '-d', 'log_errors=1', __DIR__ . '/../bin/swerve.php', "--http=$addr", '--workers=4', "--log=$log", __DIR__ . '/Fixtures/accept/boot-fails.php'],
        [1 => ['file', '/dev/null', 'w'], 2 => ['file', $log, 'a']],
        $pipes,
        __DIR__ . '/Fixtures/accept',
    );
    track_group($process);
    $deadline = microtime(true) + 10;
    while (($status = proc_get_status($process))['running'] && microtime(true) < $deadline) {
        usleep(20000);
    }
    $output = file_get_contents($log);
    expect($status['running'])->toBeFalse($output)
        ->and($status['exitcode'])->toBe(1)
        ->and(substr_count($output, 'is not a directory'))->toBe(1, $output)
        ->and($output)->toContain('Worker 0 failed to start: its swerve.php ended before it asked for a request (the error is above); no worker has started: stopping')
        ->and($output)->not->toContain('exit 0')
        ->and($output)->not->toContain('Listening on');
});

it('keeps a connection alive across requests, each handed to whichever worker is free', function () {
    [, $addr] = accept_start('hello.php', 2);
    $conn     = native_connect($addr);
    $start    = microtime(true);
    for ($i = 0; $i < 20; ++$i) {
        $response = accept_request($conn, '/');
        expect($response['status'])->toBe(200)
            ->and($response['body'])->toMatch('/^Hello from \d+\n$/');
    }
    // Each takes about a millisecond; Nagle without TCP_NODELAY made each 40 ms
    expect(microtime(true) - $start)->toBeLessThan(0.4);
    fclose($conn);
});

it('runs a script handler as a fresh request each time, with its globals', function () {
    [, $addr] = accept_start('classic.php', 2);
    for ($i = 0; $i < 30; ++$i) {
        expect(probe($addr, "/page$i"))->toMatch("/^site-\\d+ count=1 uri=\\/page$i\\n$/");
    }
});

it('answers every request of many parallel keep-alive clients exactly once, never empty', function () {
    [, $addr] = accept_start('classic.php', 3);
    $clients  = [];
    for ($c = 0; $c < 16; ++$c) {
        $clients[$c] = native_connect($addr);
    }
    for ($round = 0; $round < 10; ++$round) {
        foreach ($clients as $c => $conn) {
            fwrite($conn, "GET /c$c-r$round HTTP/1.1\r\nHost: test\r\n\r\n");
        }
        foreach ($clients as $c => $conn) {
            $response = native_read_response($conn);
            expect($response['status'])->toBe(200)
                ->and($response['body'])->toMatch("/ count=1 uri=\\/c$c-r$round\\n$/");
        }
    }
});

it('closes the connection when the application says Connection: close', function () {
    [, $addr] = accept_start('classic.php', 1);
    $conn     = native_connect($addr);
    $response = accept_request($conn, '/close');
    expect($response['headers']['connection'] ?? '')->toBe('close')
        ->and(native_closed($conn))->toBeTrue();
});

it('gives a script\'s uncaught exception to its set_exception_handler() handler, as PHP does (#110)', function () {
    [, $addr] = accept_start('classic.php', 1);
    $conn     = native_connect($addr);
    $response = accept_request($conn, '/handled');
    expect([$response['status'], $response['body']])->toBe([404, 'handled: no such page']);
    expect(probe($addr, '/after'))->toMatch('/count=1 uri=\\/after/');
});

it('gives a request the output buffer of php.ini\'s output_buffering, as php-fpm does (#111)', function () {
    foreach (['4096' => 'level 1', 'Off' => 'level 0'] as $value => $level) {
        $ini = temp_path(true);
        file_put_contents("$ini/zz-buffering.ini", "output_buffering = $value\n");
        [, $addr] = accept_start('hello.php', 1, ['PHP_INI_SCAN_DIR' => ":$ini"]);
        expect(probe($addr, '/level'))->toBe($level);
    }
});

it('keeps swerve\'s own warnings from the application\'s error handler and error_get_last() (#112)', function () {
    [, $addr] = accept_start('error-handler.php', 1);
    for ($i = 0; $i < 20; ++$i) {
        $last = probe($addr, '/errors');
        usleep(10_000); // the worker waits for the next connection: its channel is empty
    }
    expect($last)->toBe('[[],null]'); // nor in error_get_last(), which Nextcloud logs at the end
});

it('runs the app a symfony/runtime front controller returns, with the runtime and options its autoload_runtime.php was generated with (#113)', function () {
    [, $addr] = accept_start('runtime.php', 1);
    expect(probe($addr, '/page'))->toBe('hello from runtime, at /page')
        ->and(probe($addr, '/other?x=1'))->toBe('hello from runtime, at /other');
});

it('gives $_SERVER the entries php-fpm behind nginx has', function () {
    [, $addr] = accept_start('hello.php', 1);
    $server   = json_decode(probe($addr, '/server'), true);
    ksort($server);
    expect($server)->toBe([
        'DOCUMENT_URI'      => $server['SCRIPT_NAME'], // no PATH_INFO here
        'GATEWAY_INTERFACE' => 'CGI/1.1',
        'REDIRECT_STATUS'   => '200',
        'REQUEST_SCHEME'    => 'http',
        'SCRIPT_NAME'       => $server['SCRIPT_NAME'],
        'SERVER_SOFTWARE'   => 'swerve/' . Swerve\Swerve::getVersion() . ' (nginx-compatible)',
    ]);
});

it('gives a script that includes the project\'s vendor/autoload.php the class loader, as php-fpm does (#115)', function () {
    [, $addr] = accept_start('classic.php', 1);
    expect(probe($addr, '/loader'))->toBe('Composer\\Autoload\\ClassLoader');
});

it('runs a PSR-7 closure: ServerRequestInterface in, ResponseInterface out', function () {
    [, $addr] = accept_start('psr7.php', 1);
    $conn     = native_connect($addr);
    fwrite($conn, "POST /psr HTTP/1.1\r\nHost: test\r\nContent-Length: 4\r\n\r\nbody");
    $response = native_read_response($conn);
    expect($response['status'])->toBe(201)
        ->and($response['headers']['x-method'])->toBe('POST')
        ->and($response['body'])->toBe('psr7 /psr body');
});

it('answers a PSR-7 handler that dies with a fatal error with a 500, as a script, and serves the next request (#119)', function () {
    [, $addr] = accept_start('psr7.php', 1);
    $conn     = native_connect($addr);
    fwrite($conn, "GET /fatal HTTP/1.1\r\nHost: test\r\nConnection: close\r\n\r\n");
    expect(native_read_response($conn)['status'])->toBe(500)
        ->and(accept_request(native_connect($addr), '/after')['body'])->toBe('psr7 /after ');
});

it('upgrades on a PSR-7 101 response: the request body is what the client sends after it, the response body goes back', function () {
    [, $addr] = accept_start('psr7.php', 1);
    $conn     = native_connect($addr);
    fwrite($conn, "GET /shout HTTP/1.1\r\nHost: test\r\nConnection: Upgrade\r\nUpgrade: shout\r\n\r\nhello");
    $head = native_read_head($conn);
    expect([$head['status'], $head['headers']['upgrade'] ?? null])->toBe([101, 'shout'])
        ->and(read_exactly($conn, 5))->toBe('HELLO');
    fwrite($conn, ' world');
    expect(read_exactly($conn, 6))->toBe(' WORLD');
    stream_socket_shutdown($conn, STREAM_SHUT_WR); // the request body ends: so does the response body, and the connection
    expect(native_closed($conn))->toBeTrue();
});

it('runs a PSR-7 WebSocketResponse after the middleware: its headers go out with the 101, the handler gets the WebSocket', function () {
    [, $addr, $log] = accept_start('psr7.php', 1);
    $conn           = native_connect($addr);
    $key            = base64_encode(random_bytes(16));
    // permessage-deflate offered, as browsers do: PSR-7 gives the agreed extension as a list
    fwrite($conn, "GET /wsr HTTP/1.1\r\nHost: test\r\nUpgrade: websocket\r\nConnection: Upgrade\r\nSec-WebSocket-Key: $key\r\nSec-WebSocket-Version: 13\r\nSec-WebSocket-Extensions: permessage-deflate; client_max_window_bits\r\n\r\n");
    $head = native_read_head($conn);
    expect([$head['status'], $head['headers']['x-middleware'] ?? null, $head['headers']['sec-websocket-accept'] ?? null])
        ->toBe([101, 'seen', base64_encode(sha1($key . '258EAFA5-E914-47DA-95CA-C5AB0DC85B11', true))])
        ->and($head['headers']['sec-websocket-extensions'] ?? '')->toStartWith('permessage-deflate');
    ws_send($conn, 0x1, 'hi');
    expect(ws_read($conn))->toBe([0x1, 'echo: hi']);
    ws_send($conn, 0x8, pack('n', 1000));
    expect(ws_read($conn)[0])->toBe(0x8)
        ->and(native_closed($conn))->toBeTrue();
    ws_clean($log);
});

it('answers a WebSocketResponse that middleware turned into another status as that response, without running the handler', function () {
    [, $addr, $log] = accept_start('psr7.php', 1);
    $conn           = native_connect($addr);
    fwrite($conn, "GET /wsr-refused HTTP/1.1\r\nHost: test\r\nUpgrade: websocket\r\nConnection: Upgrade\r\nSec-WebSocket-Key: " . base64_encode(random_bytes(16)) . "\r\nSec-WebSocket-Version: 13\r\n\r\n");
    expect(native_read_response($conn)['status'])->toBe(403)
        ->and(accept_request(native_connect($addr), '/after')['body'])->toBe('psr7 /after ');
    ws_clean($log);
});

it('refuses a request to a WebSocketResponse that is no WebSocket request with 426, as swerve does', function () {
    [, $addr] = accept_start('psr7.php', 1);
    expect(accept_request(native_connect($addr), '/wsr')['status'])->toBe(426);
});

it('lets a PSR-7 handler upgrade with Swerve::upgrade(): what it returns afterwards is not sent, and nothing is logged', function () {
    [, $addr, $log] = accept_start('psr7.php', 1);
    $conn           = ws_connect($addr);
    ws_send($conn, 0x1, 'hi');
    expect(ws_read($conn))->toBe([0x1, 'echo: hi']);
    ws_send($conn, 0x8, pack('n', 1000));
    expect(ws_read($conn)[0])->toBe(0x8)
        ->and(native_closed($conn))->toBeTrue()
        ->and(accept_request(native_connect($addr), '/after')['body'])->toBe('psr7 /after ');
    ws_clean($log);
});

it('upgrades on a PSR-7 101 response in a swerve.php that accepts once, the run going on with the connection', function () {
    [, $addr] = accept_start('psr7once.php', 1);
    $conn     = native_connect($addr);
    fwrite($conn, "GET / HTTP/1.1\r\nHost: test\r\nConnection: Upgrade\r\nUpgrade: shout\r\n\r\nhello");
    expect(native_read_head($conn)['status'])->toBe(101)
        ->and(read_exactly($conn, 5))->toBe('HELLO');
    stream_socket_shutdown($conn, STREAM_SHUT_WR);
    expect(native_closed($conn))->toBeTrue()
        ->and(accept_request(native_connect($addr), '/')['body'])->toBe('Hello');
});

it('runs a PSR-7 closure under sapi(): PHP_SAPI, header(), and a form as getParsedBody() and $_POST', function () {
    [, $addr] = accept_start('psr7sapi.php', 1);
    $conn     = native_connect($addr);
    fwrite($conn, "POST / HTTP/1.1\r\nHost: test\r\nContent-Type: application/x-www-form-urlencoded\r\nContent-Length: 7\r\n\r\na=1&b=2");
    $response = native_read_response($conn);
    expect($response['headers']['x-from-header'])->toBe('yes')
        ->and($response['body'])->toBe('swerve {"a":"1","b":"2"} {"a":"1","b":"2"}');
});

it('replaces a worker that was killed, with APCu or without', function (array $php) {
    [, $addr] = accept_start('hello.php', 1, php: $php);
    $pid      = (int) substr(probe($addr, '/'), strlen('Hello from '));
    posix_kill($pid, SIGKILL);
    $deadline = microtime(true) + 5;
    while (null === ($body = probe($addr, '/')) && microtime(true) < $deadline) {
        usleep(20000);
    }
    expect($body)->toMatch('/^Hello from \d+\n$/')
        ->and((int) substr($body, strlen('Hello from ')))->not->toBe($pid);
})->with([
    'APCu'                         => [[]],
    'no APCu (the master forgets no shared log)' => [['-d', 'apc.enabled=0']],
]);

it('says what exit status 127 of a worker means (an extension built for another PHP release), and keeps serving', function () {
    [, $addr, $log] = accept_start('exit127.php', 1);
    $stream = native_connect($addr);
    fwrite($stream, "GET /crash HTTP/1.1\r\nHost: test\r\n\r\n");
    stream_set_timeout($stream, 5);
    expect(fread($stream, 8192))->toBe('');
    for ($deadline = microtime(true) + 5; !str_contains((string) file_get_contents($log), 'symbol lookup error') && microtime(true) < $deadline;) {
        usleep(50000);
    }
    expect((string) file_get_contents($log))->toContain('Worker 0 exited (exit 127)')->toContain('Exit status 127 is a symbol lookup error')
        ->toContain('vendor/bin/pie install phasync/ext-swerve');
    $body = null;
    for ($deadline = microtime(true) + 5; null === $body && microtime(true) < $deadline;) {
        $body = probe($addr, '/');
        null === $body && usleep(100000);
    }
    expect($body)->toBe('ok');
});

it('runs a request once when the worker that took it dies: its client sees the connection close, no other worker serves it again', function () {
    [, $addr, $log] = accept_start('started.php', 2);
    $file   = temp_path();
    $stream = native_connect($addr);
    fwrite($stream, "GET /hold?file=" . rawurlencode($file) . " HTTP/1.1\r\nHost: test\r\n\r\n");
    for ($deadline = microtime(true) + 5; '' === trim((string) file_get_contents($file)) && microtime(true) < $deadline;) {
        usleep(20000);
    }
    $pid = (int) file_get_contents($file);
    expect($pid)->toBeGreaterThan(0, (string) file_get_contents($log));
    posix_kill($pid, SIGKILL);
    stream_set_timeout($stream, 5);
    expect(fread($stream, 8192))->toBe('');                 // closed, without a response
    usleep(1500000);                                       // a replacement worker, had it been handed on again
    expect(file($file, FILE_IGNORE_NEW_LINES))->toBe([(string) $pid])
        ->and(accept_request(native_connect($addr), '/')['body'])->not->toBe((string) $pid);
});

it('gives a closure handler the request body through php://input and $_POST', function () {
    [, $addr] = accept_start('body.php', 1);
    $conn     = native_connect($addr);
    $big      = str_repeat('x', 200000);
    fwrite($conn, "POST / HTTP/1.1\r\nHost: test\r\nContent-Length: " . strlen($big) . "\r\n\r\n$big");
    expect(native_read_response($conn)['body'])->toBe("200000 []\n");
    fwrite($conn, "POST / HTTP/1.1\r\nHost: test\r\nContent-Type: application/x-www-form-urlencoded\r\nContent-Length: 7\r\n\r\na=1&b=2");
    expect(native_read_response($conn)['body'])->toBe("7 {\"a\":\"1\",\"b\":\"2\"}\n");
    // $_REQUEST in request_order (GP): the form's value wins over the query's
    fwrite($conn, "POST /?a=get&c=3 HTTP/1.1\r\nHost: test\r\nContent-Type: application/x-www-form-urlencoded\r\nContent-Length: 6\r\n\r\na=post");
    expect(native_read_response($conn)['body'])->toBe("{\"a\":\"post\",\"c\":\"3\"}\n");
});

it('serves static files without using up accept(), as long as the client has the next request written', function () {
    [, $addr] = accept_start('static.php', 1);
    $conn     = native_connect($addr);
    $first    = accept_request($conn, '/');
    expect($first['body'])->toMatch('/^php run \d+$/');
    $run      = (int) substr($first['body'], 8);
    // Three files and a PHP request in one write: all of them in the next run of static.php
    fwrite($conn, str_repeat("GET /a.txt HTTP/1.1\r\nHost: test\r\n\r\n", 3) . "GET / HTTP/1.1\r\nHost: test\r\n\r\n");
    for ($i = 0; $i < 3; ++$i) {
        $file = native_read_response($conn);
        expect($file['status'])->toBe(200)
            ->and($file['headers']['content-type'])->toBe('text/plain; charset=utf-8')
            ->and($file['body'])->toBe("hello file\n");
    }
    expect(native_read_response($conn)['body'])->toBe('php run ' . ($run + 1));
});

it('goes on with another connection when one goes idle after static files only', function () {
    [, $addr] = accept_start('static.php', 1);
    $conn     = native_connect($addr);
    $run      = (int) substr(accept_request($conn, '/')['body'], 8);
    expect(accept_request($conn, '/a.txt')['body'])->toBe("hello file\n");
    $other = native_connect($addr);
    expect(accept_request($other, '/a.txt')['body'])->toBe("hello file\n")
        // the files used up no run of static.php: the next PHP request is in the next run
        ->and(accept_request($conn, '/')['body'])->toBe('php run ' . ($run + 1));
});

it('finishes the response of a request that ends with die(), and keeps the connection', function () {
    [, $addr] = accept_start('die.php', 1);
    $conn     = native_connect($addr);
    $first    = accept_request($conn, '/');
    expect($first['complete'])->toBeTrue()
        ->and($first['body'])->toMatch("/^Hello, World run \\d+\n$/");
    // The same connection, in the next run of die.php
    $second = accept_request($conn, '/');
    expect($second['complete'])->toBeTrue()
        ->and($second['body'])->toMatch("/^Hello, World run \\d+\n$/")
        ->and($second['body'])->not->toBe($first['body']);
});

it('sends the status and headers of a request that dies before any output', function () {
    [, $addr] = accept_start('die.php', 1);
    $response = accept_request(native_connect($addr), '/early');
    expect($response['status'])->toBe(404)
        ->and($response['headers']['x-app'])->toBe('early')
        ->and($response['complete'])->toBeTrue();
});

it('runs Swerve::upgrade()\'s handler in the request, which goes on without its connection once it returned', function () {
    [, $addr] = accept_start('upgrade.php', 1);
    $conn     = native_connect($addr);
    $raw      = accept_request($conn, '/raw');
    expect($raw['headers']['x-raw'])->toBe('yes')
        ->and($raw['headers'])->not->toHaveKey('x-ignored')
        ->and($raw['body'])->toBe('written to the ClientRequest')
        ->and($raw['complete'])->toBeTrue();
    // The connection goes on with the next request; the request went on after the handler
    expect(accept_request($conn, '/seen')['body'])->toBe('echo refused, aborted')
        ->and(accept_request($conn, '/late')['body'])->toBe('begun, upgrade refused');
    $sse = accept_request($conn, '/sse');
    expect($sse['headers']['content-type'])->toStartWith('text/event-stream')
        ->and($sse['body'])->toBe("data: one\n\ndata: two\n\n");
});

it('serves a WebSocket on an upgraded request', function () {
    [, $addr] = accept_start('upgrade.php', 1);
    $ws       = ws_connect($addr, '/ws');
    ws_send($ws, 0x1, 'hi');
    expect(ws_read($ws))->toBe([0x1, 'echo hi']);
});

it('runs an inline WebSocket in the Scope of the request that upgraded', function () {
    [, $addr] = accept_start('upgrade.php', 1);
    $ws       = ws_connect($addr, '/ws-scope');
    ws_send($ws, 0x1, 'hi');
    expect(ws_read($ws))->toBe([0x1, '[true,false]']); // [in the request's Scope, the request's Scope freed]
});

it('agrees permessage-deflate for a WebSocket, inline and moved to a WebSocket worker', function (string $script) {
    [, $addr] = accept_start($script, 1);
    $conn     = native_connect($addr);
    fwrite($conn, "GET /ws HTTP/1.1\r\nHost: t\r\nUpgrade: websocket\r\nConnection: Upgrade\r\nSec-WebSocket-Key: " . base64_encode(random_bytes(16)) . "\r\nSec-WebSocket-Version: 13\r\nSec-WebSocket-Extensions: permessage-deflate; client_max_window_bits\r\n\r\n");
    $head = native_read_head($conn);
    expect([$head['status'], $head['headers']['sec-websocket-extensions'] ?? null])->toBe([101, 'permessage-deflate; client_no_context_takeover']);
    $text = str_repeat('deflated ', 50);
    $mask = "\1\2\3\4";
    $data = substr(deflate_add(deflate_init(ZLIB_ENCODING_RAW), $text, ZLIB_SYNC_FLUSH), 0, -4);
    fwrite($conn, "\xC1" . chr(0x80 | strlen($data)) . $mask . ($data ^ substr(str_repeat($mask, intdiv(strlen($data), 4) + 1), 0, strlen($data))));
    $b       = fread($conn, 2);
    $length  = ord($b[1]) & 0x7F;
    $length  = 126 === $length ? unpack('n', fread($conn, 2))[1] : $length;
    $payload = stream_get_contents($conn, $length);
    expect(ord($b[0]) & 0x40)->toBe(0x40);
    expect(inflate_add(inflate_init(ZLIB_ENCODING_RAW), $payload . "\x00\x00\xff\xff", ZLIB_SYNC_FLUSH))->toContain(" $text"); // upgrade.php: "echo …", short-lived.php: "echo … from <pid>"
})->with(['upgrade.php', 'short-lived.php']);

it('runs a WebSocket with the request\'s superglobals, session data and timezone, inline and moved to a WebSocket worker', function (string $script) {
    [, $addr] = accept_start($script, 1);
    $ws       = ws_connect($addr, '/ws-state?n=1');
    ws_send($ws, 0x1, 'hi');
    // The request's own $_GET and timezone as they were at upgrade(), not what came after
    expect(ws_read($ws))->toBe([0x1, '[{"n":"1"},"n=1",{"user":7},"Asia\\/Tokyo"]']);
    if ('upgrade.php' === $script) {
        // nor did they reach another request on the same worker
        expect(accept_request(native_connect($addr), '/tz')['body'])->toBe('[[],"' . addcslashes(date_default_timezone_get(), '/') . '"]');
    }
})->with(['upgrade.php', 'short-lived.php']);

it('gives a request its own $_SERVER entries, not the worker\'s environment, which getenv() has', function () {
    putenv('SWERVE_TEST_ENV=1');
    try {
        [, $addr] = accept_start('server-env.php', 1);
    } finally {
        putenv('SWERVE_TEST_ENV');
    }
    expect(accept_request(native_connect($addr), '/a')['body'])->toBe('getenv /a')
        ->and(accept_request(native_connect($addr), '/b')['body'])->toBe('getenv /b');
});

it('sends header names as the script wrote them, a name\'s later lines joining its first', function () {
    [, $addr] = accept_start('header-case.php', 1);
    $conn     = native_connect($addr);
    fwrite($conn, "GET / HTTP/1.1\r\nHost: t\r\n\r\n");
    stream_set_blocking($conn, true);
    for ($head = ''; !str_contains($head, "\r\n\r\n") && !feof($conn);) {
        $head .= fread($conn, 8192);
    }
    expect($head)->toContain("\r\nX-Custom-Name: a\r\nX-Custom-Name: b\r\n")
        ->and($head)->toContain("\r\nLocation: /elsewhere\r\n");
});

it('forks the workers from the master, so they share APCu', function () {
    [, $addr] = accept_start('apcu.php', 2);
    [$stored] = explode(' ', accept_request(native_connect($addr), '/set')['body']);
    // A new connection each time, until another worker answers
    for ($i = 0; $i < 50; ++$i) {
        [$seen, $pid] = explode(' ', accept_request(native_connect($addr), '/')['body']);
        if ($pid !== $stored) {
            break;
        }
    }
    expect($pid)->not->toBe($stored)
        ->and($seen)->toBe($stored);
})->skip(!extension_loaded('apcu'), 'needs APCu');

it('gives what a handler threw to the swerve.php that awaits the request; the client gets a 500', function () {
    [, $addr] = accept_start('throws.php', 1);
    $response = accept_request(native_connect($addr), '/boom');
    expect($response['status'])->toBe(500);
    // swerve.php gets the exception after the response went out
    for ($deadline = microtime(true) + 2; [] === ($caught = glob(sys_get_temp_dir() . '/swerve-throws-*')) && microtime(true) < $deadline;) {
        usleep(10000);
    }
    expect($caught)->toHaveCount(1)
        ->and(file_get_contents($caught[0]))->toBe('boom');
    unlink($caught[0]);
});

it('holds up the next request of a swerve.php that awaits each until an inline WebSocket closed; a moved one does not', function () {
    [, $addr] = accept_start('upgrade-await.php', 1);
    $moved    = ws_connect($addr, '/ws-moved');
    expect(accept_request(native_connect($addr), '/')['body'])->toBe('hello');
    $ws   = ws_connect($addr, '/ws');
    $next = native_connect($addr);
    fwrite($next, "GET / HTTP/1.1\r\nHost: test\r\n\r\n");
    stream_set_timeout($next, 0, 300000);
    expect((string) fread($next, 8192))->toBe('');
    ws_send($ws, 0x1, 'still here');
    expect(ws_read($ws))->toBe([0x1, 'echo still here']);
    ws_send($ws, 0x8, "\x03\xe8");
    ws_read($ws);
    stream_set_timeout($next, 5);
    expect(native_read_head($next)['status'])->toBe(200);
    ws_send($moved, 0x1, 'moved');
    expect(ws_read($moved)[1])->toStartWith('echo moved from ');
});

it('runs an inline WebSocket in the worker of a lifecycle that serves one request, any closure, the request waiting for it', function () {
    [, $addr] = accept_start('short-lived.php', 1);
    $id       = uniqid();
    $ws       = ws_connect($addr, "/ws-inline?id=$id");
    ws_send($ws, 0x1, 'hi');
    expect(ws_read($ws)[1])->toStartWith('inline hi from ');
    ws_send($ws, 0x8, "\x03\xe8");
    ws_read($ws);
    $worker = accept_request(native_connect($addr), '/')['body'];
    expect(file_get_contents(sys_get_temp_dir() . "/swerve-inline-$id"))->toBe('aborted');
    unlink(sys_get_temp_dir() . "/swerve-inline-$id");
    $ws = ws_connect($addr, "/ws-inline?id=$id");
    ws_send($ws, 0x1, 'hi');
    expect(ws_read($ws)[1])->toBe("inline hi from $worker");
    is_file($f = sys_get_temp_dir() . "/swerve-inline-$id") && unlink($f);
});

it('closes an inline WebSocket of a lifecycle that serves one request when the worker stops: the master tells it, though it does not ask', function (int $signal, int $code) {
    [$process, $addr] = accept_start('short-lived.php', 1);
    $ws               = ws_connect($addr, '/ws-inline?id=' . uniqid());
    ws_send($ws, 0x1, 'hi');
    ws_read($ws);
    posix_kill(proc_get_status($process)['pid'], $signal);
    expect(ws_read($ws))->toBe([0x8, pack('n', $code)]);
    if (SIGTERM === $signal) {
        for ($deadline = microtime(true) + 5; proc_get_status($process)['running'] && microtime(true) < $deadline;) {
            usleep(20000);
        }
        expect(proc_get_status($process)['running'])->toBeFalse();
    } else {
        expect(accept_request(native_connect($addr), '/')['status'])->toBe(200); // the new worker serves
    }
})->with([
    'shutdown' => [SIGTERM, 1001],
    'reload'   => [SIGHUP, 1012],
]);

it('moves a WebSocket with a bootstrap file: a function, a static method, or a static closure with what it captured', function (string $path, string $prefix) {
    [, $addr] = accept_start('short-lived.php', 1);
    $ws       = ws_connect($addr, $path);
    ws_send($ws, 0x1, 'hi');
    [$type, $reply] = ws_read($ws);
    $worker         = accept_request(native_connect($addr), '/')['body'];
    expect($type)->toBe(0x1)
        ->and($reply)->toStartWith("{$prefix}hi from ")
        ->and(substr($reply, strlen("{$prefix}hi from ")))->not->toBe($worker);
    // The worker's lifecycles go on; the WebSocket stays open
    accept_request(native_connect($addr), '/');
    ws_send($ws, 0x1, 'again');
    expect(ws_read($ws)[1])->toStartWith("{$prefix}again from ");
})->with([
    'a function'      => ['/ws', 'echo '],
    'a static method' => ['/ws-busy', ''],
    'a closure'       => ['/ws-closure', 'closure '],
]);

it('loads a bootstrap file once per WebSocket worker, in the global scope; each file has its own', function () {
    [$process, $addr] = accept_start('short-lived.php', 1);
    $children         = static fn () => count(array_filter(explode("\n", (string) shell_exec('pgrep -P ' . proc_get_status($process)['pid']))));
    expect($children())->toBe(1); // the worker, no WebSocket worker yet
    $boots = [];
    foreach ([1, 2] as $_) {
        $ws = ws_connect($addr, '/ws-boots');
        ws_send($ws, 0x1, 'hi');
        $boots[] = json_decode(ws_read($ws)[1], true);
    }
    expect($boots[0])->toBe([1, $boots[1][1]])
        ->and($boots[1][0])->toBe(1);
    $admin = ws_connect($addr, '/ws-admin');
    ws_send($admin, 0x1, 'hi');
    $reply = ws_read($admin)[1];
    expect($reply)->toStartWith('admin hi from ')
        ->and(substr($reply, 14))->not->toBe((string) $boots[0][1])
        ->and($children())->toBe(3);
});

it('stops a request whose client is gone at its next output, and only that request', function () {
    [, $addr] = accept_start('abort.php', 1);
    $id       = uniqid();
    $marker   = sys_get_temp_dir() . "/swerve-abort-$id";
    $worker   = accept_request(native_connect($addr), '/')['body'];
    $stream   = native_connect($addr);
    fwrite($stream, "GET /stream?id=$id HTTP/1.1\r\nHost: test\r\n\r\n");
    fread($stream, 8192);
    fclose($stream);
    usleep(300000);
    $stopped = (int) file_get_contents($marker);
    usleep(200000);
    expect((int) file_get_contents($marker))->toBe($stopped)
        ->and($stopped)->toBeLessThan(1000)
        ->and(file_exists("$marker-finally"))->toBeFalse()
        ->and(accept_request(native_connect($addr), '/')['body'])->toBe($worker);
    @unlink($marker);
});

it('completes or flushes a response whose client left without an exception in the script: fastcgi_finish_request() and flush() go on', function (string $how) {
    [, $addr, $log] = accept_start('gone-finish.php', 1);
    $id             = uniqid();
    $marker         = sys_get_temp_dir() . "/swerve-gone-finish-$id";
    $worker         = accept_request(native_connect($addr), '/')['body'];
    $stream         = native_connect($addr);
    fwrite($stream, "GET /late?id=$id&how=$how HTTP/1.1\r\nHost: test\r\n\r\n");
    fclose($stream);
    $deadline = microtime(true) + 3;
    while (!file_exists($marker) && microtime(true) < $deadline) {
        usleep(20000);
    }
    $result = @file_get_contents($marker);
    @unlink($marker);
    // after fastcgi_finish_request() connection_aborted() is true; one flush() may still land in
    // the socket's buffer, so the client's leaving shows at a later write, as under php-fpm
    expect($result)->toStartWith('finish' === $how ? 'went on 1' : 'went on ')
        ->and(accept_request(native_connect($addr), '/')['body'])->toBe($worker)
        ->and(file_get_contents($log))->not->toContain('IOException');
})->with(['finish', 'flush']);

it('undoes a request\'s ini_set() for the next request of a swerve.php that loops, and keeps what swerve.php set before its requests, as php-fpm restores ini at a request\'s end', function () {
    [, $addr] = accept_start('ini.php', 1);
    $conn     = native_connect($addr);
    $before   = accept_request($conn, '/')['body'];
    expect(accept_request($conn, '/?set=1')['body'])->toBe($before)
        ->and(accept_request($conn, '/')['body'])->toBe($before)
        ->and(explode(' ', $before)[1])->toBe('7');
});

it('refuses Swerve::upgrade() at the call when the request can\'t be upgraded so', function () {
    [, $addr] = accept_start('upgrade.php', 1);
    $uncaught = accept_request(native_connect($addr), '/ws-uncaught');
    expect($uncaught['status'])->toBe(426)
        ->and($uncaught['body'])->not->toContain('not reached')
        ->and(accept_request(native_connect($addr), '/ws-caught')['body'])->toBe('refused 426')
        ->and(accept_request(native_connect($addr), '/buffered')['body'])->toBe('refused, output buffered')
        ->and(accept_request(native_connect($addr), '/')['body'])->toBe('hello');
});

it('refuses at the call a moving closure that captures what can\'t be serialized, and a bootstrap file that does not exist', function () {
    [, $addr] = accept_start('short-lived.php', 1);
    $handshake = "Upgrade: websocket\r\nConnection: Upgrade\r\nSec-WebSocket-Key: dGhlIHNhbXBsZSBub25jZQ==\r\nSec-WebSocket-Version: 13\r\n";
    expect(accept_request(native_connect($addr), '/ws-resource', $handshake)['body'])->toStartWith('refused: Swerve::upgrade(): the WebSocket moves')
        ->and(accept_request(native_connect($addr), '/ws-nofile', $handshake)['body'])->toStartWith('refused: Swerve::upgrade(): the bootstrap file ');
});

it('runs the PHP file a request names below the static directory, index.php for a directory, and the script for the rest', function () {
    [, $addr] = accept_start('routed.php', 1);
    $get = static fn (string $path) => accept_request(native_connect($addr), $path)['body'];
    expect($get('/wp-login.php?x=1'))->toBe('wp-login.php /wp-login.php /wp-login.php - routed routed')
        ->and($get('/wp-admin/'))->toBe('index.php /wp-admin/index.php /wp-admin/index.php - routed wp-admin')
        ->and($get('/wp-admin/admin-ajax.php/extra/path'))->toBe('admin-ajax.php /wp-admin/admin-ajax.php /wp-admin/admin-ajax.php/extra/path /extra/path routed wp-admin')
        ->and($get('/2026/10/a-post/'))->toBe('index.php /index.php /index.php - routed routed')
        ->and($get('/missing.php'))->toBe('index.php /index.php /index.php - routed routed')
        ->and($get('/.hidden/hook.php'))->toBe('index.php /index.php /index.php - routed routed')
        ->and($get('/wp-admin/../wp-login.php'))->toBe('index.php /index.php /index.php - routed routed')
        ->and($get('/style.css'))->toBe("style\n")
        ->and($get('//wp-login.php'))->toBe('wp-login.php /wp-login.php /wp-login.php - routed routed') // slashes merged, as nginx does
        ->and($get('/wp-admin//admin-ajax.php//x'))->toBe('admin-ajax.php /wp-admin/admin-ajax.php /wp-admin/admin-ajax.php/x /x routed wp-admin');
});

it('serves a directory by its index.php before its index.html, as nginx does (#116)', function () {
    [, $addr] = accept_start('routed.php', 1);
    $get = static fn (string $path) => accept_request(native_connect($addr), $path);
    $moved = $get('/wp-admin');
    expect($get('/')['body'])->toBe('index.php /index.php /index.php - routed routed') // Nextcloud ships an index.html saying PHP is off
        ->and($get('/wp-admin/')['body'])->toBe('index.php /wp-admin/index.php /wp-admin/index.php - routed wp-admin')
        ->and([$moved['status'], $moved['headers']['location'] ?? null])->toBe([301, '/wp-admin/'])
        ->and($get('/docs/')['body'])->toBe("docs\n");
});

it('parses cookies as PHP does: names as sent, values rawurldecoded, the first of a name winning', function () {
    [, $addr] = accept_start('cookies.php', 1);
    // What php -S (PHP's own parser) makes of the same header
    expect(accept_request(native_connect($addr), '/', "Cookie: a.b=1; c[d]=2; e%20f=3; g=x%20y+z; a.b=dup; h=; i\r\n")['body'])
        ->toBe('{"a_b":"1","c":{"d":"2"},"e%20f":"3","g":"x y+z","h":"","i":""}');
});

it('moves every WebSocket of a worker with one bootstrap file to the same WebSocket worker, busy or not', function () {
    [, $addr] = accept_start('short-lived.php', 1);
    $first    = ws_connect($addr, '/ws-busy');
    ws_send($first, 0x1, 'hi');
    $pid = substr(ws_read($first)[1], strlen('hi from '));
    ws_send($first, 0x1, 'block');
    usleep(100000);
    $second = ws_connect($addr, '/ws-busy');
    ws_send($second, 0x1, 'hi');
    expect(ws_read($second)[1])->toBe("hi from $pid")
        ->and(ws_read($first)[1])->toBe("block from $pid");
});

it('closes a moved WebSocket whose handler the bootstrap file does not define, and the others go on', function () {
    [, $addr, $log] = accept_start('short-lived.php', 1);
    $ws             = ws_connect($addr, '/ws');
    ws_send($ws, 0x1, 'hi');
    $pid     = substr(ws_read($ws)[1], strlen('echo hi from '));
    $missing = ws_connect($addr, '/ws-missing');
    expect(ws_read($missing))->toBeNull();
    log_wait($log, '/critical .*ws_no_such_handler, which neither the bootstrap file nor the Composer autoload defines/s', 5);
    ws_send($ws, 0x1, 'again');
    expect(ws_read($ws)[1])->toBe("echo again from $pid");
});

it('logs a bootstrap file that fails, closes its WebSockets, and tries it again a second later', function () {
    [$process, $addr, $log] = accept_start('short-lived.php', 1);
    $ws                     = ws_connect($addr, '/ws-broken');
    expect(ws_read($ws))->toBeNull();
    log_wait($log, '/critical .*bootstrap file .*ws-boot-broken\.php failed: .*the database is down/s', 5);
    log_wait($log, '/exited \(exit 78\)/', 5);
    // Within the second: closed without starting another
    $ws = ws_connect($addr, '/ws-broken');
    expect(ws_read($ws))->toBeNull();
    log_wait($log, '/WebSocket for .*ws-boot-broken\.php is closed: its WebSocket worker failed to start a moment ago/', 5);
    usleep(1100000);
    $ws = ws_connect($addr, '/ws-broken');
    expect(ws_read($ws))->toBeNull()
        ->and(count(log_wait($log, '/ws-boot-broken\.php failed/', 5)))->toBe(2)
        // The other files are not held up
        ->and(ws_read((static function () use ($addr) {
            $ws = ws_connect($addr, '/ws');
            ws_send($ws, 0x1, 'hi');

            return $ws;
        })())[1])->toStartWith('echo hi from ');
});

it('a moved WebSocket that needs code neither its bootstrap file nor the autoload has is fatal: logged, and the WebSocket worker exits; the next starts another', function (string $path) {
    [, $addr, $log] = accept_start('short-lived.php', 1);
    $ws = ws_connect($addr, $path);
    ws_send($ws, 0x1, 'hi');
    do {
        $frame = ws_read($ws); // a 1011, if the callback got to run
    } while (null !== $frame);
    log_wait($log, '/critical .*has what its bootstrap file loads/s', 5);
    // The next WebSocket that moves gets a new WebSocket worker
    $ws = ws_connect($addr, '/ws');
    ws_send($ws, 0x1, 'hi');
    expect(ws_read($ws)[1])->toStartWith('echo hi from ');
})->with([
    'a function of swerve.php'                  => '/ws-function',
    'a captured object of a class of swerve.php' => '/ws-class',
]);

it('ends a response with Connection: close although a coroutine of the request runs on (#98)', function () {
    [, $addr] = accept_start('background.php', 1);
    $file     = temp_path();
    $conn     = native_connect($addr);
    $start    = microtime(true);
    $response = accept_request($conn, '/background?file=' . urlencode($file), "Connection: close\r\n");
    expect($response['body'])->toBe('started')
        ->and(native_closed($conn))->toBeTrue()
        ->and(microtime(true) - $start)->toBeLessThan(0.25); // the coroutine sleeps 0.3 s
});

it('serves the next request on a kept-alive connection while a coroutine of the last one runs on, whose output goes nowhere and whose client is gone (#98)', function () {
    [, $addr] = accept_start('background.php', 1);
    $file     = temp_path();
    $conn     = native_connect($addr);
    $start    = microtime(true);
    expect(accept_request($conn, '/background?file=' . urlencode($file))['body'])->toBe('started')
        ->and(accept_request($conn, '/hello')['body'])->toBe("hello\n")
        ->and(microtime(true) - $start)->toBeLessThan(0.25); // the coroutine sleeps 0.3 s
    usleep(400_000);
    expect(accept_request($conn, '/hello', "Connection: close\r\n")['body'])->toBe("hello\n") // nothing stray
        ->and(native_closed($conn))->toBeTrue();
    $deadline = microtime(true) + 2;
    while ('' === file_get_contents($file)) {
        expect(microtime(true))->toBeLessThan($deadline);
        usleep(20_000);
    }
    expect(file_get_contents($file))->toBe('aborted'); // connection_aborted(): the client is gone for it
});

foreach (['fastcgi_finish_request()' => '/finish', 'a body of its Content-Length' => '/length'] as $what => $route) {
    it("completes a response at $what while the request runs on (#98)", function () use ($route) {
        [, $addr] = accept_start('background.php', 1);
        $file     = temp_path();
        $conn     = native_connect($addr);
        $start    = microtime(true);
        $response = accept_request($conn, "$route?file=" . urlencode($file));
        expect($response['body'])->toBe('early')
            ->and($response['headers']['x-early'] ?? null)->toBe('yes')
            ->and(accept_request($conn, '/hello')['body'])->toBe("hello\n")
            ->and(microtime(true) - $start)->toBeLessThan(0.25); // the request sleeps 0.3 s after
        $deadline = microtime(true) + 2;
        while ('' === file_get_contents($file)) {
            expect(microtime(true))->toBeLessThan($deadline);
            usleep(20_000);
        }
        expect(file_get_contents($file))->toBe('aborted ' . ('/finish' === $route ? 'true' : 'NULL') . ' false')
            ->and(accept_request($conn, '/hello', "Connection: close\r\n")['body'])->toBe("hello\n"); // nothing stray
    });
}

// Tail work: a request's code that runs on after its response ended. It runs to its end in the
// request's pooled coroutine, Scope and frame; when the next request on the connection is served
// is up to swerve.php: one request per run and one after another wait for it, a loop of
// accept() calls doesn't.
foreach (['classic' => true, 'sequential' => true, 'async' => false] as $style => $waits) {
    foreach (['Content-Length' => '/length', 'fastcgi_finish_request()' => '/finish'] as $end => $route) {
        it("runs a request's tail work after its response ended at $end to its end, with the connection's next request " . ($waits ? 'waiting for it' : 'served meanwhile') . " ($style)", function () use ($style, $waits, $route) {
            [, $addr] = accept_start("tail-$style.php", 1);
            $file     = temp_path();
            $conn     = native_connect($addr);
            $start    = microtime(true);
            expect(accept_request($conn, "$route?tag=mine&file=" . urlencode($file))['body'])->toBe('done')
                ->and(microtime(true) - $start)->toBeLessThan(0.25); // the client has it before the tail work's 0.3 s
            expect(accept_request($conn, '/hello')['body'])->toBe("hello\n");
            if ($waits) {
                expect(microtime(true) - $start)->toBeGreaterThan(0.3);
            } else {
                expect(microtime(true) - $start)->toBeLessThan(0.25);
            }
            $deadline = microtime(true) + 2;
            while ('' === file_get_contents($file)) {
                expect(microtime(true))->toBeLessThan($deadline);
                usleep(20_000);
            }
            expect(json_decode(file_get_contents($file)))->toBe(['mine', 1]); // its own request's $_GET, its client gone
        });
    }
}

it('ends a response that has no length and no finish with its script, while a coroutine it started runs on in its request', function () {
    [, $addr] = accept_start('tail-async.php', 1);
    $file     = temp_path();
    $conn     = native_connect($addr);
    $start    = microtime(true);
    expect(accept_request($conn, '/chunked?tag=mine&file=' . urlencode($file))['body'])->toBe('done')
        ->and(accept_request($conn, '/hello')['body'])->toBe("hello\n")
        ->and(microtime(true) - $start)->toBeLessThan(0.25); // the coroutine sleeps 0.3 s
    $deadline = microtime(true) + 2;
    while ('' === file_get_contents($file)) {
        expect(microtime(true))->toBeLessThan($deadline);
        usleep(20_000);
    }
    expect(json_decode(file_get_contents($file)))->toBe(['mine', 1]);
});

it('runs requests one after another in their connection\'s coroutine, with one spare reused, not one coroutine each', function () {
    [, $addr] = accept_start('tail-async.php', 1);
    $conn     = native_connect($addr);
    for ($i = 0; $i < 1000; ++$i) {
        expect(accept_request($conn, '/hello')['body'])->toBe("hello\n");
    }
    expect(accept_request($conn, '/pool')['body'])->toBe('1');
});

it('goes on with the connection in its coroutine after tail work that never suspends, and in a spare one after tail work that does', function () {
    [, $addr] = accept_start('tail-async.php', 1);
    $conn     = native_connect($addr);
    $first    = accept_request($conn, '/busy')['body'];
    expect(accept_request($conn, '/coroutine')['body'])->toBe($first)
        ->and(accept_request($conn, '/moved')['body'])->toBe('0');

    $moves = accept_request($conn, '/moves')['body'];
    expect($moves)->toBe($first);
    $start = microtime(true);
    $next  = accept_request($conn, '/coroutine')['body'];
    expect(microtime(true) - $start)->toBeLessThan(0.15) // not after the 0.2 s tail work
        ->and($next)->not->toBe($moves)
        ->and(accept_request($conn, '/moved')['body'])->toBe('1');

    // Preempted is suspended: the connection doesn't wait for the rest of a long computation
    $busy = accept_request($conn, '/busy?ms=60')['body'];
    expect($busy)->toBe($next)
        ->and(accept_request($conn, '/coroutine')['body'])->not->toBe($busy);
});

it('serves a closure taking the ClientRequest, which writes the response itself', function () {
    [, $addr] = accept_start('client-request.php', 1);
    expect(probe($addr, '/x'))->toBe('client /x');
});

it('sends a PSR-7 response with the headers PHP was told that it does not name, its own winning', function () {
    [, $addr] = accept_start('psr7-output.php', 1);
    $conn = native_connect($addr);
    fwrite($conn, "GET /cookie HTTP/1.1\r\nHost: test\r\nConnection: close\r\n\r\n");
    $response = native_read_response($conn);
    expect([$response['status'], $response['headers']['set-cookie'] ?? null, $response['headers']['content-type'] ?? null, $response['body']])
        ->toBe([202, 'php=set', 'text/plain', 'body']);
});

it('refuses output with echo in a PSR-7 handler: a 500, and the worker goes on', function () {
    [, $addr, $log] = accept_start('psr7-output.php', 1);
    $conn = native_connect($addr);
    fwrite($conn, "GET /echo HTTP/1.1\r\nHost: test\r\nConnection: close\r\n\r\n");
    expect(native_read_response($conn)['status'])->toBe(500);
    expect(log_wait($log, '/Output in a PSR-7 handler/')[0] ?? null)->not->toBeNull();
    expect(probe($addr, '/hello'))->toBe('hello');
});

it('serves static files on connections of their own without limit: none is left behind in the worker, which stays at its connection limit\'s room', function () {
    // An open-file limit of 1024, as in a Docker container: a worker holds at most 960 connections
    // (Lot::connectionLimit()). Each connection that only fetched a file used to stay counted, its
    // coroutine waiting to pass the accept() on, until the 960th: then the worker spun at full CPU
    // and answered nothing more. (A lower limit makes the test fail in the parallel suite: Linux
    // caps the descriptors a user has in flight over Unix sockets at the sender's open-file limit,
    // and every swerve of the suite passes connections so.)
    [, $addr, $log] = accept_start('static-loop.php', 1, wrap: ['prlimit', '--nofile=1024']);
    $bodies         = [];
    for ($i = 0; $i < 1100; ++$i) {
        $conn = native_connect($addr);
        fwrite($conn, "GET /a.txt HTTP/1.1\r\nHost: test\r\nConnection: close\r\n\r\n");
        $bodies[] = $status = native_read_response($conn)['status'] ?? null;
        fclose($conn);
        if (200 !== $status) {
            break; // the worker stopped answering (at about the 960th, before the fix): no need to wait for the rest
        }
    }
    expect($bodies)->toBe(array_fill(0, 1100, 200))
        ->and(accept_request(native_connect($addr), '/app')['body'])->toBe('app')
        ->and(file_get_contents($log))->not->toContain('At the limit');
});

it('serves static files and the application alike on many concurrent kept-alive connections', function () {
    [, $addr, $log] = accept_start('static-loop.php', 1, wrap: ['prlimit', '--nofile=1024']);
    $conns          = [];
    for ($i = 0; $i < 40; ++$i) {
        $conns[$i] = native_connect($addr);
    }
    for ($round = 0; $round < 20; ++$round) {
        foreach ($conns as $i => $conn) {
            fwrite($conn, 0 === ($i + $round) % 3 ? "GET /app HTTP/1.1\r\nHost: test\r\n\r\n" : "GET /a.txt HTTP/1.1\r\nHost: test\r\n\r\n");
        }
        foreach ($conns as $i => $conn) {
            $response = native_read_response($conn);
            expect([$response['status'] ?? null, 0 === ($i + $round) % 3 ? $response['body'] : 'file'])->toBe([200, 0 === ($i + $round) % 3 ? 'app' : 'file']);
        }
    }
    expect(file_get_contents($log))->not->toContain('At the limit');
});

it('keeps serving a kept-alive connection in its worker while swerve.php is between two accept()s, instead of handing it to the master', function () {
    // A connection given to an accept() by another coroutine returns that accept() only later:
    // a kept-alive connection whose next request arrived meanwhile must wait for swerve.php's next
    // accept(), not go back to the master (which costs a round trip and moves it to any worker)
    [, $addr] = accept_start('static-loop.php', 2);
    $conns    = [];
    for ($i = 0; $i < 16; ++$i) {
        $conns[$i] = native_connect($addr);
    }
    $pids = [];
    for ($round = 0; $round < 30; ++$round) {
        foreach ($conns as $conn) {
            fwrite($conn, "GET /pid HTTP/1.1\r\nHost: test\r\n\r\n");
        }
        foreach ($conns as $i => $conn) {
            $pids[$i][native_read_response($conn)['headers']['x-pid'] ?? null] = true;
        }
    }
    expect(array_map('count', $pids))->toBe(array_fill(0, 16, 1));
});

