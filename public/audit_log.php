<?php
// public/audit_log.php - Admin Audit Trail & Activity Log Viewer
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../config/db.php';

requireLogin();

if (!hasRole('admin')) {
    http_response_code(403);
    $pageTitle = 'Access Denied';
    require_once __DIR__ . '/../includes/header.php';
    echo '<div class="alert-box alert-box--error"><strong>Access Denied:</strong> Administrator privileges required.</div>';
    require_once __DIR__ . '/../includes/footer.php';
    exit;
}

$pageTitle = 'Audit Trail & Activity Log';

$actorFilter  = trim((string) ($_GET['actor'] ?? ''));
$actionFilter = trim((string) ($_GET['action_type'] ?? ''));
$entityFilter = trim((string) ($_GET['entity_type'] ?? ''));
$dateFrom     = trim((string) ($_GET['date_from'] ?? ''));
$dateTo       = trim((string) ($_GET['date_to'] ?? ''));
$exportCsv    = isset($_GET['export']) && $_GET['export'] === 'csv';

$page    = max(1, (int) ($_GET['page'] ?? 1));
$perPage = 50;

$where  = [];
$params = [];

if ($actorFilter !== '') {
    $where[] = '(a.actor_username LIKE :actor_u OR e.first_name LIKE :actor_fn OR e.last_name LIKE :actor_ln OR CONCAT(e.first_name, " ", e.last_name) LIKE :actor_full)';
    $likeVal = '%' . $actorFilter . '%';
    $params[':actor_u']    = $likeVal;
    $params[':actor_fn']   = $likeVal;
    $params[':actor_ln']   = $likeVal;
    $params[':actor_full'] = $likeVal;
}
if ($actionFilter !== '') {
    $where[] = 'a.action_type = :action_type';
    $params[':action_type'] = $actionFilter;
}
if ($entityFilter !== '') {
    $where[] = 'a.entity_type = :entity_type';
    $params[':entity_type'] = $entityFilter;
}
if ($dateFrom !== '' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateFrom)) {
    $where[] = 'a.created_at >= :date_from';
    $params[':date_from'] = $dateFrom . ' 00:00:00';
}
if ($dateTo !== '' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateTo)) {
    $where[] = 'a.created_at <= :date_to';
    $params[':date_to'] = $dateTo . ' 23:59:59';
}

$whereSql = $where ? ('WHERE ' . implode(' AND ', $where)) : '';

$actionsList  = $pdo->query('SELECT DISTINCT action_type FROM audit_logs ORDER BY action_type ASC')->fetchAll(PDO::FETCH_COLUMN);
$entitiesList = $pdo->query('SELECT DISTINCT entity_type FROM audit_logs ORDER BY entity_type ASC')->fetchAll(PDO::FETCH_COLUMN);

$baseFrom = '
    FROM audit_logs a
    LEFT JOIN employees e ON a.actor_employee_id = e.employee_id
    ' . $whereSql;

