<?php

use Swerve\Lot\Supervisor;

// Workers that keep crashing (blind test 4B: ext-swerve 0.1.0 on PHP 8.3.35 ended the worker at every
// form POST) are started more and more slowly, not again at once forever; swerve keeps serving.

it('starts a replacement at once, or after a second when the worker lived under one', function () {
    expect(Supervisor::restartDelay(0, 5.0))->toBe(0.0)
        ->and(Supervisor::restartDelay(Supervisor::CRASH_LIMIT - 1, 5.0))->toBe(0.0)
        ->and(Supervisor::restartDelay(3, 0.2))->toBe(1.0);
});

it('doubles the delay with each crash from the limit on, up to 30 seconds', function () {
    $limit = Supervisor::CRASH_LIMIT;
    expect(Supervisor::restartDelay($limit, 5.0))->toBe(2.0)
        ->and(Supervisor::restartDelay($limit + 1, 5.0))->toBe(4.0)
        ->and(Supervisor::restartDelay($limit + 2, 0.1))->toBe(8.0)
        ->and(Supervisor::restartDelay($limit + 10, 5.0))->toBe(30.0);
});
