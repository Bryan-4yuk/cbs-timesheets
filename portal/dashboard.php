<?php
/**
 * Dashboard — CBS Timesheet Portal
 *
 * One screen per role. Everything above the fold answers the question the
 * user has when they open the app: what needs me right now? Staff see their
 * week; the office also sees what is waiting to be approved and billed.
 */

declare(strict_types=1);
require __DIR__ . '/includes/bootstrap.php';
require __DIR__ . '/includes/layout.php';

require_login();

$user  = current_user();
$uid   = (int) $user['id'];
$start = period_start();
$end   = period_end();
$today = (new DateTimeImmutable('today'))->format('Y-m-d');

/* --- This week's sheet and entries ------------------------------------ */
$st = db()->prepare('SELECT id, status FROM timesheets WHERE employee_id = :uid AND period_start_date = :start LIMIT 1');
$st->execute([':uid' => $uid, ':start' => $start]);
$week       = $st->fetch() ?: null;
$weekStatus = (string) ($week['status'] ?? 'draft');

$entries = [];
if ($week) {
    $st = db()->prepare('SELECT work_date, start_at, end_at, net_hours FROM timesheet_entries WHERE timesheet_id = :t ORDER BY start_at');
    $st->execute([':t' => (int) $week['id']]);
    foreach ($st->fetchAll() as $row) {
        $d = (string) $row['work_date'];
        if (isset($entries[$d])) {
            $entries[$d]['net_hours'] += (float) $row['net_hours'];
            $entries[$d]['end_at'] = $row['end_at'];
        } else {
            $row['net_hours'] = (float) $row['net_hours'];
            $entries[$d] = $row;
        }
    }
}
$weekHours  = array_sum(array_column($entries, 'net_hours'));
$daysLogged = count($entries);

$days = [];
for ($i = 0; $i < 7; $i++) {
    $days[] = (new DateTimeImmutable($start))->modify("+{$i} days")->format('Y-m-d');
}
$barFor = static function (?array $en): ?array {
    if (!$en) {
        return null;
    }
    $s = new DateTimeImmutable((string) $en['start_at']);
    $t = new DateTimeImmutable((string) $en['end_at']);
    $l = ((int) $s->format('G') * 60 + (int) $s->format('i')) / 1440 * 100;
    $w = min(100 - $l, ($t->getTimestamp() - $s->getTimestamp()) / 60 / 1440 * 100);
    return ['left' => round($l, 2), 'width' => round(max(1.5, $w), 2)];
};

/* --- Awaiting review (supervisors and admins) ------------------------- */
$pending = [];
if (can_review()) {
    $sql = 'SELECT t.id, t.period_start_date, t.status, u.full_name,
                   COALESCE(SUM(e.net_hours), 0) AS hours
              FROM timesheets t
              JOIN users u ON u.id = t.employee_id
              LEFT JOIN timesheet_entries e ON e.timesheet_id = t.id
             WHERE t.status = :status ';
    $params = [':status' => 'submitted'];

    if (!is_admin()) {
        // :me1 and :me2 hold the same value on purpose: real server-side
        // prepares will not accept one named placeholder twice.
        $sql .= ' AND (
                    t.supervisor_id = :me1
                    OR EXISTS (
                        SELECT 1
                          FROM timesheet_entries te
                          JOIN project_supervisors ps ON ps.project_id = te.project_id
                         WHERE te.timesheet_id = t.id
                           AND ps.supervisor_id = :me2
                    )
                  ) ';
        $params[':me1'] = $uid;
        $params[':me2'] = $uid;
    }

    $sql .= ' GROUP BY t.id, t.period_start_date, t.status, u.full_name
              ORDER BY t.period_start_date ASC, u.full_name ASC
              LIMIT 8';

    $st = db()->prepare($sql);
    $st->execute($params);
    $pending = $st->fetchAll();
}

