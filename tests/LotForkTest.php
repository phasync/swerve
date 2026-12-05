<?php

use Psr\Log\AbstractLogger;
use Swerve\Lot\Lot;
use Swerve\Lot\LotClient;

/*
 * The master's Lot in this process, with two workers' channels played by the test, and a fork
 * like the one that starts a worker: the child inherits the master's coroutines, and destroys
 * them as it exits. Which of them first varies: what it would do with A's connection is either
 * sending it to B, or logging that A ended before it took it.
 */

it('leaves the master\'s connections alone in a worker forked while one waits to be taken', function () {
    $logged = temp_path();
    $logger = new class($logged) extends AbstractLogger {
        public function __construct(private string $file) {}

        public function log($level, \Stringable|string $message, array $context = []): void
        {
            file_put_contents($this->file, getmypid() . " $message\n", FILE_APPEND);
        }
    };
    set_error_handler(static fn (): bool => true); // Lot::run()'s @stream_socket_accept() as the listener runs dry
    try {
        $toB = phasync::run(function () use ($logger) {
            $listener  = stream_socket_server('tcp://127.0.0.1:0');
            $lot       = new Lot($listener, $logger);
            [$mA, $wA] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_SEQPACKET, 0);
            [$mB, $wB] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_SEQPACKET, 0);
            [$sA, $sB] = [socket_import_stream($wA), socket_import_stream($wB)];
            phasync::go(fn () => $lot->serve($mA));
            phasync::go(fn () => $lot->serve($mB));
            phasync::go(fn () => $lot->run());
            try {
                LotClient::send($sA, 'N');
                phasync::sleep(0.05);
                $client = stream_socket_client('tcp://' . stream_socket_get_name($listener, false));
                fwrite($client, "GET / HTTP/1.1\r\nHost: test\r\n\r\n");
                phasync::readable($wA, 2);
                expect(LotClient::receive($wA, $sA, 64)[0])->toStartWith('C'); // sent to A, not taken yet
                LotClient::send($sB, 'N');
                phasync::sleep(0.05);
                $pid = pcntl_fork();
                if (0 === $pid) {
                    exit(0);
                }
                for ($t = microtime(true); 0 === pcntl_waitpid($pid, $status, WNOHANG) && microtime(true) - $t < 5;) {
                    phasync::sleep(0.02);
                }
                try {
                    phasync::readable($wB, 0.3);

                    return LotClient::receive($wB, $sB, 64)[0];
                } catch (phasync\TimeoutException) {
                    return null;
                } finally {
                    LotClient::send($sA, 'A'); // A takes it: the master is fine with that
                    phasync::sleep(0.05);
                }
            } finally {
                $lot->shutdown();
                fclose($wA);
                fclose($wB);
            }
        });
    } finally {
        restore_error_handler();
    }
    expect(@file_get_contents($logged) ?: '')->toBe('') // the child did nothing with them
        ->and($toB)->toBeNull();
});
