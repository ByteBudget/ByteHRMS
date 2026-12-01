<?php
// public/alert_settings.php - Personal Email Notification Preferences (Admin & Manager)
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/admin_alerts.php';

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
$eventDefs     = getAlertEventDefinitions();
$userPrefs     = getUserAlertPreferences($pdo, $currentUserId);

$error   = '';
$success = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verifyCsrf();

    $postedEvents = is_array($_POST['events'] ?? null) ? $_POST['events'] : [];
    $oldSnapshot  = $userPrefs;

    if (saveUserAlertPreferences($pdo, $currentUserId, $postedEvents)) {
        $userPrefs = getUserAlertPreferences($pdo, $currentUserId);
        if (function_exists('logAudit')) {
            logAudit(
                $pdo,
                'user.alert_preferences_updated',
                'user',
                $currentUserId,
                'Updated personal email notification preferences for user #' . $currentUserId,
                $oldSnapshot,
                $userPrefs
            );
        }
        $success = 'Your email notification settings have been saved.';
    } else {
        $error = 'Failed to save your email notification settings.';
    }
}

$pageTitle = 'Email Notification Settings';
require_once __DIR__ . '/../includes/header.php';
?>

<div class="container">
    <div class="directory-header" style="margin-top: 1.5rem; margin-bottom: 1.5rem;">
        <div>
            <h2>Email Notification Settings</h2>
            <p class="subtitle">Choose which queued email notifications you receive for <strong><?= htmlspecialchars((string)($_SESSION['username'] ?? '')) ?></strong>.</p>
        </div>
    </div>

    <div style="display: flex; gap: 2rem; align-items: flex-start; margin-top: 1rem; width: 100%;">
        <div style="width: 260px; min-width: 260px; flex-shrink: 0;">
            <?php require_once __DIR__ . '/../includes/settings_sidebar.php'; ?>
        </div>

        <div style="flex: 1 1 auto; min-width: 0;">
            <?php if ($error): ?>
                <div class="alert-danger" style="margin-bottom: 1rem;"><?= htmlspecialchars($error) ?></div>
            <?php endif; ?>
            <?php if ($success): ?>
                <div class="alert-success" style="margin-bottom: 1rem;"><?= htmlspecialchars($success) ?></div>
            <?php endif; ?>

            <div class="card">
                <form method="POST" action="alert_settings.php">
                    <?= csrfField() ?>

                    <h3 style="margin-top: 0; color: #2b6cb0; border-bottom: 2px solid #edf2f7; padding-bottom: 0.5rem; margin-bottom: 1rem;">
                        Email Alert Preferences
                    </h3>
                    <p style="font-size: 0.88rem; color: #718096; margin-top: 0; margin-bottom: 1.25rem;">
                        Enabled alerts are added to the outgoing email queue when matching events occur and delivered by your scheduled queue worker.
                    </p>

                    <div class="table-responsive" style="margin-bottom: 1.5rem;">
                        <table class="table" style="width: 100%;">
                            <thead>
                                <tr>
                                    <th>Notification Event</th>
                                    <th style="text-align: center; width: 130px;">Email Me</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($eventDefs as $key => $meta):
                                    $checked = !empty($userPrefs[$key]);
                                ?>
                                    <tr>
                                        <td>
                                            <strong><?= htmlspecialchars($meta['label']) ?></strong>
                                            <div style="font-size: 0.82rem; color: #718096;"><?= htmlspecialchars($meta['description']) ?></div>
                                        </td>
                                        <td style="text-align: center;">
                                            <input type="checkbox" name="events[<?= htmlspecialchars($key) ?>]" value="1" <?= $checked ? 'checked' : '' ?>>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>

                    <button type="submit" class="btn-submit" style="max-width: 240px;">Save Notification Settings</button>
                </form>
            </div>
        </div>
    </div>
</div>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>
