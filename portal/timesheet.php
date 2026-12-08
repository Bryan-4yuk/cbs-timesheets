<?php
/**
 * Weekly timesheet — CBS Timesheet Portal
 *
 * The screen the app exists for. Designed as one card per day rather than
 * a table: the primary user is entering hours on a phone at a job site,
 * and a seven-column grid on a 360px screen is unusable.
 *
 * v2: "Fill my usual week" copies a job's usual shift (set by the admin on
 * the Clients page) into every working day in one tap; only the days that
 * differ are then edited.
 *
 * Saving is per day and explicit. Autosave over a bad site connection
 * produces half-written rows and no way to tell which ones landed.
 */

declare(strict_types=1);
require __DIR__ . '/includes/bootstrap.php';
require __DIR__ . '/includes/layout.php';

require_login();

$uid = (int) user_id();

/* ---------------------------------------------------------------------
   Which week?
   --------------------------------------------------------------------- */
$weekParam = get('week');
$start = preg_match('/^\d{4}-\d{2}-\d{2}$/', $weekParam)
    ? period_start($weekParam)     // normalise to the Monday, whatever was passed
    : period_start();
$end = period_end($start);

$isCurrentWeek = ($start === period_start());

/* ---------------------------------------------------------------------
   The timesheet row, created lazily on first save
   --------------------------------------------------------------------- */
function load_sheet(int $uid, string $start): ?array
{
    $st = db()->prepare(
        'SELECT * FROM timesheets WHERE employee_id = :uid AND period_start_date = :s LIMIT 1'
    );
    $st->execute([':uid' => $uid, ':s' => $start]);
    return $st->fetch() ?: null;
}

function ensure_sheet(int $uid, string $start, string $end): array
{
    $sheet = load_sheet($uid, $start);
    if ($sheet) {
        return $sheet;
    }
    $st = db()->prepare(
        'INSERT INTO timesheets (employee_id, period_start_date, period_end_date, status)
         VALUES (:uid, :s, :e, :status)'
    );
    $st->execute([':uid' => $uid, ':s' => $start, ':e' => $end, ':status' => 'draft']);

    audit_log('timesheet.create', $uid, [
        'entity_type' => 'timesheets',
        'entity_id'   => (int) db()->lastInsertId(),
        'period'      => $start,
    ]);

    return load_sheet($uid, $start) ?? [];
}

$sheet  = load_sheet($uid, $start);
$status = (string) ($sheet['status'] ?? 'draft');

/** A sheet is editable in draft, or after a supervisor returned it. */
$editable = in_array($status, ['draft', 'rejected'], true);

/* ---------------------------------------------------------------------
   Projects available to book against
   --------------------------------------------------------------------- */
$projects = db()->query(
    'SELECT p.id, p.project_name, p.project_number, p.default_start, p.default_end,
            p.default_break_minutes, p.default_days, p.hourly_rate, c.hourly_rate AS client_rate,
            c.company_name
       FROM projects p
       JOIN clients c ON c.id = p.client_id
      WHERE p.is_active = 1 AND c.is_active = 1
      ORDER BY c.company_name, p.project_name'
)->fetchAll();
$projectsById = array_column($projects, null, 'id');

/** Jobs that have a usual shift, for "Fill my usual week". */
$fillable = array_values(array_filter($projects, static fn($p) => $p['default_start'] && $p['default_end']));

/* ---------------------------------------------------------------------
   Actions
   --------------------------------------------------------------------- */
