<?php
/**
 * Invoice + timesheet — printable (admin)
 *
 * Page 1: the invoice (Letter, portrait), the same layout as the paper
 * CBS invoices. Page 2: the CBS weekly timesheet (Letter, landscape),
 * filled from the portal. "Save as PDF" in the browser's print dialog
 * produces the one combined PDF the office sends.
 *
 * Shared hosting has no headless browser, so the browser does the PDF.
 * The two named @page rules give each page its own orientation.
 */

declare(strict_types=1);
require __DIR__ . '/includes/bootstrap.php';

require __DIR__ . '/includes/timesheet_doc.php';

require_role(ROLE_ADMIN);

$id = (int) get('id', '0');
$st = db()->prepare(
    'SELECT i.*, c.company_name, c.address AS client_address,
            p.project_name, p.project_number, p.site_location, p.location_address, p.position_title,
            u.full_name, u.position AS user_position,
            t.period_start_date, t.period_end_date, t.status, t.submitted_at, t.supervisor_notes
       FROM invoices i
       JOIN clients c    ON c.id = i.client_id
       JOIN projects p   ON p.id = i.project_id
       JOIN users u      ON u.id = i.employee_id
       JOIN timesheets t ON t.id = i.timesheet_id
      WHERE i.id = :id'
);
$st->execute([':id' => $id]);
$inv = $st->fetch();

if (!$inv) {
    flash('error', 'No such invoice.');
    redirect('invoices.php');
}

/* Entries for this job on this sheet, keyed by date */
$es = db()->prepare(
    'SELECT * FROM timesheet_entries WHERE timesheet_id = :t AND project_id = :p ORDER BY work_date'
);
$es->execute([':t' => (int) $inv['timesheet_id'], ':p' => (int) $inv['project_id']]);
$entries = [];
foreach ($es->fetchAll() as $row) {
    $entries[$row['work_date']] = $row;
}

$hours    = (float) $inv['hours'];
$rate     = (float) $inv['rate'];
$gstRate  = (float) $inv['gst_rate'];
$pStart   = new DateTimeImmutable((string) $inv['period_start']);
$pEnd     = new DateTimeImmutable((string) $inv['period_end']);
$wStart   = new DateTimeImmutable((string) $inv['period_start_date']);
$wEnd     = new DateTimeImmutable((string) $inv['period_end_date']);
$issued   = new DateTimeImmutable((string) $inv['issue_date']);
$position = $inv['position_title'] ?: ($inv['user_position'] ?: '');
$site     = $inv['site_location'] ?: $inv['location_address'];
$projNo   = $inv['project_number'] ? 'Project # ' . $inv['project_number'] : $inv['project_name'];
$task     = trim($inv['project_name'] . ($inv['project_number'] ? ', Project # ' . $inv['project_number'] : ''));
$hrs      = static fn(float $h): string => rtrim(rtrim(number_format($h, 2, '.', ''), '0'), '.');

$period = $pStart->format('M j') . ' – ' . ($pStart->format('M') === $pEnd->format('M') ? $pEnd->format('j') : $pEnd->format('M j')) . ', ' . $pEnd->format('Y');

/* File name the browser suggests when saving as PDF */
$slug = static fn(string $s): string => trim(preg_replace('/[^A-Za-z0-9]+/', '-', $s), '-');
$fileName = 'CBS_Invoice-' . (int) $inv['invoice_number'] . '_with-Timesheet_' . $slug($inv['company_name'])
          . '_' . $pStart->format('M') . $pStart->format('d') . '-' . $pEnd->format('d') . '_' . $pEnd->format('Y');

/* Employee certification: the employee submitted the week in the portal */
$signed   = $inv['submitted_at'] !== null;
$signDate = $signed ? (new DateTimeImmutable((string) $inv['submitted_at']))->format('m/d/Y') : '';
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
        <b>Invoice #<?= (int) $inv['invoice_number'] ?> &middot; <?= e($inv['company_name']) ?></b>
        <small><?= e($period) ?> &middot; <?= e($hrs($hours)) ?> h &middot; <?= e(CO_CURRENCY . ' ' . fmt_money((float) $inv['total'])) ?></small>
    </div>
    <div class="acts">
        <a class="b" href="invoices.php"><i class="ri-arrow-left-line" aria-hidden="true"></i> Invoices</a>
        <a class="b" href="review.php?id=<?= (int) $inv['timesheet_id'] ?>"><i class="ri-time-line" aria-hidden="true"></i> Timesheet</a>
        <button class="b b--p" type="button" data-print><i class="ri-download-2-line" aria-hidden="true"></i> Save as PDF</button>
    </div>
</div>
<p class="hint">In the print window choose <b>Save as PDF</b>. Both pages come out as one file: the invoice, then the timesheet.</p>

