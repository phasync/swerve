# WebSockets and Server-Sent Events

`Swerve\WebSocket` speaks RFC 6455 over a connection that [`Swerve::upgrade()`](realtime.md) took off a
request, and `Swerve\ServerSentEvents` writes an event stream on one. This page is their contract; the tests in
`tests/WebSocketTest.php` and `tests/ServerSentEventsTest.php` pin every line of it, over raw sockets.

## WebSocket

```php
Swerve::upgrade(static function (Swerve\WebSocket $ws): void {
    foreach ($ws as $message) {              // ends when the connection closes
        $ws->send("echo: $message");
    }
});
```

`upgrade()` does the handshake with the defaults below; a closure taking the `ClientRequest` calls `from()` or
`accept()` itself for subprotocols, allowed origins or another message size.

| | |
|---|---|
| `WebSocket::from($request, $callback, subprotocols: [], origins: null, maxMessage: 1 MiB)` | handshake, then the callback in a coroutine of its own; returns when the connection has closed |
| `WebSocket::accept($request, ...)` | the same handshake; returns the `WebSocket` (or `null` after refusing), and the handler reads it itself |
| `receive(): ?string`, `foreach ($ws as $m)` | the next message, `null` once closed; `isBinary()` tells what the last was |
| `send($text)`, `sendBinary($data)` | one message; from any coroutine; ignored once closed |
| `end($code = 1000, $reason = '')` | close with a code; once; from any coroutine |
| `$onMessage`, `$onClose` | `phasync\Util\Event`s: `(string $data, bool $binary)` and `(int $code, string $reason)` |
| `$subprotocol`, `isClosed()` | the subprotocol chosen, or `null` |

`from()` closes the connection when the callback returns (1000) or throws (1011, and swerve logs the
exception). The connection is read all the time, also when the callback only sends: a client that leaves cancels
the callback, so a loop forwarding a subscription ends with its client.

Messages come in two styles that do not mix: `receive()` and `foreach` pull them, `$onMessage` has them pushed
one at a time in arrival order. `receive()` throws `LogicException` while `$onMessage` has listeners.

```php
Swerve\WebSocket::from($request, function (Swerve\WebSocket $ws) {
    $ws->onMessage->listen(fn (string $data) => Swerve::publish('chat', $data));   // events in
    foreach (Swerve::subscribe('chat') as $out) {                                  // sequential code out
        $ws->send($out);
    }
});
```

`accept()` leaves the reading to the handler: `receive()` reads the socket in the caller's coroutine, `$onMessage`
is not called, and the handler must call `end()` (a `finally` does) before it returns, because that writes the
close frame.

```php
if (null === $ws = Swerve\WebSocket::accept($request)) {
    return;                                  // refused: the response is sent
}
try {
    foreach ($ws as $message) {
        $ws->send($message);
    }
} finally {
    $ws->end();
}
```

### Handshake

The request is a WebSocket request when `Upgrade` has the token `websocket` and `Connection` the token `upgrade`
(comma lists and repeated lines, any case). Otherwise `accept()` answers and returns `null`:

| Status | When | Headers |
|---|---|---|
| 426 | not a WebSocket request: `Upgrade` or `Connection` lacks its token | `Upgrade: websocket` |
| 400 | a WebSocket request that is not valid: not `GET`, not HTTP/1.1, a body, `Sec-WebSocket-Version` other than `13`, a key that is not 16 bytes of base64 or is given twice | `Sec-WebSocket-Version: 13` |
| 403 | `origins` is given, and the `Origin` is not in it | |

Otherwise the answer is `101` with `Sec-WebSocket-Accept`. A refusal is an ordinary response: the connection
serves the next request.

- `origins` compares case-insensitively and is off by default. A client that sends no `Origin` (not a browser) is
  let through: the list protects browsers' cross-site connections, not the server from other programs.
- `subprotocols` is your list in your order of preference; the first one the client offered is chosen and sent back
  as `Sec-WebSocket-Protocol`, exposed as `$ws->subprotocol`. None in common: none is sent, and the connection opens.
- permessage-deflate (RFC 7692) is agreed when the client offers it, as browsers do: the `101` answers
  `permessage-deflate; client_no_context_takeover`. Each message is compressed on its own, in both directions,
  so an idle connection holds no compression state. Messages sent shorter than `WebSocket::DEFLATE_FROM`
  (256 bytes) go uncompressed. No other extension is accepted.

### From a PSR-15 application

A framework's controller returns a `Swerve\WebSocketResponse` instead of upgrading itself, so the
WebSocket begins after the middleware has finished with the request (the session written, the
request logged) and only if the response that comes back is still the `101`:

```php
public function live(ServerRequestInterface $request): ResponseInterface
{
    $user = $request->getAttribute('user');   // take what the handler needs: it runs after this returns

    return Swerve\WebSocketResponse::from($request, static function (Swerve\WebSocket $ws) use ($user): void {
        foreach (Swerve::subscribe("user.$user") as $event) {
            $ws->send($event);
        }
    });
}
```

