<?php
/**
 * Security primitives — Casey Brown Services Timesheet Portal
 *
 * Everything in here is defensive. If a function in this file looks
 * paranoid, that is deliberate: this application holds payroll data,
 * runs on shared hosting, and is reachable from the public internet.
 */

declare(strict_types=1);

if (!defined('CBS_PORTAL')) {
    http_response_code(404);
    exit;
}

/* =====================================================================
   OUTPUT ESCAPING
   ===================================================================== */

/**
 * Escape for HTML output. Use on EVERY value that reaches a template.
 *
 * ENT_QUOTES escapes single quotes too, so the result is safe inside
 * single-quoted attributes. ENT_SUBSTITUTE replaces invalid UTF-8 with
 * U+FFFD instead of returning an empty string, which would silently
 * blank out a field rather than showing that something is wrong.
 */
function e(string|int|float|null $value): string
{
    // Accepts ints and floats as well as strings. Under declare(strict_types=1)
    // a ?string signature turns an ordinary `e($count)` in a template into a
    // fatal TypeError, which is a needlessly sharp edge on an escaping helper
    // that is supposed to be called on everything.
    return htmlspecialchars((string) ($value ?? ''), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

/** Escape for use inside a JSON blob embedded in a <script> tag. */
function ejson(mixed $value): string
{
    return json_encode(
        $value,
        JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE
    ) ?: 'null';
}

/* =====================================================================
   SESSION
   ===================================================================== */

/**
 * Start a hardened session.
 *
 * Cookie flags are set before session_start() because PHP writes the
 * Set-Cookie header at start time — changing ini values afterwards has
 * no effect on the cookie already sent.
 */
function secure_session_start(): void
{
    if (session_status() === PHP_SESSION_ACTIVE) {
        return;
    }

    $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
          || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');

    session_name('CBSPORTALSID');   // not PHPSESSID: no free fingerprint
    session_set_cookie_params([
        'lifetime' => 0,            // dies with the browser session
        'path'     => '/portal/',   // never sent to the marketing site
        'domain'   => '',
        'secure'   => $https,
        'httponly' => true,         // JavaScript cannot read it
        'samesite' => 'Lax',        // Lax, not Strict: client approval
                                    // links arrive from an email client
    ]);

    ini_set('session.use_strict_mode', '1');   // reject attacker-supplied IDs
    ini_set('session.use_only_cookies', '1');
    ini_set('session.use_trans_sid', '0');     // never put the ID in a URL
    ini_set('session.cookie_httponly', '1');
    ini_set('session.gc_maxlifetime', (string) (SESSION_IDLE_MINUTES * 60));
    // One explicit serializer everywhere: the 2026 session CVEs abuse a
    // mismatch between handlers (CVE-2026-115560).
    ini_set('session.serialize_handler', 'php');

    // Shared hosting keeps every account's sessions in one shared folder.
    // Keep ours in a private folder outside public_html instead, so other
    // accounts on the server can't read or race them (CVE-2026-126714).
    $docRoot = rtrim(str_replace('\\', '/', (string) ($_SERVER['DOCUMENT_ROOT'] ?? '')), '/');
    if ($docRoot !== '' && basename($docRoot) === 'public_html') {
        $dir = dirname($docRoot) . '/cbs_sessions';
        if (!is_dir($dir)) {
            @mkdir($dir, 0700, true);
        }
        if (is_dir($dir) && is_writable($dir)) {
            session_save_path($dir);
            ini_set('session.gc_probability', '1');   // we clean our own folder
            ini_set('session.gc_divisor', '100');
        }
    }

    session_start();

    // --- Idle timeout -------------------------------------------------
    $now = time();
    if (isset($_SESSION['last_seen']) && ($now - $_SESSION['last_seen']) > SESSION_IDLE_MINUTES * 60) {
        session_unset();
        session_destroy();
        session_start();
        $_SESSION['flash'] = [['type' => 'info', 'title' => 'Signed out',
            'message' => 'You were signed out after ' . SESSION_IDLE_MINUTES . ' minutes of inactivity.']];
    }
    // Background polls (notifications) must not keep an idle session alive.
    if (!defined('CBS_PASSIVE_REQUEST')) {
        $_SESSION['last_seen'] = $now;
    }

    // --- Session fixation / theft hardening ---------------------------
    // Bind the session to the user agent. Not a security boundary on its
    // own, but it costs nothing and defeats naive cookie replay.
    $fingerprint = hash('sha256', ($_SERVER['HTTP_USER_AGENT'] ?? '') . '|' . session_name());
    if (!isset($_SESSION['fp'])) {
        $_SESSION['fp'] = $fingerprint;
    } elseif (!hash_equals($_SESSION['fp'], $fingerprint)) {
        session_unset();
        session_destroy();
        session_start();
        $_SESSION['fp'] = $fingerprint;
    }
}

/** Rotate the session ID. Call immediately after any privilege change. */
function session_rotate(): void
{
    if (session_status() === PHP_SESSION_ACTIVE) {
        session_regenerate_id(true);
    }
}

/* =====================================================================
   CSRF
   ===================================================================== */

function csrf_token(): string
{
    if (empty($_SESSION['csrf'])) {
        $_SESSION['csrf'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf'];
}

/** Hidden input for any state-changing form. */
function csrf_field(): string
{
    return '<input type="hidden" name="_csrf" value="' . e(csrf_token()) . '">';
}

/**
 * Verify the submitted token.
 *
 * hash_equals is a constant-time comparison — a plain === leaks token
 * bytes through response timing.
 */
function csrf_verify(?string $submitted): bool
{
    return is_string($submitted)
        && !empty($_SESSION['csrf'])
        && hash_equals($_SESSION['csrf'], $submitted);
}

/** Hard stop for a POST that fails CSRF. */
function csrf_require(): void
{
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        return;
    }
    if (!csrf_verify($_POST['_csrf'] ?? null)) {
        http_response_code(419);
        audit_log('csrf.reject', null, ['uri' => $_SERVER['REQUEST_URI'] ?? '']);
        exit('Your session expired. Go back, reload the page and try again.');
    }
}

/* =====================================================================
   RESPONSE HEADERS
   ===================================================================== */

/**
 * Headers set in PHP as well as .htaccess, because a misconfigured or
 * replaced .htaccess must not silently drop the protections.
 */
function send_security_headers(): void
{
    if (headers_sent()) {
        return;
    }

    header_remove('X-Powered-By');   // don't advertise the PHP version
    header('X-Content-Type-Options: nosniff');
    header('X-Frame-Options: DENY');
    if (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') {
        // Browsers refuse plain http for this site for a year.
        header('Strict-Transport-Security: max-age=31536000');
    }
    header('Referrer-Policy: strict-origin-when-cross-origin');
    header('Permissions-Policy: geolocation=(), microphone=(), camera=(), interest-cohort=()');
    header('Cross-Origin-Opener-Policy: same-origin');
    header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');

    // CSP. 'unsafe-inline' for styles only — the portal ships inline style
    // attributes; scripts are external files and get no such exemption.
    header(
        "Content-Security-Policy: " .
        "default-src 'self'; " .
        "script-src 'self'; " .
        "style-src 'self' https://fonts.googleapis.com https://cdnjs.cloudflare.com 'unsafe-inline'; " .
        "font-src 'self' https://fonts.gstatic.com https://cdnjs.cloudflare.com; " .
        "img-src 'self' data:; " .
        "connect-src 'self'; " .
        "form-action 'self'; " .
        "frame-ancestors 'none'; " .
        "base-uri 'self'; " .
        "object-src 'none'"
    );
}

/* =====================================================================
   REQUEST HELPERS
   ===================================================================== */

/**
 * The client IP.
 *
 * X-Forwarded-For is client-controlled and must never be trusted for
 * authorisation. It is used here only for rate-limit bucketing, where
 * the worst case of a forged value is that an attacker rate-limits
 * themselves under a different key.
 */
function client_ip(): string
{
    $ip = $_SERVER['REMOTE_ADDR'] ?? '0.0.0.0';
    return filter_var($ip, FILTER_VALIDATE_IP) ? $ip : '0.0.0.0';
}

function user_agent(): string
{
    return substr($_SERVER['HTTP_USER_AGENT'] ?? '', 0, 255);
}

/**
 * Remove characters no form field ever needs: control characters (tab and
 * new lines are kept), invalid UTF-8, and the invisible direction overrides
 * used to disguise text in names.
 */
function clean_input(string $v): string
{
    if (!mb_check_encoding($v, 'UTF-8')) {
        $v = mb_convert_encoding($v, 'UTF-8', 'UTF-8');
    }
    $v = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $v) ?? '';
    $v = preg_replace('/[\x{200B}-\x{200F}\x{202A}-\x{202E}\x{2066}-\x{2069}\x{FEFF}]/u', '', $v) ?? '';
    return trim($v);
}

/** Cleaned, trimmed POST string, never null. Passwords use $_POST directly. */
function post(string $key, string $default = ''): string
{
    $v = $_POST[$key] ?? $default;
    return is_string($v) ? clean_input($v) : $default;
}

function get(string $key, string $default = ''): string
{
    $v = $_GET[$key] ?? $default;
    return is_string($v) ? clean_input($v) : $default;
}

/** A password field exactly as typed (not trimmed), or '' if it isn't a string. */
function post_secret(string $key): string
{
    $v = $_POST[$key] ?? '';
    return is_string($v) ? substr($v, 0, 1000) : '';
}

/** True when text carries a link or markup: never needed in a name or job title. */
function has_link_or_markup(string $v): bool
{
    return (bool) preg_match('~(https?:|www\.|<|>|\[url|\.(com|net|org|ru|xyz|top|io|info|biz|click|link)\b)~i', $v);
}

/**
 * Redirect and stop.
 *
 * Only relative paths are accepted. Passing a user-supplied absolute URL
 * here would be an open redirect, which is a standard phishing pivot.
 */
function redirect(string $path): never
{
    if (preg_match('#^(https?:)?//#i', $path)) {
        $path = 'dashboard.php';
    }
    header('Location: ' . $path, true, 302);
    exit;
}

/* =====================================================================
   RATE LIMITING
   ===================================================================== */

/**
 * Count failed attempts inside the lockout window.
 * Buckets on both identifier and IP so neither alone can be used to
 * lock out another user, and neither alone can spread an attack.
 */
function login_attempts_recent(string $identifier, string $ip): int
{
    // MariaDB will not bind a parameter inside INTERVAL, so the window is
    // interpolated from a constant — never from user input.
    $mins = (int) LOGIN_LOCKOUT_MINUTES;
    $sql = "SELECT COUNT(*) FROM login_attempts
             WHERE was_success = 0
               AND attempted_at > (NOW() - INTERVAL {$mins} MINUTE)
               AND (email = :id OR ip_address = :ip)";
    $st = db()->prepare($sql);
    $st->execute([':id' => $identifier, ':ip' => $ip]);
    return (int) $st->fetchColumn();
}

function login_attempt_record(string $identifier, string $ip, bool $ok): void
{
    $st = db()->prepare(
        'INSERT INTO login_attempts (email, ip_address, was_success, attempted_at)
         VALUES (:id, :ip, :ok, NOW())'
    );
    $st->execute([':id' => $identifier, ':ip' => $ip, ':ok' => $ok ? 1 : 0]);

    // Now and then, drop records nobody needs (keeps the table small and
    // stops it holding old email/IP pairs forever).
    if (random_int(1, 50) === 1) {
        db()->exec('DELETE FROM login_attempts WHERE attempted_at < NOW() - INTERVAL 90 DAY');
        db()->exec('DELETE FROM password_resets WHERE expires_at < NOW() - INTERVAL 7 DAY');
    }
}

function login_is_locked(string $identifier, string $ip): bool
{
    return login_attempts_recent($identifier, $ip) >= LOGIN_MAX_ATTEMPTS;
}

/* =====================================================================
   TOKENS
   ===================================================================== */

/**
 * A URL-safe random token, returned as [plaintext, sha256].
 *
 * Only the hash is stored. A database leak therefore does not hand the
 * attacker working approval or reset links — the same reason passwords
 * are never stored in the clear.
 */
function make_token(int $bytes = 32): array
{
    $plain = bin2hex(random_bytes($bytes));
    return [$plain, hash('sha256', $plain)];
}

function hash_token(string $plain): string
{
    return hash('sha256', $plain);
}
