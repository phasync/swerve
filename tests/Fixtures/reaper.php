<?php

/*
 * Kills the servers the tests started when the test process is gone, however it went (a crash, a timeout,
 * Ctrl+C, SIGKILL): it is started with a pipe on stdin that only the test process holds, so stdin
 * reaches EOF when that process exits. Then every process group listed in the file named by the
 * first argument is killed. It runs in a session of its own, so Ctrl+C does not reach it first.
 */
$list = $argv[1];
while (!\feof(\STDIN)) {
    \fread(\STDIN, 8192);
}
foreach (@\file($list, \FILE_IGNORE_NEW_LINES | \FILE_SKIP_EMPTY_LINES) ?: [] as $pgid) {
    @\posix_kill(-(int) $pgid, \SIGKILL);
}
@\unlink($list);
