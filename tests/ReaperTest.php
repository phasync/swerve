<?php

// A server a test started is killed when the test process ends without its afterEach (killed, timed
// out): servers left running for 45 minutes after an interrupted run were found
test('the reaper kills the listed process groups once the test process is gone', function () {
    $list   = temp_path();
    $server = proc_open(['setsid', 'sleep', '60'], [], $pipes);
    $pid    = proc_get_status($server)['pid'];
    file_put_contents($list, "$pid\n");
    $reaper = proc_open(['setsid', PHP_BINARY, __DIR__ . '/Fixtures/reaper.php', $list], [0 => ['pipe', 'r']], $reaperPipes);
    expect(proc_get_status($server)['running'])->toBeTrue();

    fclose($reaperPipes[0]);   // what the test process exiting does
    $deadline = microtime(true) + 5;
    while (proc_get_status($server)['running'] && microtime(true) < $deadline) {
        usleep(20000);
    }
    expect(proc_get_status($server)['running'])->toBeFalse();
    proc_close($server);
    proc_close($reaper);
});
