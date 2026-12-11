<?php
// public/employees.php - Staff Directory & Employee Management
require_once __DIR__ . '/../includes/auth.php';

$citationsHelper = __DIR__ . '/../includes/citations.php';
if (is_file($citationsHelper)) {
    require_once $citationsHelper;
}

requireLogin();

$canManageEmployees = hasRole('admin') || hasRole('hr_specialist') || hasRole('manager');
$hasWarningHelper   = $canManageEmployees && function_exists('evaluateEmployeeWarningFlag');

/**
 * Neutralize spreadsheet formula prefixes (=, +, -, @) on exported CSV cells.
 */
function sanitizeEmployeeCsvCell(string $value): string
{
    $trimmedStart = ltrim($value, " \t\r\n");
    if ($trimmedStart !== '' && in_array($trimmedStart[0], ['=', '+', '-', '@'], true)) {
        return "'" . $value;
    }
    return $value;
}

// Read & sanitize filter parameters
$search           = trim((string)($_GET['q'] ?? ''));
$departmentFilter = filter_input(INPUT_GET, 'department_id', FILTER_VALIDATE_INT) ?: 0;
$positionFilter   = filter_input(INPUT_GET, 'position_id', FILTER_VALIDATE_INT) ?: 0;
$locationFilter   = filter_input(INPUT_GET, 'location_id', FILTER_VALIDATE_INT) ?: 0;
$statusFilter     = trim((string)($_GET['status'] ?? ''));
$typeFilter       = trim((string)($_GET['employment_type'] ?? ''));
$flaggedOnly      = $hasWarningHelper && (($_GET['flagged'] ?? '') === '1');

$allowedStatuses = ['active', 'on_leave', 'terminated'];
if (!in_array($statusFilter, $allowedStatuses, true)) {
    $statusFilter = '';
}

$allowedTypes = ['full_time', 'part_time', 'contractor'];
if (!in_array($typeFilter, $allowedTypes, true)) {
    $typeFilter = '';
}

// Fetch filter dropdown options
$departments = $pdo->query('SELECT department_id, department_name FROM departments ORDER BY department_name ASC')->fetchAll(PDO::FETCH_ASSOC);
$positions   = $pdo->query('SELECT position_id, job_title FROM job_positions ORDER BY job_title ASC')->fetchAll(PDO::FETCH_ASSOC);
$locations   = $pdo->query('SELECT location_id, location_name FROM locations WHERE is_active = TRUE ORDER BY location_name ASC')->fetchAll(PDO::FETCH_ASSOC);

// Build parameterized query
$sql = '
    SELECT e.employee_id,
           e.user_id,
           e.first_name,
           e.last_name,
           e.work_email,
           e.business_phone,
           e.business_extension,
           e.employment_status,
           e.employment_type,
           e.hire_date,
           d.department_name,
           jp.job_title,
           loc.location_name,
           mgr.employee_id AS manager_emp_id,
           mgr.first_name  AS manager_first_name,
           mgr.last_name   AS manager_last_name
    FROM employees e
    LEFT JOIN departments d    ON e.department_id = d.department_id
    LEFT JOIN job_positions jp ON e.position_id = jp.position_id
    LEFT JOIN locations loc    ON e.location_id = loc.location_id
    LEFT JOIN employees mgr    ON e.manager_id = mgr.employee_id
    WHERE 1 = 1
';
$params = [];

if ($search !== '') {
    $sql .= ' AND (
        e.first_name LIKE :q_first
        OR e.last_name LIKE :q_last
        OR CONCAT(e.first_name, " ", e.last_name) LIKE :q_full
        OR e.work_email LIKE :q_email
    )';
    $likeTerm = '%' . $search . '%';
    $params['q_first'] = $likeTerm;
    $params['q_last']  = $likeTerm;
    $params['q_full']  = $likeTerm;
    $params['q_email'] = $likeTerm;
}

if ($departmentFilter > 0) {
    $sql .= ' AND e.department_id = :department_id';
    $params['department_id'] = $departmentFilter;
}

if ($positionFilter > 0) {
    $sql .= ' AND e.position_id = :position_id';
    $params['position_id'] = $positionFilter;
}

if ($locationFilter > 0) {
    $sql .= ' AND e.location_id = :location_id';
    $params['location_id'] = $locationFilter;
}

if ($statusFilter !== '') {
    $sql .= ' AND e.employment_status = :employment_status';
    $params['employment_status'] = $statusFilter;
}

if ($typeFilter !== '') {
    $sql .= ' AND e.employment_type = :employment_type';
    $params['employment_type'] = $typeFilter;
}

