<?php
/**
 * Validation engine — CBS Timesheet Portal (SRS Module 2)
 *
 * Runs when a timesheet is submitted. Nothing here blocks a submission on
 * its own: the point is to put the anomalies in front of the supervisor
 * *before* they approve, not to argue with the employee at 6am on site.
 *
 * Severities:
 *   hard_error  the sheet cannot be approved until it is resolved
 *   warning     approve only with a deliberate acknowledgement
 *   notice      informational
 */

declare(strict_types=1);

if (!defined('CBS_PORTAL')) {
    http_response_code(404);
    exit;
}

/**
 * Re-evaluate a timesheet and replace its unresolved flags.
 *
 * Resolved flags are kept: they are part of the record of what a
 * supervisor was shown and what they decided about it.
 *
 * @return array<int,array{type:string,severity:string,message:string,entry_id:?int}>
 */
function validate_timesheet(int $timesheetId): array
{
    $pdo = db();

    $st = $pdo->prepare(
        'SELECT e.id, e.work_date, e.start_at, e.end_at, e.break_minutes, e.net_hours,
                p.project_name
           FROM timesheet_entries e
           JOIN projects p ON p.id = e.project_id
          WHERE e.timesheet_id = :tid
          ORDER BY e.start_at'
    );
    $st->execute([':tid' => $timesheetId]);
    $entries = $st->fetchAll();

    $flags = [];

    /* --- Per-entry checks -------------------------------------------- */
    $weekTotal = 0.0;
    foreach ($entries as $e) {
        $hours = (float) $e['net_hours'];
        $weekTotal += $hours;

        $span = (strtotime((string) $e['end_at']) - strtotime((string) $e['start_at'])) / 3600;

        if ($span >= FLAG_MISSING_CLOCKOUT_HOURS) {
            $flags[] = [
                'type'     => 'missing_clock_out',
                'severity' => 'hard_error',
                'entry_id' => (int) $e['id'],
                'message'  => sprintf(
                    '%s: shift spans %.1f hours. Check the clock-out time is right.',
                    fmt_day((string) $e['work_date']), $span
                ),
            ];
        }

        if ($hours > FLAG_EXCESSIVE_DAILY_HOURS) {
            $flags[] = [
                'type'     => 'excessive_hours',
                'severity' => 'warning',
                'entry_id' => (int) $e['id'],
                'message'  => sprintf(
                    '%s: %.2f worked hours, over the %d-hour daily threshold.',
                    fmt_day((string) $e['work_date']), $hours, FLAG_EXCESSIVE_DAILY_HOURS
                ),
            ];
        }
    }

    /* --- Overlapping shifts ------------------------------------------ */
    // Compared as timestamps rather than by date, so an overnight shift
    // that runs into the next morning is caught against that morning's
    // entry — which is the case that actually double-pays someone.
    $count = count($entries);
    for ($i = 0; $i < $count; $i++) {
        for ($j = $i + 1; $j < $count; $j++) {
            $aStart = strtotime((string) $entries[$i]['start_at']);
            $aEnd   = strtotime((string) $entries[$i]['end_at']);
            $bStart = strtotime((string) $entries[$j]['start_at']);
            $bEnd   = strtotime((string) $entries[$j]['end_at']);

            if ($aStart < $bEnd && $bStart < $aEnd) {
                $flags[] = [
                    'type'     => 'overlapping_shift',
                    'severity' => 'hard_error',
                    'entry_id' => (int) $entries[$j]['id'],
                    'message'  => sprintf(
                        '%s overlaps %s. The same hours cannot be billed twice.',
                        fmt_day((string) $entries[$j]['work_date']),
                        fmt_day((string) $entries[$i]['work_date'])
                    ),
                ];
            }
        }
    }

    /* --- Weekly total ------------------------------------------------- */
    if ($weekTotal > FLAG_EXCESSIVE_WEEKLY_HOURS) {
        $flags[] = [
            'type'     => 'excessive_hours',
            'severity' => 'warning',
            'entry_id' => null,
            'message'  => sprintf(
                'Week totals %.2f hours, over the %d-hour weekly threshold.',
                $weekTotal, FLAG_EXCESSIVE_WEEKLY_HOURS
            ),
        ];
    }

    if (!$entries) {
        $flags[] = [
            'type'     => 'missing_clock_out',
            'severity' => 'hard_error',
            'entry_id' => null,
            'message'  => 'This timesheet has no entries.',
        ];
    }

    /* --- Persist ------------------------------------------------------ */
    $pdo->beginTransaction();
    try {
        $pdo->prepare('DELETE FROM validation_flags WHERE timesheet_id = :tid AND resolved_at IS NULL')
            ->execute([':tid' => $timesheetId]);

        $ins = $pdo->prepare(
            'INSERT INTO validation_flags (timesheet_id, entry_id, flag_type, severity, message)
             VALUES (:tid, :eid, :type, :sev, :msg)'
        );
        foreach ($flags as $f) {
            $ins->execute([
                ':tid'  => $timesheetId,
                ':eid'  => $f['entry_id'],
                ':type' => $f['type'],
                ':sev'  => $f['severity'],
                ':msg'  => mb_substr($f['message'], 0, 255),
            ]);
        }
        $pdo->commit();
    } catch (Throwable $ex) {
        $pdo->rollBack();
        throw $ex;
    }

    return $flags;
}

/** Unresolved flags for a timesheet, worst first. */
function timesheet_flags(int $timesheetId): array
{
    $st = db()->prepare(
        "SELECT * FROM validation_flags
          WHERE timesheet_id = :tid AND resolved_at IS NULL
          ORDER BY FIELD(severity,'hard_error','warning','notice'), id"
    );
    $st->execute([':tid' => $timesheetId]);
    return $st->fetchAll();
}

/** A hard error blocks approval outright. */
function has_blocking_flags(int $timesheetId): bool
{
    $st = db()->prepare(
        "SELECT COUNT(*) FROM validation_flags
          WHERE timesheet_id = :tid AND resolved_at IS NULL AND severity = 'hard_error'"
    );
    $st->execute([':tid' => $timesheetId]);
    return (int) $st->fetchColumn() > 0;
}

/** Mark every open flag on a sheet resolved, with who and why. */
function resolve_flags(int $timesheetId, int $userId, string $note): void
{
    db()->prepare(
        'UPDATE validation_flags
            SET resolved_at = NOW(), resolved_by = :uid, resolution_note = :note
          WHERE timesheet_id = :tid AND resolved_at IS NULL'
    )->execute([':uid' => $userId, ':note' => mb_substr($note, 0, 2000), ':tid' => $timesheetId]);
}

function severity_pill(string $severity): string
{
    $map = [
        'hard_error' => ['Must fix', 'error'],
        'warning'    => ['Check',    'warn'],
        'notice'     => ['Note',     'muted'],
    ];
    [$label, $tone] = $map[$severity] ?? ['Note', 'muted'];
    return '<span class="pill pill--' . e($tone) . '">' . e($label) . '</span>';
}