`from()` takes the arguments of `from()` above after the request (`subprotocols`, `origins`,
`maxMessage`) and decides the handshake with `handshake()`: a request that is no valid WebSocket
request gets the refusal as a plain response. Middleware may add headers to the `101` (a cookie),
or replace it (a `403`), and then the handler never runs. `Swerve::upgrade()` called inside the
controller works too, but holds the request, its middleware and its state for as long as the
connection lasts; the response it returns afterwards is not sent.

### Building blocks

For a bridge whose request is not a `ClientRequest` (PSR-15 middleware speaking WebSocket over a `101`
response's bodies), the functions `from()` is made of:

| | |
|---|---|
| `WebSocket::handshake($method, $version, $headers, $hasBody, $subprotocols = [], $origins = null)` | the decision, from the parts of any request (`$headers` as `getRequestHeaders()` gives them: lowercase name => list); answers nothing and returns a `WebSocketHandshake` |
| `WebSocket::upgrade($request, $headers, $callback, $maxMessage = 1 MiB)` | sends the `101` with `$headers` exactly as given on a `ClientRequest`, then runs the callback as `from()` does; no second validation |
| `WebSocket::run($connection, $callback, $subprotocol = null, $maxMessage = 1 MiB, $extensions = null)` | the callback on a connection whose `101` was already sent, by your own code: any `Duplex`, not only a `ClientRequest` |

A `WebSocketHandshake` has `status`, `headers`, `body`, `subprotocol` and `accepted()`. Refused (426, 400, 403),
`status`, `headers` and `body` are the whole final response, as swerve answers it. Accepted (`101`), `headers` are
`Upgrade`, `Connection`, `Sec-WebSocket-Accept` and the chosen `Sec-WebSocket-Protocol`. `upgrade()` is
`sendResponseHeaders(101, $headers)` followed by `run()`. A bridge that sends the `101` itself calls `run()` on a
`Duplex` of its own, passing the subprotocol it chose and the `101`'s `sec-websocket-extensions`; `WebSocket`
only ever calls `read()`, `write()`, `end()` and `close()` on it.

### States

```
handshake --101--> open --end() or the client's close frame--> closing --client closes, or 2 s--> closed
```

- **open**: frames flow both ways. `isClosed()` is false.
- **closing**: `end()` ran: the close frame is written (waiting up to 5 s for a client that does not read), the
  sending side is shut (FIN), `receive()` returns `null`, `send()` is ignored and `$onClose` fires, once. The
  client's reply and anything else it sends are read and dropped.
- **closed**: swerve closes the TCP connection when the client has closed its side, or 2 s after the handler
  returned. Bytes the client sent after its close frame are never looked at.

Whoever says goodbye first sets the code `$onClose` reports: the client's close frame (1005 when it carries no
code), the code given to `end()`, or a protocol code from the table below.

### Close codes

| Code | Sent by the server when | `$onClose` gets |
|---|---|---|
| 1000 | the callback returned; `end()`; the client sent an empty close frame, or 1000 | what the client sent, or 1005 for none |
| 1001 | the client's connection ended without a close frame, or swerve drains (shutdown, reload) | 1006 |
| 1002 | protocol error: a frame not masked; a reserved bit or opcode (RSV1 only on the first frame of a data message, once permessage-deflate is agreed); a control frame fragmented or over 125 bytes; a continuation of nothing, or a new message inside one; a length with the top bit set; a close frame of one byte; a close code that may not be sent | 1002 |
| 1007 | text, or a close reason, that is not UTF-8, or a compressed message that is no deflate data (checked on the whole message, so a character may be split across fragments) | 1007 |
| 1009 | a message over `maxMessage`, also as the sum of its fragments (the length is checked before the payload is read), or as it inflates (checked as it inflates, in steps) | 1009 |
| 1011 | the callback or an `$onMessage` listener threw | 1011 |

A close code from the client is echoed when it is 1000-1003, 1007-1014 or 3000-4999; any other (0-999, 1004,
1005, 1006, 1015, 2000-2999, 5000 and up) is a protocol error. The reason is not echoed. `end()` takes the same
codes, a reason of at most 123 bytes that is UTF-8, and throws `ValueError` otherwise: 1005 and 1006 never go on the
wire. `send()` throws `ValueError` for text that is not UTF-8; use `sendBinary()`.

### Guarantees

- **Order.** Messages reach `$onMessage` and `receive()` in the order they were sent. Messages sent from one
  coroutine arrive in its order; frames of different coroutines never interleave, whatever their size.
- **Control frames.** A ping is answered at once with a pong carrying its payload, also between the fragments of a
  message. A pong nobody asked for is ignored. A ping or pong is never delivered to the application.
- **Backpressure out.** `send()` waits for a client that reads slowly, and the worker buffers nothing for it. A
  client that reads nothing for `WRITE_TIMEOUT` (30 s) is given up: the connection is closed without a close frame.
