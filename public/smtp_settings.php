<?php
// public/smtp_settings.php - Outgoing SMTP & Email Configuration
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

$envFile = dirname(__DIR__) . '/.env';

/**
 * Reads key=value pairs from .env without breaking quoted values or comments.
 */
function loadEnvFileValues(string $path): array
{
    $values = [];
    if (!is_file($path) || !is_readable($path)) {
        return $values;
    }

    $lines = file($path, FILE_IGNORE_NEW_LINES);
    if ($lines === false) {
        return $values;
    }

    foreach ($lines as $line) {
        $trimmed = trim($line);
        if ($trimmed === '' || str_starts_with($trimmed, '#')) {
            continue;
        }
        if (str_starts_with($trimmed, 'export ')) {
            $trimmed = trim(substr($trimmed, 7));
        }

        $eqPos = strpos($trimmed, '=');
        if ($eqPos === false) {
            continue;
        }

        $key = trim(substr($trimmed, 0, $eqPos));
        $rawVal = trim(substr($trimmed, $eqPos + 1));

        if ($key === '') {
            continue;
        }

        if (strlen($rawVal) >= 2 && $rawVal[0] === '"' && substr($rawVal, -1) === '"') {
            $inner = substr($rawVal, 1, -1);
            $val = str_replace(['\\"', '\\\\', '\\n', '\\r'], ['"', '\\', "\n", "\r"], $inner);
        } elseif (strlen($rawVal) >= 2 && $rawVal[0] === "'" && substr($rawVal, -1) === "'") {
            $val = substr($rawVal, 1, -1);
        } else {
            $val = preg_replace('/\s+#.*$/', '', $rawVal) ?? $rawVal;
        }

        $values[$key] = $val;
    }

    return $values;
}

/**
 * Formats a value safely for .env lines.
 */
function formatEnvValue(string $value): string
{
    if ($value === '') {
        return '';
    }
    if (preg_match('/^[A-Za-z0-9_@.:\/-]+$/', $value)) {
        return $value;
    }
    $escaped = str_replace(['\\', '"', "\r", "\n"], ['\\\\', '\\"', '\\r', '\\n'], $value);
    return '"' . $escaped . '"';
}

/**
 * Updates existing keys in .env or appends new ones, preserving comments and unrelated keys.
 */
function writeEnvFileValues(string $path, array $updates): bool
{
    $existingLines = [];
    if (is_file($path)) {
        if (!is_readable($path)) {
            return false;
        }
        $readLines = file($path, FILE_IGNORE_NEW_LINES);
        if ($readLines === false) {
            return false;
        }
        $existingLines = $readLines;
    }

    $seenKeys = [];
    $outputLines = [];

    foreach ($existingLines as $line) {
        $trimmed = trim($line);
        $prefix = '';
        $candidate = $trimmed;

        if (str_starts_with($candidate, 'export ')) {
            $prefix = 'export ';
            $candidate = trim(substr($candidate, 7));
        }

        $eqPos = strpos($candidate, '=');
        if ($trimmed !== '' && !str_starts_with($trimmed, '#') && $eqPos !== false) {
            $key = trim(substr($candidate, 0, $eqPos));
            if (array_key_exists($key, $updates)) {
                $outputLines[] = $prefix . $key . '=' . formatEnvValue((string)$updates[$key]);
                $seenKeys[$key] = true;
                continue;
            }
        }

        $outputLines[] = $line;
    }

    $missingKeys = array_diff(array_keys($updates), array_keys($seenKeys));
    if (!empty($missingKeys)) {
        if (!empty($outputLines) && trim((string)end($outputLines)) !== '') {
            $outputLines[] = '';
        }
        $outputLines[] = '# Outgoing Email Settings';
        foreach ($missingKeys as $key) {
            $outputLines[] = $key . '=' . formatEnvValue((string)$updates[$key]);
        }
    }

    $content = implode("\n", $outputLines) . "\n";
    $written = @file_put_contents($path, $content, LOCK_EX);
    if ($written === false) {
        return false;
    }

    @chmod($path, 0640);

    foreach ($updates as $key => $val) {
        $strVal = (string)$val;
        $_ENV[$key] = $strVal;
        $_SERVER[$key] = $strVal;
        @putenv($key . '=' . $strVal);
    }

    return true;
}