$errors = [];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_require();
    $action = post('action');

    /* ---- Ask the office to reopen a submitted week ------------------ */
    if ($action === 'request_reopen' || $action === 'cancel_reopen') {
        if (!$sheet || $editable) {
            flash('error', 'Only a submitted week can be reopened.');
            redirect('timesheet.php?week=' . urlencode($start));
        }
        if ($action === 'cancel_reopen') {
            db()->prepare('UPDATE timesheets SET reopen_requested_at = NULL, reopen_reason = NULL WHERE id = :id AND employee_id = :me')
                ->execute([':id' => (int) $sheet['id'], ':me' => $uid]);
            audit_log('timesheet.reopen_cancel', $uid, ['entity_type' => 'timesheets', 'entity_id' => (int) $sheet['id']]);
            flash('ok', 'Request withdrawn.');
            redirect('timesheet.php?week=' . urlencode($start));
        }
        $reason = trim(mb_substr(post('reason'), 0, 255));
        if (mb_strlen($reason) < 3) {
            flash('error', 'Say what needs changing, so the office knows why.');
            redirect('timesheet.php?week=' . urlencode($start) . '#reopen');
        }
        db()->prepare('UPDATE timesheets SET reopen_requested_at = NOW(), reopen_reason = :r WHERE id = :id AND employee_id = :me')
            ->execute([':r' => $reason, ':id' => (int) $sheet['id'], ':me' => $uid]);
        audit_log('timesheet.reopen_request', $uid, ['entity_type' => 'timesheets', 'entity_id' => (int) $sheet['id'], 'reason' => $reason]);
        foreach (db()->query("SELECT email, full_name FROM users WHERE role = 'admin' AND is_active = 1")->fetchAll() as $a) {
            mail_reopen_request((string) $a['email'], (string) $a['full_name'], (string) current_user()['full_name'],
                fmt_date($start), $reason, (int) $sheet['id']);
        }
        flash('ok', 'The office has your request. You will see the week open again once they agree.', 'Request sent');
        redirect('timesheet.php?week=' . urlencode($start));
    }

    if (!$editable) {
        flash('error', 'This timesheet is locked because it has been submitted.');
        redirect('timesheet.php?week=' . urlencode($start));
    }

    /* ---- Save or clear one day ------------------------------------- */
    if ($action === 'save_day') {
        $date = post('work_date');

        // The date must belong to this week. Trusting the posted value
        // would let anyone write an entry into any period they like.
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) || $date < $start || $date > $end) {
            $errors[] = 'That date is not in this week.';
        }

        $clear = post('clear') === '1';

        if (!$errors && $clear) {
            $sheet = $sheet ?: ensure_sheet($uid, $start, $end);
            $st = db()->prepare(
                'DELETE FROM timesheet_entries WHERE timesheet_id = :tid AND work_date = :d'
            );
            $st->execute([':tid' => (int) $sheet['id'], ':d' => $date]);

            audit_log('timesheet.entry_clear', $uid, [
                'entity_type' => 'timesheets', 'entity_id' => (int) $sheet['id'], 'date' => $date,
            ]);
            flash('ok', fmt_day($date) . ' cleared.');
            redirect('timesheet.php?week=' . urlencode($start) . '#d-' . $date);
        }

        $startTime = post('start_time');
        $endTime   = post('end_time');
        $breakMin  = (int) post('break_minutes', '0');
        $projectId = (int) post('project_id', '0');
        $notes     = mb_substr(post('notes'), 0, 1000);

        if (!preg_match('/^\d{2}:\d{2}$/', $startTime) || !preg_match('/^\d{2}:\d{2}$/', $endTime)) {
            $errors[] = 'Enter a start and end time for ' . fmt_day($date) . '.';
        }
        if ($projectId <= 0 || !isset($projectsById[$projectId])) {
            $errors[] = 'Choose a job for ' . fmt_day($date) . '.';
        }
        if ($breakMin < 0 || $breakMin > MAX_BREAK_MINUTES) {
            $errors[] = 'Break must be between 0 and ' . MAX_BREAK_MINUTES . ' minutes.';
        }

        // Declared up front so the write block below can never reference it
        // unset, whatever order the validations above short-circuit in.
        $net = 0.0;

        if (!$errors) {
            $net = shift_hours($startTime, $endTime, $breakMin);

            if ($net <= 0) {
                $errors[] = 'That break is longer than the shift on ' . fmt_day($date) . '.';
            } elseif ($net > MAX_SHIFT_HOURS) {
                $errors[] = 'A single shift cannot exceed ' . MAX_SHIFT_HOURS . ' hours.';
            }
        }

        if (!$errors) {
            // end_at rolls to the next day when the shift crosses midnight,
            // which is what the chk_entry_order CHECK constraint requires.
            $startAt = $date . ' ' . $startTime . ':00';
            $endDate = ($endTime <= $startTime)
                ? (new DateTimeImmutable($date))->modify('+1 day')->format('Y-m-d')
                : $date;
            $endAt = $endDate . ' ' . $endTime . ':00';

            $sheet = $sheet ?: ensure_sheet($uid, $start, $end);
            $tid   = (int) $sheet['id'];

            $pdo = db();
            $pdo->beginTransaction();
            try {
                // One entry per day keeps the week readable. Replace rather
                // than accumulate, so a correction does not double the hours.
                $pdo->prepare('DELETE FROM timesheet_entries WHERE timesheet_id = :tid AND work_date = :d')
                    ->execute([':tid' => $tid, ':d' => $date]);

                $pdo->prepare(
                    'INSERT INTO timesheet_entries
                        (timesheet_id, project_id, work_date, start_at, end_at,
                         break_minutes, net_hours, notes)
                     VALUES (:tid, :pid, :d, :sa, :ea, :br, :net, :notes)'
                )->execute([
                    ':tid' => $tid, ':pid' => $projectId, ':d' => $date,
                    ':sa' => $startAt, ':ea' => $endAt,
                    ':br' => $breakMin, ':net' => $net,
                    ':notes' => $notes !== '' ? $notes : null,
                ]);

                // A returned sheet that is being corrected goes back to draft.
                if ($status === 'rejected') {
                    $pdo->prepare('UPDATE timesheets SET status = :s WHERE id = :id')
                        ->execute([':s' => 'draft', ':id' => $tid]);
                }

                $pdo->commit();
            } catch (Throwable $ex) {
                $pdo->rollBack();
                throw $ex;
            }

            audit_log('timesheet.entry_save', $uid, [
                'entity_type' => 'timesheets', 'entity_id' => $tid,
                'date' => $date, 'net_hours' => $net,
            ]);

            flash('ok', fmt_day($date) . ' saved — ' . fmt_hours($net) . '.');
            redirect('timesheet.php?week=' . urlencode($start) . '#d-' . $date);
        }

        foreach ($errors as $err) {
            flash('error', $err);
        }
        redirect('timesheet.php?week=' . urlencode($start) . '#d-' . $date);
    }

    /* ---- Fill the week from a job's usual shift ---------------------- */
    if ($action === 'fill_week') {
        $pid = (int) post('project_id', '0');
        $p   = $projectsById[$pid] ?? null;
        $overwrite = post('overwrite') === '1';

        if (!$p || !$p['default_start'] || !$p['default_end']) {
            flash('error', 'That job has no usual shift yet. An admin sets it on the Clients page.');
            redirect('timesheet.php?week=' . urlencode($start));
        }

        $startT = substr((string) $p['default_start'], 0, 5);
        $endT   = substr((string) $p['default_end'], 0, 5);
        $brk    = (int) $p['default_break_minutes'];
        $net    = shift_hours($startT, $endT, $brk);
        $days   = project_days($p['default_days']);

        $sheet = $sheet ?: ensure_sheet($uid, $start, $end);
        $tid   = (int) $sheet['id'];

        $have = db()->prepare('SELECT work_date FROM timesheet_entries WHERE timesheet_id = :tid');
        $have->execute([':tid' => $tid]);
        $existing = array_flip(array_column($have->fetchAll(), 'work_date'));

        $pdo = db();
        $pdo->beginTransaction();
        $filled = 0;
        try {
            for ($i = 0; $i < 7; $i++) {
                $d   = (new DateTimeImmutable($start))->modify("+{$i} days");
                $iso = $d->format('Y-m-d');
                $dow = (int) $d->format('w');          // 0 = Sunday
                if (!in_array($dow, $days, true)) {
                    continue;
                }
                if (isset($existing[$iso]) && !$overwrite) {
                    continue;
                }
                $endDate = ($endT <= $startT) ? $d->modify('+1 day')->format('Y-m-d') : $iso;
                $pdo->prepare('DELETE FROM timesheet_entries WHERE timesheet_id = :tid AND work_date = :d')
                    ->execute([':tid' => $tid, ':d' => $iso]);
                $pdo->prepare(
                    'INSERT INTO timesheet_entries
                        (timesheet_id, project_id, work_date, start_at, end_at, break_minutes, net_hours, notes)
                     VALUES (:tid, :pid, :d, :sa, :ea, :br, :net, NULL)'
                )->execute([
                    ':tid' => $tid, ':pid' => $pid, ':d' => $iso,
                    ':sa' => $iso . ' ' . $startT . ':00', ':ea' => $endDate . ' ' . $endT . ':00',
                    ':br' => $brk, ':net' => $net,
                ]);
                $filled++;
            }
            if ($status === 'rejected') {
                $pdo->prepare('UPDATE timesheets SET status = :s WHERE id = :id')
                    ->execute([':s' => 'draft', ':id' => $tid]);
            }
            $pdo->commit();
        } catch (Throwable $ex) {
            $pdo->rollBack();
            throw $ex;
        }

        audit_log('timesheet.fill_week', $uid, [
            'entity_type' => 'timesheets', 'entity_id' => $tid, 'project_id' => $pid, 'days' => $filled,
        ]);

        flash('ok', $filled
            ? $filled . ' day' . ($filled === 1 ? '' : 's') . ' filled with ' . $startT . '–' . $endT . '. Change any day that was different.'
            : 'Nothing to fill: those days already have hours. Tick "replace" to overwrite them.',
            $filled ? 'Week filled' : '');
        redirect('timesheet.php?week=' . urlencode($start));
    }

    /* ---- Submit the week ------------------------------------------- */
    if ($action === 'submit') {
        $sheet = $sheet ?: ensure_sheet($uid, $start, $end);
        $tid   = (int) $sheet['id'];

        $st = db()->prepare('SELECT COUNT(*) FROM timesheet_entries WHERE timesheet_id = :tid');
        $st->execute([':tid' => $tid]);

        if ((int) $st->fetchColumn() === 0) {
            flash('error', 'There is nothing to submit — no days have been logged.');
            redirect('timesheet.php?week=' . urlencode($start));
        }

        db()->prepare(
            'UPDATE timesheets SET status = :s, submitted_at = NOW() WHERE id = :id'
        )->execute([':s' => 'submitted', ':id' => $tid]);

        // Validation runs on submit, not on save: flagging someone mid-entry
        // at 6am on site is noise. The supervisor sees the flags at review.
        $flags = validate_timesheet($tid);

        audit_log('timesheet.submit', $uid, [
            'entity_type' => 'timesheets', 'entity_id' => $tid,
            'period' => $start, 'flags' => count($flags),
        ]);

        // Notify the supervisors who can actually action it. Mail failure
        // must not roll back a successful submission.
        $ns = db()->prepare(
            "SELECT DISTINCT u.email, u.full_name
               FROM project_supervisors ps
               JOIN users u ON u.id = ps.supervisor_id
              WHERE u.is_active = 1
                AND ps.project_id IN (
                    SELECT project_id FROM timesheet_entries WHERE timesheet_id = :tid
                )"
        );
        $ns->execute([':tid' => $tid]);

        $sups = $ns->fetchAll();
        if (!$sups) {
            // No supervisor on these jobs: the office approves, so tell the admins.
            $sups = db()->query("SELECT email, full_name FROM users WHERE role = 'admin' AND is_active = 1 AND id <> " . $uid)->fetchAll();
        }
        foreach ($sups as $sup) {
            mail_timesheet_submitted(
                (string) $sup['email'], (string) $sup['full_name'],
                (string) current_user()['full_name'], fmt_date($start)
            );
        }

        flash('ok', 'Week of ' . fmt_date($start) . ' submitted for review.', 'Sent');
        redirect('dashboard.php');
    }
}

