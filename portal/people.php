<?php
/**
 * People — CBS Timesheet Portal (SRS Module 6, admin)
 *
 * Accounts are created here by an admin, or by staff themselves on the
 * sign-up page. A self-made account waits at the top of this page as
 * 'pending' and cannot sign in until an admin approves it.
 */

declare(strict_types=1);
require __DIR__ . '/includes/bootstrap.php';
require __DIR__ . '/includes/layout.php';

require_role(ROLE_ADMIN);

$me     = (int) user_id();
$errors = [];

/** A readable first password. Ambiguous characters removed — this gets
 *  read over the phone and typed with gloves on. */
function temp_password(): string
{
    $alphabet = 'ABCDEFGHJKLMNPQRSTUVWXYZ' . 'abcdefghijkmnopqrstuvwxyz' . '23456789';
    $out = '';
    for ($i = 0; $i < 14; $i++) {
        $out .= $alphabet[random_int(0, strlen($alphabet) - 1)];
    }
    return $out;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_require();
    $action = post('action');

    /* ---- Create ------------------------------------------------------ */
    if ($action === 'create') {
        $name  = mb_substr(post('full_name'), 0, 100);
        $email = mb_strtolower(mb_substr(post('email'), 0, 150));
        $role  = post('role');
        $phone = mb_substr(post('phone'), 0, 30);
        $position = mb_substr(post('position'), 0, 100);

        if ($name === '') {
            $errors[] = 'Enter the person&rsquo;s full name.';
        }
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $errors[] = 'That is not a valid email address.';
        }
        if (!in_array($role, ['employee', 'supervisor', 'admin'], true)) {
            $errors[] = 'Choose a role.';
        }

        if (!$errors) {
            $st = db()->prepare('SELECT COUNT(*) FROM users WHERE email = :e');
            $st->execute([':e' => $email]);
            if ((int) $st->fetchColumn() > 0) {
                $errors[] = 'An account already exists with that email.';
            }
        }

        if (!$errors) {
            $temp = temp_password();

            db()->prepare(
                'INSERT INTO users (full_name, email, password_hash, role, phone, position,
                                    is_active, account_status, must_change_password)
                 VALUES (:n, :e, :h, :r, :p, :pos, 1, \'active\', 1)'
            )->execute([
                ':n' => $name, ':e' => $email,
                ':h' => password_store($temp),
                ':r' => $role, ':p' => $phone !== '' ? $phone : null,
                ':pos' => $position !== '' ? $position : null,
            ]);

            $newId = (int) db()->lastInsertId();

            audit_log('user.create', $me, [
                'entity_type' => 'users', 'entity_id' => $newId,
                'email' => $email, 'role' => $role,
            ]);

            $sent = mail_account_created($email, $name, $temp);

            flash(
                $sent ? 'ok' : 'info',
                $sent
                    ? $name . ' created. Their sign-in details have been emailed.'
                    : $name . ' created, but the email did not send. First password: ' . $temp,
                'Account created'
            );
            redirect('people.php');
        }

        foreach ($errors as $err) {
            flash('error', $err);
        }
        redirect('people.php#new');
    }

    /* ---- Approve or decline a self sign-up ---------------------------- */
    if ($action === 'approve' || $action === 'decline') {
        $target = (int) post('user_id', '0');
        $st = db()->prepare("SELECT full_name, email, account_status FROM users WHERE id = :id");
        $st->execute([':id' => $target]);
        $u = $st->fetch();

        if (!$u || $u['account_status'] === 'active') {
            flash('error', 'That account is not waiting for a decision.');
            redirect('people.php');
        }

        if ($action === 'approve') {
            db()->prepare("UPDATE users SET account_status = 'active', is_active = 1 WHERE id = :id")
                ->execute([':id' => $target]);
            audit_log('user.approve', $me, ['entity_type' => 'users', 'entity_id' => $target]);
            $sent = mail_signup_approved((string) $u['email'], (string) $u['full_name']);
            flash('ok', $u['full_name'] . ' can sign in now.' . ($sent ? ' They were emailed.' : ''), 'Approved');
        } else {
            db()->prepare("UPDATE users SET account_status = 'declined', is_active = 0 WHERE id = :id")
                ->execute([':id' => $target]);
            audit_log('user.decline', $me, ['entity_type' => 'users', 'entity_id' => $target]);
            flash('ok', $u['full_name'] . '\'s request was declined.');
        }
        redirect('people.php');
    }

    /* ---- Position (job title printed on timesheets) -------------------- */
    if ($action === 'set_position') {
        $target = (int) post('user_id', '0');
        $pos = trim(mb_substr(post('position'), 0, 100));
        db()->prepare('UPDATE users SET position = :p WHERE id = :id')
            ->execute([':p' => $pos !== '' ? $pos : null, ':id' => $target]);
        audit_log('user.set_position', $me, ['entity_type' => 'users', 'entity_id' => $target]);
        flash('ok', 'Position saved.');
        redirect('people.php#u-' . $target);
    }

    /* ---- Activate / deactivate --------------------------------------- */
    if ($action === 'toggle_active') {
        $target = (int) post('user_id', '0');

        if ($target === $me) {
            flash('error', 'You cannot deactivate your own account.');
            redirect('people.php');
        }

        $st = db()->prepare('SELECT full_name, is_active, role FROM users WHERE id = :id');
        $st->execute([':id' => $target]);
        $u = $st->fetch();

        if (!$u) {
            flash('error', 'No such account.');
            redirect('people.php');
        }

        // Never leave the system with no way in.
        if ((int) $u['is_active'] === 1 && $u['role'] === ROLE_ADMIN) {
            $c = db()->query("SELECT COUNT(*) FROM users WHERE role='admin' AND is_active=1");
            if ((int) $c->fetchColumn() <= 1) {
                flash('error', 'That is the last active administrator. Promote someone else first.');
                redirect('people.php');
            }
        }

        $now = (int) $u['is_active'] === 1 ? 0 : 1;
        db()->prepare('UPDATE users SET is_active = :a WHERE id = :id')
            ->execute([':a' => $now, ':id' => $target]);

        audit_log($now ? 'user.activate' : 'user.deactivate', $me, [
            'entity_type' => 'users', 'entity_id' => $target,
        ]);

        flash('ok', $u['full_name'] . ($now ? ' reactivated.' : ' deactivated. Their timesheets are kept.'));
        redirect('people.php');
    }

    /* ---- Change role ------------------------------------------------- */
    if ($action === 'set_role') {
        $target = (int) post('user_id', '0');
        $role   = post('role');

        if (!in_array($role, ['employee', 'supervisor', 'admin'], true)) {
            flash('error', 'Not a valid role.');
            redirect('people.php');
        }
        if ($target === $me && $role !== ROLE_ADMIN) {
            flash('error', 'You cannot remove your own administrator access.');
            redirect('people.php');
        }

        db()->prepare('UPDATE users SET role = :r WHERE id = :id')
            ->execute([':r' => $role, ':id' => $target]);

        audit_log('user.set_role', $me, [
            'entity_type' => 'users', 'entity_id' => $target, 'role' => $role,
        ]);

        flash('ok', 'Role updated.');
        redirect('people.php');
    }

    /* ---- Reset someone's password ------------------------------------ */
    if ($action === 'reset_password') {
        $target = (int) post('user_id', '0');

        $st = db()->prepare('SELECT full_name, email FROM users WHERE id = :id');
        $st->execute([':id' => $target]);
        $u = $st->fetch();

        if (!$u) {
            flash('error', 'No such account.');
            redirect('people.php');
        }

        $temp = temp_password();
        db()->prepare('UPDATE users SET password_hash = :h, must_change_password = 1 WHERE id = :id')
            ->execute([':h' => password_store($temp), ':id' => $target]);

        // Kill any outstanding self-service reset links for this account.
        db()->prepare('UPDATE password_resets SET used_at = NOW() WHERE user_id = :id AND used_at IS NULL')
            ->execute([':id' => $target]);

        audit_log('user.admin_password_reset', $me, [
            'entity_type' => 'users', 'entity_id' => $target,
        ]);

        $sent = mail_account_created((string) $u['email'], (string) $u['full_name'], $temp);

        flash($sent ? 'ok' : 'info',
            $sent ? 'New password emailed to ' . $u['full_name'] . '.'
                  : 'Password reset, but email failed. New password: ' . $temp);
        redirect('people.php');
    }
}

