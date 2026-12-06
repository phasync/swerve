<?php
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\ResponseInterface;

$factory = new phasync\Psr\PsrFactory();
while (Swerve\Swerve::accept(null, function (ServerRequestInterface $request) use ($factory): ResponseInterface {
    if ('/shout' === $request->getUri()->getPath()) {
        // A protocol over Upgrade: what the client sends after the 101, back in capitals
        $out = new phasync\Psr\UnbufferedStream();
        phasync::go(static function () use ($request, $out): void {
            $in = $request->getBody();
            while ('' !== $chunk = $in->read(8192)) {
                $out->append(strtoupper($chunk));
            }
            $out->end();
        });

        return $factory->createResponse(101)->withHeader('Connection', 'Upgrade')->withHeader('Upgrade', 'shout')->withBody($out);
    }
    if ('/wsr' === $request->getUri()->getPath()) {
        // A framework's controller answering with a WebSocketResponse; the header stands for middleware
        return Swerve\WebSocketResponse::from($request, static function (Swerve\WebSocket $ws): void {
            foreach ($ws as $message) {
                $ws->send("echo: $message");
            }
        })->withHeader('X-Middleware', 'seen');
    }
    if ('/wsr-refused' === $request->getUri()->getPath()) {
        // Middleware answering something else: the handler never runs
        return Swerve\WebSocketResponse::from($request, static function (Swerve\WebSocket $ws): void {
            $ws->send('must not run');
        })->withStatus(403);
    }
    if ('/ws' === $request->getUri()->getPath()) {
        // A framework's controller upgrading itself: the response it returns afterwards is moot
        Swerve\Swerve::upgrade(static function (Swerve\WebSocket $ws): void {
            foreach ($ws as $message) {
                $ws->send("echo: $message");
            }
        });

        return $factory->createResponse(200);
    }
    if ('/fatal' === $request->getUri()->getPath()) { // a fatal error, not an exception (#119)
        require __DIR__ . '/psr7-fatal.php';
    }
    $response = $factory->createResponse('POST' === $request->getMethod() ? 201 : 200)->withHeader('X-Method', $request->getMethod());
    $response->getBody()->write('psr7 ' . $request->getUri()->getPath() . ' ' . (string) $request->getBody());

    return $response;
})) {
}