$envValues = loadEnvFileValues($envFile);

$getVal = static function (string $key, $default = null) use ($envValues) {
    if (array_key_exists($key, $envValues) && $envValues[$key] !== '') {
        return $envValues[$key];
    }
    if (function_exists('env')) {
        $fromHelper = env($key, null);
        if ($fromHelper !== null && $fromHelper !== '') {
            return $fromHelper;
        }
    }
    return $default;
};

$rawEnabled = $getVal('MAIL_ENABLED', null);
if ($rawEnabled === null) {
    $enabledDefault = !empty($getVal('MAIL_HOST', ''));
} else {
    $enabledDefault = in_array(strtolower((string)$rawEnabled), ['1', 'true', 'yes', 'on'], true);
}

$smtp = [
    'enabled'    => $enabledDefault,
    'host'       => (string)$getVal('MAIL_HOST', ''),
    'port'       => (int)$getVal('MAIL_PORT', 587),
    'encryption' => strtolower((string)$getVal('MAIL_ENCRYPTION', 'tls')),
    'username'   => (string)$getVal('MAIL_USERNAME', ''),
    'password'   => (string)$getVal('MAIL_PASSWORD', ''),
    'from_email' => (string)$getVal('MAIL_FROM_ADDRESS', 'noreply@example.com'),
    'from_name'  => (string)$getVal('MAIL_FROM_NAME', 'ByteHRMS'),
];

