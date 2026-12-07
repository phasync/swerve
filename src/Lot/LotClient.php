<?php

namespace Swerve\Lot;

use phasync;
use phasync\CancelledException;
use phasync\IOException;
use phasync\Net\StreamDuplex;
use phasync\TimeoutException;
use Swerve\Accepted;
use Swerve\ClientRequest;
use Swerve\Http\HttpClientRequest;
use Swerve\Http\HttpConnection;
use Swerve\StaticFiles;
use Swerve\Swerve;
use Swerve\StopReason;
use Swerve\UpgradeException;
use Swerve\Util\Topics;
use Swerve\WorkerStoppingException;
use Swerve\Util\ObjectPoolTrait;

/**
 * A worker's side of the master's {@see Lot}, over the SEQPACKET socket the master passed as
 * file descriptor 3, which stays open across the worker's lifecycles (run_next()).
 *
 * Packets, a letter each (and bytes, see 'P'), a connection riding along as SCM_RIGHTS:
 *
 * - worker 'H': a lifecycle starts. The master forgets the ask of the one before and answers
 *   'h', after any connection it sent to that one: those are this lifecycle's to serve; or 's'
 *   when the worker is stopping: it exits without running the application. A worker that sends
 *   'A' says so in its hello ('HA'), and a master that takes 'A' says so in its answer ('hA',
 *   'sA'): each side uses 'A' only with one that said it does. A worker started by a reload loads
 *   swerve's code anew, so after an upgrade in place it may be newer than its master (one from
 *   before 'A' fails on it), and after a downgrade older (one from before 'A' waits for exactly
 *   'h' or 's', and never acknowledges: the master lets go of what it sends it, as it did then).
 * - worker 'N': next, please. The master answers 'C' with a connection that has a request
 *   waiting, as soon as it has one; or 'S' (the server shuts down) or 'L' (a reload replaces
 *   this worker): the worker stops, see {@see LotClient::stop()}.
 * - worker 'A': the oldest 'C' not answered yet is taken. Until then the master keeps the
 *   connection too, and hands it to another worker if this one dies first.
 * - worker 'R' + connection: back, kept alive, with its next request waiting.
 * - worker 'P' + the bytes read of its next request + connection: back, its next request read
 *   here already (pipelined): the master gives the bytes along with it, after its 'C'.
 * - worker 'B' + connection: back, kept alive and idle: the lifecycle ended before its next request.
 * - worker 'U': a request of this lifecycle runs an upgrade, and may hold the worker (one accept()
 *   per run) without asking: the master sends it 'S' or 'L' at once when it is to stop.
 *
 * And to the master, over the socket on file descriptor 4, which belongs to the worker's slot (see
 * {@see Supervisor}): the master hands it to the slot's WebSocket worker for the bootstrap file.
 *
 * - worker 'W' + the bootstrap file + "\0" + what moves (see {@see WebSocketWorker}) + connection:
 *   an open WebSocket, its `101` sent.
 *
 * @internal
 */
final class LotClient
{
    private const FD = 3;

    /** The socket the slot's WebSockets move over. */
    private const WEBSOCKETS_FD = 4;

    /** The largest handler and state that move to a WebSocket worker, serialized: one packet. */
    public const MAX_MOVE = 131072;

    /** Requests in a row this worker serves on a connection; then it goes back to the master. */
    private const KEEP_LIMIT = 1_000_000;

    /** Seconds a kept-alive connection may wait for its next request (as in Node). */
    private const KEEP_ALIVE_TIMEOUT = 5.0;

    private static ?self $instance = null;

    /** @var resource */
    private $channel;

    private \Socket $socket;

    /** @var \WeakMap<Accepted, \Fiber> the requests whose handler runs an upgrade, and the coroutine it runs in */
    private \WeakMap $upgraded;

    /** The master knows ('U') that a request of this lifecycle runs an upgrade. */
    private bool $toldUpgrading = false;

    /** @var resource|null the slot's socket WebSockets move over */
    private $moves;

    /** @var list<array{0: resource, 1: string}> from the master, with a request waiting, not yet served here, and what was read of it already */
    private array $stash = [];

    /** @var list<Offer> served here, with their next request waiting, for the next accept() */
    private array $ready = [];

    /** @var array<int, resource> being served, by resource id */
    private array $busy = [];

