<?php

namespace Swerve;

use phasync\Psr\Response;
use phasync\Psr\StringStream;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * A WebSocket from a PSR-15 application: the controller returns this response, and swerve runs
 * the handler once the response has come back through the middleware.
 *
 * ```php
 * public function live(ServerRequestInterface $request): ResponseInterface
 * {
 *     $user = $request->getAttribute('user');   // read the request now: the handler runs later
 *
 *     return WebSocketResponse::from($request, static function (WebSocket $ws) use ($user): void {
 *         foreach ($ws as $message) {
 *             $ws->send("$user: $message");
 *         }
 *     });
 * }
 * ```
 *
 * `from()` decides the handshake as swerve does ({@see WebSocket::handshake()}) and returns an
 * ordinary PSR-7 response either way: the refusal (426 for a request that is no WebSocket request,
 * 400 for an invalid one, 403 for an origin not allowed), or a `101` with `Upgrade`, `Connection`,
 * `Sec-WebSocket-Accept` and the chosen protocol and compression. Middleware handles it as any
 * response: it may add headers (a session cookie goes out with the `101`), or answer something
 * else instead, and then the handler never runs. The handler runs only when what reaches swerve is
 * still this `101`; it gets swerve's {@see WebSocket}, and the connection closes when it returns
 * (1000) or throws (1011, logged).
 *
 * Unlike {@see Swerve::upgrade()} called inside the controller, the request is complete before the
 * WebSocket begins: the middleware has finished (the session is written, the request logged), and
 * what the handler needs from the request it takes along, as `$user` above.
 */
final class WebSocketResponse extends Response
{
    /** @param \Closure(WebSocket): void $callback */
    private function __construct(array $headers, public readonly \Closure $callback, public readonly int $maxMessage)
    {
        parent::__construct(101, $headers);
    }

    /**
     * The response to a WebSocket request: a `101` that runs `$handler` on the connection, or the refusal.
     *
     * @param callable(WebSocket): void $handler
     * @param string[]                  $subprotocols the subprotocols you speak, in your order of preference
     * @param string[]|null             $origins      the allowed `Origin`s (case-insensitive), null for any; a client that sends none is let through
     * @param int                       $maxMessage   the largest message received, in bytes; a larger one closes with 1009
     */
    public static function from(ServerRequestInterface $request, callable $handler, array $subprotocols = [], ?array $origins = null, int $maxMessage = WebSocket::MAX_MESSAGE): ResponseInterface
    {
        $headers = \array_change_key_case($request->getHeaders());
        $hasBody = (int) ($headers['content-length'][0] ?? 0) > 0 || isset($headers['transfer-encoding']);
        $handshake = WebSocket::handshake($request->getMethod(), $request->getProtocolVersion(), $headers, $hasBody, $subprotocols, $origins);
        if (!$handshake->accepted()) {
            return new Response($handshake->status, $handshake->headers, new StringStream($handshake->body));
        }

        return new self($handshake->headers, $handler(...), $maxMessage);
    }
}
