<?php
// The usual shape: a loop of accept()s with a directory of static files, which don't use them up.
while (Swerve\Swerve::accept(__DIR__ . '/static', static function (): void {
    header('X-Pid: ' . getmypid());
    echo 'app';
})) {
}
