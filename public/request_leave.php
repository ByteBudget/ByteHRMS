<?php
// public/request_leave.php - Self-Service Leave Request with Net Business Hours Calculation
require_once __DIR__ . '/../includes/auth.php';

requireLogin();

$employeeId = $_SESSION['employee_id'] ?? null;

if (!$employeeId) {
    http_response_code(403);
    $pageTitle = 'Access Denied';
    require_once __DIR__ . '/../includes/header.php';
    echo '<div class="alert-box alert-box--error"><strong>Access Denied:</strong> No employee record associated with your account.</div>';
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
 * Calculates net business hours requested (gross operating hours minus unpaid break duration).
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
                // Gross operating hours minus break duration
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

$error = '';
$success = '';

// Handle Leave Request Submission
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verifyCsrf();

    $leaveTypeId = filter_input(INPUT_POST, 'leave_type_id', FILTER_VALIDATE_INT);
    $startDate   = $_POST['start_date'] ?? '';
    $endDate     = $_POST['end_date'] ?? '';
    $reason      = trim($_POST['reason'] ?? '');

    if (!$leaveTypeId || empty($startDate) || empty($endDate)) {
        $error = 'Please select a leave category and valid date range.';
    } elseif (strtotime($endDate) < strtotime($startDate)) {
        $error = 'End date cannot be earlier than start date.';
    } else {
        $totalHours = calculateBusinessHours($startDate, $endDate, $businessHours);

        if ($totalHours <= 0) {
            $error = 'Selected date range falls entirely on non-operating business days/hours.';
        } else {
            try {
                $stmt = $pdo->prepare('
                    INSERT INTO leave_requests (employee_id, leave_type_id, start_date, end_date, total_hours, reason, status)
                    VALUES (:emp_id, :type_id, :start_date, :end_date, :hours, :reason, "pending")
                ');
                $stmt->execute([
                    'emp_id'     => $employeeId,
                    'type_id'    => $leaveTypeId,
                    'start_date' => $startDate,
                    'end_date'   => $endDate,
                    'hours'      => $totalHours,
                    'reason'     => $reason
                ]);
                $newRequestId = $pdo->lastInsertId();

                logAudit(
                    $pdo,
                    'leave.requested',
                    'leave_request',
                    $newRequestId,
                    'Submitted leave request #' . $newRequestId . ' for ' . $totalHours . 'h (' . $startDate . ' to ' . $endDate . ')',
                    null,
                    [
                        'request_id'    => (int)$newRequestId,
                        'employee_id'   => (int)$employeeId,
                        'leave_type_id' => $leaveTypeId,
                        'start_date'    => $startDate,
                        'end_date'      => $endDate,
                        'total_hours'   => $totalHours,
                        'status'        => 'pending',
                        'reason'        => $reason !== '' ? $reason : null,
                    ]
                );

                $success = "Your request for {$totalHours} working hours has been submitted!";
            } catch (Exception $e) {
                $error = 'Failed to submit request: ' . $e->getMessage();
            }
        }
    }
}

$leaveTypes = $pdo->query('SELECT * FROM leave_types ORDER BY type_name ASC')->fetchAll();

$currentYear = (int)date('Y');
$balStmt = $pdo->prepare('
    SELECT lb.*, lt.type_name, lt.is_paid
    FROM leave_balances lb
    JOIN leave_types lt ON lb.leave_type_id = lt.leave_type_id
    WHERE lb.employee_id = :emp_id AND lb.fiscal_year = :year
');
$balStmt->execute(['emp_id' => $employeeId, 'year' => $currentYear]);
$balances = $balStmt->fetchAll();

$reqStmt = $pdo->prepare('
    SELECT lr.*, lt.type_name
    FROM leave_requests lr
    JOIN leave_types lt ON lr.leave_type_id = lt.leave_type_id
    WHERE lr.employee_id = :emp_id
    ORDER BY lr.created_at DESC
');
$reqStmt->execute(['emp_id' => $employeeId]);
$myRequests = $reqStmt->fetchAll();

$pageTitle = 'Request Time Off';
require_once __DIR__ . '/../includes/header.php';
?>

<div class="leave-page">
    <div class="page-header">
        <div>
            <h2>Request Time Off</h2>
            <p class="page-subtitle">Submit time-off requests with automated net working hours calculation.</p>
        </div>
    </div>

    <?php if ($error): ?>
        <div class="alert-box alert-box--error"><?= htmlspecialchars($error) ?></div>
    <?php endif; ?>
    <?php if ($success): ?>
        <div class="alert-box alert-box--success"><?= htmlspecialchars($success) ?></div>
    <?php endif; ?>

    <!-- Balances View -->
    <div class="card">
        <div class="card-head">
            <h3>My Balances (<?= $currentYear ?>)</h3>
        </div>
        <?php if (!empty($balances)): ?>
            <div class="leave-balance-grid">
                <?php foreach ($balances as $b):
                    $rem = ($b['total_allocated'] + $b['carryover_hours']) - $b['used_hours'];
                ?>
                    <div class="leave-balance-tile">
                        <span class="leave-balance-cat"><?= htmlspecialchars($b['type_name']) ?></span>
                        <div class="leave-balance-num">
                            <?= number_format($rem, 1) ?>
                            <span class="leave-balance-unit">hrs left</span>
                        </div>
                        <span class="leave-balance-sub"><?= number_format($b['total_allocated'], 1) ?> allocated</span>
                    </div>
                <?php endforeach; ?>
            </div>
        <?php else: ?>
            <p class="empty-state">No balance records allocated for this fiscal year.</p>
        <?php endif; ?>
    </div>

    <div class="leave-request-layout">
        <!-- Request Form -->
        <div class="card">
            <div class="card-head">
                <h3>Submit New Request</h3>
            </div>
            <form method="POST" action="request_leave.php" class="leave-form-stack">
                <?= csrfField() ?>

                <div class="field-group">
                    <label for="leave_type_id" class="field-label">Time Off Type *</label>
                    <select id="leave_type_id" name="leave_type_id" required class="field-control">
                        <option value="">-- Select Type --</option>
                        <?php foreach ($leaveTypes as $lt): ?>
                            <option value="<?= $lt['leave_type_id'] ?>"><?= htmlspecialchars($lt['type_name']) ?> <?= $lt['is_paid'] ? '(Paid)' : '(Unpaid)' ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <div class="leave-date-row">
                    <div class="field-group">
                        <label for="start_date" class="field-label">Start Date *</label>
                        <input type="date" id="start_date" name="start_date" required min="<?= date('Y-m-d') ?>" onchange="calculateHoursPreview()" class="field-control">
                    </div>
                    <div class="field-group">
                        <label for="end_date" class="field-label">End Date *</label>
                        <input type="date" id="end_date" name="end_date" required min="<?= date('Y-m-d') ?>" onchange="calculateHoursPreview()" class="field-control">
                    </div>
                </div>

                <!-- Calculated Hours Output Preview -->
                <div class="hours-preview-box">
                    <span class="hours-preview-label">Calculated Working Hours</span>
                    <div id="hours_preview" class="hours-preview-value">0.0 hrs</div>
                    <p class="hours-preview-note">Computed automatically minus standard unpaid lunch breaks.</p>
                </div>

                <div class="field-group">
                    <label for="reason" class="field-label">Reason / Notes</label>
                    <textarea id="reason" name="reason" rows="3" placeholder="Optional notes for your manager..." class="field-control field-textarea"></textarea>
                </div>

                <button type="submit" class="btn btn--full">Submit Request</button>
            </form>
        </div>

        <!-- Request History Table -->
        <div class="card">
            <div class="card-head">
                <h3>My Request History</h3>
            </div>
            <div class="table-responsive mobile-card-table-wrap">
                <table class="mobile-card-table">
                    <thead>
                        <tr>
                            <th>Category</th>
                            <th>Dates</th>
                            <th>Hours</th>
                            <th>Status</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if (!empty($myRequests)): ?>
                            <?php foreach ($myRequests as $r):
                                $statusTone = 'status-badge--warn';
                                $statusLabel = 'Pending';
                                if ($r['status'] === 'approved') {
                                    $statusTone = 'status-badge--info';
                                    $statusLabel = 'Approved';
                                } elseif ($r['status'] === 'rejected') {
                                    $statusTone = 'status-badge--urgent';
                                    $statusLabel = 'Denied';
                                }
                            ?>
                                <tr>
                                    <td data-label="Category" class="mobile-card-primary">
                                        <strong><?= htmlspecialchars($r['type_name']) ?></strong>
                                    </td>
                                    <td data-label="Dates"><?= date('M j, Y', strtotime($r['start_date'])) ?> &ndash; <?= date('M j, Y', strtotime($r['end_date'])) ?></td>
                                    <td data-label="Hours" class="mobile-card-accent"><strong><?= number_format($r['total_hours'], 1) ?> hrs</strong></td>
                                    <td data-label="Status">
                                        <span class="status-badge <?= $statusTone ?>"><?= $statusLabel ?></span>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        <?php else: ?>
                            <tr>
                                <td colspan="4" class="empty-state">No previous time off requests found.</td>
                            </tr>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </div>
</div>

<script>
const businessSchedule = <?= json_encode($businessHours) ?>;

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
</script>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>
