<?php
// public/departments.php - Organizational Department Hierarchy & Settings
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

// Handle Form Submissions (Create / Update / Delete)
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verifyCsrf();

    $action   = $_POST['action'] ?? '';
    $deptId   = filter_input(INPUT_POST, 'department_id', FILTER_VALIDATE_INT);
    $deptName = trim($_POST['department_name'] ?? '');
    $parentId = !empty($_POST['parent_department_id']) ? (int)$_POST['parent_department_id'] : null;

    if ($action === 'delete' && $deptId) {
        try {
            $oldStmt = $pdo->prepare('SELECT department_id, department_name, parent_department_id FROM departments WHERE department_id = :id LIMIT 1');
            $oldStmt->execute(['id' => $deptId]);
            $oldDept = $oldStmt->fetch(PDO::FETCH_ASSOC);

            $stmt = $pdo->prepare('DELETE FROM departments WHERE department_id = :id');
            $stmt->execute(['id' => $deptId]);

            if ($oldDept && $stmt->rowCount() > 0) {
                logAudit(
                    $pdo,
                    'department.deleted',
                    'department',
                    $deptId,
                    'Deleted department "' . $oldDept['department_name'] . '" (#' . $deptId . ')',
                    $oldDept,
                    null
                );
            }

            $success = 'Department deleted successfully.';
        } catch (Exception $e) {
            $error = 'Failed to delete department: ' . $e->getMessage();
        }
    } elseif ($action === 'update' && $deptId) {
        if (!empty($deptName)) {
            $oldStmt = $pdo->prepare('SELECT department_id, department_name, parent_department_id FROM departments WHERE department_id = :id LIMIT 1');
            $oldStmt->execute(['id' => $deptId]);
            $oldDept = $oldStmt->fetch(PDO::FETCH_ASSOC) ?: null;

            $stmt = $pdo->prepare('UPDATE departments SET department_name = :name, parent_department_id = :parent WHERE department_id = :id');
            $stmt->execute(['name' => $deptName, 'parent' => $parentId, 'id' => $deptId]);

            logAudit(
                $pdo,
                'department.updated',
                'department',
                $deptId,
                'Updated department "' . $deptName . '" (#' . $deptId . ')',
                $oldDept,
                [
                    'department_id'        => $deptId,
                    'department_name'      => $deptName,
                    'parent_department_id' => $parentId,
                ]
            );

            $success = 'Department updated successfully.';
        } else {
            $error = 'Department name cannot be empty.';
        }
    } elseif ($action === 'create') {
        if (!empty($deptName)) {
            $stmt = $pdo->prepare('INSERT INTO departments (department_name, parent_department_id) VALUES (:name, :parent)');
            $stmt->execute(['name' => $deptName, 'parent' => $parentId]);
            $newDeptId = $pdo->lastInsertId();

            logAudit(
                $pdo,
                'department.created',
                'department',
                $newDeptId,
                'Created department "' . $deptName . '" (#' . $newDeptId . ')',
                null,
                [
                    'department_id'        => (int)$newDeptId,
                    'department_name'      => $deptName,
                    'parent_department_id' => $parentId,
                ]
            );

            $success = 'Department created successfully.';
        } else {
            $error = 'Department name cannot be empty.';
        }
    }
}

// Fetch edit target if requested
$editDept = null;
$editId = filter_input(INPUT_GET, 'edit_id', FILTER_VALIDATE_INT);
if ($editId) {
    $editStmt = $pdo->prepare('SELECT * FROM departments WHERE department_id = :id LIMIT 1');
    $editStmt->execute(['id' => $editId]);
    $editDept = $editStmt->fetch();
}

$departments = $pdo->query('
    SELECT d.*, p.department_name AS parent_name
    FROM departments d
    LEFT JOIN departments p ON d.parent_department_id = p.department_id
    ORDER BY d.department_name ASC
')->fetchAll();

$pageTitle = 'Departments Management';
require_once __DIR__ . '/../includes/header.php';
?>

<div class="settings-page">
    <div class="page-header">
        <div>
            <h2>Departments Management</h2>
            <p class="page-subtitle">Structure and manage organizational departments and reporting hierarchies.</p>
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

            <div class="card">
                <div class="card-head">
                    <h3><?= $editDept ? 'Edit Department' : 'Add Department' ?></h3>
                </div>

                <form method="POST" action="departments.php" class="settings-form">
                    <?= csrfField() ?>
                    <input type="hidden" name="action" value="<?= $editDept ? 'update' : 'create' ?>">
                    <?php if ($editDept): ?>
                        <input type="hidden" name="department_id" value="<?= (int)$editDept['department_id'] ?>">
                    <?php endif; ?>

                    <div class="settings-two-col">
                        <div class="field-group">
                            <label for="department_name" class="field-label">Department Name *</label>
                            <input type="text" id="department_name" name="department_name" required value="<?= htmlspecialchars($editDept['department_name'] ?? '') ?>" placeholder="e.g. Engineering" class="field-control">
                        </div>
                        <div class="field-group">
                            <label for="parent_department_id" class="field-label">Parent Department (Optional)</label>
                            <select id="parent_department_id" name="parent_department_id" class="field-control">
                                <option value="">-- None (Top Level) --</option>
                                <?php foreach ($departments as $d): ?>
                                    <?php if ($editDept && $d['department_id'] == $editDept['department_id']) continue; ?>
                                    <option value="<?= (int)$d['department_id'] ?>" <?= ($editDept && $editDept['parent_department_id'] == $d['department_id']) ? 'selected' : '' ?>>
                                        <?= htmlspecialchars($d['department_name']) ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                    </div>

                    <div class="settings-form-actions">
                        <button type="submit" class="btn"><?= $editDept ? 'Save Changes' : 'Create Department' ?></button>
                        <?php if ($editDept): ?>
                            <a href="departments.php" class="btn btn--secondary">Cancel</a>
                        <?php endif; ?>
                    </div>
                </form>
            </div>

            <div class="card">
                <div class="card-head">
                    <h3>Department Directory</h3>
                </div>

                <div class="table-responsive mobile-card-table-wrap">
                    <table class="mobile-card-table">
                        <thead>
                            <tr>
                                <th>ID</th>
                                <th>Department Name</th>
                                <th>Parent Department</th>
                                <th class="col-actions-right">Actions</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php if (!empty($departments)): ?>
                                <?php foreach ($departments as $dept): ?>
                                    <tr>
                                        <td data-label="ID"><?= (int)$dept['department_id'] ?></td>
                                        <td data-label="Department Name" class="mobile-card-primary">
                                            <strong><?= htmlspecialchars($dept['department_name']) ?></strong>
                                        </td>
                                        <td data-label="Parent Department"><?= htmlspecialchars($dept['parent_name'] ?? '—') ?></td>
                                        <td data-label="Actions" class="col-actions-right">
                                            <div class="action-btn-group">
                                                <a href="departments.php?edit_id=<?= (int)$dept['department_id'] ?>" class="btn btn--secondary btn--sm">Edit</a>
                                                <form method="POST" action="departments.php" onsubmit="return confirm('Are you sure you want to delete this department?');" class="inline-form">
                                                    <?= csrfField() ?>
                                                    <input type="hidden" name="action" value="delete">
                                                    <input type="hidden" name="department_id" value="<?= (int)$dept['department_id'] ?>">
                                                    <button type="submit" class="btn btn--danger btn--sm">Delete</button>
                                                </form>
                                            </div>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            <?php else: ?>
                                <tr>
                                    <td colspan="4" class="empty-state">No departments configured yet.</td>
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
