<?php
/**
 * Reports and payroll export — CBS Timesheet Portal (SRS Module 5)
 */

declare(strict_types=1);
require __DIR__ . '/includes/bootstrap.php';
require __DIR__ . '/includes/layout.php';

require_role(ROLE_SUPERVISOR, ROLE_ADMIN);

$uid = (int) user_id();

/* --- Range. Validated, defaulted, and clamped. ----------------------- */
$from = get('from');
$to   = get('to');

$isDate = static fn(string $d): bool =>
    (bool) preg_match('/^\d{4}-\d{2}-\d{2}$/', $d) && strtotime($d) !== false;

if (!$isDate($from)) {
    $from = (new DateTimeImmutable(period_start(), new DateTimeZone(APP_TIMEZONE)))
        ->modify('-5 weeks')->format('Y-m-d');
}
if (!$isDate($to)) {
    $to = period_end();
}
if ($from > $to) {
    [$from, $to] = [$to, $from];
}

// A range wider than two years turns the export into a denial-of-service
// against a shared-hosting MySQL. Nobody runs payroll on that window.
//
// Clamping silently would be worse than refusing: someone exports what they
// think is "everything", gets two years, and reconciles against it. So the
// clamp is recorded and shown on the page and in the CSV footer.
$rangeClamped = false;
if ((strtotime($to) - strtotime($from)) > 63072000) {
    $from = (new DateTimeImmutable($to))->modify('-2 years')->format('Y-m-d');
    $rangeClamped = true;
}

$groupBy = get('group', 'employee');
if (!in_array($groupBy, ['employee', 'project', 'week'], true)) {
    $groupBy = 'employee';
}

$onlyApproved = get('approved', '1') === '1';

/* --- Scope --------------------------------------------------------------
   Supervisors are limited to their own projects. The scope clause is built
   from fixed strings; only the range and the user id are bound values. */
$scope  = '';
$params = [':from' => $from, ':to' => $to];

if (!is_admin()) {
    $scope = ' AND (
                t.supervisor_id = :me1
                OR EXISTS (
                    SELECT 1 FROM timesheet_entries te2
                      JOIN project_supervisors ps ON ps.project_id = te2.project_id
                     WHERE te2.timesheet_id = t.id AND ps.supervisor_id = :me2
                )
              ) ';
    $params[':me1'] = $uid;
    $params[':me2'] = $uid;
}

$statusClause = $onlyApproved
    ? " AND t.status IN ('supervisor_approved','client_approved') "
    : " AND t.status <> 'draft' ";

/**
 * Per-employee-per-week totals.
 *
 * Overtime cannot be summed in SQL: the 8/44 rule needs each day's hours
 * to decide whether the daily or the weekly rule dominates. So the query
 * returns days, and PHP applies the rule per week.
 */
$sql = "SELECT t.id AS timesheet_id, t.period_start_date, t.status,
               u.id AS user_id, u.full_name,
               p.id AS project_id, p.project_name, c.company_name,
               e.work_date, e.net_hours
          FROM timesheet_entries e
          JOIN timesheets t ON t.id = e.timesheet_id
          JOIN users      u ON u.id = t.employee_id
          JOIN projects   p ON p.id = e.project_id
          JOIN clients    c ON c.id = p.client_id
         WHERE e.work_date BETWEEN :from AND :to
           {$statusClause} {$scope}
         ORDER BY u.full_name, t.period_start_date, e.work_date";

$st = db()->prepare($sql);
$st->execute($params);
$raw = $st->fetchAll();

/* --- Aggregate in PHP so the 8/44 rule stays in one place ------------- */
$byWeek = [];      // "userId|weekStart" => rows
foreach ($raw as $r) {
    $byWeek[$r['user_id'] . '|' . $r['period_start_date']][] = $r;
}

$lines = [];       // one per employee-week
foreach ($byWeek as $key => $rows) {
    [$userId, $week] = explode('|', $key);

    $daily = [];
    $projects = [];
    foreach ($rows as $r) {
        $daily[$r['work_date']] = ($daily[$r['work_date']] ?? 0) + (float) $r['net_hours'];
        $projects[$r['project_name']] = $r['company_name'];
    }

    $ot = split_overtime(array_values($daily));

    $lines[] = [
        'user_id'   => (int) $userId,
        'name'      => $rows[0]['full_name'],
        'week'      => $week,
        'status'    => $rows[0]['status'],
        'projects'  => $projects,
        'days'      => count($daily),
        'total'     => $ot['total'],
        'regular'   => $ot['regular'],
        'overtime'  => $ot['overtime'],
    ];
}

