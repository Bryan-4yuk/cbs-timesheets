<?php
/**
 * Review one timesheet — CBS Timesheet Portal (SRS Module 3)
 *
 * The screen where money is decided. Every path through it is audited,
 * and access is re-checked against project assignment on every request
 * rather than trusted from the queue that linked here.
 */

declare(strict_types=1);
require __DIR__ . '/includes/bootstrap.php';
require __DIR__ . '/includes/layout.php';

require_role(ROLE_SUPERVISOR, ROLE_ADMIN);

$uid = (int) user_id();
$id  = (int) get('id', '0');

if ($id <= 0) {
    flash('error', 'No timesheet specified.');
    redirect((is_admin() ? 'people.php#requests' : 'approvals.php'));
}

/**
 * Load the sheet AND authorise it in the same query.
 *
 * Doing the permission check in SQL rather than in PHP after the fetch
 * means there is no window where the row exists in memory for someone
 * who is not allowed to see it — and no second code path to forget.
 */
function load_reviewable(int $id, int $uid, bool $admin): ?array
{
    $sql = 'SELECT t.*, u.full_name, u.email, u.id AS emp_id
              FROM timesheets t
              JOIN users u ON u.id = t.employee_id
             WHERE t.id = :id ';
    $params = [':id' => $id];

    if (!$admin) {
        $sql .= ' AND (
                    t.supervisor_id = :me1
                    OR EXISTS (
                        SELECT 1 FROM timesheet_entries te
                          JOIN project_supervisors ps ON ps.project_id = te.project_id
                         WHERE te.timesheet_id = t.id AND ps.supervisor_id = :me2
                    )
                  ) ';
        $params[':me1'] = $uid;
        $params[':me2'] = $uid;
    }

    $st = db()->prepare($sql . ' LIMIT 1');
    $st->execute($params);
    return $st->fetch() ?: null;
}

$sheet = load_reviewable($id, $uid, is_admin());

if (!$sheet) {
    // Same response whether the sheet does not exist or is not yours:
    // a distinguishable 404 would let a supervisor enumerate other
    // people's timesheet IDs.
    audit_log('timesheet.review_denied', $uid, ['entity_type' => 'timesheets', 'entity_id' => $id]);
    flash('error', 'That timesheet is not available to you.');
    redirect((is_admin() ? 'people.php#requests' : 'approvals.php'));
}

