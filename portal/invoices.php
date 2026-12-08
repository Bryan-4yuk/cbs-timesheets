<?php
/**
 * Invoices — CBS Timesheet Portal (admin)
 *
 * One invoice per job per weekly timesheet. Creating one takes the
 * client's next invoice number, freezes the figures (hours, rate, GST,
 * totals) so a later edit cannot silently change a sent invoice, and
 * opens the printable invoice + timesheet.
 *
 * If the hours were corrected after the invoice was made (it happens:
 * Friday's finish time changed twice on an early invoice), "Update figures"
 * recalculates it from the timesheet and keeps the same number.
 */

declare(strict_types=1);
require __DIR__ . '/includes/bootstrap.php';
require __DIR__ . '/includes/layout.php';

require_role(ROLE_ADMIN);

$me = (int) user_id();

/** Hours a timesheet holds for one job, and the rate that applies. */
function sheet_job_totals(int $tid, int $pid): ?array
{
    $st = db()->prepare(
        'SELECT SUM(e.net_hours) AS hours, MIN(e.work_date) AS first_day, MAX(e.work_date) AS last_day,
                p.hourly_rate, c.hourly_rate AS client_rate, c.gst_rate, c.id AS client_id
           FROM timesheet_entries e
           JOIN projects p ON p.id = e.project_id
           JOIN clients  c ON c.id = p.client_id
          WHERE e.timesheet_id = :t AND e.project_id = :p
          GROUP BY p.id'
    );
    $st->execute([':t' => $tid, ':p' => $pid]);
    $row = $st->fetch();
    return $row ?: null;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_require();
    $action = post('action');

    /* ---- Create ------------------------------------------------------ */
    if ($action === 'create') {
        $tid = (int) post('timesheet_id', '0');
        $pid = (int) post('project_id', '0');

        $t = sheet_job_totals($tid, $pid);
        $rate = $t ? project_rate($t) : null;

        if (!$t || (float) $t['hours'] <= 0) {
            flash('error', 'That week has no hours for that job.');
            redirect('invoices.php');
        }
        if ($rate === null) {
            flash('error', 'Set an hourly rate for this client first (Clients page).');
            redirect('invoices.php');
        }

        $sheet = db()->prepare('SELECT employee_id FROM timesheets WHERE id = :id');
        $sheet->execute([':id' => $tid]);
        $employeeId = (int) $sheet->fetchColumn();

        $f   = invoice_figures((float) $t['hours'], $rate, (float) $t['gst_rate']);
        $cid = (int) $t['client_id'];

        $pdo = db();
        $pdo->beginTransaction();
        try {
            // Lock the client row so two admins cannot take the same number.
            $n = $pdo->prepare('SELECT next_invoice_no FROM clients WHERE id = :id FOR UPDATE');
            $n->execute([':id' => $cid]);
            $number = (int) $n->fetchColumn();

            $pdo->prepare(
                'INSERT INTO invoices (client_id, invoice_number, timesheet_id, project_id, employee_id,
                        issue_date, period_start, period_end, hours, rate, gst_rate, subtotal, gst, total, created_by)
                 VALUES (:c, :no, :t, :p, :emp, CURDATE(), :ps, :pe, :h, :r, :g, :sub, :gst, :tot, :by)'
            )->execute([
                ':c' => $cid, ':no' => $number, ':t' => $tid, ':p' => $pid, ':emp' => $employeeId,
                ':ps' => $t['first_day'], ':pe' => $t['last_day'],
                ':h' => $f['hours'], ':r' => $f['rate'], ':g' => $f['gst_rate'],
                ':sub' => $f['subtotal'], ':gst' => $f['gst'], ':tot' => $f['total'], ':by' => $me,
            ]);
            $iid = (int) $pdo->lastInsertId();

            $pdo->prepare('UPDATE clients SET next_invoice_no = :n WHERE id = :id')
                ->execute([':n' => $number + 1, ':id' => $cid]);
            $pdo->commit();
        } catch (PDOException $ex) {
            $pdo->rollBack();
            if ((int) ($ex->errorInfo[1] ?? 0) === 1062) {
                flash('error', 'That week is already invoiced, or that invoice number is taken. Check the client\'s next number.');
                redirect('invoices.php');
            }
            throw $ex;
        }

        audit_log('invoice.create', $me, ['entity_type' => 'invoices', 'entity_id' => $iid, 'number' => $number]);
        flash('ok', 'Invoice #' . $number . ' created: ' . CO_CURRENCY . ' ' . fmt_money($f['total']) . '.', 'Invoice ready');
        redirect('invoice.php?id=' . $iid);
    }

    /* ---- Recalculate from the timesheet, same number ------------------ */
    if ($action === 'refresh') {
        $iid = (int) post('invoice_id', '0');
        $st = db()->prepare('SELECT * FROM invoices WHERE id = :id');
        $st->execute([':id' => $iid]);
        $inv = $st->fetch();
        $t = $inv ? sheet_job_totals((int) $inv['timesheet_id'], (int) $inv['project_id']) : null;
        $rate = $t ? project_rate($t) : null;

        if (!$inv || !$t || $rate === null) {
            flash('error', 'That invoice cannot be recalculated: its week has no hours or the rate is missing.');
            redirect('invoices.php');
        }

        $f = invoice_figures((float) $t['hours'], $rate, (float) $t['gst_rate']);
        db()->prepare(
            'UPDATE invoices SET period_start = :ps, period_end = :pe, hours = :h, rate = :r, gst_rate = :g,
                    subtotal = :sub, gst = :gst, total = :tot, issue_date = CURDATE()
              WHERE id = :id'
        )->execute([
            ':ps' => $t['first_day'], ':pe' => $t['last_day'], ':h' => $f['hours'], ':r' => $f['rate'],
            ':g' => $f['gst_rate'], ':sub' => $f['subtotal'], ':gst' => $f['gst'], ':tot' => $f['total'], ':id' => $iid,
        ]);
        audit_log('invoice.refresh', $me, ['entity_type' => 'invoices', 'entity_id' => $iid,
            'old_total' => $inv['total'], 'new_total' => $f['total']]);
        flash('ok', 'Invoice #' . $inv['invoice_number'] . ' updated: ' . CO_CURRENCY . ' ' . fmt_money($f['total']) . '.');
        redirect('invoice.php?id=' . $iid);
    }
}

