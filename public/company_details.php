<?php
// public/company_details.php - Company Overview & Profile Configuration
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

$configFile = __DIR__ . '/../config/company.php';

if (file_exists($configFile)) {
    $company = require $configFile;
} else {
    $company = [
        'name'      => 'ACME INC',
        'tax_id'    => '12-3456789',
        'email'     => 'admin@example.com',
        'phone'     => '(555) 019-2834',
        'website'   => 'https://www.example.com',
        'address'   => '100 Main Street, Suite 200',
        'time_zone' => 'America/Denver',
    ];
}

$error   = '';
$success = '';

// Handle Form Submissions (Update Company Details)
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verifyCsrf();

    $name     = trim($_POST['name'] ?? '');
    $taxId    = trim($_POST['tax_id'] ?? '');
    $email    = trim($_POST['email'] ?? '');
    $phone    = trim($_POST['phone'] ?? '');
    $website  = trim($_POST['website'] ?? '');
    $address  = trim($_POST['address'] ?? '');
    $timeZone = trim($_POST['time_zone'] ?? 'America/Denver');

    if (!empty($name) && !empty($email)) {
        $previousCompany = $company;
        $updatedCompany  = [
            'name'      => $name,
            'tax_id'    => $taxId,
            'email'     => $email,
            'phone'     => $phone,
            'website'   => $website,
            'address'   => $address,
            'time_zone' => $timeZone,
        ];

        $exportCode = "<?php\n// config/company.php - Global Company Details\n\nreturn " . var_export($updatedCompany, true) . ";\n";

        if (@file_put_contents($configFile, $exportCode) !== false) {
            $company = $updatedCompany;
            logAudit(
                $pdo,
                'settings.company_updated',
                'settings',
                null,
                'Updated company details for "' . $name . '"',
                $previousCompany,
                $updatedCompany
            );
            $success = 'Company details updated successfully.';
        } else {
            $error = 'Failed to write to `config/company.php`. Please verify server permissions.';
        }
    } else {
        $error = 'Company name and primary email address are required.';
    }
}

$pageTitle = 'Company Details & Overview';
require_once __DIR__ . '/../includes/header.php';
?>

<div class="settings-page">
    <div class="page-header">
        <div>
            <h2>Company Overview &amp; Details</h2>
            <p class="page-subtitle">Manage primary organizational information, contact info, and tax identifier defaults.</p>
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
                    <h3>General Corporate Information</h3>
                </div>

                <form method="POST" action="company_details.php" class="settings-form">
                    <?= csrfField() ?>

                    <div class="settings-two-col">
                        <div class="field-group">
                            <label for="name" class="field-label">Legal Company Name *</label>
                            <input type="text" id="name" name="name" required value="<?= htmlspecialchars($company['name'] ?? '') ?>" placeholder="e.g. ACME LLC" class="field-control">
                        </div>
                        <div class="field-group">
                            <label for="tax_id" class="field-label">Federal Tax ID / EIN</label>
                            <input type="text" id="tax_id" name="tax_id" value="<?= htmlspecialchars($company['tax_id'] ?? '') ?>" placeholder="e.g. 12-3456789" class="field-control">
                        </div>
                    </div>

                    <div class="settings-two-col">
                        <div class="field-group">
                            <label for="email" class="field-label">Primary Corporate Email *</label>
                            <input type="email" id="email" name="email" required value="<?= htmlspecialchars($company['email'] ?? '') ?>" placeholder="e.g. admin@company.com" class="field-control">
                        </div>
                        <div class="field-group">
                            <label for="phone" class="field-label">Phone Number</label>
                            <input type="text" id="phone" name="phone" value="<?= htmlspecialchars($company['phone'] ?? '') ?>" placeholder="e.g. (555) 019-2834" class="field-control">
                        </div>
                    </div>

                    <div class="settings-two-col">
                        <div class="field-group">
                            <label for="website" class="field-label">Company Website</label>
                            <input type="url" id="website" name="website" value="<?= htmlspecialchars($company['website'] ?? '') ?>" placeholder="https://company.com" class="field-control">
                        </div>
                        <div class="field-group">
                            <label for="time_zone" class="field-label">Primary Timezone</label>
                            <select id="time_zone" name="time_zone" class="field-control">
                                <option value="America/Denver" <?= ($company['time_zone'] ?? '') === 'America/Denver' ? 'selected' : '' ?>>America/Denver (MT)</option>
                                <option value="America/New_York" <?= ($company['time_zone'] ?? '') === 'America/New_York' ? 'selected' : '' ?>>America/New_York (ET)</option>
                                <option value="America/Chicago" <?= ($company['time_zone'] ?? '') === 'America/Chicago' ? 'selected' : '' ?>>America/Chicago (CT)</option>
                                <option value="America/Los_Angeles" <?= ($company['time_zone'] ?? '') === 'America/Los_Angeles' ? 'selected' : '' ?>>America/Los_Angeles (PT)</option>
                            </select>
                        </div>
                    </div>

                    <div class="field-group">
                        <label for="address" class="field-label">Corporate Address</label>
                        <input type="text" id="address" name="address" value="<?= htmlspecialchars($company['address'] ?? '') ?>" placeholder="100 Main Street, Suite 200" class="field-control">
                    </div>

                    <div class="settings-form-actions">
                        <button type="submit" class="btn">Save Company Details</button>
                    </div>
                </form>
            </div>
        </main>
    </div>
</div>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>
