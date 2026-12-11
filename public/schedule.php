<?php
// public/schedule.php - Shift Roster & Flexible Date / Range Scheduling
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/email_queue.php';
require_once __DIR__ . '/../includes/holidays.php';

requireLogin();

$error   = '';
$success = '';

// Permission Checks
$canManageSchedule = hasRole('admin') || hasRole('manager');
$canExportSchedule = $canManageSchedule || hasRole('hr_specialist');

// Calculate Week Navigation Date Range (Monday to Sunday), clamped to a safe range
$rawWeekOffset = filter_input(INPUT_GET, 'week', FILTER_VALIDATE_INT);
$weekOffset    = ($rawWeekOffset !== false && $rawWeekOffset !== null)
    ? max(-104, min(104, $rawWeekOffset))
    : 0;

$startDateObj = new DateTime('monday this week');
if ($weekOffset !== 0) {
    $modifier = ($weekOffset > 0 ? '+' : '') . $weekOffset . ' week';
    $startDateObj->modify($modifier);
}
$mondayDate = $startDateObj->format('Y-m-d');
$endDateObj = clone $startDateObj;
$endDateObj->modify('+6 days');
$sundayDate = $endDateObj->format('Y-m-d');

/**
 * Neutralize spreadsheet formula prefixes (=, +, -, @, tab, CR) on exported CSV cells.
 */
function sanitizeScheduleCsvCell(string $value): string
{
    $trimmedStart = ltrim($value, " \t\r\n");
    if ($trimmedStart !== '' && in_array($trimmedStart[0], ['=', '+', '-', '@'], true)) {
        return "'" . $value;
    }
    return $value;
}