/* --- Read ------------------------------------------------------------ */
$users = db()->query(
    "SELECT u.id, u.full_name, u.email, u.role, u.phone, u.position, u.is_active,
            u.account_status, u.must_change_password, u.last_login_at, u.created_at,
            (SELECT COUNT(*) FROM timesheets t WHERE t.employee_id = u.id) AS sheets
       FROM users u
      ORDER BY u.is_active DESC,
               FIELD(u.role,'admin','supervisor','employee','client'),
               u.full_name"
)->fetchAll();

$pending = array_values(array_filter($users, static fn($u) => $u['account_status'] === 'pending'));
$others  = array_values(array_filter($users, static fn($u) => $u['account_status'] !== 'pending'));

$activeCount = 0;
foreach ($users as $u) {
    $activeCount += (int) $u['is_active'];
}

/* Timesheets submitted and waiting for a decision */
$toApprove = db()->query(
    "SELECT t.id, t.period_start_date, t.submitted_at, u.full_name,
            COALESCE(SUM(e.net_hours), 0) AS hours, COUNT(e.id) AS days
       FROM timesheets t
       JOIN users u ON u.id = t.employee_id
       LEFT JOIN timesheet_entries e ON e.timesheet_id = t.id
      WHERE t.status = 'submitted'
      GROUP BY t.id, t.period_start_date, t.submitted_at, u.full_name
      ORDER BY t.period_start_date, u.full_name"
)->fetchAll();

