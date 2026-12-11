<?php
// public/login.php - Hybrid Local, LDAP & OIDC Authentication Handler
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/oidc.php';

if (session_status() !== PHP_SESSION_ACTIVE) {
    session_start();
}

// Redirect immediately if user already has an active session
if (!empty($_SESSION['user_id'])) {
    header('Location: dashboard.php');
    exit;
}

$error = '';
if (!empty($_SESSION['oidc_login_error'])) {
    $error = (string)$_SESSION['oidc_login_error'];
    unset($_SESSION['oidc_login_error']);
}

$oidcConfig  = getOidcConfig();
$oidcEnabled = oidcIsConfigured($oidcConfig);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $username = trim($_POST['username'] ?? '');
    $password = $_POST['password'] ?? '';

    if (empty($username) || empty($password)) {
        $error = 'Please enter both username and password.';
        logAudit(
            $pdo,
            'auth.login_failed',
            'user',
            null,
            'Login attempt missing username or password',
            null,
            [
                'attempted_identifier' => $username !== '' ? $username : null,
                'reason'               => 'missing_credentials',
            ]
        );
    } else {
        // Query user record using distinct named parameters
        $stmt = $pdo->prepare('
            SELECT user_id, username, password_hash, is_active, is_ldap_user 
            FROM users 
            WHERE username = :username OR email = :email 
            LIMIT 1
        ');

        // Pass both parameter keys to match the SQL placeholders
        $stmt->execute([
            'username' => $username,
            'email'    => $username
        ]);
        $user = $stmt->fetch();

        if ($user && $user['is_active']) {
            $isAuthenticated = false;
            $authMethod = !empty($user['is_ldap_user']) ? 'ldap' : 'local';

            // 1. Authenticate LDAP Synced Account
            if (!empty($user['is_ldap_user'])) {
                $isAuthenticated = authenticateLdapUser($user['username'], $password);
            }
            // 2. Authenticate Local Account
            else {
                $isAuthenticated = !empty($user['password_hash']) && password_verify($password, $user['password_hash']);
            }

            if ($isAuthenticated) {
                // Fetch User Roles
                $roleStmt = $pdo->prepare('
                    SELECT r.role_name 
                    FROM roles r 
                    JOIN user_account_roles uar ON r.role_id = uar.role_id 
                    WHERE uar.user_id = :uid
                ');
                $roleStmt->execute(['uid' => $user['user_id']]);
                $roles = $roleStmt->fetchAll(PDO::FETCH_COLUMN);

                // Fetch Employee ID, First Name, and Last Name for session
                $empStmt = $pdo->prepare('SELECT employee_id, first_name, last_name FROM employees WHERE user_id = :uid LIMIT 1');
                $empStmt->execute(['uid' => $user['user_id']]);
                $emp = $empStmt->fetch();

                // Regenerate session ID to prevent session fixation
                session_regenerate_id(true);

                // Set Session State before logging so actor fields are captured accurately
                $_SESSION['user_id']     = $user['user_id'];
                $_SESSION['employee_id'] = $emp['employee_id'] ?? null;
                $_SESSION['username']    = $user['username'];
                $_SESSION['first_name']  = $emp['first_name'] ?? $user['username'];
                $_SESSION['last_name']   = $emp['last_name'] ?? '';
                $_SESSION['roles']       = $roles;

                logAudit(
                    $pdo,
                    'auth.login_success',
                    'user',
                    $user['user_id'],
                    'User "' . $user['username'] . '" signed in via ' . strtoupper($authMethod),
                    null,
                    [
                        'auth_method' => $authMethod,
                        'roles'       => $roles,
                    ]
                );

                header('Location: dashboard.php');
                exit;
            } else {
                $error = 'Invalid credentials provided.';
                logAudit(
                    $pdo,
                    'auth.login_failed',
                    'user',
                    $user['user_id'],
                    'Failed ' . strtoupper($authMethod) . ' login for "' . $user['username'] . '"',
                    null,
                    [
                        'attempted_identifier' => $username,
                        'auth_method'          => $authMethod,
                        'reason'               => 'invalid_password',
                    ]
                );
            }
        } else {
            $error = 'Invalid credentials or account disabled.';
            logAudit(
                $pdo,
                'auth.login_failed',
                'user',
                $user['user_id'] ?? null,
                $user ? ('Disabled account login attempt for "' . $user['username'] . '"') : ('Unknown user login attempt for "' . $username . '"'),
                null,
                [
                    'attempted_identifier' => $username,
                    'reason'               => $user ? 'account_disabled' : 'user_not_found',
                ]
            );
        }
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Login - HR System</title>
    <link rel="stylesheet" href="css/style.css">
    <style>
        .login-sso-section {
            margin-top: 1.5rem;
        }

        .login-divider {
            display: flex;
            align-items: center;
            gap: 0.75rem;
            margin-bottom: 1.15rem;
            color: #64748b;
            font-size: 0.8125rem;
            text-transform: uppercase;
            letter-spacing: 0.05em;
        }

        .login-divider::before,
        .login-divider::after {
            content: "";
            flex: 1;
            height: 1px;
            background: currentColor;
            opacity: 0.22;
        }
    </style>
</head>
<body class="login-page">
    <main class="login-shell">
        <div class="card login-card">
            <div class="login-brand">
                <span class="brand-mark" aria-hidden="true">HR</span>
                <div>
                    <h2 class="login-title">HR Management Portal</h2>
                    <p class="login-subtitle">Sign in to access your workspace</p>
                </div>
            </div>

            <?php if ($error): ?>
                <div class="alert-box alert-box--error"><?= htmlspecialchars($error) ?></div>
            <?php endif; ?>

            <form method="POST" action="login.php" class="login-form">
                <div class="field-group">
                    <label for="username" class="field-label">Username or Email</label>
                    <input type="text" id="username" name="username" required autofocus autocomplete="username" class="field-control">
                </div>

                <div class="field-group">
                    <label for="password" class="field-label">Password</label>
                    <input type="password" id="password" name="password" required autocomplete="current-password" class="field-control">
                </div>

                <button type="submit" class="btn btn--full login-submit">Sign In</button>
            </form>

            <?php if ($oidcEnabled): ?>
                <div class="login-sso-section">
                    <div class="login-divider" aria-hidden="true"><span>or</span></div>
                    <a href="oidc_login.php" class="btn btn--secondary btn--full">
                        Sign in with <?= htmlspecialchars((string)($oidcConfig['provider_name'] ?? 'SSO (OIDC)')) ?>
                    </a>
                </div>
            <?php endif; ?>
        </div>
    </main>
</body>
</html>
