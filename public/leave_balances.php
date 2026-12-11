<?php
// public/leave_balances.php - Admin Management of Employee PTO & Leave Allocations
require_once __DIR__ . '/../includes/auth.php';

requireLogin();

if (!hasRole('admin')) {
    http_response_code(403);
    $pageTitle = 'Access Denied';
    require_once __DIR__ . '/../includes/header.php';
    echo '<div class="alert-box alert-box--error"><strong>Access Denied:</strong> Admin privileges required.</div>';
    require_once __DIR__ . '/../includes/footer.php';
    exit;
}

$error = '';
$success = '';

// Handle Form Submissions (Assign / Update / Delete Leave Balance)
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verifyCsrf();

    $action         = $_POST['action'] ?? '';
    $balanceId      = filter_input(INPUT_POST, 'balance_id', FILTER_VALIDATE_INT);
    $employeeId     = filter_input(INPUT_POST, 'employee_id', FILTER_VALIDATE_INT);
    $leaveTypeId    = filter_input(INPUT_POST, 'leave_type_id', FILTER_VALIDATE_INT);
    $fiscalYear     = filter_input(INPUT_POST, 'fiscal_year', FILTER_VALIDATE_INT) ?? (int)date('Y');
    $totalAllocated = (float)($_POST['total_allocated'] ?? 0.00);
    $carryoverHours = (float)($_POST['carryover_hours'] ?? 0.00);
    $usedHours      = (float)($_POST['used_hours'] ?? 0.00);

    if ($action === 'delete' && $balanceId) {
        try {
            $oldStmt = $pdo->prepare('
                SELECT balance_id, employee_id, leave_type_id, fiscal_year, total_allocated, carryover_hours, used_hours
                FROM leave_balances
                WHERE balance_id = :id
                LIMIT 1
            ');
            $oldStmt->execute(['id' => $balanceId]);
            $oldBal = $oldStmt->fetch(PDO::FETCH_ASSOC);

            $stmt = $pdo->prepare('DELETE FROM leave_balances WHERE balance_id = :id');
            $stmt->execute(['id' => $balanceId]);

            if ($oldBal && $stmt->rowCount() > 0) {
                logAudit(
                    $pdo,
                    'leave_balance.deleted',
                    'leave_balance',
                    $balanceId,
                    'Deleted leave balance #' . $balanceId . ' for employee #' . $oldBal['employee_id'] . ' (' . $oldBal['fiscal_year'] . ')',
                    $oldBal,
                    null
                );
            }

            $success = 'Employee leave balance entry deleted successfully.';
        } catch (Exception $e) {
            $error = 'Failed to delete record: ' . $e->getMessage();
        }
    } elseif ($action === 'update' && $balanceId) {
        try {
            $oldStmt = $pdo->prepare('
                SELECT balance_id, employee_id, leave_type_id, fiscal_year, total_allocated, carryover_hours, used_hours
                FROM leave_balances
                WHERE balance_id = :id
                LIMIT 1
            ');
            $oldStmt->execute(['id' => $balanceId]);
            $oldBal = $oldStmt->fetch(PDO::FETCH_ASSOC) ?: null;

            $stmt = $pdo->prepare('
                UPDATE leave_balances
                SET total_allocated = :allocated, carryover_hours = :carryover, used_hours = :used
                WHERE balance_id = :id
            ');
            $stmt->execute([
                'allocated' => $totalAllocated,
                'carryover' => $carryoverHours,
                'used'      => $usedHours,
                'id'        => $balanceId
            ]);

            logAudit(
                $pdo,
                'leave_balance.updated',
                'leave_balance',
                $balanceId,
                'Updated leave balance #' . $balanceId . ($oldBal ? ' for employee #' . $oldBal['employee_id'] : ''),
                $oldBal,
                [
                    'balance_id'      => $balanceId,
                    'employee_id'     => $oldBal['employee_id'] ?? $employeeId,
                    'leave_type_id'   => $oldBal['leave_type_id'] ?? $leaveTypeId,
                    'fiscal_year'     => $oldBal['fiscal_year'] ?? $fiscalYear,
                    'total_allocated' => $totalAllocated,
                    'carryover_hours' => $carryoverHours,
                    'used_hours'      => $usedHours,
                ]
            );

            $success = 'Leave allocation updated successfully.';
        } catch (Exception $e) {
            $error = 'Failed to update balance: ' . $e->getMessage();
        }
    } elseif ($action === 'create') {
        if (!$employeeId || !$leaveTypeId || !$fiscalYear) {
            $error = 'Employee, leave type, and fiscal year are required.';
        } else {
            try {
                $existingStmt = $pdo->prepare('
                    SELECT balance_id, employee_id, leave_type_id, fiscal_year, total_allocated, carryover_hours, used_hours
                    FROM leave_balances
                    WHERE employee_id = :emp_id AND leave_type_id = :type_id AND fiscal_year = :year
                    LIMIT 1
                ');
                $existingStmt->execute([
                    'emp_id'  => $employeeId,
                    'type_id' => $leaveTypeId,
                    'year'    => $fiscalYear,
                ]);
                $existingBal = $existingStmt->fetch(PDO::FETCH_ASSOC) ?: null;

                // Upsert on unique key (employee_id, leave_type_id, fiscal_year)
                $stmt = $pdo->prepare('
                    INSERT INTO leave_balances (employee_id, leave_type_id, fiscal_year, total_allocated, carryover_hours, used_hours)
                    VALUES (:emp_id, :type_id, :year, :allocated, :carryover, :used)
                    ON DUPLICATE KEY UPDATE
                        total_allocated = VALUES(total_allocated),
                        carryover_hours = VALUES(carryover_hours),
                        used_hours = VALUES(used_hours)
                ');
                $stmt->execute([
                    'emp_id'    => $employeeId,
                    'type_id'   => $leaveTypeId,
                    'year'      => $fiscalYear,
                    'allocated' => $totalAllocated,
                    'carryover' => $carryoverHours,
                    'used'      => $usedHours
                ]);

                $targetId = $existingBal ? (int)$existingBal['balance_id'] : (int)$pdo->lastInsertId();

                logAudit(
                    $pdo,
                    'leave_balance.assigned',
                    'leave_balance',
                    $targetId ?: null,
                    'Assigned leave balance (' . $totalAllocated . 'h) to employee #' . $employeeId . ' for FY ' . $fiscalYear,
                    $existingBal,
                    [
                        'balance_id'      => $targetId ?: null,
                        'employee_id'     => $employeeId,
                        'leave_type_id'   => $leaveTypeId,
                        'fiscal_year'     => $fiscalYear,
                        'total_allocated' => $totalAllocated,
                        'carryover_hours' => $carryoverHours,
                        'used_hours'      => $usedHours,
                    ]
                );

                $success = 'Leave balance allocated successfully.';
            } catch (Exception $e) {
                $error = 'Failed to save balance: ' . $e->getMessage();
            }
        }
    }
}

// Fetch record for editing
$editBal = null;
$editId  = filter_input(INPUT_GET, 'edit_id', FILTER_VALIDATE_INT);
if ($editId) {
    $editStmt = $pdo->prepare('SELECT * FROM leave_balances WHERE balance_id = :id LIMIT 1');
    $editStmt->execute(['id' => $editId]);
    $editBal = $editStmt->fetch();
}

// Dropdown lookups
$employees = $pdo->query('
    SELECT employee_id, first_name, last_name
    FROM employees
    WHERE employment_status = "active"
    ORDER BY last_name ASC, first_name ASC
')->fetchAll();

$leaveTypes = $pdo->query('SELECT * FROM leave_types ORDER BY type_name ASC')->fetchAll();

// Year Filter
$filterYear = filter_input(INPUT_GET, 'year', FILTER_VALIDATE_INT) ?? (int)date('Y');

// Query active allocations
$balStmt = $pdo->prepare('
    SELECT lb.*, e.first_name, e.last_name, lt.type_name, lt.is_paid
    FROM leave_balances lb
    JOIN employees e ON lb.employee_id = e.employee_id
    JOIN leave_types lt ON lb.leave_type_id = lt.leave_type_id
    WHERE lb.fiscal_year = :year
    ORDER BY e.last_name ASC, lt.type_name ASC
');
$balStmt->execute(['year' => $filterYear]);
$balances = $balStmt->fetchAll();

$pageTitle = 'Employee Leave Allocations';
require_once __DIR__ . '/../includes/header.php';
?>

<div class="settings-page">
    <div class="page-header">
        <div>
            <h2>Employee PTO &amp; Leave Allocations</h2>
            <p class="page-subtitle">Assign annual PTO hours, track carryover, and manage individual leave balances.</p>
        </div>
    </div>

    <div class="settings-layout">
        <?php require_once __DIR__ . '/../includes/settings_sidebar.php'; ?>

        <main class="settings-content">
            <?php if ($error): ?>
                <div class="alert-box alert-box--error"><?= htmlspecialchars($error) ?></div>
            <?php endif; ?>
            <?php if ($success): ?>
                <div class="alert-box alert-box--success"><?= htmlspecialchars($success) ?></div>
            <?php endif; ?>

            <!-- Add / Edit Leave Allocation Form Card -->
            <div class="card">
                <div class="card-head">
                    <h3><?= $editBal ? 'Edit Leave Allocation' : 'Allocate Leave to Employee' ?></h3>
                </div>

                <form method="POST" action="leave_balances.php?year=<?= (int)$filterYear ?>" class="settings-form">
                    <?= csrfField() ?>
                    <input type="hidden" name="action" value="<?= $editBal ? 'update' : 'create' ?>">
                    <?php if ($editBal): ?>
                        <input type="hidden" name="balance_id" value="<?= (int)$editBal['balance_id'] ?>">
                    <?php endif; ?>

                    <div class="settings-three-col">
                        <div class="field-group">
                            <label for="employee_id" class="field-label">Employee *</label>
                            <select id="employee_id" name="employee_id" required <?= $editBal ? 'disabled' : '' ?> class="field-control">
                                <option value="">-- Select Employee --</option>
                                <?php foreach ($employees as $emp): ?>
                                    <option value="<?= (int)$emp['employee_id'] ?>" <?= ($editBal['employee_id'] ?? '') == $emp['employee_id'] ? 'selected' : '' ?>>
                                        <?= htmlspecialchars($emp['last_name'] . ', ' . $emp['first_name']) ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                            <?php if ($editBal): ?>
                                <input type="hidden" name="employee_id" value="<?= (int)$editBal['employee_id'] ?>">
                            <?php endif; ?>
                        </div>

                        <div class="field-group">
                            <label for="leave_type_id" class="field-label">Leave Category *</label>
                            <select id="leave_type_id" name="leave_type_id" required <?= $editBal ? 'disabled' : '' ?> class="field-control">
                                <option value="">-- Select Category --</option>
                                <?php foreach ($leaveTypes as $lt): ?>
                                    <option value="<?= (int)$lt['leave_type_id'] ?>" <?= ($editBal['leave_type_id'] ?? '') == $lt['leave_type_id'] ? 'selected' : '' ?>>
                                        <?= htmlspecialchars($lt['type_name']) ?> <?= $lt['is_paid'] ? '(Paid)' : '(Unpaid)' ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                            <?php if ($editBal): ?>
                                <input type="hidden" name="leave_type_id" value="<?= (int)$editBal['leave_type_id'] ?>">
                            <?php endif; ?>
                        </div>

                        <div class="field-group">
                            <label for="fiscal_year" class="field-label">Fiscal Year *</label>
                            <input type="number" id="fiscal_year" name="fiscal_year" required value="<?= htmlspecialchars((string)($editBal['fiscal_year'] ?? $filterYear)) ?>" class="field-control">
                        </div>
                    </div>

                    <div class="settings-three-col">
                        <div class="field-group">
                            <label for="total_allocated" class="field-label">Annual Allocated Hours *</label>
                            <input type="number" step="0.5" id="total_allocated" name="total_allocated" required value="<?= htmlspecialchars((string)($editBal['total_allocated'] ?? '80.00')) ?>" class="field-control">
                        </div>
                        <div class="field-group">
                            <label for="carryover_hours" class="field-label">Carryover Hours</label>
                            <input type="number" step="0.5" id="carryover_hours" name="carryover_hours" value="<?= htmlspecialchars((string)($editBal['carryover_hours'] ?? '0.00')) ?>" class="field-control">
                        </div>
                        <div class="field-group">
                            <label for="used_hours" class="field-label">Used Hours</label>
                            <input type="number" step="0.5" id="used_hours" name="used_hours" value="<?= htmlspecialchars((string)($editBal['used_hours'] ?? '0.00')) ?>" class="field-control">
                        </div>
                    </div>

                    <div class="settings-form-actions">
                        <button type="submit" class="btn"><?= $editBal ? 'Save Allocation Changes' : 'Assign Balance' ?></button>
                        <?php if ($editBal): ?>
                            <a href="leave_balances.php?year=<?= (int)$filterYear ?>" class="btn btn--secondary">Cancel</a>
                        <?php endif; ?>
                    </div>
                </form>
            </div>

            <!-- Existing Allocations Table Card -->
            <div class="card">
                <div class="card-head leave-bal-head">
                    <h3>Allocated Balances (<?= (int)$filterYear ?>)</h3>
                    <form method="GET" action="leave_balances.php" class="inline-form leave-year-form">
                        <label for="year" class="field-label leave-year-label">Fiscal Year:</label>
                        <select id="year" name="year" onchange="this.form.submit()" class="field-control field-control--compact">
                            <?php for ($y = date('Y') - 1; $y <= date('Y') + 2; $y++): ?>
                                <option value="<?= $y ?>" <?= $filterYear == $y ? 'selected' : '' ?>><?= $y ?></option>
                            <?php endfor; ?>
                        </select>
                    </form>
                </div>

                <div class="table-responsive mobile-card-table-wrap">
                    <table class="mobile-card-table">
                        <thead>
                            <tr>
                                <th>Employee</th>
                                <th>Category</th>
                                <th>Allocated</th>
                                <th>Carryover</th>
                                <th>Used</th>
                                <th>Remaining</th>
                                <th class="col-actions-right">Actions</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php if (!empty($balances)): ?>
                                <?php foreach ($balances as $b):
                                    $remaining = ($b['total_allocated'] + $b['carryover_hours']) - $b['used_hours'];
                                ?>
                                    <tr>
                                        <td data-label="Employee" class="mobile-card-primary">
                                            <strong><?= htmlspecialchars($b['last_name'] . ', ' . $b['first_name']) ?></strong>
                                        </td>
                                        <td data-label="Category"><?= htmlspecialchars($b['type_name']) ?></td>
                                        <td data-label="Allocated"><?= number_format((float)$b['total_allocated'], 1) ?> hrs</td>
                                        <td data-label="Carryover"><?= number_format((float)$b['carryover_hours'], 1) ?> hrs</td>
                                        <td data-label="Used"><?= number_format((float)$b['used_hours'], 1) ?> hrs</td>
                                        <td data-label="Remaining"><strong><?= number_format((float)$remaining, 1) ?> hrs</strong></td>
                                        <td data-label="Actions" class="col-actions-right">
                                            <div class="action-btn-group">
                                                <a href="leave_balances.php?edit_id=<?= (int)$b['balance_id'] ?>&year=<?= (int)$filterYear ?>" class="btn btn--secondary btn--sm">Edit</a>
                                                <form method="POST" action="leave_balances.php?year=<?= (int)$filterYear ?>" onsubmit="return confirm('Delete this balance record?');" class="inline-form">
                                                    <?= csrfField() ?>
                                                    <input type="hidden" name="action" value="delete">
                                                    <input type="hidden" name="balance_id" value="<?= (int)$b['balance_id'] ?>">
                                                    <button type="submit" class="btn btn--danger btn--sm">Delete</button>
                                                </form>
                                            </div>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            <?php else: ?>
                                <tr>
                                    <td colspan="7" class="empty-state">No leave balances allocated for fiscal year <?= (int)$filterYear ?>.</td>
                                </tr>
                            <?php endif; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        </main>
    </div>
</div>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>
