<?php
// includes/auth.php - Session Guard, Permission Helpers, CSRF & Field Encryption
if (session_status() === PHP_SESSION_NONE) {
    $isHttps = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
               || (($_SERVER['SERVER_PORT'] ?? 80) == 443);

    session_set_cookie_params([
        'lifetime' => 0,
        'path'     => '/',
        'httponly' => true,
        'secure'   => $isHttps,
        'samesite' => 'Lax',
    ]);
    session_start();
}

require_once __DIR__ . '/../config/db.php';

function requireLogin() {
    if (!isset($_SESSION['user_id'])) {
        header('Location: login.php');
        exit;
    }
}

function hasRole($roleName) {
    $userRoles = $_SESSION['roles'] ?? [];
    return in_array($roleName, $userRoles, true);
}

function hasPermission($pdo, $permissionCode) {
    if (!isset($_SESSION['user_id'])) {
        return false;
    }
    if (hasRole('admin')) {
        return true;
    }

    $stmt = $pdo->prepare('
        SELECT COUNT(*) 
        FROM user_account_roles uar
        JOIN role_permissions rp ON uar.role_id = rp.role_id
        JOIN permissions p ON rp.permission_id = p.permission_id
        WHERE uar.user_id = :user_id AND p.permission_code = :code
    ');
    $stmt->execute([
        'user_id' => $_SESSION['user_id'],
        'code'    => $permissionCode
    ]);

    return (bool) $stmt->fetchColumn();
}

/**
 * Generates an HMAC-SHA256 CSRF token tied to the current session and APP_KEY.
 */
function getCsrfToken(): string
{
    $secret = (string) env('APP_KEY', '');
    if ($secret === '') {
        throw new RuntimeException('APP_KEY is not configured in .env; cannot generate CSRF token.');
    }

    if (session_status() === PHP_SESSION_NONE) {
        session_start();
    }

    return hash_hmac('sha256', 'csrf:' . session_id(), $secret);
}

/**
 * Outputs a hidden CSRF input field for HTML <form method="POST"> blocks.
 */
function csrfField(): string
{
    $token = htmlspecialchars(getCsrfToken(), ENT_QUOTES, 'UTF-8');
    return '<input type="hidden" name="csrf_token" value="' . $token . '">';
}

/**
 * Verifies the submitted CSRF token using constant-time comparison.
 */
function verifyCsrf(): void
{
    $submitted = $_POST['csrf_token'] ?? $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '';

    if (!is_string($submitted) || $submitted === '' || !hash_equals(getCsrfToken(), $submitted)) {
        http_response_code(403);
        exit('Invalid or expired security token (CSRF verification failed). Please go back, refresh the page, and try again.');
    }
}

/**
 * Derives a 256-bit binary encryption key from APP_KEY.
 */
function getEncryptionKey(): string
{
    $secret = (string) env('APP_KEY', '');
    if ($secret === '') {
        throw new RuntimeException('APP_KEY is missing in .env; cannot encrypt or decrypt data.');
    }

    return hash('sha256', 'db-encryption:' . $secret, true);
}

/**
 * Encrypts sensitive plaintext using AES-256-GCM before storing in MariaDB.
 */
function encryptField(?string $plaintext): ?string
{
    if ($plaintext === null || $plaintext === '') {
        return $plaintext;
    }

    $key    = getEncryptionKey();
    $iv     = random_bytes(12);
    $tag    = '';
    $cipher = openssl_encrypt($plaintext, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag);

    if ($cipher === false) {
        throw new RuntimeException('Encryption failed.');
    }

    return 'enc:v1:' . base64_encode($iv . $tag . $cipher);
}

/**
 * Decrypts AES-256-GCM values read from MariaDB (safely passes through legacy plaintext).
 */
function decryptField(?string $stored): ?string
{
    if ($stored === null || $stored === '' || !str_starts_with($stored, 'enc:v1:')) {
        return $stored;
    }

    $raw = base64_decode(substr($stored, 7), true);
    if ($raw === false || strlen($raw) < 28) {
        return '[Decryption Error]';
    }

    $iv     = substr($raw, 0, 12);
    $tag    = substr($raw, 12, 16);
    $cipher = substr($raw, 28);

    $plaintext = openssl_decrypt($cipher, 'aes-256-gcm', getEncryptionKey(), OPENSSL_RAW_DATA, $iv, $tag);

    return $plaintext === false ? '[Decryption Error]' : $plaintext;
}

/**
 * Authenticates user credentials directly against the configured LDAP server
 */
function authenticateLdapUser($username, $password) {
    if (empty($password)) return false;
    
    $config = require __DIR__ . '/../config/ldap.php';
    putenv('LDAPTLS_REQCERT=never');
    
    $ldapConn = @ldap_connect($config['host'], $config['port']);
    if (!$ldapConn) return false;

    ldap_set_option($ldapConn, LDAP_OPT_PROTOCOL_VERSION, 3);
    ldap_set_option($ldapConn, LDAP_OPT_REFERRALS, 0);

    if (strpos($config['host'], 'ldaps://') === false) {
        @ldap_start_tls($ldapConn);
    }

    $serviceBind = @ldap_bind($ldapConn, $config['bind_dn'], $config['bind_pass']);
    if (!$serviceBind) return false;

    $usernameAttr = $config['attr_map']['username'] ?? 'uid';
    $filter = "(" . $usernameAttr . "=" . ldap_escape($username, "", LDAP_ESCAPE_FILTER) . ")";
    $search = @ldap_search($ldapConn, $config['base_dn'], $filter);
    
    if ($search) {
        $entries = ldap_get_entries($ldapConn, $search);
        if (($entries['count'] ?? 0) > 0) {
            $userDn = $entries[0]['dn'];
            $userBind = @ldap_bind($ldapConn, $userDn, $password);
            ldap_unbind($ldapConn);
            return (bool)$userBind;
        }
    }
    
    ldap_unbind($ldapConn);
    return false;
}