if ($exportCsv) {
    $csvStmt = $pdo->prepare('
        SELECT a.audit_id, a.created_at, a.actor_username,
               TRIM(CONCAT(COALESCE(e.first_name, ""), " ", COALESCE(e.last_name, ""))) AS actor_name,
               a.action_type, a.entity_type, a.entity_id, a.description,
               a.ip_address, a.old_values, a.new_values
        ' . $baseFrom . '
        ORDER BY a.audit_id DESC
        LIMIT 5000
    ');
    $csvStmt->execute($params);

    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="audit_log_' . date('Y-m-d') . '.csv"');

    $out = fopen('php://output', 'w');
    fputcsv($out, [
        'Audit ID', 'Timestamp', 'Username', 'Actor Name',
        'Action', 'Entity Type', 'Entity ID', 'Description',
        'IP Address', 'Old Values', 'New Values'
    ]);

    while ($row = $csvStmt->fetch(PDO::FETCH_ASSOC)) {
        fputcsv($out, [
            $row['audit_id'],
            $row['created_at'],
            $row['actor_username'] ?? '',
            $row['actor_name'] ?? '',
            $row['action_type'],
            $row['entity_type'],
            $row['entity_id'] ?? '',
            $row['description'],
            $row['ip_address'] ?? '',
            $row['old_values'] ?? '',
            $row['new_values'] ?? '',
        ]);
    }
    fclose($out);
    exit;
}

$countStmt = $pdo->prepare('SELECT COUNT(*) ' . $baseFrom);
$countStmt->execute($params);
$totalRows  = (int) $countStmt->fetchColumn();
$totalPages = max(1, (int) ceil($totalRows / $perPage));
$page       = min($page, $totalPages);
$offset     = ($page - 1) * $perPage;

$listStmt = $pdo->prepare('
    SELECT a.audit_id, a.created_at, a.user_id, a.actor_employee_id, a.actor_username,
           e.first_name, e.last_name, a.action_type, a.entity_type, a.entity_id,
           a.description, a.old_values, a.new_values, a.ip_address
    ' . $baseFrom . '
    ORDER BY a.audit_id DESC
    LIMIT :limit OFFSET :offset
');
foreach ($params as $key => $val) {
    $listStmt->bindValue($key, $val);
}
$listStmt->bindValue(':limit', $perPage, PDO::PARAM_INT);
$listStmt->bindValue(':offset', $offset, PDO::PARAM_INT);
$listStmt->execute();
$logs = $listStmt->fetchAll(PDO::FETCH_ASSOC);

require_once __DIR__ . '/../includes/header.php';
?>

<div class="audit-page">
    <div class="page-header">
        <div>
            <h2>Audit Trail &amp; Activity Log</h2>
            <p class="page-subtitle">Review system events, record changes, and security activity.</p>
        </div>
        <div class="page-header-actions">
            <span class="record-count-pill">Total matching entries: <?= number_format($totalRows) ?></span>
        </div>
    </div>

    <div class="card audit-filter-card">
        <form method="GET" action="audit_log.php" class="audit-filter-form">
            <div class="field-group">
                <label for="actor" class="field-label">User / Employee</label>
                <input type="text" id="actor" name="actor" value="<?= htmlspecialchars($actorFilter) ?>" placeholder="Username or name" class="field-control">
            </div>

            <div class="field-group">
                <label for="action_type" class="field-label">Action Type</label>
                <select id="action_type" name="action_type" class="field-control">
                    <option value="">All Actions</option>
                    <?php foreach ($actionsList as $act): ?>
                        <option value="<?= htmlspecialchars($act) ?>" <?= $actionFilter === $act ? 'selected' : '' ?>>
                            <?= htmlspecialchars($act) ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>

            <div class="field-group">
                <label for="entity_type" class="field-label">Entity Type</label>
                <select id="entity_type" name="entity_type" class="field-control">
                    <option value="">All Entities</option>
                    <?php foreach ($entitiesList as $ent): ?>
                        <option value="<?= htmlspecialchars($ent) ?>" <?= $entityFilter === $ent ? 'selected' : '' ?>>
                            <?= htmlspecialchars($ent) ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>

            <div class="field-group">
                <label for="date_from" class="field-label">From Date</label>
                <input type="date" id="date_from" name="date_from" value="<?= htmlspecialchars($dateFrom) ?>" class="field-control">
            </div>

            <div class="field-group">
                <label for="date_to" class="field-label">To Date</label>
                <input type="date" id="date_to" name="date_to" value="<?= htmlspecialchars($dateTo) ?>" class="field-control">
            </div>

            <div class="audit-filter-actions">
                <button type="submit" class="btn btn--sm">Filter</button>
                <a href="audit_log.php" class="btn btn--secondary btn--sm">Reset</a>
                <button type="submit" name="export" value="csv" class="btn btn--secondary btn--sm">Export CSV</button>
            </div>
        </form>
    </div>

    <div class="card">
        <div class="table-responsive mobile-card-table-wrap">
            <table class="mobile-card-table audit-table">
                <thead>
                    <tr>
                        <th>Time</th>
                        <th>Actor</th>
                        <th>Action</th>
                        <th>Target</th>
                        <th>Summary</th>
                        <th>IP</th>
                        <th>State Diff</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (!$logs): ?>
                        <tr>
                            <td colspan="7" class="empty-state">No audit entries match the selected filters.</td>
                        </tr>
                    <?php else: ?>
                        <?php foreach ($logs as $row): ?>
                            <?php
                            $fullName   = trim(($row['first_name'] ?? '') . ' ' . ($row['last_name'] ?? ''));
                            $actorLabel = $fullName !== ''
                                ? ($fullName . ($row['actor_username'] ? ' (' . $row['actor_username'] . ')' : ''))
                                : ($row['actor_username'] ?? ('User #' . ($row['user_id'] ?? 'system')));
                            ?>
                            <tr>
                                <td data-label="Time" class="mobile-card-primary">
                                    <strong><?= htmlspecialchars($row['created_at']) ?></strong>
                                </td>
                                <td data-label="Actor"><?= htmlspecialchars($actorLabel) ?></td>
                                <td data-label="Action"><code><?= htmlspecialchars($row['action_type']) ?></code></td>
                                <td data-label="Target">
                                    <?= htmlspecialchars($row['entity_type']) ?>
                                    <?php if ($row['entity_id'] !== null && $row['entity_id'] !== ''): ?>
                                        #<?= htmlspecialchars($row['entity_id']) ?>
                                    <?php endif; ?>
                                </td>
                                <td data-label="Summary"><?= htmlspecialchars($row['description']) ?></td>
                                <td data-label="IP"><?= htmlspecialchars($row['ip_address'] ?? '-') ?></td>
                                <td data-label="State Diff" class="audit-diff-cell">
                                    <?php if ($row['old_values'] !== null || $row['new_values'] !== null): ?>
                                        <details class="audit-diff-details">
                                            <summary class="audit-diff-summary">Inspect JSON</summary>
                                            <?php if ($row['old_values'] !== null): ?>
                                                <div class="audit-diff-block">
                                                    <strong>Before:</strong>
                                                    <pre class="audit-diff-pre"><?= htmlspecialchars((string) json_encode(json_decode($row['old_values'], true), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE)) ?></pre>
                                                </div>
                                            <?php endif; ?>
                                            <?php if ($row['new_values'] !== null): ?>
                                                <div class="audit-diff-block">
                                                    <strong>After:</strong>
                                                    <pre class="audit-diff-pre"><?= htmlspecialchars((string) json_encode(json_decode($row['new_values'], true), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE)) ?></pre>
                                                </div>
                                            <?php endif; ?>
                                        </details>
                                    <?php else: ?>
                                        <span class="log-dash">-</span>
                                    <?php endif; ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>

        <?php if ($totalPages > 1): ?>
            <?php
            $queryBase = $_GET;
            unset($queryBase['page'], $queryBase['export']);
            ?>
            <div class="audit-pagination">
                <?php if ($page > 1): ?>
                    <a href="audit_log.php?<?= htmlspecialchars(http_build_query($queryBase + ['page' => $page - 1])) ?>" class="btn btn--secondary btn--sm">&laquo; Previous</a>
                <?php endif; ?>
                <span class="audit-page-status">Page <strong><?= $page ?></strong> of <strong><?= $totalPages ?></strong></span>
                <?php if ($page < $totalPages): ?>
                    <a href="audit_log.php?<?= htmlspecialchars(http_build_query($queryBase + ['page' => $page + 1])) ?>" class="btn btn--secondary btn--sm">Next &raquo;</a>
                <?php endif; ?>
            </div>
        <?php endif; ?>
    </div>
</div>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>
