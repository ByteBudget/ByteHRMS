<?php
// public/payroll_settings.php - Company Pay Period & Payroll Configuration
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

$configFile = __DIR__ . '/../config/payroll_settings.php';

if (file_exists($configFile)) {
    $payrollSettings = require $configFile;
} else {
    $payrollSettings = [
        'pay_frequency'       => 'bi_weekly', // weekly, bi_weekly, semi_monthly, monthly
        'anchor_start_date'   => '2026-01-05', // Monday start anchor
        'pay_day_offset'      => 5,            // Days after period end pay occurs
        'overtime_multiplier' => 1.50
    ];
}

$error   = '';
$success = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verifyCsrf();

    $frequency    = $_POST['pay_frequency'] ?? 'bi_weekly';
    $anchorDate   = $_POST['anchor_start_date'] ?? date('Y-01-01');
    $payOffset    = (int)($_POST['pay_day_offset'] ?? 5);
    $otMultiplier = (float)($_POST['overtime_multiplier'] ?? 1.50);

    if (empty($anchorDate)) {
        $error = 'Anchor Start Date is required to calculate pay period cycles.';
    } else {
        $updatedSettings = [
            'pay_frequency'       => $frequency,
            'anchor_start_date'   => $anchorDate,
            'pay_day_offset'      => $payOffset,
            'overtime_multiplier' => $otMultiplier
        ];

        $exportCode = "<?php\n// config/payroll_settings.php - Company Payroll Configuration\n\nreturn " . var_export($updatedSettings, true) . ";\n";

        if (@file_put_contents($configFile, $exportCode) !== false) {
            logAudit(
                $pdo,
                'payroll.updated',
                'payroll_settings',
                null,
                'Updated payroll and pay period settings (' . $frequency . ', OT ' . $otMultiplier . 'x)',
                $payrollSettings,
                $updatedSettings
            );

            $payrollSettings = $updatedSettings;
            $success = 'Payroll and pay period settings saved successfully.';
        } else {
            $error = 'Failed to write to `config/payroll_settings.php`. Check server file permissions.';
        }
    }
}

$pageTitle = 'Payroll & Pay Period Settings';
require_once __DIR__ . '/../includes/header.php';
?>

<div class="settings-page">
    <div class="page-header">
        <div>
            <h2>Payroll &amp; Pay Period Settings</h2>
            <p class="page-subtitle">Configure corporate pay cycle frequencies, period start dates, and overtime multipliers.</p>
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
                    <h3>Pay Cycle Parameters</h3>
                </div>

                <form method="POST" action="payroll_settings.php" class="settings-form">
                    <?= csrfField() ?>

                    <div class="field-group">
                        <label for="pay_frequency" class="field-label">Pay Period Cycle Frequency *</label>
                        <select id="pay_frequency" name="pay_frequency" required class="field-control">
                            <option value="weekly" <?= ($payrollSettings['pay_frequency'] ?? '') === 'weekly' ? 'selected' : '' ?>>Weekly (Every 7 Days)</option>
                            <option value="bi_weekly" <?= ($payrollSettings['pay_frequency'] ?? '') === 'bi_weekly' ? 'selected' : '' ?>>Bi-Weekly (Every 14 Days)</option>
                            <option value="semi_monthly" <?= ($payrollSettings['pay_frequency'] ?? '') === 'semi_monthly' ? 'selected' : '' ?>>Semi-Monthly (1st-15th / 16th-End)</option>
                            <option value="monthly" <?= ($payrollSettings['pay_frequency'] ?? '') === 'monthly' ? 'selected' : '' ?>>Monthly (1st to Last Day of Month)</option>
                        </select>
                        <span class="field-hint">Determines automatically generated period ranges in payroll reports.</span>
                    </div>

                    <div class="settings-two-col">
                        <div class="field-group">
                            <label for="anchor_start_date" class="field-label">Cycle Anchor Start Date *</label>
                            <input type="date" id="anchor_start_date" name="anchor_start_date" required value="<?= htmlspecialchars((string)($payrollSettings['anchor_start_date'] ?? '')) ?>" class="field-control">
                            <span class="field-hint">The start date of a known pay period to anchor repeating cycles.</span>
                        </div>

                        <div class="field-group">
                            <label for="overtime_multiplier" class="field-label">Overtime Rate Multiplier</label>
                            <input type="number" step="0.05" min="1.0" max="3.0" id="overtime_multiplier" name="overtime_multiplier" value="<?= htmlspecialchars((string)($payrollSettings['overtime_multiplier'] ?? 1.50)) ?>" class="field-control">
                            <span class="field-hint">Standard overtime multiplier (e.g. 1.50 for time and a half).</span>
                        </div>
                    </div>

                    <div class="field-group">
                        <label for="pay_day_offset" class="field-label">Payday Lag Offset (Days)</label>
                        <input type="number" id="pay_day_offset" name="pay_day_offset" min="0" max="30" value="<?= htmlspecialchars((string)($payrollSettings['pay_day_offset'] ?? 5)) ?>" class="field-control">
                        <span class="field-hint">Number of calendar days after period close when funds are disbursed.</span>
                    </div>

                    <div class="settings-form-actions">
                        <button type="submit" class="btn">Save Payroll Settings</button>
                    </div>
                </form>
            </div>
        </main>
    </div>
</div>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>
