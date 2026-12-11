<?php
// public/add_employee.php - Employee Onboarding & User Provisioning Portal
require_once __DIR__ . '/../includes/auth.php';

requireLogin();

if (!hasRole('admin') && !hasRole('hr_specialist')) {
    http_response_code(403);
    $pageTitle = 'Access Denied';
    require_once __DIR__ . '/../includes/header.php';
    echo '<div class="alert-box alert-box--error"><strong>Access Denied:</strong> Admin or HR privileges required to add employees.</div>';
    require_once __DIR__ . '/../includes/footer.php';
    exit;
}

$error   = '';
$success = '';

// Fetch Dropdown Lookups
$departments = $pdo->query('SELECT department_id, department_name FROM departments ORDER BY department_name ASC')->fetchAll();
$positions   = $pdo->query('SELECT position_id, job_title FROM job_positions ORDER BY job_title ASC')->fetchAll();
$locations   = $pdo->query('SELECT location_id, location_name FROM locations WHERE is_active = TRUE ORDER BY location_name ASC')->fetchAll();
$payTypes    = $pdo->query('SELECT pay_type_id, type_name FROM pay_types ORDER BY pay_type_id ASC')->fetchAll();
$allRoles    = $pdo->query('SELECT role_id, role_name, description FROM roles ORDER BY role_id ASC')->fetchAll();
$managers    = $pdo->query('SELECT employee_id, first_name, last_name FROM employees WHERE employment_status != "terminated" ORDER BY last_name ASC')->fetchAll();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verifyCsrf();

    // 1. Personal & Directory Details
    $firstName        = trim($_POST['first_name'] ?? '');
    $lastName         = trim($_POST['last_name'] ?? '');
    $workEmail        = trim($_POST['work_email'] ?? '');
    $phoneNumber      = trim($_POST['phone_number'] ?? '');
    $departmentId     = !empty($_POST['department_id']) ? (int)$_POST['department_id'] : null;
    $positionId       = !empty($_POST['position_id']) ? (int)$_POST['position_id'] : null;
    $managerId        = !empty($_POST['manager_id']) ? (int)$_POST['manager_id'] : null;
    $locationId       = !empty($_POST['location_id']) ? (int)$_POST['location_id'] : null;
    $employmentStatus = $_POST['employment_status'] ?? 'active';
    $employmentType   = $_POST['employment_type'] ?? 'full_time';
    $hireDate         = $_POST['hire_date'] ?? date('Y-m-d');

    // 2. Initial Compensation Details
    $payTypeId     = !empty($_POST['pay_type_id']) ? (int)$_POST['pay_type_id'] : null;
    $payRate       = (float)($_POST['pay_rate'] ?? 0.00);
    $payFrequency  = $_POST['pay_frequency'] ?? 'bi_weekly';

    // 3. User Account Provisioning Options
    $createAccount = ($_POST['create_user_account'] ?? '0') === '1';
    $username      = trim($_POST['username'] ?? '');
    $password      = $_POST['password'] ?? '';
    $isActiveAcc   = ($_POST['is_active_account'] ?? '1') === '1';
    $selectedRoles = $_POST['roles'] ?? [];

    if (empty($firstName) || empty($lastName) || empty($workEmail) || empty($hireDate)) {
        $error = 'First Name, Last Name, Work Email, and Hire Date are required fields.';
    } elseif (!filter_var($workEmail, FILTER_VALIDATE_EMAIL)) {
        $error = 'Please provide a valid work email address.';
    } elseif ($createAccount && (empty($username) || empty($password))) {
        $error = 'Username and password are required when creating a portal user account.';
    } else {
        try {
            $pdo->beginTransaction();

            $userId = null;

            // Step A: Provision User Account if selected
            if ($createAccount) {
                // Check for duplicate username or email
                $checkStmt = $pdo->prepare('SELECT user_id FROM users WHERE username = :u OR email = :e LIMIT 1');
                $checkStmt->execute(['u' => $username, 'e' => $workEmail]);
                if ($checkStmt->fetch()) {
                    throw new Exception('A user account with that username or email already exists.');
                }

                $passHash = password_hash($password, PASSWORD_BCRYPT);
                $insUser  = $pdo->prepare('
                    INSERT INTO users (username, email, password_hash, is_active)
                    VALUES (:u, :e, :p, :act)
                ');
                $insUser->execute([
                    'u'   => $username,
                    'e'   => $workEmail,
                    'p'   => $passHash,
                    'act' => $isActiveAcc ? 1 : 0
                ]);
                $userId = $pdo->lastInsertId();

                // Attach Selected RBAC Roles
                if (!empty($selectedRoles)) {
                    $insRole = $pdo->prepare('INSERT INTO user_account_roles (user_id, role_id) VALUES (:uid, :rid)');
                    foreach ($selectedRoles as $rId) {
                        $insRole->execute(['uid' => $userId, 'rid' => (int)$rId]);
                    }
                }
            }

            // Step B: Insert Employee Record
            $encryptedPhone = $phoneNumber !== '' ? encryptField($phoneNumber) : '';
            $insEmp = $pdo->prepare('
                INSERT INTO employees
                (user_id, first_name, last_name, work_email, phone_number, department_id, position_id, manager_id, location_id, hire_date, employment_status, employment_type)
                VALUES (:user_id, :first_name, :last_name, :work_email, :phone_number, :department_id, :position_id, :manager_id, :location_id, :hire_date, :status, :type)
            ');
            $insEmp->execute([
                'user_id'           => $userId,
                'first_name'        => $firstName,
                'last_name'         => $lastName,
                'work_email'        => $workEmail,
                'phone_number'      => $encryptedPhone,
                'department_id'     => $departmentId,
                'position_id'       => $positionId,
                'manager_id'        => $managerId,
                'location_id'       => $locationId,
                'hire_date'         => $hireDate,
                'status'            => $employmentStatus,
                'type'              => $employmentType
            ]);
            $newEmployeeId = $pdo->lastInsertId();

            // Step C: Insert Initial Compensation Record (if configured)
            if ($payTypeId && $payRate > 0) {
                $insComp = $pdo->prepare('
                    INSERT INTO compensation_history (employee_id, pay_type_id, pay_rate, pay_frequency, effective_date)
                    VALUES (:emp_id, :pay_type, :rate, :freq, :eff_date)
                ');
                $insComp->execute([
                    'emp_id'   => $newEmployeeId,
                    'pay_type' => $payTypeId,
                    'rate'     => $payRate,
                    'freq'     => $payFrequency,
                    'eff_date' => $hireDate
                ]);
            }

            $pdo->commit();

            // Map role IDs to names for readable audit snapshot
            $roleNameMap = [];
            foreach ($allRoles as $r) {
                $roleNameMap[(int)$r['role_id']] = $r['role_name'];
            }
            $assignedRoleNames = [];
            if ($createAccount && !empty($selectedRoles)) {
                foreach ($selectedRoles as $rId) {
                    $rInt = (int)$rId;
                    $assignedRoleNames[] = $roleNameMap[$rInt] ?? ('role#' . $rInt);
                }
            }

            logAudit(
                $pdo,
                'employee.created',
                'employee',
                $newEmployeeId,
                'Onboarded employee ' . $firstName . ' ' . $lastName . ' (#' . $newEmployeeId . ')',
                null,
                [
                    'employee_id'        => (int)$newEmployeeId,
                    'first_name'         => $firstName,
                    'last_name'          => $lastName,
                    'work_email'         => $workEmail,
                    'has_phone'          => $phoneNumber !== '',
                    'department_id'      => $departmentId,
                    'position_id'        => $positionId,
                    'manager_id'         => $managerId,
                    'location_id'        => $locationId,
                    'employment_status'  => $employmentStatus,
                    'employment_type'    => $employmentType,
                    'hire_date'          => $hireDate,
                    'account_created'    => $createAccount,
                    'user_id'            => $userId ? (int)$userId : null,
                    'username'           => $createAccount ? $username : null,
                    'user_active'        => $createAccount ? $isActiveAcc : null,
                    'roles'              => $assignedRoleNames,
                    'initial_pay_type'   => ($payTypeId && $payRate > 0) ? $payTypeId : null,
                    'initial_pay_rate'   => ($payTypeId && $payRate > 0) ? $payRate : null,
                    'initial_pay_freq'   => ($payTypeId && $payRate > 0) ? $payFrequency : null,
                ]
            );

            $success = "Employee '{$firstName} {$lastName}' added successfully!";
        } catch (Exception $e) {
            if ($pdo->inTransaction()) { $pdo->rollBack(); }
            $error = 'Failed to onboard employee: ' . $e->getMessage();
        }
    }
}

$pageTitle = 'Add New Employee';
require_once __DIR__ . '/../includes/header.php';
?>

<div class="add-emp-page">
    <div class="page-header">
        <div>
            <h2>Add New Employee</h2>
            <p class="page-subtitle">Onboard a staff member, establish position assignment, initial salary, and login credentials.</p>
        </div>
        <div class="page-header-actions">
            <a href="employees.php" class="btn btn--secondary btn--sm">&larr; Back to Directory</a>
        </div>
    </div>

    <?php if ($error): ?>
        <div class="alert-box alert-box--error"><?= htmlspecialchars($error) ?></div>
    <?php endif; ?>
    <?php if ($success): ?>
        <div class="alert-box alert-box--success"><?= htmlspecialchars($success) ?></div>
    <?php endif; ?>

    <div class="card">
        <form method="POST" action="add_employee.php" class="add-emp-form">
            <?= csrfField() ?>

            <h3 class="edit-emp-section-title">1. Personal Details</h3>

            <div class="edit-emp-two-col">
                <div class="field-group">
                    <label for="first_name" class="field-label">First Name *</label>
                    <input type="text" id="first_name" name="first_name" required value="<?= htmlspecialchars($_POST['first_name'] ?? '') ?>" class="field-control">
                </div>
                <div class="field-group">
                    <label for="last_name" class="field-label">Last Name *</label>
                    <input type="text" id="last_name" name="last_name" required value="<?= htmlspecialchars($_POST['last_name'] ?? '') ?>" class="field-control">
                </div>
            </div>

            <div class="edit-emp-two-col">
                <div class="field-group">
                    <label for="work_email" class="field-label">Work Email Address *</label>
                    <input type="email" id="work_email" name="work_email" required value="<?= htmlspecialchars($_POST['work_email'] ?? '') ?>" class="field-control">
                </div>
                <div class="field-group">
                    <label for="phone_number" class="field-label">Phone Number</label>
                    <input type="text" id="phone_number" name="phone_number" value="<?= htmlspecialchars($_POST['phone_number'] ?? '') ?>" class="field-control">
                </div>
            </div>

            <h3 class="edit-emp-section-title">2. Organization &amp; Placement</h3>

            <div class="edit-emp-two-col">
                <div class="field-group">
                    <label for="department_id" class="field-label">Department</label>
                    <select id="department_id" name="department_id" class="field-control">
                        <option value="">-- Unassigned --</option>
                        <?php foreach ($departments as $d): ?>
                            <option value="<?= $d['department_id'] ?>"><?= htmlspecialchars($d['department_name']) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="field-group">
                    <label for="position_id" class="field-label">Job Position</label>
                    <select id="position_id" name="position_id" class="field-control">
                        <option value="">-- Unassigned --</option>
                        <?php foreach ($positions as $p): ?>
                            <option value="<?= $p['position_id'] ?>"><?= htmlspecialchars($p['job_title']) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
            </div>

            <div class="edit-emp-two-col">
                <div class="field-group">
                    <label for="manager_id" class="field-label">Reporting Manager</label>
                    <select id="manager_id" name="manager_id" class="field-control">
                        <option value="">-- No Manager --</option>
                        <?php foreach ($managers as $m): ?>
                            <option value="<?= $m['employee_id'] ?>"><?= htmlspecialchars($m['first_name'] . ' ' . $m['last_name']) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="field-group">
                    <label for="location_id" class="field-label">Work Location</label>
                    <select id="location_id" name="location_id" class="field-control">
                        <option value="">-- Unassigned --</option>
                        <?php foreach ($locations as $loc): ?>
                            <option value="<?= $loc['location_id'] ?>"><?= htmlspecialchars($loc['location_name']) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
            </div>

            <h3 class="edit-emp-section-title">3. Employment &amp; Initial Pay</h3>

            <div class="add-emp-three-col">
                <div class="field-group">
                    <label for="employment_status" class="field-label">Employment Status *</label>
                    <select id="employment_status" name="employment_status" required class="field-control">
                        <option value="active" selected>Active</option>
                        <option value="on_leave">On Leave</option>
                    </select>
                </div>
                <div class="field-group">
                    <label for="employment_type" class="field-label">Employment Type *</label>
                    <select id="employment_type" name="employment_type" required class="field-control">
                        <option value="full_time" selected>Full Time</option>
                        <option value="part_time">Part Time</option>
                        <option value="contractor">Contractor</option>
                    </select>
                </div>
                <div class="field-group">
                    <label for="hire_date" class="field-label">Hire Date *</label>
                    <input type="date" id="hire_date" name="hire_date" required value="<?= date('Y-m-d') ?>" class="field-control">
                </div>
            </div>

            <div class="add-emp-three-col">
                <div class="field-group">
                    <label for="pay_type_id" class="field-label">Pay Model</label>
                    <select id="pay_type_id" name="pay_type_id" class="field-control">
                        <option value="">-- Select Model --</option>
                        <?php foreach ($payTypes as $pt): ?>
                            <option value="<?= $pt['pay_type_id'] ?>"><?= htmlspecialchars($pt['type_name']) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="field-group">
                    <label for="pay_rate" class="field-label">Starting Pay Rate / Salary ($)</label>
                    <input type="number" step="0.01" min="0" id="pay_rate" name="pay_rate" placeholder="e.g. 25.50 or 65000.00" class="field-control">
                </div>
                <div class="field-group">
                    <label for="pay_frequency" class="field-label">Pay Frequency</label>
                    <select id="pay_frequency" name="pay_frequency" class="field-control">
                        <option value="hourly">Hourly</option>
                        <option value="weekly">Weekly</option>
                        <option value="bi_weekly" selected>Bi-Weekly</option>
                        <option value="semi_monthly">Semi-Monthly</option>
                        <option value="monthly">Monthly</option>
                    </select>
                </div>
            </div>

            <!-- USER ACCOUNT PROVISIONING -->
            <h3 class="edit-emp-section-title">4. Portal User Account Provisioning</h3>

            <div class="field-group">
                <span class="field-label">Create Portal Login Credentials *</span>

                <div class="choice-card-grid">
                    <label class="choice-card is-selected" id="label_create_yes">
                        <input type="radio" name="create_user_account" value="1" checked onchange="toggleUserAccountSection()">
                        <span class="choice-card-body">
                            <strong class="choice-card-title">Create Portal User Account</strong>
                            <span class="choice-card-desc">Provision login credentials for time clocking, leave requests, and portal dashboard access.</span>
                        </span>
                    </label>

                    <label class="choice-card" id="label_create_no">
                        <input type="radio" name="create_user_account" value="0" onchange="toggleUserAccountSection()">
                        <span class="choice-card-body">
                            <strong class="choice-card-title">Directory Entry Only</strong>
                            <span class="choice-card-desc">Add to directory without creating a web login account (can be provisioned later).</span>
                        </span>
                    </label>
                </div>
            </div>

            <!-- PROVISIONING FIELDS CONTAINER -->
            <div id="user_account_fields" class="add-emp-provision-box">
                <div class="edit-emp-two-col">
                    <div class="field-group">
                        <label for="username" class="field-label">Portal Username *</label>
                        <input type="text" id="username" name="username" placeholder="e.g. jdoe" class="field-control">
                    </div>
                    <div class="field-group">
                        <label for="password" class="field-label">Initial Password *</label>
                        <input type="password" id="password" name="password" placeholder="Enter initial password" class="field-control">
                    </div>
                </div>

                <!-- Account Status Cards -->
                <div class="field-group">
                    <span class="field-label">Account Status *</span>
                    <div class="choice-card-grid">
                        <label class="choice-card is-selected" id="label_acc_act">
                            <input type="radio" name="is_active_account" value="1" checked onchange="updateAccountStateStyles()">
                            <span class="choice-card-body">
                                <strong class="choice-card-title">Active Portal Access</strong>
                                <span class="choice-card-desc">Allow employee to sign in immediately upon setup.</span>
                            </span>
                        </label>

                        <label class="choice-card" id="label_acc_dis">
                            <input type="radio" name="is_active_account" value="0" onchange="updateAccountStateStyles()">
                            <span class="choice-card-body">
                                <strong class="choice-card-title">Disabled Access</strong>
                                <span class="choice-card-desc">Keep account inactive until explicit admin activation.</span>
                            </span>
                        </label>
                    </div>
                </div>

                <!-- RBAC Role Selection Cards -->
                <div class="field-group">
                    <span class="field-label">Assigned System RBAC Roles</span>

                    <div class="role-card-grid">
                        <?php foreach ($allRoles as $role):
                            $isDefaultEmp = ($role['role_name'] === 'employee');
                        ?>
                            <label class="choice-card <?= $isDefaultEmp ? 'is-selected' : '' ?>" id="role_card_<?= $role['role_id'] ?>">
                                <input type="checkbox" name="roles[]" value="<?= $role['role_id'] ?>" <?= $isDefaultEmp ? 'checked' : '' ?> onchange="updateRoleCardStyle(this, 'role_card_<?= $role['role_id'] ?>')">
                                <span class="choice-card-body">
                                    <strong class="choice-card-title role-card-name"><?= htmlspecialchars($role['role_name']) ?></strong>
                                    <span class="choice-card-desc"><?= htmlspecialchars($role['description'] ?? 'System role privileges') ?></span>
                                </span>
                            </label>
                        <?php endforeach; ?>
                    </div>
                </div>
            </div>

            <button type="submit" class="btn btn--full">Complete Employee Onboarding</button>
        </form>
    </div>
</div>

<script>
function toggleUserAccountSection() {
    const createYes = document.querySelector('input[name="create_user_account"][value="1"]').checked;
    const fieldsBox = document.getElementById('user_account_fields');

    document.getElementById('label_create_yes').classList.toggle('is-selected', createYes);
    document.getElementById('label_create_no').classList.toggle('is-selected', !createYes);

    fieldsBox.classList.toggle('is-hidden', !createYes);
}

function updateAccountStateStyles() {
    const isAct = document.querySelector('input[name="is_active_account"][value="1"]').checked;
    const actLabel = document.getElementById('label_acc_act');
    const disLabel = document.getElementById('label_acc_dis');

    if (actLabel && disLabel) {
        actLabel.classList.toggle('is-selected', isAct);
        disLabel.classList.toggle('is-selected', !isAct);
    }
}

function updateRoleCardStyle(checkbox, containerId) {
    const card = document.getElementById(containerId);
    if (card) {
        card.classList.toggle('is-selected', checkbox.checked);
    }
}

// Initial sync
toggleUserAccountSection();
updateAccountStateStyles();
</script>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>
