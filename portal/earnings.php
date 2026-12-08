<?php
/**
 * Earnings — CBS Timesheet Portal (admin)
 *
 * What the logged hours are worth, per month, per job and per person,
 * at each job's billing rate (the job's own rate, else the client's).
 * The same rounding as the invoices: labour rounded to the cent, GST on
 * the rounded labour. Next to it, what has actually been invoiced, so
 * the office sees what is still to bill.
 *
 * Billing rates are the client's money, so this page is admin only.
 */

declare(strict_types=1);
require __DIR__ . '/includes/bootstrap.php';
require __DIR__ . '/includes/layout.php';

require_role(ROLE_ADMIN);

$thisYear = (int) date('Y');
$year     = (int) get('year', (string) $thisYear);
if ($year < 2020 || $year > $thisYear + 1) {
    $year = $thisYear;
}
$onlyApproved = get('approved') === '1';
$statusSql    = $onlyApproved
    ? "t.status IN ('supervisor_approved','client_approved')"
    : "t.status <> 'rejected'";

/* --- Hours per month × job ------------------------------------------- */
$st = db()->prepare(
    "SELECT DATE_FORMAT(e.work_date, '%Y-%m') AS ym, p.id AS project_id,
            p.project_name, p.project_number, p.hourly_rate,
            c.company_name, c.hourly_rate AS client_rate, c.gst_rate,
            SUM(e.net_hours) AS hours, COUNT(DISTINCT t.employee_id) AS people
       FROM timesheet_entries e
       JOIN timesheets t ON t.id = e.timesheet_id
       JOIN projects p   ON p.id = e.project_id
       JOIN clients c    ON c.id = p.client_id
      WHERE YEAR(e.work_date) = :y AND {$statusSql}
      GROUP BY ym, p.id
      ORDER BY ym, c.company_name, p.project_name"
);
$st->execute([':y' => $year]);
$rows = $st->fetchAll();

/* --- Hours per person × job (for the year) ---------------------------- */
$st = db()->prepare(
    "SELECT u.id AS user_id, u.full_name, u.position, p.id AS project_id, p.project_name,
            p.hourly_rate, c.company_name, c.hourly_rate AS client_rate, c.gst_rate,
            SUM(e.net_hours) AS hours, COUNT(DISTINCT e.work_date) AS days
       FROM timesheet_entries e
       JOIN timesheets t ON t.id = e.timesheet_id
       JOIN users u      ON u.id = t.employee_id
       JOIN projects p   ON p.id = e.project_id
       JOIN clients c    ON c.id = p.client_id
      WHERE YEAR(e.work_date) = :y AND {$statusSql}
      GROUP BY u.id, p.id
      ORDER BY u.full_name, p.project_name"
);
$st->execute([':y' => $year]);
$people = $st->fetchAll();

/* --- Invoiced, by the month the invoiced work started ------------------ */
$st = db()->prepare(
    "SELECT DATE_FORMAT(period_start, '%Y-%m') AS ym, project_id, SUM(total) AS total, SUM(subtotal) AS subtotal
       FROM invoices WHERE YEAR(period_start) = :y GROUP BY ym, project_id"
);
$st->execute([':y' => $year]);
$invoiced = [];
foreach ($st->fetchAll() as $r) {
    $invoiced[$r['ym'] . '|' . $r['project_id']] = (float) $r['total'];
}

