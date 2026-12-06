<?php // swerve.php: Laravel booted once per worker, reset between requests by Octane's listeners

use Laravel\Octane\ApplicationFactory;
use Laravel\Octane\FrankenPhp\FrankenPhpClient;
use Laravel\Octane\RequestContext;
use Laravel\Octane\Worker;
use Swerve\Swerve;

if (!class_exists(Worker::class)) {
    fwrite(STDERR, "swerve.php: Laravel needs laravel/octane for its reset listeners: composer require laravel/octane\n");
    exit(1);
}

$client = new FrankenPhpClient();
$worker = new Worker(new ApplicationFactory(__DIR__), $client);
$worker->boot();

while ($request = Swerve::accept('public/', function () use ($worker, $client) {
    $_SERVER['LARAVEL_OCTANE'] = 1;
    [$request, $context] = $client->marshalRequest(new RequestContext());
    $worker->handle($request, $context);
})) {
    phasync::await($request);
}
