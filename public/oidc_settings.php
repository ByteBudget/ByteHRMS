<?php
// public/oidc_settings.php - Admin OpenID Connect (OIDC) Single Sign-On Configuration

declare(strict_types=1);

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/oidc.php';

requireLogin();

if (!hasRole('admin')) {
    http_response_code(403);
    $pageTitle = 'Access Denied - HR Management System';
    require_once __DIR__ . '/../includes/header.php';
    echo '<div class="alert-box alert-box--error">Access denied. Administrator privileges are required to manage OIDC SSO settings.</div>';
    require_once __DIR__ . '/../includes/footer.php';
    exit;
}

if (session_status() !== PHP_SESSION_ACTIVE) {
    session_start();
}

if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

$settingsFile = __DIR__ . '/../config/oidc_settings.json';
$cfg = getOidcConfig();

// Fetch available role names for default role selector
$availableRoles = [];
if (isset($pdo) && ($pdo instanceof PDO)) {
    try {
        $roleRows = $pdo->query('SELECT role_name FROM roles ORDER BY role_name ASC')->fetchAll(PDO::FETCH_COLUMN);
        if (is_array($roleRows)) {
            $availableRoles = array_values(array_filter(array_map('strval', $roleRows)));
        }
    } catch (Throwable $e) {
        // Fallback if roles table query fails
    }
}
if (empty($availableRoles)) {
    $availableRoles = ['employee', 'manager', 'hr_specialist', 'admin'];
}