/* --- Office numbers (admin) ------------------------------------------- */
$office = null;
if (is_admin()) {
    $office = [
        'signups' => (int) db()->query("SELECT COUNT(*) FROM users WHERE account_status = 'pending'")->fetchColumn(),
        'ready'   => (int) db()->query(
            'SELECT COUNT(*) FROM (
                SELECT 1 FROM timesheet_entries e
                  LEFT JOIN invoices i ON i.timesheet_id = e.timesheet_id AND i.project_id = e.project_id
                 WHERE i.id IS NULL
                 GROUP BY e.timesheet_id, e.project_id) x'
        )->fetchColumn(),
        'month'   => (float) db()->query(
            "SELECT COALESCE(SUM(total), 0) FROM invoices
              WHERE issue_date >= DATE_FORMAT(CURDATE(), '%Y-%m-01')"
        )->fetchColumn(),
        'staff'   => (int) db()->query("SELECT COUNT(*) FROM users WHERE is_active = 1 AND role = 'employee'")->fetchColumn(),
    ];
}

/* --- Team this week (admin): who is working, who has not logged ------ */
$team = [];
if (is_admin()) {
    $st = db()->prepare(
        "SELECT u.id, u.full_name, u.position, u.role, t.id AS sheet_id, t.status,
                COALESCE(SUM(e.net_hours), 0) AS hours, COUNT(e.id) AS days, MAX(e.work_date) AS last_day,
                GROUP_CONCAT(DISTINCT c.company_name ORDER BY c.company_name SEPARATOR ', ') AS clients
           FROM users u
           LEFT JOIN timesheets t        ON t.employee_id = u.id AND t.period_start_date = :start
           LEFT JOIN timesheet_entries e ON e.timesheet_id = t.id
           LEFT JOIN projects p          ON p.id = e.project_id
           LEFT JOIN clients c           ON c.id = p.client_id
          WHERE u.is_active = 1 AND u.role IN ('employee','supervisor','admin')
          GROUP BY u.id, u.full_name, u.position, u.role, t.id, t.status
          ORDER BY hours DESC, u.full_name"
    );
    $st->execute([':start' => $start]);
    $team = $st->fetchAll();
}
$working = count(array_filter($team, static fn($m) => (float) $m['hours'] > 0));

/* --- Recent weeks, for the trend bars --------------------------------- */
$st = db()->prepare(
    'SELECT t.id, t.period_start_date, t.status,
            COALESCE(SUM(e.net_hours), 0) AS hours
       FROM timesheets t
       LEFT JOIN timesheet_entries e ON e.timesheet_id = t.id
      WHERE t.employee_id = :uid
      GROUP BY t.id, t.period_start_date, t.status
      ORDER BY t.period_start_date DESC
      LIMIT 6'
);
$st->execute([':uid' => $uid]);
$recent  = $st->fetchAll();
$maxWeek = max(1.0, ...array_map(static fn($r) => (float) $r['hours'], $recent ?: [['hours' => 1]]));

$first = explode(' ', (string) $user['full_name'])[0];
$hello = (int) date('G') < 12 ? 'Good morning' : ((int) date('G') < 18 ? 'Good afternoon' : 'Good evening');

layout_start('Dashboard', ['pending' => count($pending)]);
?>

<div class="page-head">
    <div>
        <span class="eyebrow">Week of <?= e(fmt_date($start)) ?> &ndash; <?= e(fmt_date($end)) ?></span>
        <h1 class="h-page"><?= e($hello) ?>, <?= e($first) ?></h1>
    </div>
    <a class="btn btn--primary" href="timesheet.php">
        <i class="ri-add-line" aria-hidden="true"></i> <?= $daysLogged === 0 ? 'Log hours' : 'Open my week' ?>
    </a>
</div>

<?php if ($weekStatus === 'rejected'): ?>
    <div class="alert alert--error" role="alert"><div>
        <strong>This week was returned for edit.</strong>
        Open it, correct the entries your supervisor flagged, and submit again.
    </div></div>
<?php endif; ?>

