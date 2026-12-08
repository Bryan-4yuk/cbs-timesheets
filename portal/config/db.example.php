<?php
/**
 * Database connection — Casey Brown Services Timesheet Portal
 *
 * ============================ SECURITY ============================
 * TEMPLATE ONLY - contains no real credentials.
 * Copy to db.php and fill in DB_USER and DB_PASS.
 *
 *  - It MUST NOT be committed to git, zipped into a shared archive,
 *    emailed, or pasted into any chat.
 *  - portal/config/.htaccess denies direct web access to this folder.
 *  - The guard below stops it rendering anything if reached directly.
 *  - Better still: move this file above public_html/ on the server and
 *    include it by absolute path. See MOVING OFF THE WEB ROOT below.
 * ==================================================================
 */

declare(strict_types=1);

// Refuse to run unless included by the application bootstrap.
if (!defined('CBS_PORTAL')) {
    http_response_code(404);
    exit;
}

const DB_HOST    = 'localhost';
const DB_NAME    = 'CBS';
const DB_USER    = 'YOUR_DB_USER';
const DB_PASS    = 'YOUR_DB_PASSWORD';
const DB_CHARSET = 'utf8mb4';

/**
 * Returns a single shared PDO connection.
 *
 * ATTR_EMULATE_PREPARES = false forces real server-side prepared
 * statements. With emulation on, PDO interpolates values into the SQL
 * string itself, which reintroduces the injection surface that
 * prepared statements exist to remove.
 */
function db(): PDO
{
    static $pdo = null;

    if ($pdo instanceof PDO) {
        return $pdo;
    }

    $dsn = sprintf(
        'mysql:host=%s;dbname=%s;charset=%s',
        DB_HOST,
        DB_NAME,
        DB_CHARSET
    );

    try {
        $pdo = new PDO($dsn, DB_USER, DB_PASS, [
            PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES   => false,
            PDO::ATTR_STRINGIFY_FETCHES  => false,
        ]);
    } catch (PDOException $e) {
        // Never leak the DSN, credentials, or driver message to the browser.
        error_log('[CBS] DB connection failed: ' . $e->getMessage());
        http_response_code(503);
        exit('Service temporarily unavailable. Please try again shortly.');
    }

    return $pdo;
}

/*
 * ---------------------------------------------------------------
 * MOVING OFF THE WEB ROOT (recommended once the portal is live)
 * ---------------------------------------------------------------
 * On GoDaddy cPanel your account looks like:
 *
 *   /home/USERNAME/
 *       public_html/          <- everything here is web-reachable
 *       cbs_secret/           <- create this; nothing here is reachable
 *
 * 1. Move this file to  /home/USERNAME/cbs_secret/db.php
 * 2. Replace portal/config/db.php with only:
 *
 *      <?php
 *      require_once '/home/USERNAME/cbs_secret/db.php';
 *
 * Find USERNAME in cPanel under "General Information → Home Directory".
 */
