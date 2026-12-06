<?php
use Swerve\Swerve;

// /hold?file=: says the request started (its pid, a line in the file), then keeps the worker busy
while (Swerve::accept(null, function () {
    if (str_starts_with($_SERVER['REQUEST_URI'], '/hold?')) {
        file_put_contents($_GET['file'], getmypid() . "\n", FILE_APPEND);
        phasync::sleep(30);
    }
    echo getmypid();
})) {
}