/* ---------------------------------------------------------------------
   Read the week back
   --------------------------------------------------------------------- */
$entries = [];
if ($sheet) {
    $st = db()->prepare(
        'SELECT e.*, p.project_name, c.company_name
           FROM timesheet_entries e
           JOIN projects p ON p.id = e.project_id
           JOIN clients  c ON c.id = p.client_id
          WHERE e.timesheet_id = :tid'
    );
    $st->execute([':tid' => (int) $sheet['id']]);
    foreach ($st->fetchAll() as $row) {
        $entries[$row['work_date']] = $row;
    }
}

$days = [];
$cursor = new DateTimeImmutable($start);
for ($i = 0; $i < 7; $i++) {
    $days[] = $cursor->modify("+{$i} days")->format('Y-m-d');
}

$daily = array_map(
    static fn(string $d): float => (float) ($entries[$d]['net_hours'] ?? 0),
    $days
);
$ot = split_overtime(array_filter($daily, static fn($h) => $h > 0));

$prevWeek = (new DateTimeImmutable($start))->modify('-7 days')->format('Y-m-d');
$nextWeek = (new DateTimeImmutable($start))->modify('+7 days')->format('Y-m-d');
$today    = (new DateTimeImmutable('now', new DateTimeZone(APP_TIMEZONE)))->format('Y-m-d');

