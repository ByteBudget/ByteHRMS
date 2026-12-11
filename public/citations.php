<?php
// public/citations.php - Disciplinary Actions & Employee Write-Ups
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/citations.php';
require_once __DIR__ . '/../config/citation_settings.php';

requireLogin();

if (!canViewCitations($_SESSION)) {
    http_response_code(403);
    exit('Access denied.');
}

$canManage = canManageCitations($_SESSION);
$error     = '';
$success   = '';

$citationTypes    = getCitationTypes();
$citationSettings = getCitationSettings();

/**
 * Neutralize spreadsheet formula prefixes (=, +, -, @) on exported CSV cells.
 */
function sanitizeCitationCsvCell(string $value): string
{
    $trimmedStart = ltrim($value, " \t\r\n");
    if ($trimmedStart !== '' && in_array($trimmedStart[0], ['=', '+', '-', '@'], true)) {
        return "'" . $value;
    }
    return $value;
}

// Filters (shared by table view and CSV export)
$filters = [
    'employee_id'   => filter_input(INPUT_GET, 'employee_id', FILTER_VALIDATE_INT) ?: 0,
    'citation_type' => trim((string)($_GET['citation_type'] ?? '')),
    'date_from'     => trim((string)($_GET['date_from'] ?? '')),
    'date_to'       => trim((string)($_GET['date_to'] ?? '')),
];

// Handle CSV Export before any HTML output
if (($_GET['export'] ?? '') === 'csv') {
    $exportRows = getFilteredCitations($pdo, $filters, $_SESSION);

    if (function_exists('logAudit')) {
        try {
            logAudit(
                $pdo,
                'citation.exported',
                'citations',
                null,
                'Exported ' . count($exportRows) . ' disciplinary citation record(s) to CSV',
                null,
                [
                    'format'        => 'csv',
                    'row_count'     => count($exportRows),
                    'employee_id'   => $filters['employee_id'] ?: null,
                    'citation_type' => $filters['citation_type'] !== '' ? $filters['citation_type'] : null,
                    'date_from'     => $filters['date_from'] !== '' ? $filters['date_from'] : null,
                    'date_to'       => $filters['date_to'] !== '' ? $filters['date_to'] : null,
                ]
            );
        } catch (Throwable $auditEx) {
            error_log('Audit log failed in citations CSV export: ' . $auditEx->getMessage());
        }
    }

    $filename = 'citations_' . date('Y-m-d') . '.csv';
    header('Content-Type: text/csv; charset=UTF-8');
    header('Content-Disposition: attachment; filename="' . $filename . '"');
    header('X-Content-Type-Options: nosniff');

    $out = fopen('php://output', 'w');
    fwrite($out, "\xEF\xBB\xBF");

    $headers = [
        'Citation ID',
        'Incident Date',
        'Employee ID',
        'Employee Name',
        'Department',
        'Action Type',
        'Description',
        'Action Plan',
        'Issued By',
        'Recorded At',
    ];
    if ($canManage) {
        $headers[] = 'Warning Flag';
    }
    fputcsv($out, $headers);

    $exportFlagCache = [];
    foreach ($exportRows as $row) {
        $typeKey    = (string)($row['citation_type'] ?? '');
        $typeLabel  = $citationTypes[$typeKey] ?? ucwords(str_replace('_', ' ', $typeKey));
        $empId      = (int)($row['employee_id'] ?? 0);
        $empFull    = trim((string)($row['emp_first_name'] ?? '') . ' ' . (string)($row['emp_last_name'] ?? ''));
        $deptName   = !empty($row['department_name']) ? (string)$row['department_name'] : 'Unassigned';
        $issuerFull = trim((string)($row['issuer_first_name'] ?? '') . ' ' . (string)($row['issuer_last_name'] ?? ''));

        $csvRow = [
            (int)($row['citation_id'] ?? 0),
            (string)($row['incident_date'] ?? ''),
            $empId,
            sanitizeCitationCsvCell($empFull),
            sanitizeCitationCsvCell($deptName),
            sanitizeCitationCsvCell($typeLabel),
            sanitizeCitationCsvCell((string)($row['description'] ?? '')),
            sanitizeCitationCsvCell((string)($row['action_plan'] ?? '')),
            sanitizeCitationCsvCell($issuerFull),
            (string)($row['created_at'] ?? ''),
        ];

        if ($canManage && function_exists('evaluateEmployeeWarningFlag')) {
            if (!isset($exportFlagCache[$empId])) {
                $exportFlagCache[$empId] = evaluateEmployeeWarningFlag($pdo, $empId);
            }
            $wf = $exportFlagCache[$empId];
            $csvRow[] = !empty($wf['flagged'])
                ? 'FLAGGED (' . ($wf['summary'] ?? '') . ')'
                : 'None';
        }

        fputcsv($out, $csvRow);
    }

    fclose($out);
    exit;
}

