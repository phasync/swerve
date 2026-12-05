<?php
// The README's first hello world, run where there is no public/ directory: the worker fails as it starts
while (Swerve\Swerve::accept(__DIR__ . '/no-such-dir/', fn () => "Hello\n")) {
}