layout_start($isCurrentWeek ? 'This week' : 'Timesheet');

/* Earnings estimate (admin only: rates are the client's billing rates) */
$estimate = null;
if (is_admin() && $entries) {
    $sum = 0.0; $known = true;
    foreach ($entries as $en) {
        $r = project_rate($projectsById[(int) $en['project_id']] ?? []);
        if ($r === null) { $known = false; break; }
        $sum += (float) $en['net_hours'] * $r;
    }
    $estimate = $known ? money_round($sum) : null;
}

/* Chart track: 00:00–24:00 */
$barFor = static function (?array $en): ?array {
    if (!$en) {
        return null;
    }
    $s  = new DateTimeImmutable((string) $en['start_at']);
    $t  = new DateTimeImmutable((string) $en['end_at']);
    $l  = ((int) $s->format('G') * 60 + (int) $s->format('i')) / 1440 * 100;
    $w  = min(100 - $l, ($t->getTimestamp() - $s->getTimestamp()) / 60 / 1440 * 100);
    return ['left' => round($l, 2), 'width' => round(max(1.5, $w), 2)];
};
$defaultPid = count($projects) === 1 ? (int) $projects[0]['id'] : 0;
?>

<div class="page-head" style="align-items:center;">
    <div>
        <span class="eyebrow">Week <?= e((new DateTimeImmutable($start))->format('W')) ?> &middot; Sunday to Saturday</span>
        <h1 class="h-page tnum"><?= e((new DateTimeImmutable($start))->format('M j')) ?> &ndash; <?= e((new DateTimeImmutable($end))->format('M j, Y')) ?></h1>
    </div>
    <div class="btn-row">
        <a class="btn btn--ghost btn--icon" href="timesheet.php?week=<?= e($prevWeek) ?>" aria-label="Previous week"><i class="ri-arrow-left-s-line" aria-hidden="true"></i></a>
        <?php if (!$isCurrentWeek): ?>
            <a class="btn btn--ghost btn--sm" href="timesheet.php">This week</a>
        <?php endif; ?>
        <a class="btn btn--ghost btn--icon" href="timesheet.php?week=<?= e($nextWeek) ?>" aria-label="Next week"><i class="ri-arrow-right-s-line" aria-hidden="true"></i></a>
        <?php if ($sheet && $entries): ?>
            <a class="btn btn--ghost btn--sm" href="sheet.php?id=<?= (int) $sheet['id'] ?>"><i class="ri-download-2-line" aria-hidden="true"></i> PDF</a>
        <?php endif; ?>
    </div>