    /**
     * @var array<int, array{HttpConnection, \Fiber}> each connection's HttpConnection and
     *                                                coroutine, while it runs, by resource id
     */
    private array $connections = [];

    /** @var array<int, resource> kept alive, waiting for their next request, by resource id */
    private array $idle = [];

    /**
     * @var list<Accepted> requests waiting for a connection, oldest first: accept() calls, and
     *                     requests whose connection served static files only (those don't use up
     *                     the accept()), see dispatch()
     */
    private array $waiting = [];

    /**
     * accept() calls running, including one whose request dispatch() just gave a connection
     * and that has not returned yet: swerve.php's loop calls the next accept() as it returns, so
     * a kept-alive connection whose next request arrives meanwhile waits here for it, instead of
     * going back to the master and coming back again.
     */
    private int $accepting = 0;

    /**
     * display_errors as the worker's swerve.php will have it once it asks for its first request:
     * inc/worker.php turns it off until then when errors are logged to stderr anyway, so an error
     * as swerve.php starts is printed once, not twice. Null: nothing to restore.
     */
    public static ?string $displayErrors = null;

    /** An 'N' is unanswered. */
    private bool $asking = false;

    /** The service receiving the master's answers, while one runs. */
    private ?\Fiber $reader = null;

    /** See Lot::connectionLimit(). */
    private readonly int $max;

    /** @var array<int, true> kept-alive connections closed to make room, by resource id, see reclaim() */
    private array $reclaimed = [];

    /** Connections closed to make room since the last warning of it. */
    private int $reclaimedCount = 0;

    /** When the last warning that the limit was reached was logged. */
    private float $shortLogged = 0;

    /** Whether the master takes 'A' for the connections it sends, as its answer to 'H' said. */
    private bool $acks = false;

    /** Why this worker stops, once the master said so. */
    private ?StopReason $stopping = null;

    /** @var \WeakMap<Accepted, true> requests that got a connection, see stop() */
    private \WeakMap $started;

    /** Seconds the coroutines still running have to clean up once the worker's requests ended. */
    private const STOP_WINDOW = 1.0;

    /** This lifecycle's client: one per lifecycle, since run_next() resets the statics. */
    public static function get(): self
    {
        return self::$instance ??= new self();
    }

    private function __construct()
    {
        $channel = @\fopen('php://fd/' . self::FD, 'r+');
        $socket  = false === $channel ? false : @\socket_import_stream($channel);
        if (false === $socket) {
            throw new \LogicException('Swerve::accept() serves requests in a worker that swerve started: run the application with `swerve`');
        }
        $this->channel  = $channel;
        $this->socket   = $socket;
        // Opened here, outside any request: php://fd is the CLI SAPI's, not sapi()'s
        $moves          = @\fopen('php://fd/' . self::WEBSOCKETS_FD, 'r+');
        $this->moves    = false === $moves ? null : $moves;
        $this->started  = new \WeakMap();
        $this->upgraded = new \WeakMap();
        $this->max      = Lot::connectionLimit();
    }

    /**
     * Greet the master as this lifecycle starts: false when the worker is stopping, and must exit
     * without running the application.
     */
    public function hello(): bool
    {
        self::send($this->socket, 'HA');   // 'A': this worker acknowledges what it takes
        // Before the answer: what the master sent the lifecycle before, a connection to serve, or
        // the stop that its ask got; taken once the answer says whether the master takes 'A'
        $early = 0;
        while (true) {
            [$type, $conn] = $this->receiveOrFail();
            if ('C' === $type[0]) {
                $this->stash[] = [\socket_export_stream($conn), \substr($type, 1)];
                ++$early;
            } elseif (null === $conn && ('h' === $type[0] || 's' === $type[0])) {
                break;
            }
        }
        $this->acks = 'A' === ($type[1] ?? '');
        for (; $this->acks && $early > 0; --$early) {
            self::send($this->socket, 'A');
        }
        if ('s' === $type[0]) {
            foreach ($this->stash as [$conn, $read]) {
                $this->giveBack($conn, '' === $read ? 'R' : "P$read");
            }
            $this->stash = [];

            return false;
        }
        // Registered from a shutdown function, so it runs after the application's
        \register_shutdown_function(fn () => \register_shutdown_function($this->shutdown(...)));

        return true;
    }

