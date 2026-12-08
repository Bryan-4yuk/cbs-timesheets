<?php
/**
 * In-app notifications — CBS Timesheet Portal
 *
 * Worked out live from the data on every request, so there is no
 * notifications table to fill or clean up, and nothing can go stale:
 * once a request is handled it simply stops being listed.
 *
 * Each item has a stable key. The browser remembers which keys it has
 * already shown and pops a toast only for new ones (portal.js polls
 * notifications.php once a minute while the page is open).
 */

declare(strict_types=1);

if (!defined('CBS_PORTAL')) {
    http_response_code(404);
    exit;
}

/**
 * @return array{count:int, items:list<array{key:string,icon:string,title:string,meta:string,href:string,action:bool}>}
 *         count = items that need the signed-in user to do something.
 */
function portal_notifications(): array
{
    if (!is_logged_in()) {
        return ['count' => 0, 'items' => []];
    }
    $uid   = (int) user_id();
    $items = [];
    $add   = static function (string $key, string $icon, string $title, string $meta, string $href, bool $action) use (&$items): void {
        $items[] = compact('key', 'icon', 'title', 'meta', 'href', 'action');
    };
    $week = static fn(string $d): string => 'week of ' . (new DateTimeImmutable($d))->format('M j');

    /* --- Admin: account requests --------------------------------------- */
    if (is_admin()) {
        foreach (db()->query(
            "SELECT id, full_name, position, created_at FROM users
              WHERE account_status = 'pending' ORDER BY created_at DESC LIMIT 10"
        )->fetchAll() as $u) {
            $add('u' . $u['id'], 'ri-user-add-line', 'Account request: ' . $u['full_name'],
                ($u['position'] ? $u['position'] . ' · ' : '') . 'asked ' . fmt_datetime($u['created_at']),
                'people.php#requests', true);
        }
    }

    /* --- Reviewers: submitted weeks and reopen requests ----------------- */
    if (can_review()) {
        $scope = '';
        $params = [];
        if (!is_admin()) {
            $scope = ' AND (t.supervisor_id = :me1 OR EXISTS (
                           SELECT 1 FROM timesheet_entries te
                             JOIN project_supervisors ps ON ps.project_id = te.project_id
                            WHERE te.timesheet_id = t.id AND ps.supervisor_id = :me2))';
            $params = [':me1' => $uid, ':me2' => $uid];
        }
        $st = db()->prepare(
            "SELECT t.id, t.period_start_date, t.status, t.submitted_at, t.reopen_requested_at, t.reopen_reason,
                    u.full_name
               FROM timesheets t JOIN users u ON u.id = t.employee_id
              WHERE " . (is_admin() ? '1 = 1' : 't.employee_id <> ' . $uid) . "
                AND (t.status = 'submitted' OR t.reopen_requested_at IS NOT NULL) {$scope}
              ORDER BY COALESCE(t.reopen_requested_at, t.submitted_at) DESC LIMIT 15"
        );
        $st->execute($params);
        foreach ($st->fetchAll() as $t) {
            if ($t['reopen_requested_at']) {
                $add('r' . $t['id'] . '-' . strtotime((string) $t['reopen_requested_at']), 'ri-lock-unlock-line',
                    $t['full_name'] . ' asks to reopen a week',
                    ucfirst($week((string) $t['period_start_date'])) . ($t['reopen_reason'] ? ' · “' . $t['reopen_reason'] . '”' : ''),
                    'review.php?id=' . $t['id'], true);
            } else {
                $add('s' . $t['id'] . '-' . strtotime((string) $t['submitted_at']), 'ri-checkbox-circle-line',
                    'Timesheet to approve: ' . $t['full_name'], ucfirst($week((string) $t['period_start_date'])),
                    'review.php?id=' . $t['id'], true);
            }
        }
    }

    /* --- Admin: approved weeks with no invoice yet ---------------------- */
    if (is_admin()) {
        $n = (int) db()->query(
            "SELECT COUNT(*) FROM (
                SELECT 1 FROM timesheet_entries e
                  JOIN timesheets t ON t.id = e.timesheet_id
                  LEFT JOIN invoices i ON i.timesheet_id = e.timesheet_id AND i.project_id = e.project_id
                 WHERE i.id IS NULL AND t.status IN ('supervisor_approved','client_approved')
                 GROUP BY e.timesheet_id, e.project_id) x"
        )->fetchColumn();
        if ($n > 0) {
            $add('i' . $n, 'ri-file-list-3-line', $n . ' approved ' . ($n === 1 ? 'week' : 'weeks') . ' ready to invoice',
                'Make the invoice + timesheet PDF', 'invoices.php', true);
        }
    }

    /* --- Everyone: their own weeks -------------------------------------- */
    $st = db()->prepare(
        "SELECT id, period_start_date, status, supervisor_approval_at, reopen_requested_at, updated_at
           FROM timesheets
          WHERE employee_id = :me
            AND (status = 'rejected'
                 OR reopen_requested_at IS NOT NULL
                 OR (status IN ('supervisor_approved','client_approved') AND supervisor_approval_at > NOW() - INTERVAL 14 DAY))
          ORDER BY period_start_date DESC LIMIT 8"
    );
    $st->execute([':me' => $uid]);
    foreach ($st->fetchAll() as $t) {
        $href = 'timesheet.php?week=' . $t['period_start_date'];
        if ($t['reopen_requested_at']) {
            $add('w' . $t['id'] . 'q', 'ri-time-line', 'Reopen request sent', ucfirst($week((string) $t['period_start_date'])) . ' · waiting for the office', $href, false);
        } elseif ($t['status'] === 'rejected') {
            $add('w' . $t['id'] . 'x' . strtotime((string) $t['updated_at']), 'ri-arrow-go-back-line', 'Returned for edit',
                ucfirst($week((string) $t['period_start_date'])) . ' · correct it and submit again', $href, true);
        } else {
            $add('w' . $t['id'] . 'a', 'ri-check-double-line', 'Week approved', ucfirst($week((string) $t['period_start_date'])), $href, false);
        }
    }

    $count = count(array_filter($items, static fn($i) => $i['action']));
    return ['count' => $count, 'items' => $items];
}