<div class="grid-main">
    <section class="hero-tile" aria-label="This week">
        <img class="hero-tile__mark" src="/assets/brand/mark-3d.png" alt="" aria-hidden="true">
        <div class="hero-tile__label"><i class="ri-time-line" aria-hidden="true"></i> Hours this week <?= status_pill($weekStatus) ?></div>
        <div class="hero-tile__big tnum"><?= e(rtrim(rtrim(number_format($weekHours, 2), '0'), '.') ?: '0') ?><small>h</small></div>
        <div class="hero-tile__row">
            <span><b class="tnum"><?= $daysLogged ?></b> of 7 days logged</span>
            <?php if ($weekHours > 0 && in_array($weekStatus, ['draft', 'rejected'], true)): ?>
                <span>Not submitted yet</span>
            <?php endif; ?>
        </div>
        <div class="btn-row" style="margin-top:1.25rem;">
            <a class="btn btn--primary" href="timesheet.php">
                <i class="ri-time-line" aria-hidden="true"></i> <?= $daysLogged === 0 ? 'Fill my week' : 'Continue' ?>
            </a>
            <a class="btn btn--ghost" href="history.php">History</a>
        </div>
    </section>

    <section class="card" aria-labelledby="chart-h">
        <div class="card__head">
            <h2 class="h-sub" id="chart-h">Your shifts</h2>
            <span class="u-muted u-small">24-hour view</span>
        </div>
        <div class="shift-chart">
        <?php foreach ($days as $d):
            $en = $entries[$d] ?? null; $bar = $barFor($en); ?>
            <a class="shift-row<?= $d === $today ? ' is-today' : '' ?>" href="timesheet.php#d-<?= e($d) ?>" style="text-decoration:none;color:inherit;">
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

<?php if ($office !== null): ?>
<h2 class="h-sub" style="margin:2rem 0 .85rem;">The office</h2>
<dl class="stat-grid">
    <div class="stat"><dt><i class="ri-checkbox-circle-line" aria-hidden="true"></i>To approve</dt><dd class="tnum"><?= count($pending) ?></dd></div>
    <div class="stat"><dt><i class="ri-user-add-line" aria-hidden="true"></i>New sign-ups</dt><dd class="tnum"><?= $office['signups'] ?></dd></div>
    <div class="stat"><dt><i class="ri-file-list-3-line" aria-hidden="true"></i>Ready to bill</dt><dd class="tnum"><?= $office['ready'] ?></dd></div>
    <div class="stat"><dt><i class="ri-money-dollar-circle-line" aria-hidden="true"></i>Billed this month</dt><dd class="tnum"><small><?= e(CO_CURRENCY) ?></small> <?= e(fmt_money($office['month'])) ?></dd></div>
</dl>
<?php endif; ?>

<?php if ($team): ?>
<div class="card__head" style="margin:2rem 0 .85rem;">
    <h2 class="h-sub">Team this week</h2>
    <span class="u-muted u-small"><?= $working ?> of <?= count($team) ?> working</span>
</div>
<ul class="link-tiles link-tiles--wide">
    <?php foreach ($team as $m): $h = (float) $m['hours']; ?>
    <li>
        <a class="row-link" href="<?= $m['sheet_id'] ? 'review.php?id=' . (int) $m['sheet_id'] : 'people.php#u-' . (int) $m['id'] ?>">
            <span class="avatar" aria-hidden="true"><?= e(initials((string) $m['full_name'])) ?></span>
            <span class="row-link__main">
                <span class="row-link__title"><?= e($m['full_name']) ?></span>
                <span class="row-link__meta">
                    <?php if ($h > 0): ?>
                        <?= (int) $m['days'] ?> <?= (int) $m['days'] === 1 ? 'day' : 'days' ?> &middot; last <?= e((new DateTimeImmutable((string) $m['last_day']))->format('D j')) ?><?= $m['clients'] ? ' &middot; ' . e($m['clients']) : '' ?>
                    <?php else: ?>
                        <?= e($m['position'] ?: ucfirst((string) $m['role'])) ?> &middot; no hours logged yet
                    <?php endif; ?>
                </span>
            </span>
            <?php if ($h > 0): ?>
                <?= status_pill((string) $m['status']) ?>
                <span class="row-link__hours tnum"><?= e(rtrim(rtrim(number_format($h, 2), '0'), '.')) ?> h</span>
            <?php else: ?>
                <span class="pill pill--muted">Not working</span>
            <?php endif; ?>
        </a>
    </li>
    <?php endforeach; ?>
