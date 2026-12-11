<?php
// public/view_employee.php - Read-Only Employee Profile View & Printable PDF Sheet
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/document_widget.php';
require_once __DIR__ . '/../includes/citations.php';

requireLogin();

$employeeId = filter_input(INPUT_GET, 'id', FILTER_VALIDATE_INT);
if (!$employeeId) {
    header('Location: employees.php');
    exit;
}

$isPrintMode        = (($_GET['print'] ?? '') === '1');
$sessionUserId      = (int)($_SESSION['user_id'] ?? 0);
$sessionEmployeeId  = !empty($_SESSION['employee_id']) ? (int)$_SESSION['employee_id'] : 0;
$canManageEmployees = hasRole('admin') || hasRole('hr_specialist') || hasRole('manager');

$empStmt = $pdo->prepare('
    SELECT e.*,
           d.department_name,
           jp.job_title,
           loc.location_name,
           mgr.employee_id AS manager_emp_id,
           mgr.first_name  AS manager_first_name,
           mgr.last_name   AS manager_last_name,
           u.username,
           u.is_active     AS user_active,
           u.is_ldap_user
    FROM employees e
    LEFT JOIN departments d     ON e.department_id = d.department_id
    LEFT JOIN job_positions jp  ON e.position_id = jp.position_id
    LEFT JOIN locations loc     ON e.location_id = loc.location_id
    LEFT JOIN employees mgr     ON e.manager_id = mgr.employee_id
    LEFT JOIN users u           ON e.user_id = u.user_id
    WHERE e.employee_id = :id
    LIMIT 1
');
$empStmt->execute(['id' => $employeeId]);
$emp = $empStmt->fetch(PDO::FETCH_ASSOC);

if (!$emp) {
    header('Location: employees.php');
    exit;
}

$isOwnProfile = ($sessionEmployeeId > 0 && $sessionEmployeeId === (int)$emp['employee_id'])
    || ($sessionUserId > 0 && !empty($emp['user_id']) && (int)$emp['user_id'] === $sessionUserId);
$canViewSensitive = $canManageEmployees || $isOwnProfile;

$decryptedBusinessPhone = !empty($emp['business_phone'])
    ? (decryptField((string)$emp['business_phone']) ?? '')
    : '';
$businessPhoneDisplay = $decryptedBusinessPhone;
if ($businessPhoneDisplay !== '' && !empty($emp['business_extension'])) {
    $businessPhoneDisplay .= ' ext. ' . $emp['business_extension'];
} elseif ($businessPhoneDisplay === '' && !empty($emp['business_extension'])) {
    $businessPhoneDisplay = 'Ext. ' . $emp['business_extension'];
}

$decryptedPersonalEmail = ($canViewSensitive && !empty($emp['personal_email']))
    ? (decryptField((string)$emp['personal_email']) ?? '')
    : '';
$decryptedMobilePhone = ($canViewSensitive && !empty($emp['phone_number']))
    ? (decryptField((string)$emp['phone_number']) ?? '')
    : '';

// Fetch direct reports
$reportsStmt = $pdo->prepare('
    SELECT employee_id, first_name, last_name, employment_status
    FROM employees
    WHERE manager_id = :id
    ORDER BY last_name ASC, first_name ASC
');
$reportsStmt->execute(['id' => $employeeId]);
$directReports = $reportsStmt->fetchAll(PDO::FETCH_ASSOC);

// Fetch assigned RBAC roles for privileged/self view
$roleNames = [];
if ($canViewSensitive && !empty($emp['user_id'])) {
    $roleStmt = $pdo->prepare('
        SELECT r.role_name
        FROM roles r
        JOIN user_account_roles uar ON r.role_id = uar.role_id
        WHERE uar.user_id = :uid
        ORDER BY r.role_name ASC
    ');
    $roleStmt->execute(['uid' => (int)$emp['user_id']]);
    $roleNames = $roleStmt->fetchAll(PDO::FETCH_COLUMN);
}

// Fetch emergency contacts for privileged/self view
$emergencyContacts = [];
if ($canViewSensitive) {
    $ecStmt = $pdo->prepare('
        SELECT contact_name, relationship, phone_number, alternate_phone, is_primary
        FROM emergency_contacts
        WHERE employee_id = :employee_id
        ORDER BY is_primary DESC, contact_id ASC
    ');
    $ecStmt->execute(['employee_id' => $employeeId]);
    $emergencyContacts = $ecStmt->fetchAll(PDO::FETCH_ASSOC);

    foreach ($emergencyContacts as &$contact) {
        $contact['phone_decrypted'] = !empty($contact['phone_number'])
            ? (decryptField((string)$contact['phone_number']) ?? '')
            : '';
        $contact['alt_phone_decrypted'] = !empty($contact['alternate_phone'])
            ? (decryptField((string)$contact['alternate_phone']) ?? '')
            : '';
    }
    unset($contact);
}

// Fetch active benefit enrollments for privileged/self view
$activeEnrollments = [];
if ($canViewSensitive) {
    $benStmt = $pdo->prepare('
        SELECT be.coverage_tier, be.employee_contribution, be.employer_contribution, be.start_date,
               bp.plan_name, bp.provider_name, bp.plan_type
        FROM benefit_enrollments be
        JOIN benefit_plans bp ON be.plan_id = bp.plan_id
        WHERE be.employee_id = :id AND (be.end_date IS NULL OR be.end_date >= CURRENT_DATE())
        ORDER BY bp.plan_name ASC
    ');
    $benStmt->execute(['id' => $employeeId]);
    $activeEnrollments = $benStmt->fetchAll(PDO::FETCH_ASSOC);
}

// Fetch active & recent compensation for privileged/self view
$currentComp = null;
$compHistory = [];
if ($canViewSensitive) {
    $currentCompStmt = $pdo->prepare('
        SELECT ch.*, pt.type_name
        FROM compensation_history ch
        JOIN pay_types pt ON ch.pay_type_id = pt.pay_type_id
        WHERE ch.employee_id = :emp_id AND (ch.end_date IS NULL OR ch.end_date >= CURRENT_DATE())
        ORDER BY ch.effective_date DESC
        LIMIT 1
    ');
    $currentCompStmt->execute(['emp_id' => $employeeId]);
    $currentComp = $currentCompStmt->fetch(PDO::FETCH_ASSOC) ?: null;

    $compHistoryStmt = $pdo->prepare('
        SELECT ch.*, pt.type_name
        FROM compensation_history ch
        JOIN pay_types pt ON ch.pay_type_id = pt.pay_type_id
        WHERE ch.employee_id = :emp_id
        ORDER BY ch.effective_date DESC
    ');
    $compHistoryStmt->execute(['emp_id' => $employeeId]);
    $compHistory = $compHistoryStmt->fetchAll(PDO::FETCH_ASSOC);
}

// Fetch disciplinary citations & evaluate warning threshold flag for privileged/self view
$employeeCitations = [];
$citationTypes     = getCitationTypes();
$warningFlag       = null;
if ($canViewSensitive) {
    $employeeCitations = getFilteredCitations($pdo, ['employee_id' => $employeeId], $_SESSION);
    if (function_exists('evaluateEmployeeWarningFlag')) {
        $warningFlag = evaluateEmployeeWarningFlag($pdo, (int)$employeeId);
    }
}

$statusBadgeMap = [
    'active'     => 'status-badge--success',
    'on_leave'   => 'status-badge--warning',
    'terminated' => 'status-badge--danger',
];
$empStatusClass = $statusBadgeMap[$emp['employment_status']] ?? 'status-badge--info';

$fullName          = trim((string)$emp['first_name'] . ' ' . (string)$emp['last_name']);
$hasProfilePicture = !empty($emp['profile_picture']);
$avatarInitials    = strtoupper(
    mb_substr((string)($emp['first_name'] ?? ''), 0, 1) .
    mb_substr((string)($emp['last_name'] ?? ''), 0, 1)
);
$avatarCacheBuster = !empty($emp['updated_at']) ? strtotime((string)$emp['updated_at']) : time();

// Dedicated Printable PDF Sheet (?id=...&print=1)
if ($isPrintMode) {
    if (function_exists('logAudit')) {
        try {
            logAudit(
                $pdo,
                'employee.profile_exported',
                'employee',
                (int)$emp['employee_id'],
                'Opened printable PDF profile export for employee #' . (int)$emp['employee_id'] . ' (' . $fullName . ')',
                null,
                [
                    'format'            => 'pdf_print',
                    'employee_id'       => (int)$emp['employee_id'],
                    'sensitive_details' => $canViewSensitive,
                ]
            );
        } catch (Throwable $auditEx) {
            error_log('Audit log failed in employee PDF export: ' . $auditEx->getMessage());
        }
    }
    ?>
    <!DOCTYPE html>
    <html lang="en">
    <head>
        <meta charset="UTF-8">
        <meta name="viewport" content="width=device-width, initial-scale=1.0">
        <title><?= htmlspecialchars('Employee Profile - ' . $fullName) ?></title>
        <style>
            * { box-sizing: border-box; }
            body {
                margin: 0;
                padding: 24px;
                font-family: Arial, Helvetica, sans-serif;
                font-size: 13px;
                line-height: 1.45;
                color: #111827;
                background: #f3f4f6;
            }
            .print-toolbar {
                max-width: 860px;
                margin: 0 auto 16px;
                display: flex;
                justify-content: space-between;
                align-items: center;
                gap: 12px;
                background: #ffffff;
                padding: 12px 16px;
                border: 1px solid #d1d5db;
                border-radius: 6px;
            }
            .print-toolbar-note {
                font-size: 12px;
                color: #4b5563;
            }
            .print-actions {
                display: flex;
                gap: 8px;
            }
            .print-btn {
                border: 1px solid #1f2937;
                background: #1f2937;
                color: #ffffff;
                padding: 7px 14px;
                border-radius: 4px;
                font-size: 12px;
                font-weight: 600;
                cursor: pointer;
                text-decoration: none;
            }
            .print-btn--secondary {
                background: #ffffff;
                color: #1f2937;
                border-color: #9ca3af;
            }
            .sheet {
                max-width: 860px;
                margin: 0 auto;
                background: #ffffff;
                padding: 28px 32px;
                border: 1px solid #d1d5db;
                border-radius: 6px;
            }
            .sheet-header {
                display: flex;
                justify-content: space-between;
                align-items: flex-start;
                gap: 16px;
                border-bottom: 2px solid #111827;
                padding-bottom: 14px;
                margin-bottom: 18px;
            }
            .sheet-title {
                margin: 0 0 4px;
                font-size: 22px;
                font-weight: 700;
            }
            .sheet-subtitle {
                margin: 0;
                color: #4b5563;
                font-size: 13px;
            }
            .sheet-meta-right {
                text-align: right;
                font-size: 11.5px;
                color: #4b5563;
            }
            .flag-banner {
                border: 1px solid #b91c1c;
                background: #fef2f2;
                color: #991b1b;
                padding: 8px 12px;
                border-radius: 4px;
                margin-bottom: 16px;
                font-size: 12px;
            }
            .section {
                margin-bottom: 18px;
                page-break-inside: avoid;
            }
            .section-title {
                margin: 0 0 8px;
                font-size: 13px;
                font-weight: 700;
                text-transform: uppercase;
                letter-spacing: 0.04em;
                color: #1f2937;
                border-bottom: 1px solid #e5e7eb;
                padding-bottom: 4px;
            }
            .grid-2 {
                display: grid;
                grid-template-columns: repeat(2, minmax(0, 1fr));
                gap: 8px 20px;
            }
            .kv-row {
                display: flex;
                flex-direction: column;
                padding: 3px 0;
            }
            .kv-label {
                font-size: 10.5px;
                font-weight: 700;
                text-transform: uppercase;
                color: #6b7280;
            }
            .kv-val {
                font-size: 12.5px;
                color: #111827;
                word-break: break-word;
            }
            table {
                width: 100%;
                border-collapse: collapse;
                margin-top: 6px;
                font-size: 12px;
            }
            th, td {
                border: 1px solid #d1d5db;
                padding: 6px 8px;
                text-align: left;
                vertical-align: top;
            }
            th {
                background: #f9fafb;
                font-weight: 700;
                color: #374151;
            }
            .muted {
                color: #6b7280;
                font-style: italic;
            }
            @media print {
                body {
                    background: #ffffff;
                    padding: 0;
                }
                .print-toolbar {
                    display: none !important;
                }
                .sheet {
                    border: none;
                    border-radius: 0;
                    padding: 0;
                    max-width: none;
                }
            }
        </style>
    </head>
    <body>
        <div class="print-toolbar">
            <div class="print-toolbar-note">
                Use <strong>Print / Save PDF</strong> and choose <strong>Save as PDF</strong> in your browser print dialog.
            </div>
            <div class="print-actions">
                <button type="button" class="print-btn" onclick="window.print();">Print / Save PDF</button>
                <a href="view_employee.php?id=<?= (int)$emp['employee_id'] ?>" class="print-btn print-btn--secondary">Back to Profile</a>
            </div>
        </div>

        <div class="sheet">
            <div class="sheet-header">
                <div>
                    <h1 class="sheet-title"><?= htmlspecialchars($fullName) ?></h1>
                    <p class="sheet-subtitle">
                        <?= htmlspecialchars((string)($emp['job_title'] ?? 'Team Member')) ?>
                        &middot; <?= htmlspecialchars((string)($emp['department_name'] ?? 'Unassigned')) ?>
                    </p>
                </div>
                <div class="sheet-meta-right">
                    <div><strong>Employee ID:</strong> #<?= (int)$emp['employee_id'] ?></div>
                    <div><strong>Status:</strong> <?= htmlspecialchars(ucwords(str_replace('_', ' ', (string)$emp['employment_status']))) ?></div>
                    <div><strong>Generated:</strong> <?= htmlspecialchars(date('M j, Y g:i A')) ?></div>
                </div>
            </div>

            <?php if ($canViewSensitive && !empty($warningFlag['flagged'])): ?>
                <div class="flag-banner">
                    <strong>Warning Flag Active:</strong> <?= htmlspecialchars((string)$warningFlag['summary']) ?>
                    (Threshold: <?= (int)($warningFlag['threshold'] ?? 0) ?>)
                </div>
            <?php endif; ?>

            <div class="section">
                <h2 class="section-title">Employment &amp; Contact Details</h2>
                <div class="grid-2">
                    <div class="kv-row"><span class="kv-label">Work Email</span><span class="kv-val"><?= htmlspecialchars((string)$emp['work_email']) ?></span></div>
                    <div class="kv-row"><span class="kv-label">Business Phone</span><span class="kv-val"><?= htmlspecialchars($businessPhoneDisplay !== '' ? $businessPhoneDisplay : 'Not provided') ?></span></div>
                    <div class="kv-row"><span class="kv-label">Department</span><span class="kv-val"><?= htmlspecialchars((string)($emp['department_name'] ?? 'Unassigned')) ?></span></div>
                    <div class="kv-row"><span class="kv-label">Job Position</span><span class="kv-val"><?= htmlspecialchars((string)($emp['job_title'] ?? 'Unassigned')) ?></span></div>
                    <div class="kv-row">
                        <span class="kv-label">Reporting Manager</span>
                        <span class="kv-val">
                            <?= !empty($emp['manager_first_name'])
                                ? htmlspecialchars(trim((string)$emp['manager_first_name'] . ' ' . (string)$emp['manager_last_name']))
                                : 'None' ?>
                        </span>
                    </div>
                    <div class="kv-row"><span class="kv-label">Work Location</span><span class="kv-val"><?= htmlspecialchars((string)($emp['location_name'] ?? 'Unassigned')) ?></span></div>
                    <div class="kv-row"><span class="kv-label">Employment Type</span><span class="kv-val"><?= htmlspecialchars(ucwords(str_replace('_', ' ', (string)$emp['employment_type']))) ?></span></div>
                    <div class="kv-row"><span class="kv-label">Hire Date</span><span class="kv-val"><?= !empty($emp['hire_date']) ? htmlspecialchars(date('M j, Y', strtotime((string)$emp['hire_date']))) : '—' ?></span></div>
                    <?php if ($canViewSensitive): ?>
                        <div class="kv-row"><span class="kv-label">Personal Email</span><span class="kv-val"><?= htmlspecialchars($decryptedPersonalEmail !== '' ? $decryptedPersonalEmail : 'Not provided') ?></span></div>
                        <div class="kv-row"><span class="kv-label">Mobile / Personal Phone</span><span class="kv-val"><?= htmlspecialchars($decryptedMobilePhone !== '' ? $decryptedMobilePhone : 'Not provided') ?></span></div>
                        <?php if (!empty($emp['termination_date'])): ?>
                            <div class="kv-row"><span class="kv-label">Termination Date</span><span class="kv-val"><?= htmlspecialchars(date('M j, Y', strtotime((string)$emp['termination_date']))) ?></span></div>
                        <?php endif; ?>
                    <?php endif; ?>
                </div>
            </div>

            <?php if (!empty($emp['bio'])): ?>
                <div class="section">
                    <h2 class="section-title">About &amp; Bio</h2>
                    <div class="kv-val"><?= nl2br(htmlspecialchars((string)$emp['bio'])) ?></div>
                </div>
            <?php endif; ?>

            <?php if (!empty($directReports)): ?>
                <div class="section">
                    <h2 class="section-title">Direct Reports (<?= count($directReports) ?>)</h2>
                    <div class="kv-val">
                        <?php
                        $reportNames = array_map(
                            static fn($r) => trim((string)$r['first_name'] . ' ' . (string)$r['last_name']),
                            $directReports
                        );
                        echo htmlspecialchars(implode(', ', $reportNames));
                        ?>
                    </div>
                </div>
            <?php endif; ?>

            <?php if ($canViewSensitive): ?>
                <div class="section">
                    <h2 class="section-title">Portal Account &amp; Compensation</h2>
                    <div class="grid-2">
                        <div class="kv-row"><span class="kv-label">Username</span><span class="kv-val"><?= htmlspecialchars((string)($emp['username'] ?? 'Not linked')) ?></span></div>
                        <div class="kv-row">
                            <span class="kv-label">Assigned Roles</span>
                            <span class="kv-val">
                                <?= !empty($roleNames)
                                    ? htmlspecialchars(implode(', ', array_map(static fn($r) => ucwords(str_replace('_', ' ', (string)$r)), $roleNames)))
                                    : 'None assigned' ?>
                            </span>
                        </div>
                        <div class="kv-row">
                            <span class="kv-label">Current Rate / Salary</span>
                            <span class="kv-val">
                                <?php if ($currentComp): ?>
                                    $<?= number_format((float)$currentComp['pay_rate'], 2) ?> / <?= htmlspecialchars(str_replace('_', '-', (string)$currentComp['pay_frequency'])) ?>
                                <?php else: ?>
                                    <span class="muted">Not Set</span>
                                <?php endif; ?>
                            </span>
                        </div>
                        <div class="kv-row"><span class="kv-label">Pay Model</span><span class="kv-val"><?= htmlspecialchars((string)($currentComp['type_name'] ?? 'Unassigned')) ?></span></div>
                    </div>
                </div>

                <div class="section">
                    <h2 class="section-title">Emergency Contacts</h2>
                    <?php if (!empty($emergencyContacts)): ?>
                        <table>
                            <thead>
                                <tr>
                                    <th>Contact</th>
                                    <th>Relationship</th>
                                    <th>Primary Phone</th>
                                    <th>Alternate Phone</th>
                                    <th>Priority</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($emergencyContacts as $contact): ?>
                                    <tr>
                                        <td><?= htmlspecialchars((string)$contact['contact_name']) ?></td>
                                        <td><?= htmlspecialchars((string)$contact['relationship']) ?></td>
                                        <td><?= htmlspecialchars((string)$contact['phone_decrypted']) ?></td>
                                        <td><?= htmlspecialchars((string)($contact['alt_phone_decrypted'] !== '' ? $contact['alt_phone_decrypted'] : '—')) ?></td>
                                        <td><?= (int)$contact['is_primary'] === 1 ? 'Primary' : 'Secondary' ?></td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    <?php else: ?>
                        <p class="muted">No emergency contacts recorded.</p>
                    <?php endif; ?>
                </div>

                <div class="section">
                    <h2 class="section-title">Active Benefit Plans</h2>
                    <?php if (!empty($activeEnrollments)): ?>
                        <table>
                            <thead>
                                <tr>
                                    <th>Plan</th>
                                    <th>Provider</th>
                                    <th>Tier</th>
                                    <th>Employee Cost</th>
                                    <th>Employer Cost</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($activeEnrollments as $enr): ?>
                                    <tr>
                                        <td><?= htmlspecialchars((string)$enr['plan_name']) ?></td>
                                        <td><?= htmlspecialchars((string)$enr['provider_name']) ?></td>
                                        <td><?= htmlspecialchars(ucwords((string)$enr['coverage_tier'])) ?></td>
                                        <td>$<?= number_format((float)$enr['employee_contribution'], 2) ?>/mo</td>
                                        <td>$<?= number_format((float)$enr['employer_contribution'], 2) ?>/mo</td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    <?php else: ?>
                        <p class="muted">No active benefit plan enrollments assigned.</p>
                    <?php endif; ?>
                </div>

                <div class="section">
                    <h2 class="section-title">Disciplinary Actions &amp; Write-Ups (<?= count($employeeCitations) ?>)</h2>
                    <?php if (!empty($employeeCitations)): ?>
                        <table>
                            <thead>
                                <tr>
                                    <th>Incident Date</th>
                                    <th>Action Type</th>
                                    <th>Description &amp; Action Plan</th>
                                    <th>Issued By</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($employeeCitations as $cit):
                                    $typeKey    = (string)$cit['citation_type'];
                                    $typeLabel  = $citationTypes[$typeKey] ?? ucwords(str_replace('_', ' ', $typeKey));
                                    $issuerFull = trim((string)$cit['issuer_first_name'] . ' ' . (string)$cit['issuer_last_name']);
                                ?>
                                    <tr>
                                        <td><?= htmlspecialchars(date('M j, Y', strtotime((string)$cit['incident_date']))) ?></td>
                                        <td><?= htmlspecialchars($typeLabel) ?></td>
                                        <td>
                                            <div><?= nl2br(htmlspecialchars((string)$cit['description'])) ?></div>
                                            <?php if (!empty($cit['action_plan'])): ?>
                                                <div style="margin-top:4px;color:#4b5563;"><strong>Action Plan:</strong> <?= nl2br(htmlspecialchars((string)$cit['action_plan'])) ?></div>
                                            <?php endif; ?>
                                        </td>
                                        <td><?= htmlspecialchars($issuerFull) ?></td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    <?php else: ?>
                        <p class="muted">No disciplinary records on file.</p>
                    <?php endif; ?>
                </div>
            <?php endif; ?>
        </div>

        <script>
            window.addEventListener('load', function () {
                setTimeout(function () {
                    window.print();
                }, 150);
            });
        </script>
    </body>
    </html>
    <?php
    exit;
}

$pageTitle = 'Employee Profile: ' . $fullName;
require_once __DIR__ . '/../includes/header.php';
?>

<div class="edit-emp-page">
    <div class="page-header">
        <div class="view-emp-header-identity">
            <div class="edit-emp-avatar-preview" aria-hidden="true">
                <?php if ($hasProfilePicture): ?>
                    <img src="avatar.php?id=<?= (int)$emp['employee_id'] ?>&v=<?= (int)$avatarCacheBuster ?>" alt="<?= htmlspecialchars($fullName) ?>">
                <?php else: ?>
                    <span class="edit-emp-avatar-initials"><?= htmlspecialchars($avatarInitials ?: 'EMP') ?></span>
                <?php endif; ?>
            </div>

            <div>
                <div class="view-emp-title-row">
                    <h2><?= htmlspecialchars($fullName) ?></h2>
                    <span class="status-badge <?= $empStatusClass ?>">
                        <?= htmlspecialchars(ucwords(str_replace('_', ' ', (string)$emp['employment_status']))) ?>
                    </span>
                    <?php if (!empty($warningFlag['flagged'])): ?>
                        <span class="status-badge status-badge--danger" title="Warning threshold reached">
                            Warning Flag: <?= htmlspecialchars((string)$warningFlag['summary']) ?>
                        </span>
                    <?php endif; ?>
                </div>
                <p class="page-subtitle">
                    <?= htmlspecialchars($emp['job_title'] ?? 'Team Member') ?>
                    <?php if (!empty($emp['department_name'])): ?>
                        &middot; <?= htmlspecialchars($emp['department_name']) ?>
                    <?php endif; ?>
                </p>
            </div>
        </div>
        <div class="page-header-actions">
            <a href="employees.php" class="btn btn--secondary btn--sm">&larr; Back to Directory</a>
            <a href="view_employee.php?id=<?= (int)$emp['employee_id'] ?>&amp;print=1" target="_blank" rel="noopener" class="btn btn--secondary btn--sm">Export PDF</a>
            <?php if ($canManageEmployees): ?>
                <a href="citations.php?employee_id=<?= (int)$emp['employee_id'] ?>" class="btn btn--secondary btn--sm">Issue Write-Up</a>
                <a href="edit_employee.php?id=<?= (int)$emp['employee_id'] ?>" class="btn btn--sm">Edit Profile</a>
            <?php endif; ?>
        </div>
    </div>

    <div class="edit-emp-layout">
        <!-- LEFT COLUMN: BIO, CONTACT, ROLE & BENEFITS -->
        <div class="edit-emp-col edit-emp-sidebar">
            <div class="card">
                <h3 class="edit-emp-section-title edit-emp-section-title--compact">About &amp; Bio</h3>
                <?php if (!empty($emp['bio'])): ?>
                    <p class="view-emp-bio-text"><?= nl2br(htmlspecialchars((string)$emp['bio'])) ?></p>
                <?php else: ?>
                    <p class="empty-state">No bio has been added yet.</p>
                <?php endif; ?>
            </div>

            <div class="card">
                <h3 class="edit-emp-section-title edit-emp-section-title--compact">Contact Information</h3>
                <dl class="view-emp-dl">
                    <div class="view-emp-dl-item">
                        <dt>Work Email</dt>
                        <dd>
                            <a href="mailto:<?= htmlspecialchars((string)$emp['work_email']) ?>" class="view-emp-link">
                                <?= htmlspecialchars((string)$emp['work_email']) ?>
                            </a>
                        </dd>
                    </div>

                    <div class="view-emp-dl-item">
                        <dt>Business Phone</dt>
                        <dd><?= htmlspecialchars($businessPhoneDisplay !== '' ? $businessPhoneDisplay : 'Not provided') ?></dd>
                    </div>

                    <?php if ($canViewSensitive): ?>
                        <div class="view-emp-dl-item">
                            <dt>Personal Email</dt>
                            <dd><?= htmlspecialchars($decryptedPersonalEmail !== '' ? $decryptedPersonalEmail : 'Not provided') ?></dd>
                        </div>

                        <div class="view-emp-dl-item">
                            <dt>Mobile / Personal Phone</dt>
                            <dd><?= htmlspecialchars($decryptedMobilePhone !== '' ? $decryptedMobilePhone : 'Not provided') ?></dd>
                        </div>
                    <?php endif; ?>
                </dl>
            </div>

            <div class="card">
                <h3 class="edit-emp-section-title edit-emp-section-title--compact">Job &amp; Organization</h3>
                <dl class="view-emp-dl view-emp-dl--two-col">
                    <div class="view-emp-dl-item">
                        <dt>Department</dt>
                        <dd><?= htmlspecialchars($emp['department_name'] ?? 'Unassigned') ?></dd>
                    </div>

                    <div class="view-emp-dl-item">
                        <dt>Job Position</dt>
                        <dd><?= htmlspecialchars($emp['job_title'] ?? 'Unassigned') ?></dd>
                    </div>

                    <div class="view-emp-dl-item">
                        <dt>Reporting Manager</dt>
                        <dd>
                            <?php if (!empty($emp['manager_emp_id'])): ?>
                                <a href="view_employee.php?id=<?= (int)$emp['manager_emp_id'] ?>" class="view-emp-link">
                                    <?= htmlspecialchars(trim((string)$emp['manager_first_name'] . ' ' . (string)$emp['manager_last_name'])) ?>
                                </a>
                            <?php else: ?>
                                None
                            <?php endif; ?>
                        </dd>
                    </div>

                    <div class="view-emp-dl-item">
                        <dt>Work Location</dt>
                        <dd><?= htmlspecialchars($emp['location_name'] ?? 'Unassigned') ?></dd>
                    </div>

                    <div class="view-emp-dl-item">
                        <dt>Employment Type</dt>
                        <dd><?= htmlspecialchars(ucwords(str_replace('_', ' ', (string)$emp['employment_type']))) ?></dd>
                    </div>

                    <div class="view-emp-dl-item">
                        <dt>Hire Date</dt>
                        <dd><?= !empty($emp['hire_date']) ? date('M j, Y', strtotime((string)$emp['hire_date'])) : '—' ?></dd>
                    </div>

                    <?php if ($canViewSensitive && !empty($emp['termination_date'])): ?>
                        <div class="view-emp-dl-item">
                            <dt>Termination Date</dt>
                            <dd><?= date('M j, Y', strtotime((string)$emp['termination_date'])) ?></dd>
                        </div>
                    <?php endif; ?>
                </dl>

                <?php if (!empty($directReports)): ?>
                    <div class="view-emp-subsection">
                        <span class="field-label">Direct Reports (<?= count($directReports) ?>)</span>
                        <div class="view-emp-chip-list">
                            <?php foreach ($directReports as $report): ?>
                                <a href="view_employee.php?id=<?= (int)$report['employee_id'] ?>" class="view-emp-chip">
                                    <?= htmlspecialchars(trim((string)$report['first_name'] . ' ' . (string)$report['last_name'])) ?>
                                </a>
                            <?php endforeach; ?>
                        </div>
                    </div>
                <?php endif; ?>
            </div>

            <?php if ($canViewSensitive): ?>
                <div class="card">
                    <h3 class="edit-emp-section-title edit-emp-section-title--compact">Active Benefit Plans</h3>
                    <?php if (!empty($activeEnrollments)): ?>
                        <div class="table-responsive mobile-card-table-wrap">
                            <table class="mobile-card-table">
                                <thead>
                                    <tr>
                                        <th>Plan</th>
                                        <th>Tier</th>
                                        <th>Employee Cost</th>
                                        <th>Employer Cost</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php foreach ($activeEnrollments as $enr): ?>
                                        <tr>
                                            <td data-label="Plan" class="mobile-card-primary">
                                                <strong><?= htmlspecialchars((string)$enr['plan_name']) ?></strong>
                                                <div class="view-emp-submeta"><?= htmlspecialchars((string)$enr['provider_name']) ?></div>
                                            </td>
                                            <td data-label="Tier"><?= htmlspecialchars(ucwords((string)$enr['coverage_tier'])) ?></td>
                                            <td data-label="Employee Cost">$<?= number_format((float)$enr['employee_contribution'], 2) ?>/mo</td>
                                            <td data-label="Employer Cost">$<?= number_format((float)$enr['employer_contribution'], 2) ?>/mo</td>
                                        </tr>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                    <?php else: ?>
                        <p class="empty-state">No active benefit plan enrollments assigned.</p>
                    <?php endif; ?>
                </div>
            <?php endif; ?>
        </div>

        <!-- RIGHT COLUMN: ACCOUNT SUMMARY, EMERGENCY CONTACTS & COMPENSATION -->
        <div class="edit-emp-col edit-emp-sidebar">
            <?php if ($canViewSensitive): ?>
                <div class="card">
                    <h3 class="edit-emp-section-title edit-emp-section-title--compact">Portal Account</h3>
                    <?php if (!empty($emp['user_id'])): ?>
                        <dl class="view-emp-dl">
                            <div class="view-emp-dl-item">
                                <dt>Username</dt>
                                <dd><?= htmlspecialchars((string)($emp['username'] ?? '—')) ?></dd>
                            </div>
                            <div class="view-emp-dl-item">
                                <dt>Account Status</dt>
                                <dd>
                                    <?php if (!empty($emp['user_active'])): ?>
                                        <span class="status-badge status-badge--success">Active</span>
                                    <?php else: ?>
                                        <span class="status-badge status-badge--warning">Disabled</span>
                                    <?php endif; ?>
                                </dd>
                            </div>
                            <div class="view-emp-dl-item">
                                <dt>Roles</dt>
                                <dd>
                                    <?php if (!empty($roleNames)): ?>
                                        <?= htmlspecialchars(implode(', ', array_map(static fn($r) => ucwords(str_replace('_', ' ', (string)$r)), $roleNames))) ?>
                                    <?php else: ?>
                                        None assigned
                                    <?php endif; ?>
                                </dd>
                            </div>
                        </dl>
                    <?php else: ?>
                        <p class="empty-state">No portal login account linked.</p>
                    <?php endif; ?>
                </div>

                <div class="card">
                    <h3 class="edit-emp-section-title edit-emp-section-title--compact">Emergency Contacts</h3>
                    <?php if (!empty($emergencyContacts)): ?>
                        <div class="emergency-contact-list">
                            <?php foreach ($emergencyContacts as $contact): ?>
                                <div class="emergency-contact-item">
                                    <div class="emergency-contact-head">
                                        <div class="emergency-contact-person">
                                            <strong><?= htmlspecialchars((string)$contact['contact_name']) ?></strong>
                                            <span>(<?= htmlspecialchars((string)$contact['relationship']) ?>)</span>
                                        </div>
                                        <?php if ((int)$contact['is_primary'] === 1): ?>
                                            <span class="status-badge status-badge--info">Primary</span>
                                        <?php endif; ?>
                                    </div>
                                    <div class="emergency-contact-phones">
                                        <div><strong>Phone:</strong> <?= htmlspecialchars((string)$contact['phone_decrypted']) ?></div>
                                        <?php if ($contact['alt_phone_decrypted'] !== ''): ?>
                                            <div><strong>Alt Phone:</strong> <?= htmlspecialchars((string)$contact['alt_phone_decrypted']) ?></div>
                                        <?php endif; ?>
                                    </div>
                                </div>
                            <?php endforeach; ?>
                        </div>
                    <?php else: ?>
                        <p class="empty-state">No emergency contacts recorded.</p>
                    <?php endif; ?>
                </div>

                <div class="card">
                    <h3 class="edit-emp-section-title edit-emp-section-title--compact">Compensation</h3>
                    <div class="comp-summary-block">
                        <span class="comp-meta-label">Current Rate / Salary</span>
                        <div class="comp-rate-display">
                            <?php if ($currentComp): ?>
                                $<?= number_format((float)$currentComp['pay_rate'], 2) ?>
                                <span class="comp-rate-freq">
                                    / <?= htmlspecialchars(str_replace('_', '-', (string)$currentComp['pay_frequency'])) ?>
                                </span>
                            <?php else: ?>
                                <span class="comp-rate-unset">Not Set</span>
                            <?php endif; ?>
                        </div>
                    </div>

                    <div class="comp-summary-block">
                        <span class="comp-meta-label">Pay Model</span>
                        <div class="comp-model-value">
                            <?= htmlspecialchars((string)($currentComp['type_name'] ?? 'Unassigned')) ?>
                        </div>
                    </div>

                    <?php if (!empty($compHistory)): ?>
                        <div class="view-emp-subsection">
                            <span class="field-label">Compensation History</span>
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
                                                <td data-label="Effective"><?= date('M j, Y', strtotime((string)$h['effective_date'])) ?></td>
                                                <td data-label="Model"><?= htmlspecialchars((string)$h['type_name']) ?></td>
                                                <td data-label="Rate" class="mobile-card-accent"><strong>$<?= number_format((float)$h['pay_rate'], 2) ?></strong></td>
                                            </tr>
                                        <?php endforeach; ?>
                                    </tbody>
                                </table>
                            </div>
                        </div>
                    <?php endif; ?>
                </div>
            <?php endif; ?>
        </div>
    </div>

    <?php if ($canViewSensitive): ?>
        <!-- DISCIPLINARY ACTIONS & WRITE-UPS SECTION -->
        <div class="card" id="citations-section">
            <div class="card-head">
                <div class="view-emp-title-row">
                    <h3 class="edit-emp-section-title edit-emp-section-title--compact">Disciplinary Actions &amp; Write-Ups (<?= count($employeeCitations) ?>)</h3>
                    <?php if (!empty($warningFlag['flagged'])): ?>
                        <span class="status-badge status-badge--danger">
                            Warning Flag: <?= htmlspecialchars((string)$warningFlag['summary']) ?>
                        </span>
                    <?php endif; ?>
                </div>
                <?php if ($canManageEmployees): ?>
                    <a href="citations.php?employee_id=<?= (int)$emp['employee_id'] ?>" class="btn btn--secondary btn--sm">Manage / Issue Write-Up</a>
                <?php endif; ?>
            </div>

            <?php if (!empty($warningFlag['flagged'])): ?>
                <div class="alert-box alert-box--danger section-gap">
                    <strong>Warning Threshold Reached (<?= htmlspecialchars((string)$warningFlag['summary']) ?>):</strong>
                    <?= htmlspecialchars($fullName) ?> has reached or exceeded the configured disciplinary warning limit of
                    <?= (int)($warningFlag['threshold'] ?? 0) ?>.
                    <?php if ($canManageEmployees): ?>
                        <a href="citations.php?employee_id=<?= (int)$emp['employee_id'] ?>" class="view-emp-link">Review write-ups &rarr;</a>
                    <?php endif; ?>
                </div>
            <?php endif; ?>

            <?php if (!empty($employeeCitations)): ?>
                <div class="table-responsive mobile-card-table-wrap">
                    <table class="data-table mobile-card-table">
                        <thead>
                            <tr>
                                <th>Incident Date</th>
                                <th>Action Type</th>
                                <th>Description &amp; Action Plan</th>
                                <th>Issued By</th>
                            </tr>
                        </thead>
                        <tbody>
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
                                <tr>
                                    <td data-label="Incident Date" class="mobile-card-primary">
                                        <strong><?= htmlspecialchars(date('M j, Y', strtotime((string)$cit['incident_date']))) ?></strong>
                                    </td>
                                    <td data-label="Action Type">
                                        <span class="status-badge <?= htmlspecialchars($badgeClass) ?>">
                                            <?= htmlspecialchars($typeLabel) ?>
                                        </span>
                                    </td>
                                    <td data-label="Details" class="audit-diff-cell">
                                        <div class="cell-stack">
                                            <span><?= nl2br(htmlspecialchars((string)$cit['description'])) ?></span>
                                            <?php if (!empty($cit['action_plan'])): ?>
                                                <span class="settings-subtext">
                                                    <strong>Action Plan:</strong> <?= nl2br(htmlspecialchars((string)$cit['action_plan'])) ?>
                                                </span>
                                            <?php endif; ?>
                                        </div>
                                    </td>
                                    <td data-label="Issued By"><?= htmlspecialchars($issuerFull) ?></td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php else: ?>
                <p class="empty-state">No disciplinary records on file for this employee.</p>
            <?php endif; ?>
        </div>
    <?php endif; ?>

    <!-- EMPLOYEE DOCUMENTS SECTION -->
    <?php
    if ($canViewSensitive) {
        renderDocumentWidget(
            $pdo,
            'employee',
            (int)$emp['employee_id'],
            'view_employee.php?id=' . (int)$emp['employee_id'] . '#documents-section',
            'Employee Documents'
        );
    }
    ?>
</div>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>
