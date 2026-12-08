<?php
/**
 * Bootstrap — CBS Timesheet Portal
 *
 * Every page in /portal/ starts with exactly one line:
 *
 *     require __DIR__ . '/includes/bootstrap.php';
 *
 * Load order matters: config defines the constants that security.php
 * reads at session-start time, and db() must exist before auth.php or
 * audit.php can run a query.
 */

declare(strict_types=1);

define('CBS_PORTAL', true);

require __DIR__ . '/../config/config.php';
// db.local.php exists only on a developer machine (gitignored, never
// uploaded). On the server it is absent, so the live db.php is used.
require is_file(__DIR__ . '/../config/db.local.php')
    ? __DIR__ . '/../config/db.local.php'
    : __DIR__ . '/../config/db.php';
require __DIR__ . '/security.php';
require __DIR__ . '/audit.php';
require __DIR__ . '/auth.php';
require __DIR__ . '/flash.php';
require __DIR__ . '/helpers.php';
require __DIR__ . '/validation.php';
require __DIR__ . '/mail.php';

send_security_headers();
secure_session_start();

/**
 * Uncaught exceptions must never print a stack trace to a browser: on
 * this stack a trace exposes file paths and, in a PDO error, sometimes
 * the query. Log the detail, show the user a plain page.
 */
set_exception_handler(static function (Throwable $ex): void {
    error_log('[CBS portal] ' . $ex::class . ': ' . $ex->getMessage()
              . ' @ ' . $ex->getFile() . ':' . $ex->getLine());

    // A database outage is temporary and must say so: a 500 tells search
    // engines and uptime monitors the wrong thing, and Retry-After lets
    // the browser back off instead of hammering.
    $dbDown = $ex->getMessage() === 'DB_UNAVAILABLE';

    if (!headers_sent()) {
        http_response_code($dbDown ? 503 : 500);
        header('Content-Type: text/html; charset=utf-8');
        if ($dbDown) {
            header('Retry-After: 120');
        }
    }

    if ($dbDown) {
        $detail = 'The portal cannot reach its database right now. '
                . 'This is on our side — try again in a couple of minutes.';
    } else {
        $detail = APP_ENV === 'production'
            ? 'Something went wrong at our end. The error has been logged.'
            : e($ex->getMessage());
    }

    echo '<!doctype html><html lang="en"><head><meta charset="utf-8">'
       . '<meta name="viewport" content="width=device-width,initial-scale=1">'
       . '<title>Error &mdash; CBS Timesheets</title>'
       . '<link rel="stylesheet" href="assets/portal.css"></head>'
       . '<body class="auth-body"><main class="auth-card"><h1 class="h-sub">Something went wrong</h1>'
       . '<p class="u-muted" style="margin:1rem 0 1.5rem;">' . $detail . '</p>'
       . '<a class="btn btn--primary" href="dashboard.php">Back to the portal</a>'
       . '</main></body></html>';
    exit;
});