/* --- Ready to invoice: weeks × jobs with hours and no invoice ---------- */
$ready = db()->query(
    "SELECT t.id AS timesheet_id, t.period_start_date, t.period_end_date, t.status,
            u.full_name, p.id AS project_id, p.project_name, p.project_number,
            p.hourly_rate, c.hourly_rate AS client_rate, c.gst_rate, c.company_name, c.next_invoice_no,
            SUM(e.net_hours) AS hours, COUNT(e.id) AS days
       FROM timesheets t
       JOIN users u             ON u.id = t.employee_id
       JOIN timesheet_entries e ON e.timesheet_id = t.id
       JOIN projects p          ON p.id = e.project_id
       JOIN clients c           ON c.id = p.client_id
       LEFT JOIN invoices i     ON i.timesheet_id = t.id AND i.project_id = p.id
      WHERE i.id IS NULL
      GROUP BY t.id, p.id
      ORDER BY t.period_start_date DESC, u.full_name"
)->fetchAll();

/* --- Issued ------------------------------------------------------------ */
$issued = db()->query(
    "SELECT i.*, c.company_name, p.project_name, u.full_name,
            (SELECT SUM(e.net_hours) FROM timesheet_entries e
              WHERE e.timesheet_id = i.timesheet_id AND e.project_id = i.project_id) AS live_hours
       FROM invoices i
       JOIN clients c  ON c.id = i.client_id
       JOIN projects p ON p.id = i.project_id
       JOIN users u    ON u.id = i.employee_id
      ORDER BY i.issue_date DESC, i.id DESC"
)->fetchAll();

$billed = 0.0;
$gstSum = 0.0;
foreach ($issued as $i) {
    $billed += (float) $i['total'];
    $gstSum += (float) $i['gst'];
}

layout_start('Invoices');
?>

<div class="page-head">
    <div>
        <h1 class="h-page">Invoices</h1>
        <p>Each logged week becomes an invoice and its timesheet, in one printable PDF.</p>
    </div>
</div>

<dl class="stat-grid">
    <div class="stat"><dt><i class="ri-file-list-3-line" aria-hidden="true"></i>Issued</dt><dd class="tnum"><?= count($issued) ?></dd></div>
    <div class="stat"><dt><i class="ri-hourglass-line" aria-hidden="true"></i>Ready to bill</dt><dd class="tnum"><?= count($ready) ?></dd></div>
    <div class="stat"><dt><i class="ri-money-dollar-circle-line" aria-hidden="true"></i>Billed</dt><dd class="tnum"><small><?= e(CO_CURRENCY) ?></small> <?= e(fmt_money($billed)) ?></dd></div>
    <div class="stat"><dt><i class="ri-percent-line" aria-hidden="true"></i>GST charged</dt><dd class="tnum"><small><?= e(CO_CURRENCY) ?></small> <?= e(fmt_money($gstSum)) ?></dd></div>
</dl>

<h2 class="h-sub" style="margin:1.5rem 0 .85rem;">Ready to invoice</h2>

<?php if (!$ready): ?>
    <div class="empty">
        <i class="ri-checkbox-circle-line" aria-hidden="true"></i>
        <h3 class="h-sub">Nothing waiting</h3>
        <p class="u-muted u-small" style="margin:0;">Every week with hours already has an invoice.</p>
    </div>
