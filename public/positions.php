<?php
// public/positions.php - Job Positions Management & Salary Ranges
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

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verifyCsrf();

    $action = $_POST['action'] ?? '';
    $posId  = filter_input(INPUT_POST, 'position_id', FILTER_VALIDATE_INT);
    $title  = trim($_POST['job_title'] ?? '');
    $minSal = (float)($_POST['min_salary'] ?? 0);
    $maxSal = (float)($_POST['max_salary'] ?? 0);

    if ($action === 'delete' && $posId) {
        try {
            $beforeStmt = $pdo->prepare('SELECT * FROM job_positions WHERE position_id = :id LIMIT 1');
            $beforeStmt->execute(['id' => $posId]);
            $beforeRow = $beforeStmt->fetch(PDO::FETCH_ASSOC);

            $stmt = $pdo->prepare('DELETE FROM job_positions WHERE position_id = :id');
            $stmt->execute(['id' => $posId]);

            if ($stmt->rowCount() > 0) {
                logAudit(
                    $pdo,
                    'position.deleted',
                    'position',
                    $posId,
                    'Deleted job position: ' . ($beforeRow['job_title'] ?? ('#' . $posId)),
                    $beforeRow ?: ['position_id' => $posId],
                    null
                );
            }

            $success = 'Job position deleted successfully.';
        } catch (Exception $e) {
            $error = 'Failed to delete position: ' . $e->getMessage();
        }
    } elseif ($maxSal < $minSal) {
        $error = 'Maximum salary cannot be less than minimum salary.';
    } elseif (!empty($title)) {
        if ($action === 'create') {
            $stmt = $pdo->prepare('INSERT INTO job_positions (job_title, min_salary, max_salary) VALUES (:title, :min, :max)');
            $stmt->execute(['title' => $title, 'min' => $minSal, 'max' => $maxSal]);
            $newPosId = (int)$pdo->lastInsertId();

            logAudit(
                $pdo,
                'position.created',
                'position',
                $newPosId,
                'Created job position: ' . $title,
                null,
                [
                    'position_id' => $newPosId,
                    'job_title'   => $title,
                    'min_salary'  => $minSal,
                    'max_salary'  => $maxSal,
                ]
            );

            $success = 'Job position created successfully.';
        } elseif ($action === 'update' && $posId) {
            $beforeStmt = $pdo->prepare('SELECT * FROM job_positions WHERE position_id = :id LIMIT 1');
            $beforeStmt->execute(['id' => $posId]);
            $beforeRow = $beforeStmt->fetch(PDO::FETCH_ASSOC);

            $stmt = $pdo->prepare('UPDATE job_positions SET job_title = :title, min_salary = :min, max_salary = :max WHERE position_id = :id');
            $stmt->execute(['title' => $title, 'min' => $minSal, 'max' => $maxSal, 'id' => $posId]);

            logAudit(
                $pdo,
                'position.updated',
                'position',
                $posId,
                'Updated job position: ' . $title,
                $beforeRow ?: null,
                [
                    'position_id' => $posId,
                    'job_title'   => $title,
                    'min_salary'  => $minSal,
                    'max_salary'  => $maxSal,
                ]
            );

            $success = 'Job position updated successfully.';
        }
    } else {
        $error = 'Job title cannot be empty.';
    }
}

$editPos = null;
$editId = filter_input(INPUT_GET, 'edit_id', FILTER_VALIDATE_INT);
if ($editId) {
    $editStmt = $pdo->prepare('SELECT * FROM job_positions WHERE position_id = :id LIMIT 1');
    $editStmt->execute(['id' => $editId]);
    $editPos = $editStmt->fetch();
}

$positions = $pdo->query('SELECT * FROM job_positions ORDER BY job_title ASC')->fetchAll();

$pageTitle = 'Job Positions Management';
require_once __DIR__ . '/../includes/header.php';
?>

<div class="settings-page">
    <div class="page-header">
        <div>
            <h2>Job Positions Management</h2>
            <p class="page-subtitle">Configure job titles and salary brackets across the organization.</p>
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
                    <h3><?= $editPos ? 'Edit Job Position' : 'Add New Job Position' ?></h3>
                </div>

                <form method="POST" action="positions.php" class="settings-form">
                    <?= csrfField() ?>
                    <input type="hidden" name="action" value="<?= $editPos ? 'update' : 'create' ?>">
                    <?php if ($editPos): ?>
                        <input type="hidden" name="position_id" value="<?= (int)$editPos['position_id'] ?>">
                    <?php endif; ?>

                    <div class="settings-three-col">
                        <div class="field-group">
                            <label for="job_title" class="field-label">Job Title *</label>
                            <input type="text" id="job_title" name="job_title" required value="<?= htmlspecialchars($editPos['job_title'] ?? '') ?>" placeholder="e.g. Senior Software Engineer" class="field-control">
                        </div>
                        <div class="field-group">
                            <label for="min_salary" class="field-label">Minimum Salary ($)</label>
                            <input type="number" step="0.01" id="min_salary" name="min_salary" value="<?= htmlspecialchars((string)($editPos['min_salary'] ?? '0.00')) ?>" class="field-control">
                        </div>
                        <div class="field-group">
                            <label for="max_salary" class="field-label">Maximum Salary ($)</label>
                            <input type="number" step="0.01" id="max_salary" name="max_salary" value="<?= htmlspecialchars((string)($editPos['max_salary'] ?? '0.00')) ?>" class="field-control">
                        </div>
                    </div>

                    <div class="settings-form-actions">
                        <button type="submit" class="btn"><?= $editPos ? 'Save Changes' : 'Save Position' ?></button>
                        <?php if ($editPos): ?>
                            <a href="positions.php" class="btn btn--secondary">Cancel</a>
                        <?php endif; ?>
                    </div>
                </form>
            </div>

            <div class="card">
                <div class="card-head">
                    <h3>Existing Job Positions</h3>
                </div>

                <div class="table-responsive mobile-card-table-wrap">
                    <table class="mobile-card-table">
                        <thead>
                            <tr>
                                <th>ID</th>
                                <th>Title</th>
                                <th>Min Salary</th>
                                <th>Max Salary</th>
                                <th class="col-actions-right">Actions</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php if (!empty($positions)): ?>
                                <?php foreach ($positions as $pos): ?>
                                    <tr>
                                        <td data-label="ID"><?= (int)$pos['position_id'] ?></td>
                                        <td data-label="Title" class="mobile-card-primary">
                                            <strong><?= htmlspecialchars($pos['job_title']) ?></strong>
                                        </td>
                                        <td data-label="Min Salary">$<?= number_format((float)$pos['min_salary'], 2) ?></td>
                                        <td data-label="Max Salary">$<?= number_format((float)$pos['max_salary'], 2) ?></td>
                                        <td data-label="Actions" class="col-actions-right">
                                            <div class="action-btn-group">
                                                <a href="positions.php?edit_id=<?= (int)$pos['position_id'] ?>" class="btn btn--secondary btn--sm">Edit</a>
                                                <form method="POST" action="positions.php" onsubmit="return confirm('Are you sure you want to delete this position?');" class="inline-form">
                                                    <?= csrfField() ?>
                                                    <input type="hidden" name="action" value="delete">
                                                    <input type="hidden" name="position_id" value="<?= (int)$pos['position_id'] ?>">
                                                    <button type="submit" class="btn btn--danger btn--sm">Delete</button>
                                                </form>
                                            </div>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            <?php else: ?>
                                <tr>
                                    <td colspan="5" class="empty-state">No job positions configured yet.</td>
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
