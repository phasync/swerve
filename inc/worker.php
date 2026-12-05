<?php

/*
 * A swerve worker's lifecycle: the master starts `php inc/worker.php` once per worker, and
 * run_next() runs this file again, as a fresh request in the same process, each time the
 * application's swerve.php ends. The connection channel to the master (fd 3) stays open. A
 * worker told to stop ends its lifecycle, and the next one exits at its hello, without a next.
 *
 * No variables at this file's top level: a script handler runs its file in the global scope
 * (include_global()), which must not share one with code still running there.
 */

(static function (): void {
    \pcntl_signal(\SIGINT, \SIG_IGN); // Ctrl+C reaches every process of the terminal's group: the master decides
    require __DIR__ . '/autoload.php';
    // The lifecycle ends once swerve.php and every coroutine it started have ended
    phasync::run(static function (): void {
        if (!Swerve\Lot\LotClient::get()->hello()) {
            return;
        }
        Swerve\ext\run_next(__FILE__);
        // An error before the first request goes to the log, which is stderr here (the terminal or
        // --log), and display_errors (PHP's default without a php.ini) would print it a second time
        $display = (string) \ini_get('display_errors');
        if (\ini_get('log_errors') && '' === (string) \ini_get('error_log') && (\in_array(\strtolower($display), ['stderr', 'stdout'], true) || \filter_var($display, \FILTER_VALIDATE_BOOL))) {
            Swerve\Lot\LotClient::$displayErrors = $display;
            \ini_set('display_errors', '0');
        }
        try {
            require \getenv('SWERVE_APP');
        } catch (Swerve\WorkerStoppingException) {
            // accept() said the worker stops: the end swerve.php expects
        }
        Swerve\Lot\LotClient::get()->drain();
    });
})();