</div>

<div class="grid-main">
    <section class="hero-tile" aria-label="Week total">
        <img class="hero-tile__mark" src="/assets/brand/mark-3d.png" alt="" aria-hidden="true">
        <div class="hero-tile__label"><i class="ri-time-line" aria-hidden="true"></i> Hours this week <?= status_pill($status) ?></div>
        <div class="hero-tile__big tnum"><?= e(rtrim(rtrim(number_format($ot['total'], 2), '0'), '.') ?: '0') ?><small>h</small></div>
        <div class="hero-tile__row">
            <span><b class="tnum"><?= count($entries) ?></b> of 7 days logged</span>
            <?php if (OT_MODE === 'alberta'): ?>
                <span><b class="tnum"><?= e(number_format($ot['overtime'], 2)) ?></b> h overtime</span>
            <?php endif; ?>
            <?php if ($estimate !== null): ?>
                <span><b class="tnum"><?= e(CO_CURRENCY . ' ' . fmt_money($estimate)) ?></b> before GST</span>
            <?php endif; ?>
        </div>
        <?php if ($editable && $ot['total'] > 0): ?>
        <form method="post" action="timesheet.php?week=<?= e($start) ?>" data-guard style="margin-top:1.25rem;">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="submit">
            <button class="btn btn--primary" type="submit" data-busy="Submitting…"
                    data-confirm="Submit this week for review? You can't edit it after, unless it's returned.">
                <i class="ri-send-plane-fill" aria-hidden="true"></i> Submit week for review
            </button>
        </form>
        <?php endif; ?>
    </section>

    <section class="card" aria-labelledby="chart-h">
        <div class="card__head">
            <h2 class="h-sub" id="chart-h">Shifts</h2>
            <span class="u-muted u-small">24-hour view</span>
        </div>
        <div class="shift-chart">
        <?php foreach ($days as $d):
            $en = $entries[$d] ?? null; $bar = $barFor($en); ?>
            <a class="shift-row<?= $d === $today ? ' is-today' : '' ?>" href="#d-<?= e($d) ?>" style="text-decoration:none;color:inherit;">
                <span class="shift-row__day"><?= e((new DateTimeImmutable($d))->format('D')) ?><small><?= e((new DateTimeImmutable($d))->format('M j')) ?></small></span>
                <span class="shift-track">
                    <?php if ($bar): ?><span class="shift-bar" style="left:<?= $bar['left'] ?>%;width:<?= $bar['width'] ?>%;"></span><?php endif; ?>
                </span>
                <span class="shift-row__hours<?= $en ? '' : ' is-empty' ?>"><?= $en ? e(number_format((float) $en['net_hours'], 2)) : '—' ?></span>
            </a>
        <?php endforeach; ?>
        </div>
        <div class="shift-axis" aria-hidden="true" style="margin-top:.4rem;"><span></span><span><i>00</i><i>06</i><i>12</i><i>18</i><i>24</i></span><span></span></div>
    </section>
