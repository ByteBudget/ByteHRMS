<?php
// install/install_admin.php - Step 2: Initial Administrator Account & Employee Profile Setup
session_start();

$envFile = __DIR__ . '/../.env';

/**
 * Checks whether database credentials have been configured in .env.
 */
function isDbConfiguredInEnv(string $path): bool
{
    if (!is_file($path)) {
        return false;
    }

    $lines = file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
    if ($lines === false) {
        return false;
    }

    $found = [];
    foreach ($lines as $line) {
        $trimmed = ltrim($line);
        if ($trimmed === '' || str_starts_with($trimmed, '#') || !str_contains($line, '=')) {
            continue;
        }
        [$key, $val] = explode('=', $line, 2);
        $key = trim($key);
        if (str_starts_with($key, 'export ')) {
            $key = trim(substr($key, 7));
        }
        $clean = trim($val, " \t\n\r\0\x0B\"'");
        if ($clean !== '') {
            $found[$key] = $clean;
        }
    }

    return !empty($found['DB_HOST'])
        && !empty($found['DB_DATABASE'])
        && !empty($found['DB_USERNAME']);
}

if (!isDbConfiguredInEnv($envFile)) {
    header('Location: install.php');
    exit;
}

require_once __DIR__ . '/../config/db.php';
if (file_exists(__DIR__ . '/../includes/auth.php')) {
    require_once __DIR__ . '/../includes/auth.php';
}

