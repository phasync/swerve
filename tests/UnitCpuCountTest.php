<?php

use Swerve\Util\System;

// The default worker count: the machine's CPUs, or fewer when the affinity mask or a cgroup CPU
// quota (a container's --cpus) allows fewer. Each case is a directory of /proc and /sys fixtures.

/** @param array<string, string> $files path below the root => contents */
function cpu_root(array $files): string
{
    $root = temp_path(true);
    $files += ['proc/cpuinfo' => str_repeat("processor\t: 0\nmodel name\t: x\n\n", 8)];
    foreach ($files as $path => $contents) {
        is_dir(dirname("$root/$path")) || mkdir(dirname("$root/$path"), 0777, true);
        file_put_contents("$root/$path", $contents);
    }

    return $root;
}

it('counts the processors when nothing limits them', function () {
    expect(System::getCPUCount(cpu_root(['proc/self/cgroup' => "0::/\n", 'sys/fs/cgroup/cpu.max' => "max 100000\n"])))->toBe(8);
});

it('follows a cgroup v2 quota, rounded up', function () {
    expect(System::getCPUCount(cpu_root(['proc/self/cgroup' => "0::/\n", 'sys/fs/cgroup/cpu.max' => "200000 100000\n"])))->toBe(2)
        ->and(System::getCPUCount(cpu_root(['proc/self/cgroup' => "0::/\n", 'sys/fs/cgroup/cpu.max' => "150000 100000\n"])))->toBe(2)
        ->and(System::getCPUCount(cpu_root(['proc/self/cgroup' => "0::/\n", 'sys/fs/cgroup/cpu.max' => "50000 100000\n"])))->toBe(1);
});

it('follows a cgroup v2 quota of a parent cgroup', function () {
    expect(System::getCPUCount(cpu_root([
        'proc/self/cgroup'                   => "0::/app.slice/web.service\n",
        'sys/fs/cgroup/app.slice/web.service/cpu.max' => "max 100000\n",
        'sys/fs/cgroup/app.slice/cpu.max'    => "300000 100000\n",
    ])))->toBe(3);
});

it('follows a cgroup v1 CFS quota, and ignores -1', function () {
    $v1 = "12:cpu,cpuacct:/docker/abc\n11:memory:/docker/abc\n";
    expect(System::getCPUCount(cpu_root(['proc/self/cgroup' => $v1, 'sys/fs/cgroup/cpu,cpuacct/cpu.cfs_quota_us' => "400000\n", 'sys/fs/cgroup/cpu,cpuacct/cpu.cfs_period_us' => "100000\n"])))->toBe(4)
        ->and(System::getCPUCount(cpu_root(['proc/self/cgroup' => $v1, 'sys/fs/cgroup/cpu,cpuacct/cpu.cfs_quota_us' => "-1\n", 'sys/fs/cgroup/cpu,cpuacct/cpu.cfs_period_us' => "100000\n"])))->toBe(8);
});

it('follows the CPU affinity mask', function () {
    expect(System::getCPUCount(cpu_root(['proc/self/status' => "Name:\tphp\nCpus_allowed_list:\t0-2,5\n"])))->toBe(4)
        ->and(System::getCPUCount(cpu_root(['proc/self/status' => "Cpus_allowed_list:\t0-7\n", 'proc/self/cgroup' => "0::/\n", 'sys/fs/cgroup/cpu.max' => "200000 100000\n"])))->toBe(2);
});

it('counts this machine as at least one CPU', function () {
    expect(System::getCPUCount())->toBeGreaterThanOrEqual(1);
});