</div>

<?php if ($status === 'rejected'): ?>
    <div class="alert alert--error" role="alert"><div>
        <strong>Returned for edit.</strong>
        <?= $sheet && $sheet['supervisor_notes'] ? e($sheet['supervisor_notes']) : 'Your supervisor asked for a correction.' ?>
        Saving any day puts this week back into draft.
    </div></div>
<?php elseif (!$editable && $sheet && $sheet['reopen_requested_at']): ?>
    <div class="alert alert--warn" role="status" id="reopen"><div>
        <strong>Reopen requested</strong> on <?= e(fmt_datetime((string) $sheet['reopen_requested_at'])) ?>:
        &ldquo;<?= e((string) $sheet['reopen_reason']) ?>&rdquo;. Waiting for the office.
        <form method="post" action="timesheet.php?week=<?= e($start) ?>" style="margin:.6rem 0 0;">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="cancel_reopen">
            <button class="btn btn--ghost btn--sm" type="submit">Withdraw request</button>
        </form>
    </div></div>
<?php elseif (!$editable): ?>
    <div class="alert alert--info" role="status"><div>
        This week has been submitted and is read-only.
    </div></div>
    <details class="card" id="reopen">
        <summary><span class="h-sub">Need to change something?</span></summary>
        <form method="post" action="timesheet.php?week=<?= e($start) ?>" data-guard>
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="request_reopen">
            <div class="field">
                <label for="reason">What needs changing?</label>
                <input type="text" id="reason" name="reason" maxlength="255" required placeholder="Friday: I left at 14:30, not 18:00">
                <p class="field__hint">The office reopens the week, you correct it and submit again.</p>
            </div>
            <button class="btn btn--primary" type="submit" data-busy="Sending…"><i class="ri-lock-unlock-line" aria-hidden="true"></i> Ask to reopen</button>
        </form>
    </details>