<?php else: ?>
<div class="grid-2">
    <?php foreach ($ready as $r):
        $rate = project_rate($r);
        $f = $rate !== null ? invoice_figures((float) $r['hours'], $rate, (float) $r['gst_rate']) : null;
    ?>
    <article class="card card--lift">
        <div class="card__head">
            <div style="min-width:0;">
                <h3 class="h-sub" style="font-size:var(--step-0);"><?= e($r['company_name']) ?></h3>
                <p class="u-muted u-small" style="margin:.15rem 0 0;">
                    <?= e($r['project_name']) ?><?= $r['project_number'] ? ' &middot; #' . e($r['project_number']) : '' ?>
                    &middot; <?= e($r['full_name']) ?>
                </p>
            </div>
            <?= status_pill((string) $r['status']) ?>
        </div>
        <dl class="kv" style="margin-bottom:1rem;">
            <dt>Week</dt><dd><?= e(fmt_date($r['period_start_date'])) ?> &ndash; <?= e(fmt_date($r['period_end_date'])) ?></dd>
            <dt>Hours</dt><dd class="tnum"><?= e(number_format((float) $r['hours'], 2)) ?> over <?= (int) $r['days'] ?> day<?= (int) $r['days'] === 1 ? '' : 's' ?></dd>
            <?php if ($f): ?>
                <dt>Total</dt><dd class="tnum"><?= e(CO_CURRENCY . ' ' . fmt_money($f['total'])) ?> <span class="u-muted" style="font-weight:500;">incl. GST <?= e(fmt_money($f['gst'])) ?></span></dd>
            <?php endif; ?>
        </dl>
        <?php if ($f): ?>
            <form method="post" action="invoices.php" data-guard style="margin:0;">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="create">
                <input type="hidden" name="timesheet_id" value="<?= (int) $r['timesheet_id'] ?>">
                <input type="hidden" name="project_id" value="<?= (int) $r['project_id'] ?>">
                <button class="btn btn--primary btn--sm" type="submit" data-busy="Creating…"
                        <?= $r['status'] === 'draft' ? 'data-confirm="This week is still a draft. Invoice it anyway?"' : '' ?>>
                    <i class="ri-file-add-line" aria-hidden="true"></i> Create invoice #<?= (int) $r['next_invoice_no'] ?>
                </button>
            </form>
        <?php else: ?>
            <div class="alert alert--warn" style="margin:0;"><div>No rate set. <a href="projects.php">Add one on the Clients page</a>.</div></div>
        <?php endif; ?>
    </article>
    <?php endforeach; ?>
</div>
<?php endif; ?>

<h2 class="h-sub" style="margin:2rem 0 .85rem;">Issued</h2>

<?php if (!$issued): ?>
    <div class="empty">
        <i class="ri-file-list-3-line" aria-hidden="true"></i>
        <h3 class="h-sub">No invoices yet</h3>
        <p class="u-muted u-small" style="margin:0;">Create one from a week above.</p>
    </div>
<?php else: ?>
<ul class="rows">
    <?php foreach ($issued as $i):
        $changed = abs((float) $i['live_hours'] - (float) $i['hours']) > 0.001; ?>
    <li>
        <div class="row-link" style="flex-wrap:wrap;">
            <span class="row-link__icon" aria-hidden="true"><i class="ri-file-text-line"></i></span>
            <a class="row-link__main" href="invoice.php?id=<?= (int) $i['id'] ?>" style="color:inherit;text-decoration:none;">
                <span class="row-link__title">#<?= (int) $i['invoice_number'] ?> &middot; <?= e($i['company_name']) ?></span>
                <span class="row-link__meta">
                    <?= e(fmt_date($i['period_start'])) ?> &ndash; <?= e(fmt_date($i['period_end'])) ?>
                    &middot; <?= e(number_format((float) $i['hours'], 2)) ?> h &middot; <?= e($i['full_name']) ?>
                </span>
            </a>
            <?php if ($changed): ?>
                <form method="post" action="invoices.php" style="margin:0;">
                    <?= csrf_field() ?>
                    <input type="hidden" name="action" value="refresh">
                    <input type="hidden" name="invoice_id" value="<?= (int) $i['id'] ?>">
                    <button class="btn btn--amber btn--sm" type="submit"
                            title="The timesheet now has <?= e(number_format((float) $i['live_hours'], 2)) ?> h">
                        <i class="ri-refresh-line" aria-hidden="true"></i> Hours changed: update
                    </button>
                </form>
            <?php endif; ?>
            <span class="row-link__hours tnum"><?= e(fmt_money((float) $i['total'])) ?></span>
            <a class="btn btn--ghost btn--icon" href="invoice.php?id=<?= (int) $i['id'] ?>" aria-label="Open invoice #<?= (int) $i['invoice_number'] ?>">
                <i class="ri-printer-line" aria-hidden="true"></i>
            </a>
        </div>
    </li>
    <?php endforeach; ?>
</ul>
<?php endif; ?>

<?php layout_end(); ?>
