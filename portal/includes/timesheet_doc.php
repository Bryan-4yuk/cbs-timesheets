<?php
/**
 * The CBS weekly timesheet page (Letter landscape), filled from the portal.
 * Same layout as _docs/timesheet/CBS_Weekly-Timesheet.html. Styles live in
 * assets/doc.css. Used by invoice.php (page 2) and sheet.php.
 *
 * $d keys: sheet_no, full_name, position, client, site, proj_no,
 *          week_start, week_end (DateTimeImmutable), entries (date => row),
 *          task, hours, signed (bool), sign_date, comments, office (HTML).
 */

declare(strict_types=1);

if (!defined('CBS_PORTAL')) {
    http_response_code(404);
    exit;
}

function render_timesheet_doc(array $d): void
{
?>
<section class="paper paper--sheet">
    <div class="ts">
        <header>
            <div class="co">
                <b>CASEY BROWN SERVICE INC.</b><br>
                <?= e(CO_TAGLINE) ?><br>
                100 Example Street<br>
                Edmonton, Alberta, Canada<br>
                Tel: <?= e(CO_TEL) ?> &middot; <?= e(CO_EMAIL) ?>
            </div>
            <div class="lg"><img src="assets/img/cbs-logo-doc.png" alt="Casey Brown Service Inc. logo"></div>
            <div class="formbox">
                <h2>WEEKLY TIMESHEET</h2>
                <div class="sub">Daily hours record &middot; Field personnel</div>
                <div class="no">Timesheet No. <span><?= (int) $d['sheet_no'] ?></span></div>
            </div>
        </header>
        <div class="rule"></div>

        <div class="info">
            <div><label>Employee name</label><span><?= e($d['full_name']) ?></span></div>
            <div><label>CBS employee no.</label><span></span></div>
            <div><label>Client employee no.</label><span></span></div>
            <div><label>SAP ID</label><span></span></div>
            <div><label>Position / craft description</label><span><?= e($d['position']) ?></span></div>
            <div><label>Craft code</label><span></span></div>
            <div><label>Client</label><span><?= e($d['client']) ?></span></div>
            <div><label>Site / location</label><span><?= e($d['site']) ?></span></div>
            <div><label>Work order / project no.</label><span><?= e($d['proj_no']) ?></span></div>
            <div><label>PO no.</label><span></span></div>
            <div><label>Week starting (Sun)</label><span><?= e($d['week_start']->format('m/d/Y')) ?></span></div>
            <div><label>Week ending (Sat)</label><span><?= e($d['week_end']->format('m/d/Y')) ?></span></div>
        </div>

        <div class="sect">Hours worked</div>
        <table>
            <colgroup>
                <col style="width:.78in"><col style="width:.62in">
                <col style="width:.42in"><col style="width:.42in">
                <col style="width:.6in"><col style="width:.6in"><col style="width:.52in">
                <col style="width:.56in"><col style="width:.56in"><col style="width:.6in">
                <col style="width:.85in"><col>
            </colgroup>
            <thead>
                <tr>
                    <th>Day</th><th>Date<br>(mm/dd)</th>
                    <th>Day<br>shift</th><th>Night<br>shift</th>
                    <th>Time<br>in</th><th>Time<br>out</th><th>Break<br>(hrs)</th>
                    <th>Reg.<br>hours</th><th>OT<br>hours</th><th>Total<br>hours</th>
                    <th>Work order / project<br>(if different)</th><th>Work performed / tasks</th>
                </tr>
            </thead>
            <tbody>
            <?php for ($i = 0; $i < 7; $i++):
                $day = $d['week_start']->modify("+{$i} days");
                $en = $d['entries'][$day->format('Y-m-d')] ?? null;
                $sh = $en ? (int) substr((string) $en['start_at'], 11, 2) : null;
                $night = $en && ($sh >= 18 || $sh < 4);
            ?>
                <tr>
                    <td class="day"><?= e($day->format('l')) ?></td>
                    <td><?= e($day->format('m/d')) ?></td>
                    <td><span class="box"><?= $en && !$night ? '&#10004;' : '' ?></span></td>
                    <td><span class="box"><?= $night ? '&#10004;' : '' ?></span></td>
                    <?php if ($en): ?>
                        <td><?= e(substr((string) $en['start_at'], 11, 5)) ?></td>
                        <td><?= e(substr((string) $en['end_at'], 11, 5)) ?></td>
                        <td><?= e(number_format((int) $en['break_minutes'] / 60, 2)) ?></td>
                        <td><?= e(number_format((float) $en['net_hours'], 2)) ?></td>
                        <td>0.00</td>
                        <td><?= e(number_format((float) $en['net_hours'], 2)) ?></td>
                        <td></td>
                        <td class="task"><?= e($d['task']) ?></td>
                    <?php else: ?>
                        <td></td><td></td><td></td><td></td><td></td><td></td><td></td><td></td>
                    <?php endif; ?>
                </tr>
            <?php endfor; ?>
                <tr class="tot">
                    <td class="lbl" colspan="7">WEEKLY TOTALS</td>
                    <td><?= e(number_format($d['hours'], 2)) ?></td><td>0.00</td><td><?= e(number_format($d['hours'], 2)) ?></td>
                    <td colspan="2"></td>
                </tr>
            </tbody>
        </table>

        <div class="bottom">
            <div class="notes">
                <h3>Submission rules</h3>
                <ol>
                    <li>Fill in the date worked and tick day or night shift every day.</li>
                    <li>Use the work order number given by your on-site supervisor.</li>
                    <li>Overtime must be pre-approved; attach the approved OT form.</li>
                    <li>Submit the approved daily sheet to the client the same day, and this weekly sheet to CBS by end of week.</li>
                </ol>
                <div class="comments">
                    <h3>Comments</h3>
                    <p><?= e((string) ($d['comments'] ?? '')) ?></p>
                </div>
            </div>
            <div class="sigs">
                <div class="sig">
                    <h3>1 &middot; Employee</h3>
                    <p>I certify that the hours above are true and correct and that I worked them safely.</p>
                    <div class="ln big"><?php if ($d['signed']): ?><span class="script"><?= e(initials((string) $d['full_name'])) ?></span><?php endif; ?></div>
                    <div class="lab">Signature<?= $d['signed'] ? ' &middot; submitted in CBS Timesheets' : '' ?></div>
                    <div class="ln"><?= e($d['sign_date']) ?></div><div class="lab">Date</div>
                </div>
                <div class="sig">
                    <h3>2 &middot; Client supervisor</h3>
                    <p>Hours verified and approved on site.</p>
                    <div class="ln"></div><div class="lab">Name &amp; title</div>
                    <div class="ln big"></div><div class="lab">Signature</div>
                    <div class="ln"></div><div class="lab">Date</div>
                </div>
            </div>
        </div>

        <footer>
            <span><b>Casey Brown Service Inc.</b> &middot; Safety is our main goal</span>
            <span><?= $d['office'] ?></span>
        </footer>
    </div>
</section>
<?php
}