// Handle POST actions (Create Write-Up or Delete Citation)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $canManage) {
    verifyCsrf();

    $action = (string)($_POST['action'] ?? '');

    if ($action === 'create_citation') {
        try {
            $issuerEmpId = resolveIssuerEmployeeId($pdo, $_SESSION);
            if ($issuerEmpId === null) {
                throw new RuntimeException('Your user account is not linked to an active employee profile to record as issuer.');
            }

            $targetEmpId = (int)($_POST['employee_id'] ?? 0);
            $actionPlan  = trim((string)($_POST['action_plan'] ?? ''));

            $priorFlag = $targetEmpId > 0 ? evaluateEmployeeWarningFlag($pdo, $targetEmpId) : ['flagged' => false];
            if (!empty($citationSettings['require_action_plan_on_flag']) && !empty($priorFlag['flagged']) && $actionPlan === '') {
                throw new RuntimeException(
                    'This employee already has an active warning flag (' . $priorFlag['summary'] . '). A Corrective Action Plan is required.'
                );
            }

            $newId = createCitation($pdo, [
                'employee_id'   => $targetEmpId,
                'issued_by'     => $issuerEmpId,
                'citation_type' => (string)($_POST['citation_type'] ?? ''),
                'incident_date' => (string)($_POST['incident_date'] ?? ''),
                'description'   => (string)($_POST['description'] ?? ''),
                'action_plan'   => $actionPlan,
            ]);

            $postFlag = evaluateEmployeeWarningFlag($pdo, $targetEmpId);
            if (!empty($citationSettings['notify_hr_on_flag']) && empty($priorFlag['flagged']) && !empty($postFlag['flagged']) && function_exists('logAudit')) {
                logAudit(
                    $pdo,
                    'citation.threshold_reached',
                    'employee',
                    $targetEmpId,
                    'Employee #' . $targetEmpId . ' reached warning flag threshold (' . $postFlag['summary'] . ') after citation #' . $newId,
                    ['flagged' => false, 'warning_count' => $priorFlag['warning_count'] ?? 0, 'threshold' => $postFlag['threshold']],
                    ['flagged' => true, 'warning_count' => $postFlag['warning_count'], 'threshold' => $postFlag['threshold'], 'citation_id' => $newId]
                );
            }

            $success = 'Disciplinary write-up #' . $newId . ' recorded successfully.';
            if (!empty($postFlag['flagged'])) {
                $success .= ' Warning flag active (' . $postFlag['summary'] . ').';
            }
        } catch (Throwable $e) {
            error_log('Create citation error: ' . $e->getMessage());
            $error = $e->getMessage();
        }
    } elseif ($action === 'delete_citation') {
        $citationId = filter_input(INPUT_POST, 'citation_id', FILTER_VALIDATE_INT);
        try {
            if (!$citationId || !deleteCitation($pdo, $citationId)) {
                throw new RuntimeException('Unable to delete write-up record.');
            }
            $success = 'Disciplinary record #' . $citationId . ' removed.';
        } catch (Throwable $e) {
            error_log('Delete citation error: ' . $e->getMessage());
            $error = $e->getMessage();
        }
    }
}