- **Backpressure in.** A client that sends faster than the application takes is not read from, so TCP holds it
  back. With `foreach` or `receive()` under `from()`, up to `INBOX` (64) messages wait, then the reading
  stops; with `$onMessage`, the reading waits for the listener; under `accept()`, nothing is read between
  `receive()` calls. Memory stays at about `maxMessage` plus `INBOX` messages.
- **Cancellation.** When the connection ends under `from()` (the client left or reset, or a drain), a callback
  still running is cancelled, and its `CancelledException` is not an error. A reset ends the callback without a
  line in the log; `$onClose` fires once with 1006.

  Cleanup that must still run belongs in a `finally`, as it does for any cancellation; anything in it that may
  itself wait (an I/O call, a lock) should be wrapped in `phasync::shielded(fn () => ...)`, so the cancellation
  does not cut it short too. `Swerve::publish()` no longer needs that wrapping: it never suspends
  the caller, so one in a `finally` is sent even when the coroutine running it was already cancelled.

  ```php
  Swerve\WebSocket::from($request, function (Swerve\WebSocket $ws) {
      Swerve::publish('room', ['joined' => $ws->subprotocol]);
      try {
          foreach ($ws as $message) {
              Swerve::publish('room', $message); // never waits, even the first time
          }
      } finally {
          Swerve::publish('room', ['left' => true]);          // sent even if the line above was cancelled
          phasync::shielded(fn () => $ws->end(1000, 'bye'));   // writing the close frame may wait: shield it
      }
  });
  ```
- **Drain.** A shutdown closes every open WebSocket with 1001 (a reload with 1012), so the process exits within its grace
  period, with status 0 and a clean log. Clients reconnect, as they must after any 1001.
- **Many sockets.** A socket costs a coroutine and no thread; a worker serves ordinary requests promptly with 200
  open (the test), up to the open-file limit, see [Production](production.md#sizing).

### Pings

The server pings every open connection every `WebSocket::$pingInterval` seconds (15), with an empty ping, from one
coroutine for all connections in the worker, started with the first connection and ended with the last. A ping is
skipped for a client whose socket buffer is full: it is not reading anyway, and its own `send()` times out. A
client that sends nothing for two intervals, not even a pong, is gone without a word (a half-open connection):
the connection is closed without a close frame, and `$onClose` gets 1006.

### Limits and settings

| | Default | Where |
|---|---|---|
| Largest message | 1 MiB | `maxMessage:` of `from()` and `accept()`, per socket |
| Messages waiting in the pull style | 64 | `WebSocket::INBOX` |
| Control frame | 125 bytes | the protocol |
| Close reason | 123 bytes | the protocol |
| `send()` wait for a client that does not read | 30 s | `WebSocket::WRITE_TIMEOUT` |
| Close frame wait | 5 s | `WebSocket::CLOSE_TIMEOUT` |
| Ping interval | 15 s | `WebSocket::$pingInterval`, set it once at start-up |
| Silence before a client is given up | two ping intervals | `WebSocket::$pingInterval` |
| Shortest message sent compressed | 256 bytes | `WebSocket::DEFLATE_FROM` |

TLS is the proxy's: the connection swerve sees is `ws://` ([Production](production.md)).

## Server-Sent Events

```php
Swerve::upgrade(static function (Swerve\ServerSentEvents $sse): void {
    foreach (Swerve::subscribe('news', heartbeat: 15) as $message) {
        null === $message ? $sse->comment('keep-alive') : $sse->send($message, event: 'news');
    }
});
```

- The constructor (`new ServerSentEvents($client)` on a `ClientRequest`, or swerve's before the closure runs) sends `200`, `content-type: text/event-stream`, `cache-control: no-cache` and
  `x-accel-buffering: no`, and puts the head on the wire at once, before any event exists. More headers go in its
  second argument.
- The body is chunked on HTTP/1.1 (a `content-length` is never sent) and ends with the connection on HTTP/1.0. Each
  event is one write, so one chunk. The stream ends when the closure returns.
- `send($data, $event = null, $id = null, $retry = null)` writes the fields `event`, `id`, `retry` and then one
  `data:` line for every line of `$data` (split on `\r\n`, `\r` or `\n`), so the browser joins them again; empty data
  is one empty `data:` line. CR and LF are removed from `$event` and `$id` (and NUL from `$id`): they cannot inject
  a field.
- `comment($text)` writes a comment line: ignored by the browser, it keeps the stream open through proxies and
  makes the next write fail when the client is gone.
- `lastEventId()` is the `Last-Event-ID` the client sent when it reconnected, or `null`. Swerve keeps no history:
  resume from your own storage.
- **Disconnect.** A write to a client that left throws `phasync\IOException`. Let it leave the closure: the
  exchange ends without a line in the log, so a loop ends with its client. A client that stopped reading is given
  up by the write timeout, see [Realtime](realtime.md).
- A `HEAD` request gets the head and an empty body; `send()` and `comment()` then throw `IOException`, since
  there is no stream to send to.

Next: [Realtime](realtime.md) and [Publish and subscribe](publish-subscribe.md).