$sql .= ' ORDER BY e.last_name ASC, e.first_name ASC, e.employee_id ASC';

$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$rawEmployees = $stmt->fetchAll(PDO::FETCH_ASSOC);

$employees = [];
foreach ($rawEmployees as $emp) {
    $empId = (int)$emp['employee_id'];
    $warningFlag = null;

    if ($hasWarningHelper) {
        $warningFlag = evaluateEmployeeWarningFlag($pdo, $empId);
    }

    if ($flaggedOnly && empty($warningFlag['flagged'])) {
        continue;
    }

    $emp['_warning_flag'] = $warningFlag;
    $employees[] = $emp;
}

// Handle CSV Export before any HTML output
if (($_GET['export'] ?? '') === 'csv') {
    if (function_exists('logAudit')) {
        try {
            logAudit(
                $pdo,
                'employees.directory_exported',
                'employees',
                null,
                'Exported employee directory CSV (' . count($employees) . ' employee(s))',
                null,
                [
                    'format'          => 'csv',
                    'row_count'       => count($employees),
                    'search'          => $search !== '' ? $search : null,
                    'department_id'   => $departmentFilter ?: null,
                    'position_id'     => $positionFilter ?: null,
                    'location_id'     => $locationFilter ?: null,
                    'status'          => $statusFilter !== '' ? $statusFilter : null,
                    'employment_type' => $typeFilter !== '' ? $typeFilter : null,
                    'flagged_only'    => $flaggedOnly,
                ]
            );
        } catch (Throwable $auditEx) {
            error_log('Audit log failed in employees CSV export: ' . $auditEx->getMessage());
        }
    }

    $filename = 'employees_' . date('Y-m-d') . '.csv';
    header('Content-Type: text/csv; charset=UTF-8');
    header('Content-Disposition: attachment; filename="' . $filename . '"');
    header('X-Content-Type-Options: nosniff');

    $out = fopen('php://output', 'w');
    fwrite($out, "\xEF\xBB\xBF");

    $headers = [
        'Employee ID',
        'Last Name',
        'First Name',
        'Work Email',
        'Business Phone',
        'Department',
        'Position',
        'Location',
        'Manager',
        'Hire Date',
        'Status',
        'Employment Type',
    ];
    if ($hasWarningHelper) {
        $headers[] = 'Warning Flag';
    }
    fputcsv($out, $headers);

    foreach ($employees as $emp) {
        $bizPhone = !empty($emp['business_phone']) && function_exists('decryptField')
            ? (decryptField((string)$emp['business_phone']) ?? '')
            : '';
        $bizExt = trim((string)($emp['business_extension'] ?? ''));
        $bizPhoneDisplay = $bizPhone;
        if ($bizPhoneDisplay !== '' && $bizExt !== '') {
            $bizPhoneDisplay .= ' ext. ' . $bizExt;
        } elseif ($bizPhoneDisplay === '' && $bizExt !== '') {
            $bizPhoneDisplay = 'Ext. ' . $bizExt;
        }

        $mgrName = trim((string)($emp['manager_first_name'] ?? '') . ' ' . (string)($emp['manager_last_name'] ?? ''));
        $csvRow = [
            (int)$emp['employee_id'],
            sanitizeEmployeeCsvCell((string)($emp['last_name'] ?? '')),
            sanitizeEmployeeCsvCell((string)($emp['first_name'] ?? '')),
            sanitizeEmployeeCsvCell((string)($emp['work_email'] ?? '')),
            sanitizeEmployeeCsvCell($bizPhoneDisplay),
            sanitizeEmployeeCsvCell((string)($emp['department_name'] ?? 'Unassigned')),
            sanitizeEmployeeCsvCell((string)($emp['job_title'] ?? 'Unassigned')),
            sanitizeEmployeeCsvCell((string)($emp['location_name'] ?? 'Unassigned')),
            sanitizeEmployeeCsvCell($mgrName),
            (string)($emp['hire_date'] ?? ''),
            (string)($emp['employment_status'] ?? ''),
            (string)($emp['employment_type'] ?? ''),
        ];

        if ($hasWarningHelper) {
            $wf = $emp['_warning_flag'] ?? [];
            $csvRow[] = !empty($wf['flagged'])
                ? 'FLAGGED (' . ($wf['summary'] ?? '') . ')'
                : 'None';
        }

        fputcsv($out, $csvRow);
    }

    fclose($out);
    exit;
}

