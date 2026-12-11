<?php
// public/benefit_enrollments.php - Employee Benefit Enrollments Management
require_once __DIR__ . '/../includes/auth.php';

requireLogin();

if (!hasRole('admin') && !hasRole('manager') && !hasRole('hr_specialist')) {
    http_response_code(403);
    $pageTitle = 'Access Denied';
    require_once __DIR__ . '/../includes/header.php';
    echo '<div class="alert-box alert-box--error"><strong>Access Denied:</strong> Manager or HR privileges required.</div>';
    require_once __DIR__ . '/../includes/footer.php';
    exit;
}

/**
 * Neutralize spreadsheet formula prefixes (=, +, -, @) on exported CSV cells.
 */
function sanitizeBenefitEnrollmentCsvCell(string $value): string
{
    $trimmedStart = ltrim($value, " \t\r\n");
    if ($trimmedStart !== '' && in_array($trimmedStart[0], ['=', '+', '-', '@'], true)) {
        return "'" . $value;
    }
    return $value;
}

// Handle CSV Export before any HTML output
if (($_GET['export'] ?? '') === 'csv') {
    $exportStmt = $pdo->query('
        SELECT
            be.enrollment_id,
            be.employee_id,
            e.first_name,
            e.last_name,
            e.work_email,
            d.department_name,
            be.plan_id,
            bp.plan_name,
            bp.provider_name,
            bp.plan_type,
            be.coverage_tier,
            be.employee_contribution,
            be.employer_contribution,
            be.start_date,
            be.end_date
        FROM benefit_enrollments be
        JOIN employees e ON be.employee_id = e.employee_id
        LEFT JOIN departments d ON e.department_id = d.department_id
        JOIN benefit_plans bp ON be.plan_id = bp.plan_id
        ORDER BY e.last_name ASC, e.first_name ASC, be.start_date DESC, be.enrollment_id DESC
    ');
    $exportEnrollments = $exportStmt->fetchAll(PDO::FETCH_ASSOC);

    if (function_exists('logAudit')) {
        try {
            logAudit(
                $pdo,
                'benefit_enrollment.exported',
                'benefit_enrollment',
                null,
                'Exported ' . count($exportEnrollments) . ' benefit enrollment record(s) to CSV',
                null,
                [
                    'format'    => 'csv',
                    'row_count' => count($exportEnrollments),
                ]
            );
        } catch (Throwable $auditEx) {
            error_log('Audit log failed in benefit enrollments CSV export: ' . $auditEx->getMessage());
        }
    }

    $filename = 'benefit_enrollments_' . date('Y-m-d') . '.csv';
    header('Content-Type: text/csv; charset=UTF-8');
    header('Content-Disposition: attachment; filename="' . $filename . '"');
    header('X-Content-Type-Options: nosniff');

    $out = fopen('php://output', 'w');
    fwrite($out, "\xEF\xBB\xBF");

    fputcsv($out, [
        'Enrollment ID',
        'Employee ID',
        'Employee Name',
        'Work Email',
        'Department',
        'Plan ID',
        'Benefit Plan',
        'Provider',
        'Plan Type',
        'Coverage Tier',
        'Employee Cost ($/mo)',
        'Employer Cost ($/mo)',
        'Total Monthly Cost ($/mo)',
        'Start Date',
        'End Date',
    ]);

    foreach ($exportEnrollments as $row) {
        $empFullName = trim((string)($row['first_name'] ?? '') . ' ' . (string)($row['last_name'] ?? ''));
        $deptName    = !empty($row['department_name']) ? (string)$row['department_name'] : 'Unassigned';
        $empCost     = (float)($row['employee_contribution'] ?? 0);
        $emprCost    = (float)($row['employer_contribution'] ?? 0);
        $totalCost   = $empCost + $emprCost;

        fputcsv($out, [
            (int)$row['enrollment_id'],
            (int)$row['employee_id'],
            sanitizeBenefitEnrollmentCsvCell($empFullName),
            sanitizeBenefitEnrollmentCsvCell((string)($row['work_email'] ?? '')),
            sanitizeBenefitEnrollmentCsvCell($deptName),
            (int)$row['plan_id'],
            sanitizeBenefitEnrollmentCsvCell((string)($row['plan_name'] ?? '')),
            sanitizeBenefitEnrollmentCsvCell((string)($row['provider_name'] ?? '')),
            sanitizeBenefitEnrollmentCsvCell((string)($row['plan_type'] ?? '')),
            sanitizeBenefitEnrollmentCsvCell(ucwords(str_replace('_', ' ', (string)($row['coverage_tier'] ?? '')))),
            number_format($empCost, 2, '.', ''),
            number_format($emprCost, 2, '.', ''),
            number_format($totalCost, 2, '.', ''),
            (string)($row['start_date'] ?? ''),
            !empty($row['end_date']) ? (string)$row['end_date'] : 'Present',
        ]);
    }

    fclose($out);
    exit;
}

$error = '';
$success = '';

// Handle Enrollment Creation, Update, or Deletion
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verifyCsrf();

    $action                = $_POST['action'] ?? '';
    $enrollmentId          = filter_input(INPUT_POST, 'enrollment_id', FILTER_VALIDATE_INT);
    $employeeId            = filter_input(INPUT_POST, 'employee_id', FILTER_VALIDATE_INT);
    $planId                = filter_input(INPUT_POST, 'plan_id', FILTER_VALIDATE_INT);
    $coverageTier          = $_POST['coverage_tier'] ?? 'individual';
    $employeeContribution  = (float)($_POST['employee_contribution'] ?? 0.00);
    $employerContribution  = (float)($_POST['employer_contribution'] ?? 0.00);
    $startDate             = $_POST['start_date'] ?? date('Y-m-d');
    $endDate               = !empty($_POST['end_date']) ? $_POST['end_date'] : null;

    if ($action === 'delete' && $enrollmentId) {
        try {
            $oldStmt = $pdo->prepare('
                SELECT enrollment_id, employee_id, plan_id, coverage_tier, employee_contribution, employer_contribution, start_date, end_date
                FROM benefit_enrollments
                WHERE enrollment_id = :id
                LIMIT 1
            ');
            $oldStmt->execute(['id' => $enrollmentId]);
            $oldRow = $oldStmt->fetch(PDO::FETCH_ASSOC);

            $stmt = $pdo->prepare('DELETE FROM benefit_enrollments WHERE enrollment_id = :id');
            $stmt->execute(['id' => $enrollmentId]);

            if ($oldRow && $stmt->rowCount() > 0) {
                logAudit(
                    $pdo,
                    'benefit_enrollment.deleted',
                    'benefit_enrollment',
                    $enrollmentId,
                    'Deleted benefit enrollment #' . $enrollmentId . ' for employee #' . $oldRow['employee_id'],
                    $oldRow,
                    null
                );
            }

            $success = 'Benefit enrollment record deleted successfully!';
        } catch (Exception $e) {
            $error = 'Failed to delete enrollment: ' . $e->getMessage();
        }
    } elseif ($action === 'update' && $enrollmentId) {
        if (!$employeeId || !$planId || empty($startDate)) {
            $error = 'Employee, benefit plan, and start date are required.';
        } else {
            try {
                $oldStmt = $pdo->prepare('
                    SELECT enrollment_id, employee_id, plan_id, coverage_tier, employee_contribution, employer_contribution, start_date, end_date
                    FROM benefit_enrollments
                    WHERE enrollment_id = :id
                    LIMIT 1
                ');
                $oldStmt->execute(['id' => $enrollmentId]);
                $oldRow = $oldStmt->fetch(PDO::FETCH_ASSOC) ?: null;

                $stmt = $pdo->prepare('
                    UPDATE benefit_enrollments
                    SET employee_id = :emp_id, plan_id = :plan_id, coverage_tier = :tier,
                        employee_contribution = :emp_contrib, employer_contribution = :empr_contrib,
                        start_date = :start_date, end_date = :end_date
                    WHERE enrollment_id = :id
                ');
                $stmt->execute([
                    'emp_id'       => $employeeId,
                    'plan_id'      => $planId,
                    'tier'         => $coverageTier,
                    'emp_contrib'  => $employeeContribution,
                    'empr_contrib' => $employerContribution,
                    'start_date'   => $startDate,
                    'end_date'     => $endDate,
                    'id'           => $enrollmentId
                ]);

                logAudit(
                    $pdo,
                    'benefit_enrollment.updated',
                    'benefit_enrollment',
                    $enrollmentId,
                    'Updated benefit enrollment #' . $enrollmentId . ' for employee #' . $employeeId,
                    $oldRow,
                    [
                        'enrollment_id'         => $enrollmentId,
                        'employee_id'           => $employeeId,
                        'plan_id'               => $planId,
                        'coverage_tier'         => $coverageTier,
                        'employee_contribution' => $employeeContribution,
                        'employer_contribution' => $employerContribution,
                        'start_date'            => $startDate,
                        'end_date'              => $endDate,
                    ]
                );

                $success = 'Enrollment updated successfully!';
            } catch (Exception $e) {
                $error = 'Failed to update enrollment: ' . $e->getMessage();
            }
        }
    } elseif ($action === 'create') {
        if (!$employeeId || !$planId || empty($startDate)) {
            $error = 'Employee, benefit plan, and start date are required.';
        } else {
            try {
                $stmt = $pdo->prepare('
                    INSERT INTO benefit_enrollments (
                        employee_id, plan_id, coverage_tier, employee_contribution, employer_contribution, start_date, end_date
                    ) VALUES (
                        :emp_id, :plan_id, :tier, :emp_contrib, :empr_contrib, :start_date, :end_date
                    )
                ');
                $stmt->execute([
                    'emp_id'       => $employeeId,
                    'plan_id'      => $planId,
                    'tier'         => $coverageTier,
                    'emp_contrib'  => $employeeContribution,
                    'empr_contrib' => $employerContribution,
                    'start_date'   => $startDate,
                    'end_date'     => $endDate
                ]);
                $newEnrollmentId = $pdo->lastInsertId();

                logAudit(
                    $pdo,
                    'benefit_enrollment.created',
                    'benefit_enrollment',
                    $newEnrollmentId,
                    'Enrolled employee #' . $employeeId . ' in benefit plan #' . $planId . ' (enrollment #' . $newEnrollmentId . ')',
                    null,
                    [
                        'enrollment_id'         => (int)$newEnrollmentId,
                        'employee_id'           => $employeeId,
                        'plan_id'               => $planId,
                        'coverage_tier'         => $coverageTier,
                        'employee_contribution' => $employeeContribution,
                        'employer_contribution' => $employerContribution,
                        'start_date'            => $startDate,
                        'end_date'              => $endDate,
                    ]
                );

                $success = 'Employee enrolled in benefit plan successfully!';
            } catch (Exception $e) {
                $error = 'Failed to save enrollment: ' . $e->getMessage();
            }
        }
    }
}

// Fetch single enrollment record for editing
$editEnr = null;
$editId  = filter_input(INPUT_GET, 'edit_id', FILTER_VALIDATE_INT);
if ($editId) {
    $editStmt = $pdo->prepare('SELECT * FROM benefit_enrollments WHERE enrollment_id = :id LIMIT 1');
    $editStmt->execute(['id' => $editId]);
    $editEnr = $editStmt->fetch();
}

$employeesList = $pdo->query('
    SELECT employee_id, first_name, last_name, work_email
    FROM employees
    WHERE employment_status = "active"
    ORDER BY last_name ASC, first_name ASC
')->fetchAll();

$plansList = $pdo->query('
    SELECT plan_id, plan_name, provider_name, plan_type
    FROM benefit_plans
    ORDER BY plan_name ASC
')->fetchAll();

$enrollments = $pdo->query('
    SELECT be.*, e.first_name, e.last_name, e.work_email, bp.plan_name, bp.provider_name, bp.plan_type
    FROM benefit_enrollments be
    JOIN employees e ON be.employee_id = e.employee_id
    JOIN benefit_plans bp ON be.plan_id = bp.plan_id
    ORDER BY be.start_date DESC
')->fetchAll();

$pageTitle = 'Employee Benefit Enrollments';
require_once __DIR__ . '/../includes/header.php';
?>

<div class="benefits-page">
    <div class="page-header">
        <div>
            <h2>Employee Benefit Enrollments</h2>
            <p class="page-subtitle">Enroll employees in medical, dental, and retirement plans and manage contribution splits.</p>
        </div>
        <div class="page-header-actions">
            <a href="benefit_enrollments.php?export=csv" class="btn btn--secondary btn--sm">Export CSV</a>
            <?php if (hasRole('admin')): ?>
                <a href="benefit_plans.php" class="btn btn--secondary btn--sm">Manage Benefit Plans</a>
            <?php endif; ?>
        </div>
    </div>

    <?php if ($error): ?>
        <div class="alert-box alert-box--error"><?= htmlspecialchars($error) ?></div>
    <?php endif; ?>
    <?php if ($success): ?>
        <div class="alert-box alert-box--success"><?= htmlspecialchars($success) ?></div>
    <?php endif; ?>

    <!-- New / Edit Enrollment Form Card -->
    <div class="card">
        <div class="card-head">
            <h3><?= $editEnr ? 'Edit Benefit Enrollment' : 'Enroll Employee in Plan' ?></h3>
        </div>

        <form method="POST" action="benefit_enrollments.php" class="benefits-form">
            <?= csrfField() ?>
            <input type="hidden" name="action" value="<?= $editEnr ? 'update' : 'create' ?>">
            <?php if ($editEnr): ?>
                <input type="hidden" name="enrollment_id" value="<?= $editEnr['enrollment_id'] ?>">
            <?php endif; ?>

            <div class="benefits-two-col">
                <div class="field-group">
                    <label for="employee_id" class="field-label">Employee *</label>
                    <select id="employee_id" name="employee_id" required class="field-control">
                        <option value="">-- Select Employee --</option>
                        <?php foreach ($employeesList as $emp): ?>
                            <option value="<?= $emp['employee_id'] ?>" <?= ($editEnr['employee_id'] ?? '') == $emp['employee_id'] ? 'selected' : '' ?>>
                                <?= htmlspecialchars($emp['last_name'] . ', ' . $emp['first_name']) ?> (<?= htmlspecialchars($emp['work_email']) ?>)
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <div class="field-group">
                    <label for="plan_id" class="field-label">Benefit Plan *</label>
                    <select id="plan_id" name="plan_id" required class="field-control">
                        <option value="">-- Select Benefit Plan --</option>
                        <?php foreach ($plansList as $p): ?>
                            <option value="<?= $p['plan_id'] ?>" <?= ($editEnr['plan_id'] ?? '') == $p['plan_id'] ? 'selected' : '' ?>>
                                <?= htmlspecialchars($p['plan_name']) ?> (<?= htmlspecialchars($p['provider_name']) ?>)
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
            </div>

            <div class="field-group">
                <label for="coverage_tier" class="field-label">Coverage Tier *</label>
                <select id="coverage_tier" name="coverage_tier" required class="field-control">
                    <option value="individual" <?= ($editEnr['coverage_tier'] ?? 'individual') === 'individual' ? 'selected' : '' ?>>Individual Only</option>
                    <option value="spouse" <?= ($editEnr['coverage_tier'] ?? '') === 'spouse' ? 'selected' : '' ?>>Individual + Spouse</option>
                    <option value="family" <?= ($editEnr['coverage_tier'] ?? '') === 'family' ? 'selected' : '' ?>>Full Family</option>
                </select>
            </div>

            <div class="benefits-two-col">
                <div class="field-group">
                    <label for="employee_contribution" class="field-label">Employee Cost ($/mo)</label>
                    <input type="number" step="0.01" id="employee_contribution" name="employee_contribution" value="<?= htmlspecialchars($editEnr['employee_contribution'] ?? '0.00') ?>" class="field-control">
                </div>
                <div class="field-group">
                    <label for="employer_contribution" class="field-label">Employer Cost ($/mo)</label>
                    <input type="number" step="0.01" id="employer_contribution" name="employer_contribution" value="<?= htmlspecialchars($editEnr['employer_contribution'] ?? '0.00') ?>" class="field-control">
                </div>
            </div>

            <div class="benefits-two-col">
                <div class="field-group">
                    <label for="start_date" class="field-label">Enrollment Start *</label>
                    <input type="date" id="start_date" name="start_date" required value="<?= htmlspecialchars($editEnr['start_date'] ?? date('Y-m-d')) ?>" class="field-control">
                </div>
                <div class="field-group">
                    <label for="end_date" class="field-label">End Date (Optional)</label>
                    <input type="date" id="end_date" name="end_date" value="<?= htmlspecialchars($editEnr['end_date'] ?? '') ?>" class="field-control">
                </div>
            </div>

            <div class="benefits-form-actions">
                <button type="submit" class="btn"><?= $editEnr ? 'Save Changes' : 'Enroll Employee' ?></button>
                <?php if ($editEnr): ?>
                    <a href="benefit_enrollments.php" class="btn btn--secondary">Cancel</a>
                <?php endif; ?>
            </div>
        </form>
    </div>

    <!-- Enrollments Log Table Card -->
    <div class="card">
        <div class="card-head">
            <h3>Active &amp; Past Enrollments</h3>
        </div>

        <div class="table-responsive mobile-card-table-wrap">
            <table class="mobile-card-table">
                <thead>
                    <tr>
                        <th>Employee</th>
                        <th>Plan &amp; Provider</th>
                        <th>Coverage Tier</th>
                        <th>Monthly Cost (Emp / Co)</th>
                        <th>Effective Dates</th>
                        <th class="col-actions-right">Actions</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (!empty($enrollments)): ?>
                        <?php foreach ($enrollments as $enr): ?>
                            <tr>
                                <td data-label="Employee" class="mobile-card-primary">
                                    <strong><?= htmlspecialchars($enr['first_name'] . ' ' . $enr['last_name']) ?></strong>
                                </td>
                                <td data-label="Plan &amp; Provider">
                                    <strong><?= htmlspecialchars($enr['plan_name']) ?></strong>
                                    <span class="benefits-subtext"><?= htmlspecialchars($enr['provider_name']) ?></span>
                                </td>
                                <td data-label="Coverage Tier"><?= htmlspecialchars(ucwords($enr['coverage_tier'])) ?></td>
                                <td data-label="Monthly Cost (Emp / Co)">
                                    $<?= number_format($enr['employee_contribution'], 2) ?> /
                                    $<?= number_format($enr['employer_contribution'], 2) ?>
                                </td>
                                <td data-label="Effective Dates">
                                    <?= date('M j, Y', strtotime($enr['start_date'])) ?> &ndash;
                                    <?= $enr['end_date'] ? date('M j, Y', strtotime($enr['end_date'])) : 'Present' ?>
                                </td>
                                <td data-label="Actions" class="col-actions-right">
                                    <div class="action-btn-group">
                                        <a href="benefit_enrollments.php?edit_id=<?= $enr['enrollment_id'] ?>" class="btn btn--secondary btn--sm">Edit</a>
                                        <form method="POST" action="benefit_enrollments.php" onsubmit="return confirm('Delete this enrollment record?');" class="inline-form">
                                            <?= csrfField() ?>
                                            <input type="hidden" name="action" value="delete">
                                            <input type="hidden" name="enrollment_id" value="<?= $enr['enrollment_id'] ?>">
                                            <button type="submit" class="btn btn--danger btn--sm">Remove</button>
                                        </form>
                                    </div>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    <?php else: ?>
                        <tr>
                            <td colspan="6" class="empty-state">No active benefit enrollments recorded.</td>
                        </tr>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>
</div>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>
