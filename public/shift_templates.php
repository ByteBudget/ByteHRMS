<?php
// public/shift_templates.php - Shift Templates Management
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

// Handle Form Submissions (Create, Update, Delete Shift Template)
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verifyCsrf();

    $action     = $_POST['action'] ?? 'create';
    $templateId = filter_input(INPUT_POST, 'shift_template_id', FILTER_VALIDATE_INT);

    try {
        if ($action === 'delete' && $templateId) {
            $beforeStmt = $pdo->prepare('SELECT * FROM shift_templates WHERE shift_template_id = :id LIMIT 1');
            $beforeStmt->execute(['id' => $templateId]);
            $beforeRow = $beforeStmt->fetch(PDO::FETCH_ASSOC);

            $delStmt = $pdo->prepare('DELETE FROM shift_templates WHERE shift_template_id = :id');
            $delStmt->execute(['id' => $templateId]);

            if ($delStmt->rowCount() > 0) {
                logAudit(
                    $pdo,
                    'shift_template.deleted',
                    'shift_template',
                    $templateId,
                    'Deleted shift template: ' . ($beforeRow['template_name'] ?? ('#' . $templateId)),
                    $beforeRow ?: ['shift_template_id' => $templateId],
                    null
                );
            }

            $success = 'Shift template deleted successfully.';
        } else {
            $tName       = trim($_POST['template_name'] ?? '');
            $start       = trim($_POST['default_start_time'] ?? '');
            $end         = trim($_POST['default_end_time'] ?? '');
            $unpaidBreak = filter_input(INPUT_POST, 'unpaid_break_minutes', FILTER_VALIDATE_INT);
            if ($unpaidBreak === false || $unpaidBreak === null) {
                $unpaidBreak = 30;
            }

            if (empty($tName) || empty($start) || empty($end)) {
                $error = 'Template name, start time, and end time are required.';
            } elseif ($action === 'update' && $templateId) {
                $beforeStmt = $pdo->prepare('SELECT * FROM shift_templates WHERE shift_template_id = :id LIMIT 1');
                $beforeStmt->execute(['id' => $templateId]);
                $beforeRow = $beforeStmt->fetch(PDO::FETCH_ASSOC);

                $stmt = $pdo->prepare('
                    UPDATE shift_templates
                    SET template_name = :name,
                        default_start_time = :start,
                        default_end_time = :end,
                        unpaid_break_minutes = :break_mins
                    WHERE shift_template_id = :id
                ');
                $stmt->execute([
                    'name'       => $tName,
                    'start'      => $start,
                    'end'        => $end,
                    'break_mins' => $unpaidBreak,
                    'id'         => $templateId
                ]);

                $afterRow = [
                    'shift_template_id'    => $templateId,
                    'template_name'        => $tName,
                    'default_start_time'   => $start,
                    'default_end_time'     => $end,
                    'unpaid_break_minutes' => $unpaidBreak,
                ];

                logAudit(
                    $pdo,
                    'shift_template.updated',
                    'shift_template',
                    $templateId,
                    'Updated shift template: ' . $tName,
                    $beforeRow ?: null,
                    $afterRow
                );

                $success = 'Shift template updated successfully.';
            } else {
                $stmt = $pdo->prepare('
                    INSERT INTO shift_templates (template_name, default_start_time, default_end_time, unpaid_break_minutes)
                    VALUES (:name, :start, :end, :break_mins)
                ');
                $stmt->execute([
                    'name'       => $tName,
                    'start'      => $start,
                    'end'        => $end,
                    'break_mins' => $unpaidBreak
                ]);
                $newId = (int)$pdo->lastInsertId();

                logAudit(
                    $pdo,
                    'shift_template.created',
                    'shift_template',
                    $newId,
                    'Created shift template: ' . $tName,
                    null,
                    [
                        'shift_template_id'    => $newId,
                        'template_name'        => $tName,
                        'default_start_time'   => $start,
                        'default_end_time'     => $end,
                        'unpaid_break_minutes' => $unpaidBreak,
                    ]
                );

                $success = 'Shift template added successfully.';
            }
        }
    } catch (PDOException $e) {
        $error = 'Database error: ' . $e->getMessage();
    }
}

// Fetch single template if editing
$editTemplate = null;
$editId = filter_input(INPUT_GET, 'edit_id', FILTER_VALIDATE_INT);
if ($editId) {
    $editStmt = $pdo->prepare('SELECT * FROM shift_templates WHERE shift_template_id = :id LIMIT 1');
    $editStmt->execute(['id' => $editId]);
    $editTemplate = $editStmt->fetch();
}

// Fetch all existing shift templates
$templates = $pdo->query('SELECT * FROM shift_templates ORDER BY template_name ASC')->fetchAll();

$pageTitle = 'Shift Templates Management';
require_once __DIR__ . '/../includes/header.php';
?>

<div class="settings-page">
    <div class="page-header">
        <div>
            <h2>Shift Templates Management</h2>
            <p class="page-subtitle">Define standard work shift schedules and unpaid break durations for employee assignment.</p>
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

            <!-- Add / Edit Shift Template Form Card -->
            <div class="card">
                <div class="card-head">
                    <h3><?= $editTemplate ? 'Edit Shift Template' : 'Create Shift Template' ?></h3>
                </div>

                <form method="POST" action="shift_templates.php" class="settings-form">
                    <?= csrfField() ?>
                    <input type="hidden" name="action" value="<?= $editTemplate ? 'update' : 'create' ?>">
                    <?php if ($editTemplate): ?>
                        <input type="hidden" name="shift_template_id" value="<?= (int)$editTemplate['shift_template_id'] ?>">
                    <?php endif; ?>

                    <div class="settings-four-col">
                        <div class="field-group">
                            <label for="template_name" class="field-label">Template Name *</label>
                            <input type="text" id="template_name" name="template_name" required placeholder="e.g. Morning Shift" value="<?= htmlspecialchars($editTemplate['template_name'] ?? '') ?>" class="field-control">
                        </div>
                        <div class="field-group">
                            <label for="default_start_time" class="field-label">Start Time *</label>
                            <input type="time" id="default_start_time" name="default_start_time" required value="<?= htmlspecialchars($editTemplate['default_start_time'] ?? '08:00') ?>" class="field-control">
                        </div>
                        <div class="field-group">
                            <label for="default_end_time" class="field-label">End Time *</label>
                            <input type="time" id="default_end_time" name="default_end_time" required value="<?= htmlspecialchars($editTemplate['default_end_time'] ?? '16:30') ?>" class="field-control">
                        </div>
                        <div class="field-group">
                            <label for="unpaid_break_minutes" class="field-label">Unpaid Break (Mins)</label>
                            <input type="number" id="unpaid_break_minutes" name="unpaid_break_minutes" min="0" step="5" value="<?= htmlspecialchars((string)($editTemplate['unpaid_break_minutes'] ?? '30')) ?>" class="field-control">
                        </div>
                    </div>

                    <div class="settings-form-actions">
                        <button type="submit" class="btn">
                            <?= $editTemplate ? 'Update Template' : 'Save Template' ?>
                        </button>
                        <?php if ($editTemplate): ?>
                            <a href="shift_templates.php" class="btn btn--secondary">Cancel</a>
                        <?php endif; ?>
                    </div>
                </form>
            </div>

            <!-- Existing Shift Templates List Card -->
            <div class="card">
                <div class="card-head">
                    <h3>Active Shift Templates</h3>
                </div>

                <div class="table-responsive mobile-card-table-wrap">
                    <table class="mobile-card-table">
                        <thead>
                            <tr>
                                <th>ID</th>
                                <th>Template Name</th>
                                <th>Start Time</th>
                                <th>End Time</th>
                                <th>Unpaid Break</th>
                                <th class="col-actions-right">Actions</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php if (!empty($templates)): ?>
                                <?php foreach ($templates as $st): ?>
                                    <tr>
                                        <td data-label="ID"><?= (int)$st['shift_template_id'] ?></td>
                                        <td data-label="Template Name" class="mobile-card-primary">
                                            <strong><?= htmlspecialchars($st['template_name']) ?></strong>
                                        </td>
                                        <td data-label="Start Time"><?= date('g:i A', strtotime($st['default_start_time'])) ?></td>
                                        <td data-label="End Time"><?= date('g:i A', strtotime($st['default_end_time'])) ?></td>
                                        <td data-label="Unpaid Break"><?= (int)$st['unpaid_break_minutes'] ?> mins</td>
                                        <td data-label="Actions" class="col-actions-right">
                                            <div class="action-btn-group">
                                                <a href="shift_templates.php?edit_id=<?= (int)$st['shift_template_id'] ?>" class="btn btn--secondary btn--sm">Edit</a>
                                                <form method="POST" action="shift_templates.php" onsubmit="return confirm('Are you sure you want to delete this shift template?');" class="inline-form">
                                                    <?= csrfField() ?>
                                                    <input type="hidden" name="action" value="delete">
                                                    <input type="hidden" name="shift_template_id" value="<?= (int)$st['shift_template_id'] ?>">
                                                    <button type="submit" class="btn btn--danger btn--sm">Delete</button>
                                                </form>
                                            </div>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            <?php else: ?>
                                <tr>
                                    <td colspan="6" class="empty-state">No shift templates configured yet.</td>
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
