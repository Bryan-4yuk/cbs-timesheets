<?php
/**
 * Sign-in — CBS Timesheet Portal
 */

declare(strict_types=1);
require __DIR__ . '/includes/bootstrap.php';
require __DIR__ . '/includes/auth_layout.php';

if (is_logged_in()) {
    redirect('dashboard.php');
}

$error = '';
$email = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_require();

    $email  = post('email');
    $result = auth_login($email, $_POST['password'] ?? '');

    if ($result['ok']) {
        // Only ever resume a path inside this portal.
        $next = $_SESSION['intended'] ?? 'dashboard.php';
        unset($_SESSION['intended']);
        $next = basename(parse_url($next, PHP_URL_PATH) ?: 'dashboard.php');
        if (!preg_match('/^[a-z0-9_-]+\.php$/', $next)) {
            $next = 'dashboard.php';
        }

        flash('ok', 'Signed in. Welcome back.', current_user()['full_name'] ?? '');
        redirect($next);
    }

    $error = $result['error'];
}
auth_start('Sign in');
?>
    <span class="hazard-rule" aria-hidden="true"></span>
    <h1 class="h-page" style="margin-bottom:.4rem;">Welcome back</h1>
    <p class="u-muted" style="margin-bottom:1.5rem;">
        Sign in to log your hours.
    </p>

    <?= flash_render() ?>

    <?php if ($error !== ''): ?>
        <div class="alert alert--error" role="alert"><?= e($error) ?></div>
    <?php endif; ?>

    <form method="post" action="index.php" data-guard novalidate>
        <?= csrf_field() ?>

        <div class="field">
            <label for="email">Email address</label>
            <input type="email" id="email" name="email"
                   value="<?= e($email) ?>"
                   autocomplete="username" inputmode="email"
                   autocapitalize="none" spellcheck="false"
                   required autofocus
                   <?= $error !== '' ? 'aria-invalid="true"' : '' ?>>
        </div>

        <div class="field">
            <label for="password">Password</label>
            <div class="pw-wrap">
                <input type="password" id="password" name="password"
                       autocomplete="current-password" required
                       <?= $error !== '' ? 'aria-invalid="true"' : '' ?>>
                <button class="pw-toggle" type="button" aria-label="Show password">
                    <i class="ri-eye-line" aria-hidden="true"></i>
                </button>
            </div>
        </div>

        <button class="btn btn--primary btn--block" type="submit" data-busy="Signing in…">
            Sign in <i class="ri-arrow-right-line" aria-hidden="true"></i>
        </button>
    </form>

    <div class="auth-foot">
        <p style="margin:0 0 .6rem;">
            <a href="forgot.php">Forgotten your password?</a>
        </p>
<?php if (ALLOW_SELF_REGISTRATION): ?>
        <p style="margin:0;">
            New to CBS? <a href="register.php">Create an account</a> &mdash;
            you can sign in once the office approves it.
        </p>
<?php else: ?>
        <p style="margin:0;">
            Accounts are created by an administrator. If you do not have one,
            contact <a href="mailto:<?= e(MAIL_FROM_ADDRESS) ?>">the office</a>.
        </p>
<?php endif; ?>
    </div>
<?php auth_end(); ?>