/* ---------------------------------------------------------------------
   Decision
   --------------------------------------------------------------------- */
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_require();

    $action = post('action');
    $note   = mb_substr(post('note'), 0, 2000);

    /* Reopen request from the employee: reopen for edit, or keep as is */
    if ($action === 'reopen' || $action === 'keep') {
        if (!$sheet['reopen_requested_at']) {
            flash('error', 'There is no open request on this week.');
            redirect('review.php?id=' . $id);
        }
        if ($action === 'keep') {
            db()->prepare('UPDATE timesheets SET reopen_requested_at = NULL, reopen_reason = NULL WHERE id = :id')->execute([':id' => $id]);
            audit_log('timesheet.reopen_declined', $uid, ['entity_type' => 'timesheets', 'entity_id' => $id]);
            $msg = 'Your request to reopen this week was not accepted' . ($note !== '' ? ': ' . $note : '.');
            send_mail((string) $sheet['email'], 'Reopen request — week of ' . fmt_date((string) $sheet['period_start_date']),
                "Hello " . $sheet['full_name'] . ",

" . $msg . "

The week stays as it was submitted." . mail_signature());
            flash('ok', 'Week kept as it is. ' . $sheet['full_name'] . ' has been told.');
            redirect('review.php?id=' . $id);
        }
        $why = 'Reopened at your request: ' . $sheet['reopen_reason'] . ($note !== '' ? ' — ' . $note : '');
        db()->prepare(
            "UPDATE timesheets SET status = 'rejected', supervisor_id = :sup, supervisor_notes = :n,
                    reopen_requested_at = NULL, reopen_reason = NULL WHERE id = :id"
        )->execute([':sup' => $uid, ':n' => $why, ':id' => $id]);
        audit_log('timesheet.reopen', $uid, ['entity_type' => 'timesheets', 'entity_id' => $id, 'reason' => $sheet['reopen_reason']]);
        mail_timesheet_decision((string) $sheet['email'], (string) $sheet['full_name'], fmt_date((string) $sheet['period_start_date']), false, $why);
        $inv = db()->prepare('SELECT invoice_number FROM invoices WHERE timesheet_id = :id');
        $inv->execute([':id' => $id]);
        $nums = $inv->fetchAll(PDO::FETCH_COLUMN);
        flash($nums ? 'info' : 'ok', 'Week reopened for ' . $sheet['full_name'] . '.'
            . ($nums ? ' Invoice #' . implode(', #', $nums) . ' was made from this week: update it on Invoices once the hours are corrected.' : ''));
        redirect((is_admin() ? 'people.php#requests' : 'approvals.php'));
    }

    if ($sheet['status'] !== 'submitted') {
        flash('error', 'This timesheet is no longer awaiting review.');
        redirect('review.php?id=' . $id);
    }

    if ($action === 'approve') {
        if (has_blocking_flags($id) && post('acknowledge') !== '1') {
            flash('error', 'This timesheet has unresolved must-fix flags. Return it, or tick the acknowledgement.');
            redirect('review.php?id=' . $id . '#decision');
        }

        $pdo = db();
        $pdo->beginTransaction();
        try {
            $pdo->prepare(
                'UPDATE timesheets
                    SET status = :s, supervisor_id = :sup,
                        supervisor_approval_at = NOW(), supervisor_notes = :note
                  WHERE id = :id AND status = :expected'
            )->execute([
                ':s' => 'supervisor_approved', ':sup' => $uid,
                ':note' => $note !== '' ? $note : null,
                ':id' => $id, ':expected' => 'submitted',
            ]);

            if ($note !== '' || has_blocking_flags($id)) {
                resolve_flags($id, $uid, $note !== '' ? $note : 'Acknowledged on approval.');
            }
            $pdo->commit();
        } catch (Throwable $ex) {
            $pdo->rollBack();
            throw $ex;
        }

        audit_log('timesheet.approve', $uid, [
            'entity_type' => 'timesheets', 'entity_id' => $id,
            'employee' => $sheet['full_name'], 'period' => $sheet['period_start_date'],
        ]);

        mail_timesheet_decision(
            (string) $sheet['email'], (string) $sheet['full_name'],
            fmt_date((string) $sheet['period_start_date']), true, $note
        );

        flash('ok', 'Approved — ' . $sheet['full_name'] . ', week of '
                  . fmt_date((string) $sheet['period_start_date']) . '.', 'Done');
        redirect((is_admin() ? 'people.php#requests' : 'approvals.php'));
    }

    if ($action === 'reject') {
        if ($note === '') {
            flash('error', 'Give a reason. The employee needs to know what to correct.');
            redirect('review.php?id=' . $id . '#decision');
        }

        db()->prepare(
            'UPDATE timesheets
                SET status = :s, supervisor_id = :sup, supervisor_notes = :note
              WHERE id = :id AND status = :expected'
        )->execute([
            ':s' => 'rejected', ':sup' => $uid, ':note' => $note,
            ':id' => $id, ':expected' => 'submitted',
        ]);

        audit_log('timesheet.reject', $uid, [
            'entity_type' => 'timesheets', 'entity_id' => $id,
            'employee' => $sheet['full_name'], 'reason' => $note,
        ]);

        mail_timesheet_decision(
            (string) $sheet['email'], (string) $sheet['full_name'],
            fmt_date((string) $sheet['period_start_date']), false, $note
        );

        flash('ok', 'Returned to ' . $sheet['full_name'] . ' for edit.');
        redirect((is_admin() ? 'people.php#requests' : 'approvals.php'));
    }

    if ($action === 'revalidate') {
        validate_timesheet($id);
        flash('ok', 'Validation checks re-run.');
        redirect('review.php?id=' . $id);
    }
}

/* ---------------------------------------------------------------------
   Read
   --------------------------------------------------------------------- */
$st = db()->prepare(
    'SELECT e.*, p.project_name, c.company_name
       FROM timesheet_entries e
       JOIN projects p ON p.id = e.project_id
       JOIN clients  c ON c.id = p.client_id
      WHERE e.timesheet_id = :tid
      ORDER BY e.work_date'
);
$st->execute([':tid' => $id]);
$entries = $st->fetchAll();

$flags   = timesheet_flags($id);
$blocked = has_blocking_flags($id);

$daily = array_map(static fn($e) => (float) $e['net_hours'], $entries);
$ot    = split_overtime($daily);

layout_start('Review');
?>

