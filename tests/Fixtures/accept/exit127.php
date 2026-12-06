<?php
use Swerve\Swerve;

// /crash ends the worker with exit status 127, as the dynamic linker does on "undefined symbol"
while (Swerve::accept(null, function () {
    if ('/crash' === $_SERVER['REQUEST_URI']) {
        pcntl_exec('/bin/sh', ['-c', 'exit 127']);
    }
    echo 'ok';
})) {
}
