<?php
// public/admin_add_leave.php - Manager / Admin Manual Time-Off Entry Portal
require_once __DIR__ . '/../includes/auth.php';

requireLogin();

// Permission check
if (!hasRole('admin') && !hasRole('manager') && !hasRole('hr_specialist')) {
    http_response_code(403);
    $pageTitle = 'Access Denied';
    require_once __DIR__ . '/../includes/header.php';
    echo '<div class="alert-box alert-box--error"><strong>Access Denied:</strong> Manager privileges required.</div>';
    require_once __DIR__ . '/../includes/footer.php';
    exit;
}

// Load business hours configuration array
$bizConfigFile = __DIR__ . '/../config/business_hours.php';
if (file_exists($bizConfigFile)) {
    $businessHours = require $bizConfigFile;
} else {
    $businessHours = [
        'Monday'    => ['is_open' => true,  'open_time' => '08:00', 'close_time' => '17:00', 'break_duration' => 60],
        'Tuesday'   => ['is_open' => true,  'open_time' => '08:00', 'close_time' => '17:00', 'break_duration' => 60],
        'Wednesday' => ['is_open' => true,  'open_time' => '08:00', 'close_time' => '17:00', 'break_duration' => 60],
        'Thursday'  => ['is_open' => true,  'open_time' => '08:00', 'close_time' => '17:00', 'break_duration' => 60],
        'Friday'    => ['is_open' => true,  'open_time' => '08:00', 'close_time' => '17:00', 'break_duration' => 60],
        'Saturday'  => ['is_open' => false, 'open_time' => '09:00', 'close_time' => '14:00', 'break_duration' => 0],
        'Sunday'    => ['is_open' => false, 'open_time' => '09:00', 'close_time' => '14:00', 'break_duration' => 0],
    ];
}

/**
 * Calculates net business hours (operating hours minus daily unpaid break duration).
 */
function calculateBusinessHours($startDate, $endDate, $schedule) {
    $totalHours = 0.0;
    $current = strtotime($startDate);
    $last    = strtotime($endDate);

    while ($current <= $last) {
        $dayName = date('l', $current);

        if (!empty($schedule[$dayName]['is_open'])) {
            $open  = strtotime($schedule[$dayName]['open_time']);
            $close = strtotime($schedule[$dayName]['close_time']);
            $breakMins = (int)($schedule[$dayName]['break_duration'] ?? 0);

            if ($close > $open) {
                $grossHours = ($close - $open) / 3600;
                $netHours   = $grossHours - ($breakMins / 60);
                if ($netHours < 0) { $netHours = 0; }

                $totalHours += $netHours;
            }
        }
        $current = strtotime('+1 day', $current);
    }

    return $totalHours;
}

$error   = '';
$success = '';

