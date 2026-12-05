<?php

use Swerve\Lot\LotClient;

// A connection handed between processes as a Socket object arrives as itself: socket_sendmsg() sent
// fd 0 for a Socket in SCM_RIGHTS on PHP 8.3 (and 8.4 before 8.4.24), so a WebSocket moved to the
// WebSocket worker never answered there
test('a connection sent as a Socket arrives as that connection', function () {
    socket_create_pair(AF_UNIX, SOCK_STREAM, 0, $pair);
    $server = stream_socket_server('tcp://127.0.0.1:0');
    $client = stream_socket_client('tcp://' . stream_socket_get_name($server, false));
    $conn   = stream_socket_accept($server);

    LotClient::send($pair[0], 'W', socket_import_stream($conn));
    fwrite($client, 'hello');
    $channel = socket_export_stream($pair[1]);
    phasync::run(function () use ($channel, $pair, &$packet) {
        $packet = LotClient::receive($channel, $pair[1], 16);
    });

    expect($packet[0])->toBe('W')->and($packet[1])->toBeInstanceOf(Socket::class);
    $received = socket_export_stream($packet[1]);
    stream_set_timeout($received, 2);
    expect(fread($received, 5))->toBe('hello');
});
