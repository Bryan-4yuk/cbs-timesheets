<?php
/**
 * Timesheet history — CBS Timesheet Portal
 *
 * Your own past weeks. Scoped to the signed-in user with no id parameter
 * anywhere: there is nothing here for an attacker to increment.
 */

declare(strict_types=1);
require __DIR__ . '/includes/bootstrap.php';
require __DIR__ . '/includes/layout.php';

require_login();

$uid = (int) user_id();

$st = db()->prepare(
    'SELECT t.id, t.period_start_date, t.status, t.submitted_at,
            t.supervisor_approval_at, t.supervisor_notes,
            s.full_name AS supervisor_name,
            COUNT(DISTINCT e.work_date) AS days,
            COALESCE(SUM(e.net_hours), 0) AS hours
       FROM timesheets t
       LEFT JOIN timesheet_entries e ON e.timesheet_id = t.id
       LEFT JOIN users s ON s.id = t.supervisor_id
      WHERE t.employee_id = :uid
      GROUP BY t.id, t.period_start_date, t.status, t.submitted_at,
               t.supervisor_approval_at, t.supervisor_notes, s.full_name
      ORDER BY t.period_start_date DESC
      LIMIT 104'
);
$st->execute([':uid' => $uid]);
$sheets = $st->fetchAll();

/* Per-week overtime needs each day, so pull the days for every sheet in
   one query rather than one query per week. */
$daysBySheet = [];
if ($sheets) {
    $ids = array_map(static fn($s) => (int) $s['id'], $sheets);
    $in  = implode(',', array_fill(0, count($ids), '?'));

    $ds = db()->prepare(
        "SELECT timesheet_id, work_date, SUM(net_hours) AS h
           FROM timesheet_entries
          WHERE timesheet_id IN ({$in})
          GROUP BY timesheet_id, work_date"
    );
    $ds->execute($ids);

    foreach ($ds->fetchAll() as $d) {
        $daysBySheet[(int) $d['timesheet_id']][] = (float) $d['h'];
    }
}

$totalHours = 0.0;
$totalOt    = 0.0;
foreach ($sheets as $s) {
    $ot = split_overtime($daysBySheet[(int) $s['id']] ?? []);
    $totalHours += $ot['total'];
    $totalOt    += $ot['overtime'];
}

layout_start('History');
?>

<span class="eyebrow">Your record</span>
<h1 class="h-page" style="margin-bottom:1.25rem;">Timesheet history</h1>

<dl class="stat-grid">
    <div class="stat"><dt>Weeks</dt><dd class="tnum"><?= count($sheets) ?></dd></div>
    <div class="stat"><dt>Total hours</dt><dd class="tnum"><?= e(number_format($totalHours, 1)) ?></dd></div>
<?php if (OT_MODE === 'alberta'): ?>
    <div class="stat"><dt>Overtime</dt><dd class="tnum"><?= e(number_format($totalOt, 1)) ?></dd></div>
<?php endif; ?>
</dl>

<?php if (!$sheets): ?>
    <div class="empty">
        <i class="ri-history-line" aria-hidden="true"></i>
        <h2 class="h-sub">Nothing yet</h2>
        <p class="u-muted" style="font-size:var(--step--1);margin:0 0 1.25rem;">
            Your first week appears here once you log a shift.
        </p>
        <a class="btn btn--primary" href="timesheet.php">Log your first shift</a>
    </div>
<?php else: ?>
    <?php foreach ($sheets as $s):
        $ot = split_overtime($daysBySheet[(int) $s['id']] ?? []);
    ?>
    <section class="card<?= $s['status'] === 'rejected' ? ' card--accent' : '' ?>">
        <div class="card__head">
            <div style="min-width:0;">
                <h2 class="h-sub" style="font-size:var(--step-0);">
                    Week of <?= e(fmt_date((string) $s['period_start_date'])) ?>
                </h2>
                <p class="u-muted" style="font-size:var(--step--2);margin:.25rem 0 0;">
                    <?= (int) $s['days'] ?> day<?= (int) $s['days'] === 1 ? '' : 's' ?>
                    <?php if ($s['submitted_at']): ?>
                        &middot; submitted <?= e(fmt_datetime($s['submitted_at'])) ?>
                    <?php endif; ?>
                </p>
            </div>
            <?= status_pill((string) $s['status']) ?>
        </div>

        <dl style="margin:0 0 .85rem;display:grid;grid-template-columns:repeat(<?= OT_MODE === 'alberta' ? 3 : 1 ?>,1fr);gap:.5rem;
                   font-size:var(--step--1);">
<?php if (OT_MODE === 'alberta'): ?>
            <div><dt class="u-muted">Regular</dt>
                 <dd class="tnum" style="margin:0;font-weight:700;"><?= e(number_format($ot['regular'], 2)) ?></dd></div>
            <div><dt class="u-muted">Overtime</dt>
                 <dd class="tnum" style="margin:0;font-weight:700;<?= $ot['overtime'] > 0 ? 'color:var(--amber);' : '' ?>">
                     <?= e(number_format($ot['overtime'], 2)) ?></dd></div>
<?php endif; ?>
            <div><dt class="u-muted">Total</dt>
                 <dd class="tnum" style="margin:0;font-weight:700;"><?= e(number_format($ot['total'], 2)) ?></dd></div>
        </dl>

        <?php if ($s['supervisor_notes']): ?>
            <div class="alert alert--<?= $s['status'] === 'rejected' ? 'error' : 'info' ?>"
                 style="margin-bottom:.85rem;">
                <strong><?= $s['status'] === 'rejected' ? 'Returned' : 'Note' ?><?php
                    if ($s['supervisor_name']) { echo ' by ' . e($s['supervisor_name']); } ?>:</strong>
                <?= e((string) $s['supervisor_notes']) ?>
            </div>
        <?php endif; ?>

        <div class="btn-row">
            <a class="btn btn--ghost btn--sm" href="timesheet.php?week=<?= e((string) $s['period_start_date']) ?>">
                <?= in_array($s['status'], ['draft', 'rejected'], true) ? 'Edit' : 'View' ?>
            </a>
            <a class="btn btn--ghost btn--sm" href="sheet.php?id=<?= (int) $s['id'] ?>">
                <i class="ri-download-2-line" aria-hidden="true"></i> PDF
            </a>
            <?php if ($s['supervisor_approval_at']): ?>
                <span class="u-muted" style="align-self:center;font-size:var(--step--2);">
                    Approved <?= e(fmt_datetime($s['supervisor_approval_at'])) ?>
                </span>
            <?php endif; ?>
        </div>
    </section>
    <?php endforeach; ?>
<?php endif; ?>

<?php layout_end(); ?>
