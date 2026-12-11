<?php
// public/leave_types.php - PTO & Time Off Category Settings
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

$error   = '';
$success = '';

// Handle CRUD Actions
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verifyCsrf();

    $action      = $_POST['action'] ?? '';
    $leaveTypeId = filter_input(INPUT_POST, 'leave_type_id', FILTER_VALIDATE_INT);
    $typeName    = trim($_POST['type_name'] ?? '');
    $isPaid      = isset($_POST['is_paid']) ? 1 : 0;

    if ($action === 'delete' && $leaveTypeId) {
        try {
            $oldStmt = $pdo->prepare('SELECT leave_type_id, type_name, is_paid FROM leave_types WHERE leave_type_id = :id LIMIT 1');
            $oldStmt->execute(['id' => $leaveTypeId]);
            $oldType = $oldStmt->fetch(PDO::FETCH_ASSOC);

            $stmt = $pdo->prepare('DELETE FROM leave_types WHERE leave_type_id = :id');
            $stmt->execute(['id' => $leaveTypeId]);

            if ($oldType && $stmt->rowCount() > 0) {
                logAudit(
                    $pdo,
                    'leave_type.deleted',
                    'leave_type',
                    $leaveTypeId,
                    'Deleted leave category "' . $oldType['type_name'] . '" (#' . $leaveTypeId . ')',
                    $oldType,
                    null
                );
            }

            $success = 'Leave category deleted successfully.';
        } catch (Exception $e) {
            $error = 'Failed to delete leave category (check if active employee balances or requests exist).';
        }
    } elseif ($action === 'update' && $leaveTypeId) {
        if (!empty($typeName)) {
            try {
                $oldStmt = $pdo->prepare('SELECT leave_type_id, type_name, is_paid FROM leave_types WHERE leave_type_id = :id LIMIT 1');
                $oldStmt->execute(['id' => $leaveTypeId]);
                $oldType = $oldStmt->fetch(PDO::FETCH_ASSOC) ?: null;

                $stmt = $pdo->prepare('UPDATE leave_types SET type_name = :name, is_paid = :is_paid WHERE leave_type_id = :id');
                $stmt->execute(['name' => $typeName, 'is_paid' => $isPaid, 'id' => $leaveTypeId]);

                logAudit(
                    $pdo,
                    'leave_type.updated',
                    'leave_type',
                    $leaveTypeId,
                    'Updated leave category "' . $typeName . '" (#' . $leaveTypeId . ')',
                    $oldType,
                    [
                        'leave_type_id' => $leaveTypeId,
                        'type_name'     => $typeName,
                        'is_paid'       => $isPaid,
                    ]
                );

                $success = 'Leave category updated successfully.';
            } catch (Exception $e) {
                $error = 'Failed to update: ' . $e->getMessage();
            }
        } else {
            $error = 'Leave category name cannot be empty.';
        }
    } elseif ($action === 'create') {
        if (!empty($typeName)) {
            try {
                $stmt = $pdo->prepare('INSERT INTO leave_types (type_name, is_paid) VALUES (:name, :is_paid)');
                $stmt->execute(['name' => $typeName, 'is_paid' => $isPaid]);
                $newTypeId = $pdo->lastInsertId();

                logAudit(
                    $pdo,
                    'leave_type.created',
                    'leave_type',
                    $newTypeId,
                    'Created leave category "' . $typeName . '" (#' . $newTypeId . ')',
                    null,
                    [
                        'leave_type_id' => (int)$newTypeId,
                        'type_name'     => $typeName,
                        'is_paid'       => $isPaid,
                    ]
                );

                $success = 'Leave category created successfully.';
            } catch (Exception $e) {
                $error = 'Failed to create category: ' . $e->getMessage();
            }
        } else {
            $error = 'Leave category name cannot be empty.';
        }
    }
}

// Fetch record for inline editing
$editType = null;
$editId   = filter_input(INPUT_GET, 'edit_id', FILTER_VALIDATE_INT);
if ($editId) {
    $editStmt = $pdo->prepare('SELECT * FROM leave_types WHERE leave_type_id = :id LIMIT 1');
    $editStmt->execute(['id' => $editId]);
    $editType = $editStmt->fetch();
}