$statusMessage = '';
$errorMessage  = '';
$discoveryResult = null;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $postedCsrf = (string)($_POST['csrf_token'] ?? '');
    if ($postedCsrf === '' || !hash_equals((string)$_SESSION['csrf_token'], $postedCsrf)) {
        $errorMessage = 'Invalid security token. Please refresh the page and try again.';
    } else {
        $action = (string)($_POST['action'] ?? 'save');

        $enabled                 = isset($_POST['enabled']);
        $providerName            = trim((string)($_POST['provider_name'] ?? 'SSO (OIDC)'));
        $issuer                  = rtrim(trim((string)($_POST['issuer'] ?? '')), '/');
        $clientId                = trim((string)($_POST['client_id'] ?? ''));
        $clientSecretInput       = (string)($_POST['client_secret'] ?? '');
        $clientSecret            = $clientSecretInput !== '' ? $clientSecretInput : (string)$cfg['client_secret'];
        $redirectUri             = trim((string)($_POST['redirect_uri'] ?? ''));
        $scopesRaw               = trim((string)($_POST['scopes'] ?? 'openid profile email'));
        $authEndpoint            = trim((string)($_POST['authorization_endpoint'] ?? ''));
        $tokenEndpoint           = trim((string)($_POST['token_endpoint'] ?? ''));
        $userinfoEndpoint        = trim((string)($_POST['userinfo_endpoint'] ?? ''));
        $jwksUri                 = trim((string)($_POST['jwks_uri'] ?? ''));
        $endSessionEndpoint      = trim((string)($_POST['end_session_endpoint'] ?? ''));
        $autoProvisionUsers      = isset($_POST['auto_provision_users']);
        $allowLinkByEmail        = isset($_POST['allow_link_existing_by_email']);
        $allowLinkLdapAccounts   = isset($_POST['allow_link_ldap_accounts']);
        $defaultRole             = trim((string)($_POST['default_role'] ?? 'employee'));
        $groupsClaim             = trim((string)($_POST['groups_claim'] ?? 'groups'));
        $roleMapRaw              = trim((string)($_POST['role_map_json'] ?? ''));
        $syncRolesOnLogin        = isset($_POST['sync_roles_on_login']);
        $requireVerifiedEmail    = isset($_POST['require_verified_email']);
        $verifySsl               = isset($_POST['verify_ssl']);
        $httpTimeout             = (int)($_POST['http_timeout'] ?? 10);

        if ($providerName === '') {
            $providerName = 'SSO (OIDC)';
        }
        if ($httpTimeout < 3) {
            $httpTimeout = 3;
        } elseif ($httpTimeout > 60) {
            $httpTimeout = 60;
        }

        $scopes = preg_split('/[\s,]+/', $scopesRaw, -1, PREG_SPLIT_NO_EMPTY) ?: ['openid', 'profile', 'email'];
        if (!in_array('openid', $scopes, true)) {
            array_unshift($scopes, 'openid');
        }

        $roleMap = [];
        $roleMapValid = true;
        if ($roleMapRaw !== '') {
            $decodedRoleMap = json_decode($roleMapRaw, true);
            if (!is_array($decodedRoleMap)) {
                $roleMapValid = false;
                $errorMessage = 'Role Mapping JSON is invalid. Please provide a valid JSON object (e.g. {"hr-admins":"admin"}).';
            } else {
                foreach ($decodedRoleMap as $claimKey => $mappedRole) {
                    $k = trim((string)$claimKey);
                    $v = trim((string)$mappedRole);
                    if ($k !== '' && $v !== '') {
                        $roleMap[$k] = $v;
                    }
                }
            }
        }

        $nextCfg = [
            'enabled'                      => $enabled,
            'provider_name'                => $providerName,
            'issuer'                       => $issuer,
            'client_id'                    => $clientId,
            'client_secret'                => $clientSecret,
            'redirect_uri'                 => $redirectUri,
            'scopes'                       => array_values(array_unique($scopes)),
            'authorization_endpoint'       => $authEndpoint,
            'token_endpoint'               => $tokenEndpoint,
            'userinfo_endpoint'            => $userinfoEndpoint,
            'jwks_uri'                     => $jwksUri,
            'end_session_endpoint'         => $endSessionEndpoint,
            'auto_provision_users'         => $autoProvisionUsers,
            'allow_link_existing_by_email' => $allowLinkByEmail,
            'allow_link_ldap_accounts'     => $allowLinkLdapAccounts,
            'default_role'                 => $defaultRole !== '' ? $defaultRole : 'employee',
            'groups_claim'                 => $groupsClaim !== '' ? $groupsClaim : 'groups',
            'role_map'                     => $roleMap,
            'sync_roles_on_login'          => $syncRolesOnLogin,
            'require_verified_email'       => $requireVerifiedEmail,
            'verify_ssl'                   => $verifySsl,
            'http_timeout'                 => $httpTimeout,
        ];

        $cfg = $nextCfg;

        if ($action === 'discover') {
            try {
                if ($issuer === '') {
                    throw new RuntimeException('Enter an Issuer URL before running OIDC discovery.');
                }
                $discoveryResult = oidcDiscoverMetadata($nextCfg);
                $statusMessage = 'OIDC discovery succeeded for ' . $issuer . '.';
            } catch (Throwable $e) {
                $errorMessage = 'OIDC discovery failed: ' . $e->getMessage();
            }
        } elseif ($roleMapValid) {
            if ($enabled && ($issuer === '' || $clientId === '' || $redirectUri === '')) {
                $errorMessage = 'Issuer URL, Client ID, and Redirect URI are required when enabling OIDC SSO.';
            } else {
                $configDir = dirname($settingsFile);
                if (!is_dir($configDir)) {
                    @mkdir($configDir, 0750, true);
                }

                $encoded = json_encode($nextCfg, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
                if ($encoded === false || @file_put_contents($settingsFile, $encoded . PHP_EOL, LOCK_EX) === false) {
                    $errorMessage = 'Unable to write config/oidc_settings.json. Check directory permissions on config/.';
                } else {
                    @chmod($settingsFile, 0640);
                    $statusMessage = 'OIDC SSO settings saved.';
                    if (isset($pdo) && ($pdo instanceof PDO) && function_exists('logAudit')) {
                        logAudit(
                            $pdo,
                            'settings.oidc_updated',
                            'settings',
                            null,
                            'Updated OIDC SSO configuration (enabled: ' . ($enabled ? 'yes' : 'no') . ')',
                            null,
                            [
                                'enabled'               => $enabled,
                                'issuer'                => $issuer,
                                'auto_provision_users'  => $autoProvisionUsers,
                                'allow_link_by_email'   => $allowLinkByEmail,
                                'allow_link_ldap'       => $allowLinkLdapAccounts,
                            ]
                        );
                    }
                }
            }
        }
    }
}

$oidcReady = oidcIsConfigured($cfg);
$scopesText = implode(' ', (array)($cfg['scopes'] ?? ['openid', 'profile', 'email']));
$roleMapJsonText = !empty($cfg['role_map'])
    ? (string)json_encode($cfg['role_map'], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)
    : '{}';

$pageTitle = 'OIDC SSO Settings - HR Management System';
require_once __DIR__ . '/../includes/header.php';
?>

<div class="page-header">
    <div>
        <h1 class="page-title">OIDC SSO Settings</h1>
        <p class="page-subtitle">Configure OpenID Connect Single Sign-On alongside existing local and LDAP authentication.</p>
    </div>
    <div>
        <span class="status-badge <?= $oidcReady ? 'status-badge--active' : 'status-badge--inactive' ?>">
            <?= $oidcReady ? 'OIDC Active' : 'OIDC Inactive' ?>
        </span>
    </div>