$exportUrlParams = http_build_query([
    'export'          => 'csv',
    'q'               => $search,
    'department_id'   => $departmentFilter ?: '',
    'position_id'     => $positionFilter ?: '',
    'location_id'     => $locationFilter ?: '',
    'status'          => $statusFilter,
    'employment_type' => $typeFilter,
    'flagged'         => $flaggedOnly ? '1' : '',
]);

$statusBadgeMap = [
    'active'     => 'status-badge--success',
    'on_leave'   => 'status-badge--warning',
    'terminated' => 'status-badge--danger',
];

$hasActiveFilters = ($search !== '')
    || $departmentFilter > 0
    || $positionFilter > 0
    || $locationFilter > 0
    || $statusFilter !== ''
    || $typeFilter !== ''
    || $flaggedOnly;

$pageTitle = 'Employee Directory';
require_once __DIR__ . '/../includes/header.php';
?>

<div class="edit-emp-page">
    <div class="page-header">
        <div>
            <h2>Employee Directory</h2>
            <p class="page-subtitle">Browse team members, roles, work contact details, and employee profiles.</p>
        </div>
        <div class="page-header-actions">
            <a href="employees.php?<?= htmlspecialchars($exportUrlParams) ?>" class="btn btn--secondary btn--sm">Export CSV</a>
            <?php if ($canManageEmployees): ?>
                <a href="add_employee.php" class="btn btn--sm">+ Add Employee</a>
            <?php endif; ?>
        </div>
    </div>

    <div class="card">
        <form method="GET" action="employees.php" class="settings-form">
            <div class="edit-emp-two-col">
                <div class="field-group">
                    <label for="q" class="field-label">Search Name or Email</label>
                    <input type="text" id="q" name="q" value="<?= htmlspecialchars($search) ?>" placeholder="e.g. Alex Rivera or alex@company.com..." class="field-control">
                </div>

                <div class="field-group">
                    <label for="department_id" class="field-label">Department</label>
                    <select id="department_id" name="department_id" class="field-control">
                        <option value="">All Departments</option>
                        <?php foreach ($departments as $dept): ?>
                            <option value="<?= (int)$dept['department_id'] ?>" <?= $departmentFilter === (int)$dept['department_id'] ? 'selected' : '' ?>>
                                <?= htmlspecialchars((string)$dept['department_name']) ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
            </div>

            <div class="add-emp-three-col">
                <div class="field-group">
                    <label for="position_id" class="field-label">Position</label>
                    <select id="position_id" name="position_id" class="field-control">
                        <option value="">All Positions</option>
                        <?php foreach ($positions as $pos): ?>
                            <option value="<?= (int)$pos['position_id'] ?>" <?= $positionFilter === (int)$pos['position_id'] ? 'selected' : '' ?>>
                                <?= htmlspecialchars((string)$pos['job_title']) ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <div class="field-group">
                    <label for="location_id" class="field-label">Work Location</label>
                    <select id="location_id" name="location_id" class="field-control">
                        <option value="">All Locations</option>
                        <?php foreach ($locations as $loc): ?>
                            <option value="<?= (int)$loc['location_id'] ?>" <?= $locationFilter === (int)$loc['location_id'] ? 'selected' : '' ?>>
                                <?= htmlspecialchars((string)$loc['location_name']) ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <div class="field-group">
                    <label for="status" class="field-label">Status</label>
                    <select id="status" name="status" class="field-control">
                        <option value="">All Statuses</option>
                        <option value="active" <?= $statusFilter === 'active' ? 'selected' : '' ?>>Active</option>
                        <option value="on_leave" <?= $statusFilter === 'on_leave' ? 'selected' : '' ?>>On Leave</option>
                        <option value="terminated" <?= $statusFilter === 'terminated' ? 'selected' : '' ?>>Terminated</option>
                    </select>
                </div>
            </div>

            <div class="edit-emp-two-col">
                <div class="field-group">
                    <label for="employment_type" class="field-label">Employment Type</label>
                    <select id="employment_type" name="employment_type" class="field-control">
                        <option value="">All Types</option>
                        <option value="full_time" <?= $typeFilter === 'full_time' ? 'selected' : '' ?>>Full Time</option>
                        <option value="part_time" <?= $typeFilter === 'part_time' ? 'selected' : '' ?>>Part Time</option>
                        <option value="contractor" <?= $typeFilter === 'contractor' ? 'selected' : '' ?>>Contractor</option>
                    </select>
                </div>

                <div class="field-group">
                    <span class="field-label">Actions</span>
                    <div class="settings-form-actions">
                        <?php if ($hasWarningHelper): ?>
                            <label class="pin-checkbox-label">
                                <input type="checkbox" name="flagged" value="1" <?= $flaggedOnly ? 'checked' : '' ?>>
                                <span>Warning Flagged Only</span>
                            </label>
                        <?php endif; ?>
                        <button type="submit" class="btn btn--sm">Apply Filters</button>
                        <?php if ($hasActiveFilters): ?>
                            <a href="employees.php" class="btn btn--secondary btn--sm">Reset</a>
                        <?php endif; ?>
                    </div>
                </div>
            </div>
        </form>
    </div>

    <div class="card">
        <div class="card-head">
            <h3>Staff Members (<?= count($employees) ?>)</h3>
        </div>

        <?php if (!empty($employees)): ?>
            <div class="table-responsive mobile-card-table-wrap">
                <table class="mobile-card-table">
                    <thead>
                        <tr>
                            <th>Employee</th>
                            <th>Role</th>
                            <th>Work Contact</th>
                            <th>Location</th>
                            <th>Status</th>
                            <th>Actions</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($employees as $emp):
                            $empId = (int)$emp['employee_id'];
                            $fullName = trim((string)$emp['first_name'] . ' ' . (string)$emp['last_name']);
                            $statusKey = (string)$emp['employment_status'];
                            $statusClass = $statusBadgeMap[$statusKey] ?? 'status-badge--info';
                            $warningFlag = $emp['_warning_flag'] ?? null;

                            $bizPhone = !empty($emp['business_phone']) && function_exists('decryptField')
                                ? (decryptField((string)$emp['business_phone']) ?? '')
                                : '';
                            $bizExt = trim((string)($emp['business_extension'] ?? ''));
                            $bizPhoneDisplay = $bizPhone;
                            if ($bizPhoneDisplay !== '' && $bizExt !== '') {
                                $bizPhoneDisplay .= ' ext. ' . $bizExt;
                            } elseif ($bizPhoneDisplay === '' && $bizExt !== '') {
                                $bizPhoneDisplay = 'Ext. ' . $bizExt;
                            }
                        ?>
                            <tr>
                                <td data-label="Employee" class="mobile-card-primary">
                                    <div class="cell-stack">
                                        <a href="view_employee.php?id=<?= $empId ?>" class="view-emp-link">
                                            <?= htmlspecialchars($fullName) ?>
                                        </a>
                                        <?php if ($hasWarningHelper && !empty($warningFlag['flagged'])): ?>
                                            <span class="status-badge status-badge--danger">
                                                Flag: <?= htmlspecialchars((string)($warningFlag['summary'] ?? 'Active')) ?>
                                            </span>
                                        <?php endif; ?>
                                    </div>
                                </td>
                                <td data-label="Role">
                                    <?= htmlspecialchars((string)($emp['job_title'] ?? 'Unassigned')) ?>
                                </td>
                                <td data-label="Work Contact">
                                    <div class="cell-stack">
                                        <a href="mailto:<?= htmlspecialchars((string)$emp['work_email']) ?>" class="view-emp-link cell-link-break">
                                            <?= htmlspecialchars((string)$emp['work_email']) ?>
                                        </a>
                                        <?php if ($bizPhoneDisplay !== ''): ?>
                                            <div class="view-emp-submeta"><?= htmlspecialchars($bizPhoneDisplay) ?></div>
                                        <?php endif; ?>
                                    </div>
                                </td>
                                <td data-label="Location">
                                    <?= htmlspecialchars((string)($emp['location_name'] ?? 'Unassigned')) ?>
                                </td>
                                <td data-label="Status">
                                    <span class="status-badge <?= $statusClass ?>">
                                        <?= htmlspecialchars(ucwords(str_replace('_', ' ', $statusKey))) ?>
                                    </span>
                                    <div class="view-emp-submeta">
                                        <?= htmlspecialchars(ucwords(str_replace('_', ' ', (string)$emp['employment_type']))) ?>
                                    </div>
                                </td>
                                <td data-label="Actions">
                                    <div class="action-btn-group">
                                        <a href="view_employee.php?id=<?= $empId ?>" class="btn btn--secondary btn--sm">View</a>
                                        <?php if ($canManageEmployees): ?>
                                            <a href="edit_employee.php?id=<?= $empId ?>" class="btn btn--sm">Edit</a>
                                        <?php endif; ?>
                                    </div>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php else: ?>
            <p class="empty-state">No employees match the current search or filter criteria.</p>
        <?php endif; ?>
    </div>
</div>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>