/* Each person's latest week: hours, days, status */
$weekOf = [];
foreach (db()->query(
    "SELECT t.id, t.employee_id, t.period_start_date, t.status,
            COALESCE(SUM(e.net_hours), 0) AS hours, COUNT(e.id) AS days
       FROM timesheets t
       LEFT JOIN timesheet_entries e ON e.timesheet_id = t.id
      WHERE t.period_start_date = (SELECT MAX(t2.period_start_date) FROM timesheets t2 WHERE t2.employee_id = t.employee_id)
      GROUP BY t.id, t.employee_id, t.period_start_date, t.status"
)->fetchAll() as $w) {
    $weekOf[(int) $w['employee_id']] = $w;
}
$waitingTotal = count($pending) + count($toApprove);

$roleLabels = ['employee' => 'Employee', 'supervisor' => 'Supervisor', 'admin' => 'Administrator', 'client' => 'Client'];

layout_start('People');
?>

<div class="page-head">
    <div>
        <h1 class="h-page">People</h1>
        <p>Your staff, their shifts and roles, account requests and timesheets to approve.</p>
    </div>
    <a class="btn btn--primary" href="#new" data-open="new">
        <i class="ri-user-add-line" aria-hidden="true"></i> Add someone
    </a>
</div>

<dl class="stat-grid">
    <div class="stat"><dt><i class="ri-team-line" aria-hidden="true"></i>Accounts</dt><dd class="tnum"><?= count($others) ?></dd></div>
    <div class="stat"><dt><i class="ri-shield-check-line" aria-hidden="true"></i>Active</dt><dd class="tnum"><?= $activeCount ?></dd></div>
    <div class="stat"><dt><i class="ri-user-add-line" aria-hidden="true"></i>Account requests</dt><dd class="tnum"><?= count($pending) ?></dd></div>
    <div class="stat"><dt><i class="ri-checkbox-circle-line" aria-hidden="true"></i>Timesheets to approve</dt><dd class="tnum"><?= count($toApprove) ?></dd></div>
</dl>

