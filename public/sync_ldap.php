<?php
// public/sync_ldap.php - LDAP Directory Synchronization Process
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

$config = require __DIR__ . '/../config/ldap.php';

$error           = '';
$syncLog         = [];
$importedCount   = 0;
$updatedCount    = 0;
$createdEmpCount = 0;
$skippedCount    = 0;

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'run_sync') {
    verifyCsrf();

    if (!extension_loaded('ldap')) {
        $error = 'PHP LDAP extension (`ext-ldap`) is missing on the server.';
    } else {
        putenv('LDAPTLS_REQCERT=never');
        $ldapConn = @ldap_connect($config['host'], $config['port']);

        if ($ldapConn) {
            ldap_set_option($ldapConn, LDAP_OPT_PROTOCOL_VERSION, 3);
            ldap_set_option($ldapConn, LDAP_OPT_REFERRALS, 0);

            if (strpos($config['host'], 'ldaps://') === false) {
                @ldap_start_tls($ldapConn);
            }

            $bind = @ldap_bind($ldapConn, $config['bind_dn'], $config['bind_pass']);

            if ($bind) {
                $search = @ldap_search($ldapConn, $config['base_dn'], $config['user_filter']);
                if ($search) {
                    $entries = ldap_get_entries($ldapConn, $search);

                    $roleStmt = $pdo->prepare('SELECT role_id FROM roles WHERE role_name = :rname LIMIT 1');
                    $roleStmt->execute(['rname' => $config['default_role_name'] ?? 'employee']);
                    $defaultRoleId = $roleStmt->fetchColumn() ?: 1;

                    for ($i = 0; $i < $entries['count']; $i++) {
                        $entry = $entries[$i];

                        $getAttr = function($key) use ($entry) {
                            if (empty($key)) return null;
                            $key = strtolower($key);
                            return isset($entry[$key][0]) ? trim($entry[$key][0]) : null;
                        };

                        $username  = $getAttr($config['attr_map']['username'] ?? 'uid');
                        $email     = $getAttr($config['attr_map']['email'] ?? 'mailprimaryaddress')
                                  ?? $getAttr('mail')
                                  ?? $getAttr('userprincipalname');
                        $phone     = $getAttr($config['attr_map']['phone'] ?? 'telephonenumber');
                        $cn        = $getAttr('cn');

                        $firstName = $getAttr($config['attr_map']['first_name'] ?? 'givenname');
                        $lastName  = $getAttr($config['attr_map']['last_name'] ?? 'sn');

                        if (empty($firstName) && !empty($cn)) {
                            $parts = explode(' ', $cn, 2);
                            $firstName = $parts[0] ?? '';
                            $lastName  = $parts[1] ?? '';
                        }

                        if (empty($firstName)) {
                            $firstName = !empty($username) ? ucfirst($username) : 'LDAP';
                        }
                        if (empty($lastName)) {
                            $lastName = 'User';
                        }

                        if (empty($username) || empty($email)) {
                            $skippedCount++;
                            $syncLog[] = "Skipped entry (missing username or email): " . ($entry['dn'] ?? 'Unknown DN');
                            continue;
                        }

                        try {
                            $pdo->beginTransaction();

                            $uCheck = $pdo->prepare('SELECT user_id FROM users WHERE username = :u OR email = :e LIMIT 1');
                            $uCheck->execute(['u' => $username, 'e' => $email]);
                            $existingUser = $uCheck->fetch();

                            if ($existingUser) {
                                $userId = $existingUser['user_id'];
                                $uUpdate = $pdo->prepare('UPDATE users SET is_ldap_user = 1, is_active = 1 WHERE user_id = :uid');
                                $uUpdate->execute(['uid' => $userId]);
                                $updatedCount++;
                            } else {
                                $randHash = password_hash(bin2hex(random_bytes(16)), PASSWORD_BCRYPT);
                                $uIns = $pdo->prepare('INSERT INTO users (username, email, password_hash, is_active, is_ldap_user) VALUES (:u, :e, :h, 1, 1)');
                                $uIns->execute(['u' => $username, 'e' => $email, 'h' => $randHash]);
                                $userId = $pdo->lastInsertId();

                                $rIns = $pdo->prepare('INSERT IGNORE INTO user_account_roles (user_id, role_id) VALUES (:uid, :rid)');
                                $rIns->execute(['uid' => $userId, 'rid' => $defaultRoleId]);

                                $importedCount++;
                            }

                            $encryptedPhone = !empty($phone) ? encryptField($phone) : '';

                            $eCheck = $pdo->prepare('SELECT employee_id FROM employees WHERE user_id = :uid OR work_email = :email LIMIT 1');
                            $eCheck->execute(['uid' => $userId, 'email' => $email]);
                            $existingEmp = $eCheck->fetch();

                            if ($existingEmp) {
                                $eUpdate = $pdo->prepare('
                                    UPDATE employees
                                    SET user_id = :uid, first_name = :fn, last_name = :ln, work_email = :email, phone_number = :phone
                                    WHERE employee_id = :eid
                                ');
                                $eUpdate->execute([
                                    'uid'   => $userId,
                                    'fn'    => $firstName,
                                    'ln'    => $lastName,
                                    'email' => $email,
                                    'phone' => $encryptedPhone,
                                    'eid'   => $existingEmp['employee_id']
                                ]);
                            } else {
                                $eIns = $pdo->prepare('
                                    INSERT INTO employees (user_id, first_name, last_name, work_email, phone_number, hire_date, employment_status, employment_type)
                                    VALUES (:uid, :fn, :ln, :email, :phone, CURRENT_DATE(), "active", "full_time")
                                ');
                                $eIns->execute([
                                    'uid'   => $userId,
                                    'fn'    => $firstName,
                                    'ln'    => $lastName,
                                    'email' => $email,
                                    'phone' => $encryptedPhone
                                ]);
                                $createdEmpCount++;
                            }

                            $pdo->commit();
                            $syncLog[] = "Synced LDAP user & employee record: {$username} ({$firstName} {$lastName})";
                        } catch (Exception $ex) {
                            if ($pdo->inTransaction()) {
                                $pdo->rollBack();
                            }
                            $skippedCount++;
                            $syncLog[] = "Error processing {$username}: " . $ex->getMessage();
                        }
                    }

                    logAudit(
                        $pdo,
                        'ldap.synced',
                        'ldap',
                        null,
                        "Synchronized LDAP directory ({$importedCount} imported, {$updatedCount} updated, {$createdEmpCount} profiles created, {$skippedCount} skipped)",
                        null,
                        [
                            'host'                      => $config['host'] ?? '',
                            'base_dn'                   => $config['base_dn'] ?? '',
                            'users_imported'            => $importedCount,
                            'users_updated'             => $updatedCount,
                            'employee_profiles_created' => $createdEmpCount,
                            'skipped_count'             => $skippedCount,
                        ]
                    );
                } else {
                    $error = "LDAP Search Failed: " . ldap_error($ldapConn);
                }
                ldap_unbind($ldapConn);
            } else {
                $error = "LDAP Bind Failed: " . ldap_error($ldapConn);
            }
        } else {
            $error = "Could not connect to LDAP Server.";
        }
    }
}

$pageTitle = 'LDAP Synchronization';
require_once __DIR__ . '/../includes/header.php';
?>

<div class="settings-page">
    <div class="page-header">
        <div>
            <h2>LDAP Directory Synchronization</h2>
            <p class="page-subtitle">Import users and generate missing employee profiles from LDAP.</p>
        </div>
    </div>

    <div class="settings-layout">
        <?php require_once __DIR__ . '/../includes/settings_sidebar.php'; ?>

        <main class="settings-content">
            <?php if ($error): ?>
                <div class="alert-box alert-box--error"><?= htmlspecialchars($error) ?></div>
            <?php endif; ?>

            <div class="card">
                <div class="card-head">
                    <h3>Run LDAP Directory Sync</h3>
                </div>
                <p class="ldap-sync-copy">Click below to execute synchronization with <strong><?= htmlspecialchars($config['host'] ?? '') ?></strong>.</p>
                <form method="POST" action="sync_ldap.php" class="settings-form">
                    <?= csrfField() ?>
                    <input type="hidden" name="action" value="run_sync">
                    <div class="settings-form-actions">
                        <button type="submit" class="btn">Execute Synchronize Now</button>
                    </div>
                </form>
            </div>

            <?php if (!empty($syncLog)): ?>
                <div class="card">
                    <div class="card-head">
                        <h3>Sync Summary</h3>
                    </div>
                    <div class="ldap-summary-metrics">
                        <span class="status-badge status-badge--success">Imported: <?= (int)$importedCount ?></span>
                        <span class="status-badge status-badge--info">Updated: <?= (int)$updatedCount ?></span>
                        <span class="status-badge status-badge--neutral">Profiles Created: <?= (int)$createdEmpCount ?></span>
                        <span class="status-badge status-badge--warning">Skipped: <?= (int)$skippedCount ?></span>
                    </div>
                    <div class="console-log-box">
                        <?php foreach ($syncLog as $msg): ?>
                            <div>&gt; <?= htmlspecialchars($msg) ?></div>
                        <?php endforeach; ?>
                    </div>
                </div>
            <?php endif; ?>
        </main>
    </div>
</div>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>
```[cite: 18]

---

### 3. Full `public/payroll_settings.php`

```php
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