/* --- Work it out ------------------------------------------------------- */
$months  = [];   // ym => totals
$noRate  = [];
$grand   = ['hours' => 0.0, 'subtotal' => 0.0, 'gst' => 0.0, 'total' => 0.0, 'invoiced' => 0.0];
foreach ($rows as &$r) {
    $rate = project_rate($r);
    $r['rate'] = $rate;
    $r['fig']  = $rate !== null ? invoice_figures((float) $r['hours'], $rate, (float) $r['gst_rate']) : null;
    $r['inv']  = $invoiced[$r['ym'] . '|' . $r['project_id']] ?? 0.0;
    if ($rate === null) {
        $noRate[$r['project_id']] = $r['company_name'] . ' · ' . $r['project_name'];
    }
    $m = &$months[$r['ym']];
    $m ??= ['hours' => 0.0, 'subtotal' => 0.0, 'gst' => 0.0, 'total' => 0.0, 'invoiced' => 0.0, 'rows' => []];
    $m['rows'][] = &$r;
    $m['hours']    += (float) $r['hours'];
    $m['invoiced'] += $r['inv'];
    if ($r['fig']) {
        $m['subtotal'] += $r['fig']['subtotal'];
        $m['gst']      += $r['fig']['gst'];
        $m['total']    += $r['fig']['total'];
    }
    unset($m);
}
unset($r);
foreach ($months as $m) {
    foreach (['hours', 'subtotal', 'gst', 'total', 'invoiced'] as $k) {
        $grand[$k] += $m[$k];
    }
}
$toBill = max(0.0, $grand['total'] - $grand['invoiced']);

$byPerson = [];
foreach ($people as $p) {
    $rate = project_rate($p);
    $f = $rate !== null ? invoice_figures((float) $p['hours'], $rate, (float) $p['gst_rate']) : null;
    $id = (int) $p['user_id'];
    $byPerson[$id] ??= ['name' => $p['full_name'], 'position' => $p['position'], 'hours' => 0.0, 'subtotal' => 0.0, 'days' => 0, 'jobs' => []];
    $byPerson[$id]['hours']    += (float) $p['hours'];
    $byPerson[$id]['days']     += (int) $p['days'];
    $byPerson[$id]['subtotal'] += $f['subtotal'] ?? 0;
    $byPerson[$id]['jobs'][]    = $p['company_name'] . ' · ' . $p['project_name'];
}
uasort($byPerson, static fn($a, $b) => $b['subtotal'] <=> $a['subtotal']);

$monthName = static fn(string $ym): string => (new DateTimeImmutable($ym . '-01'))->format('F Y');

/* --- CSV ---------------------------------------------------------------- */
if (get('export') === 'csv') {
    // Cells starting with = + - @ are formulas in Excel: neutralise them.
    $safe = static fn($v): string => preg_match('/^[=+\-@\t\r]/', (string) $v) ? "'" . $v : (string) $v;
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="CBS_Earnings_' . $year . ($onlyApproved ? '_approved' : '') . '.csv"');
    header('Cache-Control: no-store');
    $out = fopen('php://output', 'w');
    fwrite($out, "\xEF\xBB\xBF");
    fputcsv($out, ['Month', 'Client', 'Job', 'Project #', 'Hours', 'Rate (' . CO_CURRENCY . ')',
                   'Labour', 'GST', 'Total', 'Invoiced']);
    foreach ($months as $ym => $m) {
        foreach ($m['rows'] as $r) {
            fputcsv($out, [$monthName($ym), $safe($r['company_name']), $safe($r['project_name']), $safe((string) $r['project_number']),
                number_format((float) $r['hours'], 2, '.', ''),
                $r['rate'] !== null ? number_format($r['rate'], 2, '.', '') : 'no rate',
                $r['fig'] ? number_format($r['fig']['subtotal'], 2, '.', '') : '',
                $r['fig'] ? number_format($r['fig']['gst'], 2, '.', '') : '',
                $r['fig'] ? number_format($r['fig']['total'], 2, '.', '') : '',
                number_format($r['inv'], 2, '.', '')]);
        }
    }
    fputcsv($out, []);
    fputcsv($out, ['Year total', '', '', '', number_format($grand['hours'], 2, '.', ''), '',
        number_format($grand['subtotal'], 2, '.', ''), number_format($grand['gst'], 2, '.', ''),
        number_format($grand['total'], 2, '.', ''), number_format($grand['invoiced'], 2, '.', '')]);
    fputcsv($out, ['Hours counted', $onlyApproved ? 'Approved timesheets only' : 'All timesheets except returned ones']);
    fclose($out);
    audit_log('report.earnings_export', user_id(), ['year' => $year]);
    exit;
}

