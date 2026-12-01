<?php
// includes/auth.php - Session Guard, Permission Helpers, CSRF, Encryption & Audit Logging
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
 * Terminates with HTTP 403 if missing or invalid.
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
 * Appends an immutable activity entry to audit_logs.
 * Never throws exceptions that would interrupt a primary request.
 */
function logAudit(
    PDO $pdo,
    string $actionType,
    string $entityType,
    $entityId = null,
    string $description = '',
    ?array $oldValues = null,
    ?array $newValues = null
): void {
    try {
        $sensitiveKeys = [
            'password', 'password_hash', 'pin_code', 'csrf_token',
            'app_key', 'smtp_pass', 'bind_password', 'phone_number'
        ];

        $sanitize = function (?array $data) use ($sensitiveKeys, &$sanitize): ?array {
            if ($data === null) {
                return null;
            }
            $clean = [];
            foreach ($data as $key => $val) {
                if (in_array(strtolower((string) $key), $sensitiveKeys, true)) {
                    $clean[$key] = '[REDACTED]';
                } elseif (is_array($val)) {
                    $clean[$key] = $sanitize($val);
                } else {
                    $clean[$key] = $val;
                }
            }
            return $clean;
        };

        $userId          = isset($_SESSION['user_id']) ? (int) $_SESSION['user_id'] : null;
        $actorEmployeeId = isset($_SESSION['employee_id']) ? (int) $_SESSION['employee_id'] : null;
        $actorUsername   = isset($_SESSION['username']) ? (string) $_SESSION['username'] : null;

        $ipRaw     = $_SERVER['HTTP_X_FORWARDED_FOR'] ?? $_SERVER['REMOTE_ADDR'] ?? '';
        $ipFirst   = trim(explode(',', (string) $ipRaw)[0]);
        $ipAddress = filter_var($ipFirst, FILTER_VALIDATE_IP) ? substr($ipFirst, 0, 45) : null;

        $userAgent = isset($_SERVER['HTTP_USER_AGENT'])
            ? substr((string) $_SERVER['HTTP_USER_AGENT'], 0, 255)
            : null;

        $oldJson = $oldValues !== null
            ? json_encode($sanitize($oldValues), JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR)
            : null;
        $newJson = $newValues !== null
            ? json_encode($sanitize($newValues), JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR)
            : null;

        $stmt = $pdo->prepare(
            'INSERT INTO audit_logs (
                user_id, actor_employee_id, actor_username,
                action_type, entity_type, entity_id, description,
                old_values, new_values, ip_address, user_agent
            ) VALUES (
                :user_id, :actor_employee_id, :actor_username,
                :action_type, :entity_type, :entity_id, :description,
                :old_values, :new_values, :ip_address, :user_agent
            )'
        );

        $stmt->execute([
            ':user_id'           => $userId,
            ':actor_employee_id' => $actorEmployeeId,
            ':actor_username'    => $actorUsername,
            ':action_type'       => substr($actionType, 0, 60),
            ':entity_type'       => substr($entityType, 0, 60),
            ':entity_id'         => $entityId !== null ? substr((string) $entityId, 0, 64) : null,
            ':description'       => substr($description !== '' ? $description : ($actionType . ' ' . $entityType), 0, 255),
            ':old_values'        => $oldJson,
            ':new_values'        => $newJson,
            ':ip_address'        => $ipAddress,
            ':user_agent'        => $userAgent,
        ]);
    } catch (Throwable $e) {
        error_log('logAudit error: ' . $e->getMessage());
    }
}

/**
 * Authenticates user credentials directly against the configured LDAP server
 */
function authenticateLdapUser($username, $password) {
    if (empty($password)) return false;
    
    $config = require __DIR__ . '/../config/ldap.php';
    putenv('LDAPTLS_REQCERT=never'); // Bypass self-signed TLS errors
    
    $ldapConn = @ldap_connect($config['host'], $config['port']);
    if (!$ldapConn) return false;

    ldap_set_option($ldapConn, LDAP_OPT_PROTOCOL_VERSION, 3);
    ldap_set_option($ldapConn, LDAP_OPT_REFERRALS, 0);

    if (strpos($config['host'], 'ldaps://') === false) {
        @ldap_start_tls($ldapConn);
    }

    // Bind using service account to locate user DN
    $serviceBind = @ldap_bind($ldapConn, $config['bind_dn'], $config['bind_pass']);
    if (!$serviceBind) return false;

    $usernameAttr = $config['attr_map']['username'] ?? 'uid';
    $filter = "(" . $usernameAttr . "=" . ldap_escape($username, "", LDAP_ESCAPE_FILTER) . ")";
    $search = @ldap_search($ldapConn, $config['base_dn'], $filter);
    
    if ($search) {
        $entries = ldap_get_entries($ldapConn, $search);
        if (($entries['count'] ?? 0) > 0) {
            $userDn = $entries[0]['dn'];
            // Re-bind as the specific user with supplied password
            $userBind = @ldap_bind($ldapConn, $userDn, $password);
            ldap_unbind($ldapConn);
            return (bool)$userBind;
        }
    }
    
    ldap_unbind($ldapConn);
    return false;
}
