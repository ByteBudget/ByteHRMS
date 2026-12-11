<?php
// public/settings.php - User Account Preferences, Password & PIN Management
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/avatar.php';

requireLogin();

$userId     = (int)$_SESSION['user_id'];
$employeeId = !empty($_SESSION['employee_id']) ? (int)$_SESSION['employee_id'] : null;
$error      = '';
$success    = '';

// Check current user status for PIN setup and authentication provider
$userStmt = $pdo->prepare('
    SELECT is_pin_set, is_ldap_user, auth_provider
    FROM users
    WHERE user_id = :id
    LIMIT 1
');
$userStmt->execute(['id' => $userId]);
$userRecord = $userStmt->fetch(PDO::FETCH_ASSOC) ?: [];

$isPinSet     = (bool)($userRecord['is_pin_set'] ?? false);
$authProvider = strtolower((string)($userRecord['auth_provider'] ?? $_SESSION['auth_provider'] ?? 'local'));
$isLdapAccount = !empty($userRecord['is_ldap_user'])
    || !empty($_SESSION['is_ldap_user'])
    || ($authProvider === 'ldap');
$isOidcAccount = ($authProvider === 'oidc');
$canChangeLocalPassword = (!$isLdapAccount && !$isOidcAccount);

// Helper to fetch linked employee profile for self-service bio & avatar updates
$fetchLinkedEmployee = static function (PDO $pdo, int $uid, ?int $empId): ?array {
    if ($empId) {
        $stmt = $pdo->prepare('
            SELECT employee_id, first_name, last_name, bio, profile_picture, updated_at
            FROM employees
            WHERE employee_id = :emp_id AND user_id = :uid
            LIMIT 1
        ');
        $stmt->execute([
            'emp_id' => $empId,
            'uid'    => $uid,
        ]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($row) {
            return $row;
        }
    }

    $fallback = $pdo->prepare('
        SELECT employee_id, first_name, last_name, bio, profile_picture, updated_at
        FROM employees
        WHERE user_id = :uid
        LIMIT 1
    ');
    $fallback->execute(['uid' => $uid]);
    return $fallback->fetch(PDO::FETCH_ASSOC) ?: null;
};

$linkedEmployee   = $fetchLinkedEmployee($pdo, $userId, $employeeId);
$linkedEmployeeId = $linkedEmployee ? (int)$linkedEmployee['employee_id'] : null;
$userBio          = $linkedEmployee ? (string)($linkedEmployee['bio'] ?? '') : '';

// Handle Settings Form Submissions
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verifyCsrf();

    $action = $_POST['action'] ?? '';

    // 0a. Profile Picture Upload Logic
    if ($action === 'upload_avatar') {
        if (!$linkedEmployeeId) {
            $error = 'No employee profile is linked to your account to store a profile picture.';
        } else {
            try {
                uploadEmployeeAvatar($pdo, $linkedEmployeeId, $_FILES['profile_picture'] ?? []);
                $linkedEmployee = $fetchLinkedEmployee($pdo, $userId, $linkedEmployeeId);
                $userBio = $linkedEmployee ? (string)($linkedEmployee['bio'] ?? '') : $userBio;
                $success = 'Your profile picture has been updated successfully!';
            } catch (Throwable $e) {
                $error = 'Failed to update profile picture: ' . $e->getMessage();
            }
        }
    }
    // 0b. Profile Picture Removal Logic
    elseif ($action === 'remove_avatar') {
        if (!$linkedEmployeeId) {
            $error = 'No employee profile is linked to your account.';
        } else {
            try {
                removeEmployeeAvatar($pdo, $linkedEmployeeId);
                $linkedEmployee = $fetchLinkedEmployee($pdo, $userId, $linkedEmployeeId);
                $userBio = $linkedEmployee ? (string)($linkedEmployee['bio'] ?? '') : $userBio;
                $success = 'Your profile picture has been removed.';
            } catch (Throwable $e) {
                $error = 'Failed to remove profile picture: ' . $e->getMessage();
            }
        }
    }
    // 0c. Bio Update Logic
    elseif ($action === 'update_bio') {
        $bioInput = trim($_POST['bio'] ?? '');

        if (!$linkedEmployeeId) {
            $error = 'No employee profile is linked to your account to store a bio.';
        } elseif (mb_strlen($bioInput) > 2000) {
            $error = 'Bio must be 2,000 characters or fewer.';
        } else {
            try {
                $hadBio = trim($userBio) !== '';
                $newBioValue = $bioInput !== '' ? $bioInput : null;

                $bioStmt = $pdo->prepare('
                    UPDATE employees
                    SET bio = :bio
                    WHERE employee_id = :emp_id AND user_id = :uid
                ');
                $bioStmt->execute([
                    'bio'    => $newBioValue,
                    'emp_id' => $linkedEmployeeId,
                    'uid'    => $userId,
                ]);

                logAudit(
                    $pdo,
                    'employee.bio_updated',
                    'employee',
                    $linkedEmployeeId,
                    'Updated own profile bio',
                    ['has_bio' => $hadBio],
                    ['has_bio' => $newBioValue !== null]
                );

                $userBio = $bioInput;
                $success = 'Your bio has been updated successfully!';
            } catch (Throwable $e) {
                $error = 'Failed to update bio: ' . $e->getMessage();
            }
        }
    }
    // 1. Password Update Logic (Local accounts only)
    elseif ($action === 'update_password') {
        if (!$canChangeLocalPassword) {
            $error = 'Password changes are disabled for LDAP and OIDC SSO accounts.';
        } else {
            $currentPassword = $_POST['current_password'] ?? '';
            $newPassword     = $_POST['new_password'] ?? '';
            $confirmPassword = $_POST['confirm_password'] ?? '';

            if (empty($currentPassword) || empty($newPassword) || empty($confirmPassword)) {
                $error = 'All password fields are required.';
            } elseif ($newPassword !== $confirmPassword) {
                $error = 'New password and confirmation password do not match.';
            } elseif (strlen($newPassword) < 8) {
                $error = 'New password must be at least 8 characters long.';
            } else {
                try {
                    $stmt = $pdo->prepare('SELECT password_hash FROM users WHERE user_id = :id LIMIT 1');
                    $stmt->execute(['id' => $userId]);
                    $user = $stmt->fetch(PDO::FETCH_ASSOC);

                    if ($user && !empty($user['password_hash']) && password_verify($currentPassword, $user['password_hash'])) {
                        $newHash = password_hash($newPassword, PASSWORD_BCRYPT);
                        $updateStmt = $pdo->prepare('UPDATE users SET password_hash = :hash WHERE user_id = :id');
                        $updateStmt->execute([
                            'hash' => $newHash,
                            'id'   => $userId
                        ]);

                        logAudit(
                            $pdo,
                            'user.password_changed',
                            'user',
                            (int)$userId,
                            'Updated account password',
                            null,
                            ['password_updated' => true]
                        );

                        $success = 'Your password has been updated successfully!';
                    } else {
                        $error = 'Your current password was entered incorrectly.';
                    }
                } catch (Exception $e) {
                    $error = 'Failed to update password: ' . $e->getMessage();
                }
            }
        }
    }
    // 2. PIN Update Logic
    elseif ($action === 'update_pin') {
        $pin        = trim($_POST['pin_code'] ?? '');
        $pinConfirm = trim($_POST['pin_code_confirm'] ?? '');

        if (!preg_match('/^\d{4}$/', $pin)) {
            $error = 'PIN must be exactly 4 numeric digits.';
        } elseif ($pin !== $pinConfirm) {
            $error = 'PIN and PIN confirmation do not match.';
        } else {
            try {
                $hadPin = $isPinSet;
                $pinHash = password_hash($pin, PASSWORD_DEFAULT);
                $stmt = $pdo->prepare('UPDATE users SET pin_code = :pin, is_pin_set = TRUE WHERE user_id = :id');
                $stmt->execute([
                    'pin' => $pinHash,
                    'id'  => $userId
                ]);

                logAudit(
                    $pdo,
                    'user.pin_updated',
                    'user',
                    (int)$userId,
                    $hadPin ? 'Updated 4-digit quick punch PIN' : 'Configured 4-digit quick punch PIN',
                    ['is_pin_set' => $hadPin],
                    ['is_pin_set' => true]
                );

                $isPinSet = true;
                $success = 'Your 4-digit Quick Punch PIN has been updated successfully!';
            } catch (Exception $e) {
                $error = 'Failed to update PIN: ' . $e->getMessage();
            }
        }
    }
}

$hasProfilePicture = !empty($linkedEmployee['profile_picture']);
$avatarInitials    = strtoupper(
    mb_substr((string)($linkedEmployee['first_name'] ?? ''), 0, 1) .
    mb_substr((string)($linkedEmployee['last_name'] ?? ''), 0, 1)
);
$avatarCacheBuster = !empty($linkedEmployee['updated_at']) ? strtotime((string)$linkedEmployee['updated_at']) : time();

$pageTitle = 'Account Settings & Administration';
require_once __DIR__ . '/../includes/header.php';
?>

<div class="settings-page">
    <div class="page-header">
        <div>
            <h2>Settings &amp; System Administration</h2>
            <p class="page-subtitle">Manage account security, credentials, quick punch PIN, and preferences.</p>
        </div>
    </div>

    <?php if ($error): ?>
        <div class="alert-box alert-box--error"><?= htmlspecialchars($error) ?></div>
    <?php endif; ?>
    <?php if ($success): ?>
        <div class="alert-box alert-box--success"><?= htmlspecialchars($success) ?></div>
    <?php endif; ?>

    <div class="settings-layout">
        <?php require_once __DIR__ . '/../includes/settings_sidebar.php'; ?>

        <main class="settings-content">

            <!-- SECTION 1: ACCOUNT PREFERENCES -->
            <div class="card">
                <div class="card-head">
                    <h3>Account Details</h3>
                </div>
                <p class="account-section-desc">Your account profile information linked to HR records.</p>

                <div class="account-narrow-stack">
                    <div class="field-group">
                        <label for="account_username" class="field-label">Username</label>
                        <input type="text" id="account_username" disabled value="<?= htmlspecialchars((string)($_SESSION['username'] ?? '')) ?>" class="field-control field-control--readonly">
                    </div>

                    <div class="field-group">
                        <label for="account_email" class="field-label">Email Address</label>
                        <input type="email" id="account_email" disabled value="<?= htmlspecialchars((string)($_SESSION['email'] ?? '')) ?>" class="field-control field-control--readonly">
                    </div>

                    <?php if ($linkedEmployeeId): ?>
                        <div class="field-group">
                            <span class="field-label">Profile Picture</span>
                            <div class="edit-emp-avatar-row">
                                <div class="edit-emp-avatar-preview" id="settingsAvatarPreview" aria-hidden="true">
                                    <?php if ($hasProfilePicture): ?>
                                        <img src="avatar.php?id=<?= $linkedEmployeeId ?>&amp;v=<?= (int)$avatarCacheBuster ?>" alt="Current profile picture">
                                    <?php else: ?>
                                        <span class="edit-emp-avatar-initials"><?= htmlspecialchars($avatarInitials ?: 'EMP') ?></span>
                                    <?php endif; ?>
                                </div>

                                <div class="edit-emp-avatar-controls">
                                    <form method="POST" action="settings.php" enctype="multipart/form-data" class="settings-form">
                                        <?= csrfField() ?>
                                        <input type="hidden" name="action" value="upload_avatar">
                                        <input type="file" id="profile_picture" name="profile_picture" accept="image/jpeg,image/png,image/webp" required class="field-control">
                                        <span class="field-hint">JPG, PNG, or WebP up to 5 MB.</span>
                                        <div class="settings-form-actions">
                                            <button type="submit" class="btn btn--sm">Upload Picture</button>
                                        </div>
                                    </form>

                                    <?php if ($hasProfilePicture): ?>
                                        <form method="POST" action="settings.php" onsubmit="return confirm('Remove your profile picture?');" class="inline-form">
                                            <?= csrfField() ?>
                                            <input type="hidden" name="action" value="remove_avatar">
                                            <button type="submit" class="btn btn--danger btn--sm">Remove Picture</button>
                                        </form>
                                    <?php endif; ?>
                                </div>
                            </div>
                        </div>

                        <form method="POST" action="settings.php" class="settings-form">
                            <?= csrfField() ?>
                            <input type="hidden" name="action" value="update_bio">

                            <div class="field-group">
                                <label for="bio" class="field-label">Bio</label>
                                <textarea id="bio" name="bio" rows="3" maxlength="2000" placeholder="Share a short bio about your role, skills, or team..." class="field-control edit-emp-bio-textarea"><?= htmlspecialchars($userBio) ?></textarea>
                            </div>

                            <div class="settings-form-actions">
                                <button type="submit" class="btn">Save Bio</button>
                                <?php if (hasRole('admin') || hasRole('hr_specialist') || hasRole('manager')): ?>
                                    <a href="edit_employee.php?id=<?= $linkedEmployeeId ?>" class="btn btn--secondary btn--sm">View Employee Profile</a>
                                <?php endif; ?>
                            </div>
                        </form>
                    <?php else: ?>
                        <p class="edit-emp-muted">No linked employee profile found for profile picture or bio editing.</p>
                    <?php endif; ?>
                </div>
            </div>

            <!-- SECTION 2: QUICK PUNCH PIN SETUP -->
            <div class="card">
                <div class="card-head">
                    <h3>Quick Punch PIN Setup</h3>
                    <?php if ($isPinSet): ?>
                        <span class="status-badge status-badge--success">PIN Configured</span>
                    <?php else: ?>
                        <span class="status-badge status-badge--warning">No PIN Set</span>
                    <?php endif; ?>
                </div>
                <p class="account-section-desc">Set or update your 4-digit PIN for punching in/out at kiosk terminals.</p>

                <form method="POST" action="settings.php" class="settings-form account-narrow-stack">
                    <?= csrfField() ?>
                    <input type="hidden" name="action" value="update_pin">

                    <div class="field-group">
                        <label for="pin_code" class="field-label">New 4-Digit PIN *</label>
                        <input type="password" id="pin_code" name="pin_code" maxlength="4" pattern="\d{4}" inputmode="numeric" required placeholder="&bull;&bull;&bull;&bull;" class="field-control pin-code-input">
                    </div>

                    <div class="field-group">
                        <label for="pin_code_confirm" class="field-label">Confirm 4-Digit PIN *</label>
                        <input type="password" id="pin_code_confirm" name="pin_code_confirm" maxlength="4" pattern="\d{4}" inputmode="numeric" required placeholder="&bull;&bull;&bull;&bull;" class="field-control pin-code-input">
                    </div>

                    <div class="settings-form-actions">
                        <button type="submit" class="btn">Save PIN</button>
                    </div>
                </form>
            </div>

            <!-- SECTION 3: CHANGE PASSWORD -->
            <?php if ($canChangeLocalPassword): ?>
                <div class="card">
                    <div class="card-head">
                        <h3>Change Account Password</h3>
                    </div>
                    <p class="account-section-desc">Update your main web portal account password.</p>

                    <form method="POST" action="settings.php" class="settings-form account-narrow-stack">
                        <?= csrfField() ?>
                        <input type="hidden" name="action" value="update_password">

                        <div class="field-group">
                            <label for="current_password" class="field-label">Current Password *</label>
                            <input type="password" id="current_password" name="current_password" required class="field-control">
                        </div>

                        <div class="field-group">
                            <label for="new_password" class="field-label">New Password * (Min. 8 characters)</label>
                            <input type="password" id="new_password" name="new_password" minlength="8" required class="field-control">
                        </div>

                        <div class="field-group">
                            <label for="confirm_password" class="field-label">Confirm New Password *</label>
                            <input type="password" id="confirm_password" name="confirm_password" minlength="8" required class="field-control">
                        </div>

                        <div class="settings-form-actions">
                            <button type="submit" class="btn">Update Password</button>
                        </div>
                    </form>
                </div>
            <?php else: ?>
                <div class="card">
                    <div class="card-head">
                        <h3>Change Account Password</h3>
                    </div>
                    <p class="account-section-desc">
                        Your account signs in via <?= htmlspecialchars($isOidcAccount ? 'OIDC Single Sign-On' : 'LDAP') ?>.
                        Password management is handled by your identity or directory provider.
                    </p>
                </div>
            <?php endif; ?>

        </main>
    </div>
</div>

<script>
document.addEventListener('DOMContentLoaded', function () {
    const fileInput = document.getElementById('profile_picture');
    const previewBox = document.getElementById('settingsAvatarPreview');
    if (!fileInput || !previewBox) {
        return;
    }

    fileInput.addEventListener('change', function () {
        const file = fileInput.files && fileInput.files[0] ? fileInput.files[0] : null;
        if (!file) {
            return;
        }
        const reader = new FileReader();
        reader.onload = function (e) {
            if (e.target && typeof e.target.result === 'string') {
                previewBox.innerHTML = '<img src="' + e.target.result + '" alt="Selected profile picture preview">';
            }
        };
        reader.readAsDataURL(file);
    });
});
</script>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>
