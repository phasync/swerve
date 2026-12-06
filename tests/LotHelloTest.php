<?php

use Swerve\Lot\LotClient;

/*
 * A worker acknowledges a connection ('A') only to a master that said it takes them, in its answer
 * to 'H'. A reload starts workers that load swerve's code anew, so after an upgrade in place a
 * worker may be newer than its master: a master from before 'A' failed on it, and the server
 * stopped ("A worker sent 'A'").
 */

/** The letters the worker sends after the master's $answer to its 'H', a connection sent before it. */
function worker_letters_after(string $answer): array
{
    [$master, $worker] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_SEQPACKET, 0);
    $process = track_group(proc_open(
        ['setsid', PHP_BINARY, ...ext_flags(), __DIR__ . '/Fixtures/lot-hello.php'],
        [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w'], 3 => $worker],
        $pipes,
    ));
    fclose($worker);
    $socket = socket_import_stream($master);
    $next   = static function (float $timeout) use ($master, $socket): ?string {
        $r = [$master];
        $w = $e = null;
        return stream_select($r, $w, $e, 0, (int) ($timeout * 1e6)) ? (LotClient::receive($master, $socket, 64)[0] ?? null) : null;
    };
    expect($next(5))->toBe('HA');   // it says it acknowledges
    [$client, $server] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, 0);
    LotClient::send($socket, 'C', $server);   // sent to the lifecycle before, as the master may have
    LotClient::send($socket, $answer);
    $letters = [];
    while (null !== $letter = $next(1)) {
        $letters[] = $letter;
    }
    usleep(100000);                          // its output, if it got that far
    proc_terminate($process, SIGKILL);       // a worker that waits on forever fails the test, not hangs it
    $out = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
    proc_close($process);

    return [$letters, $out];
}

it('acknowledges to a master that takes acknowledgements', function () {
    [$letters, $out] = worker_letters_after('hA');
    expect(in_array('A', $letters, true))->toBeTrue($out)->and($out)->toContain('running');
});

it('sends no acknowledgement to a master from before them', function () {
    [$letters, $out] = worker_letters_after('h');
    expect(in_array('A', $letters, true))->toBeFalse($out)->and($out)->toContain('running');
});

it('acknowledges what it hands back when it stops at once, to a master that takes acknowledgements', function () {
    [$letters, $out] = worker_letters_after('sA');
    expect(array_slice($letters, 0, 2))->toBe(['A', 'R'], $out)->and($out)->toContain('stopping');
});
