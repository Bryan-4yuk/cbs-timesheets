<?php
/**
 * Weekly timesheet, printable — CBS Timesheet Portal
 *
 * The CBS paper timesheet (Letter landscape) filled from one week in the
 * portal, one page per job worked that week. "Save as PDF" in the print
 * window downloads it.
 *
 * Who may open it: the person who logged the week, a supervisor of a job
 * on it, or an administrator. Anyone else gets the same answer as for a
 * week that does not exist.
 */

declare(strict_types=1);
require __DIR__ . '/includes/bootstrap.php';
require __DIR__ . '/includes/timesheet_doc.php';

require_login();

$uid = (int) user_id();
$id  = (int) get('id', '0');

$sql = 'SELECT t.*, u.full_name, u.position AS user_position
          FROM timesheets t JOIN users u ON u.id = t.employee_id
         WHERE t.id = :id';
$params = [':id' => $id];
if (!is_admin()) {
    $sql .= ' AND (t.employee_id = :me1';
    $params[':me1'] = $uid;
    if (can_review()) {
        $sql .= ' OR t.supervisor_id = :me2 OR EXISTS (
                     SELECT 1 FROM timesheet_entries te
                       JOIN project_supervisors ps ON ps.project_id = te.project_id
                      WHERE te.timesheet_id = t.id AND ps.supervisor_id = :me3)';
        $params[':me2'] = $uid;
        $params[':me3'] = $uid;
    }
    $sql .= ')';
}
$st = db()->prepare($sql);
$st->execute($params);
$sheet = $st->fetch();

if (!$sheet) {
    audit_log('timesheet.print_denied', $uid, ['entity_type' => 'timesheets', 'entity_id' => $id]);
    flash('error', 'That timesheet is not available to you.');
    redirect('history.php');
}

/* Entries, grouped by job */
$st = db()->prepare(
    'SELECT e.*, p.project_name, p.project_number, p.site_location, p.location_address, p.position_title,
            c.company_name
       FROM timesheet_entries e
       JOIN projects p ON p.id = e.project_id
       JOIN clients c  ON c.id = p.client_id
      WHERE e.timesheet_id = :t
      ORDER BY c.company_name, p.project_name, e.work_date'
);
$st->execute([':t' => $id]);
$jobs = [];
foreach ($st->fetchAll() as $row) {
    $pid = (int) $row['project_id'];
    $jobs[$pid] ??= ['info' => $row, 'entries' => [], 'hours' => 0.0];
    $jobs[$pid]['entries'][$row['work_date']] = $row;
    $jobs[$pid]['hours'] += (float) $row['net_hours'];
}

$wStart   = new DateTimeImmutable((string) $sheet['period_start_date']);
$wEnd     = new DateTimeImmutable((string) $sheet['period_end_date']);
$signed   = $sheet['submitted_at'] !== null;
$signDate = $signed ? (new DateTimeImmutable((string) $sheet['submitted_at']))->format('m/d/Y') : '';
$statusTx = [
    'draft' => 'Draft, not submitted yet', 'submitted' => 'Submitted, waiting for approval',
    'supervisor_approved' => 'Approved', 'client_approved' => 'Approved by client', 'rejected' => 'Returned for edit',
][$sheet['status']] ?? $sheet['status'];

$slug = static fn(string $s): string => trim((string) preg_replace('/[^A-Za-z0-9]+/', '-', $s), '-');
$firstClient = $jobs ? (string) reset($jobs)['info']['company_name'] : '';
$fileName = 'CBS_Timesheet_' . $slug((string) $sheet['full_name'])
          . ($firstClient !== '' ? '_' . $slug($firstClient) : '')
          . '_' . $wStart->format('M') . $wStart->format('d') . '-' . $wEnd->format('d') . '_' . $wEnd->format('Y');

audit_log('timesheet.print', $uid, ['entity_type' => 'timesheets', 'entity_id' => $id]);

$back = (int) $sheet['employee_id'] === $uid
    ? 'timesheet.php?week=' . $wStart->format('Y-m-d')
    : 'review.php?id=' . $id;
$total = array_sum(array_column($jobs, 'hours'));
?>
<!DOCTYPE html>
<html lang="en-CA">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex, nofollow">
<title><?= e($fileName) ?></title>
<link rel="preconnect" href="https://fonts.googleapis.com">
<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
<link href="https://fonts.googleapis.com/css2?family=Archivo:wdth,wght@100..125,400..800&display=swap" rel="stylesheet">
<link href="https://cdnjs.cloudflare.com/ajax/libs/remixicon/4.6.0/remixicon.min.css" rel="stylesheet">
<link rel="stylesheet" href="assets/doc.css?v=<?= (int) @filemtime(__DIR__ . '/assets/doc.css') ?>">
</head>
<body>

<div class="bar">
    <div>
        <b>Timesheet &middot; <?= e($sheet['full_name']) ?></b>
        <small><?= e($wStart->format('M j') . ' – ' . $wEnd->format('M j, Y')) ?> &middot; <?= e(number_format($total, 2)) ?> h &middot; <?= e($statusTx) ?></small>
    </div>
    <div class="acts">
        <a class="b" href="<?= e($back) ?>"><i class="ri-arrow-left-line" aria-hidden="true"></i> Back</a>
        <?php if ($jobs): ?>
        <button class="b b--p" type="button" data-print><i class="ri-download-2-line" aria-hidden="true"></i> Save as PDF</button>
        <?php endif; ?>
    </div>
</div>

<?php if (!$jobs): ?>
    <p class="hint">No hours were logged that week, so there is nothing to print.</p>
<?php else: ?>
<p class="hint">In the print window choose <b>Save as PDF</b>.<?= count($jobs) > 1 ? ' One page per job.' : '' ?></p>

<div class="stage">
<?php foreach ($jobs as $job):
    $i = $job['info'];
    render_timesheet_doc([
        'sheet_no'   => $id,
        'full_name'  => (string) $sheet['full_name'],
        'position'   => (string) ($i['position_title'] ?: ($sheet['user_position'] ?: '')),
        'client'     => (string) $i['company_name'],
        'site'       => (string) ($i['site_location'] ?: $i['location_address']),
        'proj_no'    => $i['project_number'] ? 'Project # ' . $i['project_number'] : (string) $i['project_name'],
        'week_start' => $wStart,
        'week_end'   => $wEnd,
        'entries'    => $job['entries'],
        'task'       => trim($i['project_name'] . ($i['project_number'] ? ', Project # ' . $i['project_number'] : '')),
        'hours'      => $job['hours'],
        'signed'     => $signed,
        'sign_date'  => $signDate,
        'comments'   => (string) ($sheet['supervisor_notes'] ?? ''),
        'office'     => 'Status: <b>' . e($statusTx) . '</b> &nbsp;&middot;&nbsp; Printed ' . e(date('m/d/Y')),
    ]);
endforeach; ?>
</div>
<?php endif; ?>

<script src="assets/portal.js?v=<?= (int) @filemtime(__DIR__ . '/assets/portal.js') ?>" defer></script>
</body>
</html>