$error   = '';
$success = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verifyCsrf();

    $action = $_POST['action'] ?? 'save';

    if ($action === 'save') {
        $enabled    = isset($_POST['enabled']);
        $host       = trim($_POST['host'] ?? '');
        $port       = filter_input(INPUT_POST, 'port', FILTER_VALIDATE_INT) ?: 587;
        $encryption = strtolower(trim($_POST['encryption'] ?? 'tls'));
        $username   = trim($_POST['username'] ?? '');
        $newPass    = $_POST['password'] ?? '';
        $clearPass  = isset($_POST['clear_password']);
        $fromEmail  = trim($_POST['from_email'] ?? '');
        $fromName   = trim($_POST['from_name'] ?? 'ByteHRMS');

        if (!in_array($encryption, ['tls', 'ssl', 'none'], true)) {
            $encryption = 'tls';
        }

        if ($clearPass) {
            $password = '';
        } elseif ($newPass !== '') {
            $password = $newPass;
        } else {
            $password = $smtp['password'] ?? '';
        }

        if ($enabled && ($host === '' || $fromEmail === '')) {
            $error = 'Outgoing Mail Server and Sender Email are required when email notifications are enabled.';
        } elseif ($fromEmail !== '' && !filter_var($fromEmail, FILTER_VALIDATE_EMAIL)) {
            $error = 'Please enter a valid Sender Email address.';
        } else {
            $updatedSmtp = [
                'enabled'    => $enabled,
                'host'       => $host,
                'port'       => $port,
                'encryption' => $encryption,
                'username'   => $username,
                'password'   => $password,
                'from_email' => $fromEmail,
                'from_name'  => $fromName !== '' ? $fromName : 'ByteHRMS',
            ];

            $envUpdates = [
                'MAIL_ENABLED'      => $enabled ? 'true' : 'false',
                'MAIL_HOST'         => $host,
                'MAIL_PORT'         => (string)$port,
                'MAIL_ENCRYPTION'   => $encryption,
                'MAIL_USERNAME'     => $username,
                'MAIL_PASSWORD'     => $password,
                'MAIL_FROM_ADDRESS' => $fromEmail,
                'MAIL_FROM_NAME'    => $updatedSmtp['from_name'],
            ];

            if (writeEnvFileValues($envFile, $envUpdates)) {
                $oldAudit = $smtp;
                $oldAudit['password'] = !empty($smtp['password']) ? '********' : '';
                $newAudit = $updatedSmtp;
                $newAudit['password'] = !empty($updatedSmtp['password']) ? '********' : '';

                logAudit(
                    $pdo,
                    'settings.smtp_updated',
                    'settings',
                    null,
                    'Updated email server settings (' . ($host !== '' ? $host . ':' . $port : 'disabled') . ')',
                    $oldAudit,
                    $newAudit
                );

                $smtp    = $updatedSmtp;
                $success = 'Email settings saved successfully.';
            } else {
                $error = 'Unable to save email settings. Please check server file permissions.';
            }
        }
    } elseif ($action === 'send_test') {
        $testTo = trim($_POST['test_email'] ?? '');
        if (!filter_var($testTo, FILTER_VALIDATE_EMAIL)) {
            $error = 'Please enter a valid recipient email address for the test message.';
        } else {
            $mailerFile = __DIR__ . '/../includes/schedule_mailer.php';
            if (file_exists($mailerFile)) {
                require_once $mailerFile;
            }

            if (function_exists('sendSystemEmail')) {
                $sent = sendSystemEmail(
                    $testTo,
                    'ByteHRMS Test Email',
                    "This is a test email confirming that your outgoing mail settings are working properly.\n\nSent at: " . date('Y-m-d H:i:s')
                );
                if ($sent) {
                    logAudit(
                        $pdo,
                        'settings.smtp_test_sent',
                        'settings',
                        null,
                        'Sent test email to ' . $testTo,
                        null,
                        ['recipient' => $testTo]
                    );
                    $success = 'Test email sent to ' . htmlspecialchars($testTo) . '.';
                } else {
                    $error = 'Test email failed to send. Please check your mail server, port, security setting, and login details.';
                }
            } else {
                $headers = 'From: ' . ($smtp['from_name'] ?? 'ByteHRMS') . ' <' . ($smtp['from_email'] ?? 'noreply@example.com') . ">\r\n";
                if (@mail($testTo, 'ByteHRMS Test Email', 'Test message sent at ' . date('Y-m-d H:i:s'), $headers)) {
                    logAudit(
                        $pdo,
                        'settings.smtp_test_sent',
                        'settings',
                        null,
                        'Sent test email to ' . $testTo,
                        null,
                        ['recipient' => $testTo]
                    );
                    $success = 'Test email sent to ' . htmlspecialchars($testTo) . '.';
                } else {
                    $error = 'Test email failed to send. Please check your outgoing mail configuration and server mail setup.';
                }
            }
        }
    }
}

$pageTitle = 'Email & Mail Server Settings';
require_once __DIR__ . '/../includes/header.php';
?>