/** The bell and its panel, server-rendered so it works before any script. */
function render_notification_bell(): void
{
    $n = portal_notifications();
    ?>
    <div class="bell" data-bell>
        <button class="bell__btn" type="button" aria-expanded="false" aria-controls="bell-panel"
                aria-label="Notifications<?= $n['count'] ? ', ' . $n['count'] . ' need you' : '' ?>">
            <i class="ri-notification-3-line" aria-hidden="true"></i>
            <span class="bell__badge" data-bell-count <?= $n['count'] ? '' : 'hidden' ?>><?= (int) $n['count'] ?></span>
        </button>
        <div class="bell__panel" id="bell-panel" hidden>
            <div class="bell__head"><b>Notifications</b><span class="u-muted u-small" data-bell-sub><?= $n['count'] ? $n['count'] . ' need you' : 'All clear' ?></span></div>
            <ul class="bell__list" data-bell-list>
                <?php foreach ($n['items'] as $i): ?>
                <li><a class="bell__item<?= $i['action'] ? ' is-action' : '' ?>" href="<?= e($i['href']) ?>" data-key="<?= e($i['key']) ?>">
                    <i class="<?= e($i['icon']) ?>" aria-hidden="true"></i>
                    <span><b><?= e($i['title']) ?></b><small><?= e($i['meta']) ?></small></span>
                </a></li>
                <?php endforeach; ?>
                <?php if (!$n['items']): ?>
                <li class="bell__empty"><i class="ri-check-double-line" aria-hidden="true"></i> Nothing new. You're up to date.</li>
                <?php endif; ?>
            </ul>
        </div>
    </div>
    <?php
}