<a class="btn btn--ghost btn--sm" href="<?= e(is_admin() ? 'people.php#requests' : 'approvals.php') ?>" style="margin-bottom:1.25rem;">
    <i class="ri-arrow-left-line" aria-hidden="true"></i> <?= is_admin() ? 'Back to People' : 'Back to queue' ?>
</a>
<a class="btn btn--ghost btn--sm" href="sheet.php?id=<?= (int) $sheet['id'] ?>" style="margin-bottom:1.25rem;">
    <i class="ri-download-2-line" aria-hidden="true"></i> Timesheet PDF
</a>

<div style="display:flex;align-items:center;gap:.9rem;margin-bottom:1.25rem;">
    <span class="avatar" style="width:3rem;height:3rem;font-size:1rem;" aria-hidden="true">
        <?= e(initials((string) $sheet['full_name'])) ?>
    </span>
    <div style="min-width:0;">
        <h1 class="h-page" style="font-size:var(--step-1);"><?= e($sheet['full_name']) ?></h1>
        <p class="u-muted" style="font-size:var(--step--1);margin:0;">
            Week of <?= e(fmt_date((string) $sheet['period_start_date'])) ?>
            &middot; submitted <?= e(fmt_datetime($sheet['submitted_at'])) ?>
        </p>
    </div>
</div>

<?php if ($sheet['reopen_requested_at']): ?>
<section class="card card--ink" id="reopen-request" style="margin-bottom:1.25rem;">
    <div class="card__head">
        <h2 class="h-sub"><i class="ri-lock-unlock-line" aria-hidden="true" style="color:var(--amber);"></i> <?= e($sheet['full_name']) ?> asks to reopen this week</h2>
    </div>
    <p style="margin:0 0 1rem;">&ldquo;<?= e((string) $sheet['reopen_reason']) ?>&rdquo; &middot; <?= e(fmt_datetime((string) $sheet['reopen_requested_at'])) ?></p>
    <form method="post" action="review.php?id=<?= $id ?>">
        <?= csrf_field() ?>
        <div class="field">
            <label for="reopen-note" style="color:#fff;">Note to them <span style="opacity:.6;">(optional)</span></label>
            <input type="text" id="reopen-note" name="note" maxlength="500">
        </div>
        <div class="btn-row">
            <button class="btn btn--amber" type="submit" name="action" value="reopen"><i class="ri-lock-unlock-line" aria-hidden="true"></i> Reopen for edit</button>
            <button class="btn btn--ghost" type="submit" name="action" value="keep">Keep as it is</button>
        </div>
    </form>
</section>
<?php endif; ?>

<dl class="stat-grid">
    <div class="stat"><dt>Total</dt><dd class="tnum"><?= e(number_format($ot['total'], 1)) ?></dd></div>
<?php if (OT_MODE === 'alberta'): ?>
    <div class="stat"><dt>Regular</dt><dd class="tnum"><?= e(number_format($ot['regular'], 1)) ?></dd></div>
    <div class="stat"><dt>Overtime</dt><dd class="tnum"><?= e(number_format($ot['overtime'], 1)) ?></dd></div>
<?php endif; ?>
    <div class="stat"><dt>Status</dt><dd style="font-size:var(--step-1);"><?= status_pill((string) $sheet['status']) ?></dd></div>
</dl>

<?php if ($flags): ?>
<section class="card" style="border-left:var(--rule-w) solid <?= $blocked ? 'var(--danger)' : 'var(--warn)' ?>;">
    <div class="card__head">
        <h2 class="h-sub">Validation <?= count($flags) ?> flag<?= count($flags) === 1 ? '' : 's' ?></h2>
        <form method="post" action="review.php?id=<?= $id ?>" style="margin:0;">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="revalidate">
            <button class="btn btn--ghost btn--sm" type="submit">Re-run</button>
        </form>
    </div>
    <ul style="list-style:none;margin:0;padding:0;">
        <?php foreach ($flags as $f): ?>
            <li style="display:flex;gap:.7rem;align-items:flex-start;padding:.6rem 0;border-top:1px solid var(--border);">
                <?= severity_pill((string) $f['severity']) ?>
                <span style="font-size:var(--step--1);flex:1;"><?= e($f['message']) ?></span>
            </li>
        <?php endforeach; ?>
    </ul>
</section>
<?php else: ?>
    <div class="alert alert--ok" role="status">
        <strong>No flags.</strong> The validation checks found nothing unusual on this week.
    </div>
<?php endif; ?>