    /**
     * Serve the next request with $handler: on a connection served here whose next request
     * arrived, else on one from the master. Waits for one asynchronously.
     *
     * @param \Closure(\Swerve\ClientRequest): void $handler
     */
    public function accept(\Closure $handler, ?StaticFiles $files): Accepted
    {
        if (null !== $this->stopping) {
            throw new WorkerStoppingException($this->stopping);
        }
        $request         = new Accepted($handler, $files);
        $this->waiting[] = $request;
        ++$this->accepting;
        try {
            $this->dispatch();
            while (\in_array($request, $this->waiting, true)) {
                phasync::awaitFlag($this); // dispatch() gave a request a connection, or stop() failed them
            }
        } finally {
            --$this->accepting;
        }
        if (!isset($this->started[$request])) {
            throw new WorkerStoppingException($this->stopping);
        }

        return $request;
    }

    /**
     * Move $client's connection, its `101` sent, to the WebSocket worker for $bootstrap, with
     * $moving (serialized); the request ends here, without closing it.
     */
    public function moveWebSocket(HttpClientRequest $client, string $bootstrap, string $moving): void
    {
        foreach ($this->connections as $id => [$http]) {
            if ($http->current() === $client) {
                break;
            }
        }
        // The client waits for the 101 before it writes (RFC 6455, 4.1): bytes read already broke
        // that, and can't go along: the connection closes
        if ($http->bufferEmpty()) {
            if (null === $this->moves) {
                throw new \LogicException('No WebSocket worker to move the connection to: run the application with `swerve`');
            }
            try {
                self::send(\socket_import_stream($this->moves), "W$bootstrap\0$moving", $this->busy[$id]);
            } catch (\RuntimeException $e) {
                throw new \RuntimeException('Moving a WebSocket to the WebSocket worker failed', 0, $e);
            }
        }
        $client->moved();
    }

    /**
     * Give the waiting requests connections, oldest first: one served here whose next request
     * arrived, else one from the master. When none is left, ask the master for the next: below
     * the connection limit at once, at it once a connection waiting on its client was closed to
     * make room (reclaim()), else when a connection ends, which calls this again. Called whenever
     * one of those changes; it never waits.
     */
    private function dispatch(): void
    {
        while ([] !== $this->waiting && null === $this->stopping) {
            if ([] !== $this->ready) {
                $request                          = \array_shift($this->waiting);
                $offer                            = \array_shift($this->ready);
                $this->busy[(int) $offer->stream] = $offer->stream;
                $offer->request                   = $request;
                $this->started[$request]          = true;
                phasync::raiseFlag($offer);
            } elseif ([] !== $this->stash) {
                $request                   = \array_shift($this->waiting);
                [$stream, $read]           = \array_shift($this->stash);
                $this->busy[(int) $stream] = $stream;
                $this->started[$request]   = true;
                phasync::service($this->connection(...), $stream, $request, null, null, 0, $read);
            } else {
                $this->ask();
                break;
            }
        }
        phasync::raiseFlag($this); // the accept() calls look whether theirs got a connection
    }

    /** Ask the master for the next connection with a request waiting, unless asked already, or at the limit with no room to make. */
    private function ask(): void
    {
        if ($this->asking || (\count($this->connections) + \count($this->stash) >= $this->max && !$this->reclaim())) {
            return;
        }
        // The reader first: a service runs at once, and one started after the 'N' could take
        // the answer before it is asked for
        $this->reader ??= phasync::service($this->read(...));
        if (null !== self::$displayErrors) {
            \ini_set('display_errors', self::$displayErrors);
            self::$displayErrors = null;
        }
        self::send($this->socket, 'N');
        $this->asking = true;
    }

