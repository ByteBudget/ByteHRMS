<?php
// includes/announcements.php - Company Announcements Banner & History Helpers

if (!function_exists('canManageAnnouncements')) {
    function canManageAnnouncements(): bool {
        return hasRole('admin') || hasRole('manager') || hasRole('hr_specialist');
    }
}

if (!function_exists('getActiveBannerAnnouncements')) {
    /**
     * Returns active announcements within their display window, ordered pinned-first.
     *
     * @return array<int, array<string, mixed>>
     */
    function getActiveBannerAnnouncements(PDO $pdo, int $limit = 3): array {
        $limit = max(1, min(10, $limit));
        try {
            $stmt = $pdo->prepare('
                SELECT
                    a.announcement_id,
                    a.title,
                    a.body,
                    a.severity,
                    a.is_pinned,
                    a.starts_at,
                    a.expires_at,
                    a.created_at,
                    COALESCE(NULLIF(TRIM(CONCAT(COALESCE(e.first_name, ""), " ", COALESCE(e.last_name, ""))), ""), u.username, "System") AS author_name
                FROM announcements a
                LEFT JOIN users u ON a.created_by = u.user_id
                LEFT JOIN employees e ON e.user_id = u.user_id
                WHERE a.is_active = 1
                  AND a.starts_at <= NOW()
                  AND (a.expires_at IS NULL OR a.expires_at >= NOW())
                ORDER BY a.is_pinned DESC, a.announcement_id DESC
                LIMIT :lim
            ');
            $stmt->bindValue(':lim', $limit, PDO::PARAM_INT);
            $stmt->execute();
            return $stmt->fetchAll(PDO::FETCH_ASSOC);
        } catch (\Throwable $e) {
            error_log('getActiveBannerAnnouncements error: ' . $e->getMessage());
            return [];
        }
    }
}

if (!function_exists('getAnnouncementsHistory')) {
    /**
     * Returns announcement history (active + expired/inactive) for the history page.
     *
     * @return array<int, array<string, mixed>>
     */
    function getAnnouncementsHistory(PDO $pdo, bool $includeInactive = false, int $limit = 100): array {
        $limit = max(1, min(500, $limit));
        $where = $includeInactive
            ? '1=1'
            : 'a.is_active = 1 AND a.starts_at <= NOW()';

        try {
            $stmt = $pdo->prepare("
                SELECT
                    a.announcement_id,
                    a.title,
                    a.body,
                    a.severity,
                    a.is_pinned,
                    a.is_active,
                    a.starts_at,
                    a.expires_at,
                    a.created_at,
                    COALESCE(NULLIF(TRIM(CONCAT(COALESCE(e.first_name, ''), ' ', COALESCE(e.last_name, ''))), ''), u.username, 'System') AS author_name
                FROM announcements a
                LEFT JOIN users u ON a.created_by = u.user_id
                LEFT JOIN employees e ON e.user_id = u.user_id
                WHERE {$where}
                ORDER BY a.is_pinned DESC, a.announcement_id DESC
                LIMIT :lim
            ");
            $stmt->bindValue(':lim', $limit, PDO::PARAM_INT);
            $stmt->execute();
            return $stmt->fetchAll(PDO::FETCH_ASSOC);
        } catch (\Throwable $e) {
            error_log('getAnnouncementsHistory error: ' . $e->getMessage());
            return [];
        }
    }
}

if (!function_exists('createAnnouncement')) {
    function createAnnouncement(
        PDO $pdo,
        string $title,
        string $body,
        string $severity = 'info',
        bool $isPinned = false,
        ?string $expiresAt = null,
        ?int $createdBy = null
    ): int|false {
        $title = trim($title);
        $body  = trim($body);
        if ($title === '' || $body === '') {
            return false;
        }

        $allowedSeverity = ['info', 'warning', 'urgent'];
        if (!in_array($severity, $allowedSeverity, true)) {
            $severity = 'info';
        }

        $cleanExpiry = null;
        if ($expiresAt !== null && trim($expiresAt) !== '') {
            $ts = strtotime($expiresAt);
            if ($ts !== false) {
                $cleanExpiry = date('Y-m-d H:i:s', $ts);
            }
        }

        try {
            $stmt = $pdo->prepare('
                INSERT INTO announcements (
                    title, body, severity, is_pinned, is_active, starts_at, expires_at, created_by
                ) VALUES (
                    :title, :body, :severity, :pinned, 1, NOW(), :expires_at, :created_by
                )
            ');
            $stmt->execute([
                'title'      => substr($title, 0, 180),
                'body'       => $body,
                'severity'   => $severity,
                'pinned'     => $isPinned ? 1 : 0,
                'expires_at' => $cleanExpiry,
                'created_by' => ($createdBy !== null && $createdBy > 0) ? $createdBy : null,
            ]);

            $newId = (int)$pdo->lastInsertId();
            if ($newId > 0 && function_exists('logAudit')) {
                logAudit(
                    $pdo,
                    'announcement.created',
                    'announcement',
                    $newId,
                    'Published announcement: ' . substr($title, 0, 140),
                    null,
                    [
                        'severity'   => $severity,
                        'is_pinned'  => $isPinned ? 1 : 0,
                        'expires_at' => $cleanExpiry,
                    ]
                );
            }
            return $newId;
        } catch (\Throwable $e) {
            error_log('createAnnouncement error: ' . $e->getMessage());
            return false;
        }
    }
}
