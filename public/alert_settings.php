<?php
// public/alert_settings.php - Personal Email Notification Preferences (Admin & Manager)
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/admin_alerts.php';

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

<div class="settings-page">
    <div class="page-header">
        <div>
            <h2>Email Notification Settings</h2>
            <p class="page-subtitle">Choose which queued email notifications you receive for <strong><?= htmlspecialchars((string)($_SESSION['username'] ?? '')) ?></strong>.</p>
        </div>
    </div>

    <div class="settings-layout">
        <?php require_once __DIR__ . '/../includes/settings_sidebar.php'; ?>

        <main class="settings-content">
            <?php if ($error): ?>
                <div class="alert-box alert-box--error"><?= htmlspecialchars($error) ?></div>
            <?php endif; ?>
            <?php if ($success): ?>
                <div class="alert-box alert-box--success"><?= htmlspecialchars($success) ?></div>
            <?php endif; ?>

            <div class="card">
                <div class="card-head">
                    <h3>Email Alert Preferences</h3>
                </div>

                <form method="POST" action="alert_settings.php" class="settings-form">
                    <?= csrfField() ?>

                    <p class="account-section-desc">
                        Enabled alerts are added to the outgoing email queue when matching events occur and delivered by your scheduled queue worker.
                    </p>

                    <div class="alert-prefs-list">
                        <?php foreach ($eventDefs as $key => $meta):
                            $checked = !empty($userPrefs[$key]);
                            $inputId = 'alert_event_' . preg_replace('/[^a-zA-Z0-9_-]/', '_', (string)$key);
                        ?>
                            <label for="<?= htmlspecialchars($inputId) ?>" class="choice-card alert-pref-card <?= $checked ? 'is-selected' : '' ?>">
                                <span class="choice-card-body">
                                    <strong class="choice-card-title"><?= htmlspecialchars($meta['label']) ?></strong>
                                    <span class="choice-card-desc"><?= htmlspecialchars($meta['description']) ?></span>
                                </span>
                                <span class="alert-pref-toggle">
                                    <input type="checkbox" id="<?= htmlspecialchars($inputId) ?>" name="events[<?= htmlspecialchars($key) ?>]" value="1" <?= $checked ? 'checked' : '' ?>>
                                    <span class="alert-pref-toggle-text">Email Me</span>
                                </span>
                            </label>
                        <?php endforeach; ?>
                    </div>

                    <div class="settings-form-actions">
                        <button type="submit" class="btn">Save Notification Settings</button>
                    </div>
                </form>
            </div>
        </main>
    </div>
</div>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>
