<?php
// public/time_clock.php - Employee Self-Service Time Clock & Attendance Log
require_once __DIR__ . '/../includes/auth.php';

requireLogin();

$userId     = $_SESSION['user_id'] ?? null;
$employeeId = $_SESSION['employee_id'] ?? null;

if (!$employeeId && $userId) {
    $findEmp = $pdo->prepare('SELECT employee_id FROM employees WHERE user_id = :user_id LIMIT 1');
    $findEmp->execute(['user_id' => $userId]);
    if ($empRow = $findEmp->fetch()) {
        $employeeId = (int)$empRow['employee_id'];
        $_SESSION['employee_id'] = $employeeId;
    }
}

if (!$employeeId) {
    http_response_code(403);
    $pageTitle = 'Time Clock';
    require_once __DIR__ . '/../includes/header.php';
    echo '<div class="alert-box alert-box--error"><strong>Access Denied:</strong> No employee profile is linked to your account.</div>';
    require_once __DIR__ . '/../includes/footer.php';
    exit;
}

$error   = '';
$success = '';

// Fetch active open session (clocked_in or on_break) if one exists
$activeStmt = $pdo->prepare('
    SELECT *
    FROM time_attendance_logs
    WHERE employee_id = :emp_id
      AND clock_out IS NULL
    ORDER BY clock_in DESC
    LIMIT 1
');
$activeStmt->execute(['emp_id' => $employeeId]);
$activeLog = $activeStmt->fetch(PDO::FETCH_ASSOC) ?: null;

// Handle Clock In / Start Break / End Break / Clock Out
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verifyCsrf();

    $action = $_POST['action'] ?? '';
    $nowSql = date('Y-m-d H:i:s');
    $today  = date('Y-m-d');

    try {
        if ($action === 'clock_in') {
            if ($activeLog) {
                $error = 'You already have an active time clock session.';
            } else {
                $shiftStmt = $pdo->prepare('
                    SELECT shift_id
                    FROM shift_assignments
                    WHERE employee_id = :emp_id AND shift_date = :shift_date
                    ORDER BY start_time ASC
                    LIMIT 1
                ');
                $shiftStmt->execute([
                    'emp_id'     => $employeeId,
                    'shift_date' => $today,
                ]);
                $matchedShiftId = $shiftStmt->fetchColumn() ?: null;

                $insertStmt = $pdo->prepare('
                    INSERT INTO time_attendance_logs
                        (employee_id, shift_id, clock_in, break_duration_minutes, total_hours_worked, overtime_hours, log_status)
                    VALUES
                        (:emp_id, :shift_id, :clock_in, 0, NULL, 0.00, "clocked_in")
                ');
                $insertStmt->execute([
                    'emp_id'   => $employeeId,
                    'shift_id' => $matchedShiftId,
                    'clock_in' => $nowSql,
                ]);
                $newLogId = (int)$pdo->lastInsertId();

                logAudit(
                    $pdo,
                    'attendance.clock_in',
                    'time_attendance_log',
                    $newLogId,
                    'Employee #' . $employeeId . ' clocked in at ' . $nowSql,
                    null,
                    [
                        'log_id'      => $newLogId,
                        'employee_id' => (int)$employeeId,
                        'shift_id'    => $matchedShiftId ? (int)$matchedShiftId : null,
                        'clock_in'    => $nowSql,
                        'log_status'  => 'clocked_in',
                    ]
                );

                $success = 'Clocked in at ' . date('g:i A', strtotime($nowSql)) . '.';
            }
        } elseif ($action === 'start_break') {
            if (!$activeLog || ($activeLog['log_status'] ?? '') !== 'clocked_in') {
                $error = 'You must be clocked in to start a break.';
            } else {
                $updBreak = $pdo->prepare('
                    UPDATE time_attendance_logs
                    SET log_status = "on_break"
                    WHERE log_id = :log_id AND employee_id = :emp_id AND clock_out IS NULL
                ');
                $updBreak->execute([
                    'log_id' => $activeLog['log_id'],
                    'emp_id' => $employeeId,
                ]);

                logAudit(
                    $pdo,
                    'attendance.break_start',
                    'time_attendance_log',
                    (int)$activeLog['log_id'],
                    'Employee #' . $employeeId . ' started break at ' . $nowSql,
                    ['log_status' => $activeLog['log_status']],
                    ['log_status' => 'on_break', 'break_started_at' => $nowSql]
                );

                $success = 'Break started at ' . date('g:i A', strtotime($nowSql)) . '.';
            }
        } elseif ($action === 'end_break') {
            if (!$activeLog || ($activeLog['log_status'] ?? '') !== 'on_break') {
                $error = 'You are not currently on break.';
            } else {
                // Estimate break minutes from notes/timestamps if stored, otherwise add 15 mins default or keep accumulated
                $addedMins = 15;
                $clockInTs = strtotime((string)$activeLog['clock_in']);
                $nowTs     = strtotime($nowSql);
                if ($clockInTs && $nowTs > $clockInTs) {
                    $existingBreak = (int)($activeLog['break_duration_minutes'] ?? 0);
                    $maxReasonable = max(0, (int)floor(($nowTs - $clockInTs) / 60) - $existingBreak);
                    $addedMins = min(30, $maxReasonable);
                }

                $newBreakMins = (int)($activeLog['break_duration_minutes'] ?? 0) + $addedMins;

                $updResume = $pdo->prepare('
                    UPDATE time_attendance_logs
                    SET log_status = "clocked_in", break_duration_minutes = :break_mins
                    WHERE log_id = :log_id AND employee_id = :emp_id AND clock_out IS NULL
                ');
                $updResume->execute([
                    'break_mins' => $newBreakMins,
                    'log_id'     => $activeLog['log_id'],
                    'emp_id'     => $employeeId,
                ]);

                logAudit(
                    $pdo,
                    'attendance.break_end',
                    'time_attendance_log',
                    (int)$activeLog['log_id'],
                    'Employee #' . $employeeId . ' ended break at ' . $nowSql,
                    ['log_status' => 'on_break'],
                    ['log_status' => 'clocked_in', 'break_duration_minutes' => $newBreakMins]
                );

                $success = 'Break ended at ' . date('g:i A', strtotime($nowSql)) . '. Welcome back!';
            }
        } elseif ($action === 'clock_out') {
            if (!$activeLog) {
                $error = 'No active shift found to clock out of.';
            } else {
                $clockInTs   = strtotime((string)$activeLog['clock_in']);
                $clockOutTs  = strtotime($nowSql);
                $breakMins   = (int)($activeLog['break_duration_minutes'] ?? 0);
                $netSeconds  = max(0, ($clockOutTs - $clockInTs) - ($breakMins * 60));
                $totalHours  = round($netSeconds / 3600, 2);
                $overtimeHrs = ($totalHours > 8.0) ? round($totalHours - 8.0, 2) : 0.00;

                $updOut = $pdo->prepare('
                    UPDATE time_attendance_logs
                    SET clock_out = :clock_out,
                        break_duration_minutes = :break_mins,
                        total_hours_worked = :total_hours,
                        overtime_hours = :overtime,
                        log_status = "clocked_out"
                    WHERE log_id = :log_id AND employee_id = :emp_id AND clock_out IS NULL
                ');
                $updOut->execute([
                    'clock_out'   => $nowSql,
                    'break_mins'  => $breakMins,
                    'total_hours' => $totalHours,
                    'overtime'    => $overtimeHrs,
                    'log_id'      => $activeLog['log_id'],
                    'emp_id'      => $employeeId,
                ]);

                logAudit(
                    $pdo,
                    'attendance.clock_out',
                    'time_attendance_log',
                    (int)$activeLog['log_id'],
                    'Employee #' . $employeeId . ' clocked out at ' . $nowSql . ' (' . $totalHours . ' hrs)',
                    ['log_status' => $activeLog['log_status'], 'clock_out' => null],
                    [
                        'log_status'         => 'clocked_out',
                        'clock_out'          => $nowSql,
                        'total_hours_worked' => $totalHours,
                        'overtime_hours'     => $overtimeHrs,
                    ]
                );

                $success = 'Clocked out at ' . date('g:i A', strtotime($nowSql)) . ' (' . number_format($totalHours, 2) . ' hrs logged).';
            }
        }

        // Refresh active session after action
        $activeStmt->execute(['emp_id' => $employeeId]);
        $activeLog = $activeStmt->fetch(PDO::FETCH_ASSOC) ?: null;
    } catch (Exception $e) {
        $error = 'Unable to record time punch: ' . $e->getMessage();
    }
}

// Fetch Today's Scheduled Shift
$todayStr = date('Y-m-d');
$todayShiftStmt = $pdo->prepare('
    SELECT sa.*, st.template_name
    FROM shift_assignments sa
    LEFT JOIN shift_templates st ON sa.shift_template_id = st.shift_template_id
    WHERE sa.employee_id = :emp_id AND sa.shift_date = :shift_date
    ORDER BY sa.start_time ASC
    LIMIT 1
');
$todayShiftStmt->execute([
    'emp_id'     => $employeeId,
    'shift_date' => $todayStr,
]);
$todayShift = $todayShiftStmt->fetch(PDO::FETCH_ASSOC) ?: null;

// Fetch Recent Recorded Attendance Logs
$historyStmt = $pdo->prepare('
    SELECT *
    FROM time_attendance_logs
    WHERE employee_id = :emp_id
    ORDER BY clock_in DESC
    LIMIT 25
');
$historyStmt->execute(['emp_id' => $employeeId]);
$recordedLogs = $historyStmt->fetchAll(PDO::FETCH_ASSOC);

$currentStatus = $activeLog['log_status'] ?? 'clocked_out';
$statusLabel   = 'Clocked Out';
$statusClass   = 'clock-status-value--out';
if ($currentStatus === 'clocked_in') {
    $statusLabel = 'Clocked In';
    $statusClass = 'clock-status-value--in';
} elseif ($currentStatus === 'on_break') {
    $statusLabel = 'On Break';
    $statusClass = 'clock-status-value--break';
}

$pageTitle = 'Time Clock';
require_once __DIR__ . '/../includes/header.php';
?>

<div class="clock-page">
    <div class="page-header">
        <div>
            <h2>Time Clock</h2>
            <p class="page-subtitle">Record your shifts, breaks, and daily attendance punches.</p>
        </div>
    </div>

    <?php if ($error): ?>
        <div class="alert-box alert-box--error"><?= htmlspecialchars($error) ?></div>
    <?php endif; ?>
    <?php if ($success): ?>
        <div class="alert-box alert-box--success"><?= htmlspecialchars($success) ?></div>
    <?php endif; ?>

    <div class="clock-layout">
        <!-- LEFT: LIVE CLOCK & PUNCH CONTROLS -->
        <div class="card">
            <div class="clock-readout">
                <div class="clock-readout-label">Current Local Time</div>
                <div id="live_clock_time" class="clock-readout-time"><?= date('g:i:s A') ?></div>
                <div id="live_clock_date" class="clock-readout-date"><?= date('l, F j, Y') ?></div>

                <div class="clock-status-box">
                    <div class="clock-status-label">Current Status</div>
                    <div class="clock-status-value <?= $statusClass ?>"><?= $statusLabel ?></div>
                    <?php if ($activeLog): ?>
                        <div class="clock-status-detail">
                            Started <?= date('M j, g:i A', strtotime((string)$activeLog['clock_in'])) ?>
                        </div>
                    <?php endif; ?>
                </div>
            </div>

            <form method="POST" action="time_clock.php" class="clock-btn-stack">
                <?= csrfField() ?>

                <?php if (!$activeLog): ?>
                    <button type="submit" name="action" value="clock_in" class="punch-btn punch-btn--in">
                        Clock In
                    </button>
                <?php elseif ($currentStatus === 'clocked_in'): ?>
                    <button type="submit" name="action" value="start_break" class="punch-btn punch-btn--break-start">
                        Start Break
                    </button>
                    <button type="submit" name="action" value="clock_out" class="punch-btn punch-btn--out">
                        Clock Out
                    </button>
                <?php elseif ($currentStatus === 'on_break'): ?>
                    <button type="submit" name="action" value="end_break" class="punch-btn punch-btn--break-end">
                        End Break
                    </button>
                    <button type="submit" name="action" value="clock_out" class="punch-btn punch-btn--out">
                        Clock Out
                    </button>
                <?php endif; ?>
            </form>

            <div class="clock-shift-banner">
                <strong>Today&rsquo;s Scheduled Shift</strong>
                <?php if ($todayShift): ?>
                    <?= htmlspecialchars($todayShift['template_name'] ?? 'Shift') ?> &bull;
                    <?= date('g:i A', strtotime((string)$todayShift['start_time'])) ?> &ndash; <?= date('g:i A', strtotime((string)$todayShift['end_time'])) ?>
                    <?php if (!empty($todayShift['location'])): ?>
                        (<?= htmlspecialchars((string)$todayShift['location']) ?>)
                    <?php endif; ?>
                <?php else: ?>
                    No shift scheduled for today.
                <?php endif; ?>
            </div>
        </div>

        <!-- RIGHT: RECORDED TIMES (CARD VIEW ON MOBILE, TABLE ON DESKTOP) -->
        <div class="card">
            <div class="card-head">
                <h3>Recorded Times</h3>
                <span class="record-count-pill"><?= count($recordedLogs) ?> entries</span>
            </div>

            <?php if (!empty($recordedLogs)): ?>
                <div class="table-responsive mobile-card-table-wrap">
                    <table class="mobile-card-table">
                        <thead>
                            <tr>
                                <th>Date</th>
                                <th>Clock In</th>
                                <th>Clock Out</th>
                                <th>Break</th>
                                <th>Total Hours</th>
                                <th>Overtime</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($recordedLogs as $entry):
                                $inTs   = strtotime((string)$entry['clock_in']);
                                $outVal = $entry['clock_out'] ?? null;
                                $status = (string)($entry['log_status'] ?? '');
                            ?>
                                <tr>
                                    <td data-label="Date" class="mobile-card-primary">
                                        <strong><?= date('M j, Y', $inTs) ?></strong>
                                    </td>
                                    <td data-label="Clock In"><?= date('g:i A', $inTs) ?></td>
                                    <td data-label="Clock Out">
                                        <?php if ($outVal): ?>
                                            <?= date('g:i A', strtotime((string)$outVal)) ?>
                                        <?php elseif ($status === 'on_break'): ?>
                                            <span class="status-badge status-badge--warn">On Break</span>
                                        <?php else: ?>
                                            <span class="log-active-label">Active</span>
                                        <?php endif; ?>
                                    </td>
                                    <td data-label="Break"><?= (int)($entry['break_duration_minutes'] ?? 0) ?>m</td>
                                    <td data-label="Total Hours" class="mobile-card-accent">
                                        <?php if ($entry['total_hours_worked'] !== null): ?>
                                            <strong><?= number_format((float)$entry['total_hours_worked'], 2) ?> hrs</strong>
                                        <?php else: ?>
                                            <span class="log-dash">&mdash;</span>
                                        <?php endif; ?>
                                    </td>
                                    <td data-label="Overtime">
                                        <?php $ot = (float)($entry['overtime_hours'] ?? 0); ?>
                                        <?php if ($ot > 0): ?>
                                            <span class="ot-highlight"><?= number_format($ot, 2) ?> hrs</span>
                                        <?php else: ?>
                                            <span class="log-dash">0.00</span>
                                        <?php endif; ?>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php else: ?>
                <p class="empty-state">No recorded times yet.</p>
            <?php endif; ?>
        </div>
    </div>
</div>

<script>
(function () {
    const timeEl = document.getElementById('live_clock_time');
    const dateEl = document.getElementById('live_clock_date');
    if (!timeEl || !dateEl) return;

    function tickClock() {
        const now = new Date();
        timeEl.textContent = now.toLocaleTimeString([], {
            hour: 'numeric',
            minute: '2-digit',
            second: '2-digit'
        });
        dateEl.textContent = now.toLocaleDateString([], {
            weekday: 'long',
            month: 'long',
            day: 'numeric',
            year: 'numeric'
        });
    }

    tickClock();
    setInterval(tickClock, 1000);
})();
</script>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>
