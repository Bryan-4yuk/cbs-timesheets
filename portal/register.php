<?php
/**
 * Create an account — CBS Timesheet Portal
 *
 * Staff sign themselves up with an email and password. The account is
 * created as 'pending' and inactive: it cannot sign in, and it does not
 * appear anywhere hours are booked, until an admin approves it on the
 * People page. Every sign-up is an employee; only an admin can raise a
 * role.
 */

declare(strict_types=1);
require __DIR__ . '/includes/bootstrap.php';
require __DIR__ . '/includes/auth_layout.php';

if (!ALLOW_SELF_REGISTRATION) {
    redirect('index.php');
}
if (is_logged_in()) {
    redirect('dashboard.php');
}

const SIGNUPS_PER_IP_PER_HOUR = 5;
const MAX_PENDING_SIGNUPS     = 25;   // a flood can't bury the office
const MIN_FORM_SECONDS        = 4;    // people can't fill this in faster

$errors = [];
$done   = false;
$name = $email = $phone = $position = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_require();

    $name     = trim(mb_substr(post('full_name'), 0, 100));
    $email    = strtolower(trim(mb_substr(post('email'), 0, 150)));
    $phone    = trim(mb_substr(post('phone'), 0, 30));
    $position = trim(mb_substr(post('position'), 0, 100));
    $pw       = post_secret('password');
    $pw2      = post_secret('password_confirm');

    // Bots: a hidden field people never see, and a form filled in faster
    // than anyone can type. They get the normal "thanks" screen, so they
    // learn nothing, but no account is made.
    $startedAt = (int) ($_SESSION['signup_form_at'] ?? 0);
    if (post('website') !== '' || $startedAt === 0 || time() - $startedAt < MIN_FORM_SECONDS) {
        audit_log('auth.register_bot', null, ['email' => $email]);
        $done = true;
    }

    // A sign-up form is a spam target: cap it per address per hour
    // (attempts on existing emails and bot tries count too).
    $rl = db()->prepare(
        "SELECT COUNT(*) FROM audit_logs
          WHERE action_type IN ('auth.register', 'auth.register_duplicate', 'auth.register_bot')
            AND ip_address = :ip AND created_at > (NOW() - INTERVAL 1 HOUR)"
    );
    $rl->execute([':ip' => client_ip()]);
    if (!$done && (int) $rl->fetchColumn() >= SIGNUPS_PER_IP_PER_HOUR) {
        $errors[] = 'Too many accounts were requested from this connection. Try again in an hour.';
    }

    $pending = (int) db()->query("SELECT COUNT(*) FROM users WHERE account_status = 'pending'")->fetchColumn();
    if (!$done && $pending >= MAX_PENDING_SIGNUPS) {
        audit_log('auth.register_paused', null, ['pending' => $pending]);
        $errors[] = 'New sign-ups are paused while the office catches up. Please call the office.';
    }

    if (mb_strlen($name) < 3 || !str_contains($name, ' ')
        || !preg_match("/^[\p{L}\p{M}][\p{L}\p{M}' .-]+$/u", $name)) {
        $errors[] = 'Enter your first and last name (letters only).';
    }
    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        $errors[] = 'Enter a valid email address.';
    } else {
        // The domain has to exist and accept mail, or the approval email
        // could never reach them.
        $domain = substr(strrchr($email, '@') ?: '', 1);
        // (If the server can't look anything up, even gmail.com, skip the
        // check rather than turn every real person away.)
        if (!checkdnsrr($domain, 'MX') && !checkdnsrr($domain, 'A') && checkdnsrr('gmail.com', 'MX')) {
            $errors[] = 'That email address does not look real. Check the part after the @.';
        }
    }
    if ($phone !== '' && !preg_match('/^\+?[0-9 ().-]{7,25}$/', $phone)) {
        $errors[] = 'Enter the phone number with digits only.';
    }
    if ($position !== '' && (has_link_or_markup($position)
        || !preg_match("~^[\p{L}\p{M}\p{N} '&/().,-]+$~u", $position))) {
        $errors[] = 'Enter your position as plain words, for example Safety Officer.';
    }
    if ($pw !== $pw2) {
        $errors[] = 'The two passwords do not match.';
    }
    $errors = array_merge($errors, password_problems($pw, $email, $name));

    if (!$errors) {
        $chk = db()->prepare('SELECT 1 FROM users WHERE email = :e LIMIT 1');
        $chk->execute([':e' => $email]);
        if ($chk->fetchColumn()) {
            // Same screen as a new sign-up: never confirm which emails exist.
            audit_log('auth.register_duplicate', null, ['email' => $email]);
            $done = true;
        }
    }

    if (!$errors && !$done) {
        db()->prepare(
            "INSERT INTO users (full_name, email, password_hash, role, phone, position,
                                is_active, account_status, must_change_password)
             VALUES (:n, :e, :h, 'employee', :p, :pos, 0, 'pending', 0)"
        )->execute([
            ':n' => $name, ':e' => $email, ':h' => password_store($pw),
            ':p' => $phone !== '' ? $phone : null,
            ':pos' => $position !== '' ? $position : null,
        ]);
        $newId = (int) db()->lastInsertId();

        audit_log('auth.register', $newId, [
            'entity_type' => 'users', 'entity_id' => $newId, 'email' => $email,
        ]);

        // Let the admins know. Mail failure must not lose the sign-up.
        $admins = db()->query(
            "SELECT email, full_name FROM users WHERE role = 'admin' AND is_active = 1"
        )->fetchAll();
        foreach ($admins as $a) {
            mail_signup_waiting((string) $a['email'], (string) $a['full_name'], $name, $email);
        }
        $done = true;
    }
}

