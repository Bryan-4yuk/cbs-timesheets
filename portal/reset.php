<?php
/**
 * Set a new password from a reset link — CBS Timesheet Portal
 *
 * The token arrives in the URL. It is looked up by SHA-256 hash, must be
 * unused and unexpired, and is consumed inside the same transaction that
 * changes the password — so a link cannot be replayed even if two people
 * open it at once.
 */

declare(strict_types=1);
require __DIR__ . '/includes/bootstrap.php';
require __DIR__ . '/includes/auth_layout.php';

/** Resolve a plaintext token to its live reset row, or null. */
function reset_row(string $plain): ?array
{
    if ($plain === '' || !preg_match('/^[a-f0-9]{64}$/', $plain)) {
        return null;
    }
    $st = db()->prepare(
        'SELECT r.id, r.user_id, r.expires_at, u.full_name, u.email
           FROM password_resets r
           JOIN users u ON u.id = r.user_id
          WHERE r.token_hash = :h
            AND r.used_at IS NULL
            AND r.expires_at > NOW()
            AND u.is_active = 1
          LIMIT 1'
    );
    $st->execute([':h' => hash_token($plain)]);
    return $st->fetch() ?: null;
}

// The token is carried through the POST in a hidden field rather than the
// query string, so it does not end up in the Referer header on submit.
$token = $_SERVER['REQUEST_METHOD'] === 'POST' ? post('token') : get('token');
$row   = reset_row($token);

$errors = [];
$done   = false;

if ($_SERVER['REQUEST_METHOD'] === 'POST' && $row) {
    csrf_require();

    $new     = $_POST['new_password'] ?? '';
    $confirm = $_POST['confirm_password'] ?? '';

    if ($new !== $confirm) {
        $errors[] = 'The two passwords do not match.';
    }
    foreach (password_problems($new, (string) $row['email'], (string) $row['full_name']) as $p) {
        $errors[] = $p;
    }

    if (!$errors) {
        $pdo = db();
        $pdo->beginTransaction();
        try {
            // Consume the token first, and only if it is still unused.
            // rowCount() of 0 means another request already claimed it.
            $claim = $pdo->prepare('UPDATE password_resets SET used_at = NOW() WHERE id = :id AND used_at IS NULL');
            $claim->execute([':id' => (int) $row['id']]);

            if ($claim->rowCount() !== 1) {
                $pdo->rollBack();
                $errors[] = 'That link has already been used.';
            } else {
                $pdo->prepare('UPDATE users SET password_hash = :h, must_change_password = 0 WHERE id = :id')
                    ->execute([':h' => password_store($new), ':id' => (int) $row['user_id']]);

                // Any other outstanding link for this account dies too.
                $pdo->prepare('UPDATE password_resets SET used_at = NOW() WHERE user_id = :id AND used_at IS NULL')
                    ->execute([':id' => (int) $row['user_id']]);

                $pdo->commit();

                audit_log('auth.reset_complete', (int) $row['user_id'], [
                    'entity_type' => 'users', 'entity_id' => (int) $row['user_id'],
                ]);

                // Clear the lockout so they can sign in immediately.
                db()->prepare('DELETE FROM login_attempts WHERE email = :e')
                    ->execute([':e' => $row['email']]);

                $done = true;
            }
        } catch (Throwable $ex) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $ex;
        }
    }
}
auth_start('Set a new password');
?>
    <span class="hazard-rule" aria-hidden="true"></span>

    <?php if ($done): ?>
        <h1 class="h-sub" style="margin-bottom:.75rem;">Password set</h1>
        <div class="alert alert--ok" role="status">
            You can sign in now with your new password.
        </div>
        <a class="btn btn--primary btn--block" href="index.php">Sign in</a>

    <?php elseif (!$row): ?>
        <h1 class="h-sub" style="margin-bottom:.75rem;">Link no longer valid</h1>
        <div class="alert alert--error" role="alert">
            This reset link has expired, has already been used, or was not complete.
            Reset links last <?= (int) RESET_TOKEN_TTL_HOURS ?> hours.
        </div>
        <a class="btn btn--primary btn--block" href="forgot.php">Request a new link</a>
        <div class="auth-foot">
            <a href="index.php">Back to sign in</a>
        </div>

    <?php else: ?>
        <h1 class="h-sub" style="margin-bottom:.4rem;">Set a new password</h1>
        <p class="u-muted" style="font-size:var(--step--1);margin-bottom:1.5rem;">
            For <?= e($row['email']) ?>
        </p>

        <?php foreach ($errors as $err): ?>
            <div class="alert alert--error" role="alert"><?= e($err) ?></div>
        <?php endforeach; ?>

        <form method="post" action="reset.php" data-guard novalidate>
            <?= csrf_field() ?>
            <input type="hidden" name="token" value="<?= e($token) ?>">
            <input type="hidden" name="username" value="<?= e($row['email']) ?>" autocomplete="username">

            <div class="field">
                <label for="new_password">New password</label>
                <div class="pw-wrap">
                    <input type="password" id="new_password" name="new_password" required autofocus
                           autocomplete="new-password" minlength="<?= (int) PASSWORD_MIN_LENGTH ?>">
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
                <label for="confirm_password">Confirm password</label>
                <div class="pw-wrap">
                    <input type="password" id="confirm_password" name="confirm_password" required
                           autocomplete="new-password">
                    <button class="pw-toggle" type="button" aria-label="Show password">
                        <i class="ri-eye-line" aria-hidden="true"></i>
                    </button>
                </div>
            </div>

            <button class="btn btn--primary btn--block" type="submit" data-busy="Saving…">
                Set password
            </button>
        </form>
    <?php endif; ?>
<?php auth_end(); ?>
