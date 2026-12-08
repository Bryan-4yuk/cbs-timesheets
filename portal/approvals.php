<?php
/**
 * Approval queue — CBS Timesheet Portal (SRS Module 3)
 *
 * Everything waiting on this reviewer, oldest first: a timesheet that has
 * been sitting for three weeks is a payroll problem, not a backlog item.
 */

declare(strict_types=1);
require __DIR__ . '/includes/bootstrap.php';
require __DIR__ . '/includes/layout.php';

require_role(ROLE_SUPERVISOR, ROLE_ADMIN);

$uid = (int) user_id();

/* Filter. Whitelisted, then mapped to fixed SQL — the value never reaches
   the statement as text. */
$filter = get('show', 'pending');
if (!in_array($filter, ['pending', 'approved', 'returned', 'all'], true)) {
    $filter = 'pending';
}

$statusSql = [
    'pending'  => "t.status = 'submitted'",
    'approved' => "t.status IN ('supervisor_approved','client_approved')",
    'returned' => "t.status = 'rejected'",
    'all'      => "t.status <> 'draft'",
][$filter];

$sql = "SELECT t.id, t.period_start_date, t.status, t.submitted_at,
               u.full_name, u.email,
               COALESCE(SUM(e.net_hours), 0) AS hours,
               (SELECT COUNT(*) FROM validation_flags vf
                 WHERE vf.timesheet_id = t.id AND vf.resolved_at IS NULL) AS flag_count,
               (SELECT COUNT(*) FROM validation_flags vf2
                 WHERE vf2.timesheet_id = t.id AND vf2.resolved_at IS NULL
                   AND vf2.severity = 'hard_error') AS blocker_count
          FROM timesheets t
          JOIN users u ON u.id = t.employee_id
          LEFT JOIN timesheet_entries e ON e.timesheet_id = t.id
         WHERE {$statusSql} ";

$params = [];

// Supervisors are scoped to their own projects; admins see everything.
// :me1 / :me2 hold the same value because ATTR_EMULATE_PREPARES is false
// and MariaDB rejects a repeated named placeholder.
if (!is_admin()) {
    $sql .= ' AND (
                t.supervisor_id = :me1
                OR EXISTS (
                    SELECT 1
                      FROM timesheet_entries te
                      JOIN project_supervisors ps ON ps.project_id = te.project_id
                     WHERE te.timesheet_id = t.id AND ps.supervisor_id = :me2
                )
              ) ';
    $params[':me1'] = $uid;
    $params[':me2'] = $uid;
}

$sql .= ' GROUP BY t.id, t.period_start_date, t.status, t.submitted_at, u.full_name, u.email
          ORDER BY (t.status = \'submitted\') DESC, t.period_start_date ASC, u.full_name ASC
          LIMIT 200';

$st = db()->prepare($sql);
$st->execute($params);
$rows = $st->fetchAll();

$pendingCount = 0;
foreach ($rows as $r) {
    if ($r['status'] === 'submitted') {
        $pendingCount++;
    }
}

$tabs = [
    'pending'  => 'Pending',
    'approved' => 'Approved',
    'returned' => 'Returned',
    'all'      => 'All',
];

layout_start('Approvals', ['pending' => $pendingCount]);
?>

<span class="eyebrow">Review queue</span>
<h1 class="h-page" style="margin-bottom:1.25rem;">
    <?= $pendingCount === 0 ? 'Nothing waiting' : $pendingCount . ' waiting on you' ?>
</h1>

<nav class="seg" aria-label="Filter timesheets">
    <?php foreach ($tabs as $key => $label): ?>
        <a class="seg__item<?= $filter === $key ? ' is-current' : '' ?>"
           href="approvals.php?show=<?= e($key) ?>"
           <?= $filter === $key ? 'aria-current="true"' : '' ?>><?= e($label) ?></a>
    <?php endforeach; ?>
</nav>

<?php if (!$rows): ?>
    <div class="empty">
        <i class="ri-check-double-line" aria-hidden="true"></i>
        <h2 class="h-sub">Nothing here</h2>
        <p class="u-muted" style="font-size:var(--step--1);margin:0;">
            <?= $filter === 'pending'
                 ? 'Every submitted timesheet on your projects has been reviewed.'
                 : 'No timesheets match this filter.' ?>
        </p>
    </div>
<?php else: ?>
    <ul class="rows">
        <?php foreach ($rows as $r): ?>
        <li>
            <a class="row-link" href="review.php?id=<?= (int) $r['id'] ?>">
                <span class="avatar" aria-hidden="true"><?= e(initials((string) $r['full_name'])) ?></span>
                <span class="row-link__main">
                    <span class="row-link__title"><?= e($r['full_name']) ?></span>
                    <span class="row-link__meta">
                        Week of <?= e(fmt_date((string) $r['period_start_date'])) ?>
                        &middot; <?= status_pill((string) $r['status']) ?>
                        <?php if ((int) $r['blocker_count'] > 0): ?>
                            <span class="pill pill--error"><?= (int) $r['blocker_count'] ?> must fix</span>
                        <?php elseif ((int) $r['flag_count'] > 0): ?>
                            <span class="pill pill--warn"><?= (int) $r['flag_count'] ?> to check</span>
                        <?php endif; ?>
                    </span>
                </span>
                <span class="row-link__hours tnum"><?= e(number_format((float) $r['hours'], 1)) ?></span>
                <i class="ri-arrow-right-s-line" aria-hidden="true"></i>
            </a>
        </li>
        <?php endforeach; ?>
    </ul>

    <p class="u-muted" style="font-size:var(--step--2);margin-top:1.5rem;text-align:center;">
        Showing <?= count($rows) ?> timesheet<?= count($rows) === 1 ? '' : 's' ?>.
        <?= is_admin() ? 'You see every project.' : 'Scoped to projects you supervise.' ?>
    </p>
<?php endif; ?>

<?php layout_end(); ?>
