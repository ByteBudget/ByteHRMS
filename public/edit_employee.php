<?php
// public/edit_employee.php - Master Employee Profile, RBAC Roles, Benefits & Salary Management
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/email_queue.php';
require_once __DIR__ . '/../includes/avatar.php';
require_once __DIR__ . '/../includes/document_widget.php';
require_once __DIR__ . '/../includes/citations.php';

requireLogin();

if (!hasRole('admin') && !hasRole('hr_specialist') && !hasRole('manager')) {
    http_response_code(403);
    $pageTitle = 'Access Denied';
    require_once __DIR__ . '/../includes/header.php';
    echo '<div class="alert-box alert-box--error"><strong>Access Denied:</strong> You do not have permission to edit employee records.</div>';
    require_once __DIR__ . '/../includes/footer.php';
    exit;
}

$employeeId = filter_input(INPUT_GET, 'id', FILTER_VALIDATE_INT);
if (!$employeeId && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $employeeId = filter_input(INPUT_POST, 'employee_id', FILTER_VALIDATE_INT);
}

if (!$employeeId) {
    header('Location: employees.php');
    exit;
}

// Verify target employee exists before processing POST actions
$existsStmt = $pdo->prepare('SELECT employee_id FROM employees WHERE employee_id = :id LIMIT 1');
$existsStmt->execute(['id' => $employeeId]);
if (!$existsStmt->fetchColumn()) {
    header('Location: employees.php');
    exit;
}

$error   = '';
$success = '';

// Fetch Dropdown Lookups
$departments = $pdo->query('SELECT department_id, department_name FROM departments ORDER BY department_name ASC')->fetchAll();
$positions   = $pdo->query('SELECT position_id, job_title, min_salary, max_salary FROM job_positions ORDER BY job_title ASC')->fetchAll();
$locations   = $pdo->query('SELECT location_id, location_name FROM locations WHERE is_active = TRUE ORDER BY location_name ASC')->fetchAll();
$plansList   = $pdo->query('SELECT plan_id, plan_name, provider_name FROM benefit_plans ORDER BY plan_name ASC')->fetchAll();
$payTypes    = $pdo->query('SELECT pay_type_id, type_name FROM pay_types ORDER BY pay_type_id ASC')->fetchAll();
$allRoles    = $pdo->query('SELECT role_id, role_name, description FROM roles ORDER BY role_id ASC')->fetchAll();

$mgrStmt = $pdo->prepare('SELECT employee_id, first_name, last_name FROM employees WHERE employee_id != :id AND employment_status != "terminated" ORDER BY last_name ASC');
$mgrStmt->execute(['id' => $employeeId]);
$managers = $mgrStmt->fetchAll();