// Handle CSV Roster Export before any HTML output
if (($_GET['export'] ?? '') === 'csv') {
    if (!$canExportSchedule) {
        http_response_code(403);
        exit('Access denied.');
    }

    $exportStmt = $pdo->prepare('
        SELECT
            sa.shift_id,
            sa.shift_date,
            sa.start_time,
            sa.end_time,
            sa.location,
            e.employee_id,
            e.first_name,
            e.last_name,
            d.department_name
        FROM shift_assignments sa
        JOIN employees e ON sa.employee_id = e.employee_id
        LEFT JOIN departments d ON e.department_id = d.department_id
        WHERE sa.shift_date BETWEEN :monday AND :sunday
        ORDER BY sa.shift_date ASC, sa.start_time ASC, e.last_name ASC, e.first_name ASC
    ');
    $exportStmt->execute([
        'monday' => $mondayDate,
        'sunday' => $sundayDate,
    ]);
    $exportRows = $exportStmt->fetchAll(PDO::FETCH_ASSOC);

    if (function_exists('logAudit')) {
        try {
            logAudit(
                $pdo,
                'schedule.exported',
                'schedule',
                null,
                'Exported shift roster CSV (' . $mondayDate . ' to ' . $sundayDate . ', ' . count($exportRows) . ' shift(s))',
                null,
                [
                    'format'      => 'csv',
                    'week_start'  => $mondayDate,
                    'week_end'    => $sundayDate,
                    'row_count'   => count($exportRows),
                ]
            );
        } catch (Throwable $auditEx) {
            error_log('Audit log failed in schedule CSV export: ' . $auditEx->getMessage());
        }
    }

    $filename = sprintf('shift_roster_%s_to_%s.csv', $mondayDate, $sundayDate);
    header('Content-Type: text/csv; charset=UTF-8');
    header('Content-Disposition: attachment; filename="' . $filename . '"');
    header('X-Content-Type-Options: nosniff');

    $out = fopen('php://output', 'w');
    fwrite($out, "\xEF\xBB\xBF");

    fputcsv($out, [
        'Shift ID',
        'Date',
        'Day of Week',
        'Employee ID',
        'Employee Name',
        'Department',
        'Start Time',
        'End Time',
        'Location',
    ]);

    foreach ($exportRows as $r) {
        $shiftDateStr = (string)$r['shift_date'];
        $dayTs        = strtotime($shiftDateStr);
        $startTs      = strtotime((string)$r['start_time']);
        $endTs        = strtotime((string)$r['end_time']);
        $fullName     = trim((string)$r['first_name'] . ' ' . (string)$r['last_name']);
        $deptName     = !empty($r['department_name']) ? (string)$r['department_name'] : 'Unassigned';
        $locName      = !empty($r['location']) ? (string)$r['location'] : 'Main Office';

        fputcsv($out, [
            (int)$r['shift_id'],
            $shiftDateStr,
            $dayTs ? date('l', $dayTs) : '',
            (int)$r['employee_id'],
            sanitizeScheduleCsvCell($fullName),
            sanitizeScheduleCsvCell($deptName),
            $startTs ? date('g:i A', $startTs) : (string)$r['start_time'],
            $endTs ? date('g:i A', $endTs) : (string)$r['end_time'],
            sanitizeScheduleCsvCell($locName),
        ]);
    }

    fclose($out);
    exit;
}

$allowedScheduleModes = ['single_day', 'date_range', 'range_days'];
$activeScheduleMode   = $_POST['schedule_mode'] ?? 'range_days';
if (!in_array($activeScheduleMode, $allowedScheduleModes, true)) {
    $activeScheduleMode = 'range_days';
}

$employeeIds = [];

// Handle Schedule Actions (Create Shifts, Delete Shift, or Email Week Schedules)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $canManageSchedule) {
    verifyCsrf();

    $action  = $_POST['action'] ?? '';
    $shiftId = filter_input(INPUT_POST, 'shift_id', FILTER_VALIDATE_INT);

    if ($action === 'delete_shift' && $shiftId) {
        try {
            $fetchShiftStmt = $pdo->prepare('
                SELECT shift_id, employee_id, shift_template_id, shift_date, start_time, end_time, location
                FROM shift_assignments
                WHERE shift_id = :id
                LIMIT 1
            ');
            $fetchShiftStmt->execute(['id' => $shiftId]);
            $deletedShift = $fetchShiftStmt->fetch(PDO::FETCH_ASSOC);

            $stmt = $pdo->prepare('DELETE FROM shift_assignments WHERE shift_id = :id');
            $stmt->execute(['id' => $shiftId]);

            if ($deletedShift && $stmt->rowCount() > 0 && function_exists('logAudit')) {
                logAudit(
                    $pdo,
                    'schedule.shift_deleted',
                    'shift_assignment',
                    $shiftId,
                    'Removed shift assignment #' . $shiftId . ' for employee #' . $deletedShift['employee_id'] . ' on ' . $deletedShift['shift_date'],
                    $deletedShift,
                    null
                );
            }

            $success = 'Shift assignment removed successfully.';
        } catch (Throwable $e) {
            error_log('Delete shift error: ' . $e->getMessage());
            $error = 'Failed to delete shift: ' . $e->getMessage();
        }
    } elseif ($action === 'email_week_schedules') {
        try {
            if (!function_exists('enqueueEmail')) {
                throw new RuntimeException('enqueueEmail() is not available.');
            }

            $stmt = $pdo->prepare("
                SELECT
                    sa.employee_id,
                    sa.shift_date,
                    sa.start_time,
                    sa.end_time,
                    sa.location,
                    e.first_name,
                    e.last_name,
                    COALESCE(NULLIF(TRIM(e.work_email), ''), NULLIF(TRIM(u.email), '')) AS target_email
                FROM shift_assignments sa
                JOIN employees e ON sa.employee_id = e.employee_id
                LEFT JOIN users u ON e.user_id = u.user_id
                WHERE e.employment_status = :status
                  AND sa.shift_date BETWEEN :monday AND :sunday
                ORDER BY e.employee_id ASC, sa.shift_date ASC, sa.start_time ASC
            ");
            $stmt->execute([
                'status' => 'active',
                'monday' => $mondayDate,
                'sunday' => $sundayDate,
            ]);
            $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

            $byEmployee = [];
            foreach ($rows as $r) {
                $empId = (int)$r['employee_id'];
                if (!isset($byEmployee[$empId])) {
                    $byEmployee[$empId] = [
                        'first_name' => (string)($r['first_name'] ?? ''),
                        'last_name'  => (string)($r['last_name'] ?? ''),
                        'email'      => (string)($r['target_email'] ?? ''),
                        'shifts'     => [],
                    ];
                }
                $byEmployee[$empId]['shifts'][] = $r;
            }

            $queuedCount   = 0;
            $skippedNoMail = 0;
            $weekLabel     = date('M j, Y', strtotime($mondayDate)) . ' – ' . date('M j, Y', strtotime($sundayDate));

            foreach ($byEmployee as $empData) {
                $rcptEmail = trim($empData['email']);
                if ($rcptEmail === '' || !filter_var($rcptEmail, FILTER_VALIDATE_EMAIL)) {
                    $skippedNoMail++;
                    continue;
                }

                $lines = [];
                foreach ($empData['shifts'] as $s) {
                    $dayTs   = strtotime((string)$s['shift_date']);
                    $startTs = strtotime((string)$s['start_time']);
                    $endTs   = strtotime((string)$s['end_time']);
                    $dayStr  = $dayTs ? date('l, M j', $dayTs) : (string)$s['shift_date'];
                    $timeStr = ($startTs ? date('g:i A', $startTs) : (string)$s['start_time'])
                             . ' – '
                             . ($endTs ? date('g:i A', $endTs) : (string)$s['end_time']);
                    $locStr  = !empty($s['location']) ? (string)$s['location'] : 'Main Office';
                    $lines[] = "- {$dayStr}: {$timeStr} ({$locStr})";
                }

                $firstName = trim($empData['first_name']) !== '' ? trim($empData['first_name']) : 'Team Member';
                $fullName  = trim($empData['first_name'] . ' ' . $empData['last_name']);
                $subject   = "Your Work Schedule ({$weekLabel})";
                $bodyText  = "Hi {$firstName},\n\n"
                           . "Here are your scheduled shifts for {$weekLabel}:\n\n"
                           . implode("\n", $lines) . "\n\n"
                           . "Please check your dashboard for any updates.\n";

                $queueId = enqueueEmail(
                    $pdo,
                    $rcptEmail,
                    $subject,
                    $bodyText,
                    $fullName !== '' ? $fullName : null
                );

                if ($queueId !== false && $queueId !== null) {
                    $queuedCount++;
                }
            }

            if ($queuedCount > 0) {
                if (function_exists('logAudit')) {
                    try {
                        logAudit(
                            $pdo,
                            'schedule.emailed',
                            'schedule',
                            null,
                            'Queued weekly schedules (' . $mondayDate . ' to ' . $sundayDate . ') for ' . $queuedCount . ' employee(s)',
                            null,
                            [
                                'week_start'       => $mondayDate,
                                'week_end'         => $sundayDate,
                                'queued_count'     => $queuedCount,
                                'skipped_no_email' => $skippedNoMail,
                            ]
                        );
                    } catch (Throwable $auditEx) {
                        error_log('Audit log failed in email_week_schedules: ' . $auditEx->getMessage());
                    }
                }

                $success = 'Queued schedules for ' . date('M j', strtotime($mondayDate)) . '–' . date('M j', strtotime($sundayDate)) . " for {$queuedCount} employee(s).";
                if ($skippedNoMail > 0) {
                    $success .= " Skipped {$skippedNoMail} employee(s) with no email on file.";
                }
            } else {
                $error = 'No scheduled employees with valid email addresses found for this week.';
            }
        } catch (Throwable $e) {
            error_log('Email week schedules error: ' . $e->getMessage());
            $error = 'Failed to queue weekly schedules: ' . $e->getMessage();
        }
    } elseif ($action === 'create_schedule_range') {
        $rawEmpIds   = $_POST['employee_ids'] ?? [];
        $employeeIds = array_values(array_unique(array_filter(array_map('intval', (array)$rawEmpIds))));
        $workingDays = array_values(array_unique(array_filter(
            array_map('intval', (array)($_POST['working_days'] ?? [])),
            static fn(int $d): bool => $d >= 1 && $d <= 7
        )));

        $shiftTemplateId = !empty($_POST['shift_template_id']) ? (int)$_POST['shift_template_id'] : null;
        $singleDateStr   = trim((string)($_POST['single_date'] ?? ''));
        $startDateStr    = trim((string)($_POST['start_date'] ?? ''));
        $endDateStr      = trim((string)($_POST['end_date'] ?? ''));
        $startTimeStr    = trim((string)($_POST['start_time'] ?? ''));
        $endTimeStr      = trim((string)($_POST['end_time'] ?? ''));

        if ($activeScheduleMode === 'single_day') {
            $effectiveStartStr = $singleDateStr;
            $effectiveEndStr   = $singleDateStr;
            $filterByDayOfWeek = false;
        } elseif ($activeScheduleMode === 'date_range') {
            $effectiveStartStr = $startDateStr;
            $effectiveEndStr   = $endDateStr;
            $filterByDayOfWeek = false;
        } else {
            $effectiveStartStr = $startDateStr;
            $effectiveEndStr   = $endDateStr;
            $filterByDayOfWeek = true;
        }

        $selectedLocation = trim($_POST['location_select'] ?? '');
        $customLocation   = trim($_POST['custom_location'] ?? '');
        $location         = ($selectedLocation === 'CUSTOM') ? $customLocation : $selectedLocation;
        if (empty($location)) {
            $location = 'Main Office';
        }

        if (empty($employeeIds) || empty($effectiveStartStr) || empty($effectiveEndStr) || empty($startTimeStr) || empty($endTimeStr)) {
            $error = $activeScheduleMode === 'single_day'
                ? 'Please select at least one employee, a date, and start/end times.'
                : 'Please select at least one employee, start/end dates, and start/end times.';
        } elseif ($filterByDayOfWeek && empty($workingDays)) {
            $error = 'Please select at least one day of the week.';
        } elseif (strtotime($effectiveEndStr) < strtotime($effectiveStartStr)) {
            $error = 'End date cannot be earlier than start date.';
        } else {
            try {
                $pdo->beginTransaction();

                $empLocStmt = $pdo->prepare('SELECT location_id FROM employees WHERE employee_id = :employee_id LIMIT 1');

                $checkShiftStmt = $pdo->prepare('
                    SELECT 1 FROM shift_assignments
                    WHERE employee_id = :employee_id AND shift_date = :shift_date
                    LIMIT 1
                ');

                $checkLeaveStmt = $pdo->prepare("
                    SELECT 1 FROM leave_requests
                    WHERE employee_id = :employee_id
                      AND status = 'approved'
                      AND :shift_date BETWEEN start_date AND end_date
                    LIMIT 1
                ");

                $insertStmt = $pdo->prepare('
                    INSERT INTO shift_assignments (employee_id, shift_template_id, shift_date, start_time, end_time, location)
                    VALUES (:employee_id, :template_id, :shift_date, :start_time, :end_time, :location)
                ');

                $startTimeSql = $startTimeStr . ':00';
                $endTimeSql   = $endTimeStr . ':00';

                $insertedCount   = 0;
                $skippedHoliday  = 0;
                $skippedLeave    = 0;
                $skippedExisting = 0;
                $holidayNamesHit = [];

                foreach ($employeeIds as $empId) {
                    $empLocStmt->execute(['employee_id' => $empId]);
                    $empLocVal   = $empLocStmt->fetchColumn();
                    $empLocId    = ($empLocVal !== false && $empLocVal !== null) ? (int)$empLocVal : null;

                    $currentCur = new DateTime($effectiveStartStr);
                    $endCur     = new DateTime($effectiveEndStr);
                    $endCur->modify('+1 day');

                    while ($currentCur < $endCur) {
                        $isoDayOfWeek = (int)$currentCur->format('N'); // 1 (Mon) .. 7 (Sun)

                        if (!$filterByDayOfWeek || in_array($isoDayOfWeek, $workingDays, true)) {
                            $dateFormatted = $currentCur->format('Y-m-d');

                            // Block scheduling on company holidays (company-wide or employee location)
                            $holidayConflict = findCompanyHolidayConflict($pdo, $dateFormatted, $dateFormatted, $empLocId);
                            if ($holidayConflict !== null) {
                                $skippedHoliday++;
                                $holidayNamesHit[(string)$holidayConflict['holiday_name']] = true;
                                $currentCur->modify('+1 day');
                                continue;
                            }

                            // Skip if employee has approved time off on this date
                            $checkLeaveStmt->execute([
                                'employee_id' => $empId,
                                'shift_date'  => $dateFormatted,
                            ]);
                            if ($checkLeaveStmt->fetch()) {
                                $skippedLeave++;
                                $currentCur->modify('+1 day');
                                continue;
                            }

                            // Skip if employee already has a shift assigned on this date
                            $checkShiftStmt->execute([
                                'employee_id' => $empId,
                                'shift_date'  => $dateFormatted,
                            ]);
                            if ($checkShiftStmt->fetch()) {
                                $skippedExisting++;
                                $currentCur->modify('+1 day');
                                continue;
                            }

                            $insertStmt->execute([
                                'employee_id' => $empId,
                                'template_id' => $shiftTemplateId,
                                'shift_date'  => $dateFormatted,
                                'start_time'  => $startTimeSql,
                                'end_time'    => $endTimeSql,
                                'location'    => $location,
                            ]);
                            $insertedCount++;
                        }

                        $currentCur->modify('+1 day');
                    }
                }

                $pdo->commit();
                $empCount = count($employeeIds);

                $rangePayload = [
                    'schedule_mode'     => $activeScheduleMode,
                    'employee_ids'      => $employeeIds,
                    'shift_template_id' => $shiftTemplateId,
                    'start_date'        => $effectiveStartStr,
                    'end_date'          => $effectiveEndStr,
                    'working_days'      => $filterByDayOfWeek ? $workingDays : [1, 2, 3, 4, 5, 6, 7],
                    'start_time'        => $startTimeSql,
                    'end_time'          => $endTimeSql,
                    'location'          => $location,
                    'inserted_count'    => $insertedCount,
                    'skipped_holiday'   => $skippedHoliday,
                    'skipped_leave'     => $skippedLeave,
                    'skipped_existing'  => $skippedExisting,
                ];

                if (function_exists('logAudit')) {
                    logAudit(
                        $pdo,
                        'schedule.range_created',
                        'schedule',
                        null,
                        'Scheduled ' . $insertedCount . ' shift(s) across ' . $empCount . ' employee(s) (' . $effectiveStartStr . ' to ' . $effectiveEndStr . ')',
                        null,
                        $rangePayload
                    );
                }

                if ($insertedCount === 0 && $skippedHoliday > 0 && $skippedLeave === 0 && $skippedExisting === 0) {
                    $namesStr = implode(', ', array_keys($holidayNamesHit));
                    $error = "No shifts were scheduled because all selected date(s) fall on company holiday(s): {$namesStr}.";
                } else {
                    $success = "Scheduled {$insertedCount} shift(s) across {$empCount} employee(s).";
                    if ($skippedHoliday > 0) {
                        $namesStr = implode(', ', array_keys($holidayNamesHit));
                        $success .= " Blocked {$skippedHoliday} shift(s) on company holiday(s) ({$namesStr}).";
                    }
                    if ($skippedLeave > 0) {
                        $success .= " Skipped {$skippedLeave} day(s) due to approved time off.";
                    }
                    if ($skippedExisting > 0) {
                        $success .= " Skipped {$skippedExisting} already-scheduled shift(s).";
                    }
                }

                if ($error === '') {
                    $employeeIds = [];
                }
            } catch (Throwable $e) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                error_log('Generate schedule error: ' . $e->getMessage());
                $error = 'Failed to generate schedule: ' . $e->getMessage();
            }
        }
    }
}

// Fetch Shift Templates
$shiftTemplates = $pdo->query('SELECT * FROM shift_templates ORDER BY default_start_time ASC')->fetchAll();

// Fetch Active Employees
$employeesList = $pdo->query("
    SELECT e.employee_id, e.first_name, e.last_name, d.department_name
    FROM employees e
    LEFT JOIN departments d ON e.department_id = d.department_id
    WHERE e.employment_status = 'active'
    ORDER BY e.last_name ASC, e.first_name ASC
")->fetchAll();

// Fetch Active Locations
$activeLocations = $pdo->query('SELECT location_id, location_name FROM locations WHERE is_active = TRUE ORDER BY location_name ASC')->fetchAll();

// Fetch Weekly Roster Shifts
$rosterStmt = $pdo->prepare('
    SELECT sa.*, e.first_name, e.last_name, d.department_name
    FROM shift_assignments sa
    JOIN employees e ON sa.employee_id = e.employee_id
    LEFT JOIN departments d ON e.department_id = d.department_id
    WHERE sa.shift_date BETWEEN :monday AND :sunday
    ORDER BY sa.shift_date ASC, sa.start_time ASC
');
$rosterStmt->execute(['monday' => $mondayDate, 'sunday' => $sundayDate]);
$weekShifts = $rosterStmt->fetchAll();

// Group shifts by day
$shiftsByDay = [];
foreach ($weekShifts as $shift) {
    $shiftsByDay[$shift['shift_date']][] = $shift;
}

// Fetch company holidays for the displayed week
$weekHolidaysByDay = getCompanyHolidaysByDay($pdo, $mondayDate, $sundayDate, null);

$daysOfWeek = [
    1 => 'Mon',
    2 => 'Tue',
    3 => 'Wed',
    4 => 'Thu',
    5 => 'Fri',
    6 => 'Sat',
    7 => 'Sun',
];

$pageTitle = 'Shift Roster & Scheduling';
require_once __DIR__ . '/../includes/header.php';
?>

<div class="schedule-page">

    <!-- TOP HEADER & WEEK NAVIGATION -->
    <div class="page-header schedule-header">
        <div>
            <h2>Shift Roster &amp; Schedule Generator</h2>
            <p class="page-subtitle">
                Weekly roster view &bull; <?= date('M j, Y', strtotime($mondayDate)) ?> &ndash; <?= date('M j, Y', strtotime($sundayDate)) ?>
            </p>
        </div>

        <div class="schedule-toolbar">
            <a href="schedule.php?week=<?= $weekOffset - 1 ?>" class="btn btn--secondary btn--sm">&larr; Prev Week</a>
            <a href="schedule.php?week=0" class="btn btn--secondary btn--sm">Current Week</a>
            <a href="schedule.php?week=<?= $weekOffset + 1 ?>" class="btn btn--secondary btn--sm">Next Week &rarr;</a>

            <?php if ($canExportSchedule): ?>
                <a href="schedule.php?week=<?= $weekOffset ?>&amp;export=csv" class="btn btn--secondary btn--sm">Export CSV</a>
            <?php endif; ?>

            <?php if ($canManageSchedule): ?>
                <form method="POST" action="schedule.php?week=<?= $weekOffset ?>" class="inline-form" onsubmit="return confirm('Queue this week\'s schedule emails for all scheduled employees?');">
                    <?= csrfField() ?>
                    <input type="hidden" name="action" value="email_week_schedules">
                    <button type="submit" class="btn btn--sm">Email Week Schedules</button>
                </form>
            <?php endif; ?>
        </div>
    </div>

    <?php if ($error): ?>
        <div class="alert-box alert-box--error"><?= htmlspecialchars($error) ?></div>
    <?php endif; ?>
    <?php if ($success): ?>
        <div class="alert-box alert-box--success"><?= htmlspecialchars($success) ?></div>
    <?php endif; ?>

    <?php if ($canManageSchedule): ?>
        <!-- SCHEDULE WORK DATE / RANGE FORM -->
        <div class="card schedule-generator-card">
            <div class="card-head schedule-generator-head">
                <h3>Schedule Shifts</h3>
                <div class="schedule-mode-buttons" role="group" aria-label="Scheduling Mode">
                    <button
                        type="button"
                        class="btn btn--sm <?= $activeScheduleMode === 'single_day' ? '' : 'btn--secondary' ?>"
                        data-mode-btn="single_day"
                        aria-pressed="<?= $activeScheduleMode === 'single_day' ? 'true' : 'false' ?>"
                        onclick="setScheduleMode('single_day')"
                    >
                        Single Day
                    </button>
                    <button
                        type="button"
                        class="btn btn--sm <?= $activeScheduleMode === 'date_range' ? '' : 'btn--secondary' ?>"
                        data-mode-btn="date_range"
                        aria-pressed="<?= $activeScheduleMode === 'date_range' ? 'true' : 'false' ?>"
                        onclick="setScheduleMode('date_range')"
                    >
                        Date Range
                    </button>
                    <button
                        type="button"
                        class="btn btn--sm <?= $activeScheduleMode === 'range_days' ? '' : 'btn--secondary' ?>"
                        data-mode-btn="range_days"
                        aria-pressed="<?= $activeScheduleMode === 'range_days' ? 'true' : 'false' ?>"
                        onclick="setScheduleMode('range_days')"
                    >
                        Date Range + Days of Week
                    </button>
                </div>
            </div>

            <form method="POST" action="schedule.php?week=<?= $weekOffset ?>" class="schedule-form" onsubmit="return validateScheduleForm();">
                <?= csrfField() ?>
                <input type="hidden" name="action" value="create_schedule_range">
                <input type="hidden" name="schedule_mode" id="schedule_mode" value="<?= htmlspecialchars($activeScheduleMode) ?>">

                <div class="schedule-form-top">
                    <div class="field-group schedule-employees-col">
                        <div class="emp-checklist-header">
                            <span class="field-label">Employees *</span>
                            <div class="emp-checklist-actions">
                                <button type="button" class="link-btn" onclick="setAllEmployees(true)">Select All</button>
                                <button type="button" class="link-btn" onclick="setAllEmployees(false)">Clear</button>
                            </div>
                        </div>

                        <div class="emp-checkbox-box" id="employee_checkbox_list" role="group" aria-label="Employees">
                            <?php foreach ($employeesList as $emp):
                                $empIdInt = (int)$emp['employee_id'];
                                $isChecked = in_array($empIdInt, $employeeIds, true);
                            ?>
                                <label class="emp-checkbox-row <?= $isChecked ? 'is-checked' : '' ?>">
                                    <input
                                        type="checkbox"
                                        class="emp-select-checkbox"
                                        name="employee_ids[]"
                                        value="<?= $empIdInt ?>"
                                        <?= $isChecked ? 'checked' : '' ?>
                                    >
                                    <span class="emp-checkbox-name">
                                        <?= htmlspecialchars($emp['last_name'] . ', ' . $emp['first_name']) ?>
                                    </span>
                                    <span class="emp-checkbox-dept">
                                        <?= htmlspecialchars($emp['department_name'] ?? 'Unassigned') ?>
                                    </span>
                                </label>
                            <?php endforeach; ?>
                        </div>
                        <span class="schedule-hint">Click to toggle; hold Shift + click to select or clear a range</span>
                    </div>

                    <div class="schedule-dates-col">
                        <!-- MODE 1: SINGLE DAY -->
                        <div id="mode_single_day_fields" class="<?= $activeScheduleMode === 'single_day' ? '' : 'is-hidden' ?>">
                            <div class="field-group">
                                <label for="single_date" class="field-label">Shift Date *</label>
                                <input
                                    type="date"
                                    id="single_date"
                                    name="single_date"
                                    value="<?= htmlspecialchars($_POST['single_date'] ?? date('Y-m-d')) ?>"
                                    <?= $activeScheduleMode === 'single_day' ? 'required' : '' ?>
                                    class="field-control"
                                >
                            </div>
                        </div>

                        <!-- MODE 2 & 3: DATE RANGE -->
                        <div id="mode_range_fields" class="<?= $activeScheduleMode !== 'single_day' ? '' : 'is-hidden' ?>">
                            <div class="schedule-date-pair">
                                <div class="field-group">
                                    <label for="start_date" class="field-label">Range Start Date *</label>
                                    <input
                                        type="date"
                                        id="start_date"
                                        name="start_date"
                                        value="<?= htmlspecialchars($_POST['start_date'] ?? date('Y-m-d')) ?>"
                                        <?= $activeScheduleMode !== 'single_day' ? 'required' : '' ?>
                                        class="field-control"
                                    >
                                </div>

                                <div class="field-group">
                                    <label for="end_date" class="field-label">Range End Date *</label>
                                    <input
                                        type="date"
                                        id="end_date"
                                        name="end_date"
                                        value="<?= htmlspecialchars($_POST['end_date'] ?? date('Y-m-d', strtotime('+13 days'))) ?>"
                                        <?= $activeScheduleMode !== 'single_day' ? 'required' : '' ?>
                                        class="field-control"
                                    >
                                </div>
                            </div>

                            <!-- MODE 3 ONLY: DAYS OF WEEK SELECTION -->
                            <div class="field-group <?= $activeScheduleMode === 'range_days' ? '' : 'is-hidden' ?>" id="mode_days_of_week_field">
                                <span class="field-label">Days of Week *</span>
                                <div class="day-pills-grid">
                                    <?php
                                    $postedDays = isset($_POST['working_days'])
                                        ? array_map('intval', (array)$_POST['working_days'])
                                        : [1, 2, 3, 4, 5];
                                    foreach ($daysOfWeek as $isoNum => $shortName):
                                        $isDayChecked = in_array($isoNum, $postedDays, true);
                                    ?>
                                        <label class="day-pill <?= $isDayChecked ? 'is-checked' : '' ?>">
                                            <input type="checkbox" name="working_days[]" value="<?= $isoNum ?>" <?= $isDayChecked ? 'checked' : '' ?> onchange="styleDayBox(this)">
                                            <span><?= $shortName ?></span>
                                        </label>
                                    <?php endforeach; ?>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>

                <div class="schedule-form-bottom">
                    <div class="field-group schedule-tpl-col">
                        <label for="shift_template_id" class="field-label">Shift Template (Optional)</label>
                        <select id="shift_template_id" name="shift_template_id" onchange="applyTemplate(this)" class="field-control">
                            <option value="" data-start="" data-end="">-- Custom Shift Hours --</option>
                            <?php foreach ($shiftTemplates as $tpl): ?>
                                <option value="<?= $tpl['shift_template_id'] ?>"
                                        data-start="<?= date('H:i', strtotime($tpl['default_start_time'])) ?>"
                                        data-end="<?= date('H:i', strtotime($tpl['default_end_time'])) ?>">
                                    <?= htmlspecialchars($tpl['template_name']) ?> (<?= date('g:i A', strtotime($tpl['default_start_time'])) ?> &ndash; <?= date('g:i A', strtotime($tpl['default_end_time'])) ?>)
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>

                    <div class="field-group schedule-time-col">
                        <label for="start_time" class="field-label">Start Time *</label>
                        <input type="time" id="start_time" name="start_time" required value="08:00" class="field-control">
                    </div>

                    <div class="field-group schedule-time-col">
                        <label for="end_time" class="field-label">End Time *</label>
                        <input type="time" id="end_time" name="end_time" required value="17:00" class="field-control">
                    </div>

                    <div class="field-group schedule-loc-col">
                        <label for="location_select" class="field-label">Location *</label>
                        <select id="location_select" name="location_select" onchange="toggleCustomLocation(this.value)" required class="field-control">
                            <option value="">-- Select Location --</option>
                            <?php foreach ($activeLocations as $loc): ?>
                                <option value="<?= htmlspecialchars($loc['location_name']) ?>">
                                    <?= htmlspecialchars($loc['location_name']) ?>
                                </option>
                            <?php endforeach; ?>
                            <option value="CUSTOM">-- Other / Custom Location --</option>
                        </select>
                    </div>
                </div>

                <div class="field-group schedule-custom-loc" id="custom_location_wrapper">
                    <label for="custom_location" class="field-label">Custom Location Name *</label>
                    <input type="text" id="custom_location" name="custom_location" placeholder="e.g. Remote / Client Site" class="field-control">
                </div>

                <div class="schedule-submit-row">
                    <button type="submit" class="btn" id="schedule_submit_btn">Schedule Shifts</button>
                </div>
            </form>
        </div>
    <?php endif; ?>

    <!-- WEEKLY ROSTER GRID -->
    <div class="roster-grid">
        <?php
        for ($i = 0; $i < 7; $i++):
            $currentDayObj = clone $startDateObj;
            $currentDayObj->modify("+$i day");
            $dayDateStr  = $currentDayObj->format('Y-m-d');
            $dayName     = $currentDayObj->format('l');
            $dayDisplay  = $currentDayObj->format('M j');
            $isToday     = ($dayDateStr === date('Y-m-d'));
            $dayShifts   = $shiftsByDay[$dayDateStr] ?? [];
            $dayHolidays = $weekHolidaysByDay[$dayDateStr] ?? [];
        ?>
            <div class="card roster-day-card <?= $isToday ? 'roster-day-card--today' : '' ?> <?= !empty($dayHolidays) ? 'roster-day-card--holiday' : '' ?>">
                <div class="roster-day-head <?= $isToday ? 'roster-day-head--today' : '' ?>">
                    <div class="roster-day-title">
                        <strong><?= $dayName ?></strong>
                        <?php if ($isToday): ?>
                            <span class="pill-today">Today</span>
                        <?php endif; ?>
                    </div>
                    <span class="roster-day-date"><?= $dayDisplay ?></span>
                </div>

                <?php if (!empty($dayHolidays)): ?>
                    <div class="roster-holiday-banner">
                        <?php foreach ($dayHolidays as $hol): ?>
                            <div class="roster-holiday-item">
                                <span class="status-badge status-badge--info">Holiday</span>
                                <strong><?= htmlspecialchars((string)$hol['holiday_name']) ?></strong>
                                <?php if (!empty($hol['location_name'])): ?>
                                    <span class="roster-holiday-scope">(<?= htmlspecialchars((string)$hol['location_name']) ?>)</span>
                                <?php endif; ?>
                            </div>
                        <?php endforeach; ?>
                    </div>
                <?php endif; ?>

                <?php if (!empty($dayShifts)): ?>
                    <div class="roster-shift-list">
                        <?php foreach ($dayShifts as $s): ?>
                            <div class="roster-shift-item">
                                <div class="roster-shift-emp">
                                    <?= htmlspecialchars($s['first_name'] . ' ' . $s['last_name']) ?>
                                </div>

                                <div class="roster-shift-time">
                                    <?= date('g:i A', strtotime($s['start_time'])) ?> &ndash; <?= date('g:i A', strtotime($s['end_time'])) ?>
                                </div>

                                <div class="roster-shift-loc">
                                    <?= htmlspecialchars($s['location'] ?? 'Main Office') ?>
                                </div>

                                <?php if ($canManageSchedule): ?>
                                    <form method="POST" action="schedule.php?week=<?= $weekOffset ?>" class="roster-shift-remove-form" onsubmit="return confirm('Remove this shift assignment?');">
                                        <?= csrfField() ?>
                                        <input type="hidden" name="action" value="delete_shift">
                                        <input type="hidden" name="shift_id" value="<?= $s['shift_id'] ?>">
                                        <button type="submit" class="roster-remove-btn">Remove</button>
                                    </form>
                                <?php endif; ?>
                            </div>
                        <?php endforeach; ?>
                    </div>
                <?php elseif (empty($dayHolidays)): ?>
                    <div class="roster-empty">No shifts assigned.</div>
                <?php endif; ?>
            </div>
        <?php endfor; ?>
    </div>

</div>

<script>
function setScheduleMode(mode) {
    const modeInput = document.getElementById('schedule_mode');
    const singleFields = document.getElementById('mode_single_day_fields');
    const rangeFields = document.getElementById('mode_range_fields');
    const daysField = document.getElementById('mode_days_of_week_field');
    const singleDateInput = document.getElementById('single_date');
    const startDateInput = document.getElementById('start_date');
    const endDateInput = document.getElementById('end_date');
    const submitBtn = document.getElementById('schedule_submit_btn');

    if (modeInput) {
        modeInput.value = mode;
    }

    document.querySelectorAll('[data-mode-btn]').forEach(function (btn) {
        const isCurrent = btn.getAttribute('data-mode-btn') === mode;
        btn.classList.toggle('btn--secondary', !isCurrent);
        btn.setAttribute('aria-pressed', isCurrent ? 'true' : 'false');
    });

    const isSingle = mode === 'single_day';
    const hasDaysOfWeek = mode === 'range_days';

    if (singleFields) singleFields.classList.toggle('is-hidden', !isSingle);
    if (rangeFields) rangeFields.classList.toggle('is-hidden', isSingle);
    if (daysField) daysField.classList.toggle('is-hidden', !hasDaysOfWeek);

    if (singleDateInput) singleDateInput.required = isSingle;
    if (startDateInput) startDateInput.required = !isSingle;
    if (endDateInput) endDateInput.required = !isSingle;

    if (submitBtn) {
        if (mode === 'single_day') {
            submitBtn.textContent = 'Schedule Single Day';
        } else if (mode === 'date_range') {
            submitBtn.textContent = 'Schedule Date Range';
        } else {
            submitBtn.textContent = 'Schedule Selected Days in Range';
        }
    }
}

function validateScheduleForm() {
    if (!document.querySelector('.emp-select-checkbox:checked')) {
        alert('Please select at least one employee.');
        return false;
    }
    return true;
}

function applyTemplate(select) {
    const selectedOption = select.options[select.selectedIndex];
    const startTime = selectedOption.getAttribute('data-start');
    const endTime = selectedOption.getAttribute('data-end');

    if (startTime && endTime) {
        document.getElementById('start_time').value = startTime;
        document.getElementById('end_time').value = endTime;
    }
}

function toggleCustomLocation(value) {
    const customWrapper = document.getElementById('custom_location_wrapper');
    const customInput = document.getElementById('custom_location');
    if (!customWrapper || !customInput) return;

    if (value === 'CUSTOM') {
        customWrapper.classList.add('is-visible');
        customInput.required = true;
    } else {
        customWrapper.classList.remove('is-visible');
        customInput.required = false;
    }
}

function styleDayBox(checkbox) {
    const label = checkbox.closest('.day-pill');
    if (!label) return;
    label.classList.toggle('is-checked', checkbox.checked);
}

document.addEventListener('DOMContentLoaded', function () {
    const modeInput = document.getElementById('schedule_mode');
    if (modeInput) {
        setScheduleMode(modeInput.value);
    }

    const container = document.getElementById('employee_checkbox_list');
    if (!container) return;

    const boxes = Array.from(container.querySelectorAll('.emp-select-checkbox'));
    let lastClickedIndex = null;

    function syncRowState(checkbox) {
        const row = checkbox.closest('.emp-checkbox-row');
        if (row) {
            row.classList.toggle('is-checked', checkbox.checked);
        }
    }

    container.addEventListener('click', function (event) {
        const target = event.target;
        if (!target || !target.classList.contains('emp-select-checkbox')) return;

        const currentIndex = boxes.indexOf(target);
        if (currentIndex === -1) return;

        if (event.shiftKey && lastClickedIndex !== null) {
            const start = Math.min(lastClickedIndex, currentIndex);
            const end = Math.max(lastClickedIndex, currentIndex);
            const shouldCheck = target.checked;

            for (let i = start; i <= end; i++) {
                boxes[i].checked = shouldCheck;
                syncRowState(boxes[i]);
            }
        } else {
            syncRowState(target);
        }

        lastClickedIndex = currentIndex;
    });

    container.addEventListener('change', function (event) {
        const target = event.target;
        if (target && target.classList.contains('emp-select-checkbox')) {
            syncRowState(target);
        }
    });

    window.setAllEmployees = function (checked) {
        boxes.forEach(function (box) {
            box.checked = checked;
            syncRowState(box);
        });
        lastClickedIndex = null;
    };
});
</script>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>