<?php endif; ?>

<?php if ($editable && !$projects): ?>
    <div class="alert alert--error" role="alert"><div>
        <strong>No open jobs.</strong> Hours are booked against a client's job, and none exist yet.
        Ask an administrator to add one on the Clients page.
    </div></div>
<?php endif; ?>

<?php if ($editable && $fillable): ?>
<section class="card card--accent" aria-labelledby="fill-h">
    <div class="card__head" style="margin-bottom:.6rem;">
        <div>
            <h2 class="h-sub" id="fill-h"><i class="ri-magic-line" aria-hidden="true" style="color:var(--amber-ink);"></i> Fill my usual week</h2>
            <p class="u-muted u-small" style="margin:.25rem 0 0;">Copies the job's usual shift into every working day, then you change only the days that were different.</p>
        </div>
    </div>
    <form method="post" action="timesheet.php?week=<?= e($start) ?>" data-guard style="display:flex;flex-wrap:wrap;gap:.75rem;align-items:flex-end;">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="fill_week">
        <div class="field" style="flex:1 1 16rem;margin:0;">
            <label for="fill-p">Job</label>
            <select id="fill-p" name="project_id" required>
                <?php foreach ($fillable as $p):
                    $pd = project_days($p['default_days']); ?>
                    <option value="<?= (int) $p['id'] ?>">
                        <?= e($p['company_name']) ?> — <?= e($p['project_name']) ?>
                        (<?= e(substr((string) $p['default_start'], 0, 5)) ?>–<?= e(substr((string) $p['default_end'], 0, 5)) ?>, <?= count($pd) ?> days)
                    </option>
                <?php endforeach; ?>
            </select>
        </div>
        <label style="display:flex;gap:.5rem;align-items:center;min-height:50px;font-size:var(--step--1);">
            <input type="checkbox" name="overwrite" value="1"> Replace days already filled
        </label>
        <button class="btn btn--amber" type="submit" data-busy="Filling…">
            <i class="ri-flashlight-line" aria-hidden="true"></i> Fill week
        </button>
    </form>
</section>
<?php endif; ?>

<h2 class="h-sub" style="margin:1.75rem 0 .85rem;">Day by day</h2>

<div class="grid-2">
<?php foreach ($days as $d):
    $entry    = $entries[$d] ?? null;
    $isToday  = ($d === $today);
    $isFuture = ($d > $today);
    $selPid   = $entry ? (int) $entry['project_id'] : $defaultPid;