    /**
     * A connection's coroutine, for as long as the connection is in this worker. It serves
     * static files for as long as the client has its next request written, and the first other
     * request with the accept()'s application; static files don't use up the accept(), which
     * goes on with another connection when this one goes idle or closes after files only. Once
     * the application's response ended it waits for the next request, and serves that too when
     * an accept() waits for one; else the connection goes back to the master with its request
     * waiting. When the request's code runs on (tail work) and suspends, a spare coroutine goes
     * on with the connection from there ($resume), and this one ends with the request.
     *
     * @param resource $stream
     */
    private function connection($stream, Accepted $request, ?HttpConnection $http = null, ?HttpClientRequest $resume = null, int $served = 0, string $read = ''): void
    {
        $id = (int) $stream;
        if (null === $http) {
            $http = new HttpConnection(new StreamDuplex($stream), $request->handler, Swerve::log(), null);
            $http->prepend($read); // what another worker read of its request
        }
        $this->connections[$id] = [$http, \Fiber::getCurrent()];
        $outcome                = self::ENDED;
        try {
            $outcome = $this->serveConnection($stream, $http, $request, $resume, $served);
        } finally {
            if (self::MOVED !== $outcome) {
                unset($this->connections[$id]);
            }
        }
        if (HttpConnection::$exiting) {
            return;
        }
        if (self::FILES_ONLY === $outcome) {
            // The request is not used up: it waits for another connection, ahead of the accept()
            // calls (it is older), without a coroutine waiting for it
            if (null === $this->stopping) {
                \array_unshift($this->waiting, $request);
            } else {
                $request->fail(new WorkerStoppingException($this->stopping));
                $request->done();
            }
        }
        if (self::MOVED !== $outcome) {
            $this->dispatch(); // a connection ended: room below the limit, or a request to serve
        }
    }

    /** serveConnection(): the connection went on in another coroutine. */
    private const MOVED = 1;

    /** serveConnection(): the connection ended here (closed, handed back, or the lifecycle ends). */
    private const ENDED = 0;

    /** serveConnection(): the connection served static files only, and is gone: its request still waits for one. */
    private const FILES_ONLY = 2;

    /**
     * How the connection left this coroutine: MOVED, ENDED or FILES_ONLY.
     *
     * @param resource $stream
     */
    private function serveConnection($stream, HttpConnection $http, Accepted $request, ?HttpClientRequest $resume, int $served): int
    {
        $id          = (int) $stream;
        $for         = null;
        $application = false;
        while (true) {
            if ($for !== $request) {
                // The application's handler, which notes that the request was not a file; the
                // request is done when its code ended, tail work included
                $lot           = $this;
                $http->handler = static function (ClientRequest $client) use ($request, &$application, $lot): void {
                    $application = true;
                    if ($client instanceof HttpClientRequest) {
                        $client->onEnd     = $request->done(...);
                        $client->onUpgrade = static fn () => $lot->upgrading($request);
                    }
                    try {
                        ($request->handler)($client);
                    } catch (UpgradeException $e) {
                        throw $e; // the client's fault, answered: not the application's
                    } catch (\Throwable $e) {
                        $request->fail($e); // for whoever awaits the request; the 500 and the log as always
                        throw $e;
                    }
                };
                $http->files  = $request->files;
                $http->onMove = function (HttpClientRequest $client) use ($stream, $request, $http, &$served): void {
                    $this->connection($stream, $request, $http, $client, $served);
                };
                $for          = $request;
            }
            $application = null !== $resume;
            $open        = $http->serve(one: true, resume: $resume);
            $resume      = null;
            if (null === $open) {
                return self::MOVED;
            }
            unset($this->busy[$id]);
            if (!$application) {
                // A static file doesn't use up the accept(): it goes on with this connection's next
                // request if the client has written it, else with another connection
                if ($open && ++$served < self::KEEP_LIMIT && $http->pending()) {
                    $this->busy[$id] = $stream;

                    continue;
                }
                if ($open) {
                    $this->handBack($http, $stream);
                }
                return self::FILES_ONLY;
            }
            if (!$open) {
                return self::ENDED; // closed
            }
            if (!$http->bufferEmpty()) {
                // The next request is read already (pipelined): only this worker can serve it
                $this->ready[] = $offer = Offer::take($stream, $http);
                $this->dispatch();
                try {
                    while (null === $offer->request) {
                        phasync::awaitFlag($offer); // dispatch() may have given it a request already: a flag raised before the wait is not seen
                    }
                } catch (CancelledException) {
                    return self::ENDED; // the lifecycle ends: shutdown() closes it
                }
                $request = $offer->request;
                $offer->returnToPool();

                continue;
            }
            $this->idle[$id] = $stream;
            try {
                phasync::readable($stream, self::KEEP_ALIVE_TIMEOUT);
            } catch (CancelledException) {
                if (isset($this->reclaimed[$id])) {
                    unset($this->reclaimed[$id], $this->idle[$id]);
                    \fclose($stream);
                }

                return self::ENDED; // else the lifecycle ends: shutdown() hands it back
            } catch (IOException|TimeoutException) {
                unset($this->idle[$id]);
                \fclose($stream);

                return self::ENDED;
            }
            unset($this->idle[$id]);
            if ('' === \stream_socket_recvfrom($stream, 1, \STREAM_PEEK)) {
                \fclose($stream); // readable because the client closed it

                return self::ENDED;
            }
            if (++$served >= self::KEEP_LIMIT || ([] === $this->waiting && 0 === $this->accepting)) {
                $this->giveBack($stream, 'R');

                return self::ENDED;
            }
            $this->ready[] = $offer = Offer::take($stream, null);
            $this->dispatch();
            try {
                while (null === $offer->request) {
                    phasync::awaitFlag($offer); // as above
                }
            } catch (CancelledException) {
                return self::ENDED; // the lifecycle ends: shutdown() hands it back
            }
            $request = $offer->request;
            $offer->returnToPool();
        }
    }

