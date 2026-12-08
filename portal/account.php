<?php
/**
 * Account — CBS Timesheet Portal
 *
 * Password change is live here because the schema carries
 * users.must_change_password: an admin-created account is unusable in
 * practice until the person can set their own password.
 */

declare(strict_types=1);
require __DIR__ . '/includes/bootstrap.php';
require __DIR__ . '/includes/layout.php';

require_login();

$user   = current_user();
$errors = [];

if ($_SERVER['REQUEST_METHOD'] === 'POST' && post('action') === 'password') {
    csrf_require();

    $current = $_POST['current_password'] ?? '';
    $new     = $_POST['new_password'] ?? '';
    $confirm = $_POST['confirm_password'] ?? '';

    // Re-read the hash: current_user() deliberately does not select it.
    $st = db()->prepare('SELECT password_hash FROM users WHERE id = :id LIMIT 1');
    $st->execute([':id' => (int) $user['id']]);
    $hash = (string) $st->fetchColumn();

    if (!password_verify($current, $hash)) {
        $errors[] = 'Your current password is not correct.';
    }
    if ($new !== $confirm) {
        $errors[] = 'The two new passwords do not match.';
    }
    if (hash_equals($hash, '') === false && password_verify($new, $hash)) {
        $errors[] = 'Choose a password you have not used here before.';
    }
    foreach (password_problems($new, (string) $user['email'], (string) $user['full_name']) as $p) {
        $errors[] = $p;
    }

    if (!$errors) {
        db()->prepare('UPDATE users SET password_hash = :h, must_change_password = 0 WHERE id = :id')
            ->execute([':h' => password_store($new), ':id' => (int) $user['id']]);

        audit_log('user.password_change', (int) $user['id'], [
            'entity_type' => 'users', 'entity_id' => (int) $user['id'],
        ]);

        // A password change is a privilege change: rotate the session so a
        // stolen pre-change cookie stops working.
        session_rotate();

        flash('ok', 'Password updated.', 'Done');
        redirect('account.php');
    }
}

layout_start('Account');
?>

<span class="eyebrow">Your account</span>
<h1 class="h-page" style="margin-bottom:1.5rem;"><?= e($user['full_name']) ?></h1>

<?php if ((int) $user['must_change_password'] === 1): ?>
    <div class="alert alert--error" role="alert">
        <strong>Set your own password.</strong>
        This account is still on the password an administrator issued.
    </div>
<?php endif; ?>

<div class="card">
    <h2 class="h-sub" style="margin-bottom:1rem;">Details</h2>
    <dl style="margin:0;display:grid;grid-template-columns:auto 1fr;gap:.5rem 1.25rem;font-size:var(--step--1);">
        <dt class="u-muted">Email</dt><dd style="margin:0;"><?= e($user['email']) ?></dd>
        <dt class="u-muted">Role</dt><dd style="margin:0;"><?= e(ucfirst((string) $user['role'])) ?></dd>
        <dt class="u-muted">Last sign-in</dt><dd style="margin:0;" class="tnum"><?= e(fmt_datetime($user['last_login_at'])) ?></dd>
    </dl>
    <p class="u-muted" style="font-size:var(--step--2);margin:1rem 0 0;">
        Your name, email and role are managed by an administrator.
    </p>
</div>

<div class="card card--accent" id="password">
    <h2 class="h-sub" style="margin-bottom:1rem;">Change password</h2>

    <?php foreach ($errors as $err): ?>
        <div class="alert alert--error" role="alert"><?= e($err) ?></div>
    <?php endforeach; ?>

    <form method="post" action="account.php#password" data-guard novalidate>
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="password">
        <input type="hidden" name="username" value="<?= e($user['email']) ?>" autocomplete="username">

        <div class="field">
            <label for="current_password">Current password</label>
            <div class="pw-wrap">
                <input type="password" id="current_password" name="current_password"
                       autocomplete="current-password" required>
                <button class="pw-toggle" type="button" aria-label="Show password">
                    <i class="ri-eye-line" aria-hidden="true"></i>
                </button>
            </div>
        </div>

        <div class="field">
            <label for="new_password">New password</label>
            <div class="pw-wrap">
                <input type="password" id="new_password" name="new_password"
                       autocomplete="new-password" required
                       minlength="<?= (int) PASSWORD_MIN_LENGTH ?>">
                <button class="pw-toggle" type="button" aria-label="Show password">
                    <i class="ri-eye-line" aria-hidden="true"></i>
                </button>
            </div>
            <p class="field__hint">
                At least <?= (int) PASSWORD_MIN_LENGTH ?> characters, with a letter and a number.
                A short phrase you will remember beats a scrambled word you will not.
            </p>
        </div>

        <div class="field">
            <label for="confirm_password">Confirm new password</label>
            <div class="pw-wrap">
                <input type="password" id="confirm_password" name="confirm_password"
                       autocomplete="new-password" required>
                <button class="pw-toggle" type="button" aria-label="Show password">
                    <i class="ri-eye-line" aria-hidden="true"></i>
                </button>
            </div>
        </div>

        <button class="btn btn--primary btn--block" type="submit" data-busy="Saving…">
            Update password
        </button>
    </form>
</div>

<div class="card">
    <h2 class="h-sub" style="margin-bottom:.75rem;">This device</h2>
    <p class="u-muted" style="font-size:var(--step--1);">
        You are signed out automatically after <?= (int) SESSION_IDLE_MINUTES ?> minutes
        of inactivity. On a shared or site phone, sign out when you are finished.
    </p>
    <a class="btn btn--danger" href="logout.php">
        <i class="ri-logout-box-r-line" aria-hidden="true"></i> Sign out
    </a>
</div>

<?php layout_end(); ?>