// Check if an admin user already exists
$adminCheckStmt = $pdo->query("
    SELECT COUNT(*)
    FROM user_account_roles uar
    JOIN roles r ON uar.role_id = r.role_id
    WHERE r.role_name = 'admin'
");
$adminExists = ((int) $adminCheckStmt->fetchColumn()) > 0;

if ($adminExists && !isset($_GET['reinstall']) && $_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: ../public/login.php');
    exit;
}

$error   = '';
$success = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $firstName       = trim($_POST['first_name'] ?? '');
    $lastName        = trim($_POST['last_name'] ?? '');
    $username        = trim($_POST['username'] ?? '');
    $email           = trim($_POST['email'] ?? '');
    $phone           = trim($_POST['phone_number'] ?? '');
    $hireDate        = trim($_POST['hire_date'] ?? date('Y-m-d'));
    $password        = $_POST['password'] ?? '';
    $confirmPassword = $_POST['confirm_password'] ?? '';
    $kioskPin        = trim($_POST['kiosk_pin'] ?? '');

    if ($firstName === '' || $lastName === '' || $username === '' || $email === '' || $password === '') {
        $error = 'First name, last name, username, email, and password are required.';
    } elseif (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        $error = 'Please enter a valid email address.';
    } elseif (strlen($password) < 8) {
        $error = 'Password must be at least 8 characters long.';
    } elseif ($password !== $confirmPassword) {
        $error = 'Password and confirmation do not match.';
    } elseif ($kioskPin !== '' && !preg_match('/^\d{4}$/', $kioskPin)) {
        $error = 'Kiosk PIN must be exactly 4 digits (or left blank).';
    } else {
        try {
            $pdo->beginTransaction();

            // 1. Ensure 'admin' role exists
            $roleStmt = $pdo->prepare("SELECT role_id FROM roles WHERE role_name = 'admin' LIMIT 1");
            $roleStmt->execute();
            $adminRoleId = $roleStmt->fetchColumn();

            if (!$adminRoleId) {
                $pdo->exec("INSERT INTO roles (role_name, description) VALUES ('admin', 'System Administrator with full access')");
                $adminRoleId = $pdo->lastInsertId();
            }

            // 2. Check for duplicate username/email
            $dupStmt = $pdo->prepare('SELECT COUNT(*) FROM users WHERE username = :username OR email = :email');
            $dupStmt->execute([
                'username' => $username,
                'email'    => $email,
            ]);
            if ((int) $dupStmt->fetchColumn() > 0) {
                throw new RuntimeException('That username or email already exists in the users table.');
            }

            // 3. Create administrator user account
            $passwordHash = password_hash($password, PASSWORD_DEFAULT);
            $pinHash      = $kioskPin !== '' ? password_hash($kioskPin, PASSWORD_DEFAULT) : null;
            $isPinSet     = $kioskPin !== '' ? 1 : 0;

            $userStmt = $pdo->prepare('
                INSERT INTO users (username, email, password_hash, pin_code, is_pin_set, is_active, is_ldap_user)
                VALUES (:username, :email, :password_hash, :pin_code, :is_pin_set, 1, 0)
            ');
            $userStmt->execute([
                'username'      => $username,
                'email'         => $email,
                'password_hash' => $passwordHash,
                'pin_code'      => $pinHash,
                'is_pin_set'    => $isPinSet,
            ]);
            $userId = (int) $pdo->lastInsertId();

            // 4. Assign 'admin' role
            $uarStmt = $pdo->prepare('INSERT INTO user_account_roles (user_id, role_id) VALUES (:user_id, :role_id)');
            $uarStmt->execute([
                'user_id' => $userId,
                'role_id' => $adminRoleId,
            ]);

            // 5. Create linked employee directory record
            $storedPhone = null;
            if ($phone !== '') {
                $storedPhone = function_exists('encryptField') ? encryptField($phone) : $phone;
            }

            $deptStmt = $pdo->query('SELECT department_id FROM departments ORDER BY department_id ASC LIMIT 1');
            $defaultDeptId = $deptStmt->fetchColumn() ?: null;

            $locStmt = $pdo->query('SELECT location_id FROM locations ORDER BY location_id ASC LIMIT 1');
            $defaultLocId = $locStmt->fetchColumn() ?: null;

            $empStmt = $pdo->prepare('
                INSERT INTO employees (
                    user_id, first_name, last_name, work_email, phone_number,
                    department_id, location_id, hire_date, employment_status, employment_type
                ) VALUES (
                    :user_id, :first_name, :last_name, :work_email, :phone_number,
                    :department_id, :location_id, :hire_date, \'active\', \'full_time\'
                )
            ');
            $empStmt->execute([
                'user_id'       => $userId,
                'first_name'    => $firstName,
                'last_name'     => $lastName,
                'work_email'    => $email,
                'phone_number'  => $storedPhone,
                'department_id' => $defaultDeptId,
                'location_id'   => $defaultLocId,
                'hire_date'     => $hireDate !== '' ? $hireDate : date('Y-m-d'),
            ]);

            $pdo->commit();
            $success = 'Administrator account created successfully! For security, remove or restrict access to the <code>install/</code> directory before going live.';
        } catch (Exception $ex) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            $error = 'Admin Setup Error: ' . $ex->getMessage();
        }
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>HRMS Setup - Step 2: Create Administrator</title>
    <style>
        body { font-family: system-ui, -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, sans-serif; background: #edf2f7; color: #2d3748; padding: 2rem 1rem; margin: 0; }
        .box { max-width: 550px; margin: 0 auto; background: white; padding: 2rem; border-radius: 8px; box-shadow: 0 4px 10px rgba(0,0,0,0.08); }
        h1 { margin-top: 0; color: #2b6cb0; font-size: 1.5rem; }
        .row { display: flex; gap: 1rem; }
        .row .form-group { flex: 1; }
        .form-group { margin-bottom: 1rem; }
        label { display: block; font-weight: 600; font-size: 0.85rem; margin-bottom: 0.35rem; color: #4a5568; }
        input[type="text"], input[type="email"], input[type="password"], input[type="date"] { width: 100%; padding: 0.6rem; border: 1px solid #cbd5e0; border-radius: 4px; box-sizing: border-box; }
        .btn { display: inline-block; text-align: center; text-decoration: none; background: #3182ce; color: white; border: none; padding: 0.75rem 1.5rem; border-radius: 4px; font-weight: 700; cursor: pointer; width: 100%; font-size: 1rem; margin-top: 1rem; box-sizing: border-box; }
        .btn:hover { background: #2b6cb0; }
        .alert-danger { background: #fed7d7; color: #9b2c2c; padding: 0.75rem; border-radius: 4px; margin-bottom: 1rem; }
        .alert-success { background: #c6f6d5; color: #22543d; padding: 0.9rem; border-radius: 4px; margin-bottom: 1rem; }
    </style>
</head>
<body>
<div class="box">
    <h1>Step 2: Create Initial Administrator</h1>
    <p style="color: #718096; font-size: 0.9rem;">Create your primary system administrator login and linked employee profile.</p>

    <?php if ($error): ?><div class="alert-danger"><?= htmlspecialchars($error) ?></div><?php endif; ?>

    <?php if ($success): ?>
        <div class="alert-success"><?= $success ?></div>
        <a href="../public/login.php" class="btn">Go to Login Page →</a>
    <?php else: ?>
        <form method="POST" action="install_admin.php">
            <div class="row">
                <div class="form-group">
                    <label>First Name *</label>
                    <input type="text" name="first_name" required value="<?= htmlspecialchars($_POST['first_name'] ?? '') ?>">
                </div>
                <div class="form-group">
                    <label>Last Name *</label>
                    <input type="text" name="last_name" required value="<?= htmlspecialchars($_POST['last_name'] ?? '') ?>">
                </div>
            </div>

            <div class="row">
                <div class="form-group">
                    <label>Admin Username *</label>
                    <input type="text" name="username" required value="<?= htmlspecialchars($_POST['username'] ?? 'admin') ?>">
                </div>
                <div class="form-group">
                    <label>Work Email *</label>
                    <input type="email" name="email" required value="<?= htmlspecialchars($_POST['email'] ?? '') ?>">
                </div>
            </div>

            <div class="row">
                <div class="form-group">
                    <label>Phone Number (Optional)</label>
                    <input type="text" name="phone_number" value="<?= htmlspecialchars($_POST['phone_number'] ?? '') ?>" placeholder="555-123-4567">
                </div>
                <div class="form-group">
                    <label>Hire Date *</label>
                    <input type="date" name="hire_date" required value="<?= htmlspecialchars($_POST['hire_date'] ?? date('Y-m-d')) ?>">
                </div>
            </div>

            <div class="row">
                <div class="form-group">
                    <label>Password (min 8 chars) *</label>
                    <input type="password" name="password" required minlength="8">
                </div>
                <div class="form-group">
                    <label>Confirm Password *</label>
                    <input type="password" name="confirm_password" required minlength="8">
                </div>
            </div>

            <div class="form-group">
                <label>4-Digit Kiosk PIN (Optional)</label>
                <input type="password" name="kiosk_pin" maxlength="4" pattern="\d{4}" placeholder="e.g. 1234">
            </div>

            <button type="submit" class="btn">Create Administrator & Finish Setup →</button>
        </form>
    <?php endif; ?>
</div>
</body>
</html>
