<?php
// public/notifications.php - Admin & Manager In-App Notification Center
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/in_app_notifications.php';

requireLogin();

if (!hasRole('admin') && !hasRole('manager')) {
    http_response_code(403);
    $pageTitle = 'Access Denied';
    require_once __DIR__ . '/../includes/header.php';
    echo '<div class="alert-box alert-box--error"><strong>Access Denied:</strong> Manager or Admin privileges required.</div>';
    require_once __DIR__ . '/../includes/footer.php';
    exit;
}

$currentUserId = (int)($_SESSION['user_id'] ?? 0);
$error   = '';
$success = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verifyCsrf();
    $action = $_POST['action'] ?? '';

    if ($action === 'mark_read') {
        $nid = filter_input(INPUT_POST, 'notification_id', FILTER_VALIDATE_INT) ?: 0;
        if (markNotificationRead($pdo, $currentUserId, $nid)) {
            $success = 'Notification marked as read.';
        } else {
            $error = 'Unable to update notification status.';
        }
    } elseif ($action === 'mark_all_read') {
        if (markAllNotificationsRead($pdo, $currentUserId)) {
            $success = 'All notifications marked as read.';
        } else {
            $error = 'Unable to mark all notifications as read.';
        }
    }
}

$notifications = getRecentNotifications($pdo, $currentUserId, 50);
$unreadCount   = getUnreadNotificationCount($pdo, $currentUserId);

$pageTitle = 'Notifications';
require_once __DIR__ . '/../includes/header.php';
?>

<div class="notifications-page">
    <div class="page-header">
        <div>
            <h2>Notifications</h2>
            <p class="page-subtitle">
                Unread alerts: <strong><?= (int)$unreadCount ?></strong> &bull;
                <a href="alert_settings.php" class="notifications-prefs-link">Manage Alert Preferences</a>
            </p>
        </div>

        <?php if ($unreadCount > 0): ?>
            <div class="page-header-actions">
                <form method="POST" action="notifications.php" class="inline-form">
                    <?= csrfField() ?>
                    <input type="hidden" name="action" value="mark_all_read">
                    <button type="submit" class="btn btn--sm">Mark All Read</button>
                </form>
            </div>
        <?php endif; ?>
    </div>

    <?php if ($error): ?>
        <div class="alert-box alert-box--error"><?= htmlspecialchars($error) ?></div>
    <?php endif; ?>
    <?php if ($success): ?>
        <div class="alert-box alert-box--success"><?= htmlspecialchars($success) ?></div>
    <?php endif; ?>

    <div class="card">
        <?php if (empty($notifications)): ?>
            <p class="empty-state">No notifications yet.</p>
        <?php else: ?>
            <div class="table-responsive mobile-card-table-wrap">
                <table class="mobile-card-table notifications-table">
                    <thead>
                        <tr>
                            <th>Status</th>
                            <th>Alert</th>
                            <th>Details</th>
                            <th>Time</th>
                            <th class="col-actions-right">Action</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($notifications as $n):
                            $isUnread = empty($n['is_read']);
                        ?>
                            <tr class="<?= $isUnread ? 'notification-row--unread' : '' ?>">
                                <td data-label="Status">
                                    <?php if ($isUnread): ?>
                                        <span class="status-badge status-badge--info">Unread</span>
                                    <?php else: ?>
                                        <span class="notification-read-label">Read</span>
                                    <?php endif; ?>
                                </td>
                                <td data-label="Alert" class="mobile-card-primary">
                                    <strong><?= htmlspecialchars((string)$n['title']) ?></strong>
                                </td>
                                <td data-label="Details"><?= htmlspecialchars((string)$n['message']) ?></td>
                                <td data-label="Time" class="notification-time-cell">
                                    <?= htmlspecialchars((string)$n['created_at']) ?>
                                </td>
                                <td data-label="Action" class="col-actions-right">
                                    <?php if ($isUnread): ?>
                                        <form method="POST" action="notifications.php" class="inline-form">
                                            <?= csrfField() ?>
                                            <input type="hidden" name="action" value="mark_read">
                                            <input type="hidden" name="notification_id" value="<?= (int)$n['notification_id'] ?>">
                                            <button type="submit" class="btn btn--secondary btn--sm">Mark Read</button>
                                        </form>
                                    <?php else: ?>
                                        <span class="log-dash">&mdash;</span>
                                    <?php endif; ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
    </div>
</div>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>
