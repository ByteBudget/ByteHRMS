<?php
// includes/in_app_notifications.php - Database-Backed In-App Notifications for Admins & Managers

require_once __DIR__ . '/admin_alerts.php';

if (!function_exists('createInAppAlertNotifications')) {
    /**
     * Inserts in-app notifications for active admins/managers who have $eventKey enabled.
     *
     * @return int Number of notifications inserted
     */
    function createInAppAlertNotifications(
        PDO $pdo,
        string $eventKey,
        string $summary,
        ?string $entityType = null,
        $entityId = null
    ): int {
        $defs = getAlertEventDefinitions();
        if (!isset($defs[$eventKey])) {
            return 0;
        }

        $inserted = 0;

        try {
            $stmt = $pdo->prepare("
                SELECT DISTINCT
                    u.user_id,
                    uap.email_enabled AS saved_enabled
                FROM users u
                JOIN user_account_roles uar ON u.user_id = uar.user_id
                JOIN roles r ON uar.role_id = r.role_id
                LEFT JOIN user_alert_preferences uap
                    ON uap.user_id = u.user_id AND uap.event_key = :ekey
                WHERE u.is_active = 1
                  AND LOWER(r.role_name) IN ('admin', 'manager')
            ");
            $stmt->execute(['ekey' => $eventKey]);

            $defaultEnabled = (bool)$defs[$eventKey]['default'];
            $title          = substr((string)$defs[$eventKey]['label'], 0, 150);
            $message        = substr(trim($summary) !== '' ? trim($summary) : $defs[$eventKey]['label'], 0, 255);
            $entityIdStr    = ($entityId !== null && $entityId !== '') ? substr((string)$entityId, 0, 64) : null;

            $insStmt = $pdo->prepare('
                INSERT INTO user_notifications (
                    user_id, event_key, title, message, entity_type, entity_id, is_read
                ) VALUES (
                    :uid, :ekey, :title, :msg, :etype, :eid, 0
                )
            ');

            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $uid = (int)$row['user_id'];
                if ($uid <= 0) {
                    continue;
                }

                $isEnabled = $row['saved_enabled'] !== null
                    ? ((int)$row['saved_enabled'] === 1)
                    : $defaultEnabled;

                if (!$isEnabled) {
                    continue;
                }

                $insStmt->execute([
                    'uid'   => $uid,
                    'ekey'  => $eventKey,
                    'title' => $title,
                    'msg'   => $message,
                    'etype' => $entityType !== null && $entityType !== '' ? substr($entityType, 0, 60) : null,
                    'eid'   => $entityIdStr,
                ]);
                $inserted++;
            }
        } catch (\Throwable $e) {
            error_log('createInAppAlertNotifications error: ' . $e->getMessage());
        }

        return $inserted;
    }
}

if (!function_exists('getUnreadNotificationCount')) {
    function getUnreadNotificationCount(PDO $pdo, int $userId): int {
        if ($userId <= 0) {
            return 0;
        }
        try {
            $stmt = $pdo->prepare('
                SELECT COUNT(*)
                FROM user_notifications
                WHERE user_id = :uid AND is_read = 0
            ');
            $stmt->execute(['uid' => $userId]);
            return (int)$stmt->fetchColumn();
        } catch (\Throwable $e) {
            error_log('getUnreadNotificationCount error: ' . $e->getMessage());
            return 0;
        }
    }
}

if (!function_exists('getRecentNotifications')) {
    /**
     * @return array<int, array<string, mixed>>
     */
    function getRecentNotifications(PDO $pdo, int $userId, int $limit = 30): array {
        if ($userId <= 0) {
            return [];
        }
        $limit = max(1, min(100, $limit));
        try {
            $stmt = $pdo->prepare('
                SELECT notification_id, event_key, title, message, entity_type, entity_id, is_read, read_at, created_at
                FROM user_notifications
                WHERE user_id = :uid
                ORDER BY is_read ASC, notification_id DESC
                LIMIT :lim
            ');
            $stmt->bindValue(':uid', $userId, PDO::PARAM_INT);
            $stmt->bindValue(':lim', $limit, PDO::PARAM_INT);
            $stmt->execute();
            return $stmt->fetchAll(PDO::FETCH_ASSOC);
        } catch (\Throwable $e) {
            error_log('getRecentNotifications error: ' . $e->getMessage());
            return [];
        }
    }
}

if (!function_exists('markNotificationRead')) {
    function markNotificationRead(PDO $pdo, int $userId, int $notificationId): bool {
        if ($userId <= 0 || $notificationId <= 0) {
            return false;
        }
        try {
            $stmt = $pdo->prepare('
                UPDATE user_notifications
                SET is_read = 1, read_at = COALESCE(read_at, NOW())
                WHERE notification_id = :nid AND user_id = :uid
            ');
            $stmt->execute([
                'nid' => $notificationId,
                'uid' => $userId,
            ]);
            return true;
        } catch (\Throwable $e) {
            error_log('markNotificationRead error: ' . $e->getMessage());
            return false;
        }
    }
}

if (!function_exists('markAllNotificationsRead')) {
    function markAllNotificationsRead(PDO $pdo, int $userId): bool {
        if ($userId <= 0) {
            return false;
        }
        try {
            $stmt = $pdo->prepare('
                UPDATE user_notifications
                SET is_read = 1, read_at = COALESCE(read_at, NOW())
                WHERE user_id = :uid AND is_read = 0
            ');
            $stmt->execute(['uid' => $userId]);
            return true;
        } catch (\Throwable $e) {
            error_log('markAllNotificationsRead error: ' . $e->getMessage());
            return false;
        }
    }
}