</div>

<?php require_once __DIR__ . '/../includes/settings_sidebar.php'; ?>

<?php if ($statusMessage !== ''): ?>
    <div class="alert-box alert-box--success"><?= htmlspecialchars($statusMessage) ?></div>
<?php endif; ?>

<?php if ($errorMessage !== ''): ?>
    <div class="alert-box alert-box--error"><?= htmlspecialchars($errorMessage) ?></div>
<?php endif; ?>

<?php if (is_array($discoveryResult)): ?>
    <div class="card section-gap">
        <h2 class="section-title">Discovered Provider Metadata</h2>
        <div class="console-log-box console-log-box--success"><?= htmlspecialchars((string)json_encode($discoveryResult, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)) ?></div>
    </div>
<?php endif; ?>

<form method="POST" action="oidc_settings.php" class="card section-gap">
    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars((string)$_SESSION['csrf_token']) ?>">

    <h2 class="section-title">Provider &amp; Client Settings</h2>
    <p class="account-section-desc">LDAP authentication and directory sync remain separate and unaffected by these settings.</p>

    <div class="field-group">
        <label class="checkbox-label">
            <input type="checkbox" name="enabled" value="1" <?= !empty($cfg['enabled']) ? 'checked' : '' ?>>
            <span>Enable OIDC Single Sign-On button on login page</span>
        </label>
    </div>

    <div class="account-narrow-stack">
        <div class="field-group">
            <label for="provider_name" class="field-label">Button / Provider Label</label>
            <input type="text" id="provider_name" name="provider_name" value="<?= htmlspecialchars((string)$cfg['provider_name']) ?>" class="field-control" placeholder="SSO (OIDC)">
        </div>

        <div class="field-group">
            <label for="issuer" class="field-label">Issuer URL</label>
            <input type="url" id="issuer" name="issuer" value="<?= htmlspecialchars((string)$cfg['issuer']) ?>" class="field-control" placeholder="https://accounts.example.com">
            <div class="field-hint">Base URL used for <code>/.well-known/openid-configuration</code> discovery and <code>iss</code> claim validation.</div>
        </div>

        <div class="field-group">
            <label for="client_id" class="field-label">Client ID</label>
            <input type="text" id="client_id" name="client_id" value="<?= htmlspecialchars((string)$cfg['client_id']) ?>" class="field-control" autocomplete="off">
        </div>

        <div class="field-group">
            <label for="client_secret" class="field-label">Client Secret</label>
            <input type="password" id="client_secret" name="client_secret" value="" class="field-control" autocomplete="new-password" placeholder="<?= $cfg['client_secret'] !== '' ? 'Saved (enter new value to replace)' : 'Enter client secret' ?>">
        </div>

        <div class="field-group">
            <label for="redirect_uri" class="field-label">Redirect URI (Callback URL)</label>
            <input type="url" id="redirect_uri" name="redirect_uri" value="<?= htmlspecialchars((string)$cfg['redirect_uri']) ?>" class="field-control" placeholder="https://eleos.homedataroom.com/oidc_callback.php">
        </div>

        <div class="field-group">
            <label for="scopes" class="field-label">Scopes</label>
            <input type="text" id="scopes" name="scopes" value="<?= htmlspecialchars($scopesText) ?>" class="field-control">
            <div class="field-hint">Space- or comma-separated; <code>openid</code> is always included.</div>
        </div>
    </div>

    <div class="sidebar-divider"></div>
    <h2 class="section-title">Optional Endpoint Overrides</h2>
    <p class="account-section-desc">Leave blank to use endpoints discovered from the Issuer URL automatically.</p>

    <div class="account-narrow-stack">
        <div class="field-group">
            <label for="authorization_endpoint" class="field-label">Authorization Endpoint</label>
            <input type="url" id="authorization_endpoint" name="authorization_endpoint" value="<?= htmlspecialchars((string)$cfg['authorization_endpoint']) ?>" class="field-control">
        </div>

        <div class="field-group">
            <label for="token_endpoint" class="field-label">Token Endpoint</label>
            <input type="url" id="token_endpoint" name="token_endpoint" value="<?= htmlspecialchars((string)$cfg['token_endpoint']) ?>" class="field-control">
        </div>

        <div class="field-group">
            <label for="userinfo_endpoint" class="field-label">UserInfo Endpoint</label>
            <input type="url" id="userinfo_endpoint" name="userinfo_endpoint" value="<?= htmlspecialchars((string)$cfg['userinfo_endpoint']) ?>" class="field-control">
        </div>

        <div class="field-group">
            <label for="jwks_uri" class="field-label">JWKS URI</label>
            <input type="url" id="jwks_uri" name="jwks_uri" value="<?= htmlspecialchars((string)$cfg['jwks_uri']) ?>" class="field-control">
        </div>

        <div class="field-group">
            <label for="end_session_endpoint" class="field-label">End Session Endpoint</label>
            <input type="url" id="end_session_endpoint" name="end_session_endpoint" value="<?= htmlspecialchars((string)$cfg['end_session_endpoint']) ?>" class="field-control">
        </div>
    </div>

    <div class="sidebar-divider"></div>
    <h2 class="section-title">Account Linking, Provisioning &amp; Roles</h2>

    <div class="field-group">
        <label class="checkbox-label">
            <input type="checkbox" name="auto_provision_users" value="1" <?= !empty($cfg['auto_provision_users']) ? 'checked' : '' ?>>
            <span>Automatically provision new SSO users when no matching account exists</span>
        </label>
    </div>

    <div class="field-group">
        <label class="checkbox-label">
            <input type="checkbox" name="allow_link_existing_by_email" value="1" <?= !empty($cfg['allow_link_existing_by_email']) ? 'checked' : '' ?>>
            <span>Link unlinked OIDC logins to existing accounts with a matching verified email</span>
        </label>
    </div>

    <div class="field-group">
        <label class="checkbox-label">
            <input type="checkbox" name="allow_link_ldap_accounts" value="1" <?= !empty($cfg['allow_link_ldap_accounts']) ? 'checked' : '' ?>>
            <span>Allow linking OIDC identities onto LDAP-managed accounts (keep unchecked to preserve LDAP-only sign-in)</span>
        </label>
    </div>

    <div class="field-group">
        <label class="checkbox-label">
            <input type="checkbox" name="require_verified_email" value="1" <?= !empty($cfg['require_verified_email']) ? 'checked' : '' ?>>
            <span>Require <code>email_verified = true</code> when matching or provisioning by email</span>
        </label>
    </div>

    <div class="field-group">
        <label class="checkbox-label">
            <input type="checkbox" name="sync_roles_on_login" value="1" <?= !empty($cfg['sync_roles_on_login']) ? 'checked' : '' ?>>
            <span>Re-sync mapped roles on every OIDC login</span>
        </label>
    </div>

    <div class="account-narrow-stack">
        <div class="field-group">
            <label for="default_role" class="field-label">Default Role for New / Unmapped SSO Users</label>
            <select id="default_role" name="default_role" class="field-control">
                <?php foreach ($availableRoles as $roleOpt): ?>
                    <option value="<?= htmlspecialchars($roleOpt) ?>" <?= ((string)$cfg['default_role'] === $roleOpt) ? 'selected' : '' ?>>
                        <?= htmlspecialchars($roleOpt) ?>
                    </option>
                <?php endforeach; ?>
            </select>
        </div>

        <div class="field-group">
            <label for="groups_claim" class="field-label">Groups / Roles Claim Name</label>
            <input type="text" id="groups_claim" name="groups_claim" value="<?= htmlspecialchars((string)$cfg['groups_claim']) ?>" class="field-control" placeholder="groups">
        </div>

        <div class="field-group">
            <label for="role_map_json" class="field-label">Claim Group-to-Role Map (JSON)</label>
            <textarea id="role_map_json" name="role_map_json" rows="4" class="field-control"><?= htmlspecialchars($roleMapJsonText) ?></textarea>
        </div>
    </div>

    <div class="sidebar-divider"></div>
    <h2 class="section-title">Transport &amp; Timeout</h2>

    <div class="field-group">
        <label class="checkbox-label">
            <input type="checkbox" name="verify_ssl" value="1" <?= !empty($cfg['verify_ssl']) ? 'checked' : '' ?>>
            <span>Verify TLS/SSL certificates on OIDC HTTP requests</span>
        </label>
    </div>

    <div class="account-narrow-stack">
        <div class="field-group">
            <label for="http_timeout" class="field-label">HTTP Request Timeout (seconds)</label>
            <input type="number" id="http_timeout" name="http_timeout" min="3" max="60" value="<?= (int)$cfg['http_timeout'] ?>" class="field-control">
        </div>
    </div>

    <div class="section-gap ldap-actions">
        <button type="submit" name="action" value="save" class="btn">Save OIDC Settings</button>
        <button type="submit" name="action" value="discover" class="btn btn--secondary">Test OIDC Discovery</button>
    </div>
</form>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>
