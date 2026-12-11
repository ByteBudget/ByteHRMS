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

<div class="announcements-page">
    <div class="page-header">
        <div>
            <h2>Company Announcements</h2>
            <p class="page-subtitle">Review current and past announcements posted for staff</p>
        </div>
        <div class="page-header-actions">
            <a href="dashboard.php" class="btn btn--secondary btn--sm">&larr; Dashboard</a>
            <?php if ($canManage): ?>
                <a href="announcements.php<?= $showAll ? '' : '?view=all' ?>" class="btn btn--secondary btn--sm">
                    <?= $showAll ? 'Show Active Only' : 'Include Archived' ?>
                </a>
            <?php endif; ?>
        </div>
    </div>

    <?php if ($error): ?>
        <div class="alert-box alert-box--error"><?= htmlspecialchars($error) ?></div>
    <?php endif; ?>
    <?php if ($success): ?>
        <div class="alert-box alert-box--success"><?= htmlspecialchars($success) ?></div>
    <?php endif; ?>

    <?php if ($canManage): ?>
        <div class="card">
            <div class="card-head">
                <h3>Post New Announcement</h3>
            </div>
            <form method="POST" action="announcements.php<?= $showAll ? '?view=all' : '' ?>" class="announcement-form">
                <?= csrfField() ?>
                <input type="hidden" name="action" value="create_announcement">

                <div class="announcement-meta-grid">
                    <div class="field-group announcement-title-field">
                        <label for="title" class="field-label">Title *</label>
                        <input type="text" id="title" name="title" required maxlength="180" placeholder="e.g. Holiday Schedule &amp; Office Hours" class="field-control">
                    </div>

                    <div class="field-group">
                        <label for="severity" class="field-label">Banner Style</label>
                        <select id="severity" name="severity" class="field-control">
                            <option value="info">Info</option>
                            <option value="warning">Warning</option>
                            <option value="urgent">Urgent</option>
                        </select>
                    </div>

                    <div class="field-group">
                        <label for="expires_at" class="field-label">Expires On (Optional)</label>
                        <input type="datetime-local" id="expires_at" name="expires_at" class="field-control">
                    </div>
                </div>

                <div class="field-group">
                    <label for="body" class="field-label">Message *</label>
                    <textarea id="body" name="body" rows="4" required placeholder="Write the announcement details for employees..." class="field-control field-textarea"></textarea>
                </div>

                <div class="announcement-submit-bar">
                    <label class="pin-checkbox-label">
                        <input type="checkbox" name="is_pinned" value="1">
                        <span>Pin announcement to top</span>
                    </label>
                    <button type="submit" class="btn">Publish Announcement</button>
                </div>
            </form>
        </div>
    <?php endif; ?>

    <div class="announcements-feed">
        <?php if (empty($historyList)): ?>
            <div class="card">
                <p class="empty-state">No announcements in history yet.</p>
            </div>
        <?php else: ?>
            <?php foreach ($historyList as $item):
                $isExpired = !empty($item['expires_at']) && strtotime((string)$item['expires_at']) < time();
                $isActive  = ((int)$item['is_active'] === 1) && !$isExpired;
                $sev       = (string)($item['severity'] ?? 'info');
                $sevTone   = in_array($sev, ['info', 'warning', 'urgent'], true) ? "announcement-item--{$sev}" : 'announcement-item--info';
                $badgeTone = $isActive ? 'status-badge--info' : ($isExpired ? 'status-badge--warn' : 'status-badge--urgent');
            ?>
                <article class="card announcement-item <?= $sevTone ?> <?= !$isActive ? 'is-inactive' : '' ?>">
                    <div class="announcement-item-head">
                        <div class="announcement-item-meta-wrap">
                            <div class="announcement-item-tags">
                                <h3 class="announcement-item-title"><?= htmlspecialchars((string)$item['title']) ?></h3>
                                <?php if (!empty($item['is_pinned'])): ?>
                                    <span class="pill-shift">Pinned</span>
                                <?php endif; ?>
                                <span class="status-badge <?= $badgeTone ?>">
                                    <?= $isActive ? 'Active' : ($isExpired ? 'Expired' : 'Archived') ?>
                                </span>
                            </div>
                            <div class="announcement-item-byline">
                                Posted by <strong><?= htmlspecialchars((string)$item['author_name']) ?></strong>
                                &bull; <?= date('M j, Y g:i A', strtotime((string)$item['created_at'])) ?>
                                <?php if (!empty($item['expires_at'])): ?>
                                    &bull; Expires <?= date('M j, Y', strtotime((string)$item['expires_at'])) ?>
                                <?php endif; ?>
                            </div>
                        </div>

                        <?php if ($canManage): ?>
                            <div class="action-btn-group">
                                <form method="POST" action="announcements.php<?= $showAll ? '?view=all' : '' ?>" class="inline-form">
                                    <?= csrfField() ?>
                                    <input type="hidden" name="action" value="toggle_active">
                                    <input type="hidden" name="announcement_id" value="<?= (int)$item['announcement_id'] ?>">
                                    <button type="submit" class="btn btn--secondary btn--sm">
                                        <?= ((int)$item['is_active'] === 1) ? 'Archive' : 'Activate' ?>
                                    </button>
                                </form>
                                <form method="POST" action="announcements.php<?= $showAll ? '?view=all' : '' ?>" class="inline-form" onsubmit="return confirm('Delete this announcement permanently?');">
                                    <?= csrfField() ?>
                                    <input type="hidden" name="action" value="delete_announcement">
                                    <input type="hidden" name="announcement_id" value="<?= (int)$item['announcement_id'] ?>">
                                    <button type="submit" class="btn btn--danger btn--sm">Delete</button>
                                </form>
                            </div>
                        <?php endif; ?>
                    </div>

                    <p class="announcement-item-body"><?= htmlspecialchars((string)$item['body']) ?></p>
                </article>
            <?php endforeach; ?>
        <?php endif; ?>
    </div>
</div>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>