if (!$done) {
    $_SESSION['signup_form_at'] = time();   // starts the bot timer
}
auth_start('Create an account');
?>
    <span class="hazard-rule" aria-hidden="true"></span>

<?php if ($done): ?>
    <h1 class="h-page" style="margin-bottom:.5rem;">Thanks, you're nearly in</h1>
    <div class="alert alert--ok" role="status">
        <div>
            Your account request was sent to the office. You'll get an email
            when it is approved, then you can sign in with the password you chose.
        </div>
    </div>
    <a class="btn btn--ghost btn--block" href="index.php">
        <i class="ri-arrow-left-line" aria-hidden="true"></i> Back to sign in
    </a>
<?php else: ?>
    <h1 class="h-page" style="margin-bottom:.4rem;">Create your account</h1>
    <p class="u-muted" style="margin-bottom:1.5rem;">
        For Casey Brown Service staff. The office approves every new account
        before it can be used.
    </p>

    <?php foreach ($errors as $err): ?>
        <div class="alert alert--error" role="alert"><div><?= e($err) ?></div></div>
    <?php endforeach; ?>

    <form method="post" action="register.php" data-guard novalidate>
        <?= csrf_field() ?>

        <!-- Bot trap: hidden from people and screen readers; bots fill it. -->
        <div style="position:absolute;left:-10000px;width:1px;height:1px;overflow:hidden;" aria-hidden="true">
            <label for="website">Leave this empty</label>
            <input type="text" id="website" name="website" value="" tabindex="-1" autocomplete="off">
        </div>

        <div class="field">
            <label for="full_name">Full name</label>
            <input type="text" id="full_name" name="full_name" value="<?= e($name) ?>"
                   autocomplete="name" required autofocus>
        </div>

        <div class="field">
            <label for="email">Email address</label>
            <input type="email" id="email" name="email" value="<?= e($email) ?>"
                   autocomplete="email" inputmode="email" autocapitalize="none"
                   spellcheck="false" required>
        </div>

        <div class="input-group">
            <div class="field">
                <label for="phone">Phone <span class="u-muted">(optional)</span></label>
                <input type="tel" id="phone" name="phone" value="<?= e($phone) ?>" autocomplete="tel">
            </div>
            <div class="field">
                <label for="position">Position <span class="u-muted">(optional)</span></label>
                <input type="text" id="position" name="position" value="<?= e($position) ?>"
                       placeholder="HSE Coordinator">
            </div>
        </div>

        <div class="field">
            <label for="password">Password</label>
            <div class="pw-wrap">
                <input type="password" id="password" name="password"
                       autocomplete="new-password" required minlength="<?= (int) PASSWORD_MIN_LENGTH ?>">
                <button class="pw-toggle" type="button" aria-label="Show password">
                    <i class="ri-eye-line" aria-hidden="true"></i>
                </button>
            </div>
            <p class="field__hint">At least <?= (int) PASSWORD_MIN_LENGTH ?> characters, with a letter and a number.</p>
        </div>

        <div class="field">
            <label for="password_confirm">Type it again</label>
            <div class="pw-wrap">
                <input type="password" id="password_confirm" name="password_confirm"
                       autocomplete="new-password" required>
                <button class="pw-toggle" type="button" aria-label="Show password">
                    <i class="ri-eye-line" aria-hidden="true"></i>
                </button>
            </div>
        </div>

        <button class="btn btn--primary btn--block" type="submit" data-busy="Sending…">
            Request my account <i class="ri-arrow-right-line" aria-hidden="true"></i>
        </button>
    </form>

    <div class="auth-foot">
        Already have an account? <a href="index.php">Sign in</a>
    </div>
<?php endif; ?>
<?php auth_end(); ?>
