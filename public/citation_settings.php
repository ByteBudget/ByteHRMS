<?php
// public/citation_settings.php - Disciplinary Write-Up & Warning Flag Settings

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/citations.php';
require_once __DIR__ . '/../config/citation_settings.php';

requireLogin();

if (!hasRole('admin')) {
    http_response_code(403);
    $pageTitle = 'Access Denied';
    require_once __DIR__ . '/../includes/header.php';
    echo '<div class="alert-box alert-box--error"><strong>Access Denied:</strong> Only administrators can configure citation settings.</div>';
    require_once __DIR__ . '/../includes/footer.php';
    exit;
}

$citationTypes = function_exists('getCitationTypes')
    ? getCitationTypes()
    : [
        'verbal_warning'  => 'Verbal Warning',
        'written_warning' => 'Written Warning',
        'final_warning'   => 'Final Warning',
        'suspension'      => 'Suspension',
        'pip'             => 'Performance Improvement Plan',
    ];

$settings = getCitationSettings();
$error = '';
$success = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verifyCsrf();

    $warningThreshold = filter_input(INPUT_POST, 'warning_threshold', FILTER_VALIDATE_INT);
    $lookbackDays     = filter_input(INPUT_POST, 'lookback_days', FILTER_VALIDATE_INT);
    $rawTypes         = $_POST['counted_types'] ?? [];

    $validTypeKeys = array_keys($citationTypes);
    $countedTypes = [];
    if (is_array($rawTypes)) {
        foreach ($rawTypes as $t) {
            $tStr = (string)$t;
            if (in_array($tStr, $validTypeKeys, true)) {
                $countedTypes[] = $tStr;
            }
        }
    }

    if ($warningThreshold === false || $warningThreshold < 1 || $warningThreshold > 50) {
        $error = 'Warning flag threshold must be between 1 and 50.';
    } elseif ($lookbackDays === false || $lookbackDays < 0 || $lookbackDays > 3650) {
        $error = 'Lookback window must be 0 (all-time) or between 1 and 3650 days.';
    } elseif (empty($countedTypes)) {
        $error = 'Select at least one write-up type that counts toward the warning flag.';
    } else {
        $oldSettings = $settings;
        $updated = [
            'warning_threshold'           => (int)$warningThreshold,
            'lookback_days'               => (int)$lookbackDays,
            'counted_types'               => array_values(array_unique($countedTypes)),
            'require_action_plan_on_flag' => isset($_POST['require_action_plan_on_flag']),
            'employee_can_view_own'       => isset($_POST['employee_can_view_own']),
            'notify_hr_on_flag'           => isset($_POST['notify_hr_on_flag']),
        ];

        if (saveCitationSettings($updated)) {
            $settings = getCitationSettings();
            $success = 'Citation and warning flag settings saved.';

            if (function_exists('logAudit')) {
                logAudit(
                    $pdo,
                    'citation_settings.updated',
                    'system_settings',
                    null,
                    'Updated disciplinary citation and warning threshold settings',
                    $oldSettings,
                    $settings
                );
            }
        } else {
            $error = 'Unable to write citation settings configuration file. Check permissions on config/.';
        }
    }
}

$pageTitle = 'Citation Settings';
require_once __DIR__ . '/../includes/header.php';
?>