$qs = static fn(array $extra = []): string => http_build_query(array_merge(
    ['year' => $year], $onlyApproved ? ['approved' => '1'] : [], $extra
));
$maxMonth = max(1.0, ...array_values(array_map(static fn($m) => $m['total'], $months ?: [['total' => 1]])));

layout_start('Earnings');
?>

<nav class="seg" aria-label="Reports">
    <a class="seg__item" href="reports.php">Hours &amp; payroll</a>
    <a class="seg__item is-current" href="earnings.php" aria-current="page">Earnings</a>
</nav>

<div class="page-head">
    <div>
        <h1 class="h-page">Earnings <?= $year ?></h1>
        <p>What the logged hours are worth at each job's rate, and how much of it is already invoiced.</p>
    </div>
    <div class="btn-row">
        <a class="btn btn--ghost btn--icon" href="earnings.php?<?= e($qs(['year' => $year - 1])) ?>" aria-label="<?= $year - 1 ?>"><i class="ri-arrow-left-s-line" aria-hidden="true"></i></a>
        <?php if ($year < $thisYear): ?>
            <a class="btn btn--ghost btn--icon" href="earnings.php?<?= e($qs(['year' => $year + 1])) ?>" aria-label="<?= $year + 1 ?>"><i class="ri-arrow-right-s-line" aria-hidden="true"></i></a>
        <?php endif; ?>
        <a class="btn btn--ghost" href="earnings.php?<?= e($qs(['approved' => $onlyApproved ? null : '1'])) ?>">
            <i class="ri-<?= $onlyApproved ? 'checkbox-line' : 'checkbox-blank-line' ?>" aria-hidden="true"></i> Approved only
        </a>
        <a class="btn btn--primary" href="earnings.php?<?= e($qs(['export' => 'csv'])) ?>">
            <i class="ri-download-2-line" aria-hidden="true"></i> CSV
        </a>
    </div>
</div>

<?php if ($noRate): ?>
    <div class="alert alert--warn" role="status"><div>
        <strong>No rate set</strong> for <?= e(implode(', ', $noRate)) ?>. Those hours are counted but not valued.
        Set a rate on <a href="projects.php">Clients &amp; jobs</a>.
    </div></div>
<?php endif; ?>

<div class="grid-main">
    <section class="hero-tile" aria-label="Year total">
        <img class="hero-tile__mark" src="/assets/brand/mark-3d.png" alt="" aria-hidden="true">
        <div class="hero-tile__label"><i class="ri-money-dollar-circle-line" aria-hidden="true"></i> Earned in <?= $year ?>, GST included</div>
        <div class="hero-tile__big tnum"><small style="margin:0 .3rem 0 0;"><?= e(CO_CURRENCY) ?></small><?= e(fmt_money($grand['total'])) ?></div>
        <div class="hero-tile__row">
            <span><b class="tnum"><?= e(number_format($grand['hours'], 2)) ?></b> hours</span>
            <span><b class="tnum"><?= e(fmt_money($grand['subtotal'])) ?></b> labour</span>
            <span><b class="tnum"><?= e(fmt_money($grand['gst'])) ?></b> GST</span>
        </div>
        <div class="hero-tile__row">
            <span><b class="tnum"><?= e(fmt_money($grand['invoiced'])) ?></b> invoiced</span>
            <span><b class="tnum" style="color:var(--amber);"><?= e(fmt_money($toBill)) ?></b> still to invoice</span>
        </div>
        <div class="btn-row" style="margin-top:1.25rem;">
            <a class="btn btn--primary" href="invoices.php"><i class="ri-file-list-3-line" aria-hidden="true"></i> Invoices</a>
        </div>
    </section>

    <section class="card" aria-labelledby="months-h">
        <div class="card__head">
            <h2 class="h-sub" id="months-h">By month</h2>
            <span class="u-muted u-small"><?= e(CO_CURRENCY) ?>, GST included</span>
        </div>
        <?php if (!$months): ?>
            <p class="u-muted u-small" style="margin:0;">No hours logged in <?= $year ?>.</p>
        <?php else: ?>
        <div class="bar-list">
            <?php foreach ($months as $ym => $m): ?>
            <a class="bar-list__row" href="#m-<?= e($ym) ?>" style="color:inherit;text-decoration:none;">
                <span><?= e((new DateTimeImmutable($ym . '-01'))->format('M')) ?></span>
                <span class="bar-list__track"><span class="bar-list__fill" style="width:<?= round($m['total'] / $maxMonth * 100, 1) ?>%;"></span></span>
                <span class="tnum"><b><?= e(fmt_money($m['total'])) ?></b></span>
            </a>
            <?php endforeach; ?>
        </div>
        <?php endif; ?>
    </section>