usort($lines, static fn($a, $b) => [$a['name'], $a['week']] <=> [$b['name'], $b['week']]);

$grandTotal = array_sum(array_column($lines, 'total'));
$grandReg   = array_sum(array_column($lines, 'regular'));
$grandOt    = array_sum(array_column($lines, 'overtime'));

/* =====================================================================
   CSV EXPORT
   ===================================================================== */
if (get('export') === 'csv') {
    audit_log('report.export', $uid, [
        'entity_type' => 'report', 'entity_id' => 0,
        'from' => $from, 'to' => $to, 'rows' => count($lines),
    ]);

    $filename = sprintf('cbs-hours-%s-to-%s.csv', $from, $to);

    header('Content-Type: text/csv; charset=UTF-8');
    header('Content-Disposition: attachment; filename="' . $filename . '"');
    header('Cache-Control: no-store');
    header('X-Content-Type-Options: nosniff');

    $out = fopen('php://output', 'wb');

    // UTF-8 BOM so Excel opens accented names correctly instead of mojibake.
    fwrite($out, "\xEF\xBB\xBF");

    /**
     * Neutralise spreadsheet formula injection.
     *
     * A name or project stored as "=cmd|'/c calc'!A1" executes when the
     * file is opened in Excel. Prefixing with an apostrophe forces it to
     * be read as text. This is the export equivalent of escaping HTML.
     */
    $safe = static function ($v): string {
        $s = (string) $v;
        return preg_match('/^[=+\-@\t\r]/', $s) ? "'" . $s : $s;
    };

    fputcsv($out, ['Employee', 'Week starting', 'Days', 'Regular hours',
                   'Overtime hours', 'Total hours', 'Status', 'Projects']);

    foreach ($lines as $l) {
        fputcsv($out, [
            $safe($l['name']),
            $l['week'],
            $l['days'],
            number_format($l['regular'], 2, '.', ''),
            number_format($l['overtime'], 2, '.', ''),
            number_format($l['total'], 2, '.', ''),
            $safe(status_meta($l['status'])['label']),
            $safe(implode('; ', array_keys($l['projects']))),
        ]);
    }

    fputcsv($out, []);
    fputcsv($out, ['TOTAL', '', '',
        number_format($grandReg, 2, '.', ''),
        number_format($grandOt, 2, '.', ''),
        number_format($grandTotal, 2, '.', ''), '', '']);
    fputcsv($out, ['Range', $from . ' to ' . $to]);
    if ($rangeClamped) {
        fputcsv($out, ['NOTE', 'Range was limited to the most recent 2 years.']);
    }
    fputcsv($out, ['Generated', date('Y-m-d H:i'), 'by', $safe(current_user()['full_name'])]);
    fputcsv($out, ['Overtime rule', OT_MODE === 'alberta'
        ? 'Alberta 8/44 — greater of daily over 8 or weekly over 44'
        : 'None — every hour billed at the client rate']);

    fclose($out);
    exit;
}

$qs = static fn(array $over = []): string => http_build_query(array_merge([
    'from' => $from, 'to' => $to, 'group' => $groupBy, 'approved' => $onlyApproved ? '1' : '0',
], $over));

layout_start('Reports');
?>

<?php if (is_admin()): ?>
<nav class="seg" aria-label="Reports">
    <a class="seg__item is-current" href="reports.php" aria-current="page">Hours &amp; payroll</a>
    <a class="seg__item" href="earnings.php">Earnings</a>
</nav>
<?php endif; ?>
<span class="eyebrow">Payroll &amp; hours</span>
<h1 class="h-page" style="margin-bottom:1.25rem;">Reports</h1>

<form class="card" method="get" action="reports.php">
    <div class="input-group">
        <div class="field">
            <label for="from">From</label>
            <input type="date" id="from" name="from" value="<?= e($from) ?>">
        </div>
        <div class="field">
            <label for="to">To</label>
            <input type="date" id="to" name="to" value="<?= e($to) ?>">
        </div>
    </div>

    <label style="display:flex;gap:.6rem;align-items:center;margin-bottom:1.15rem;font-size:var(--step--1);">
        <input type="checkbox" name="approved" value="1" <?= $onlyApproved ? 'checked' : '' ?>
               style="width:1.35rem;height:1.35rem;min-height:0;flex:none;">
        <span>Approved timesheets only</span>
    </label>

    <div class="btn-row">
        <button class="btn btn--primary" type="submit">
            <i class="ri-filter-3-line" aria-hidden="true"></i> Apply
        </button>
        <a class="btn btn--ghost" href="reports.php?<?= e($qs(['export' => 'csv'])) ?>">
            <i class="ri-download-2-line" aria-hidden="true"></i> Export CSV
        </a>
    </div>
