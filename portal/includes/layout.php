<?php
/**
 * Portal layout — CBS Timesheet Portal
 *
 * Usage:
 *     $title = 'Dashboard';
 *     layout_start($title);
 *     ... page content ...
 *     layout_end();
 */

declare(strict_types=1);

if (!defined('CBS_PORTAL')) {
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/notify.php';

/**
 * Bottom tab bar items for the signed-in role.
 * Capped at five: a sixth pushes each target under the 48px floor on a
 * 360px-wide phone, which is the device this is actually used on.
 */
function portal_tabs(): array
{
    $role = user_role();

    if ($role === ROLE_ADMIN) {
        return [
            // Approvals live inside People: staff, account requests and
            // timesheets to approve are managed in one place.
            ['dashboard.php', 'ri-home-5-line',       'Home'],
            ['people.php',    'ri-team-line',         'People'],
            ['invoices.php',  'ri-file-list-3-line',  'Invoices'],
            ['projects.php',  'ri-building-2-line',   'Clients'],
            ['reports.php',   'ri-bar-chart-box-line','Reports'],
        ];
    }
    if ($role === ROLE_SUPERVISOR) {
        return [
            ['dashboard.php', 'ri-home-5-line',       'Home'],
            ['approvals.php', 'ri-check-double-line', 'Approvals'],
            ['timesheet.php', 'ri-time-line',        'My hours'],
            ['reports.php',   'ri-bar-chart-box-line','Reports'],
            ['account.php',   'ri-user-3-line',      'Account'],
        ];
    }
    return [
        ['dashboard.php', 'ri-home-5-line',      'Home'],
        ['timesheet.php', 'ri-time-line',        'This week'],
        ['history.php',   'ri-history-line',     'History'],
        ['account.php',   'ri-user-3-line',      'Account'],
    ];
}

function layout_start(string $title, array $opts = []): void
{
    $user     = current_user();
    $pendingN = (int) ($opts['pending'] ?? 0);

    // Admins: account requests + submitted timesheets, shown on People.
    $signupsN = 0;
    if (user_role() === ROLE_ADMIN) {
        $signupsN = (int) db()->query(
            "SELECT (SELECT COUNT(*) FROM users WHERE account_status = 'pending')
                  + (SELECT COUNT(*) FROM timesheets WHERE status = 'submitted')"
        )->fetchColumn();
    }
    ?>
<!DOCTYPE html>
<html lang="en-CA">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
<title><?= e($title) ?> &mdash; <?= e(APP_NAME) ?></title>

<meta name="robots" content="noindex, nofollow">
<meta name="theme-color" content="#F6F5F1">
<meta name="color-scheme" content="light">

<!-- PWA -->
<link rel="manifest" href="manifest.webmanifest">
<link rel="icon" type="image/x-icon" href="/assets/brand/favicon.ico">
<link rel="apple-touch-icon" href="/assets/brand/apple-touch-icon.png">
<meta name="apple-mobile-web-app-capable" content="yes">
<meta name="apple-mobile-web-app-status-bar-style" content="default">
<meta name="apple-mobile-web-app-title" content="CBS Time">
<meta name="mobile-web-app-capable" content="yes">

<link rel="preconnect" href="https://fonts.googleapis.com">
<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
<link href="https://fonts.googleapis.com/css2?family=Archivo:wdth,wght@100..125,400..800&display=swap" rel="stylesheet">
<link href="https://cdnjs.cloudflare.com/ajax/libs/remixicon/4.6.0/remixicon.min.css" rel="stylesheet">
<link rel="stylesheet" href="assets/portal.css?v=<?= (int) @filemtime(__DIR__ . '/../assets/portal.css') ?>">
</head>
<body>

<div class="offline-bar" id="offline-bar" role="status">
    <i class="ri-cloud-off-line" aria-hidden="true"></i>
    You are offline &mdash; changes will not save until you reconnect.
</div>

<div class="app<?= empty($opts['no_stage']) ? ' has-stage' : '' ?>">

    <header class="app-bar">
        <img class="app-bar__mark" src="/assets/brand/icon-96.png" alt="" width="96" height="96">
        <span class="app-bar__title">
            <?= e($title) ?>
            <small><?= e($user['full_name'] ?? '') ?> &middot; <?= e(ucfirst((string) user_role())) ?></small>
        </span>
        <?php render_notification_bell(); ?>
        <a class="avatar" href="account.php" aria-label="Your account">
            <?= e(initials($user['full_name'] ?? '?')) ?>
        </a>
    </header>

    <nav class="tabbar" aria-label="Portal sections">
        <a class="tabbar__brand" href="dashboard.php" aria-label="CBS Timesheets home">
            <img src="/assets/brand/icon-96.png" alt="" width="96" height="96">
        </a>
        <?php foreach (portal_tabs() as [$href, $icon, $label]): ?>
        <?php $cur = nav_active($href)
                  || ($href === 'people.php' && user_role() === ROLE_ADMIN && (nav_active('review.php') || nav_active('approvals.php')))
                  || ($href === 'reports.php' && nav_active('earnings.php')); ?>
        <a class="tabbar__item<?= $cur ? ' is-current' : '' ?>" href="<?= e($href) ?>"
           <?= $cur ? 'aria-current="page"' : '' ?>>
            <i class="<?= e($icon) ?>" aria-hidden="true"></i>
            <span><?= e($label) ?></span>
            <?php $badge = $href === 'approvals.php' ? $pendingN : ($href === 'people.php' ? $signupsN : 0); ?>
            <?php if ($badge > 0): ?>
                <span class="tabbar__badge" aria-label="<?= (int) $badge ?> waiting"><?= (int) $badge ?></span>
            <?php endif; ?>
        </a>
        <?php endforeach; ?>
    </nav>

    <main class="app-main" id="main">
        <?= flash_render() ?>
<?php
}

function layout_end(): void
{
    ?>
    </main>

    <footer class="app-foot">
        <i class="ri-drop-fill" aria-hidden="true"></i>
        <b><?= e(APP_LEGAL_NAME) ?></b>
        <span>Safety is our main goal</span>
        <span>&copy; <?= date('Y') ?></span>
    </footer>

    <aside class="brand-stage" aria-hidden="true">
        <img src="/assets/brand/mark-3d.png" alt="" width="900" height="507">
        <b>CBS TIMESHEETS</b>
        <small>HSE &middot; Oil and Gas &middot; Edmonton, Alberta</small>
    </aside>
</div>

<!-- Install prompt. Chrome supplies the event; iOS gets instructions. -->
<div class="install-banner" id="install-banner" role="dialog" aria-label="Install this app">
    <img src="/assets/brand/icon-96.png" alt="" width="96" height="96">
    <div class="install-banner__body" data-install-text>
        <b>Install CBS Timesheets</b>
        Add it to your home screen &mdash; opens full screen, no browser bar.
    </div>
    <button class="btn btn--primary btn--sm" type="button" data-install-action>Install</button>
    <button class="toast__close" type="button" data-install-dismiss aria-label="Not now">&times;</button>
</div>

<div class="toast-stack" id="toast-stack" role="region" aria-live="polite" aria-label="Notifications"></div>

<script src="assets/portal.js?v=<?= (int) @filemtime(__DIR__ . '/../assets/portal.js') ?>" defer></script>
</body>
</html>
<?php
}