    /**
     * At the limit, close a connection that waits on its client, as nginx reuses its idle
     * keep-alive connections when it runs short: else a client holding connections, which costs
     * it almost nothing, locks everyone else out. The first found of: those answered already
     * (lingering before the close, or skipping an unread body), those reading a request head,
     * the kept-alive ones, and last those waiting for more of a request body. Upgraded
     * connections are never closed to make room. False when none waits on its client.
     */
    private function reclaim(): bool
    {
        $closed = false;
        foreach ([HttpConnection::ANSWERED, HttpConnection::NEW, HttpConnection::KEPT_ALIVE, HttpConnection::BODY] as $state) {
            if (HttpConnection::KEPT_ALIVE === $state) {
                foreach ($this->idle as $id => $_) {
                    if (!isset($this->reclaimed[$id])) {
                        $this->reclaimed[$id] = true;
                        phasync::cancel($this->connections[$id][1]); // its coroutine closes it
                        $closed = true;
                        break 2;
                    }
                }

                continue;
            }
            foreach ($this->connections as [$http]) {
                if ($http->reclaim($state)) {
                    $closed = true;
                    break 2;
                }
            }
        }
        if ($closed) {
            ++$this->reclaimedCount;
        }
        $now = \microtime(true);
        if ($now - $this->shortLogged >= 60) {
            $this->shortLogged = $now;
            Swerve::log()->warning('At the limit of {max} connections in a worker; {n} waiting on their clients closed to make room since the last warning; raise the open-file limit (ulimit -n) or add workers', ['max' => $this->max, 'n' => $this->reclaimedCount]);
            $this->reclaimedCount = 0;
        }

        return $closed;
    }

    /**
     * Once swerve.php ended, in the lifecycle's main coroutine: when the worker stops, wait for the
     * requests that got a connection to end; then the Swerve::onShutdown() callbacks run, and
     * every coroutine still running (an upgraded connection, work in the background) gets a
     * WorkerStoppingException, and STOP_WINDOW seconds to end. The lifecycle ends, and the master
     * answers the next one's hello with 's'. Nothing to do while the worker does not stop.
     */
    public function drain(): void
    {
        if (null === $this->stopping) {
            return;
        }
        // Requests that upgraded run on until the stop closes their connections
        foreach ($this->started as $request => $_) {
            $request->awaitSettled();
        }
        if (!Topics::$closed) {
            Topics::drain($this->stopping);
        }
        if (phasync::shutdown(self::STOP_WINDOW, new WorkerStoppingException($this->stopping)) > 0) {
            exit(0); // what did not end is dropped
        }
    }

    /** The master's answers to 'N': connections with a request waiting, or the stop. */
    private function read(): void
    {
        try {
            while (true) {
                $msg = self::receive($this->channel, $this->socket, self::MAX_MOVE);
                if (null === $msg) {
                    $this->stop(StopReason::Shutdown); // the master is gone

                    return;
                }
                [$type, $conn] = $msg;
                $this->asking  = false;
                if ('S' === $type || 'L' === $type) {
                    $this->stop('S' === $type ? StopReason::Shutdown : StopReason::Reload);

                    return;
                }
                if ('C' !== $type[0] || null === $conn) {
                    throw new \UnexpectedValueException("The master answered '$type[0]' to a worker's ask");
                }
                $this->stash[] = [\socket_export_stream($conn), \substr($type, 1)];
                $this->acks && self::send($this->socket, 'A'); // taken: the master lets go of it
                $this->dispatch();
            }
        } finally {
            $this->reader = null;
        }
    }