// Handle Manual Time Off Entry Submission
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verifyCsrf();

    $employeeId      = filter_input(INPUT_POST, 'employee_id', FILTER_VALIDATE_INT);
    $leaveTypeId     = filter_input(INPUT_POST, 'leave_type_id', FILTER_VALIDATE_INT);
    $startDate       = $_POST['start_date'] ?? '';
    $endDate         = $_POST['end_date'] ?? '';
    $calculationMode = $_POST['calculation_mode'] ?? 'auto';
    $manualHours     = (float)($_POST['manual_hours'] ?? 0);
    $reason          = trim($_POST['reason'] ?? '');
    $approvalStatus  = $_POST['approval_status'] ?? 'approved';

    if (!$employeeId || !$leaveTypeId || empty($startDate) || empty($endDate)) {
        $error = 'Please select an employee, leave category, and valid date range.';
    } elseif (strtotime($endDate) < strtotime($startDate)) {
        $error = 'End date cannot be earlier than start date.';
    } else {
        // Calculate total hours
        if ($calculationMode === 'auto') {
            $totalHours = calculateBusinessHours($startDate, $endDate, $businessHours);
        } else {
            $totalHours = $manualHours;
        }

        if ($totalHours <= 0) {
            $error = 'Total hours must be greater than 0.';
        } else {
            try {
                $pdo->beginTransaction();

                $isApproved    = ($approvalStatus === 'approved');
                $status        = $isApproved ? 'approved' : 'pending';
                $removedShifts = 0;

                $stmt = $pdo->prepare('
                    INSERT INTO leave_requests (employee_id, leave_type_id, start_date, end_date, total_hours, reason, status)
                    VALUES (:emp_id, :type_id, :start_date, :end_date, :hours, :reason, :status)
                ');
                $stmt->execute([
                    'emp_id'     => $employeeId,
                    'type_id'    => $leaveTypeId,
                    'start_date' => $startDate,
                    'end_date'   => $endDate,
                    'hours'      => $totalHours,
                    'reason'     => $reason,
                    'status'     => $status
                ]);
                $newRequestId = $pdo->lastInsertId();

                // If approved immediately, deduct from employee balance and remove overlapping shifts from roster
                if ($isApproved) {
                    $year = (int)date('Y', strtotime($startDate));
                    $updStmt = $pdo->prepare('
                        UPDATE leave_balances
                        SET used_hours = used_hours + :hours
                        WHERE employee_id = :emp_id AND leave_type_id = :type_id AND fiscal_year = :year
                    ');
                    $updStmt->execute([
                        'hours'   => $totalHours,
                        'emp_id'  => $employeeId,
                        'type_id' => $leaveTypeId,
                        'year'    => $year
                    ]);

                    $removeShiftsStmt = $pdo->prepare('
                        DELETE FROM shift_assignments
                        WHERE employee_id = :emp_id
                          AND shift_date BETWEEN :start_date AND :end_date
                    ');
                    $removeShiftsStmt->execute([
                        'emp_id'     => $employeeId,
                        'start_date' => $startDate,
                        'end_date'   => $endDate
                    ]);
                    $removedShifts = $removeShiftsStmt->rowCount();
                }

                $pdo->commit();

                logAudit(
                    $pdo,
                    'leave.manual_added',
                    'leave_request',
                    $newRequestId,
                    'Manually logged ' . $totalHours . 'h (' . $status . ') time off for employee #' . $employeeId . ' (' . $startDate . ' to ' . $endDate . ')',
                    null,
                    [
                        'request_id'       => (int)$newRequestId,
                        'employee_id'      => $employeeId,
                        'leave_type_id'    => $leaveTypeId,
                        'start_date'       => $startDate,
                        'end_date'         => $endDate,
                        'total_hours'      => $totalHours,
                        'calculation_mode' => $calculationMode,
                        'status'           => $status,
                        'removed_shifts'   => $removedShifts,
                        'reason'           => $reason !== '' ? $reason : null,
                    ]
                );

                $success = "Time off entry logged successfully ({$totalHours} net hours assigned).";
                if ($isApproved && $removedShifts > 0) {
                    $success .= " Removed {$removedShifts} conflicting shift(s) from the roster.";
                }
            } catch (Exception $e) {
                if ($pdo->inTransaction()) { $pdo->rollBack(); }
                $error = 'Failed to create time off entry: ' . $e->getMessage();
            }
        }
    }
}

// Fetch Active Employees
$employees = $pdo->query('
    SELECT e.employee_id, e.first_name, e.last_name, d.department_name
    FROM employees e
    LEFT JOIN departments d ON e.department_id = d.department_id
    WHERE e.employment_status = "active"
    ORDER BY e.last_name ASC, e.first_name ASC
')->fetchAll();

// Fetch Leave Types
$leaveTypes = $pdo->query('SELECT * FROM leave_types ORDER BY type_name ASC')->fetchAll();

$pageTitle = 'Add Employee Time Off';
require_once __DIR__ . '/../includes/header.php';
?>

<div class="admin-leave-page">
    <div class="page-header">
        <div>
            <h2>Add Employee Time Off</h2>
            <p class="page-subtitle">Manually record PTO, sick leave, or administrative absences for staff members.</p>
        </div>
    </div>

    <?php if ($error): ?>
        <div class="alert-box alert-box--error"><?= htmlspecialchars($error) ?></div>
    <?php endif; ?>
    <?php if ($success): ?>
        <div class="alert-box alert-box--success"><?= htmlspecialchars($success) ?></div>
    <?php endif; ?>

    <div class="card">
        <div class="card-head">
            <h3>Time Off Entry Details</h3>
        </div>

        <form method="POST" action="admin_add_leave.php" class="leave-form-stack">
            <?= csrfField() ?>

            <div class="leave-two-col">
                <div class="field-group">
                    <label for="employee_id" class="field-label">Select Employee *</label>
                    <select id="employee_id" name="employee_id" required class="field-control">
                        <option value="">-- Choose Staff Member --</option>
                        <?php foreach ($employees as $emp): ?>
                            <option value="<?= $emp['employee_id'] ?>">
                                <?= htmlspecialchars($emp['last_name'] . ', ' . $emp['first_name']) ?> (<?= htmlspecialchars($emp['department_name'] ?? 'Unassigned') ?>)
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <div class="field-group">
                    <label for="leave_type_id" class="field-label">Leave Category *</label>
                    <select id="leave_type_id" name="leave_type_id" required class="field-control">
                        <option value="">-- Select Type --</option>
                        <?php foreach ($leaveTypes as $lt): ?>
                            <option value="<?= $lt['leave_type_id'] ?>"><?= htmlspecialchars($lt['type_name']) ?> <?= $lt['is_paid'] ? '(Paid)' : '(Unpaid)' ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
            </div>

            <div class="leave-two-col">
                <div class="field-group">
                    <label for="start_date" class="field-label">Start Date *</label>
                    <input type="date" id="start_date" name="start_date" required onchange="calculateHoursPreview()" class="field-control">
                </div>
                <div class="field-group">
                    <label for="end_date" class="field-label">End Date *</label>
                    <input type="date" id="end_date" name="end_date" required onchange="calculateHoursPreview()" class="field-control">
                </div>
            </div>

            <!-- STYLED TOGGLE 1: HOURS CALCULATION METHOD -->
            <div class="field-group">
                <span class="field-label">Hours Calculation Method *</span>

                <div class="choice-card-grid">
                    <label class="choice-card" id="label_calc_auto">
                        <input type="radio" name="calculation_mode" value="auto" checked onchange="toggleHoursMode()">
                        <span class="choice-card-body">
                            <strong class="choice-card-title">Auto-Calculate from Business Schedule</strong>
                            <span class="choice-card-desc">Automatically computes net hours based on daily company operating hours minus lunch break.</span>
                        </span>
                    </label>

                    <label class="choice-card" id="label_calc_manual">
                        <input type="radio" name="calculation_mode" value="manual" onchange="toggleHoursMode()">
                        <span class="choice-card-body">
                            <strong class="choice-card-title">Manual Hours Override</strong>
                            <span class="choice-card-desc">Enter a specific total hour amount manually for custom, partial, or flexible shift absences.</span>
                        </span>
                    </label>
                </div>
            </div>

            <!-- DYNAMIC HOURS OUTPUT / INPUT CONTAINER -->
            <div class="hours-preview-box">
                <div id="auto_preview_box">
                    <span class="hours-preview-label">Calculated Working Hours</span>
                    <div id="hours_preview" class="hours-preview-value">0.0 hrs</div>
                    <p class="hours-preview-note">Includes configured operating hours minus unpaid meal breaks.</p>
                </div>

                <div id="manual_hours_box" class="manual-hours-field">
                    <label for="manual_hours" class="field-label">Specify Total Hours *</label>
                    <input type="number" step="0.5" min="0.5" id="manual_hours" name="manual_hours" value="8.0" class="field-control">
                </div>
            </div>

            <!-- STYLED TOGGLE 2: APPROVAL DISPOSITION -->
            <div class="field-group">
                <span class="field-label">Approval &amp; Ledger Disposition *</span>

                <div class="choice-card-grid">
                    <label class="choice-card" id="label_app_instant">
                        <input type="radio" name="approval_status" value="approved" checked onchange="updateRadioStyles()">
                        <span class="choice-card-body">
                            <strong class="choice-card-title">Immediate Approval &amp; Balance Deduction</strong>
                            <span class="choice-card-desc">Approve immediately and automatically deduct hours from employee's leave balance ledger.</span>
                        </span>
                    </label>

                    <label class="choice-card" id="label_app_pending">
                        <input type="radio" name="approval_status" value="pending" onchange="updateRadioStyles()">
                        <span class="choice-card-body">
                            <strong class="choice-card-title">Submit to Pending Approval Queue</strong>
                            <span class="choice-card-desc">Place in the supervisor review queue without altering employee balances until formal approval.</span>
                        </span>
                    </label>
                </div>
            </div>

            <div class="field-group">
                <label for="reason" class="field-label">Reason / Manager Audit Notes</label>
                <textarea id="reason" name="reason" rows="3" placeholder="Optional notes for payroll, HR, or audit log..." class="field-control field-textarea"></textarea>
            </div>

            <button type="submit" class="btn btn--full">Save Employee Time Off</button>
        </form>
    </div>
</div>

<script>
const businessSchedule = <?= json_encode($businessHours) ?>;

function updateRadioStyles() {
    const calcAuto   = document.querySelector('input[name="calculation_mode"][value="auto"]').checked;
    const appInstant = document.querySelector('input[name="approval_status"][value="approved"]').checked;

    document.getElementById('label_calc_auto').classList.toggle('is-selected', calcAuto);
    document.getElementById('label_calc_manual').classList.toggle('is-selected', !calcAuto);
    document.getElementById('label_app_instant').classList.toggle('is-selected', appInstant);
    document.getElementById('label_app_pending').classList.toggle('is-selected', !appInstant);
}

function toggleHoursMode() {
    const calcAuto = document.querySelector('input[name="calculation_mode"][value="auto"]').checked;
    document.getElementById('auto_preview_box').classList.toggle('is-hidden', !calcAuto);
    document.getElementById('manual_hours_box').classList.toggle('is-visible', !calcAuto);
    updateRadioStyles();
}

function calculateHoursPreview() {
    const startVal = document.getElementById('start_date').value;
    const endVal   = document.getElementById('end_date').value;
    const preview  = document.getElementById('hours_preview');

    if (!startVal || !endVal) {
        preview.textContent = '0.0 hrs';
        return;
    }

    let start = new Date(startVal + 'T00:00:00');
    let end   = new Date(endVal + 'T00:00:00');

    if (end < start) {
        preview.textContent = '0.0 hrs';
        return;
    }

    let totalHours = 0;
    let days = ['Sunday', 'Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday'];
    let cur = new Date(start);

    while (cur <= end) {
        let dayName = days[cur.getDay()];
        let sched = businessSchedule[dayName];

        if (sched && sched.is_open) {
            let [openH, openM]   = sched.open_time.split(':').map(Number);
            let [closeH, closeM] = sched.close_time.split(':').map(Number);
            let breakMins        = parseInt(sched.break_duration || 0, 10);

            let openMinutes  = openH * 60 + openM;
            let closeMinutes = closeH * 60 + closeM;

            if (closeMinutes > openMinutes) {
                let grossMins = closeMinutes - openMinutes;
                let netMins   = grossMins - breakMins;
                if (netMins < 0) netMins = 0;

                totalHours += netMins / 60;
            }
        }
        cur.setDate(cur.getDate() + 1);
    }

    preview.textContent = totalHours.toFixed(1) + ' hrs';
}

// Initial style sync
updateRadioStyles();
</script>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>
