<?php
/**
 * Authentication and role-based access — CBS Timesheet Portal
 *
 * Roles (see schema.sql users.role):
 *   employee    logs their own hours
 *   supervisor  reviews and approves for projects they are assigned to
 *   admin       everything, plus user and project management
 */

declare(strict_types=1);

if (!defined('CBS_PORTAL')) {
    http_response_code(404);
    exit;
}

const ROLE_EMPLOYEE   = 'employee';
const ROLE_SUPERVISOR = 'supervisor';
const ROLE_ADMIN      = 'admin';

/* =====================================================================
   CURRENT USER
   ===================================================================== */

/**
 * The signed-in user, or null.
 *
 * Re-read from the database once per request rather than trusted from
 * the session: if an admin deactivates an account or changes a role
 * mid-session, that must take effect on the very next page load.
 */
function current_user(): ?array
{
    static $user = null;
    static $loaded = false;

    if ($loaded) {
        return $user;
    }
    $loaded = true;

    $id = $_SESSION['user_id'] ?? null;
    if (!$id) {
        return null;
    }

    $st = db()->prepare(
        'SELECT id, full_name, email, role, is_active, must_change_password, last_login_at
         FROM users WHERE id = :id LIMIT 1'
    );
    $st->execute([':id' => (int) $id]);
    $row = $st->fetch();

    if (!$row || (int) $row['is_active'] !== 1) {
        // Account gone or disabled — end the session immediately.
        auth_logout(false);
        return null;
    }

    $user = $row;
    return $user;
}

function is_logged_in(): bool
{
    return current_user() !== null;
}

function user_role(): ?string
{
    return current_user()['role'] ?? null;
}

function user_id(): ?int
{
    $u = current_user();
    return $u ? (int) $u['id'] : null;
}

/* =====================================================================
   AUTHORISATION
   ===================================================================== */

function has_role(string ...$roles): bool
{
    $r = user_role();
    return $r !== null && in_array($r, $roles, true);
}

/** Admins inherit supervisor rights; supervisors do not inherit admin. */
function can_review(): bool
{
    return has_role(ROLE_SUPERVISOR, ROLE_ADMIN);
}

function is_admin(): bool
{
    return has_role(ROLE_ADMIN);
}

/**
 * Gate a page. Redirects rather than 403s so a user who simply timed out
 * lands back on the login form with their destination preserved.
 */
function require_login(): void
{
    if (is_logged_in()) {
        return;
    }
    $_SESSION['intended'] = $_SERVER['REQUEST_URI'] ?? 'dashboard.php';
    flash('info', 'Please sign in to continue.');
    redirect('index.php');
}

function require_role(string ...$roles): void
{
    require_login();
    if (!has_role(...$roles)) {
        audit_log('authz.deny', user_id(), [
            'required' => implode(',', $roles),
            'actual'   => user_role(),
            'uri'      => $_SERVER['REQUEST_URI'] ?? '',
        ]);
        http_response_code(403);
        flash('error', 'You do not have access to that page.');
        redirect('dashboard.php');
    }
}

/* =====================================================================
   LOGIN / LOGOUT
   ===================================================================== */

/**
 * Attempt a sign-in.
 *
 * @return array{ok:bool, error?:string}
 */
