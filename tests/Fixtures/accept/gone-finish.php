<?php
use Swerve\Swerve;

// fastcgi_finish_request() and flush() for a client that left: no exception reaches the script
while (Swerve::accept(null, function () {
    if (str_starts_with($_SERVER['REQUEST_URI'], '/late?')) {
        $marker = sys_get_temp_dir() . '/swerve-gone-finish-' . $_GET['id'];
        // whole or not at all: the test reads the marker as soon as it exists
        $write  = static fn (string $what) => file_put_contents("$marker.tmp", $what) && rename("$marker.tmp", $marker);
        phasync::sleep(0.3); // the client leaves meanwhile
        try {
            header('X-Late: 1');
            echo str_repeat('x', 100);
            $how = $_GET['how'];
            'finish' === $how ? fastcgi_finish_request() : flush();
            $write('went on ' . (int) connection_aborted());
        } catch (Throwable $e) {
            $write('threw ' . $e::class . ': ' . $e->getMessage());
        }

        return;
    }
    echo getmypid();
})) {
}