// Active employees for write-up & filter dropdowns
$employeesList = $pdo->query("
    SELECT e.employee_id, e.first_name, e.last_name, d.department_name
    FROM employees e
    LEFT JOIN departments d ON e.department_id = d.department_id
    WHERE e.employment_status = 'active'
    ORDER BY e.last_name ASC, e.first_name ASC
")->fetchAll(PDO::FETCH_ASSOC);

$citations = getFilteredCitations($pdo, $filters, $_SESSION);

// Cache warning flag evaluation per employee ID for this request
$flagCache = [];
$getFlag = static function (int $empId) use ($pdo, &$flagCache): array {
    if (!isset($flagCache[$empId])) {
        $flagCache[$empId] = evaluateEmployeeWarningFlag($pdo, $empId);
    }
    return $flagCache[$empId];
};

$flaggedEmployees = [];
if ($canManage) {
    foreach ($employeesList as $emp) {
        $eid = (int)$emp['employee_id'];
        $f = $getFlag($eid);
        if (!empty($f['flagged'])) {
            $flaggedEmployees[] = [
                'employee_id' => $eid,
                'name'        => trim((string)$emp['first_name'] . ' ' . (string)$emp['last_name']),
                'summary'     => $f['summary'],
            ];
        }
    }
}

$exportUrlParams = http_build_query([
    'export'        => 'csv',
    'employee_id'   => $filters['employee_id'] ?: '',
    'citation_type' => $filters['citation_type'],
    'date_from'     => $filters['date_from'],
    'date_to'       => $filters['date_to'],
]);

$pageTitle = 'Disciplinary Actions & Write-Ups';
require_once __DIR__ . '/../includes/header.php';
?>

<div class="admin-page">

    <div class="page-header">
        <div>
            <h2>Disciplinary Actions &amp; Write-Ups</h2>
            <p class="page-subtitle">
                <?= $canManage ? 'Issue and track verbal warnings, written warnings, final warnings, and suspensions' : 'View your recorded disciplinary notices' ?>
            </p>
        </div>
        <div class="page-header-actions">
            <?php if ($canManage): ?>
                <a href="citations.php?<?= htmlspecialchars($exportUrlParams) ?>" class="btn btn--secondary btn--sm">Export CSV</a>
            <?php endif; ?>
            <?php if (hasRole('admin')): ?>
                <a href="citation_settings.php" class="btn btn--secondary btn--sm">Citation Settings</a>
            <?php endif; ?>
        </div>
    </div>

    <?php if ($error !== ''): ?>
        <div class="alert-box alert-box--error"><?= htmlspecialchars($error) ?></div>
    <?php endif; ?>
    <?php if ($success !== ''): ?>
        <div class="alert-box alert-box--success"><?= htmlspecialchars($success) ?></div>
    <?php endif; ?>

    <?php if ($canManage && !empty($flaggedEmployees)): ?>
        <div class="alert-box alert-box--warning section-gap">
            <strong>Warning Flag Active (<?= count($flaggedEmployees) ?>):</strong>
            <?php
            $flagLinks = [];
            foreach ($flaggedEmployees as $fe) {
                $flagLinks[] = '<a href="view_employee.php?id=' . (int)$fe['employee_id'] . '#citations-section">'
                    . htmlspecialchars($fe['name']) . ' (' . htmlspecialchars($fe['summary']) . ')</a>';
            }
            echo implode(', ', $flagLinks);
            ?>
        </div>
    <?php endif; ?>

    <?php if ($canManage): ?>
        <!-- ISSUE NEW WRITE-UP FORM -->
        <div class="card section-gap">
            <div class="card-head">
                <h3>Issue Disciplinary Write-Up</h3>
            </div>

            <form method="POST" action="citations.php" class="settings-form">
                <?= csrfField() ?>
                <input type="hidden" name="action" value="create_citation">

                <div class="settings-three-col">
                    <div class="field-group">
                        <label for="employee_id" class="field-label">Employee *</label>
                        <select id="employee_id" name="employee_id" required class="field-control">
                            <option value="">-- Select Employee --</option>
                            <?php foreach ($employeesList as $emp):
                                $eid = (int)$emp['employee_id'];
                                $sel = ((int)($_POST['employee_id'] ?? $filters['employee_id']) === $eid) ? 'selected' : '';
                                $empFlag = $getFlag($eid);
                            ?>
                                <option value="<?= $eid ?>" <?= $sel ?>>
                                    <?= htmlspecialchars($emp['last_name'] . ', ' . $emp['first_name']) ?>
                                    (<?= htmlspecialchars($emp['department_name'] ?? 'Unassigned') ?>)
                                    <?= !empty($empFlag['flagged']) ? ' [FLAGGED: ' . htmlspecialchars($empFlag['summary']) . ']' : '' ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>

                    <div class="field-group">
                        <label for="citation_type" class="field-label">Action Type *</label>
                        <select id="citation_type" name="citation_type" required class="field-control">
                            <?php
                            $postedType = (string)($_POST['citation_type'] ?? 'verbal_warning');
                            foreach ($citationTypes as $key => $label):
                            ?>
                                <option value="<?= htmlspecialchars($key) ?>" <?= $postedType === $key ? 'selected' : '' ?>>
                                    <?= htmlspecialchars($label) ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>

                    <div class="field-group">
                        <label for="incident_date" class="field-label">Incident Date *</label>
                        <input
                            type="date"
                            id="incident_date"
                            name="incident_date"
                            required
                            value="<?= htmlspecialchars((string)($_POST['incident_date'] ?? date('Y-m-d'))) ?>"
                            class="field-control"
                        >
                    </div>
                </div>

                <div class="field-group">
                    <label for="description" class="field-label">Incident Description &amp; Policy Details *</label>
                    <textarea
                        id="description"
                        name="description"
                        required
                        rows="4"
                        placeholder="Describe what happened, relevant dates/times, and any company policies or expectations involved..."
                        class="field-control edit-emp-bio-textarea"
                    ><?= htmlspecialchars((string)($_POST['description'] ?? '')) ?></textarea>
                </div>

                <div class="field-group">
                    <label for="action_plan" class="field-label">
                        Corrective Action Plan / Expectations
                        <?= !empty($citationSettings['require_action_plan_on_flag']) ? '(Required when employee is flagged)' : '(Optional)' ?>
                    </label>
                    <textarea
                        id="action_plan"
                        name="action_plan"
                        rows="3"
                        placeholder="Outline required improvements, follow-up checkpoints, or consequences of repeat incidents..."
                        class="field-control edit-emp-bio-textarea"
                    ><?= htmlspecialchars((string)($_POST['action_plan'] ?? '')) ?></textarea>
                </div>

                <div class="settings-form-actions">
                    <button type="submit" class="btn">Record Write-Up</button>
                </div>
            </form>
        </div>
    <?php endif; ?>

    <!-- FILTER BAR -->
    <div class="card filter-panel section-gap">
        <form method="GET" action="citations.php" class="filter-grid">
            <?php if ($canManage): ?>
                <div class="field-group">
                    <label for="filter_employee_id" class="field-label">Employee</label>
                    <select id="filter_employee_id" name="employee_id" class="field-control field-control--compact">
                        <option value="">All Employees</option>
                        <?php foreach ($employeesList as $emp):
                            $eid = (int)$emp['employee_id'];
                        ?>
                            <option value="<?= $eid ?>" <?= (int)$filters['employee_id'] === $eid ? 'selected' : '' ?>>
                                <?= htmlspecialchars($emp['last_name'] . ', ' . $emp['first_name']) ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
            <?php endif; ?>

            <div class="field-group">
                <label for="filter_citation_type" class="field-label">Action Type</label>
                <select id="filter_citation_type" name="citation_type" class="field-control field-control--compact">
                    <option value="">All Types</option>
                    <?php foreach ($citationTypes as $key => $label): ?>
                        <option value="<?= htmlspecialchars($key) ?>" <?= $filters['citation_type'] === $key ? 'selected' : '' ?>>
                            <?= htmlspecialchars($label) ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>

            <div class="field-group">
                <label for="filter_date_from" class="field-label">From Date</label>
                <input
                    type="date"
                    id="filter_date_from"
                    name="date_from"
                    value="<?= htmlspecialchars($filters['date_from']) ?>"
                    class="field-control field-control--compact"
                >
            </div>

            <div class="field-group">
                <label for="filter_date_to" class="field-label">To Date</label>
                <input
                    type="date"
                    id="filter_date_to"
                    name="date_to"
                    value="<?= htmlspecialchars($filters['date_to']) ?>"
                    class="field-control field-control--compact"
                >
            </div>

            <div class="filter-actions">
                <button type="submit" class="btn btn--sm">Filter</button>
                <a href="citations.php" class="btn btn--secondary btn--sm">Reset</a>
            </div>
        </form>
    </div>

    <!-- CITATIONS TABLE -->
    <div class="card">
        <div class="card-head">
            <h3>Disciplinary Log (<?= count($citations) ?>)</h3>
        </div>

        <?php if (empty($citations)): ?>
            <div class="roster-empty">No disciplinary records found matching the current filters.</div>
        <?php else: ?>
            <div class="mobile-card-table-wrap">
                <table class="data-table mobile-card-table">
                    <thead>
                        <tr>
                            <th>Incident Date</th>
                            <?php if ($canManage): ?>
                                <th>Employee</th>
                            <?php endif; ?>
                            <th>Action Type</th>
                            <th>Description &amp; Action Plan</th>
                            <th>Issued By</th>
                            <?php if ($canManage): ?>
                                <th>Actions</th>
                            <?php endif; ?>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($citations as $c):
                            $typeKey    = (string)$c['citation_type'];
                            $typeLabel  = $citationTypes[$typeKey] ?? ucwords(str_replace('_', ' ', $typeKey));
                            $badgeClass = match ($typeKey) {
                                'suspension', 'final_warning' => 'status-badge--danger',
                                'written_warning'             => 'status-badge--warning',
                                default                       => 'status-badge--info',
                            };
                            $empFull    = trim((string)$c['emp_first_name'] . ' ' . (string)$c['emp_last_name']);
                            $issuerFull = trim((string)$c['issuer_first_name'] . ' ' . (string)$c['issuer_last_name']);
                            $rowFlag    = $canManage ? $getFlag((int)$c['employee_id']) : null;
                        ?>
                            <tr>
                                <td data-label="Incident Date" class="mobile-card-primary">
                                    <strong><?= htmlspecialchars(date('M j, Y', strtotime((string)$c['incident_date']))) ?></strong>
                                </td>

                                <?php if ($canManage): ?>
                                    <td data-label="Employee">
                                        <div class="cell-stack">
                                            <a href="view_employee.php?id=<?= (int)$c['employee_id'] ?>" class="view-emp-link">
                                                <strong><?= htmlspecialchars($empFull) ?></strong>
                                            </a>
                                            <span class="settings-subtext"><?= htmlspecialchars((string)($c['department_name'] ?? 'Unassigned')) ?></span>
                                            <?php if (!empty($rowFlag['flagged'])): ?>
                                                <span class="status-badge status-badge--danger">
                                                    Flag: <?= htmlspecialchars($rowFlag['summary']) ?>
                                                </span>
                                            <?php endif; ?>
                                        </div>
                                    </td>
                                <?php endif; ?>

                                <td data-label="Action Type">
                                    <span class="status-badge <?= htmlspecialchars($badgeClass) ?>">
                                        <?= htmlspecialchars($typeLabel) ?>
                                    </span>
                                </td>

                                <td data-label="Details" class="audit-diff-cell">
                                    <div class="cell-stack">
                                        <span><?= nl2br(htmlspecialchars((string)$c['description'])) ?></span>
                                        <?php if (!empty($c['action_plan'])): ?>
                                            <span class="settings-subtext">
                                                <strong>Action Plan:</strong> <?= nl2br(htmlspecialchars((string)$c['action_plan'])) ?>
                                            </span>
                                        <?php endif; ?>
                                    </div>
                                </td>

                                <td data-label="Issued By">
                                    <?= htmlspecialchars($issuerFull) ?>
                                </td>

                                <?php if ($canManage): ?>
                                    <td data-label="Actions" class="cell-actions">
                                        <form method="POST" action="citations.php" class="inline-form" onsubmit="return confirm('Delete this disciplinary record? This action is audited.');">
                                            <?= csrfField() ?>
                                            <input type="hidden" name="action" value="delete_citation">
                                            <input type="hidden" name="citation_id" value="<?= (int)$c['citation_id'] ?>">
                                            <button type="submit" class="btn btn--secondary btn--sm">Delete</button>
                                        </form>
                                    </td>
                                <?php endif; ?>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
    </div>

</div>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>
