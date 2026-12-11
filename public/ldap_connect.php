<?php
// public/ldap_connect.php - Manage & Test LDAP Server Settings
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

$configFile = __DIR__ . '/../config/ldap.php';

if (file_exists($configFile)) {
    $config = require $configFile;
} else {
    $config = [
        'host'              => 'ldap://10.0.0.2/24',
        'port'              => 389,
        'bind_dn'           => 'uid=ldap-join,cn=users,dc=company,dc=com',
        'bind_pass'         => '',
        'base_dn'           => 'dc=company,dc=com',
        'user_filter'       => '(&(objectClass=person)(memberOf=cn=users,cn=groups,dc=comapny,dc=com))',
        'attr_map'          => [
            'username'   => 'uid',
            'first_name' => 'givenname',
            'last_name'  => 'sn',
            'email'      => 'mail',
            'phone'      => 'telephonenumber',
            'guid'       => 'entryuuid',
        ],
        'default_role_name' => 'employee'
    ];
}

$previousConfig = $config;

$error   = '';
$success = '';
$testLog = [];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verifyCsrf();

    $action = $_POST['action'] ?? '';

    $host        = trim($_POST['host'] ?? '');
    $port        = (int)($_POST['port'] ?? 389);
    $bindDn      = trim($_POST['bind_dn'] ?? '');
    $bindPass    = $_POST['bind_pass'] ?? '';
    $baseDn      = trim($_POST['base_dn'] ?? '');
    $userFilter  = trim($_POST['user_filter'] ?? '');
    $defaultRole = trim($_POST['default_role_name'] ?? 'employee');

    $attrUsername  = trim($_POST['attr_username'] ?? 'uid');
    $attrFirstName = trim($_POST['attr_first_name'] ?? 'givenname');
    $attrLastName  = trim($_POST['attr_last_name'] ?? 'sn');
    $attrEmail     = trim($_POST['attr_email'] ?? 'mailprimaryaddress');
    $attrPhone     = trim($_POST['attr_phone'] ?? 'telephonenumber');
    $attrGuid      = trim($_POST['attr_guid'] ?? 'entryuuid');

    $newConfig = [
        'host'         => $host,
        'port'         => $port,
        'bind_dn'      => $bindDn,
        'bind_pass'    => $bindPass,
        'base_dn'      => $baseDn,
        'user_filter'  => $userFilter,
        'attr_map'     => [
            'username'   => $attrUsername,
            'first_name' => $attrFirstName,
            'last_name'  => $attrLastName,
            'email'      => $attrEmail,
            'phone'      => $attrPhone,
            'guid'       => $attrGuid,
        ],
        'default_role_name' => $defaultRole
    ];

    $config = $newConfig;

    if ($action === 'test_connection' || $action === 'save_config') {
        if (!extension_loaded('ldap')) {
            $error = 'PHP LDAP extension (`ext-ldap`) is not installed or enabled on this server.';
        } else {
            putenv('LDAPTLS_REQCERT=never');

            $ldapConn = @ldap_connect($host, $port);
            if ($ldapConn) {
                ldap_set_option($ldapConn, LDAP_OPT_PROTOCOL_VERSION, 3);
                ldap_set_option($ldapConn, LDAP_OPT_REFERRALS, 0);

                if (strpos($host, 'ldaps://') === false) {
                    if (@ldap_start_tls($ldapConn)) {
                        $testLog[] = "INFO: Successfully initiated StartTLS encryption.";
                    } else {
                        $testLog[] = "WARNING: StartTLS initiation failed/skipped: " . ldap_error($ldapConn);
                    }
                }

                $bind = @ldap_bind($ldapConn, $bindDn, $bindPass);
                if ($bind) {
                    $testLog[] = "SUCCESS: Authenticated (bound) successfully to {$host}:{$port}";

                    $search = @ldap_search($ldapConn, $baseDn, $userFilter);
                    if ($search) {
                        $entries = ldap_get_entries($ldapConn, $search);
                        $count = $entries['count'] ?? 0;
                        $testLog[] = "SUCCESS: Search query executed. Found {$count} matching LDAP user record(s).";
                    } else {
                        $testLog[] = "WARNING: Search query failed with error: " . ldap_error($ldapConn);
                    }
                    ldap_unbind($ldapConn);
                } else {
                    $error = 'LDAP Bind Failed: ' . ldap_error($ldapConn);
                    $testLog[] = "ERROR: " . $error;
                }
            } else {
                $error = "Could not connect to LDAP host {$host}:{$port}";
                $testLog[] = "ERROR: " . $error;
            }
        }

        if ($action === 'test_connection') {
            logAudit(
                $pdo,
                'ldap.connection_tested',
                'ldap',
                null,
                'Tested LDAP connection to ' . $host . ':' . $port . (empty($error) ? ' (succeeded)' : ' (failed)'),
                null,
                [
                    'host'    => $host,
                    'port'    => $port,
                    'base_dn' => $baseDn,
                    'success' => empty($error),
                ]
            );
        }
    }

    if ($action === 'save_config' && empty($error)) {
        $exportCode = "<?php\n// config/ldap.php - LDAP Connection & Directory Settings\n\nreturn " . var_export($newConfig, true) . ";\n";

        if (@file_put_contents($configFile, $exportCode) !== false) {
            $oldAudit = $previousConfig;
            $oldAudit['bind_pass'] = !empty($previousConfig['bind_pass']) ? '********' : '';

            $newAudit = $newConfig;
            $newAudit['bind_pass'] = !empty($newConfig['bind_pass']) ? '********' : '';

            logAudit(
                $pdo,
                'ldap.config_updated',
                'ldap',
                null,
                'Updated LDAP directory configuration (' . $host . ':' . $port . ')',
                $oldAudit,
                $newAudit
            );

            $success = 'LDAP configuration updated and saved successfully!';
        } else {
            $error = 'Failed to write to file `config/ldap.php`. Please verify server directory write permissions.';
        }
    }
}