// Handle All Form Submissions
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verifyCsrf();

    $action = $_POST['action'] ?? 'update_profile';

    if ($action === 'delete_employee') {
        $currentUserId = (int)($_SESSION['user_id'] ?? 0);
        $currentEmpId  = !empty($_SESSION['employee_id']) ? (int)$_SESSION['employee_id'] : 0;

        $delTargetStmt = $pdo->prepare('
            SELECT e.employee_id, e.user_id, e.first_name, e.last_name, e.work_email, e.employment_status,
                   u.username
            FROM employees e
            LEFT JOIN users u ON e.user_id = u.user_id
            WHERE e.employee_id = :id
            LIMIT 1
        ');
        $delTargetStmt->execute(['id' => $employeeId]);
        $delTarget = $delTargetStmt->fetch(PDO::FETCH_ASSOC);

        if (!hasRole('admin') && !hasRole('hr_specialist')) {
            $error = 'You do not have permission to delete employee records.';
        } elseif (!$delTarget) {
            $error = 'Employee record not found.';
        } elseif (($currentEmpId > 0 && $currentEmpId === $employeeId) || (!empty($delTarget['user_id']) && (int)$delTarget['user_id'] === $currentUserId)) {
            $error = 'You cannot delete your own active employee account.';
        } else {
            try {
                $linkedUserId = !empty($delTarget['user_id']) ? (int)$delTarget['user_id'] : null;

                removeEmployeeAvatar($pdo, $employeeId);

                $pdo->beginTransaction();

                $delEmpStmt = $pdo->prepare('DELETE FROM employees WHERE employee_id = :id');
                $delEmpStmt->execute(['id' => $employeeId]);

                if ($linkedUserId) {
                    $otherEmpStmt = $pdo->prepare('SELECT COUNT(*) FROM employees WHERE user_id = :uid');
                    $otherEmpStmt->execute(['uid' => $linkedUserId]);
                    if ((int)$otherEmpStmt->fetchColumn() === 0) {
                        $delUserStmt = $pdo->prepare('DELETE FROM users WHERE user_id = :uid');
                        $delUserStmt->execute(['uid' => $linkedUserId]);
                    }
                }

                $pdo->commit();

                $deletedName = trim((string)($delTarget['first_name'] ?? '') . ' ' . (string)($delTarget['last_name'] ?? ''));
                logAudit(
                    $pdo,
                    'employee.deleted',
                    'employee',
                    $employeeId,
                    'Deleted employee "' . ($deletedName !== '' ? $deletedName : ('#' . $employeeId)) . '" (#' . $employeeId . ')',
                    [
                        'employee_id'       => $employeeId,
                        'user_id'           => $linkedUserId,
                        'first_name'        => $delTarget['first_name'] ?? null,
                        'last_name'         => $delTarget['last_name'] ?? null,
                        'work_email'        => $delTarget['work_email'] ?? null,
                        'employment_status' => $delTarget['employment_status'] ?? null,
                        'username'          => $delTarget['username'] ?? null,
                    ],
                    null
                );

                header('Location: employees.php?deleted=1');
                exit;
            } catch (Throwable $e) {
                if ($pdo->inTransaction()) { $pdo->rollBack(); }
                $error = 'Failed to delete employee: ' . $e->getMessage();
            }
        }
    } elseif ($action === 'reset_password_email') {
        $targetStmt = $pdo->prepare('
            SELECT e.employee_id, e.user_id, e.first_name, e.last_name, e.work_email,
                   u.username, u.email AS user_email, u.is_ldap_user
            FROM employees e
            LEFT JOIN users u ON e.user_id = u.user_id
            WHERE e.employee_id = :id
            LIMIT 1
        ');
        $targetStmt->execute(['id' => $employeeId]);
        $targetEmp = $targetStmt->fetch(PDO::FETCH_ASSOC);

        if (!hasRole('admin') && !hasRole('hr_specialist')) {
            $error = 'You do not have permission to send password reset emails.';
        } elseif (!$targetEmp || empty($targetEmp['user_id'])) {
            $error = 'This employee does not have a linked portal user account.';
        } elseif (!empty($targetEmp['is_ldap_user'])) {
            $error = 'Password resets are disabled for directory / LDAP accounts. Please manage passwords in your directory service.';
        } else {
            $recipientEmail = trim((string)($targetEmp['work_email'] ?? ''));
            if ($recipientEmail === '') {
                $recipientEmail = trim((string)($targetEmp['user_email'] ?? ''));
            }

            if ($recipientEmail === '' || !filter_var($recipientEmail, FILTER_VALIDATE_EMAIL)) {
                $error = 'No valid email address is available for this employee.';
            } else {
                try {
                    $tempPassword = bin2hex(random_bytes(6)) . '!';
                    $newHash = password_hash($tempPassword, PASSWORD_BCRYPT);

                    $resetStmt = $pdo->prepare('
                        UPDATE users
                        SET password_hash = :hash, failed_login_attempts = 0, locked_until = NULL
                        WHERE user_id = :uid AND is_ldap_user = 0
                    ');
                    $resetStmt->execute([
                        'hash' => $newHash,
                        'uid'  => (int)$targetEmp['user_id'],
                    ]);

                    if ($resetStmt->rowCount() === 0) {
                        $error = 'Unable to reset password for this account.';
                    } else {
                        $fullName = trim((string)($targetEmp['first_name'] ?? '') . ' ' . (string)($targetEmp['last_name'] ?? ''));
                        $username = (string)($targetEmp['username'] ?? '');
                        $subject  = 'Your Account Password Reset';
                        $bodyText = "Hi " . ($fullName !== '' ? $fullName : 'there') . ",\n\n"
                                  . "Your portal password has been reset.\n\n"
                                  . ($username !== '' ? "Username: {$username}\n" : '')
                                  . "Temporary Password: {$tempPassword}\n\n"
                                  . "Please sign in and update your password in Settings.\n";

                        $queueId = enqueueEmail(
                            $pdo,
                            $recipientEmail,
                            $subject,
                            $bodyText,
                            $fullName !== '' ? $fullName : null
                        );

                        if ($queueId !== false) {
                            logAudit(
                                $pdo,
                                'user.password_reset_queued',
                                'employee',
                                $employeeId,
                                'Queued password reset email to employee #' . $employeeId,
                                null,
                                [
                                    'user_id'        => (int)$targetEmp['user_id'],
                                    'queue_id'       => $queueId,
                                    'email_queued'   => true,
                                    'password_reset' => true,
                                ]
                            );
                            $success = 'Password reset and queued for email delivery to ' . htmlspecialchars($recipientEmail) . '.';
                        } else {
                            $error = 'Password was reset, but queuing the email failed. Please check the email queue.';
                        }
                    }
                } catch (Throwable $e) {
                    error_log('Password reset email error: ' . $e->getMessage());
                    $error = 'Failed to reset password and queue email.';
                }
            }
        }
    } elseif ($action === 'update_profile') {
        // 1. Personal & Employment Data
        $firstName         = trim($_POST['first_name'] ?? '');
        $lastName          = trim($_POST['last_name'] ?? '');
        $workEmail         = trim($_POST['work_email'] ?? '');
        $personalEmail     = trim($_POST['personal_email'] ?? '');
        $phoneNumber       = trim($_POST['phone_number'] ?? '');
        $businessPhone     = trim($_POST['business_phone'] ?? '');
        $businessExtension = trim($_POST['business_extension'] ?? '');
        $bio               = trim($_POST['bio'] ?? '');
        $departmentId      = !empty($_POST['department_id']) ? (int)$_POST['department_id'] : null;
        $positionId        = !empty($_POST['position_id']) ? (int)$_POST['position_id'] : null;
        $managerId         = !empty($_POST['manager_id']) ? (int)$_POST['manager_id'] : null;
        $locationId        = !empty($_POST['location_id']) ? (int)$_POST['location_id'] : null;
        $employmentStatus  = $_POST['employment_status'] ?? 'active';
        $employmentType    = $_POST['employment_type'] ?? 'full_time';
        $hireDate          = $_POST['hire_date'] ?? '';
        $terminationDate   = !empty($_POST['termination_date']) ? $_POST['termination_date'] : null;
        $removeAvatar      = ($_POST['remove_profile_picture'] ?? '0') === '1';

        // 2. User Account Data
        $username      = trim($_POST['username'] ?? '');
        $newPassword   = $_POST['new_password'] ?? '';
        $isActiveAcc   = ($_POST['is_active_account'] ?? '0') === '1';
        $selectedRoles = $_POST['roles'] ?? [];

        // 3. Benefit Enrollment Data
        $selectedPlanId       = !empty($_POST['plan_id']) ? (int)$_POST['plan_id'] : null;
        $coverageTier         = $_POST['coverage_tier'] ?? 'individual';
        $employeeContribution = (float)($_POST['employee_contribution'] ?? 0.00);
        $employerContribution = (float)($_POST['employer_contribution'] ?? 0.00);

        if (empty($firstName) || empty($lastName) || empty($workEmail) || empty($hireDate)) {
            $error = 'First Name, Last Name, Work Email, and Hire Date are required.';
        } elseif (!filter_var($workEmail, FILTER_VALIDATE_EMAIL)) {
            $error = 'Please provide a valid work email address.';
        } elseif ($personalEmail !== '' && !filter_var($personalEmail, FILTER_VALIDATE_EMAIL)) {
            $error = 'Please provide a valid personal email address.';
        } else {
            try {
                // Capture pre-update snapshot for audit log
                $beforeStmt = $pdo->prepare('
                    SELECT e.user_id, e.first_name, e.last_name, e.work_email, e.personal_email,
                           e.phone_number, e.business_phone, e.business_extension, e.bio,
                           e.department_id, e.position_id, e.manager_id, e.location_id,
                           e.employment_status, e.employment_type, e.hire_date, e.termination_date,
                           u.username, u.is_active AS user_active, u.is_ldap_user
                    FROM employees e
                    LEFT JOIN users u ON e.user_id = u.user_id
                    WHERE e.employee_id = :id
                    LIMIT 1
                ');
                $beforeStmt->execute(['id' => $employeeId]);
                $beforeRow = $beforeStmt->fetch(PDO::FETCH_ASSOC) ?: [];

                if (!empty($beforeRow['is_ldap_user']) && $newPassword !== '') {
                    throw new RuntimeException('Cannot set a local password for an LDAP / directory user.');
                }

                $beforeRoles = [];
                if (!empty($beforeRow['user_id'])) {
                    $bRoleStmt = $pdo->prepare('
                        SELECT r.role_name
                        FROM roles r
                        JOIN user_account_roles uar ON r.role_id = uar.role_id
                        WHERE uar.user_id = :uid
                        ORDER BY r.role_name ASC
                    ');
                    $bRoleStmt->execute(['uid' => $beforeRow['user_id']]);
                    $beforeRoles = $bRoleStmt->fetchAll(PDO::FETCH_COLUMN);
                }

                $oldAuditState = [
                    'first_name'         => $beforeRow['first_name'] ?? null,
                    'last_name'          => $beforeRow['last_name'] ?? null,
                    'work_email'         => $beforeRow['work_email'] ?? null,
                    'has_personal_email' => !empty($beforeRow['personal_email']),
                    'has_phone'          => !empty($beforeRow['phone_number']),
                    'has_business_phone' => !empty($beforeRow['business_phone']),
                    'business_extension' => $beforeRow['business_extension'] ?? null,
                    'has_bio'            => !empty($beforeRow['bio']),
                    'department_id'      => $beforeRow['department_id'] !== null ? (int)$beforeRow['department_id'] : null,
                    'position_id'        => $beforeRow['position_id'] !== null ? (int)$beforeRow['position_id'] : null,
                    'manager_id'         => $beforeRow['manager_id'] !== null ? (int)$beforeRow['manager_id'] : null,
                    'location_id'        => $beforeRow['location_id'] !== null ? (int)$beforeRow['location_id'] : null,
                    'employment_status'  => $beforeRow['employment_status'] ?? null,
                    'employment_type'    => $beforeRow['employment_type'] ?? null,
                    'hire_date'          => $beforeRow['hire_date'] ?? null,
                    'termination_date'   => $beforeRow['termination_date'] ?? null,
                    'username'           => $beforeRow['username'] ?? null,
                    'user_active'        => isset($beforeRow['user_active']) ? (bool)$beforeRow['user_active'] : null,
                    'roles'              => $beforeRoles,
                ];

                $pdo->beginTransaction();

                // Encrypt sensitive PII fields before saving
                $encryptedPersonalEmail = $personalEmail !== '' ? encryptField($personalEmail) : null;
                $encryptedPhone         = $phoneNumber !== '' ? encryptField($phoneNumber) : null;
                $encryptedBusinessPhone = $businessPhone !== '' ? encryptField($businessPhone) : null;

                // Update Employee Details
                $updateEmpStmt = $pdo->prepare('
                    UPDATE employees SET
                        first_name = :first_name, last_name = :last_name, work_email = :work_email,
                        personal_email = :personal_email, phone_number = :phone_number,
                        business_phone = :business_phone, business_extension = :business_extension,
                        bio = :bio, department_id = :department_id, position_id = :position_id,
                        manager_id = :manager_id, location_id = :location_id, employment_status = :employment_status,
                        employment_type = :employment_type, hire_date = :hire_date, termination_date = :termination_date
                    WHERE employee_id = :employee_id
                ');
                $updateEmpStmt->execute([
                    'first_name'         => $firstName,
                    'last_name'          => $lastName,
                    'work_email'         => $workEmail,
                    'personal_email'     => $encryptedPersonalEmail,
                    'phone_number'       => $encryptedPhone,
                    'business_phone'     => $encryptedBusinessPhone,
                    'business_extension' => $businessExtension !== '' ? $businessExtension : null,
                    'bio'                => $bio !== '' ? $bio : null,
                    'department_id'      => $departmentId,
                    'position_id'        => $positionId,
                    'manager_id'         => $managerId,
                    'location_id'        => $locationId,
                    'employment_status'  => $employmentStatus,
                    'employment_type'    => $employmentType,
                    'hire_date'          => $hireDate,
                    'termination_date'   => $terminationDate,
                    'employee_id'        => $employeeId
                ]);

                // Update User Account & Roles if linked
                $userIdStmt = $pdo->prepare('SELECT user_id FROM employees WHERE employee_id = :id LIMIT 1');
                $userIdStmt->execute(['id' => $employeeId]);
                $linkedUserId = $userIdStmt->fetchColumn();

                if ($linkedUserId) {
                    if (!empty($username)) {
                        $upUserStmt = $pdo->prepare('UPDATE users SET username = :u, is_active = :act WHERE user_id = :uid');
                        $upUserStmt->execute(['u' => $username, 'act' => $isActiveAcc ? 1 : 0, 'uid' => $linkedUserId]);
                    }

                    if (!empty($newPassword) && empty($beforeRow['is_ldap_user'])) {
                        $newHash = password_hash($newPassword, PASSWORD_BCRYPT);
                        $passStmt = $pdo->prepare('UPDATE users SET password_hash = :hash WHERE user_id = :uid AND is_ldap_user = 0');
                        $passStmt->execute(['hash' => $newHash, 'uid' => $linkedUserId]);
                    }

                    // Update User Roles
                    $delRoles = $pdo->prepare('DELETE FROM user_account_roles WHERE user_id = :uid');
                    $delRoles->execute(['uid' => $linkedUserId]);

                    if (!empty($selectedRoles)) {
                        $insRole = $pdo->prepare('INSERT INTO user_account_roles (user_id, role_id) VALUES (:uid, :rid)');
                        foreach ($selectedRoles as $rId) {
                            $insRole->execute(['uid' => $linkedUserId, 'rid' => (int)$rId]);
                        }
                    }
                }

                // Add Benefit Plan Enrollment
                $newEnrollmentId = null;
                if ($selectedPlanId) {
                    $addBenStmt = $pdo->prepare('
                        INSERT INTO benefit_enrollments (employee_id, plan_id, coverage_tier, employee_contribution, employer_contribution, start_date)
                        VALUES (:emp_id, :plan_id, :tier, :emp_cost, :empr_cost, CURRENT_DATE())
                    ');
                    $addBenStmt->execute([
                        'emp_id'    => $employeeId,
                        'plan_id'   => $selectedPlanId,
                        'tier'      => $coverageTier,
                        'emp_cost'  => $employeeContribution,
                        'empr_cost' => $employerContribution
                    ]);
                    $newEnrollmentId = $pdo->lastInsertId();
                }

                $pdo->commit();

                // Process Profile Picture Upload or Removal
                $hasNewAvatar = isset($_FILES['profile_picture'])
                    && is_array($_FILES['profile_picture'])
                    && ($_FILES['profile_picture']['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE;

                if ($hasNewAvatar) {
                    uploadEmployeeAvatar($pdo, $employeeId, $_FILES['profile_picture']);
                } elseif ($removeAvatar) {
                    removeEmployeeAvatar($pdo, $employeeId);
                }

                // Resolve updated role names for audit state
                $afterRoles = [];
                if ($linkedUserId) {
                    $aRoleStmt = $pdo->prepare('
                        SELECT r.role_name
                        FROM roles r
                        JOIN user_account_roles uar ON r.role_id = uar.role_id
                        WHERE uar.user_id = :uid
                        ORDER BY r.role_name ASC
                    ');
                    $aRoleStmt->execute(['uid' => $linkedUserId]);
                    $afterRoles = $aRoleStmt->fetchAll(PDO::FETCH_COLUMN);
                }

                $newAuditState = [
                    'first_name'         => $firstName,
                    'last_name'          => $lastName,
                    'work_email'         => $workEmail,
                    'has_personal_email' => $personalEmail !== '',
                    'has_phone'          => $phoneNumber !== '',
                    'has_business_phone' => $businessPhone !== '',
                    'business_extension' => $businessExtension !== '' ? $businessExtension : null,
                    'has_bio'            => $bio !== '',
                    'department_id'      => $departmentId,
                    'position_id'        => $positionId,
                    'manager_id'         => $managerId,
                    'location_id'        => $locationId,
                    'employment_status'  => $employmentStatus,
                    'employment_type'    => $employmentType,
                    'hire_date'          => $hireDate,
                    'termination_date'   => $terminationDate,
                    'username'           => $linkedUserId ? ($username !== '' ? $username : ($beforeRow['username'] ?? null)) : null,
                    'user_active'        => $linkedUserId ? $isActiveAcc : null,
                    'password_reset'     => $linkedUserId && empty($beforeRow['is_ldap_user']) && $newPassword !== '',
                    'roles'              => $afterRoles,
                ];

                logAudit(
                    $pdo,
                    'employee.updated',
                    'employee',
                    $employeeId,
                    'Updated profile for ' . $firstName . ' ' . $lastName . ' (#' . $employeeId . ')',
                    $oldAuditState,
                    $newAuditState
                );

                if ($selectedPlanId) {
                    logAudit(
                        $pdo,
                        'benefits.enrolled',
                        'benefit_enrollment',
                        $newEnrollmentId ?: null,
                        'Enrolled employee #' . $employeeId . ' (' . $firstName . ' ' . $lastName . ') in benefit plan #' . $selectedPlanId,
                        null,
                        [
                            'employee_id'           => $employeeId,
                            'plan_id'               => $selectedPlanId,
                            'coverage_tier'         => $coverageTier,
                            'employee_contribution' => $employeeContribution,
                            'employer_contribution' => $employerContribution,
                        ]
                    );
                }

                $success = 'Employee record and user profile updated successfully!';
            } catch (Throwable $e) {
                if ($pdo->inTransaction()) { $pdo->rollBack(); }
                $error = 'Failed to update employee profile: ' . $e->getMessage();
            }
        }
    } elseif ($action === 'update_salary') {
        // Handle Salary / Compensation History Update
        $payTypeId     = filter_input(INPUT_POST, 'pay_type_id', FILTER_VALIDATE_INT);
        $payRate       = (float)($_POST['pay_rate'] ?? 0);
        $commissionPct = (float)($_POST['commission_percentage'] ?? 0.00);
        $effectiveDate = $_POST['effective_date'] ?? date('Y-m-d');

        // Normalize and validate pay_frequency against MariaDB ENUM('weekly','bi_weekly','semi_monthly','monthly')
        $allowedFrequencies = ['weekly', 'bi_weekly', 'semi_monthly', 'monthly'];
        $rawFreq            = strtolower(str_replace(['-', ' '], '_', trim($_POST['pay_frequency'] ?? '')));
        $payFrequency       = in_array($rawFreq, $allowedFrequencies, true) ? $rawFreq : 'bi_weekly';

        if (!$payTypeId || $payRate <= 0 || empty($effectiveDate)) {
            $error = 'Please enter a valid pay rate, pay model, and effective date.';
        } else {
            try {
                // Capture prior active compensation for audit diff
                $prevCompStmt = $pdo->prepare('
                    SELECT ch.pay_type_id, pt.type_name, ch.pay_rate, ch.pay_frequency, ch.commission_percentage, ch.effective_date
                    FROM compensation_history ch
                    JOIN pay_types pt ON ch.pay_type_id = pt.pay_type_id
                    WHERE ch.employee_id = :emp_id AND (ch.end_date IS NULL OR ch.end_date >= :effective_date)
                    ORDER BY ch.effective_date DESC
                    LIMIT 1
                ');
                $prevCompStmt->execute(['emp_id' => $employeeId, 'effective_date' => $effectiveDate]);
                $prevComp = $prevCompStmt->fetch(PDO::FETCH_ASSOC) ?: null;

                $pdo->beginTransaction();

                // Expire active rate
                $previousEndDate = date('Y-m-d', strtotime('-1 day', strtotime($effectiveDate)));
                $expireStmt = $pdo->prepare('
                    UPDATE compensation_history
                    SET end_date = :prev_end
                    WHERE employee_id = :emp_id AND (end_date IS NULL OR end_date >= :effective_date)
                ');
                $expireStmt->execute(['prev_end' => $previousEndDate, 'emp_id' => $employeeId, 'effective_date' => $effectiveDate]);

                // Insert new rate
                $insStmt = $pdo->prepare('
                    INSERT INTO compensation_history
                    (employee_id, pay_type_id, pay_rate, pay_frequency, commission_percentage, effective_date, end_date)
                    VALUES (:emp_id, :pay_type, :rate, :freq, :comm, :eff_date, NULL)
                ');
                $insStmt->execute([
                    'emp_id'   => $employeeId,
                    'pay_type' => $payTypeId,
                    'rate'     => $payRate,
                    'freq'     => $payFrequency,
                    'comm'     => $commissionPct,
                    'eff_date' => $effectiveDate
                ]);
                $newCompId = $pdo->lastInsertId();

                $pdo->commit();

                logAudit(
                    $pdo,
                    'compensation.updated',
                    'employee',
                    $employeeId,
                    'Updated compensation for employee #' . $employeeId . ' effective ' . $effectiveDate,
                    $prevComp ? [
                        'pay_type_id'           => (int)$prevComp['pay_type_id'],
                        'pay_type'              => $prevComp['type_name'],
                        'pay_rate'              => (float)$prevComp['pay_rate'],
                        'pay_frequency'         => $prevComp['pay_frequency'],
                        'commission_percentage' => (float)$prevComp['commission_percentage'],
                        'effective_date'        => $prevComp['effective_date'],
                    ] : null,
                    [
                        'comp_id'               => $newCompId ? (int)$newCompId : null,
                        'pay_type_id'           => $payTypeId,
                        'pay_rate'              => $payRate,
                        'pay_frequency'         => $payFrequency,
                        'commission_percentage' => $commissionPct,
                        'effective_date'        => $effectiveDate,
                    ]
                );

                $success = 'Employee salary and compensation updated successfully!';
            } catch (Exception $e) {
                if ($pdo->inTransaction()) { $pdo->rollBack(); }
                $error = 'Failed to update salary: ' . $e->getMessage();
            }
        }
    } elseif ($action === 'add_emergency_contact') {
        $contactName  = trim($_POST['contact_name'] ?? '');
        $relationship = trim($_POST['relationship'] ?? '');
        $phoneNumber  = trim($_POST['phone_number'] ?? '');
        $altPhone     = trim($_POST['alternate_phone'] ?? '');
        $isPrimary    = isset($_POST['is_primary']) ? 1 : 0;

        if ($contactName === '' || $relationship === '' || $phoneNumber === '') {
            $error = 'Emergency contact name, relationship, and phone number are required.';
        } else {
            try {
                $pdo->beginTransaction();

                if ($isPrimary === 1) {
                    $clearStmt = $pdo->prepare(
                        'UPDATE emergency_contacts SET is_primary = 0 WHERE employee_id = :employee_id'
                    );
                    $clearStmt->execute(['employee_id' => $employeeId]);
                }

                $insertStmt = $pdo->prepare('
                    INSERT INTO emergency_contacts (
                        employee_id, contact_name, relationship, phone_number, alternate_phone, is_primary
                    ) VALUES (
                        :employee_id, :contact_name, :relationship, :phone_number, :alternate_phone, :is_primary
                    )
                ');
                $insertStmt->execute([
                    'employee_id'     => $employeeId,
                    'contact_name'    => $contactName,
                    'relationship'    => $relationship,
                    'phone_number'    => encryptField($phoneNumber),
                    'alternate_phone' => $altPhone !== '' ? encryptField($altPhone) : null,
                    'is_primary'      => $isPrimary,
                ]);
                $newContactId = $pdo->lastInsertId();

                $pdo->commit();

                logAudit(
                    $pdo,
                    'emergency_contact.added',
                    'employee',
                    $employeeId,
                    'Added emergency contact "' . $contactName . '" (' . $relationship . ') for employee #' . $employeeId,
                    null,
                    [
                        'contact_id'   => $newContactId ? (int)$newContactId : null,
                        'contact_name' => $contactName,
                        'relationship' => $relationship,
                        'is_primary'   => (bool)$isPrimary,
                    ]
                );

                $success = 'Emergency contact added successfully!';
            } catch (Throwable $e) {
                if ($pdo->inTransaction()) { $pdo->rollBack(); }
                $error = 'Failed to add emergency contact: ' . $e->getMessage();
            }
        }
    } elseif ($action === 'set_primary_emergency_contact') {
        $contactId = filter_input(INPUT_POST, 'contact_id', FILTER_VALIDATE_INT);

        if (!$contactId) {
            $error = 'Invalid emergency contact selected.';
        } else {
            try {
                $targetStmt = $pdo->prepare(
                    'SELECT contact_name, relationship, is_primary FROM emergency_contacts WHERE contact_id = :contact_id AND employee_id = :employee_id LIMIT 1'
                );
                $targetStmt->execute(['contact_id' => $contactId, 'employee_id' => $employeeId]);
                $targetContact = $targetStmt->fetch(PDO::FETCH_ASSOC);

                $pdo->beginTransaction();

                $clearStmt = $pdo->prepare(
                    'UPDATE emergency_contacts SET is_primary = 0 WHERE employee_id = :employee_id'
                );
                $clearStmt->execute(['employee_id' => $employeeId]);

                $primaryStmt = $pdo->prepare(
                    'UPDATE emergency_contacts SET is_primary = 1 WHERE contact_id = :contact_id AND employee_id = :employee_id'
                );
                $primaryStmt->execute([
                    'contact_id'  => $contactId,
                    'employee_id' => $employeeId,
                ]);

                $pdo->commit();

                if ($targetContact) {
                    logAudit(
                        $pdo,
                        'emergency_contact.primary_updated',
                        'employee',
                        $employeeId,
                        'Set "' . $targetContact['contact_name'] . '" as primary emergency contact for employee #' . $employeeId,
                        ['contact_id' => $contactId, 'is_primary' => (bool)$targetContact['is_primary']],
                        ['contact_id' => $contactId, 'is_primary' => true]
                    );
                }

                $success = 'Primary emergency contact updated!';
            } catch (Throwable $e) {
                if ($pdo->inTransaction()) { $pdo->rollBack(); }
                $error = 'Failed to update primary emergency contact: ' . $e->getMessage();
            }
        }
    } elseif ($action === 'delete_emergency_contact') {
        $contactId = filter_input(INPUT_POST, 'contact_id', FILTER_VALIDATE_INT);

        if (!$contactId) {
            $error = 'Invalid emergency contact selected.';
        } else {
            try {
                $targetStmt = $pdo->prepare(
                    'SELECT contact_name, relationship, is_primary FROM emergency_contacts WHERE contact_id = :contact_id AND employee_id = :employee_id LIMIT 1'
                );
                $targetStmt->execute(['contact_id' => $contactId, 'employee_id' => $employeeId]);
                $deletedContact = $targetStmt->fetch(PDO::FETCH_ASSOC);

                $deleteStmt = $pdo->prepare(
                    'DELETE FROM emergency_contacts WHERE contact_id = :contact_id AND employee_id = :employee_id'
                );
                $deleteStmt->execute([
                    'contact_id'  => $contactId,
                    'employee_id' => $employeeId,
                ]);

                if ($deletedContact && $deleteStmt->rowCount() > 0) {
                    logAudit(
                        $pdo,
                        'emergency_contact.deleted',
                        'employee',
                        $employeeId,
                        'Removed emergency contact "' . $deletedContact['contact_name'] . '" from employee #' . $employeeId,
                        [
                            'contact_id'   => $contactId,
                            'contact_name' => $deletedContact['contact_name'],
                            'relationship' => $deletedContact['relationship'],
                            'is_primary'   => (bool)$deletedContact['is_primary'],
                        ],
                        null
                    );
                }

                $success = 'Emergency contact removed.';
            } catch (Throwable $e) {
                $error = 'Failed to delete emergency contact: ' . $e->getMessage();
            }
        }
    } elseif ($action === 'add_citation') {
        try {
            $issuerEmpId = resolveIssuerEmployeeId($pdo, $_SESSION);
            if ($issuerEmpId === null) {
                throw new RuntimeException('Your user account is not linked to an employee record to issue write-ups.');
            }

            $newCitId = createCitation($pdo, [
                'employee_id'   => $employeeId,
                'issued_by'     => $issuerEmpId,
                'citation_type' => (string)($_POST['citation_type'] ?? ''),
                'incident_date' => (string)($_POST['incident_date'] ?? ''),
                'description'   => (string)($_POST['citation_description'] ?? ''),
                'action_plan'   => (string)($_POST['citation_action_plan'] ?? ''),
            ]);

            $success = 'Disciplinary write-up #' . $newCitId . ' recorded for this employee.';
        } catch (Throwable $e) {
            error_log('Add citation on edit_employee error: ' . $e->getMessage());
            $error = $e->getMessage();
        }
    } elseif ($action === 'delete_citation') {
        $citId = filter_input(INPUT_POST, 'citation_id', FILTER_VALIDATE_INT);
        try {
            if (!$citId || !deleteCitation($pdo, $citId)) {
                throw new RuntimeException('Unable to delete disciplinary record.');
            }
            $success = 'Disciplinary record #' . $citId . ' removed.';
        } catch (Throwable $e) {
            error_log('Delete citation on edit_employee error: ' . $e->getMessage());
            $error = $e->getMessage();
        }
    }
}

// Fetch Current Employee & User Record
$empStmt = $pdo->prepare('
    SELECT e.*, u.username, u.email AS user_email, u.is_active AS user_active, u.is_ldap_user,
           jp.job_title, jp.min_salary, jp.max_salary
    FROM employees e
    LEFT JOIN users u ON e.user_id = u.user_id
    LEFT JOIN job_positions jp ON e.position_id = jp.position_id
    WHERE e.employee_id = :id LIMIT 1
');
$empStmt->execute(['id' => $employeeId]);
$emp = $empStmt->fetch();

if (!$emp) {
    header('Location: employees.php');
    exit;
}

$isLdapAccount = !empty($emp['is_ldap_user']);
$effectiveEmployeeEmail = trim((string)($emp['work_email'] ?? '')) !== ''
    ? trim((string)$emp['work_email'])
    : trim((string)($emp['user_email'] ?? ''));

$decryptedPersonalEmail = !empty($emp['personal_email']) ? (decryptField((string)$emp['personal_email']) ?? '') : '';
$decryptedMobilePhone   = !empty($emp['phone_number']) ? (decryptField((string)$emp['phone_number']) ?? '') : '';
$decryptedBusinessPhone = !empty($emp['business_phone']) ? (decryptField((string)$emp['business_phone']) ?? '') : '';

$hasProfilePicture = !empty($emp['profile_picture']);
$avatarInitials    = strtoupper(
    mb_substr((string)($emp['first_name'] ?? ''), 0, 1) .
    mb_substr((string)($emp['last_name'] ?? ''), 0, 1)
);
$avatarCacheBuster = !empty($emp['updated_at']) ? strtotime((string)$emp['updated_at']) : time();

// Fetch Emergency Contacts & Decrypt Phone Numbers
$ecStmt = $pdo->prepare('
    SELECT contact_id, contact_name, relationship, phone_number, alternate_phone, is_primary
    FROM emergency_contacts
    WHERE employee_id = :employee_id
    ORDER BY is_primary DESC, contact_id ASC
');
$ecStmt->execute(['employee_id' => $employeeId]);
$emergencyContacts = $ecStmt->fetchAll();

foreach ($emergencyContacts as &$contact) {
    $contact['phone_decrypted'] = !empty($contact['phone_number'])
        ? (decryptField((string)$contact['phone_number']) ?? '')
        : '';
    $contact['alt_phone_decrypted'] = !empty($contact['alternate_phone'])
        ? (decryptField((string)$contact['alternate_phone']) ?? '')
        : '';
}
unset($contact);

// Fetch User Assigned Roles
$assignedRoles = [];
if ($emp['user_id']) {
    $roleStmt = $pdo->prepare('SELECT role_id FROM user_account_roles WHERE user_id = :uid');
    $roleStmt->execute(['uid' => $emp['user_id']]);
    $assignedRoles = $roleStmt->fetchAll(PDO::FETCH_COLUMN);
}

// Fetch Active Compensation
$currentCompStmt = $pdo->prepare('
    SELECT ch.*, pt.type_name
    FROM compensation_history ch
    JOIN pay_types pt ON ch.pay_type_id = pt.pay_type_id
    WHERE ch.employee_id = :emp_id AND (ch.end_date IS NULL OR ch.end_date >= CURRENT_DATE())
    ORDER BY ch.effective_date DESC LIMIT 1
');
$currentCompStmt->execute(['emp_id' => $employeeId]);
$currentComp = $currentCompStmt->fetch();

// Fetch Compensation Audit Trail
$compHistoryStmt = $pdo->prepare('
    SELECT ch.*, pt.type_name
    FROM compensation_history ch
    JOIN pay_types pt ON ch.pay_type_id = pt.pay_type_id
    WHERE ch.employee_id = :emp_id
    ORDER BY ch.effective_date DESC
');
$compHistoryStmt->execute(['emp_id' => $employeeId]);
$compHistory = $compHistoryStmt->fetchAll();

// Fetch Active Benefit Enrollments
$benStmt = $pdo->prepare('
    SELECT be.*, bp.plan_name, bp.provider_name
    FROM benefit_enrollments be
    JOIN benefit_plans bp ON be.plan_id = bp.plan_id
    WHERE be.employee_id = :id AND (be.end_date IS NULL OR be.end_date >= CURRENT_DATE())
');
$benStmt->execute(['id' => $employeeId]);
$activeEnrollments = $benStmt->fetchAll();

// Fetch Disciplinary Citations for this Employee
$citationTypes = getCitationTypes();
$employeeCitations = getFilteredCitations($pdo, ['employee_id' => $employeeId], $_SESSION);

$pageTitle = 'Edit Employee Profile #' . $emp['employee_id'];
require_once __DIR__ . '/../includes/header.php';
?>

<div class="edit-emp-page">
    <div class="page-header">
        <div>
            <h2>Edit Employee: <?= htmlspecialchars($emp['first_name'] . ' ' . $emp['last_name']) ?></h2>
            <p class="page-subtitle">Manage directory details, profile photo, user authentication, security roles, benefits, emergency contacts, pay rates, and write-ups.</p>
        </div>
        <div class="page-header-actions">
            <a href="citations.php?employee_id=<?= $employeeId ?>" class="btn btn--secondary btn--sm">Full Write-Ups Log</a>
            <a href="view_employee.php?id=<?= $employeeId ?>" class="btn btn--secondary btn--sm">View Profile</a>
            <a href="employees.php" class="btn btn--secondary btn--sm">&larr; Back to Directory</a>
        </div>
    </div>

    <?php if ($error): ?>
        <div class="alert-box alert-box--error"><?= htmlspecialchars($error) ?></div>
    <?php endif; ?>
    <?php if ($success): ?>
        <div class="alert-box alert-box--success"><?= htmlspecialchars($success) ?></div>
    <?php endif; ?>

    <div class="edit-emp-layout">
        <!-- LEFT COLUMN: MAIN EMPLOYEE FORM -->
        <div class="card edit-emp-col">
            <form method="POST" action="edit_employee.php?id=<?= $employeeId ?>" enctype="multipart/form-data" class="edit-emp-form">
                <?= csrfField() ?>
                <input type="hidden" name="action" value="update_profile">
                <input type="hidden" name="employee_id" value="<?= $employeeId ?>">

                <h3 class="edit-emp-section-title">Personal Information</h3>

                <div class="edit-emp-two-col">
                    <div class="field-group">
                        <label for="first_name" class="field-label">First Name *</label>
                        <input type="text" id="first_name" name="first_name" required value="<?= htmlspecialchars($emp['first_name']) ?>" class="field-control">
                    </div>
                    <div class="field-group">
                        <label for="last_name" class="field-label">Last Name *</label>
                        <input type="text" id="last_name" name="last_name" required value="<?= htmlspecialchars($emp['last_name']) ?>" class="field-control">
                    </div>
                </div>

                <div class="edit-emp-two-col">
                    <div class="field-group">
                        <label for="work_email" class="field-label">Work Email *</label>
                        <input type="email" id="work_email" name="work_email" required value="<?= htmlspecialchars($emp['work_email']) ?>" class="field-control">
                    </div>
                    <div class="field-group">
                        <label for="personal_email" class="field-label">Personal Email</label>
                        <input type="email" id="personal_email" name="personal_email" value="<?= htmlspecialchars($decryptedPersonalEmail) ?>" placeholder="name@example.com" class="field-control">
                    </div>
                </div>

                <div class="edit-emp-two-col">
                    <div class="field-group">
                        <label for="phone_number" class="field-label">Mobile / Personal Phone</label>
                        <input type="text" id="phone_number" name="phone_number" value="<?= htmlspecialchars($decryptedMobilePhone) ?>" placeholder="e.g. 555-123-4567" class="field-control">
                    </div>
                    <div class="edit-emp-business-phone-row">
                        <div class="field-group">
                            <label for="business_phone" class="field-label">Business Number</label>
                            <input type="text" id="business_phone" name="business_phone" value="<?= htmlspecialchars($decryptedBusinessPhone) ?>" placeholder="e.g. 555-987-6543" class="field-control">
                        </div>
                        <div class="field-group">
                            <label for="business_extension" class="field-label">Ext.</label>
                            <input type="text" id="business_extension" name="business_extension" maxlength="25" value="<?= htmlspecialchars($emp['business_extension'] ?? '') ?>" placeholder="e.g. 402" class="field-control">
                        </div>
                    </div>
                </div>

                <div class="field-group">
                    <label for="bio" class="field-label">Bio</label>
                    <textarea id="bio" name="bio" rows="3" placeholder="Short summary of role, background, or responsibilities..." class="field-control edit-emp-bio-textarea"><?= htmlspecialchars($emp['bio'] ?? '') ?></textarea>
                </div>

                <h3 class="edit-emp-section-title">Job &amp; Organization</h3>

                <div class="edit-emp-two-col">
                    <div class="field-group">
                        <label for="department_id" class="field-label">Department</label>
                        <select id="department_id" name="department_id" class="field-control">
                            <option value="">-- Unassigned --</option>
                            <?php foreach ($departments as $d): ?>
                                <option value="<?= $d['department_id'] ?>" <?= $emp['department_id'] == $d['department_id'] ? 'selected' : '' ?>>
                                    <?= htmlspecialchars($d['department_name']) ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="field-group">
                        <label for="position_id" class="field-label">Job Position</label>
                        <select id="position_id" name="position_id" class="field-control">
                            <option value="">-- Unassigned --</option>
                            <?php foreach ($positions as $p): ?>
                                <option value="<?= $p['position_id'] ?>" <?= $emp['position_id'] == $p['position_id'] ? 'selected' : '' ?>>
                                    <?= htmlspecialchars($p['job_title']) ?>
                                </option>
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
                                <option value="<?= $m['employee_id'] ?>" <?= $emp['manager_id'] == $m['employee_id'] ? 'selected' : '' ?>>
                                    <?= htmlspecialchars($m['first_name'] . ' ' . $m['last_name']) ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="field-group">
                        <label for="location_id" class="field-label">Work Location</label>
                        <select id="location_id" name="location_id" class="field-control">
                            <option value="">-- Unassigned --</option>
                            <?php foreach ($locations as $loc): ?>
                                <option value="<?= $loc['location_id'] ?>" <?= $emp['location_id'] == $loc['location_id'] ? 'selected' : '' ?>>
                                    <?= htmlspecialchars($loc['location_name']) ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                </div>

                <h3 class="edit-emp-section-title">Employment Details</h3>

                <div class="edit-emp-two-col">
                    <div class="field-group">
                        <label for="employment_status" class="field-label">Employment Status *</label>
                        <select id="employment_status" name="employment_status" required class="field-control">
                            <option value="active" <?= $emp['employment_status'] === 'active' ? 'selected' : '' ?>>Active</option>
                            <option value="on_leave" <?= $emp['employment_status'] === 'on_leave' ? 'selected' : '' ?>>On Leave</option>
                            <option value="terminated" <?= $emp['employment_status'] === 'terminated' ? 'selected' : '' ?>>Terminated</option>
                        </select>
                    </div>
                    <div class="field-group">
                        <label for="employment_type" class="field-label">Employment Type *</label>
                        <select id="employment_type" name="employment_type" required class="field-control">
                            <option value="full_time" <?= $emp['employment_type'] === 'full_time' ? 'selected' : '' ?>>Full Time</option>
                            <option value="part_time" <?= $emp['employment_type'] === 'part_time' ? 'selected' : '' ?>>Part Time</option>
                            <option value="contractor" <?= $emp['employment_type'] === 'contractor' ? 'selected' : '' ?>>Contractor</option>
                        </select>
                    </div>
                </div>

                <div class="edit-emp-two-col">
                    <div class="field-group">
                        <label for="hire_date" class="field-label">Hire Date *</label>
                        <input type="date" id="hire_date" name="hire_date" required value="<?= htmlspecialchars($emp['hire_date']) ?>" class="field-control">
                    </div>
                    <div class="field-group">
                        <label for="termination_date" class="field-label">Termination Date</label>
                        <input type="date" id="termination_date" name="termination_date" value="<?= htmlspecialchars($emp['termination_date'] ?? '') ?>" class="field-control">
                    </div>
                </div>

                <!-- PROFILE PICTURE SECTION -->
                <h3 class="edit-emp-section-title">Profile Picture</h3>

                <div class="edit-emp-avatar-row">
                    <div class="edit-emp-avatar-preview" id="avatar_preview_box">
                        <?php if ($hasProfilePicture): ?>
                            <img src="avatar.php?id=<?= $employeeId ?>&v=<?= (int)$avatarCacheBuster ?>" alt="<?= htmlspecialchars($emp['first_name'] . ' ' . $emp['last_name']) ?>" id="avatar_preview_img">
                        <?php else: ?>
                            <span class="edit-emp-avatar-initials" id="avatar_preview_initials"><?= htmlspecialchars($avatarInitials ?: 'EMP') ?></span>
                            <img src="" alt="" id="avatar_preview_img" style="display: none;">
                        <?php endif; ?>
                    </div>

                    <div class="edit-emp-avatar-controls">
                        <div class="field-group">
                            <label for="profile_picture" class="field-label">Upload Photo (JPG, PNG, or WebP &bull; Max 5 MB)</label>
                            <input type="file" id="profile_picture" name="profile_picture" accept="image/jpeg,image/png,image/webp" class="field-control" onchange="previewEmployeeAvatar(this)">
                        </div>

                        <?php if ($hasProfilePicture): ?>
                            <label class="pin-checkbox-label">
                                <input type="checkbox" name="remove_profile_picture" value="1">
                                <span>Remove current profile picture when saving</span>
                            </label>
                        <?php endif; ?>
                    </div>
                </div>

                <!-- USER ACCOUNT & SECURITY ROLES -->
                <h3 class="edit-emp-section-title">User Account &amp; Access Credentials</h3>

                <?php if ($emp['user_id']): ?>
                    <div class="edit-emp-two-col">
                        <div class="field-group">
                            <label for="username" class="field-label">Portal Username</label>
                            <input type="text" id="username" name="username" value="<?= htmlspecialchars($emp['username'] ?? '') ?>" class="field-control">
                        </div>
                        <div class="field-group">
                            <?php if ($isLdapAccount): ?>
                                <span class="field-label">Password Management</span>
                                <div class="edit-emp-note-box">
                                    Managed by directory service (local password reset disabled).
                                </div>
                            <?php else: ?>
                                <label for="new_password" class="field-label">Set New Password (Leave blank to keep)</label>
                                <input type="password" id="new_password" name="new_password" placeholder="Leave blank to keep current" class="field-control">
                            <?php endif; ?>
                        </div>
                    </div>

                    <!-- User Account Active Card Toggle -->
                    <div class="field-group">
                        <span class="field-label">Portal Access Status *</span>
                        <div class="choice-card-grid">
                            <label class="choice-card <?= $emp['user_active'] ? 'is-selected' : '' ?>" id="label_acc_active">
                                <input type="radio" name="is_active_account" value="1" <?= $emp['user_active'] ? 'checked' : '' ?> onchange="updateAccountCardStyles()">
                                <span class="choice-card-body">
                                    <strong class="choice-card-title">Active Portal Access</strong>
                                    <span class="choice-card-desc">Permit employee to log in to time clock, dashboard, and portal.</span>
                                </span>
                            </label>

                            <label class="choice-card <?= !$emp['user_active'] ? 'is-selected' : '' ?>" id="label_acc_disabled">
                                <input type="radio" name="is_active_account" value="0" <?= !$emp['user_active'] ? 'checked' : '' ?> onchange="updateAccountCardStyles()">
                                <span class="choice-card-body">
                                    <strong class="choice-card-title">Disabled Account Access</strong>
                                    <span class="choice-card-desc">Block portal login while preserving employee directory history.</span>
                                </span>
                            </label>
                        </div>
                    </div>

                    <!-- RBAC Roles Selection Cards -->
                    <div class="field-group">
                        <span class="field-label">Assigned RBAC Security Roles</span>
                        <div class="role-card-grid">
                            <?php foreach ($allRoles as $role):
                                $isAssigned = in_array($role['role_id'], $assignedRoles);
                            ?>
                                <label class="choice-card <?= $isAssigned ? 'is-selected' : '' ?>" id="role_card_<?= $role['role_id'] ?>">
                                    <input type="checkbox" name="roles[]" value="<?= $role['role_id'] ?>" <?= $isAssigned ? 'checked' : '' ?> onchange="updateRoleCardStyle(this, 'role_card_<?= $role['role_id'] ?>')">
                                    <span class="choice-card-body">
                                        <strong class="choice-card-title role-card-name"><?= htmlspecialchars($role['role_name']) ?></strong>
                                        <span class="choice-card-desc"><?= htmlspecialchars($role['description'] ?? 'System role privileges') ?></span>
                                    </span>
                                </label>
                            <?php endforeach; ?>
                        </div>
                    </div>
                <?php else: ?>
                    <p class="edit-emp-muted">No user login account is currently linked to this employee profile.</p>
                <?php endif; ?>

                <!-- BENEFITS ENROLLMENT SECTION -->
                <h3 class="edit-emp-section-title">Active Benefit Plans</h3>

                <?php if (!empty($activeEnrollments)): ?>
                    <div class="table-responsive mobile-card-table-wrap">
                        <table class="mobile-card-table">
                            <thead>
                                <tr>
                                    <th>Plan Details</th>
                                    <th>Coverage Tier</th>
                                    <th>Employee Cost</th>
                                    <th>Employer Cost</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($activeEnrollments as $enr): ?>
                                    <tr>
                                        <td data-label="Plan Details" class="mobile-card-primary">
                                            <strong><?= htmlspecialchars($enr['plan_name']) ?></strong> (<?= htmlspecialchars($enr['provider_name']) ?>)
                                        </td>
                                        <td data-label="Coverage Tier"><?= htmlspecialchars(ucwords($enr['coverage_tier'])) ?></td>
                                        <td data-label="Employee Cost">$<?= number_format($enr['employee_contribution'], 2) ?>/mo</td>
                                        <td data-label="Employer Cost">$<?= number_format($enr['employer_contribution'], 2) ?>/mo</td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                <?php else: ?>
                    <p class="empty-state">No active benefit plan enrollments assigned.</p>
                <?php endif; ?>

                <!-- Add Benefit Plan Card -->
                <div class="benefit-enroll-box">
                    <h4 class="benefit-enroll-title">+ Enroll in Additional Benefit Plan</h4>

                    <div class="edit-emp-two-col">
                        <div class="field-group">
                            <label for="plan_id" class="field-label">Benefit Plan</label>
                            <select id="plan_id" name="plan_id" class="field-control">
                                <option value="">-- Select Plan --</option>
                                <?php foreach ($plansList as $plan): ?>
                                    <option value="<?= $plan['plan_id'] ?>">
                                        <?= htmlspecialchars($plan['plan_name']) ?> (<?= htmlspecialchars($plan['provider_name']) ?>)
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="field-group">
                            <label for="coverage_tier" class="field-label">Coverage Tier</label>
                            <select id="coverage_tier" name="coverage_tier" class="field-control">
                                <option value="individual">Individual Only</option>
                                <option value="spouse">Individual + Spouse</option>
                                <option value="family">Full Family</option>
                            </select>
                        </div>
                    </div>

                    <div class="edit-emp-two-col">
                        <div class="field-group">
                            <label for="employee_contribution" class="field-label">Employee Monthly ($)</label>
                            <input type="number" step="0.01" id="employee_contribution" name="employee_contribution" value="0.00" class="field-control">
                        </div>
                        <div class="field-group">
                            <label for="employer_contribution" class="field-label">Employer Monthly ($)</label>
                            <input type="number" step="0.01" id="employer_contribution" name="employer_contribution" value="0.00" class="field-control">
                        </div>
                    </div>
                </div>

                <div class="edit-emp-actions">
                    <button type="submit" class="btn edit-emp-save-btn">Save All Profile Changes</button>
                    <a href="employees.php" class="btn btn--secondary">Cancel</a>
                </div>
            </form>
        </div>

        <!-- RIGHT COLUMN: PASSWORD RESET, EMERGENCY CONTACTS, SALARY & WRITE-UPS -->
        <div class="edit-emp-col edit-emp-sidebar">
            <?php if (!empty($emp['user_id']) && (hasRole('admin') || hasRole('hr_specialist'))): ?>
                <div class="card" id="password-reset-section">
                    <h3 class="edit-emp-section-title edit-emp-section-title--compact">Email Password Reset</h3>

                    <?php if ($isLdapAccount): ?>
                        <p class="edit-emp-muted">
                            <strong>Directory Account:</strong> Password resets via email are disabled for LDAP users.
                        </p>
                    <?php elseif ($effectiveEmployeeEmail === ''): ?>
                        <p class="edit-emp-muted">
                            Add a work email or account email address before sending a password reset email.
                        </p>
                    <?php else: ?>
                        <p class="edit-emp-muted">
                            Generate a new temporary password and queue an email to <strong><?= htmlspecialchars($effectiveEmployeeEmail) ?></strong> so this employee can sign in.
                        </p>
                        <form method="POST" action="edit_employee.php?id=<?= $employeeId ?>#password-reset-section" onsubmit="return confirm('Reset this employee\'s password and queue a temporary password email?');" class="inline-form">
                            <?= csrfField() ?>
                            <input type="hidden" name="action" value="reset_password_email">
                            <input type="hidden" name="employee_id" value="<?= $employeeId ?>">
                            <button type="submit" class="btn btn--secondary btn--full">Send Password Reset Email</button>
                        </form>
                    <?php endif; ?>
                </div>
            <?php endif; ?>

            <!-- Emergency Contacts Card -->
            <div class="card" id="emergency-contacts-section">
                <h3 class="edit-emp-section-title edit-emp-section-title--compact">Emergency Contacts</h3>

                <?php if (!empty($emergencyContacts)): ?>
                    <div class="emergency-contact-list">
                        <?php foreach ($emergencyContacts as $contact): ?>
                            <div class="emergency-contact-item">
                                <div class="emergency-contact-head">
                                    <div class="emergency-contact-person">
                                        <strong><?= htmlspecialchars($contact['contact_name']) ?></strong>
                                        <span>(<?= htmlspecialchars($contact['relationship']) ?>)</span>
                                    </div>
                                    <?php if ((int)$contact['is_primary'] === 1): ?>
                                        <span class="status-badge status-badge--info">Primary</span>
                                    <?php endif; ?>
                                </div>

                                <div class="emergency-contact-phones">
                                    <div><strong>Phone:</strong> <?= htmlspecialchars($contact['phone_decrypted']) ?></div>
                                    <?php if ($contact['alt_phone_decrypted'] !== ''): ?>
                                        <div><strong>Alt Phone:</strong> <?= htmlspecialchars($contact['alt_phone_decrypted']) ?></div>
                                    <?php endif; ?>
                                </div>

                                <div class="action-btn-group emergency-contact-actions">
                                    <?php if ((int)$contact['is_primary'] !== 1): ?>
                                        <form method="POST" action="edit_employee.php?id=<?= $employeeId ?>#emergency-contacts-section" class="inline-form">
                                            <?= csrfField() ?>
                                            <input type="hidden" name="action" value="set_primary_emergency_contact">
                                            <input type="hidden" name="employee_id" value="<?= $employeeId ?>">
                                            <input type="hidden" name="contact_id" value="<?= (int)$contact['contact_id'] ?>">
                                            <button type="submit" class="btn btn--secondary btn--sm">Make Primary</button>
                                        </form>
                                    <?php endif; ?>

                                    <form method="POST" action="edit_employee.php?id=<?= $employeeId ?>#emergency-contacts-section" onsubmit="return confirm('Remove this emergency contact?');" class="inline-form">
                                        <?= csrfField() ?>
                                        <input type="hidden" name="action" value="delete_emergency_contact">
                                        <input type="hidden" name="employee_id" value="<?= $employeeId ?>">
                                        <input type="hidden" name="contact_id" value="<?= (int)$contact['contact_id'] ?>">
                                        <button type="submit" class="btn btn--danger btn--sm">Delete</button>
                                    </form>
                                </div>
                            </div>
                        <?php endforeach; ?>
                    </div>
                <?php else: ?>
                    <p class="empty-state">No emergency contacts recorded.</p>
                <?php endif; ?>

                <form method="POST" action="edit_employee.php?id=<?= $employeeId ?>#emergency-contacts-section" class="emergency-contact-form">
                    <?= csrfField() ?>
                    <input type="hidden" name="action" value="add_emergency_contact">
                    <input type="hidden" name="employee_id" value="<?= $employeeId ?>">

                    <div class="field-group">
                        <label for="ec_contact_name" class="field-label">Contact Name *</label>
                        <input type="text" id="ec_contact_name" name="contact_name" maxlength="100" required placeholder="e.g. Jane Doe" class="field-control">
                    </div>

                    <div class="field-group">
                        <label for="ec_relationship" class="field-label">Relationship *</label>
                        <input type="text" id="ec_relationship" name="relationship" maxlength="50" required placeholder="e.g. Spouse, Parent" class="field-control">
                    </div>

                    <div class="field-group">
                        <label for="ec_phone_number" class="field-label">Phone Number *</label>
                        <input type="text" id="ec_phone_number" name="phone_number" required placeholder="e.g. 555-123-4567" class="field-control">
                    </div>

                    <div class="field-group">
                        <label for="ec_alternate_phone" class="field-label">Alternate Phone</label>
                        <input type="text" id="ec_alternate_phone" name="alternate_phone" placeholder="Optional" class="field-control">
                    </div>

                    <label class="pin-checkbox-label">
                        <input type="checkbox" name="is_primary" value="1">
                        <span>Set as Primary Emergency Contact</span>
                    </label>

                    <button type="submit" class="btn btn--full">Add Emergency Contact</button>
                </form>
            </div>

            <!-- Current Salary Card -->
            <div class="card">
                <h3 class="edit-emp-section-title edit-emp-section-title--compact">Current Compensation</h3>

                <div class="comp-summary-block">
                    <span class="comp-meta-label">Pay Rate / Salary</span>
                    <div class="comp-rate-display">
                        <?php if ($currentComp): ?>
                            $<?= number_format($currentComp['pay_rate'], 2) ?>
                            <span class="comp-rate-freq">
                                / <?= strtolower(str_replace('_', '-', $currentComp['pay_frequency'])) ?>
                            </span>
                        <?php else: ?>
                            <span class="comp-rate-unset">Not Set</span>
                        <?php endif; ?>
                    </div>
                </div>

                <div class="comp-summary-block">
                    <span class="comp-meta-label">Pay Model</span>
                    <div class="comp-model-value">
                        <?= htmlspecialchars($currentComp['type_name'] ?? 'Unassigned') ?>
                    </div>
                </div>
            </div>

            <!-- Adjust Salary Form Card -->
            <?php if (hasRole('admin') || hasRole('hr_specialist')): ?>
                <div class="card">
                    <h3 class="edit-emp-section-title edit-emp-section-title--compact">Adjust Compensation Rate</h3>

                    <form method="POST" action="edit_employee.php?id=<?= $employeeId ?>" class="edit-emp-form">
                        <?= csrfField() ?>
                        <input type="hidden" name="action" value="update_salary">
                        <input type="hidden" name="employee_id" value="<?= $employeeId ?>">

                        <div class="field-group">
                            <label for="pay_type_id" class="field-label">Pay Model *</label>
                            <select id="pay_type_id" name="pay_type_id" required class="field-control">
                                <option value="">-- Select Model --</option>
                                <?php foreach ($payTypes as $pt): ?>
                                    <option value="<?= $pt['pay_type_id'] ?>" <?= ($currentComp && $currentComp['pay_type_id'] == $pt['pay_type_id']) ? 'selected' : '' ?>>
                                        <?= htmlspecialchars($pt['type_name']) ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>

                        <div class="field-group">
                            <label for="pay_rate" class="field-label">New Rate / Salary ($) *</label>
                            <input type="number" step="0.01" min="0.01" id="pay_rate" name="pay_rate" required placeholder="e.g. 75000.00" value="<?= htmlspecialchars($currentComp['pay_rate'] ?? '') ?>" class="field-control">
                        </div>

                        <div class="field-group">
                            <label for="pay_frequency" class="field-label">Pay Frequency *</label>
                            <select id="pay_frequency" name="pay_frequency" required class="field-control">
                                <option value="weekly" <?= ($currentComp && $currentComp['pay_frequency'] === 'weekly') ? 'selected' : '' ?>>Weekly</option>
                                <option value="bi_weekly" <?= (!$currentComp || $currentComp['pay_frequency'] === 'bi_weekly') ? 'selected' : '' ?>>Bi-Weekly</option>
                                <option value="semi_monthly" <?= ($currentComp && $currentComp['pay_frequency'] === 'semi_monthly') ? 'selected' : '' ?>>Semi-Monthly</option>
                                <option value="monthly" <?= ($currentComp && $currentComp['pay_frequency'] === 'monthly') ? 'selected' : '' ?>>Monthly</option>
                            </select>
                        </div>

                        <div class="field-group">
                            <label for="effective_date" class="field-label">Effective Date *</label>
                            <input type="date" id="effective_date" name="effective_date" required value="<?= date('Y-m-d') ?>" class="field-control">
                        </div>

                        <button type="submit" class="btn btn--full">Save Compensation Adjustment</button>
                    </form>
                </div>
            <?php endif; ?>

            <!-- Historical Compensation Audit Log -->
            <div class="card">
                <h3 class="edit-emp-section-title edit-emp-section-title--compact">Salary Audit Trail</h3>
                <?php if (!empty($compHistory)): ?>
                    <div class="table-responsive mobile-card-table-wrap">
                        <table class="mobile-card-table">
                            <thead>
                                <tr>
                                    <th>Effective</th>
                                    <th>Model</th>
                                    <th>Rate</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($compHistory as $h): ?>
                                    <tr>
                                        <td data-label="Effective"><?= date('M j, Y', strtotime($h['effective_date'])) ?></td>
                                        <td data-label="Model"><?= htmlspecialchars($h['type_name']) ?></td>
                                        <td data-label="Rate" class="mobile-card-accent"><strong>$<?= number_format($h['pay_rate'], 2) ?></strong></td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                <?php else: ?>
                    <p class="empty-state">No historical records found.</p>
                <?php endif; ?>
            </div>

            <!-- Disciplinary Actions & Write-Ups Card -->
            <div class="card" id="citations-section">
                <div class="card-head">
                    <h3 class="edit-emp-section-title edit-emp-section-title--compact">Disciplinary Write-Ups (<?= count($employeeCitations) ?>)</h3>
                    <a href="citations.php?employee_id=<?= $employeeId ?>" class="view-emp-link">Open Log</a>
                </div>

                <?php if (!empty($employeeCitations)): ?>
                    <div class="emergency-contact-list">
                        <?php foreach ($employeeCitations as $cit):
                            $typeKey    = (string)$cit['citation_type'];
                            $typeLabel  = $citationTypes[$typeKey] ?? ucwords(str_replace('_', ' ', $typeKey));
                            $badgeClass = match ($typeKey) {
                                'suspension', 'final_warning' => 'status-badge--danger',
                                'written_warning'             => 'status-badge--warning',
                                default                       => 'status-badge--info',
                            };
                            $issuerFull = trim((string)$cit['issuer_first_name'] . ' ' . (string)$cit['issuer_last_name']);
                        ?>
                            <div class="emergency-contact-item">
                                <div class="emergency-contact-head">
                                    <div class="emergency-contact-person">
                                        <strong><?= htmlspecialchars(date('M j, Y', strtotime((string)$cit['incident_date']))) ?></strong>
                                        <span>&middot; <?= htmlspecialchars($issuerFull) ?></span>
                                    </div>
                                    <span class="status-badge <?= htmlspecialchars($badgeClass) ?>"><?= htmlspecialchars($typeLabel) ?></span>
                                </div>
                                <div class="emergency-contact-phones">
                                    <div><?= nl2br(htmlspecialchars((string)$cit['description'])) ?></div>
                                    <?php if (!empty($cit['action_plan'])): ?>
                                        <div class="settings-subtext"><strong>Action Plan:</strong> <?= nl2br(htmlspecialchars((string)$cit['action_plan'])) ?></div>
                                    <?php endif; ?>
                                </div>
                                <div class="action-btn-group emergency-contact-actions">
                                    <form method="POST" action="edit_employee.php?id=<?= $employeeId ?>#citations-section" onsubmit="return confirm('Delete this disciplinary write-up?');" class="inline-form">
                                        <?= csrfField() ?>
                                        <input type="hidden" name="action" value="delete_citation">
                                        <input type="hidden" name="employee_id" value="<?= $employeeId ?>">
                                        <input type="hidden" name="citation_id" value="<?= (int)$cit['citation_id'] ?>">
                                        <button type="submit" class="btn btn--danger btn--sm">Delete</button>
                                    </form>
                                </div>
                            </div>
                        <?php endforeach; ?>
                    </div>
                <?php else: ?>
                    <p class="empty-state">No disciplinary write-ups recorded.</p>
                <?php endif; ?>

                <form method="POST" action="edit_employee.php?id=<?= $employeeId ?>#citations-section" class="emergency-contact-form">
                    <?= csrfField() ?>
                    <input type="hidden" name="action" value="add_citation">
                    <input type="hidden" name="employee_id" value="<?= $employeeId ?>">

                    <div class="field-group">
                        <label for="cit_type" class="field-label">Action Type *</label>
                        <select id="cit_type" name="citation_type" required class="field-control">
                            <?php foreach ($citationTypes as $key => $label): ?>
                                <option value="<?= htmlspecialchars($key) ?>"><?= htmlspecialchars($label) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>

                    <div class="field-group">
                        <label for="cit_incident_date" class="field-label">Incident Date *</label>
                        <input type="date" id="cit_incident_date" name="incident_date" required value="<?= date('Y-m-d') ?>" class="field-control">
                    </div>

                    <div class="field-group">
                        <label for="cit_description" class="field-label">Incident Description *</label>
                        <textarea id="cit_description" name="citation_description" rows="3" required placeholder="Describe the incident or policy violation..." class="field-control edit-emp-bio-textarea"></textarea>
                    </div>

                    <div class="field-group">
                        <label for="cit_action_plan" class="field-label">Action Plan (Optional)</label>
                        <textarea id="cit_action_plan" name="citation_action_plan" rows="2" placeholder="Expected improvements or follow-up..." class="field-control edit-emp-bio-textarea"></textarea>
                    </div>

                    <button type="submit" class="btn btn--full">Record Write-Up</button>
                </form>
            </div>

            <!-- Delete Employee Card -->
            <?php if (hasRole('admin') || hasRole('hr_specialist')): ?>
                <div class="card" id="delete-employee-section">
                    <h3 class="edit-emp-section-title edit-emp-section-title--compact">Delete Employee</h3>
                    <p class="edit-emp-muted">
                        Permanently remove <strong><?= htmlspecialchars($emp['first_name'] . ' ' . $emp['last_name']) ?></strong> and cascade-deleted child records (such as emergency contacts and benefit enrollments). Consider setting status to <em>Terminated</em> instead if you need to keep historical records.
                    </p>
                    <form method="POST" action="edit_employee.php?id=<?= $employeeId ?>#delete-employee-section" onsubmit="return confirm('Are you sure you want to permanently delete this employee record? This action cannot be undone.');" class="inline-form">
                        <?= csrfField() ?>
                        <input type="hidden" name="action" value="delete_employee">
                        <input type="hidden" name="employee_id" value="<?= $employeeId ?>">
                        <button type="submit" class="btn btn--danger btn--full">Delete Employee</button>
                    </form>
                </div>
            <?php endif; ?>
        </div>
    </div>

    <!-- EMPLOYEE DOCUMENTS SECTION -->
    <?php
    renderDocumentWidget(
        $pdo,
        'employee',
        (int)$employeeId,
        'edit_employee.php?id=' . (int)$employeeId . '#documents-section',
        'Employee Documents'
    );
    ?>
</div>

<script>
function updateAccountCardStyles() {
    const isActive = document.querySelector('input[name="is_active_account"][value="1"]').checked;
    const activeLabel   = document.getElementById('label_acc_active');
    const disabledLabel = document.getElementById('label_acc_disabled');

    if (activeLabel && disabledLabel) {
        activeLabel.classList.toggle('is-selected', isActive);
        disabledLabel.classList.toggle('is-selected', !isActive);
    }
}

function updateRoleCardStyle(checkbox, containerId) {
    const card = document.getElementById(containerId);
    if (card) {
        card.classList.toggle('is-selected', checkbox.checked);
    }
}

function previewEmployeeAvatar(input) {
    const img = document.getElementById('avatar_preview_img');
    const initials = document.getElementById('avatar_preview_initials');
    if (!img || !input.files || !input.files[0]) {
        return;
    }
    const reader = new FileReader();
    reader.onload = function (e) {
        img.src = e.target.result;
        img.style.display = 'block';
        if (initials) {
            initials.style.display = 'none';
        }
    };
    reader.readAsDataURL(input.files[0]);
}
</script>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>
