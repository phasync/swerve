<?php

use Psr\Log\AbstractLogger;
use Swerve\Lot\Lot;
use Swerve\Lot\LotClient;

/*
 * A downgrade in place under a running master: a reload starts workers from before 'A', which
 * greet with a plain 'H', wait for exactly 'h' or 's', and never acknowledge a connection. The
 * master answers them as before 'A' and keeps nothing for them: a connection such a worker took is
 * not handed to another worker when it ends. Played here with the worker channels in the test.
 */

/** Runs $test(Lot, listener address, fn(): array{resource, Socket} a new worker channel) in the master's loop. */
function lot_with_workers(Closure $test): mixed
{
    set_error_handler(static fn (): bool => true); // Lot::run()'s @stream_socket_accept() as the listener runs dry
    try {
        return phasync::run(function () use ($test) {
            $logger   = new class extends AbstractLogger { public function log($level, \Stringable|string $message, array $context = []): void {} };
            $listener = stream_socket_server('tcp://127.0.0.1:0');
            $lot      = new Lot($listener, $logger);
            $workers  = [];
            phasync::go(fn () => $lot->run());
            $worker = function () use ($lot, &$workers) {
                [$m, $w] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_SEQPACKET, 0);
                phasync::go(fn () => $lot->serve($m));
                return $workers[] = [$w, socket_import_stream($w)];
            };
            try {
                return $test($lot, stream_socket_get_name($listener, false), $worker);
            } finally {
                $lot->shutdown();
                foreach ($workers as [$w]) {
                    is_resource($w) && fclose($w);
                }
            }
        });
    } finally {
        restore_error_handler();
    }
}

function lot_next($w, Socket $s, float $timeout): ?string
{
    try {
        phasync::readable($w, $timeout);
    } catch (phasync\TimeoutException) {
        return null;
    }
    return LotClient::receive($w, $s, 64)[0] ?? null;
}

it('answers a worker from before acknowledgements exactly as then: plain h, where a newer one gets hA', function () {
    [$old, $new] = lot_with_workers(function ($lot, $addr, $worker) {
        [$wOld, $sOld] = $worker();
        [$wNew, $sNew] = $worker();
        LotClient::send($sOld, 'H');
        LotClient::send($sNew, 'HA');
        return [lot_next($wOld, $sOld, 2), lot_next($wNew, $sNew, 2)];
    });
    // Regression: 'hA' to a worker from before 'A' left it waiting for 'h' forever
    expect($old)->toBe('h')->and($new)->toBe('hA');
});

it('does not hand a connection that a worker from before acknowledgements took to another worker when it ends', function () {
    $toB = lot_with_workers(function ($lot, $addr, $worker) {
        [$wOld, $sOld] = $worker();
        [$wB, $sB]     = $worker();
        LotClient::send($sOld, 'H');
        expect(lot_next($wOld, $sOld, 2))->toBe('h');
        LotClient::send($sOld, 'N');
        phasync::sleep(0.05);
        $client = stream_socket_client("tcp://$addr");
        fwrite($client, "GET / HTTP/1.1\r\nHost: test\r\n\r\n");
        expect(lot_next($wOld, $sOld, 2))->toStartWith('C');   // it took it, and will never say so
        fclose($wOld);                                           // and ends
        LotClient::send($sB, 'HA');
        expect(lot_next($wB, $sB, 2))->toBe('hA');
        LotClient::send($sB, 'N');
        return lot_next($wB, $sB, 0.5);
    });
    expect($toB)->toBeNull();   // the old worker served it: B does not get it a second time
});

it('still hands a newer worker\'s unacknowledged connection to another worker when it ends', function () {
    $toB = lot_with_workers(function ($lot, $addr, $worker) {
        [$wA, $sA] = $worker();
        [$wB, $sB] = $worker();
        LotClient::send($sA, 'HA');
        expect(lot_next($wA, $sA, 2))->toBe('hA');
        LotClient::send($sA, 'N');
        phasync::sleep(0.05);
        $client = stream_socket_client("tcp://$addr");
        fwrite($client, "GET / HTTP/1.1\r\nHost: test\r\n\r\n");
        expect(lot_next($wA, $sA, 2))->toStartWith('C');
        fclose($wA);                                             // dies before it says 'A'
        LotClient::send($sB, 'HA');
        lot_next($wB, $sB, 2);
        LotClient::send($sB, 'N');
        return lot_next($wB, $sB, 2);
    });
    expect($toB)->toStartWith('C');
});