<h2 class="h-sub" style="margin:2rem 0 .85rem;">Entries</h2>

<?php if (!$entries): ?>
    <div class="empty"><i class="ri-calendar-line" aria-hidden="true"></i>
        <h3 class="h-sub">No entries</h3></div>
<?php else: ?>
    <div class="table-wrap">
        <table class="data">
            <caption class="u-hide">Timesheet entries for the week</caption>
            <thead>
                <tr>
                    <th scope="col">Day</th>
                    <th scope="col">Project</th>
                    <th scope="col">Start</th>
                    <th scope="col">End</th>
                    <th scope="col" class="num">Break</th>
                    <th scope="col" class="num">Hours</th>
                    <th scope="col">Notes</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($entries as $en): ?>
                <tr>
                    <th scope="row" style="font-weight:600;"><?= e(fmt_day((string) $en['work_date'])) ?></th>
                    <td><?= e($en['company_name']) ?> &mdash; <?= e($en['project_name']) ?></td>
                    <td class="tnum"><?= e(substr((string) $en['start_at'], 11, 5)) ?></td>
                    <td class="tnum">
                        <?= e(substr((string) $en['end_at'], 11, 5)) ?>
                        <?php if (substr((string) $en['end_at'], 0, 10) !== (string) $en['work_date']): ?>
                            <span class="u-muted" title="Next day">+1</span>
                        <?php endif; ?>
                    </td>
                    <td class="num"><?= (int) $en['break_minutes'] ?>m</td>
                    <td class="num" style="font-weight:700;"><?= e(number_format((float) $en['net_hours'], 2)) ?></td>
                    <td style="white-space:normal;max-width:18rem;"><?= e((string) $en['notes']) ?></td>
                </tr>
                <?php endforeach; ?>
            </tbody>
            <tfoot>
                <tr>
                    <th scope="row" colspan="5" style="text-align:right;">Total</th>
                    <td class="num" style="font-weight:700;"><?= e(number_format($ot['total'], 2)) ?></td>
                    <td></td>
                </tr>
            </tfoot>
        </table>
    </div>
<?php endif; ?>

<?php if ($sheet['status'] === 'submitted'): ?>
<section class="card card--accent" id="decision" style="margin-top:2rem;">
    <h2 class="h-sub" style="margin-bottom:.85rem;">Decision</h2>

    <form method="post" action="review.php?id=<?= $id ?>#decision" data-guard>
        <?= csrf_field() ?>

        <div class="field">
            <label for="note">Note</label>
            <textarea id="note" name="note" rows="3"
                      placeholder="Required when returning. Optional when approving."></textarea>
            <p class="field__hint">This is emailed to <?= e($sheet['full_name']) ?> and kept on the record.</p>
        </div>

        <?php if ($blocked): ?>
            <div class="alert alert--error" role="alert">
                <strong>Must-fix flags are open.</strong>
                Return this timesheet, or acknowledge the flags to approve anyway.
            </div>
            <label style="display:flex;gap:.6rem;align-items:flex-start;margin-bottom:1.15rem;font-size:var(--step--1);">
                <input type="checkbox" name="acknowledge" value="1"
                       style="width:1.35rem;height:1.35rem;min-height:0;flex:none;margin-top:.15rem;">
                <span>I have checked these with <?= e($sheet['full_name']) ?> and the hours are correct.</span>
            </label>
        <?php endif; ?>

        <div class="btn-row">
            <button class="btn btn--primary" type="submit" name="action" value="approve" data-busy="Approving…">
                <i class="ri-check-line" aria-hidden="true"></i> Approve
            </button>
            <button class="btn btn--danger" type="submit" name="action" value="reject" data-busy="Returning…" formnovalidate>
                <i class="ri-arrow-go-back-line" aria-hidden="true"></i> Return for edit
            </button>
        </div>
    </form>
</section>
<?php elseif ($sheet['supervisor_notes']): ?>
    <div class="card" style="margin-top:2rem;">
        <h2 class="h-sub" style="margin-bottom:.5rem;">Supervisor note</h2>
        <p class="u-muted" style="font-size:var(--step--1);margin:0;"><?= e((string) $sheet['supervisor_notes']) ?></p>
        <p class="u-muted" style="font-size:var(--step--2);margin:.75rem 0 0;">
            <?= e(fmt_datetime($sheet['supervisor_approval_at'])) ?>
        </p>
    </div>
<?php endif; ?>

<?php layout_end(); ?>