</div>

<?php foreach (array_reverse($months, true) as $ym => $m): ?>
<section class="card" id="m-<?= e($ym) ?>" style="margin-top:1rem;">
    <div class="card__head">
        <div>
            <h2 class="h-sub"><?= e($monthName($ym)) ?></h2>
            <p class="u-muted u-small" style="margin:.2rem 0 0;"><?= e(number_format($m['hours'], 2)) ?> h &middot; invoiced <?= e(CO_CURRENCY . ' ' . fmt_money($m['invoiced'])) ?></p>
        </div>
        <span class="row-link__hours tnum"><?= e(CO_CURRENCY . ' ' . fmt_money($m['total'])) ?></span>
    </div>
    <div class="table-wrap">
        <table class="data">
            <thead>
                <tr>
                    <th scope="col">Client &middot; job</th>
                    <th scope="col" class="num">Hours</th>
                    <th scope="col" class="num">Rate</th>
                    <th scope="col" class="num">Labour</th>
                    <th scope="col" class="num">GST</th>
                    <th scope="col" class="num">Total</th>
                    <th scope="col" class="num">Invoiced</th>
                </tr>
            </thead>
            <tbody>
            <?php foreach ($m['rows'] as $r): ?>
                <tr>
                    <th scope="row"><?= e($r['company_name']) ?> <span class="u-muted">&middot; <?= e($r['project_name']) ?><?= $r['project_number'] ? ' #' . e($r['project_number']) : '' ?></span></th>
                    <td class="num"><?= e(number_format((float) $r['hours'], 2)) ?></td>
                    <td class="num"><?= $r['rate'] !== null ? e(fmt_money($r['rate'])) : '<span class="u-muted">none</span>' ?></td>
                    <td class="num"><?= $r['fig'] ? e(fmt_money($r['fig']['subtotal'])) : '—' ?></td>
                    <td class="num"><?= $r['fig'] ? e(fmt_money($r['fig']['gst'])) : '—' ?></td>
                    <td class="num"><b><?= $r['fig'] ? e(fmt_money($r['fig']['total'])) : '—' ?></b></td>
                    <td class="num"><?= e(fmt_money($r['inv'])) ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</section>
<?php endforeach; ?>

<?php if ($byPerson): ?>
<h2 class="h-sub" style="margin:2rem 0 .85rem;">By person, <?= $year ?></h2>
<ul class="link-tiles link-tiles--wide">
    <?php foreach ($byPerson as $p): ?>
    <li>
        <div class="row-link">
            <span class="avatar" aria-hidden="true"><?= e(initials((string) $p['name'])) ?></span>
            <span class="row-link__main">
                <span class="row-link__title"><?= e($p['name']) ?></span>
                <span class="row-link__meta"><?= e(number_format($p['hours'], 2)) ?> h &middot; <?= (int) $p['days'] ?> days &middot; <?= e(implode(', ', array_unique($p['jobs']))) ?></span>
            </span>
            <span class="row-link__hours tnum" style="font-size:var(--step-0);"><?= e(fmt_money($p['subtotal'])) ?></span>
        </div>
    </li>
    <?php endforeach; ?>
</ul>
<p class="u-muted u-small" style="margin-top:.6rem;">Per person: labour billed to the client for their hours, before GST.</p>
<?php endif; ?>

<p class="u-muted u-small" style="margin-top:2rem;text-align:center;">
    Counts <?= $onlyApproved ? 'approved timesheets only' : 'every timesheet except returned ones' ?>.
    Invoiced amounts are grouped by the month the invoiced week started.
</p>

<?php layout_end(); ?>