    /**
     * The worker stops: accept() throws a WorkerStoppingException, and so does any accept()
     * waiting; the connections waiting for their next request go back to the master. swerve.php
     * ends, and drain() finishes the lifecycle.
     */
    private function stop(StopReason $reason): void
    {
        $this->stopping = $reason;
        foreach ($this->waiting as $request) {
            $request->fail(new WorkerStoppingException($reason));
            $request->done();
        }
        $this->waiting = [];
        phasync::raiseFlag($this);
        foreach ($this->idle as $id => $conn) {
            if (isset($this->reclaimed[$id])) {
                continue; // closed already
            }
            phasync::cancel($this->connections[$id][1]);
            $this->giveBack($conn, 'B');
        }
        foreach ($this->ready as $offer) {
            phasync::cancel($this->connections[(int) $offer->stream][1]);
            $this->offerBack($offer);
        }
        foreach ($this->stash as [$conn, $read]) {
            $this->giveBack($conn, '' === $read ? 'R' : "P$read");
        }
        $this->idle = $this->ready = $this->stash = [];
        if (0 < \count($this->upgraded)) {
            phasync::go($this->stopUpgrades(...));
        }
    }

    /**
     * $request's handler runs an upgrade in this coroutine, for as long as its connection is open:
     * the master is told once per lifecycle, so it tells this worker to stop although it does not ask.
     */
    public function upgrading(Accepted $request): void
    {
        $request->upgraded();
        $this->upgraded[$request] = \Fiber::getCurrent();
        if (!$this->toldUpgrading) {
            $this->toldUpgrading = true;
            self::send($this->socket, 'U');
        }
    }

    /**
     * The worker stops with requests that run an upgrade, which may be what swerve.php awaits (one
     * accept() per run): once the others are done, the drain begins, and their connections get
     * the WorkerStoppingException, as in drain().
     */
    private function stopUpgrades(): void
    {
        foreach ($this->started as $request => $_) {
            $request->awaitSettled();
        }
        if (!Topics::$closed) {
            Topics::drain($this->stopping);
        }
        foreach ($this->upgraded as $request => $fiber) {
            if (!$request->isReady() && !$fiber->isTerminated()) {
                phasync::cancel($fiber, new WorkerStoppingException($this->stopping));
            }
        }
    }

    /**
     * The lifecycle ends, after the application's shutdown functions: kept-alive and unserved
     * connections go back to the master. A request that ended the lifecycle with exit() has its
     * response finished, as under php-fpm, and its connection goes back too when it is clean.
     * Others still being served (cut short) are closed.
     */
    private function shutdown(): void
    {
        foreach ($this->busy as $id => $conn) {
            $http    = $this->connections[$id][0] ?? null;
            $request = $http?->current();
            // exit() unwound the connection's coroutine, in the request it ended, before its
            // response ended; the others are suspended
            if (null === $request || !$this->connections[$id][1]->isTerminated()) {
                continue;
            }
            try {
                $open = phasync::run($request->complete(...));
            } catch (\Throwable) {
                $open = false;
            }
            unset($this->busy[$id]);
            if ($open) {
                $this->handBack($http, $conn);
            } else {
                \fclose($conn);
            }
        }
        foreach ($this->idle as $conn) {
            $this->giveBack($conn, 'B');
        }
        foreach ($this->ready as $offer) {
            $this->offerBack($offer);
        }
        foreach ($this->stash as [$conn, $read]) {
            $this->giveBack($conn, '' === $read ? 'R' : "P$read");
        }
        foreach ($this->busy as $conn) {
            \fclose($conn);
        }
        $this->idle = $this->ready = $this->stash = $this->busy = [];
    }

    /**
     * Hand a kept-alive connection back to the master: 'R' with its next request waiting, 'B'
     * idle, for the master to wait on, 'P' + what was read of its next request.
     *
     * @param resource $conn
     */
    private function giveBack($conn, string $message): void
    {
        self::send($this->socket, $message, $conn);
        \fclose($conn);
    }

    /**
     * A kept-alive connection leaves this worker: back to the master, 'R' with its next request
     * waiting, 'B' idle, or 'P' with what was read of its next request here (pipelined); closed
     * when that is more than a packet carries.
     *
     * @param resource $conn
     */
    private function handBack(HttpConnection $http, $conn): void
    {
        if ($http->bufferEmpty()) {
            $this->giveBack($conn, $http->io->pending() ? 'R' : 'B');
        } elseif (\strlen($read = $http->unread()) < self::MAX_MOVE) {
            $this->giveBack($conn, "P$read");
        } else {
            \fclose($conn);
        }
    }