</ul>
<?php endif; ?>

<div class="grid-2" style="margin-top:1.25rem;">
<?php if (can_review()): ?>
    <section class="card" aria-labelledby="pending-h">
        <div class="card__head">
            <h2 class="h-sub" id="pending-h">Waiting on you</h2>
            <?php if ($pending): ?><a class="btn btn--ghost btn--sm" href="<?= is_admin() ? 'people.php#requests' : 'approvals.php' ?>">See all</a><?php endif; ?>
        </div>
        <?php if (!$pending): ?>
            <p class="u-muted u-small" style="margin:0;"><i class="ri-check-double-line" aria-hidden="true" style="color:var(--amber-ink);"></i>
                Every submitted timesheet has been reviewed.</p>
        <?php else: ?>
            <ul class="rows">
            <?php foreach ($pending as $p): ?>
                <li>
                    <a class="row-link" href="review.php?id=<?= (int) $p['id'] ?>">
                        <span class="avatar" aria-hidden="true"><?= e(initials((string) $p['full_name'])) ?></span>
                        <span class="row-link__main">
                            <span class="row-link__title"><?= e($p['full_name']) ?></span>
                            <span class="row-link__meta">Week of <?= e(fmt_date($p['period_start_date'])) ?></span>
                        </span>
                        <span class="row-link__hours tnum"><?= e(number_format((float) $p['hours'], 1)) ?></span>
                        <i class="ri-arrow-right-s-line" aria-hidden="true"></i>
                    </a>
                </li>
            <?php endforeach; ?>
            </ul>
        <?php endif; ?>
    </section>
<?php endif; ?>

    <section class="card" aria-labelledby="recent-h">
        <div class="card__head">
            <h2 class="h-sub" id="recent-h">Your recent weeks</h2>
            <a class="btn btn--ghost btn--sm" href="history.php">History</a>
        </div>
        <?php if (!$recent): ?>
            <p class="u-muted u-small" style="margin:0;">Your first week starts as soon as you log a shift.</p>
        <?php else: ?>
            <div class="bar-list">
            <?php foreach ($recent as $r): $h = (float) $r['hours']; ?>
                <a class="bar-list__row" href="timesheet.php?week=<?= e($r['period_start_date']) ?>" style="color:inherit;text-decoration:none;">
                    <span><?= e((new DateTimeImmutable((string) $r['period_start_date']))->format('M j')) ?></span>
                    <span class="bar-list__track"><span class="bar-list__fill" style="width:<?= round($h / $maxWeek * 100, 1) ?>%;"></span></span>
                    <span class="tnum"><b><?= e(number_format($h, 1)) ?></b> h</span>
                </a>
            <?php endforeach; ?>
            </div>
        <?php endif; ?>
    </section>
</div>

<?php if (is_admin()): ?>
<h2 class="h-sub" style="margin:2rem 0 .85rem;">Go to</h2>
<ul class="link-tiles">
    <?php foreach ([
        ['invoices.php', 'ri-file-list-3-line', 'Invoices', 'Make the invoice + timesheet PDF for a week'],
        ['projects.php', 'ri-building-2-line', 'Clients & jobs', 'Rates, GST, usual shifts'],
        ['people.php', 'ri-team-line', 'People', $office['staff'] . ' active staff'],
        ['reports.php', 'ri-bar-chart-2-line', 'Reports', 'Hours by person, job and week, CSV export'],
    ] as [$href, $icon, $title, $meta]): ?>
    <li>
        <a class="row-link" href="<?= e($href) ?>">
            <span class="row-link__icon"><i class="<?= e($icon) ?>" aria-hidden="true"></i></span>
            <span class="row-link__main">
                <span class="row-link__title"><?= e($title) ?></span>
                <span class="row-link__meta"><?= e($meta) ?></span>
            </span>
            <i class="ri-arrow-right-s-line" aria-hidden="true"></i>
        </a>
    </li>
    <?php endforeach; ?>
</ul>
<?php endif; ?>

<?php layout_end(); ?>
