<?php
// includes/document_widget.php - Reusable Document Upload & Listing Card
require_once __DIR__ . '/documents.php';

function renderDocumentWidget(
    PDO $pdo,
    string $entityType,
    int $entityId,
    string $redirectTo,
    string $heading = 'Attached Documents'
): void {
    $documents    = getDocumentsForEntity($pdo, $entityType, $entityId, $_SESSION);
    $canManage    = canManageDocumentsForEntity($entityType, $entityId, $_SESSION);
    $categories   = getDocumentCategories();
    $visibilities = getDocumentVisibilities();

    $flashSuccess = $_SESSION['flash_success'] ?? null;
    $flashError   = $_SESSION['flash_error'] ?? null;
    unset($_SESSION['flash_success'], $_SESSION['flash_error']);
    ?>
    <div class="card" id="documents-section">
        <div class="card-head">
            <h3><?= htmlspecialchars($heading) ?> (<?= count($documents) ?>)</h3>
        </div>

        <?php if ($flashSuccess): ?>
            <div class="alert alert--success"><?= htmlspecialchars((string)$flashSuccess) ?></div>
        <?php endif; ?>
        <?php if ($flashError): ?>
            <div class="alert alert--danger"><?= htmlspecialchars((string)$flashError) ?></div>
        <?php endif; ?>

        <?php if ($canManage): ?>
            <form method="POST" action="document_action.php" enctype="multipart/form-data" class="settings-form" style="margin-bottom: 1.25rem;">
                <?= csrfField() ?>
                <input type="hidden" name="action" value="upload_document">
                <input type="hidden" name="entity_type" value="<?= htmlspecialchars($entityType) ?>">
                <input type="hidden" name="entity_id" value="<?= (int)$entityId ?>">
                <input type="hidden" name="redirect_to" value="<?= htmlspecialchars($redirectTo) ?>">

                <div class="add-emp-three-col">
                    <div class="field-group">
                        <label class="field-label">Document Title</label>
                        <input type="text" name="title" placeholder="e.g. Signed Offer Letter" class="field-control" required>
                    </div>

                    <div class="field-group">
                        <label class="field-label">Category</label>
                        <select name="category" class="field-control">
                            <?php foreach ($categories as $key => $label): ?>
                                <option value="<?= htmlspecialchars($key) ?>"><?= htmlspecialchars($label) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>

                    <div class="field-group">
                        <label class="field-label">Visibility</label>
                        <select name="visibility" class="field-control">
                            <?php foreach ($visibilities as $vKey => $vLabel): ?>
                                <option value="<?= htmlspecialchars($vKey) ?>"><?= htmlspecialchars($vLabel) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                </div>

                <div class="edit-emp-two-col">
                    <div class="field-group">
                        <label class="field-label">Select File (Max 10 MB)</label>
                        <input type="file" name="document_file" class="field-control" required>
                    </div>

                    <div class="field-group">
                        <label class="field-label">Expiration Date (Optional)</label>
                        <input type="date" name="expires_at" class="field-control">
                    </div>
                </div>

                <div class="settings-form-actions">
                    <button type="submit" class="btn btn--sm">Upload Document</button>
                </div>
            </form>
        <?php endif; ?>

        <?php if (!empty($documents)): ?>
            <div class="table-responsive mobile-card-table-wrap">
                <table class="mobile-card-table">
                    <thead>
                        <tr>
                            <th>Title</th>
                            <th>Category</th>
                            <th>Visibility</th>
                            <th>Size</th>
                            <th>Uploaded</th>
                            <th>Actions</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($documents as $doc):
                            $docId = (int)$doc['document_id'];
                            $catLabel = $categories[$doc['category']] ?? ucfirst((string)$doc['category']);
                            $visLabel = $visibilities[$doc['visibility']] ?? (string)$doc['visibility'];
                        ?>
                            <tr>
                                <td data-label="Title" class="mobile-card-primary">
                                    <strong><?= htmlspecialchars((string)$doc['title']) ?></strong>
                                    <div class="view-emp-submeta"><?= htmlspecialchars((string)$doc['original_filename']) ?></div>
                                    <?php if (!empty($doc['expires_at'])): ?>
                                        <div class="view-emp-submeta">Expires: <?= htmlspecialchars(date('M j, Y', strtotime((string)$doc['expires_at']))) ?></div>
                                    <?php endif; ?>
                                </td>
                                <td data-label="Category"><?= htmlspecialchars($catLabel) ?></td>
                                <td data-label="Visibility"><?= htmlspecialchars($visLabel) ?></td>
                                <td data-label="Size"><?= htmlspecialchars(formatDocumentFileSize((int)$doc['file_size'])) ?></td>
                                <td data-label="Uploaded">
                                    <?= htmlspecialchars(date('M j, Y', strtotime((string)$doc['created_at']))) ?>
                                    <div class="view-emp-submeta">by <?= htmlspecialchars((string)$doc['uploader_name']) ?></div>
                                </td>
                                <td data-label="Actions">
                                    <div class="action-btn-group">
                                        <a href="download_document.php?id=<?= $docId ?>" target="_blank" rel="noopener" class="btn btn--secondary btn--sm">View</a>
                                        <a href="download_document.php?id=<?= $docId ?>&download=1" class="btn btn--secondary btn--sm">Download</a>
                                        <?php if ($canManage): ?>
                                            <form method="POST" action="document_action.php" class="inline-form" onsubmit="return confirm('Delete this document permanently?');">
                                                <?= csrfField() ?>
                                                <input type="hidden" name="action" value="delete_document">
                                                <input type="hidden" name="document_id" value="<?= $docId ?>">
                                                <input type="hidden" name="redirect_to" value="<?= htmlspecialchars($redirectTo) ?>">
                                                <button type="submit" class="btn btn--danger btn--sm">Delete</button>
                                            </form>
                                        <?php endif; ?>
                                    </div>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php else: ?>
            <p class="empty-state">No documents attached yet.</p>
        <?php endif; ?>
    </div>
    <?php
}
