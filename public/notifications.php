<?php
// public/notifications.php - Admin & Manager In-App Notification Center
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/in_app_notifications.php';

requireLogin();

if (!hasRole('admin') && !hasRole('manager')) {
    http_response_code(403);
    $pageTitle = 'Access Denied';
    require_once __DIR__ . '/../includes/header.php';
    echo '<div class="container"><div class="alert-danger"><strong>Access Denied:</strong> Manager or Admin privileges required.</div></div>';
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

<div class="container" style="max-width: 1040px; margin: 1.5rem auto; padding: 0 1rem;">
    <div class="directory-header" style="display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 1rem; margin-bottom: 1.25rem;">
        <div>
            <h2>Notifications</h2>
            <p class="subtitle">Unread alerts: <strong><?= (int)$unreadCount ?></strong> • <a href="alert_settings.php">Manage Alert Preferences</a></p>
        </div>

        <?php if ($unreadCount > 0): ?>
            <form method="POST" action="notifications.php" style="margin: 0;">
                <?= csrfField() ?>
                <input type="hidden" name="action" value="mark_all_read">
                <button type="submit" class="btn-submit" style="width: auto; padding: 0.45rem 0.9rem; font-size: 0.85rem;">Mark All Read</button>
            </form>
        <?php endif; ?>
    </div>

    <?php if ($error): ?><div class="alert-danger" style="margin-bottom: 1rem;"><?= htmlspecialchars($error) ?></div><?php endif; ?>
    <?php if ($success): ?><div class="alert-success" style="margin-bottom: 1rem;"><?= htmlspecialchars($success) ?></div><?php endif; ?>

    <div class="card">
        <?php if (empty($notifications)): ?>
            <p style="color: #718096; margin: 0;">No notifications yet.</p>
        <?php else: ?>
            <div class="table-responsive">
                <table class="table" style="width: 100%; font-size: 0.9rem;">
                    <thead>
                        <tr>
                            <th>Status</th>
                            <th>Alert</th>
                            <th>Details</th>
                            <th>Time</th>
                            <th style="text-align: right;">Action</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($notifications as $n):
                            $isUnread = empty($n['is_read']);
                        ?>
                            <tr style="<?= $isUnread ? 'background: #ebf8ff;' : '' ?>">
                                <td style="white-space: nowrap;">
                                    <?php if ($isUnread): ?>
                                        <span class="badge badge-active" style="font-size: 0.75rem;">Unread</span>
                                    <?php else: ?>
                                        <span style="color: #718096; font-size: 0.8rem;">Read</span>
                                    <?php endif; ?>
                                </td>
                                <td><strong><?= htmlspecialchars((string)$n['title']) ?></strong></td>
                                <td><?= htmlspecialchars((string)$n['message']) ?></td>
                                <td style="white-space: nowrap; color: #718096; font-size: 0.82rem;"><?= htmlspecialchars((string)$n['created_at']) ?></td>
                                <td style="text-align: right; white-space: nowrap;">
                                    <?php if ($isUnread): ?>
                                        <form method="POST" action="notifications.php" style="display: inline; margin: 0;">
                                            <?= csrfField() ?>
                                            <input type="hidden" name="action" value="mark_read">
                                            <input type="hidden" name="notification_id" value="<?= (int)$n['notification_id'] ?>">
                                            <button type="submit" class="btn-reset" style="padding: 0.25rem 0.6rem; font-size: 0.78rem; cursor: pointer;">Mark Read</button>
                                        </form>
                                    <?php else: ?>
                                        <span style="color: #a0aec0; font-size: 0.8rem;">—</span>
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
