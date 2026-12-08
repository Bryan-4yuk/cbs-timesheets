<?php
/**
 * Request a password reset — CBS Timesheet Portal
 *
 * Public page. Uses a standalone auth layout rather than the app shell,
 * which would show a portal navigation bar to someone not signed in.
 *
 * Two rules drive the whole design:
 *   1. The response is identical whether or not the address exists.
 *      Anything else turns this form into a staff directory.
 *   2. Only the SHA-256 of the token is stored, so a database leak does
 *      not hand out working reset links.
 */

declare(strict_types=1);
require __DIR__ . '/includes/bootstrap.php';
require __DIR__ . '/includes/auth_layout.php';

$done  = false;
$error = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_require();

    $email = mb_strtolower(post('email'));
    $ip    = client_ip();

    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        $error = 'Enter a valid email address.';
    } elseif (login_is_locked($email, $ip)) {
        // Reuses the login limiter so this form cannot be used to bypass it.
        $error = 'Too many attempts. Try again in ' . LOGIN_LOCKOUT_MINUTES . ' minutes.';
    } else {
        login_attempt_record($email, $ip, false);

        $st = db()->prepare('SELECT id, full_name, email FROM users WHERE email = :e AND is_active = 1 LIMIT 1');
        $st->execute([':e' => $email]);
        $user = $st->fetch();

        if ($user) {
            // Invalidate anything outstanding, so a forwarded older email
            // stops working the moment a new one is requested.
            db()->prepare('UPDATE password_resets SET used_at = NOW() WHERE user_id = :id AND used_at IS NULL')
                ->execute([':id' => (int) $user['id']]);

            [$plain, $hash] = make_token(32);

            db()->prepare(
                'INSERT INTO password_resets (user_id, token_hash, expires_at)
                 VALUES (:uid, :h, DATE_ADD(NOW(), INTERVAL ' . (int) RESET_TOKEN_TTL_HOURS . ' HOUR))'
            )->execute([':uid' => (int) $user['id'], ':h' => $hash]);

            $link = APP_BASE_URL . '/reset.php?token=' . urlencode($plain);

            mail_password_reset((string) $user['email'], (string) $user['full_name'],
                                $link, (int) RESET_TOKEN_TTL_HOURS);

            audit_log('auth.reset_requested', (int) $user['id'], [
                'entity_type' => 'users', 'entity_id' => (int) $user['id'],
            ]);
        } else {
            // Deliberately does the same visible work for an unknown address.
            audit_log('auth.reset_unknown', null, ['email' => $email]);
        }

        $done = true;
    }
}
auth_start('Forgotten password');
?>
    <span class="hazard-rule" aria-hidden="true"></span>

    <?php if ($done): ?>
        <h1 class="h-sub" style="margin-bottom:.75rem;">Check your email</h1>
        <div class="alert alert--ok" role="status">
            If that address has an account, a reset link is on its way.
            It works once and expires in <?= (int) RESET_TOKEN_TTL_HOURS ?> hours.
        </div>
        <p class="u-muted" style="font-size:var(--step--1);">
            Nothing arrived? Check the junk folder, then call the office on
            <a href="tel:+17805550100" class="tnum">780-555-0100</a>.
        </p>
        <div class="auth-foot">
            <a class="btn btn--ghost btn--block" href="index.php">Back to sign in</a>
        </div>

    <?php else: ?>
        <h1 class="h-sub" style="margin-bottom:.4rem;">Forgotten password</h1>
        <p class="u-muted" style="font-size:var(--step--1);margin-bottom:1.5rem;">
            Enter your work email and we will send you a link to set a new password.
        </p>

        <?php if ($error !== ''): ?>
            <div class="alert alert--error" role="alert"><?= e($error) ?></div>
        <?php endif; ?>

        <form method="post" action="forgot.php" data-guard novalidate>
            <?= csrf_field() ?>
            <div class="field">
                <label for="email">Email address</label>
                <input type="email" id="email" name="email" required autofocus
                       autocomplete="username" inputmode="email"
                       autocapitalize="none" spellcheck="false">
            </div>
            <button class="btn btn--primary btn--block" type="submit" data-busy="Sending…">
                Send reset link
            </button>
        </form>

        <div class="auth-foot">
            <a class="btn btn--ghost btn--block" href="index.php">Back to sign in</a>
        </div>
    <?php endif; ?>
<?php auth_end(); ?>
