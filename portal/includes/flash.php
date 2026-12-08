<?php
/**
 * Flash messages — CBS Timesheet Portal
 *
 * Queued server-side, rendered client-side as toasts by portal.js.
 * Kept separate from the toast markup so a message can survive the
 * redirect that follows a POST (post/redirect/get).
 */

declare(strict_types=1);

if (!defined('CBS_PORTAL')) {
    http_response_code(404);
    exit;
}

/**
 * @param string $type  'ok' | 'error' | 'info'
 */
function flash(string $type, string $message, string $title = ''): void
{
    if (session_status() !== PHP_SESSION_ACTIVE) {
        return;
    }
    $_SESSION['flash'][] = [
        'type'    => in_array($type, ['ok', 'error', 'info'], true) ? $type : 'info',
        'title'   => $title,
        'message' => $message,
    ];
}

/** Read and clear. Called once, by the layout. */
function flash_take(): array
{
    $out = $_SESSION['flash'] ?? [];
    unset($_SESSION['flash']);
    return is_array($out) ? $out : [];
}

/**
 * Render the queue as data nodes. portal.js converts them to toasts and
 * removes them, so with JavaScript off they still read as visible text
 * rather than vanishing silently.
 */
function flash_render(): string
{
    $html = '';
    foreach (flash_take() as $f) {
        $html .= '<div class="alert alert--' . e($f['type']) . '" data-toast="' . e($f['type']) . '"'
               . ($f['title'] !== '' ? ' data-title="' . e($f['title']) . '"' : '')
               . ' role="status">' . e($f['message']) . '</div>';
    }
    return $html;
}