<div class="settings-page">
    <div class="page-header">
        <div>
            <h2>Email &amp; Mail Server Settings</h2>
            <p class="page-subtitle">Configure how emails are sent for weekly schedules and team notifications.</p>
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

            <!-- Mail Server Configuration Form -->
            <div class="card">
                <div class="card-head">
                    <h3>Outgoing Mail Server</h3>
                </div>

                <form method="POST" action="smtp_settings.php" class="settings-form">
                    <?= csrfField() ?>
                    <input type="hidden" name="action" value="save">

                    <label class="choice-card <?= !empty($smtp['enabled']) ? 'is-selected' : '' ?>">
                        <input type="checkbox" name="enabled" value="1" <?= !empty($smtp['enabled']) ? 'checked' : '' ?>>
                        <span class="choice-card-body">
                            <strong class="choice-card-title">Enable Outgoing Email Notifications</strong>
                            <span class="choice-card-desc">Allow the system to deliver weekly schedules, alerts, and test messages.</span>
                        </span>
                    </label>

                    <div class="smtp-server-grid">
                        <div class="field-group">
                            <label for="host" class="field-label">Mail Server Host *</label>
                            <input type="text" id="host" name="host" value="<?= htmlspecialchars($smtp['host'] ?? '') ?>" placeholder="e.g. smtp.gmail.com or smtp.office365.com" class="field-control">
                        </div>
                        <div class="field-group">
                            <label for="port" class="field-label">Port *</label>
                            <input type="number" id="port" name="port" min="1" max="65535" value="<?= (int)($smtp['port'] ?? 587) ?>" class="field-control">
                        </div>
                        <div class="field-group">
                            <label for="encryption" class="field-label">Connection Security</label>
                            <select id="encryption" name="encryption" class="field-control">
                                <option value="tls" <?= ($smtp['encryption'] ?? 'tls') === 'tls' ? 'selected' : '' ?>>STARTTLS (Port 587)</option>
                                <option value="ssl" <?= ($smtp['encryption'] ?? '') === 'ssl' ? 'selected' : '' ?>>SSL / TLS (Port 465)</option>
                                <option value="none" <?= ($smtp['encryption'] ?? '') === 'none' ? 'selected' : '' ?>>None (Port 25)</option>
                            </select>
                        </div>
                    </div>

                    <div class="settings-two-col">
                        <div class="field-group">
                            <label for="username" class="field-label">Account Username</label>
                            <input type="text" id="username" name="username" autocomplete="off" value="<?= htmlspecialchars($smtp['username'] ?? '') ?>" placeholder="e.g. notifications@company.com" class="field-control">
                        </div>
                        <div class="field-group">
                            <label for="password" class="field-label">Password or App Password</label>
                            <input type="password" id="password" name="password" autocomplete="new-password" placeholder="<?= !empty($smtp['password']) ? '•••••••• (leave blank to keep current)' : 'Enter password' ?>" class="field-control">
                            <?php if (!empty($smtp['password'])): ?>
                                <label class="smtp-clear-pass">
                                    <input type="checkbox" name="clear_password" value="1">
                                    <span>Clear saved password</span>
                                </label>
                            <?php endif; ?>
                        </div>
                    </div>

                    <div class="settings-two-col">
                        <div class="field-group">
                            <label for="from_email" class="field-label">Sender Email Address *</label>
                            <input type="email" id="from_email" name="from_email" value="<?= htmlspecialchars($smtp['from_email'] ?? '') ?>" placeholder="e.g. noreply@company.com" class="field-control">
                        </div>
                        <div class="field-group">
                            <label for="from_name" class="field-label">Sender Name</label>
                            <input type="text" id="from_name" name="from_name" value="<?= htmlspecialchars($smtp['from_name'] ?? 'ByteHRMS') ?>" placeholder="e.g. ByteHRMS Scheduling" class="field-control">
                        </div>
                    </div>

                    <div class="settings-form-actions">
                        <button type="submit" class="btn">Save Email Settings</button>
                    </div>
                </form>
            </div>

            <!-- Send Test Email Card -->
            <div class="card">
                <div class="card-head">
                    <h3>Send Test Email</h3>
                </div>
                <p class="account-section-desc">Save your settings first, then send a test email to confirm everything is working.</p>
                <form method="POST" action="smtp_settings.php" class="smtp-test-form">
                    <?= csrfField() ?>
                    <input type="hidden" name="action" value="send_test">
                    <div class="field-group smtp-test-field">
                        <label for="test_email" class="field-label">Recipient Email Address</label>
                        <input type="email" id="test_email" name="test_email" required placeholder="you@company.com" class="field-control">
                    </div>
                    <button type="submit" class="btn btn--secondary">Send Test Email</button>
                </form>
            </div>
        </main>
    </div>
</div>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>
