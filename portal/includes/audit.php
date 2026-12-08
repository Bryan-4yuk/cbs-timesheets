<?php
/**
 * Audit trail — Casey Brown Services Timesheet Portal
 *
 * Every state change that could ever be disputed on a payroll question
 * gets a row here. The table is append-only by convention: nothing in
 * the application updates or deletes from it.
 */

declare(strict_types=1);

if (!defined('CBS_PORTAL')) {
    http_response_code(404);
    exit;
}

/**
 * Record an auditable event.
 *
 * Deliberately never throws. An audit write failing must not take down
 * the operation the user was performing — but it must leave a trace, so
 * the failure goes to the PHP error log instead.
 *
 * @param string     $action  Dotted verb: 'timesheet.submit', 'auth.login'
 * @param int|null   $userId  Actor. Null for anonymous or system events.
 * @param array      $context Extra detail. Never put a secret in here.
 */
function audit_log(string $action, ?int $userId = null, array $context = []): void
{
    try {
        // Strip anything that should never be persisted, in case a caller
        // passes a whole $_POST array by mistake.
        foreach (['password', 'password_confirm', 'new_password', '_csrf', 'token'] as $k) {
            unset($context[$k]);
        }

        // entity_affected and entity_id are NOT NULL in the schema, so an
        // event about nothing in particular is recorded against 'system'/0
        // rather than being silently dropped by a constraint failure.
        $entity = (string) ($context['entity_type'] ?? 'system');
        $eid    = (int) ($context['entity_id'] ?? 0);
        unset($context['entity_type'], $context['entity_id']);

        $st = db()->prepare(
            'INSERT INTO audit_logs
                (user_id, actor_label, action_type, entity_affected, entity_id,
                 description, ip_address, user_agent, created_at)
             VALUES (:uid, :actor, :action, :etype, :eid, :desc, :ip, :ua, NOW())'
        );
        $st->execute([
            ':uid'    => $userId ?? (function_exists('current_user') ? (current_user()['id'] ?? null) : null),
            ':actor'  => $context['actor_label'] ?? null,
            ':action' => substr($action, 0, 50),
            ':etype'  => substr($entity, 0, 50),
            ':eid'    => $eid,
            ':desc'   => $context ? (json_encode($context, JSON_UNESCAPED_UNICODE) ?: '{}') : '{}',
            ':ip'     => client_ip(),
            ':ua'     => user_agent(),
        ]);
    } catch (Throwable $ex) {
        error_log('[CBS audit] ' . $action . ' failed: ' . $ex->getMessage());
    }
}
