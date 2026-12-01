	<?php
// public/announcements.php - Company Announcements History & Publisher
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/announcements.php';

requireLogin();

$userId      = (int)($_SESSION['user_id'] ?? 0);
$canManage   = canManageAnnouncements();
$showAll     = $canManage && (($_GET['view'] ?? '') === 'all');
$error       = '';
$success     = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verifyCsrf();
    $action = $_POST['action'] ?? '';

    if ($action === 'create_announcement' && $canManage) {
        $title     = (string)($_POST['title'] ?? '');
        $body      = (string)($_POST['body'] ?? '');
        $severity  = (string)($_POST['severity'] ?? 'info');
        $isPinned  = !empty($_POST['is_pinned']);
        $expiresAt = trim((string)($_POST['expires_at'] ?? ''));

        $createdId = createAnnouncement(
            $pdo,
            $title,
            $body,
            $severity,
            $isPinned,
            $expiresAt !== '' ? $expiresAt : null,
            $userId > 0 ? $userId : null
        );

        if ($createdId !== false) {
            unset($_SESSION['dismissed_announcements'][$createdId]);
            $success = "Announcement #{$createdId} published.";
        } else {
            $error = 'Please enter both a title and message body.';
        }
    } elseif ($action === 'toggle_active' && $canManage) {
        $annId = filter_input(INPUT_POST, 'announcement_id', FILTER_VALIDATE_INT) ?: 0;
        if ($annId > 0) {
            $stmt = $pdo->prepare('UPDATE announcements SET is_active = IF(is_active = 1, 0, 1) WHERE announcement_id = :id');
            $stmt->execute(['id' => $annId]);
            if (function_exists('logAudit')) {
                logAudit($pdo, 'announcement.toggled', 'announcement', $annId, 'Toggled active state for announcement #' . $annId);
            }
            $success = "Updated announcement #{$annId} status.";
        }
    } elseif ($action === 'delete_announcement' && $canManage) {
        $annId = filter_input(INPUT_POST, 'announcement_id', FILTER_VALIDATE_INT) ?: 0;
        if ($annId > 0) {
            $stmt = $pdo->prepare('DELETE FROM announcements WHERE announcement_id = :id');
            $stmt->execute(['id' => $annId]);
            if (function_exists('logAudit')) {
                logAudit($pdo, 'announcement.deleted', 'announcement', $annId, 'Deleted announcement #' . $annId);
            }
            $success = "Deleted announcement #{$annId}.";
        }
    }
}

$historyList = getAnnouncementsHistory($pdo, $showAll, 100);

$pageTitle = 'Announcements History';
require_once __DIR__ . '/../includes/header.php';
?>

