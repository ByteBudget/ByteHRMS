<?php
// public/business_hours.php - Operating Business Hours & Break Settings
require_once __DIR__ . '/../includes/auth.php';

requireLogin();

if (!hasRole('admin')) {
    http_response_code(403);
    $pageTitle = 'Access Denied';
    require_once __DIR__ . '/../includes/header.php';
    echo '<div class="alert-box alert-box--error"><strong>Access Denied:</strong> Admin privileges required.</div>';
    require_once __DIR__ . '/../includes/footer.php';
    exit;
}

$configFile = __DIR__ . '/../config/business_hours.php';

$days = ['Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday', 'Sunday'];

if (file_exists($configFile)) {
    $businessHours = require $configFile;
} else {
    $businessHours = [
        'Monday'    => ['is_open' => true,  'open_time' => '08:00', 'close_time' => '17:00', 'break_duration' => 60, 'break_start' => '12:00', 'break_end' => '13:00'],
        'Tuesday'   => ['is_open' => true,  'open_time' => '08:00', 'close_time' => '17:00', 'break_duration' => 60, 'break_start' => '12:00', 'break_end' => '13:00'],
        'Wednesday' => ['is_open' => true,  'open_time' => '08:00', 'close_time' => '17:00', 'break_duration' => 60, 'break_start' => '12:00', 'break_end' => '13:00'],
        'Thursday'  => ['is_open' => true,  'open_time' => '08:00', 'close_time' => '17:00', 'break_duration' => 60, 'break_start' => '12:00', 'break_end' => '13:00'],
        'Friday'    => ['is_open' => true,  'open_time' => '08:00', 'close_time' => '17:00', 'break_duration' => 60, 'break_start' => '12:00', 'break_end' => '13:00'],
        'Saturday'  => ['is_open' => false, 'open_time' => '09:00', 'close_time' => '14:00', 'break_duration' => 0,  'break_start' => '',      'break_end' => ''],
        'Sunday'    => ['is_open' => false, 'open_time' => '09:00', 'close_time' => '14:00', 'break_duration' => 0,  'break_start' => '',      'break_end' => ''],
    ];
}

$error   = '';
$success = '';

// Handle Form Submissions (Update Business Hours & Break Time)
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verifyCsrf();

    $previousHours = $businessHours;
    $updatedHours  = [];

    foreach ($days as $day) {
        $isOpen        = isset($_POST["is_open_{$day}"]);
        $openTime      = $_POST["open_time_{$day}"] ?? '08:00';
        $closeTime     = $_POST["close_time_{$day}"] ?? '17:00';
        $breakDuration = (int)($_POST["break_duration_{$day}"] ?? 0);
        $breakStart    = $_POST["break_start_{$day}"] ?? '';
        $breakEnd      = $_POST["break_end_{$day}"] ?? '';

        $updatedHours[$day] = [
            'is_open'        => $isOpen,
            'open_time'      => $openTime,
            'close_time'     => $closeTime,
            'break_duration' => $breakDuration,
            'break_start'    => $breakStart,
            'break_end'      => $breakEnd,
        ];
    }

    $exportCode = "<?php\n// config/business_hours.php - Operating Business Hours & Break Schedules\n\nreturn " . var_export($updatedHours, true) . ";\n";

    if (@file_put_contents($configFile, $exportCode) !== false) {
        $businessHours = $updatedHours;
        logAudit(
            $pdo,
            'settings.business_hours_updated',
            'settings',
            null,
            'Updated operating business hours and lunch break schedule',
            $previousHours,
            $updatedHours
        );
        $success = 'Business hours and lunch break settings updated successfully.';
    } else {
        $error = 'Failed to write to `config/business_hours.php`. Please check server permissions.';
    }
}

$pageTitle = 'Business Hours & Break Configuration';
require_once __DIR__ . '/../includes/header.php';
?>

<div class="settings-page">
    <div class="page-header">
        <div>
            <h2>Business Hours &amp; Operating Schedule</h2>
            <p class="page-subtitle">Configure daily open/close times, lunch break intervals, and unpaid break durations.</p>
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
                    <h3>Operating Hours &amp; Lunch Break Schedule</h3>
                </div>

                <form method="POST" action="business_hours.php" class="settings-form">
                    <?= csrfField() ?>

                    <div class="table-responsive mobile-card-table-wrap">
                        <table class="mobile-card-table hours-table">
                            <thead>
                                <tr>
                                    <th>Day of Week</th>
                                    <th>Status</th>
                                    <th>Opening Time</th>
                                    <th>Closing Time</th>
                                    <th>Break (Mins)</th>
                                    <th>Lunch Window</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($days as $day):
                                    $dayData = $businessHours[$day] ?? [
                                        'is_open'        => false,
                                        'open_time'      => '08:00',
                                        'close_time'     => '17:00',
                                        'break_duration' => 60,
                                        'break_start'    => '12:00',
                                        'break_end'      => '13:00',
                                    ];
                                ?>
                                    <tr>
                                        <td data-label="Day of Week" class="mobile-card-primary">
                                            <strong><?= htmlspecialchars($day) ?></strong>
                                        </td>
                                        <td data-label="Status">
                                            <label class="hours-open-toggle">
                                                <input type="checkbox" name="is_open_<?= $day ?>" value="1" <?= ($dayData['is_open'] ?? false) ? 'checked' : '' ?>>
                                                <span>Open</span>
                                            </label>
                                        </td>
                                        <td data-label="Opening Time">
                                            <input type="time" name="open_time_<?= $day ?>" value="<?= htmlspecialchars($dayData['open_time'] ?? '08:00') ?>" class="field-control field-control--compact">
                                        </td>
                                        <td data-label="Closing Time">
                                            <input type="time" name="close_time_<?= $day ?>" value="<?= htmlspecialchars($dayData['close_time'] ?? '17:00') ?>" class="field-control field-control--compact">
                                        </td>
                                        <td data-label="Break (Mins)">
                                            <input type="number" name="break_duration_<?= $day ?>" min="0" max="240" step="5" value="<?= htmlspecialchars((string)($dayData['break_duration'] ?? 60)) ?>" placeholder="Mins" class="field-control field-control--compact hours-mins-input">
                                        </td>
                                        <td data-label="Lunch Window">
                                            <div class="hours-lunch-window">
                                                <input type="time" name="break_start_<?= $day ?>" value="<?= htmlspecialchars($dayData['break_start'] ?? '12:00') ?>" class="field-control field-control--compact">
                                                <span class="hours-window-sep">to</span>
                                                <input type="time" name="break_end_<?= $day ?>" value="<?= htmlspecialchars($dayData['break_end'] ?? '13:00') ?>" class="field-control field-control--compact">
                                            </div>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>

                    <div class="settings-form-actions">
                        <button type="submit" class="btn">Save Hours &amp; Break Settings</button>
                    </div>
                </form>
            </div>
        </main>
    </div>
</div>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>