<section class="card card--ink" id="requests" aria-labelledby="req-h">
    <div class="card__head">
        <h2 class="h-sub" id="req-h">Waiting for you</h2>
        <?php if ($waitingTotal): ?>
            <span class="pill pill--ink" style="background:var(--amber);color:var(--ink);"><?= $waitingTotal ?> to do</span>
        <?php endif; ?>
    </div>

    <?php if (!$waitingTotal): ?>
        <p style="margin:0;"><i class="ri-check-double-line" aria-hidden="true" style="color:var(--amber);"></i>
            Nothing waiting. New account requests and submitted timesheets show up here.</p>
    <?php endif; ?>

    <?php if ($pending): ?>
    <h3 class="req-h"><i class="ri-user-add-line" aria-hidden="true"></i> Account requests <span><?= count($pending) ?></span></h3>
    <p style="font-size:var(--step--1);margin:0 0 .6rem;">They signed up themselves and cannot sign in until you approve them.</p>
    <ul class="rows" style="background:rgba(255,255,255,.06);border-color:rgba(255,255,255,.08);box-shadow:none;">
    <?php foreach ($pending as $u): ?>
        <li>
            <div class="row-link" style="flex-wrap:wrap;color:#fff;">
                <span class="avatar" aria-hidden="true" style="box-shadow:none;background:var(--amber);color:var(--ink);"><?= e(initials((string) $u['full_name'])) ?></span>
                <div class="row-link__main">
                    <span class="row-link__title" style="color:#fff;"><?= e($u['full_name']) ?></span>
                    <span class="row-link__meta" style="color:rgba(255,255,255,.65);">
                        <?= e($u['email']) ?><?= $u['position'] ? ' &middot; ' . e($u['position']) : '' ?>
                        &middot; asked <?= e(fmt_datetime($u['created_at'])) ?>
                    </span>
                </div>
                <div class="btn-row">
                    <form method="post" action="people.php" style="margin:0;" data-guard>
                        <?= csrf_field() ?>
                        <input type="hidden" name="action" value="approve">
                        <input type="hidden" name="user_id" value="<?= (int) $u['id'] ?>">
                        <button class="btn btn--amber btn--sm" type="submit" data-busy="Approving…">
                            <i class="ri-check-line" aria-hidden="true"></i> Approve
                        </button>
                    </form>
                    <form method="post" action="people.php" style="margin:0;">
                        <?= csrf_field() ?>
                        <input type="hidden" name="action" value="decline">
                        <input type="hidden" name="user_id" value="<?= (int) $u['id'] ?>">
                        <button class="btn btn--ghost btn--sm" type="submit"
                                data-confirm="Decline <?= e($u['full_name']) ?>'s account request?">Decline</button>
                    </form>
                </div>
            </div>
        </li>
    <?php endforeach; ?>
    </ul>
    <?php endif; ?>

    <?php if ($toApprove): ?>
    <h3 class="req-h"><i class="ri-checkbox-circle-line" aria-hidden="true"></i> Timesheets to approve <span><?= count($toApprove) ?></span></h3>
    <ul class="rows" style="background:rgba(255,255,255,.06);border-color:rgba(255,255,255,.08);box-shadow:none;">
    <?php foreach ($toApprove as $t): ?>
        <li>
            <a class="row-link" href="review.php?id=<?= (int) $t['id'] ?>" style="color:#fff;">
                <span class="avatar" aria-hidden="true" style="box-shadow:none;"><?= e(initials((string) $t['full_name'])) ?></span>
                <span class="row-link__main">
                    <span class="row-link__title" style="color:#fff;"><?= e($t['full_name']) ?></span>
                    <span class="row-link__meta" style="color:rgba(255,255,255,.65);">
                        Week of <?= e(fmt_date((string) $t['period_start_date'])) ?> &middot; <?= (int) $t['days'] ?> days
                    </span>
                </span>
                <span class="row-link__hours tnum" style="color:#fff;"><?= e(number_format((float) $t['hours'], 2)) ?> h</span>
                <span class="btn btn--amber btn--sm">Review</span>
            </a>
        </li>
    <?php endforeach; ?>
    </ul>
    <?php endif; ?>

    <p style="margin:1rem 0 0;font-size:var(--step--1);">
        <a href="approvals.php?show=all" style="color:var(--amber);">Every timesheet, approved and returned</a>
    </p>