$pageTitle = 'LDAP Connection Settings';
require_once __DIR__ . '/../includes/header.php';
?>

<div class="settings-page">
    <div class="page-header">
        <div>
            <h2>LDAP Connection &amp; Directory Settings</h2>
            <p class="page-subtitle">Configure Active Directory / OpenLDAP parameters and attribute mappings.</p>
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
                <form method="POST" action="ldap_connect.php" class="settings-form">
                    <?= csrfField() ?>

                    <h3 class="ldap-section-heading">Server &amp; Authentication Details</h3>
                    <div class="settings-two-col">
                        <div class="field-group">
                            <label for="host" class="field-label">LDAP Host / Connection URI *</label>
                            <input type="text" id="host" name="host" required value="<?= htmlspecialchars($config['host'] ?? '') ?>" placeholder="e.g. ldap://192.168.100.27" class="field-control">
                        </div>
                        <div class="field-group">
                            <label for="port" class="field-label">Port *</label>
                            <input type="number" id="port" name="port" required value="<?= htmlspecialchars((string)($config['port'] ?? 389)) ?>" class="field-control">
                        </div>
                    </div>

                    <div class="settings-two-col">
                        <div class="field-group">
                            <label for="bind_dn" class="field-label">Bind DN (Service Account) *</label>
                            <input type="text" id="bind_dn" name="bind_dn" required value="<?= htmlspecialchars($config['bind_dn'] ?? '') ?>" placeholder="e.g. uid=ldap-join,cn=users,dc=domain,dc=net" class="field-control">
                        </div>
                        <div class="field-group">
                            <label for="bind_pass" class="field-label">Bind Password *</label>
                            <input type="password" id="bind_pass" name="bind_pass" required value="<?= htmlspecialchars($config['bind_pass'] ?? '') ?>" class="field-control">
                        </div>
                    </div>

                    <h3 class="ldap-section-heading">Directory Base &amp; Filters</h3>
                    <div class="settings-two-col">
                        <div class="field-group">
                            <label for="base_dn" class="field-label">Search Base DN *</label>
                            <input type="text" id="base_dn" name="base_dn" required value="<?= htmlspecialchars($config['base_dn'] ?? '') ?>" placeholder="e.g. dc=company,dc=com" class="field-control">
                        </div>
                        <div class="field-group">
                            <label for="default_role_name" class="field-label">Default System Role *</label>
                            <input type="text" id="default_role_name" name="default_role_name" required value="<?= htmlspecialchars($config['default_role_name'] ?? 'employee') ?>" class="field-control">
                        </div>
                    </div>

                    <div class="field-group">
                        <label for="user_filter" class="field-label">User Search Filter *</label>
                        <input type="text" id="user_filter" name="user_filter" required value="<?= htmlspecialchars($config['user_filter'] ?? '') ?>" class="field-control">
                    </div>

                    <h3 class="ldap-section-heading">Attribute Mapping Configuration</h3>
                    <div class="settings-two-col">
                        <div class="field-group">
                            <label for="attr_username" class="field-label">Username Attribute</label>
                            <input type="text" id="attr_username" name="attr_username" value="<?= htmlspecialchars($config['attr_map']['username'] ?? 'uid') ?>" class="field-control">
                        </div>
                        <div class="field-group">
                            <label for="attr_email" class="field-label">Email Attribute</label>
                            <input type="text" id="attr_email" name="attr_email" value="<?= htmlspecialchars($config['attr_map']['email'] ?? 'mailprimaryaddress') ?>" class="field-control">
                        </div>
                    </div>

                    <div class="settings-two-col">
                        <div class="field-group">
                            <label for="attr_first_name" class="field-label">First Name Attribute</label>
                            <input type="text" id="attr_first_name" name="attr_first_name" value="<?= htmlspecialchars($config['attr_map']['first_name'] ?? 'givenname') ?>" class="field-control">
                        </div>
                        <div class="field-group">
                            <label for="attr_last_name" class="field-label">Last Name Attribute</label>
                            <input type="text" id="attr_last_name" name="attr_last_name" value="<?= htmlspecialchars($config['attr_map']['last_name'] ?? 'sn') ?>" class="field-control">
                        </div>
                    </div>

                    <div class="settings-two-col">
                        <div class="field-group">
                            <label for="attr_phone" class="field-label">Phone Attribute</label>
                            <input type="text" id="attr_phone" name="attr_phone" value="<?= htmlspecialchars($config['attr_map']['phone'] ?? 'telephonenumber') ?>" class="field-control">
                        </div>
                        <div class="field-group">
                            <label for="attr_guid" class="field-label">GUID / UUID Attribute</label>
                            <input type="text" id="attr_guid" name="attr_guid" value="<?= htmlspecialchars($config['attr_map']['guid'] ?? 'entryuuid') ?>" class="field-control">
                        </div>
                    </div>

                    <div class="ldap-actions">
                        <button type="submit" name="action" value="test_connection" class="btn btn--secondary">Test LDAP Connection</button>
                        <button type="submit" name="action" value="save_config" class="btn">Save Settings to config/ldap.php</button>
                    </div>
                </form>
            </div>

            <?php if (!empty($testLog)): ?>
                <div class="card">
                    <div class="card-head">
                        <h3>Diagnostic Test Output</h3>
                    </div>
                    <div class="console-log-box console-log-box--success">
                        <?php foreach ($testLog as $log): ?>
                            <div>&gt; <?= htmlspecialchars($log) ?></div>
                        <?php endforeach; ?>
                    </div>
                </div>
            <?php endif; ?>
        </main>
    </div>
</div>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>