function auth_login(string $email, string $password): array
{
    $email = strtolower(trim($email));
    $ip    = client_ip();

    if ($email === '' || $password === '') {
        return ['ok' => false, 'error' => 'Enter your email and password.'];
    }

    if (login_is_locked($email, $ip)) {
        audit_log('auth.locked', null, ['email' => $email]);
        return ['ok' => false, 'error' =>
            'Too many failed attempts. Try again in ' . LOGIN_LOCKOUT_MINUTES . ' minutes.'];
    }

    $st = db()->prepare(
        'SELECT id, full_name, email, password_hash, role, is_active, account_status, must_change_password
         FROM users WHERE email = :email LIMIT 1'
    );
    $st->execute([':email' => $email]);
    $user = $st->fetch();

    // Always run a hash comparison, even when the account does not exist,
    // so response time does not reveal which emails are registered.
    // The fallback is a real cost-12 hash (of a random phrase), so the
    // check takes the same time as for a real account.
    $hash = $user['password_hash'] ?? '$2y$12$xxw5x6R1xyufmFP/4RA0luZHLefAFlutelMy13PsldQbgKckji38S';
    $ok   = password_verify($password, $hash);

    if (!$user || !$ok) {
        login_attempt_record($email, $ip, false);
        audit_log('auth.fail', null, ['email' => $email]);
        // One message for both cases: never confirm an address exists.
        return ['ok' => false, 'error' => 'That email and password do not match.'];
    }

    // Self sign-up: the password is right, so it is safe to say why.
    if (($user['account_status'] ?? 'active') === 'pending') {
        audit_log('auth.pending', (int) $user['id'], []);
        return ['ok' => false, 'error' =>
            'Your account is waiting for approval. You can sign in once the office approves it.'];
    }
    if (($user['account_status'] ?? 'active') === 'declined') {
        audit_log('auth.declined', (int) $user['id'], []);
        return ['ok' => false, 'error' =>
            'This account was not approved. Contact the office if you think this is a mistake.'];
    }

    if ((int) $user['is_active'] !== 1) {
        login_attempt_record($email, $ip, false);
        audit_log('auth.inactive', (int) $user['id'], []);
        return ['ok' => false, 'error' =>
            'This account is not active. Contact your administrator.'];
    }

    // Opportunistic rehash if the cost factor has since been raised.
    if (password_needs_rehash($user['password_hash'], PASSWORD_BCRYPT, ['cost' => BCRYPT_COST])) {
        $up = db()->prepare('UPDATE users SET password_hash = :h WHERE id = :id');
        $up->execute([':h' => password_hash($password, PASSWORD_BCRYPT, ['cost' => BCRYPT_COST]),
                      ':id' => (int) $user['id']]);
    }

    session_rotate();                     // defeat session fixation
    $_SESSION['user_id']   = (int) $user['id'];
    $_SESSION['last_seen'] = time();
    unset($_SESSION['csrf']);             // new session, new token

    db()->prepare('UPDATE users SET last_login_at = NOW() WHERE id = :id')
        ->execute([':id' => (int) $user['id']]);

    login_attempt_record($email, $ip, true);
    audit_log('auth.login', (int) $user['id'], ['role' => $user['role']]);

    return ['ok' => true];
}

function auth_logout(bool $withMessage = true): void
{
    $id = $_SESSION['user_id'] ?? null;
    if ($id) {
        audit_log('auth.logout', (int) $id);
    }

    $_SESSION = [];

    // Expire the cookie as well as the server-side data, or the browser
    // keeps presenting a dead session ID on every request.
    if (ini_get('session.use_cookies')) {
        $p = session_get_cookie_params();
        setcookie(session_name(), '', [
            'expires'  => time() - 42000,
            'path'     => $p['path'],
            'domain'   => $p['domain'],
            'secure'   => $p['secure'],
            'httponly' => $p['httponly'],
            'samesite' => $p['samesite'] ?? 'Lax',
        ]);
    }

    session_destroy();

    if ($withMessage) {
        session_start();
        flash('ok', 'You have been signed out.');
    }
}

/* =====================================================================
   PASSWORDS
   ===================================================================== */

/**
 * Policy check.
 *
 * Length first: NIST 800-63B treats length as the dominant factor and
 * warns that forced composition rules push people toward predictable
 * substitutions. A 12-character minimum with a simple variety check is
 * the useful middle ground for a workforce app.
 *
 * @return string[] Empty when acceptable.
 */
function password_problems(string $pw, string $email = '', string $name = ''): array
{
    $problems = [];

    if (mb_strlen($pw) < PASSWORD_MIN_LENGTH) {
        $problems[] = 'Use at least ' . PASSWORD_MIN_LENGTH . ' characters.';
    }
    if (strlen($pw) > 72) {
        // bcrypt only reads the first 72 bytes; longer would give a false
        // sense of strength.
        $problems[] = 'Keep it under 72 characters.';
    }
    if (!preg_match('/[A-Za-z]/', $pw) || !preg_match('/[0-9]/', $pw)) {
        $problems[] = 'Include at least one letter and one number.';
    }

    $lower = mb_strtolower($pw);
    foreach (['password', 'caseybrown', 'timesheet', '123456', 'qwerty', 'welcome'] as $bad) {
        if (str_contains($lower, $bad)) {
            $problems[] = 'That contains a word attackers guess first.';
            break;
        }
    }

    // Reusing your own name or email local-part is the most common
    // real-world weak password in a small workforce.
    $local = strtolower(explode('@', $email)[0] ?? '');
    if ($local !== '' && mb_strlen($local) >= 4 && str_contains($lower, $local)) {
        $problems[] = 'Do not use your email address in your password.';
    }
    foreach (explode(' ', strtolower($name)) as $part) {
        if (mb_strlen($part) >= 4 && str_contains($lower, $part)) {
            $problems[] = 'Do not use your own name in your password.';
            break;
        }
    }

    return array_values(array_unique($problems));
}

function password_store(string $pw): string
{
    return password_hash($pw, PASSWORD_BCRYPT, ['cost' => BCRYPT_COST]);
}