<div class="settings-page">
    <div class="page-header">
        <div>
            <h2>Citation &amp; Warning Flag Settings</h2>
            <p class="page-subtitle">Configure when employee accounts are flagged for repeated write-ups, lookback windows, and visibility rules.</p>
        </div>
        <div class="page-header-actions">
            <a href="citations.php" class="btn btn--secondary btn--sm">View Write-Ups Log</a>
        </div>
    </div>

    <?php require_once __DIR__ . '/../includes/settings_sidebar.php'; ?>

    <?php if ($error !== ''): ?>
        <div class="alert-box alert-box--error"><?= htmlspecialchars($error) ?></div>
    <?php endif; ?>
    <?php if ($success !== ''): ?>
        <div class="alert-box alert-box--success"><?= htmlspecialchars($success) ?></div>
    <?php endif; ?>

    <div class="card">
        <h3 class="edit-emp-section-title edit-emp-section-title--compact">Account Warning Flag Threshold</h3>

        <form method="POST" action="citation_settings.php" class="settings-form">
            <?= csrfField() ?>

            <div class="settings-two-col">
                <div class="field-group">
                    <label for="warning_threshold" class="field-label">Warnings Before Flagging *</label>
                    <input
                        type="number"
                        id="warning_threshold"
                        name="warning_threshold"
                        min="1"
                        max="50"
                        required
                        value="<?= (int)$settings['warning_threshold'] ?>"
                        class="field-control"
                    >
                    <span class="settings-subtext">Flag activates once an employee reaches or exceeds this count.</span>
                </div>

                <div class="field-group">
                    <label for="lookback_days" class="field-label">Lookback Window (Days) *</label>
                    <input
                        type="number"
                        id="lookback_days"
                        name="lookback_days"
                        min="0"
                        max="3650"
                        required
                        value="<?= (int)$settings['lookback_days'] ?>"
                        class="field-control"
                    >
                    <span class="settings-subtext">Use <strong>0</strong> to count all historical warnings, or e.g. <strong>365</strong> for a rolling 12-month window.</span>
                </div>
            </div>

            <div class="field-group">
                <span class="field-label">Write-Up Types Included in Warning Count *</span>
                <div class="role-card-grid">
                    <?php foreach ($citationTypes as $typeKey => $typeLabel):
                        $isChecked = in_array($typeKey, $settings['counted_types'], true);
                    ?>
                        <label class="choice-card <?= $isChecked ? 'is-selected' : '' ?>" id="cit_type_card_<?= htmlspecialchars($typeKey) ?>">
                            <input
                                type="checkbox"
                                name="counted_types[]"
                                value="<?= htmlspecialchars($typeKey) ?>"
                                <?= $isChecked ? 'checked' : '' ?>
                                onchange="document.getElementById('cit_type_card_<?= htmlspecialchars($typeKey) ?>').classList.toggle('is-selected', this.checked)"
                            >
                            <span class="choice-card-body">
                                <strong class="choice-card-title"><?= htmlspecialchars($typeLabel) ?></strong>
                                <span class="choice-card-desc">Count <?= htmlspecialchars(str_replace('_', ' ', $typeKey)) ?> toward threshold.</span>
                            </span>
                        </label>
                    <?php endforeach; ?>
                </div>
            </div>

            <h3 class="edit-emp-section-title">Enforcement, Visibility &amp; Alerts</h3>

            <div class="field-group">
                <label class="pin-checkbox-label">
                    <input
                        type="checkbox"
                        name="require_action_plan_on_flag"
                        value="1"
                        <?= !empty($settings['require_action_plan_on_flag']) ? 'checked' : '' ?>
                    >
                    <span>Require an Action Plan when issuing a write-up to an already-flagged employee</span>
                </label>

                <label class="pin-checkbox-label">
                    <input
                        type="checkbox"
                        name="employee_can_view_own"
                        value="1"
                        <?= !empty($settings['employee_can_view_own']) ? 'checked' : '' ?>
                    >
                    <span>Allow employees to view their own disciplinary write-ups and warning flag on their profile</span>
                </label>

                <label class="pin-checkbox-label">
                    <input
                        type="checkbox"
                        name="notify_hr_on_flag"
                        value="1"
                        <?= !empty($settings['notify_hr_on_flag']) ? 'checked' : '' ?>
                    >
                    <span>Log a threshold-reached audit event when an employee reaches the warning flag limit</span>
                </label>
            </div>

            <div class="settings-form-actions">
                <button type="submit" class="btn">Save Citation Settings</button>
            </div>
        </form>
    </div>
</div>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>
