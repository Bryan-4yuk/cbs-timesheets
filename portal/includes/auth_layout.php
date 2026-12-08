<?php
/**
 * Layout for the signed-out screens (sign in, create account, password
 * reset). Desktop: the 3D logo on the left, the form card on the right.
 * Phone: the form card only.
 */

declare(strict_types=1);

if (!defined('CBS_PORTAL')) {
    http_response_code(404);
    exit;
}

function auth_start(string $title): void
{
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

<link rel="manifest" href="manifest.webmanifest">
<link rel="icon" type="image/x-icon" href="/assets/brand/favicon.ico">
<link rel="apple-touch-icon" href="/assets/brand/apple-touch-icon.png">
<meta name="apple-mobile-web-app-capable" content="yes">
<meta name="apple-mobile-web-app-title" content="CBS Time">

<link rel="preconnect" href="https://fonts.googleapis.com">
<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
<link href="https://fonts.googleapis.com/css2?family=Archivo:wdth,wght@100..125,400..800&display=swap" rel="stylesheet">
<link href="https://cdnjs.cloudflare.com/ajax/libs/remixicon/4.6.0/remixicon.min.css" rel="stylesheet">
<link rel="stylesheet" href="assets/portal.css?v=<?= (int) @filemtime(__DIR__ . '/../assets/portal.css') ?>">
</head>
<body class="auth-body">

<div class="auth-split">
    <div class="auth-art" aria-hidden="true">
        <img src="/assets/brand/mark-3d.png" alt="" width="900" height="507">
        <p>Hours in. Invoices out.</p>
        <small>Casey Brown Service Inc. &middot; HSE &middot; Oil and Gas</small>
    </div>

<main class="auth-card">
    <div class="auth-brand">
        <img src="/assets/brand/icon-96.png" alt="" width="96" height="96">
        <span>
            <b>CBS Timesheets</b>
            <span>Casey Brown Service Inc.</span>
        </span>
    </div>
<?php
}

function auth_end(): void
{
    ?>
</main>
</div>

<div class="toast-stack" id="toast-stack" role="region" aria-live="polite" aria-label="Notifications"></div>
<script src="assets/portal.js?v=<?= (int) @filemtime(__DIR__ . '/../assets/portal.js') ?>" defer></script>
</body>
</html>
<?php
}