</section>

<details class="card" id="new">
    <summary><span class="h-sub">Add someone yourself</span></summary>

    <form method="post" action="people.php#new" data-guard novalidate>
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="create">

        <div class="form-grid">
            <div class="field">
                <label for="full_name">Full name</label>
                <input type="text" id="full_name" name="full_name" maxlength="100" required
                       autocomplete="off" autocapitalize="words">
            </div>
            <div class="field">
                <label for="email">Email</label>
                <input type="email" id="email" name="email" maxlength="150" required
                       autocomplete="off" inputmode="email" autocapitalize="none" spellcheck="false">
                <p class="field__hint">Their sign-in details are sent here.</p>
            </div>
            <div class="field">
                <label for="phone">Phone <span class="u-muted">(optional)</span></label>
                <input type="tel" id="phone" name="phone" maxlength="30" autocomplete="off">
            </div>
            <div class="field">
                <label for="position">Position <span class="u-muted">(optional)</span></label>
                <input type="text" id="position" name="position" maxlength="100" placeholder="HSE Coordinator">
            </div>
            <div class="field span-2">
                <label for="role">Role</label>
                <select id="role" name="role" required>
                    <option value="employee">Employee: logs their own hours</option>
                    <option value="supervisor">Supervisor: also reviews and approves</option>
                    <option value="admin">Administrator: full access</option>
                </select>
            </div>
        </div>

        <button class="btn btn--primary" type="submit" data-busy="Creating…">
            <i class="ri-user-add-line" aria-hidden="true"></i> Create account
        </button>
        <p class="field__hint">A first password is generated and emailed. They change it on first sign-in.</p>
    </form>
</details>

<h2 class="h-sub" style="margin:2rem 0 .85rem;">All accounts</h2>

<div class="grid-2">
<?php foreach ($others as $u):
    $isMe = ((int) $u['id'] === $me);
    $declined = $u['account_status'] === 'declined';
