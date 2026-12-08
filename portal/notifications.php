<?php
/**
 * Notifications as JSON — polled by portal.js once a minute while a page
 * is open, so new account requests and timesheets appear without a reload.
 */

declare(strict_types=1);
define('CBS_PASSIVE_REQUEST', true);   // a poll is not user activity
require __DIR__ . '/includes/bootstrap.php';
require __DIR__ . '/includes/notify.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

if (!is_logged_in()) {
    http_response_code(401);
    echo json_encode(['count' => 0, 'items' => [], 'signed_out' => true]);
    exit;
}

echo json_encode(portal_notifications(), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