<div class="stage">
<!-- ============================ PAGE 1: INVOICE ============================ -->
<section class="paper paper--invoice">
    <div class="inv">
        <img class="logo" src="assets/img/cbs-logo-doc.png" alt="Casey Brown Service Inc. logo">
        <h1>INVOICE #<?= (int) $inv['invoice_number'] ?></h1>
        <div class="sub"><?= e($inv['project_name']) ?> &middot; <?= e($pStart->format('F j') . ' – ' . ($pStart->format('F') === $pEnd->format('F') ? $pEnd->format('j') : $pEnd->format('F j')) . ', ' . $pEnd->format('Y')) ?></div>
        <div class="date">Date: <?= e($issued->format('F j, Y')) ?></div>

        <div class="party"><span class="lbl">From:</span><div>
            <b><?= e(CO_NAME) ?></b><br><?= e(CO_ADDRESS) ?><br>
            Email: <?= e(CO_EMAIL) ?>&nbsp;&nbsp;&nbsp; Tel: <?= e(CO_TEL) ?>&nbsp;&nbsp;&nbsp; Office: <?= e(CO_OFFICE) ?>
        </div></div>
        <div class="party"><span class="lbl">To:</span><div>
            <b><?= e($inv['company_name']) ?></b><?php if ($inv['client_address']): ?><br><?= e($inv['client_address']) ?><?php endif; ?>
        </div></div>

        <div class="meta">
            <?= e($inv['full_name']) ?><?= $position !== '' ? ', ' . e($position) : '' ?>
            <?= $inv['project_number'] ? ' &middot; Project # ' . e($inv['project_number']) : '' ?>
            &middot; Rate <?= e(CO_CURRENCY . ' ' . fmt_money($rate)) ?> / hour
        </div>

        <table class="t">
            <tr>
                <th style="width:30%">Service period</th>
                <th style="width:16%">Project #</th>
                <th class="n" style="width:12%">Hours</th>
                <th class="n" style="width:22%">Amount billed (<?= e(CO_CURRENCY) ?>)</th>
                <th class="n" style="width:20%">GST <?= e($hrs($gstRate)) ?>% (<?= e(CO_CURRENCY) ?>)</th>
            </tr>
            <tr>
                <td><?= e($period) ?></td>
                <td><?= e($inv['project_number'] ?: '—') ?></td>
                <td class="n"><?= e(number_format($hours, 2)) ?></td>
                <td class="n"><?= e(fmt_money((float) $inv['subtotal'])) ?></td>
                <td class="n"><?= e(fmt_money((float) $inv['gst'])) ?></td>
            </tr>
            <tr class="tot">
                <td>TOTAL LABOUR</td><td></td>
                <td class="n"><?= e(number_format($hours, 2)) ?></td>
                <td class="n"><?= e(fmt_money((float) $inv['subtotal'])) ?></td>
                <td class="n"><?= e(fmt_money((float) $inv['gst'])) ?></td>
            </tr>
        </table>

        <table class="sum">
            <tr><td>Labour (<?= e(number_format($hours, 2)) ?> hours × <?= e(CO_CURRENCY . ' ' . fmt_money($rate)) ?>)</td><td><?= e(fmt_money((float) $inv['subtotal'])) ?></td></tr>
            <tr><td>GST <?= e($hrs($gstRate)) ?>% on labour</td><td><?= e(fmt_money((float) $inv['gst'])) ?></td></tr>
            <tr class="due"><td>TOTAL AMOUNT DUE</td><td><?= e(CO_CURRENCY . ' ' . fmt_money((float) $inv['total'])) ?></td></tr>
        </table>

        <div class="words">
            TOTAL AMOUNT DUE:&nbsp; <?= e(CO_CURRENCY . ' ' . fmt_money((float) $inv['total'])) ?><br>
            <?= e(money_words((float) $inv['total'])) ?>
        </div>
        <div class="note">
            The weekly timesheet for <?= e($wStart->format('M j') . ' – ' . $wEnd->format('M j, Y')) ?> is attached.
        </div>
    </div>
</section>

<!-- ============================ PAGE 2: TIMESHEET ========================== -->
<?php
render_timesheet_doc([
    'sheet_no' => (int) $inv['timesheet_id'], 'full_name' => (string) $inv['full_name'], 'position' => (string) $position,
    'client' => (string) $inv['company_name'], 'site' => (string) $site, 'proj_no' => (string) $projNo,
    'week_start' => $wStart, 'week_end' => $wEnd, 'entries' => $entries, 'task' => $task, 'hours' => $hours,
    'signed' => $signed, 'sign_date' => $signDate, 'comments' => (string) ($inv['supervisor_notes'] ?? ''),
    'office' => 'Office use: Invoice no. <b>#' . (int) $inv['invoice_number'] . '</b> &nbsp;&middot;&nbsp; Date ' . e($issued->format('m/d/Y')),
]);
?>
</div>

<script src="assets/portal.js?v=<?= (int) @filemtime(__DIR__ . '/assets/portal.js') ?>" defer></script>
</body>
</html>