?>
<section class="card card--lift<?= (int) $u['is_active'] ? '' : ' is-dim' ?>" id="u-<?= (int) $u['id'] ?>" aria-labelledby="uh-<?= (int) $u['id'] ?>">
    <div class="card__head">
        <div style="display:flex;gap:.85rem;align-items:center;min-width:0;">
            <span class="avatar" aria-hidden="true"><?= e(initials((string) $u['full_name'])) ?></span>
            <div style="min-width:0;">
                <h3 class="h-sub" id="uh-<?= (int) $u['id'] ?>" style="font-size:var(--step-0);">
                    <?= e($u['full_name']) ?><?= $isMe ? ' <span class="u-muted">(you)</span>' : '' ?>
                </h3>
                <p class="u-muted u-small" style="margin:.1rem 0 0;word-break:break-word;"><?= e($u['email']) ?></p>
            </div>
        </div>
        <div style="display:grid;gap:.35rem;justify-items:end;">
            <?php if ($declined): ?>
                <span class="pill pill--error">Declined</span>
            <?php else: ?>
                <span class="pill pill--<?= (int) $u['is_active'] ? 'ok' : 'muted' ?>"><?= (int) $u['is_active'] ? 'Active' : 'Inactive' ?></span>
            <?php endif; ?>
            <?php if ((int) $u['must_change_password']): ?>
                <span class="pill pill--warn">First password</span>
            <?php endif; ?>
        </div>
    </div>

    <dl class="kv" style="margin-bottom:1rem;">
        <dt>Role</dt><dd><?= e($roleLabels[$u['role']] ?? $u['role']) ?></dd>
        <?php $w = $weekOf[(int) $u['id']] ?? null; ?>
        <dt>Latest week</dt>
        <dd><?php if ($w): ?>
            <a href="review.php?id=<?= (int) $w['id'] ?>" class="tnum"><?= e((new DateTimeImmutable((string) $w['period_start_date']))->format('M j')) ?>:
            <b><?= e(number_format((float) $w['hours'], 2)) ?> h</b>, <?= (int) $w['days'] ?> days</a>
            <?= status_pill((string) $w['status']) ?>
        <?php else: ?><span class="u-muted">No shifts yet</span><?php endif; ?></dd>
        <dt>Timesheets</dt><dd class="tnum"><?= (int) $u['sheets'] ?></dd>
        <dt>Last in</dt><dd><?= e(fmt_datetime($u['last_login_at'])) ?></dd>
    </dl>

    <?php if ($declined): ?>
        <form method="post" action="people.php" style="margin:0;">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="approve">
            <input type="hidden" name="user_id" value="<?= (int) $u['id'] ?>">
            <button class="btn btn--ghost btn--sm" type="submit">Approve after all</button>
        </form>
    <?php else: ?>
    <form method="post" action="people.php" class="field" style="display:flex;gap:.5rem;align-items:flex-end;">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="set_position">
        <input type="hidden" name="user_id" value="<?= (int) $u['id'] ?>">
        <div style="flex:1;">
            <label for="pos-<?= (int) $u['id'] ?>" class="u-small" style="display:block;margin-bottom:.3rem;font-weight:600;">Position</label>
            <input type="text" id="pos-<?= (int) $u['id'] ?>" name="position" maxlength="100"
                   value="<?= e((string) $u['position']) ?>" placeholder="HSE Coordinator">
        </div>
        <button class="btn btn--ghost btn--icon" type="submit" aria-label="Save position"><i class="ri-check-line" aria-hidden="true"></i></button>
    </form>

    <div class="btn-row">
        <form method="post" action="people.php" style="margin:0;">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="set_role">
            <input type="hidden" name="user_id" value="<?= (int) $u['id'] ?>">
            <label class="u-hide" for="role-<?= (int) $u['id'] ?>">Role for <?= e($u['full_name']) ?></label>
            <select id="role-<?= (int) $u['id'] ?>" name="role" data-autosubmit
                    style="min-width:10.5rem;min-height:40px;padding-block:.4rem;font-size:var(--step--1);" <?= $isMe ? 'disabled' : '' ?>>
                <?php foreach (['employee' => 'Employee', 'supervisor' => 'Supervisor', 'admin' => 'Administrator'] as $v => $lbl): ?>
                    <option value="<?= e($v) ?>" <?= $u['role'] === $v ? 'selected' : '' ?>><?= e($lbl) ?></option>
                <?php endforeach; ?>
            </select>
            <noscript><button class="btn btn--ghost btn--sm" type="submit">Set</button></noscript>
        </form>

        <form method="post" action="people.php" style="margin:0;">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="reset_password">
            <input type="hidden" name="user_id" value="<?= (int) $u['id'] ?>">
            <button class="btn btn--ghost btn--sm" type="submit" data-busy="Resetting…"
                    data-confirm="Email <?= e($u['full_name']) ?> a new first password?">Reset password</button>
        </form>

        <?php if (!$isMe): ?>
        <form method="post" action="people.php" style="margin:0;">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="toggle_active">
            <input type="hidden" name="user_id" value="<?= (int) $u['id'] ?>">
            <button class="btn btn--<?= (int) $u['is_active'] ? 'danger' : 'ghost' ?> btn--sm" type="submit">
                <?= (int) $u['is_active'] ? 'Deactivate' : 'Reactivate' ?>
            </button>
        </form>
        <?php endif; ?>
    </div>
    <?php endif; ?>
</section>
<?php endforeach; ?>
</div>

<p class="u-muted u-small" style="margin-top:2rem;text-align:center;">
    Deactivating keeps every timesheet that person filed. Accounts are never deleted from here.
</p>

<?php layout_end(); ?>