    /** A connection waiting for an accept() goes back to the master, with what was read of it. */
    private function offerBack(Offer $offer): void
    {
        if (null === $offer->buffered) {
            $this->giveBack($offer->stream, 'R');
        } else {
            $this->handBack($offer->buffered, $offer->stream);
        }
    }

    /** @return array{0: string, 1: ?\Socket} */
    private function receiveOrFail(): array
    {
        return self::receive($this->channel, $this->socket, self::MAX_MOVE) ?? throw new \RuntimeException('The swerve master is gone');
    }

    /** @param resource|\Socket|null $conn */
    public static function send(\Socket $to, string $type, $conn = null): void
    {
        $message = ['iov' => [$type]];
        if ($conn instanceof \Socket) {
            // As a stream: for a Socket object, socket_sendmsg() sent fd 0 instead of the socket's
            // until PHP 8.4.24 and 8.5.9, and still does on 8.3 (php-src e463914)
            $conn = \socket_export_stream($conn);
        }
        if (null !== $conn) {
            $message['control'] = [['level' => \SOL_SOCKET, 'type' => \SCM_RIGHTS, 'data' => [$conn]]];
        }
        // MSG_NOSIGNAL: a peer that just died is an error here, not a SIGPIPE killing this process.
        // A warning swallowed: @ would still reach an application's error handler, and leave it in
        // error_get_last(), which Nextcloud logs as its request ends (#112)
        \set_error_handler(static fn (): bool => true);
        try {
            $sent = \socket_sendmsg($to, $message, \MSG_NOSIGNAL);
        } finally {
            \restore_error_handler();
        }
        if (false === $sent) {
            throw new \RuntimeException('Sending to the swerve master or worker failed: ' . \socket_strerror(\socket_last_error($to)));
        }
    }

    /**
     * The next packet: [its bytes (a letter, unless $size is larger), the connection with it or
     * null]; null once the other side is gone.
     *
     * @param resource $channel the stream $socket was imported from, to wait on
     * @param int      $size    the largest packet: a larger one is cut short
     *
     * @return array{0: string, 1: ?\Socket}|null
     */
    public static function receive($channel, \Socket $socket, int $size = 1): ?array
    {
        while (true) {
            $message = ['buffer_size' => $size, 'controllen' => \socket_cmsg_space(\SOL_SOCKET, \SCM_RIGHTS, 1)];
            \set_error_handler(static fn (): bool => true); // see send()
            try {
                $n = \socket_recvmsg($socket, $message, \MSG_DONTWAIT);
            } finally {
                \restore_error_handler();
            }
            if (0 === $n) {
                return null;
            }
            if (false !== $n) {
                return [$message['iov'][0], $message['control'][0]['data'][0] ?? null];
            }
            // socket_recvmsg() records its error globally, not on the socket
            $error = \socket_last_error();
            \socket_clear_error();
            if (\SOCKET_ECONNRESET === $error) {
                return null; // the other side died with a packet of ours unread
            }
            if (\SOCKET_EAGAIN !== $error && \SOCKET_EWOULDBLOCK !== $error) {
                throw new \RuntimeException('Receiving from the swerve master or worker failed: ' . \socket_strerror($error));
            }
            phasync::readable($channel);
        }
    }
}

/**
 * A connection served here whose next request arrived, waiting for an accept() to take it.
 *
 * @internal
 */
final class Offer
{
    use ObjectPoolTrait;

    public ?Accepted $request = null;

    /** @var resource */
    public mixed $stream;

    /** The connection whose next request is read already, here: it goes back with those bytes. */
    public ?HttpConnection $buffered;

    private function __construct()
    {
    }

    /** @param resource $stream */
    public static function take($stream, ?HttpConnection $buffered): self
    {
        $offer           = self::popInstance() ?? new self();
        $offer->stream   = $stream;
        $offer->buffered = $buffered;

        return $offer;
    }

    /** accept() took it. */
    public function returnToPool(): void
    {
        $this->request  = null;
        $this->buffered = null;
        unset($this->stream);
        $this->pushInstance();
    }
}
