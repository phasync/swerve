<?php

/*
 * A worker's greeting alone, for tests/LotHelloTest.php, which plays the master on file
 * descriptor 3: LotClient::hello(), then the lifecycle's end without serving.
 */
require __DIR__ . '/../../vendor/autoload.php';

phasync::run(static function (): void {
    echo Swerve\Lot\LotClient::get()->hello() ? "running\n" : "stopping\n";
});