?>
<section class="card<?= $entry ? ' card--accent' : '' ?>" id="d-<?= e($d) ?>" aria-labelledby="h-<?= e($d) ?>">
    <div class="card__head">
        <div>
            <h3 class="h-sub" id="h-<?= e($d) ?>" style="font-size:var(--step-0);">
                <?= e((new DateTimeImmutable($d))->format('l')) ?>
                <span class="u-muted" style="font-weight:500;"><?= e((new DateTimeImmutable($d))->format('M j')) ?></span>
                <?php if ($isToday): ?><span class="pill pill--warn" style="margin-left:.3rem;">Today</span><?php endif; ?>
            </h3>
            <?php if ($entry): ?>
                <p class="u-muted u-small" style="margin:.2rem 0 0;"><?= e($entry['company_name']) ?> &middot; <?= e($entry['project_name']) ?></p>
            <?php endif; ?>
        </div>
        <span class="row-link__hours tnum" <?= $editable ? 'data-shift-out-mirror' : '' ?>><?= $entry ? e(number_format((float) $entry['net_hours'], 2)) . ' h' : '' ?></span>
    </div>

    <?php if (!$editable): ?>
        <?php if ($entry): ?>
            <dl class="kv">
                <dt>Start</dt><dd class="tnum"><?= e(substr((string) $entry['start_at'], 11, 5)) ?></dd>
                <dt>End</dt><dd class="tnum"><?= e(substr((string) $entry['end_at'], 11, 5)) ?></dd>
                <dt>Break</dt><dd class="tnum"><?= (int) $entry['break_minutes'] ?> min</dd>
                <?php if ($entry['notes']): ?><dt>Notes</dt><dd><?= e($entry['notes']) ?></dd><?php endif; ?>
            </dl>
        <?php else: ?>
            <p class="u-muted u-small" style="margin:0;">Nothing logged.</p>
        <?php endif; ?>
    <?php else: ?>
        <form method="post" action="timesheet.php?week=<?= e($start) ?>" data-guard data-shift>
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="save_day">
            <input type="hidden" name="work_date" value="<?= e($d) ?>">

            <div class="field">
                <label for="p-<?= e($d) ?>">Job</label>
                <select id="p-<?= e($d) ?>" name="project_id" required <?= $projects ? '' : 'disabled' ?>>
                    <option value="">Choose a job…</option>
                    <?php foreach ($projects as $p): ?>
                        <option value="<?= (int) $p['id'] ?>" <?= $selPid === (int) $p['id'] ? 'selected' : '' ?>>
                            <?= e($p['company_name']) ?> — <?= e($p['project_name']) ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>

            <div class="input-group input-group--3">
                <div class="field">
                    <label for="s-<?= e($d) ?>">Start</label>
                    <input type="time" id="s-<?= e($d) ?>" name="start_time" step="300"
                           value="<?= $entry ? e(substr((string) $entry['start_at'], 11, 5)) : '' ?>">
                </div>
                <div class="field">
                    <label for="e-<?= e($d) ?>">End</label>
                    <input type="time" id="e-<?= e($d) ?>" name="end_time" step="300"
                           value="<?= $entry ? e(substr((string) $entry['end_at'], 11, 5)) : '' ?>">
                </div>
                <div class="field">
                    <label for="b-<?= e($d) ?>">Break (min)</label>
                    <input type="number" id="b-<?= e($d) ?>" name="break_minutes"
                           inputmode="numeric" min="0" max="<?= (int) MAX_BREAK_MINUTES ?>" step="5"
                           value="<?= $entry ? (int) $entry['break_minutes'] : '30' ?>">
                </div>
            </div>
            <p class="field__hint" style="margin:-.5rem 0 1rem;">
                Hours: <b data-shift-out class="tnum">—</b> &middot; an end before the start counts as a night shift.
            </p>

            <details style="margin-bottom:1rem;" <?= $entry && $entry['notes'] ? 'open' : '' ?>>
                <summary class="u-small" style="cursor:pointer;font-weight:600;">Add a note</summary>
                <textarea id="n-<?= e($d) ?>" name="notes" rows="2" aria-label="Notes for <?= e(fmt_day($d)) ?>"
                          style="min-height:4.5rem;margin-top:.5rem;"><?= $entry ? e((string) $entry['notes']) : '' ?></textarea>
            </details>

            <div class="btn-row">
                <button class="btn btn--primary btn--sm" type="submit" data-busy="Saving…" <?= $projects ? '' : 'disabled' ?>>
                    <i class="ri-check-line" aria-hidden="true"></i> <?= $entry ? 'Update' : 'Save' ?> <?= e((new DateTimeImmutable($d))->format('D')) ?>
                </button>
                <?php if ($entry): ?>
                    <button class="btn btn--danger btn--sm" type="submit" name="clear" value="1" formnovalidate>Clear</button>
                <?php endif; ?>
                <?php if ($isFuture && !$entry): ?>
                    <span class="u-muted u-small">Future date</span>
                <?php endif; ?>
            </div>
        </form>
    <?php endif; ?>
</section>
<?php endforeach; ?>
</div>

<?php if (OT_MODE === 'alberta'): ?>
<p class="u-muted u-small" style="margin-top:2rem;text-align:center;">
    Overtime is the greater of hours over <?= (int) OT_DAILY_THRESHOLD_HOURS ?> in a day or
    over <?= (int) OT_WEEKLY_THRESHOLD_HOURS ?> in a week (Alberta's 8/44 rule).
</p>
<?php endif; ?>

<?php layout_end(); ?>
