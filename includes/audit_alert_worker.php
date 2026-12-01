<?php
// includes/audit_alert_worker.php - Scans new audit_logs entries and creates in-app + email alerts

require_once __DIR__ . '/admin_alerts.php';
require_once __DIR__ . '/email_queue.php';
require_once __DIR__ . '/in_app_notifications.php';

/**
 * Maps audit_logs.action_type values to getAlertEventDefinitions() keys.
 *
 * @return array<string, string>
 */
function getAuditActionToAlertEventMap(): array {
    return [
        'leave.requested'                 => 'time_off_requested',
        'leave.approved'                  => 'time_off_approved',
        'leave.manual_added'              => 'time_off_added',
        'schedule.shift_deleted'          => 'schedule_edited',
        'schedule.range_created'          => 'schedule_edited',
        'schedule.updated'                => 'schedule_edited',
        'attendance.log_deleted'          => 'timesheet_deleted',
        'attendance.employee_logs_purged' => 'timesheet_deleted',
        'employee.deleted'                => 'employee_deleted',
    ];
}

/**
 * Reads new audit_logs rows since the last processed audit_id and creates in-app + queued email alerts.
 *
 * @param PDO $pdo
 * @param int $batchLimit Max audit rows scanned per run
 * @return array{scanned: int, matched: int, in_app: int, enqueued: int, last_audit_id: int}
 */
function processAuditAlertNotifications(PDO $pdo, int $batchLimit = 200): array {
    $stateFile = __DIR__ . '/../config/audit_alert_state.json';
    $actionMap = getAuditActionToAlertEventMap();
    $eventDefs = getAlertEventDefinitions();

    $result = [
        'scanned'       => 0,
        'matched'       => 0,
        'in_app'        => 0,
        'enqueued'      => 0,
        'last_audit_id' => 0,
    ];

    $state = [];
    if (is_file($stateFile)) {
        $decoded = json_decode((string)@file_get_contents($stateFile), true);
        if (is_array($decoded)) {
            $state = $decoded;
        }
    }

    // On initial run without a state file, start from current MAX(audit_id) to avoid replaying history
    if (!array_key_exists('last_audit_id', $state)) {
        $maxId = (int)$pdo->query('SELECT COALESCE(MAX(audit_id), 0) FROM audit_logs')->fetchColumn();
        $state['last_audit_id'] = $maxId;
        @file_put_contents($stateFile, json_encode($state, JSON_PRETTY_PRINT));
        @chmod($stateFile, 0640);
        $result['last_audit_id'] = $maxId;
        return $result;
    }

    $lastAuditId = (int)$state['last_audit_id'];
    $result['last_audit_id'] = $lastAuditId;

    $stmt = $pdo->prepare('
        SELECT audit_id, user_id, actor_username, action_type, entity_type, entity_id, description, old_values, new_values, created_at
        FROM audit_logs
        WHERE audit_id > :last_id
        ORDER BY audit_id ASC
        LIMIT :lim
    ');
    $stmt->bindValue(':last_id', $lastAuditId, PDO::PARAM_INT);
    $stmt->bindValue(':lim', max(1, min(1000, $batchLimit)), PDO::PARAM_INT);
    $stmt->execute();
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

    if (empty($rows)) {
        return $result;
    }

    // Load active admin/manager recipients once per batch
    $staffStmt = $pdo->query("
        SELECT DISTINCT
            u.user_id,
            TRIM(CONCAT(COALESCE(e.first_name, ''), ' ', COALESCE(e.last_name, ''))) AS full_name,
            u.username,
            COALESCE(NULLIF(TRIM(e.work_email), ''), NULLIF(TRIM(u.email), '')) AS alert_email
        FROM users u
        JOIN user_account_roles uar ON u.user_id = uar.user_id
        JOIN roles r ON uar.role_id = r.role_id
        LEFT JOIN employees e ON e.user_id = u.user_id
        WHERE u.is_active = 1
          AND LOWER(r.role_name) IN ('admin', 'manager')
    ");
    $staffRows = $staffStmt->fetchAll(PDO::FETCH_ASSOC);

    // Cache per-user preferences across the batch
    $prefsByUser = [];
    foreach ($staffRows as $sr) {
        $uid = (int)$sr['user_id'];
        $prefsByUser[$uid] = getUserAlertPreferences($pdo, $uid);
    }

    foreach ($rows as $row) {
        $auditId    = (int)$row['audit_id'];
        $actionType = (string)$row['action_type'];
        $result['scanned']++;
        $lastAuditId = $auditId;

        if (strpos($actionType, 'admin_alert.') === 0 || !isset($actionMap[$actionType])) {
            continue;
        }

        $eventKey = $actionMap[$actionType];
        if (!isset($eventDefs[$eventKey])) {
            continue;
        }

        $result['matched']++;
        $defaultEnabled = (bool)$eventDefs[$eventKey]['default'];
        $actorName      = trim((string)($row['actor_username'] ?? 'System'));
        $actorId        = (int)($row['user_id'] ?? 0);
        $summary        = (string)$row['description'];
        $subject        = '[Alert] ' . ($summary !== '' ? $summary : $eventDefs[$eventKey]['label']);

        $result['in_app'] += createInAppAlertNotifications(
            $pdo,
            $eventKey,
            $summary,
            $row['entity_type'] ?? null,
            $row['entity_id'] ?? null
        );

        $bodyLines = [
            "Event: {$eventDefs[$eventKey]['label']} ({$eventKey})",
            "Audit Action: {$actionType} (Audit #{$auditId})",
            "Summary: {$summary}",
            "Performed By: {$actorName}" . ($actorId > 0 ? " (User #{$actorId})" : ''),
            "Logged At: {$row['created_at']}",
        ];
        if (!empty($row['entity_type'])) {
            $bodyLines[] = "Target: {$row['entity_type']}" . (!empty($row['entity_id']) ? " #{$row['entity_id']}" : '');
        }
        $bodyText = implode("\n", $bodyLines) . "\n";

        foreach ($staffRows as $sr) {
            $uid   = (int)$sr['user_id'];
            $email = trim((string)($sr['alert_email'] ?? ''));
            if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
                continue;
            }

            $userPrefs = $prefsByUser[$uid] ?? [];
            $isEnabled = array_key_exists($eventKey, $userPrefs)
                ? (bool)$userPrefs[$eventKey]
                : $defaultEnabled;

            if (!$isEnabled) {
                continue;
            }

            $displayName = trim((string)($sr['full_name'] ?? ''));
            if ($displayName === '') {
                $displayName = (string)($sr['username'] ?? '');
            }

            if (enqueueEmail($pdo, $email, $subject, $bodyText, $displayName !== '' ? $displayName : null) !== false) {
                $result['enqueued']++;
            }
        }
    }

    $state['last_audit_id'] = $lastAuditId;
    $state['updated_at']    = date('c');
    @file_put_contents($stateFile, json_encode($state, JSON_PRETTY_PRINT));
    @chmod($stateFile, 0640);
    $result['last_audit_id'] = $lastAuditId;

    return $result;
}
