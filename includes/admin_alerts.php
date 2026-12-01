<?php
// includes/admin_alerts.php - DB-Backed Per-User Alerts Enqueued via email_queue & In-App Notifications

require_once __DIR__ . '/email_queue.php';
require_once __DIR__ . '/in_app_notifications.php';

if (!function_exists('getAlertEventDefinitions')) {
    function getAlertEventDefinitions(): array {
        return [
            'time_off_requested' => [
                'label'       => 'Time Off Requested',
                'description' => 'Email me when an employee or user requests time off / PTO.',
                'default'     => true,
            ],
            'time_off_approved' => [
                'label'       => 'Time Off Approved by Another Manager / Admin',
                'description' => 'Email me when another manager or admin approves a time-off request.',
                'default'     => true,
            ],
            'time_off_added' => [
                'label'       => 'Time Off Added / Scheduled',
                'description' => 'Email me when time off is added or entered for an employee.',
                'default'     => false,
            ],
            'schedule_edited' => [
                'label'       => 'Schedule Edited by Another Admin / User',
                'description' => 'Email me when another admin or user modifies or removes shift schedule entries.',
                'default'     => true,
            ],
            'timesheet_deleted' => [
                'label'       => 'Timed Timesheet Entries Deleted',
                'description' => 'Email me when timed timesheet / attendance entries are deleted.',
                'default'     => true,
            ],
            'employee_deleted' => [
                'label'       => 'Employees Deleted',
                'description' => 'Email me when an employee record is deleted.',
                'default'     => true,
            ],
        ];
    }
}

if (!function_exists('getUserAlertPreferences')) {
    /**
     * Loads per-event email preferences for a specific user_id from user_alert_preferences.
     *
     * @return array<string, bool>
     */
    function getUserAlertPreferences(PDO $pdo, int $userId): array {
        $defs = getAlertEventDefinitions();
        $prefs = [];
        foreach ($defs as $key => $meta) {
            $prefs[$key] = (bool)$meta['default'];
        }

        if ($userId <= 0) {
            return $prefs;
        }

        try {
            $stmt = $pdo->prepare('
                SELECT event_key, email_enabled
                FROM user_alert_preferences
                WHERE user_id = :uid
            ');
            $stmt->execute(['uid' => $userId]);
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $key = (string)$row['event_key'];
                if (array_key_exists($key, $prefs)) {
                    $prefs[$key] = (bool)$row['email_enabled'];
                }
            }
        } catch (\Throwable $e) {
            error_log('getUserAlertPreferences error: ' . $e->getMessage());
        }

        return $prefs;
    }
}

if (!function_exists('saveUserAlertPreferences')) {
    /**
     * Upserts per-event email preferences strictly for $targetUserId.
     */
    function saveUserAlertPreferences(PDO $pdo, int $targetUserId, array $postedEvents): bool {
        if ($targetUserId <= 0) {
            return false;
        }

        $defs = getAlertEventDefinitions();

        try {
            $pdo->beginTransaction();

            $stmt = $pdo->prepare('
                INSERT INTO user_alert_preferences (user_id, event_key, email_enabled)
                VALUES (:uid, :ekey, :enabled)
                ON DUPLICATE KEY UPDATE email_enabled = VALUES(email_enabled)
            ');

            foreach ($defs as $key => $meta) {
                $enabled = !empty($postedEvents[$key]) ? 1 : 0;
                $stmt->execute([
                    'uid'     => $targetUserId,
                    'ekey'    => $key,
                    'enabled' => $enabled,
                ]);
            }

            $pdo->commit();
            return true;
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            error_log('saveUserAlertPreferences error: ' . $e->getMessage());
            return false;
        }
    }
}

if (!function_exists('triggerAdminAlert')) {
    /**
     * Logs the alert event, creates in-app notifications, and enqueues emails
     * for managers/admins who enabled that event.
     */
    function triggerAdminAlert(
        PDO $pdo,
        string $eventKey,
        string $summary,
        array $context = [],
        ?string $entityType = null,
        ?int $entityId = null
    ): void {
        $defs = getAlertEventDefinitions();
        if (!isset($defs[$eventKey])) {
            return;
        }

        $actorId   = isset($_SESSION['user_id']) ? (int)$_SESSION['user_id'] : 0;
        $actorName = trim((string)($_SESSION['username'] ?? 'System'));

        $recipients = [];
        try {
            $stmt = $pdo->prepare("
                SELECT DISTINCT
                    u.user_id,
                    TRIM(CONCAT(COALESCE(e.first_name, ''), ' ', COALESCE(e.last_name, ''))) AS full_name,
                    u.username,
                    COALESCE(NULLIF(TRIM(e.work_email), ''), NULLIF(TRIM(u.email), '')) AS alert_email,
                    uap.email_enabled AS saved_enabled
                FROM users u
                JOIN user_account_roles uar ON u.user_id = uar.user_id
                JOIN roles r ON uar.role_id = r.role_id
                LEFT JOIN employees e ON e.user_id = u.user_id
                LEFT JOIN user_alert_preferences uap
                    ON uap.user_id = u.user_id AND uap.event_key = :ekey
                WHERE u.is_active = 1
                  AND LOWER(r.role_name) IN ('admin', 'manager')
            ");
            $stmt->execute(['ekey' => $eventKey]);

            $defaultEnabled = (bool)$defs[$eventKey]['default'];
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $uid   = (int)$row['user_id'];
                $email = trim((string)($row['alert_email'] ?? ''));
                if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
                    continue;
                }

                $isEnabled = $row['saved_enabled'] !== null
                    ? ((int)$row['saved_enabled'] === 1)
                    : $defaultEnabled;

                if ($isEnabled) {
                    $displayName = trim((string)($row['full_name'] ?? ''));
                    if ($displayName === '') {
                        $displayName = (string)($row['username'] ?? '');
                    }
                    $recipients[$uid] = [
                        'email' => $email,
                        'name'  => $displayName !== '' ? $displayName : null,
                    ];
                }
            }
        } catch (\Throwable $e) {
            error_log('triggerAdminAlert recipient lookup error: ' . $e->getMessage());
        }

        $inAppCreated = createInAppAlertNotifications($pdo, $eventKey, $summary, $entityType, $entityId);

        $enqueuedCount = 0;
        if (!empty($recipients)) {
            $subject = '[Alert] ' . $summary;
            $lines = [
                "Event: {$defs[$eventKey]['label']} ({$eventKey})",
                "Summary: {$summary}",
                "Performed By: {$actorName}" . ($actorId > 0 ? " (User #{$actorId})" : ''),
                "Time: " . date('Y-m-d H:i:s T'),
            ];
            foreach ($context as $k => $v) {
                if (is_scalar($v) || $v === null) {
                    $lines[] = ucfirst(str_replace('_', ' ', (string)$k)) . ': ' . ($v === null ? 'none' : (string)$v);
                }
            }
            $bodyText = implode("\n", $lines) . "\n";

            foreach ($recipients as $rcpt) {
                $qid = enqueueEmail($pdo, $rcpt['email'], $subject, $bodyText, $rcpt['name']);
                if ($qid !== false) {
                    $enqueuedCount++;
                }
            }
        }

        if (function_exists('logAudit')) {
            logAudit(
                $pdo,
                'admin_alert.' . $eventKey,
                $entityType ?? 'system_alert',
                $entityId,
                $summary,
                null,
                array_merge($context, [
                    'triggered_by'     => $actorName,
                    'matched_users'    => count($recipients),
                    'in_app_created'   => $inAppCreated,
                    'emails_enqueued'  => $enqueuedCount,
                ])
            );
        }
    }
}