// Query all leave types with count of active requests/balances
$leaveTypes = $pdo->query('
    SELECT lt.*,
           COUNT(DISTINCT lr.request_id) AS request_count,
           COUNT(DISTINCT lb.balance_id) AS balance_count
    FROM leave_types lt
    LEFT JOIN leave_requests lr ON lt.leave_type_id = lr.leave_type_id
    LEFT JOIN leave_balances lb ON lt.leave_type_id = lb.leave_type_id
    GROUP BY lt.leave_type_id
    ORDER BY lt.type_name ASC
')->fetchAll();

$pageTitle = 'PTO & Time Off Settings';
require_once __DIR__ . '/../includes/header.php';
?>

<div class="settings-page">
    <div class="page-header">
        <div>
            <h2>PTO &amp; Time Off Category Settings</h2>
            <p class="page-subtitle">Configure paid time off, sick leave, bereavement, and unpaid leave policy rules.</p>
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

            <!-- Add / Edit Leave Type Form Card -->
            <div class="card">
                <div class="card-head">
                    <h3><?= $editType ? 'Edit Time Off Category' : 'Add Time Off Category' ?></h3>
                </div>

                <form method="POST" action="leave_types.php" class="settings-form">
                    <?= csrfField() ?>
                    <input type="hidden" name="action" value="<?= $editType ? 'update' : 'create' ?>">
                    <?php if ($editType): ?>
                        <input type="hidden" name="leave_type_id" value="<?= (int)$editType['leave_type_id'] ?>">
                    <?php endif; ?>

                    <div class="leave-type-row">
                        <div class="field-group leave-type-name-field">
                            <label for="type_name" class="field-label">Category Name *</label>
                            <input type="text" id="type_name" name="type_name" required value="<?= htmlspecialchars($editType['type_name'] ?? '') ?>" placeholder="e.g. Paid Time Off (PTO), Sick Leave, Floating Holiday" class="field-control">
                        </div>
                        <div class="field-group leave-type-paid-field">
                            <label class="selection-card selection-card--compact">
                                <input type="checkbox" name="is_paid" value="1" <?= (!isset($editType['is_paid']) || $editType['is_paid']) ? 'checked' : '' ?>>
                                <span class="selection-card-body">
                                    <span class="selection-card-title">Paid Leave</span>
                                    <span class="selection-card-desc">Counts as paid time off</span>
                                </span>
                            </label>
                        </div>
                    </div>

                    <div class="settings-form-actions">
                        <button type="submit" class="btn"><?= $editType ? 'Save Changes' : 'Create Category' ?></button>
                        <?php if ($editType): ?>
                            <a href="leave_types.php" class="btn btn--secondary">Cancel</a>
                        <?php endif; ?>
                    </div>
                </form>
            </div>

            <!-- Existing Leave Categories Card -->
            <div class="card">
                <div class="card-head">
                    <h3>Configured Time Off Categories</h3>
                </div>

                <div class="table-responsive mobile-card-table-wrap">
                    <table class="mobile-card-table">
                        <thead>
                            <tr>
                                <th>ID</th>
                                <th>Category Name</th>
                                <th>Type</th>
                                <th>Active Allocations / Requests</th>
                                <th class="col-actions-right">Actions</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php if (!empty($leaveTypes)): ?>
                                <?php foreach ($leaveTypes as $lt): ?>
                                    <tr>
                                        <td data-label="ID"><?= (int)$lt['leave_type_id'] ?></td>
                                        <td data-label="Category Name" class="mobile-card-primary">
                                            <strong><?= htmlspecialchars($lt['type_name']) ?></strong>
                                        </td>
                                        <td data-label="Type">
                                            <?php if ($lt['is_paid']): ?>
                                                <span class="status-badge status-badge--success">Paid</span>
                                            <?php else: ?>
                                                <span class="status-badge status-badge--neutral">Unpaid</span>
                                            <?php endif; ?>
                                        </td>
                                        <td data-label="Active Allocations / Requests">
                                            <span class="settings-subtext">
                                                <?= (int)$lt['balance_count'] ?> balance entries / <?= (int)$lt['request_count'] ?> requests
                                            </span>
                                        </td>
                                        <td data-label="Actions" class="col-actions-right">
                                            <div class="action-btn-group">
                                                <a href="leave_types.php?edit_id=<?= (int)$lt['leave_type_id'] ?>" class="btn btn--secondary btn--sm">Edit</a>
                                                <form method="POST" action="leave_types.php" onsubmit="return confirm('Are you sure you want to delete this leave category?');" class="inline-form">
                                                    <?= csrfField() ?>
                                                    <input type="hidden" name="action" value="delete">
                                                    <input type="hidden" name="leave_type_id" value="<?= (int)$lt['leave_type_id'] ?>">
                                                    <button type="submit" class="btn btn--danger btn--sm">Delete</button>
                                                </form>
                                            </div>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            <?php else: ?>
                                <tr>
                                    <td colspan="5" class="empty-state">No time off categories configured yet.</td>
                                </tr>
                            <?php endif; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        </main>
    </div>
</div>
