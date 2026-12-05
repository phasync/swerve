<?php

use Swerve\Util\ExtInstall;

// Regression (blind test 3B): a failed first-start install printed PIE's raw output and usage
// text, and nothing to do. ExtInstall::explain() names the cause and the fix in one line.

it('names unzip as the fix when PIE cannot unpack the binary', function () {
    expect(ExtInstall::explain(file_get_contents(__DIR__ . '/Fixtures/pie/unzip.txt')))->toContain('apt-get install -y unzip');
});

it('names a GitHub token as the fix when GitHub refuses PIE, also wrapped mid-word', function () {
    expect(ExtInstall::explain(file_get_contents(__DIR__ . '/Fixtures/pie/auth.txt')))
        ->toContain('composer config -g github-oauth.github.com <token>')
        ->toContain('COMPOSER_AUTH=');
});

it("passes on composer-pie's own message when it cannot build", function () {
    $output = "composer-pie: no pre-built binary for this platform; building from source\ncomposer-pie: cannot build from source, missing: cc, make\n  Install them, or run again with --install-toolchain (or COMPOSER_PIE_TOOLCHAIN=1)\n";
    expect(ExtInstall::explain($output))->toStartWith('cannot build from source, missing: cc, make')->toContain('COMPOSER_PIE_TOOLCHAIN=1');
});

it('says nothing it does not know', function () {
    expect(ExtInstall::explain('something else'))->toBeNull();
});

it('prints one line with the fix and the log path, not PIE\'s usage text, when the first start cannot install', function () {
    $bin = temp_path(true);
    // A PHP without the extensions (so it looks installed nowhere), and a pie that fails as PIE 1.5.5 does without unzip
    file_put_contents("$bin/php", "#!/bin/sh\nexit 0\n");
    file_put_contents("$bin/pie", "#!/bin/sh\ncat " . escapeshellarg(__DIR__ . '/Fixtures/pie/unzip.txt') . "\nexit 1\n");
    chmod("$bin/php", 0755);
    chmod("$bin/pie", 0755);
    $app = temp_path(true);
    file_put_contents("$app/swerve.php", "<?php\n");
    $process = proc_open([PHP_BINARY, '-n', __DIR__ . '/../bin/swerve.php'], [1 => ['pipe', 'w'], 2 => ['redirect', 1]], $pipes, $app, ['COMPOSER_RUNTIME_BIN_DIR' => $bin, 'PATH' => getenv('PATH')]);
    $output  = stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    expect(proc_close($process))->toBe(1)
        ->and($output)->toContain('swerve: installing ext-phasync failed. PIE cannot unpack the binary')
        ->and($output)->toContain("PIE's full output: ")
        ->and($output)->not->toContain('install [-j|');
});

it('says a mistake on the command line before it installs the extensions', function () {
    // Regression (blind test 3A): `swerve frobnicate` ran `vendor/bin/pie install` first
    $bin = temp_path(true);
    file_put_contents("$bin/php", "#!/bin/sh\nexit 0\n");
    file_put_contents("$bin/pie", "#!/bin/sh\necho PIE RAN\nexit 1\n");
    chmod("$bin/php", 0755);
    chmod("$bin/pie", 0755);
    $process = proc_open([PHP_BINARY, '-n', __DIR__ . '/../bin/swerve.php', 'frobnicate'], [1 => ['pipe', 'w'], 2 => ['redirect', 1]], $pipes, temp_path(true), ['COMPOSER_RUNTIME_BIN_DIR' => $bin, 'PATH' => getenv('PATH')]);
    $output  = stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    expect(proc_close($process))->toBe(1)
        ->and($output)->toStartWith('swerve: frobnicate not found')
        ->and($output)->not->toContain('PIE RAN')
        ->and($output)->not->toContain('installing');
});
