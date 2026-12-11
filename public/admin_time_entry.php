<?php
// public/admin_time_entry.php - Manager/Admin Manual Time Entry & Removal Portal
require_once __DIR__ . '/../includes/auth.php';

requireLogin();

// Permission check
if (!hasRole('admin') && !hasRole('manager')) {
    http_response_code(403);
    $pageTitle = 'Access Denied';
    require_once __DIR__ . '/../includes/header.php';
    echo '<div class="alert-box alert-box--error"><strong>Access Denied:</strong> You do not have permission to manage timesheets.</div>';
    require_once __DIR__ . '/../includes/footer.php';
    exit;
}

/**
 * Neutralize spreadsheet formula prefixes (=, +, -, @) on exported CSV cells.
 */
function sanitizeTimeEntryCsvCell(string $value): string
{
    $trimmedStart = ltrim($value, " \t\r\n");
    if ($trimmedStart !== '' && in_array($trimmedStart[0], ['=', '+', '-', '@'], true)) {
        return "'" . $value;
    }
    return $value;
}

// Handle CSV Export before any HTML output
if (($_GET['export'] ?? '') === 'csv') {
    $exportStmt = $pdo->query('
        SELECT tal.*, e.first_name, e.last_name, d.department_name
        FROM time_attendance_logs tal
        JOIN employees e ON tal.employee_id = e.employee_id
        LEFT JOIN departments d ON e.department_id = d.department_id
        ORDER BY tal.clock_in DESC
    ');
    $exportLogs = $exportStmt->fetchAll(PDO::FETCH_ASSOC);

    if (function_exists('logAudit')) {
        try {
            logAudit(
                $pdo,
                'attendance.logs_exported',
                'time_attendance_log',
                null,
                'Exported ' . count($exportLogs) . ' attendance log record(s) to CSV',
                null,
                [
                    'format'    => 'csv',
                    'row_count' => count($exportLogs),
                ]
            );
        } catch (Throwable $auditEx) {
            error_log('Audit log failed in attendance CSV export: ' . $auditEx->getMessage());
        }
    }

    $filename = 'timesheet_logs_' . date('Y-m-d') . '.csv';
    header('Content-Type: text/csv; charset=UTF-8');
    header('Content-Disposition: attachment; filename="' . $filename . '"');
    header('X-Content-Type-Options: nosniff');

    $out = fopen('php://output', 'w');
    fwrite($out, "\xEF\xBB\xBF");

    fputcsv($out, [
        'Log ID',
        'Employee ID',
        'Employee Name',
        'Department',
        'Clock In',
        'Clock Out',
        'Status',
        'Break (Mins)',
        'Hours Worked',
        'Overtime Hours',
    ]);

    foreach ($exportLogs as $log) {
        $empName = trim((string)($log['first_name'] ?? '') . ' ' . (string)($log['last_name'] ?? ''));
        $deptName = !empty($log['department_name']) ? (string)$log['department_name'] : 'Unassigned';

        $clockInTs = strtotime((string)($log['clock_in'] ?? ''));
        $clockInStr = $clockInTs ? date('Y-m-d H:i:s', $clockInTs) : (string)($log['clock_in'] ?? '');

        $statusLabel = (string)($log['log_status'] ?? 'clocked_out');
        if (!empty($log['clock_out'])) {
            $clockOutTs = strtotime((string)$log['clock_out']);
            $clockOutStr = $clockOutTs ? date('Y-m-d H:i:s', $clockOutTs) : (string)$log['clock_out'];
        } elseif ($statusLabel === 'on_break') {
            $clockOutStr = 'On Break';
        } else {
            $clockOutStr = 'Active Punch';
        }

        $hoursWorkedStr = ($log['total_hours_worked'] !== null && $log['total_hours_worked'] !== '')
            ? number_format((float)$log['total_hours_worked'], 2, '.', '')
            : '';

        fputcsv($out, [
            (int)$log['log_id'],
            (int)$log['employee_id'],
            sanitizeTimeEntryCsvCell($empName),
            sanitizeTimeEntryCsvCell($deptName),
            $clockInStr,
            sanitizeTimeEntryCsvCell($clockOutStr),
            sanitizeTimeEntryCsvCell($statusLabel),
            (int)($log['break_duration_minutes'] ?? 0),
            $hoursWorkedStr,
            number_format((float)($log['overtime_hours'] ?? 0), 2, '.', ''),
        ]);
    }

    fclose($out);
    exit;
}

$error   = '';
$success = '';

// Handle Manual Time Log Submission / Deletion / Force Clear
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verifyCsrf();

    $action      = $_POST['action'] ?? '';
    $employeeId  = filter_input(INPUT_POST, 'employee_id', FILTER_VALIDATE_INT);
    $clockInStr  = $_POST['clock_in'] ?? '';
    $clockOutStr = $_POST['clock_out'] ?? '';
    $breakMins   = (int)($_POST['break_duration_minutes'] ?? 0);

    if ($action === 'create_manual_entry') {
        if (!$employeeId || empty($clockInStr) || empty($clockOutStr)) {
            $error = 'Employee, clock in, and clock out dates/times are required.';
        } elseif (strtotime($clockOutStr) <= strtotime($clockInStr)) {
            $error = 'Clock Out time must be later than Clock In time.';
        } else {
            try {
                $clockInTs  = strtotime($clockInStr);
                $clockOutTs = strtotime($clockOutStr);
                $totalSec   = $clockOutTs - $clockInTs;
                $totalHours = round(($totalSec / 3600) - ($breakMins / 60), 2);
                if ($totalHours < 0) { $totalHours = 0.00; }

                $overtimeHours = ($totalHours > 8.0) ? round($totalHours - 8.0, 2) : 0.00;

                // Match against scheduled shift on that day
                $dateStr = date('Y-m-d', $clockInTs);
                $shiftMatch = $pdo->prepare('SELECT shift_id FROM shift_assignments WHERE employee_id = :e AND shift_date = :d LIMIT 1');
                $shiftMatch->execute(['e' => $employeeId, 'd' => $dateStr]);
                $shiftId = $shiftMatch->fetchColumn() ?: null;

                $clockInFormatted  = date('Y-m-d H:i:s', $clockInTs);
                $clockOutFormatted = date('Y-m-d H:i:s', $clockOutTs);

                $stmt = $pdo->prepare('
                    INSERT INTO time_attendance_logs (employee_id, shift_id, clock_in, clock_out, break_duration_minutes, total_hours_worked, overtime_hours, log_status)
                    VALUES (:employee_id, :shift_id, :clock_in, :clock_out, :break_mins, :total_hours, :overtime, "clocked_out")
                ');
                $stmt->execute([
                    'employee_id' => $employeeId,
                    'shift_id'    => $shiftId,
                    'clock_in'    => $clockInFormatted,
                    'clock_out'   => $clockOutFormatted,
                    'break_mins'  => $breakMins,
                    'total_hours' => $totalHours,
                    'overtime'    => $overtimeHours
                ]);
                $newLogId = $pdo->lastInsertId();

                logAudit(
                    $pdo,
                    'attendance.manual_created',
                    'time_attendance_log',
                    $newLogId,
                    'Created manual time entry #' . $newLogId . ' for employee #' . $employeeId . ' (' . $totalHours . ' hrs)',
                    null,
                    [
                        'log_id'                 => (int)$newLogId,
                        'employee_id'            => $employeeId,
                        'shift_id'               => $shiftId ? (int)$shiftId : null,
                        'clock_in'               => $clockInFormatted,
                        'clock_out'              => $clockOutFormatted,
                        'break_duration_minutes' => $breakMins,
                        'total_hours_worked'     => $totalHours,
                        'overtime_hours'         => $overtimeHours,
                    ]
                );

                $success = 'Manual time entry logged successfully!';
            } catch (Exception $e) {
                $error = 'Failed to create time log: ' . $e->getMessage();
            }
        }
    } elseif ($action === 'delete_entry') {
        $logId = filter_input(INPUT_POST, 'log_id', FILTER_VALIDATE_INT);
        if ($logId) {
            try {
                $fetchStmt = $pdo->prepare('
                    SELECT log_id, employee_id, shift_id, clock_in, clock_out, break_duration_minutes, total_hours_worked, overtime_hours, log_status
                    FROM time_attendance_logs
                    WHERE log_id = :id
                    LIMIT 1
                ');
                $fetchStmt->execute(['id' => $logId]);
                $deletedRow = $fetchStmt->fetch(PDO::FETCH_ASSOC);

                $delStmt = $pdo->prepare('DELETE FROM time_attendance_logs WHERE log_id = :id');
                $delStmt->execute(['id' => $logId]);

                if ($deletedRow && $delStmt->rowCount() > 0) {
                    logAudit(
                        $pdo,
                        'attendance.log_deleted',
                        'time_attendance_log',
                        $logId,
                        'Deleted attendance log #' . $logId . ' for employee #' . $deletedRow['employee_id'],
                        $deletedRow,
                        null
                    );
                }

                $success = 'Attendance record removed successfully.';
            } catch (Exception $e) {
                $error = 'Failed to delete record: ' . $e->getMessage();
            }
        }
    } elseif ($action === 'clear_all_employee_hours') {
        // Bulk action: removes all punch records for a specific selected employee
        if ($employeeId) {
            try {
                $clearStmt = $pdo->prepare('DELETE FROM time_attendance_logs WHERE employee_id = :id');
                $clearStmt->execute(['id' => $employeeId]);
                $purgedCount = $clearStmt->rowCount();

                logAudit(
                    $pdo,
                    'attendance.employee_logs_purged',
                    'employee',
                    $employeeId,
                    'Purged ' . $purgedCount . ' attendance log(s) for employee #' . $employeeId,
                    ['deleted_log_count' => $purgedCount],
                    null
                );

                $success = 'All attendance records for the selected employee have been cleared.';
            } catch (Exception $e) {
                $error = 'Failed to clear employee hours: ' . $e->getMessage();
            }
        } else {
            $error = 'Please select an employee to clear hours for.';
        }
    }
}

// Fetch Active Employees Dropdown
$employees = $pdo->query('
    SELECT e.employee_id, e.first_name, e.last_name, d.department_name
    FROM employees e
    LEFT JOIN departments d ON e.department_id = d.department_id
    WHERE e.employment_status = "active"
    ORDER BY e.last_name ASC, e.first_name ASC
')->fetchAll();

// Fetch Recent Company-Wide Attendance Logs (Limit 50) including Active/Open Sessions
$logsStmt = $pdo->query('
    SELECT tal.*, e.first_name, e.last_name, d.department_name
    FROM time_attendance_logs tal
    JOIN employees e ON tal.employee_id = e.employee_id
    LEFT JOIN departments d ON e.department_id = d.department_id
    ORDER BY tal.clock_in DESC LIMIT 50
');
$allLogs = $logsStmt->fetchAll();

$pageTitle = 'Manual Time Entry & Management';
require_once __DIR__ . '/../includes/header.php';
?>

<div class="admin-page">
    <div class="page-header">
        <div>
            <h2>Timesheet &amp; Manual Time Entry</h2>
            <p class="page-subtitle">Enter, adjust, or remove staff punch logs and overtime entries.</p>
        </div>
        <div class="page-header-actions">
            <a href="admin_time_entry.php?export=csv" class="btn btn--secondary btn--sm">Export CSV</a>
        </div>
    </div>

    <?php if ($error): ?>
        <div class="alert-box alert-box--error"><?= htmlspecialchars($error) ?></div>
    <?php endif; ?>
    <?php if ($success): ?>
        <div class="alert-box alert-box--success"><?= htmlspecialchars($success) ?></div>
    <?php endif; ?>

    <!-- Manual Entry Form Card -->
    <div class="card section-gap">
        <div class="card-head">
            <h3>Log Manual Time Entry</h3>
        </div>
        <form method="POST" action="admin_time_entry.php" class="manual-entry-form">
            <?= csrfField() ?>
            <input type="hidden" name="action" value="create_manual_entry">

            <div class="manual-entry-grid">
                <div class="field-group manual-entry-emp">
                    <label for="employee_id" class="field-label">Employee *</label>
                    <select id="employee_id" name="employee_id" required class="field-control">
                        <option value="">-- Select Employee --</option>
                        <?php foreach ($employees as $emp): ?>
                            <option value="<?= $emp['employee_id'] ?>">
                                <?= htmlspecialchars($emp['last_name'] . ', ' . $emp['first_name']) ?> (<?= htmlspecialchars($emp['department_name'] ?? 'Unassigned') ?>)
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <div class="field-group">
                    <label for="clock_in" class="field-label">Clock In Date &amp; Time *</label>
                    <input type="datetime-local" id="clock_in" name="clock_in" required class="field-control">
                </div>

                <div class="field-group">
                    <label for="clock_out" class="field-label">Clock Out Date &amp; Time *</label>
                    <input type="datetime-local" id="clock_out" name="clock_out" required class="field-control">
                </div>

                <div class="field-group manual-entry-break">
                    <label for="break_duration_minutes" class="field-label">Unpaid Break (Mins)</label>
                    <input type="number" id="break_duration_minutes" name="break_duration_minutes" value="30" min="0" class="field-control">
                </div>
            </div>

            <div class="form-submit-bar">
                <button type="submit" class="btn">Submit Timesheet Log</button>
            </div>
        </form>
    </div>

    <!-- Clear Employee Punch Logs Card -->
    <div class="card card--danger-zone section-gap">
        <div class="card-head danger-zone-head">
            <h3 class="danger-zone-title">Wipe Employee Attendance Logs</h3>
        </div>
        <p class="danger-zone-desc">Use this option to purge stuck, orphaned, or corrupted punch logs for a given employee.</p>
        <form method="POST" action="admin_time_entry.php" class="purge-form" onsubmit="return confirm('WARNING: Are you sure you want to permanently delete ALL attendance logs for this employee?');">
            <?= csrfField() ?>
            <input type="hidden" name="action" value="clear_all_employee_hours">

            <select name="employee_id" required class="field-control purge-select">
                <option value="">-- Select Employee to Clear --</option>
                <?php foreach ($employees as $emp): ?>
                    <option value="<?= $emp['employee_id'] ?>">
                        <?= htmlspecialchars($emp['last_name'] . ', ' . $emp['first_name']) ?>
                    </option>
                <?php endforeach; ?>
            </select>

            <button type="submit" class="btn btn--danger">Purge Employee Logs</button>
        </form>
    </div>

    <!-- Company Punch Audit Log Table -->
    <div class="card">
        <div class="card-head">
            <h3>Recent Master Timesheet Entries</h3>
        </div>
        <?php if (!empty($allLogs)): ?>
            <div class="table-responsive mobile-card-table-wrap">
                <table class="mobile-card-table">
                    <thead>
                        <tr>
                            <th>Log ID</th>
                            <th>Employee</th>
                            <th>Department</th>
                            <th>Clock In</th>
                            <th>Clock Out</th>
                            <th>Break</th>
                            <th>Hours Worked</th>
                            <th>Overtime</th>
                            <th>Action</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($allLogs as $log): ?>
                            <tr>
                                <td data-label="Log ID">#<?= $log['log_id'] ?></td>
                                <td data-label="Employee" class="mobile-card-primary">
                                    <strong><?= htmlspecialchars($log['first_name'] . ' ' . $log['last_name']) ?></strong>
                                </td>
                                <td data-label="Department"><?= htmlspecialchars($log['department_name'] ?? 'Unassigned') ?></td>
                                <td data-label="Clock In"><?= date('M j, Y g:i A', strtotime($log['clock_in'])) ?></td>
                                <td data-label="Clock Out">
                                    <?php if ($log['clock_out']): ?>
                                        <?= date('M j, Y g:i A', strtotime($log['clock_out'])) ?>
                                    <?php elseif (($log['log_status'] ?? '') === 'on_break'): ?>
                                        <span class="status-badge status-badge--warn">On Break</span>
                                    <?php else: ?>
                                        <span class="log-active-label">Active Punch</span>
                                    <?php endif; ?>
                                </td>
                                <td data-label="Break"><?= (int)($log['break_duration_minutes'] ?? 0) ?> mins</td>
                                <td data-label="Hours Worked" class="mobile-card-accent">
                                    <?= $log['total_hours_worked'] !== null ? '<strong>' . number_format($log['total_hours_worked'], 2) . ' hrs</strong>' : '<span class="log-dash">-</span>' ?>
                                </td>
                                <td data-label="Overtime">
                                    <?= ($log['overtime_hours'] > 0) ? '<span class="ot-highlight">' . number_format($log['overtime_hours'], 2) . ' hrs</span>' : '<span class="log-dash">0.00</span>' ?>
                                </td>
                                <td data-label="Action" class="cell-actions">
                                    <form method="POST" action="admin_time_entry.php" class="inline-form" onsubmit="return confirm('Are you sure you want to delete log #<?= $log['log_id'] ?>?');">
                                        <?= csrfField() ?>
                                        <input type="hidden" name="action" value="delete_entry">
                                        <input type="hidden" name="log_id" value="<?= $log['log_id'] ?>">
                                        <button type="submit" class="link-danger-btn">Delete Log</button>
                                    </form>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php else: ?>
            <p class="empty-state">No attendance logs registered in system.</p>
        <?php endif; ?>
    </div>
</div>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>
