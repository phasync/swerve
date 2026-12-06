<?php

/*
 * The documentation's programs run as written (README.md and docs/*.md).
 *
 * A ```php block whose first line is `<?php // swerve.php` is a complete swerve.php: swerve runs
 * it with one worker, and it must answer GET / with status 200 and log no error. A fenced block
 * just below an `<!-- output -->` comment, after it, is the body of that answer. Other php blocks
 * are fragments and are not run. An HTML comment on the line just above a block changes that:
 *
 *   <!-- not run: the reason -->     it is not run
 *   <!-- as examples/<dir>/<file> --> it is that example file (comments aside), which runs where
 *                                    the examples are tested
 */

/** @return array<string, array{string, list<string>, ?string}> program, its markers, its answer */
function doc_programs(string $root): array
{
    $programs = [];
    foreach (['README.md', ...array_map(fn ($f) => 'docs/' . basename($f), glob("$root/docs/*.md"))] as $file) {
        $lines = file("$root/$file", FILE_IGNORE_NEW_LINES);
        $last  = null;
        for ($i = 0; $i < count($lines); ++$i) {
            if (!preg_match('/^```(\w*)/', $lines[$i], $fence)) {
                continue;
            }
            $start = $i;
            $body  = [];
            while (++$i < count($lines) && '```' !== $lines[$i]) {
                $body[] = $lines[$i];
            }
            $before = $start > 0 ? trim($lines[$start - 1]) : '';
            if ('<!-- output -->' === $before && null !== $last) {
                $programs[$last][2] = implode("\n", $body);
            } elseif ('php' === $fence[1] && str_starts_with($body[0] ?? '', '<?php // swerve.php')) {
                $last = "$file:" . ($start + 1);
                preg_match_all('/<!-- (.+?) -->/', $before, $markers);
                $programs[$last] = [implode("\n", $body) . "\n", $markers[1], null];
            } elseif ('php' === $fence[1]) {
                $last = null;
            }
        }
    }

    return $programs;
}

/** The code without its comments and blank lines, to compare a block with an example file. */
function doc_code(string $code): string
{
    return implode("\n", array_filter(array_map(
        static fn (string $line): string => rtrim(preg_replace('~\s*//.*$~', '', $line)),
        explode("\n", $code),
    ), 'strlen'));
}

test('the documentation runs as written', function (string $code, array $markers, ?string $answer) {
    $root = dirname(__DIR__);
    foreach ($markers as $marker) {
        if (str_starts_with($marker, 'not run:')) {
            $this->markTestSkipped(substr($marker, 9));
        }
        if (str_starts_with($marker, 'as ')) {
            expect(doc_code($code))->toBe(doc_code((string) file_get_contents($root . '/' . substr($marker, 3))));

            return;
        }
    }
    $dir = temp_path(true);
    file_put_contents("$dir/swerve.php", $code);
    [$process, $addr, $log] = swerve_start([], 1, fixture: "$dir/swerve.php", wait: false);
    try {
        $deadline = microtime(true) + 10;
        while (null === probe($addr, '/')) {
            expect(microtime(true))->toBeLessThan($deadline, (string) file_get_contents($log));
            usleep(20_000);
        }
        $conn     = native_connect($addr);
        fwrite($conn, "GET / HTTP/1.1\r\nHost: localhost\r\nConnection: close\r\n\r\n");
        $response = native_read_response($conn);
        expect($response['status'])->toBe(200, (string) file_get_contents($log));
        null === $answer || expect(rtrim($response['body']))->toBe(rtrim($answer));
    } finally {
        native_stop($process);
    }
    expect(log_count($log, '/(error|critical)/'))->toBe(0, (string) file_get_contents($log));
})->with(doc_programs(dirname(__DIR__)));
