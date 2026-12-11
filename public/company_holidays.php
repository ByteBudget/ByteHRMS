<?php
// public/company_holidays.php - Manage Company Holidays & Roster Closures
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/holidays.php';

requireLogin();

if (!hasRole('admin') && !hasRole('hr_specialist')) {
    http_response_code(403);
    $pageTitle = 'Access Denied';
    require_once __DIR__ . '/../includes/header.php';
    echo '<div class="alert-box alert-box--error"><strong>Access Denied:</strong> Administrator or HR Specialist privileges required.</div>';
    require_once __DIR__ . '/../includes/footer.php';
    exit;
}

$error   = '';
$success = '';

// Fetch active locations for optional location-specific holidays
$locations = $pdo->query('SELECT location_id, location_name FROM locations WHERE is_active = TRUE ORDER BY location_name ASC')->fetchAll(PDO::FETCH_ASSOC);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verifyCsrf();

    $action = $_POST['action'] ?? '';

    if ($action === 'add_holiday') {
        $holidayName = trim((string)($_POST['holiday_name'] ?? ''));
        $startDate   = trim((string)($_POST['start_date'] ?? ''));
        $endDate     = trim((string)($_POST['end_date'] ?? ''));
        $locationId  = !empty($_POST['location_id']) ? (int)$_POST['location_id'] : null;
        $isPaid      = isset($_POST['is_paid']) ? 1 : 0;
        $notes       = trim((string)($_POST['notes'] ?? ''));

        if ($endDate === '' && $startDate !== '') {
            $endDate = $startDate;
        }

        if ($holidayName === '' || $startDate === '' || $endDate === '') {
            $error = 'Holiday name, start date, and end date are required.';
        } elseif ($endDate < $startDate) {
            $error = 'End date cannot be earlier than the start date.';
        } else {
            try {
                $pdo->beginTransaction();

                $insStmt = $pdo->prepare('
                    INSERT INTO company_holidays (
                        holiday_name, start_date, end_date, location_id, is_paid, notes, created_by
                    ) VALUES (
                        :holiday_name, :start_date, :end_date, :location_id, :is_paid, :notes, :created_by
                    )
                ');
                $insStmt->execute([
                    'holiday_name' => mb_substr($holidayName, 0, 120),
                    'start_date'   => $startDate,
                    'end_date'     => $endDate,
                    'location_id'  => $locationId,
                    'is_paid'      => $isPaid,
                    'notes'        => $notes !== '' ? $notes : null,
                    'created_by'   => !empty($_SESSION['user_id']) ? (int)$_SESSION['user_id'] : null,
                ]);
                $newHolidayId = (int)$pdo->lastInsertId();

                // Remove conflicting scheduled shifts across the holiday window
                if ($locationId !== null) {
                    $locNameStmt = $pdo->prepare('SELECT location_name FROM locations WHERE location_id = :lid LIMIT 1');
                    $locNameStmt->execute(['lid' => $locationId]);
                    $locName = (string)($locNameStmt->fetchColumn() ?: '');

                    $clearShiftsStmt = $pdo->prepare('
                        DELETE sa FROM shift_assignments sa
                        JOIN employees e ON sa.employee_id = e.employee_id
                        WHERE sa.shift_date BETWEEN :start_date AND :end_date
                          AND (e.location_id = :loc_id OR (:loc_name_check <> "" AND sa.location = :loc_name_match))
                    ');
                    $clearShiftsStmt->execute([
                        'start_date'     => $startDate,
                        'end_date'       => $endDate,
                        'loc_id'         => $locationId,
                        'loc_name_check' => $locName,
                        'loc_name_match' => $locName,
                    ]);
                } else {
                    $clearShiftsStmt = $pdo->prepare('
                        DELETE FROM shift_assignments
                        WHERE shift_date BETWEEN :start_date AND :end_date
                    ');
                    $clearShiftsStmt->execute([
                        'start_date' => $startDate,
                        'end_date'   => $endDate,
                    ]);
                }
                $removedShifts = $clearShiftsStmt->rowCount();

                $pdo->commit();

                logAudit(
                    $pdo,
                    'holiday.created',
                    'company_holiday',
                    $newHolidayId,
                    'Added company holiday "' . $holidayName . '" (' . $startDate . ' to ' . $endDate . ')',
                    null,
                    [
                        'holiday_id'     => $newHolidayId,
                        'holiday_name'   => $holidayName,
                        'start_date'     => $startDate,
                        'end_date'       => $endDate,
                        'location_id'    => $locationId,
                        'is_paid'        => (bool)$isPaid,
                        'removed_shifts' => $removedShifts,
                    ]
                );

                $success = 'Company holiday "' . htmlspecialchars($holidayName) . '" added successfully.';
                if ($removedShifts > 0) {
                    $success .= ' Automatically removed ' . $removedShifts . ' conflicting shift(s) from the schedule.';
                }
            } catch (Throwable $e) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                $error = 'Failed to add company holiday: ' . $e->getMessage();
            }
        }
    } elseif ($action === 'delete_holiday') {
        $holidayId = filter_input(INPUT_POST, 'holiday_id', FILTER_VALIDATE_INT) ?: 0;

        if ($holidayId <= 0) {
            $error = 'Invalid holiday selected.';
        } else {
            try {
                $targetStmt = $pdo->prepare('SELECT * FROM company_holidays WHERE holiday_id = :id LIMIT 1');
                $targetStmt->execute(['id' => $holidayId]);
                $targetHoliday = $targetStmt->fetch(PDO::FETCH_ASSOC);

                if (!$targetHoliday) {
                    $error = 'Company holiday not found.';
                } else {
                    $delStmt = $pdo->prepare('DELETE FROM company_holidays WHERE holiday_id = :id');
                    $delStmt->execute(['id' => $holidayId]);

                    logAudit(
                        $pdo,
                        'holiday.deleted',
                        'company_holiday',
                        $holidayId,
                        'Deleted company holiday "' . $targetHoliday['holiday_name'] . '" (' . $targetHoliday['start_date'] . ' to ' . $targetHoliday['end_date'] . ')',
                        [
                            'holiday_id'   => $holidayId,
                            'holiday_name' => $targetHoliday['holiday_name'],
                            'start_date'   => $targetHoliday['start_date'],
                            'end_date'     => $targetHoliday['end_date'],
                            'location_id'  => $targetHoliday['location_id'] !== null ? (int)$targetHoliday['location_id'] : null,
                        ],
                        null
                    );

                    $success = 'Company holiday "' . htmlspecialchars((string)$targetHoliday['holiday_name']) . '" deleted.';
                }
            } catch (Throwable $e) {
                $error = 'Failed to delete company holiday: ' . $e->getMessage();
            }
        }
    }
}

// Year filter (defaults to current year)
$selectedYear = trim((string)($_GET['year'] ?? date('Y')));
if ($selectedYear !== 'all' && !preg_match('/^\d{4}$/', $selectedYear)) {
    $selectedYear = date('Y');
}

if ($selectedYear === 'all') {
    $holidaysStmt = $pdo->query('
        SELECT h.*, l.location_name
        FROM company_holidays h
        LEFT JOIN locations l ON h.location_id = l.location_id
        ORDER BY h.start_date ASC
    ');
} else {
    $holidaysStmt = $pdo->prepare('
        SELECT h.*, l.location_name
        FROM company_holidays h
        LEFT JOIN locations l ON h.location_id = l.location_id
        WHERE YEAR(h.start_date) = :yr_start OR YEAR(h.end_date) = :yr_end
        ORDER BY h.start_date ASC
    ');
    $holidaysStmt->execute([
        'yr_start' => (int)$selectedYear,
        'yr_end'   => (int)$selectedYear,
    ]);
}
$holidays = $holidaysStmt->fetchAll(PDO::FETCH_ASSOC);

$yearOptions = [];
$curYr = (int)date('Y');
for ($y = $curYr - 1; $y <= $curYr + 2; $y++) {
    $yearOptions[] = (string)$y;
}

$pageTitle = 'Company Holidays';
require_once __DIR__ . '/../includes/header.php';
?>

<div class="settings-layout">
    <?php require_once __DIR__ . '/../includes/settings_sidebar.php'; ?>

    <div class="settings-content">
        <div class="page-header">
            <div>
                <h2>Company Holidays</h2>
                <p class="page-subtitle">Configure paid or unpaid company closures. Employees cannot be scheduled on active holiday dates.</p>
            </div>
        </div>

        <?php if ($error): ?>
            <div class="alert-box alert-box--error"><?= htmlspecialchars($error) ?></div>
        <?php endif; ?>
        <?php if ($success): ?>
            <div class="alert-box alert-box--success"><?= htmlspecialchars($success) ?></div>
        <?php endif; ?>

        <!-- ADD COMPANY HOLIDAY FORM -->
        <div class="card section-gap">
            <div class="card-head">
                <h3>Add Company Holiday</h3>
            </div>

            <form method="POST" action="company_holidays.php?year=<?= urlencode($selectedYear) ?>" class="settings-form">
                <?= csrfField() ?>
                <input type="hidden" name="action" value="add_holiday">

                <div class="add-emp-three-col">
                    <div class="field-group">
                        <label for="holiday_name" class="field-label">Holiday Name *</label>
                        <input type="text" id="holiday_name" name="holiday_name" maxlength="120" required placeholder="e.g. Independence Day" class="field-control">
                    </div>

                    <div class="field-group">
                        <label for="start_date" class="field-label">Start Date *</label>
                        <input type="date" id="start_date" name="start_date" required class="field-control" onchange="syncHolidayEndDate(this.value)">
                    </div>

                    <div class="field-group">
                        <label for="end_date" class="field-label">End Date *</label>
                        <input type="date" id="end_date" name="end_date" required class="field-control">
                    </div>
                </div>

                <div class="edit-emp-two-col">
                    <div class="field-group">
                        <label for="location_id" class="field-label">Applies To Location</label>
                        <select id="location_id" name="location_id" class="field-control">
                            <option value="">All Locations (Company-Wide)</option>
                            <?php foreach ($locations as $loc): ?>
                                <option value="<?= (int)$loc['location_id'] ?>">
                                    <?= htmlspecialchars((string)$loc['location_name']) ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>

                    <div class="field-group">
                        <label for="notes" class="field-label">Notes (Optional)</label>
                        <input type="text" id="notes" name="notes" placeholder="e.g. Office closed; emergency on-call only" class="field-control">
                    </div>
                </div>

                <label class="pin-checkbox-label">
                    <input type="checkbox" name="is_paid" value="1" checked>
                    <span>Paid Company Holiday</span>
                </label>

                <div class="settings-form-actions">
                    <button type="submit" class="btn">Add Holiday &amp; Block Scheduling</button>
                </div>
            </form>
        </div>

        <!-- HOLIDAYS LIST -->
        <div class="card">
            <div class="card-head">
                <h3>Scheduled Holidays (<?= count($holidays) ?>)</h3>

                <form method="GET" action="company_holidays.php" class="inline-form">
                    <label for="year_filter" class="sr-only">Filter by Year</label>
                    <select id="year_filter" name="year" class="field-control" onchange="this.form.submit()">
                        <?php foreach ($yearOptions as $yr): ?>
                            <option value="<?= $yr ?>" <?= $selectedYear === $yr ? 'selected' : '' ?>><?= $yr ?></option>
                        <?php endforeach; ?>
                        <option value="all" <?= $selectedYear === 'all' ? 'selected' : '' ?>>All Years</option>
                    </select>
                </form>
            </div>

            <div class="table-responsive mobile-card-table-wrap">
                <table class="mobile-card-table">
                    <thead>
                        <tr>
                            <th>Holiday</th>
                            <th>Date(s)</th>
                            <th>Scope</th>
                            <th>Type</th>
                            <th>Notes</th>
                            <th>Actions</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if (!empty($holidays)): ?>
                            <?php foreach ($holidays as $h):
                                $isSingleDay = ($h['start_date'] === $h['end_date']);
                                $dateText = $isSingleDay
                                    ? date('M j, Y (D)', strtotime((string)$h['start_date']))
                                    : date('M j, Y', strtotime((string)$h['start_date'])) . ' – ' . date('M j, Y', strtotime((string)$h['end_date']));
                            ?>
                                <tr>
                                    <td data-label="Holiday" class="mobile-card-primary">
                                        <strong><?= htmlspecialchars((string)$h['holiday_name']) ?></strong>
                                    </td>
                                    <td data-label="Date(s)"><?= htmlspecialchars($dateText) ?></td>
                                    <td data-label="Scope">
                                        <?php if (!empty($h['location_name'])): ?>
                                            <span class="pill-shift"><?= htmlspecialchars((string)$h['location_name']) ?></span>
                                        <?php else: ?>
                                            <span>All Locations</span>
                                        <?php endif; ?>
                                    </td>
                                    <td data-label="Type">
                                        <?php if ((int)$h['is_paid'] === 1): ?>
                                            <span class="status-badge status-badge--success">Paid</span>
                                        <?php else: ?>
                                            <span class="status-badge status-badge--warning">Unpaid</span>
                                        <?php endif; ?>
                                    </td>
                                    <td data-label="Notes"><?= htmlspecialchars((string)($h['notes'] ?? '—')) ?></td>
                                    <td data-label="Actions" class="cell-actions">
                                        <form method="POST" action="company_holidays.php?year=<?= urlencode($selectedYear) ?>" class="inline-form" onsubmit="return confirm('Delete this company holiday?');">
                                            <?= csrfField() ?>
                                            <input type="hidden" name="action" value="delete_holiday">
                                            <input type="hidden" name="holiday_id" value="<?= (int)$h['holiday_id'] ?>">
                                            <button type="submit" class="btn btn--danger btn--sm">Delete</button>
                                        </form>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        <?php else: ?>
                            <tr>
                                <td colspan="6" class="empty-state">No company holidays configured for this period.</td>
                            </tr>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </div>
</div>

<script>
function syncHolidayEndDate(startVal) {
    const endInput = document.getElementById('end_date');
    if (endInput && (!endInput.value || endInput.value < startVal)) {
        endInput.value = startVal;
    }
}
</script>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>