</form>

<?php if ($rangeClamped): ?>
    <div class="alert alert--info" role="status">
        <strong>Range limited to two years.</strong>
        Showing <?= e(fmt_date($from)) ?> onwards. Longer exports time out on
        shared hosting &mdash; run consecutive two-year exports if you need more.
    </div>
<?php endif; ?>

<dl class="stat-grid">
    <div class="stat"><dt>Employee-weeks</dt><dd class="tnum"><?= count($lines) ?></dd></div>
<?php if (OT_MODE === 'alberta'): ?>
    <div class="stat"><dt>Regular</dt><dd class="tnum"><?= e(number_format($grandReg, 1)) ?></dd></div>
    <div class="stat"><dt>Overtime</dt><dd class="tnum"><?= e(number_format($grandOt, 1)) ?></dd></div>
<?php endif; ?>
    <div class="stat"><dt>Total</dt><dd class="tnum"><?= e(number_format($grandTotal, 1)) ?></dd></div>
</dl>

<?php if (!$lines): ?>
    <div class="empty">
        <i class="ri-bar-chart-box-line" aria-hidden="true"></i>
        <h2 class="h-sub">Nothing in this range</h2>
        <p class="u-muted" style="font-size:var(--step--1);margin:0;">
            <?= $onlyApproved
                 ? 'No approved timesheets between these dates. Untick "approved only" to include submitted ones.'
                 : 'No timesheets between these dates.' ?>
        </p>
    </div>
<?php else: ?>
    <div class="table-wrap">
        <table class="data">
            <caption class="u-hide">Hours by employee and week</caption>
            <thead>
                <tr>
                    <th scope="col">Employee</th>
                    <th scope="col">Week</th>
                    <th scope="col" class="num">Days</th>
<?php if (OT_MODE === 'alberta'): ?>
                    <th scope="col" class="num">Regular</th>
                    <th scope="col" class="num">Overtime</th>
<?php endif; ?>
                    <th scope="col" class="num">Total</th>
                    <th scope="col">Status</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($lines as $l): ?>
                <tr>
                    <th scope="row" style="font-weight:600;"><?= e($l['name']) ?></th>
                    <td class="tnum"><?= e(fmt_date($l['week'])) ?></td>
                    <td class="num"><?= (int) $l['days'] ?></td>
<?php if (OT_MODE === 'alberta'): ?>
                    <td class="num"><?= e(number_format($l['regular'], 2)) ?></td>
                    <td class="num" style="<?= $l['overtime'] > 0 ? 'color:var(--amber);font-weight:700;' : '' ?>">
                        <?= e(number_format($l['overtime'], 2)) ?>
                    </td>
<?php endif; ?>
                    <td class="num" style="font-weight:700;"><?= e(number_format($l['total'], 2)) ?></td>
                    <td><?= status_pill($l['status']) ?></td>
                </tr>
                <?php endforeach; ?>
            </tbody>
            <tfoot>
                <tr>
                    <th scope="row" colspan="3" style="text-align:right;">Total</th>
<?php if (OT_MODE === 'alberta'): ?>
                    <td class="num" style="font-weight:700;"><?= e(number_format($grandReg, 2)) ?></td>
                    <td class="num" style="font-weight:700;"><?= e(number_format($grandOt, 2)) ?></td>
<?php endif; ?>
                    <td class="num" style="font-weight:700;"><?= e(number_format($grandTotal, 2)) ?></td>
                    <td></td>
                </tr>
            </tfoot>
        </table>
    </div>
<?php endif; ?>

<p class="u-muted" style="font-size:var(--step--2);margin-top:2rem;text-align:center;">
    <?= OT_MODE === 'alberta' ? 'Overtime is calculated per week under Alberta&rsquo;s 8/44 rule, not summed from the daily figures.' : 'Every hour is billed at the client rate; no automatic overtime.' ?>
    <?= is_admin() ? 'You see every project.' : 'Scoped to projects you supervise.' ?>
</p>

<?php layout_end(); ?>