<div class="widescreen-container" style="max-width: 1140px; margin: 0 auto; padding: 1.5rem;">
    <div class="directory-header" style="display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 1rem; margin-bottom: 1.25rem;">
        <div>
            <h2>Company Announcements</h2>
            <p class="subtitle">Review current and past announcements posted for staff</p>
        </div>
        <div style="display: flex; gap: 0.5rem; align-items: center; flex-wrap: wrap;">
            <a href="dashboard.php" class="btn-reset" style="text-decoration: none; font-size: 0.85rem;">← Dashboard</a>
            <?php if ($canManage): ?>
                <a href="announcements.php<?= $showAll ? '' : '?view=all' ?>" class="btn-reset" style="text-decoration: none; font-size: 0.85rem;">
                    <?= $showAll ? 'Show Active Only' : 'Include Archived' ?>
                </a>
            <?php endif; ?>
        </div>
    </div>

    <?php if ($error): ?><div class="alert-danger" style="margin-bottom: 1rem;"><?= htmlspecialchars($error) ?></div><?php endif; ?>
    <?php if ($success): ?><div class="alert-success" style="margin-bottom: 1rem;"><?= htmlspecialchars($success) ?></div><?php endif; ?>

    <?php if ($canManage): ?>
        <div class="card" style="margin-bottom: 1.5rem;">
            <h3 style="margin-top: 0; color: #2b6cb0; border-bottom: 2px solid #edf2f7; padding-bottom: 0.5rem;">Post New Announcement</h3>
            <form method="POST" action="announcements.php<?= $showAll ? '?view=all' : '' ?>">
                <?= csrfField() ?>
                <input type="hidden" name="action" value="create_announcement">

                <div style="display: flex; gap: 1rem; flex-wrap: wrap; margin-bottom: 1rem;">
                    <div class="form-group" style="flex: 2; min-width: 240px; margin-bottom: 0;">
                        <label for="title" style="font-weight: 600; font-size: 0.85rem;">Title *</label>
                        <input type="text" id="title" name="title" required maxlength="180" placeholder="e.g. Holiday Schedule & Office Hours" style="width: 100%; padding: 0.5rem; border: 1px solid #cbd5e0; border-radius: 4px;">
                    </div>

                    <div class="form-group" style="flex: 1; min-width: 150px; margin-bottom: 0;">
                        <label for="severity" style="font-weight: 600; font-size: 0.85rem;">Banner Style</label>
                        <select id="severity" name="severity" style="width: 100%; padding: 0.55rem; border: 1px solid #cbd5e0; border-radius: 4px;">
                            <option value="info">Info (Blue)</option>
                            <option value="warning">Warning (Amber)</option>
                            <option value="urgent">Urgent (Red)</option>
                        </select>
                    </div>

                    <div class="form-group" style="flex: 1; min-width: 180px; margin-bottom: 0;">
                        <label for="expires_at" style="font-weight: 600; font-size: 0.85rem;">Expires On (Optional)</label>
                        <input type="datetime-local" id="expires_at" name="expires_at" style="width: 100%; padding: 0.5rem; border: 1px solid #cbd5e0; border-radius: 4px;">
                    </div>
                </div>

                <div class="form-group" style="margin-bottom: 1rem;">
                    <label for="body" style="font-weight: 600; font-size: 0.85rem;">Message *</label>
                    <textarea id="body" name="body" rows="4" required placeholder="Write the announcement details for employees..." style="width: 100%; padding: 0.55rem; border: 1px solid #cbd5e0; border-radius: 4px;"></textarea>
                </div>

                <div style="display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 1rem;">
                    <label style="display: inline-flex; align-items: center; gap: 0.45rem; font-size: 0.88rem; cursor: pointer;">
                        <input type="checkbox" name="is_pinned" value="1">
                        Pin announcement to top
                    </label>
                    <button type="submit" class="btn-submit" style="width: auto; padding: 0.55rem 1.25rem;">Publish Announcement</button>
                </div>
            </form>
        </div>
    <?php endif; ?>

    <div style="display: flex; flex-direction: column; gap: 1rem;">
        <?php if (empty($historyList)): ?>
            <div class="card">
                <p style="color: #718096; margin: 0;">No announcements in history yet.</p>
            </div>
        <?php else: ?>
            <?php foreach ($historyList as $item):
                $isExpired = !empty($item['expires_at']) && strtotime((string)$item['expires_at']) < time();
                $isActive  = ((int)$item['is_active'] === 1) && !$isExpired;
            ?>
                <div class="card" style="margin: 0; <?= !$isActive ? 'opacity: 0.72;' : '' ?>">
                    <div style="display: flex; justify-content: space-between; align-items: flex-start; gap: 1rem; flex-wrap: wrap;">
                        <div>
                            <div style="display: flex; align-items: center; gap: 0.5rem; flex-wrap: wrap;">
                                <h3 style="margin: 0; color: #1a202c; font-size: 1.05rem;">
                                    <?= htmlspecialchars((string)$item['title']) ?>
                                </h3>
                                <?php if (!empty($item['is_pinned'])): ?>
                                    <span class="badge badge-shift" style="font-size: 0.72rem;">Pinned</span>
                                <?php endif; ?>
                                <span class="badge <?= $isActive ? 'badge-active' : 'badge-shift' ?>" style="font-size: 0.72rem;">
                                    <?= $isActive ? 'Active' : ($isExpired ? 'Expired' : 'Archived') ?>
                                </span>
                            </div>
                            <div style="font-size: 0.8rem; color: #718096; margin-top: 0.25rem;">
                                Posted by <strong><?= htmlspecialchars((string)$item['author_name']) ?></strong>
                                on <?= date('M j, Y g:i A', strtotime((string)$item['created_at'])) ?>
                                <?php if (!empty($item['expires_at'])): ?>
                                    • Expires <?= date('M j, Y', strtotime((string)$item['expires_at'])) ?>
                                <?php endif; ?>
                            </div>
                        </div>

                        <?php if ($canManage): ?>
                            <div style="display: flex; gap: 0.35rem;">
                                <form method="POST" action="announcements.php<?= $showAll ? '?view=all' : '' ?>" style="margin: 0;">
                                    <?= csrfField() ?>
                                    <input type="hidden" name="action" value="toggle_active">
                                    <input type="hidden" name="announcement_id" value="<?= (int)$item['announcement_id'] ?>">
                                    <button type="submit" class="btn-reset" style="font-size: 0.78rem; padding: 0.25rem 0.6rem; cursor: pointer;">
                                        <?= ((int)$item['is_active'] === 1) ? 'Archive' : 'Activate' ?>
                                    </button>
                                </form>
                                <form method="POST" action="announcements.php<?= $showAll ? '?view=all' : '' ?>" style="margin: 0;" onsubmit="return confirm('Delete this announcement permanently?');">
                                    <?= csrfField() ?>
                                    <input type="hidden" name="action" value="delete_announcement">
                                    <input type="hidden" name="announcement_id" value="<?= (int)$item['announcement_id'] ?>">
                                    <button type="submit" style="background: none; border: 1px solid #feb2b2; color: #c53030; border-radius: 4px; font-size: 0.78rem; font-weight: 600; padding: 0.25rem 0.6rem; cursor: pointer;">Delete</button>
                                </form>
                            </div>
                        <?php endif; ?>
                    </div>

                    <p style="margin: 0.75rem 0 0; color: #2d3748; font-size: 0.92rem; white-space: pre-line;">
                        <?= htmlspecialchars((string)$item['body']) ?>
                    </p>
                </div>
            <?php endforeach; ?>
        <?php endif; ?>
    </div>
</div>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>
