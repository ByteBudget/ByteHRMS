<?php
// public/approve_leave.php - Approve, Deny, or Cancel/Delete Employee Time-Off Requests
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/email_queue.php';

requireLogin();

if (!hasRole('admin') && !hasRole('manager') && !hasRole('hr_specialist')) {
    http_response_code(403);
    $pageTitle = 'Access Denied';
    require_once __DIR__ . '/../includes/header.php';
    echo '<div class="alert-box alert-box--error"><strong>Access Denied:</strong> Supervisory privileges required.</div>';
    require_once __DIR__ . '/../includes/footer.php';
    exit;
}

/**
 * Neutralize spreadsheet formula prefixes (=, +, -, @) on exported CSV cells.
 */
function sanitizeApprovedLeaveCsvCell(string $value): string
{
    $trimmedStart = ltrim($value, " \t\r\n");
    if ($trimmedStart !== '' && in_array($trimmedStart[0], ['=', '+', '-', '@'], true)) {
        return "'" . $value;
    }
    return $value;
}

// Handle CSV Export of Approved Time Off before any HTML output
if (($_GET['export'] ?? '') === 'approved_csv') {
    $exportStmt = $pdo->query('
        SELECT
            lr.request_id,
            lr.employee_id,
            e.first_name,
            e.last_name,
            e.work_email,
            d.department_name,
            lt.type_name,
            lr.start_date,
            lr.end_date,
            lr.total_hours,
            lr.reason,
            lr.updated_at,
            app.first_name AS app_first,
            app.last_name  AS app_last
        FROM leave_requests lr
        JOIN employees e ON lr.employee_id = e.employee_id
        LEFT JOIN departments d ON e.department_id = d.department_id
        JOIN leave_types lt ON lr.leave_type_id = lt.leave_type_id
        LEFT JOIN employees app ON lr.approver_id = app.employee_id
        WHERE lr.status = "approved"
        ORDER BY lr.start_date DESC, lr.request_id DESC
    ');
    $approvedRows = $exportStmt->fetchAll(PDO::FETCH_ASSOC);

    if (function_exists('logAudit')) {
        try {
            logAudit(
                $pdo,
                'leave.approved_exported',
                'leave_request',
                null,
                'Exported ' . count($approvedRows) . ' approved time-off record(s) to CSV',
                null,
                [
                    'format'    => 'csv',
                    'row_count' => count($approvedRows),
                ]
            );
        } catch (Throwable $auditEx) {
            error_log('Audit log failed in approved leave CSV export: ' . $auditEx->getMessage());
        }
    }

    $filename = 'approved_time_off_' . date('Y-m-d') . '.csv';
    header('Content-Type: text/csv; charset=UTF-8');
    header('Content-Disposition: attachment; filename="' . $filename . '"');
    header('X-Content-Type-Options: nosniff');

    $out = fopen('php://output', 'w');
    fwrite($out, "\xEF\xBB\xBF");

    fputcsv($out, [
        'Request ID',
        'Employee ID',
        'Employee Name',
        'Work Email',
        'Department',
        'Leave Type',
        'Start Date',
        'End Date',
        'Total Hours',
        'Reason',
        'Approved By',
        'Updated At',
    ]);

    foreach ($approvedRows as $row) {
        $empFullName = trim((string)($row['first_name'] ?? '') . ' ' . (string)($row['last_name'] ?? ''));
        $deptName    = !empty($row['department_name']) ? (string)$row['department_name'] : 'Unassigned';
        $approver    = trim((string)($row['app_first'] ?? '') . ' ' . (string)($row['app_last'] ?? ''));
        if ($approver === '') {
            $approver = 'System';
        }

        fputcsv($out, [
            (int)$row['request_id'],
            (int)$row['employee_id'],
            sanitizeApprovedLeaveCsvCell($empFullName),
            sanitizeApprovedLeaveCsvCell((string)($row['work_email'] ?? '')),
            sanitizeApprovedLeaveCsvCell($deptName),
            sanitizeApprovedLeaveCsvCell((string)($row['type_name'] ?? '')),
            (string)($row['start_date'] ?? ''),
            (string)($row['end_date'] ?? ''),
            number_format((float)($row['total_hours'] ?? 0), 1, '.', ''),
            sanitizeApprovedLeaveCsvCell((string)($row['reason'] ?? '')),
            sanitizeApprovedLeaveCsvCell($approver),
            (string)($row['updated_at'] ?? ''),
        ]);
    }

    fclose($out);
    exit;
}

$error   = '';
$success = '';
$approverEmployeeId = $_SESSION['employee_id'] ?? null;

// Handle Approval, Deny, and Cancel/Delete Actions
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verifyCsrf();

    $requestId = filter_input(INPUT_POST, 'request_id', FILTER_VALIDATE_INT);
    $action    = $_POST['action'] ?? '';

    if ($requestId && ($action === 'approved' || $action === 'rejected')) {
        try {
            $pdo->beginTransaction();

            // Fetch request details
            $reqStmt = $pdo->prepare('SELECT * FROM leave_requests WHERE request_id = :id AND status = "pending" LIMIT 1');
            $reqStmt->execute(['id' => $requestId]);
            $req = $reqStmt->fetch();

            if ($req) {
                // Update request status
                $updateStmt = $pdo->prepare('
                    UPDATE leave_requests 
                    SET status = :status, approver_id = :approver_id, updated_at = CURRENT_TIMESTAMP 
                    WHERE request_id = :id
                ');
                $updateStmt->execute([
                    'status'      => $action,
                    'approver_id' => $approverEmployeeId,
                    'id'          => $requestId
                ]);

                $removedShifts = 0;

                // If approved, update leave_balances and remove overlapping shifts from roster
                if ($action === 'approved') {
                    $year = (int)date('Y', strtotime($req['start_date']));
                    $balStmt = $pdo->prepare('
                        UPDATE leave_balances 
                        SET used_hours = used_hours + :hrs 
                        WHERE employee_id = :emp_id AND leave_type_id = :type_id AND fiscal_year = :year
                    ');
                    $balStmt->execute([
                        'hrs'     => $req['total_hours'],
                        'emp_id'  => $req['employee_id'],
                        'type_id' => $req['leave_type_id'],
                        'year'    => $year
                    ]);

                    $removeShiftsStmt = $pdo->prepare('
                        DELETE FROM shift_assignments
                        WHERE employee_id = :emp_id
                          AND shift_date BETWEEN :start_date AND :end_date
                    ');
                    $removeShiftsStmt->execute([
                        'emp_id'     => $req['employee_id'],
                        'start_date' => $req['start_date'],
                        'end_date'   => $req['end_date']
                    ]);
                    $removedShifts = $removeShiftsStmt->rowCount();
                }

                $pdo->commit();

                logAudit(
                    $pdo,
                    'leave.' . $action,
                    'leave_request',
                    $requestId,
                    ucfirst($action) . ' leave request #' . $requestId . ' for employee #' . $req['employee_id'] . ' (' . $req['start_date'] . ' to ' . $req['end_date'] . ')',
                    ['status' => $req['status']],
                    [
                        'status'         => $action,
                        'approver_id'    => $approverEmployeeId ? (int)$approverEmployeeId : null,
                        'employee_id'    => (int)$req['employee_id'],
                        'leave_type_id'  => (int)$req['leave_type_id'],
                        'start_date'     => $req['start_date'],
                        'end_date'       => $req['end_date'],
                        'total_hours'    => (float)$req['total_hours'],
                        'removed_shifts' => $removedShifts,
                    ]
                );

                $success = 'Request #' . $requestId . ' has been marked as ' . ucfirst($action) . '.';
                if ($action === 'approved' && $removedShifts > 0) {
                    $success .= ' Removed ' . $removedShifts . ' conflicting shift(s) from the roster.';
                }
            } else {
                $pdo->rollBack();
                $error = 'Request not found or already processed.';
            }
        } catch (Exception $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            $error = 'Failed to process request: ' . $e->getMessage();
        }
    } elseif ($requestId && $action === 'delete_leave') {
        $cancelReason = trim((string)($_POST['cancel_reason'] ?? ''));

        try {
            $pdo->beginTransaction();

            $reqStmt = $pdo->prepare('
                SELECT lr.*, e.first_name, e.last_name, e.work_email, u.email AS user_email, lt.type_name
                FROM leave_requests lr
                JOIN employees e ON lr.employee_id = e.employee_id
                LEFT JOIN users u ON e.user_id = u.user_id
                JOIN leave_types lt ON lr.leave_type_id = lt.leave_type_id
                WHERE lr.request_id = :id
                LIMIT 1
            ');
            $reqStmt->execute(['id' => $requestId]);
            $req = $reqStmt->fetch(PDO::FETCH_ASSOC);

            if (!$req) {
                $pdo->rollBack();
                $error = 'Time-off entry not found.';
            } else {
                // Refund leave hours if the request had already been approved
                $hoursRefunded = false;
                if (($req['status'] ?? '') === 'approved') {
                    $year = (int)date('Y', strtotime($req['start_date']));
                    $refundStmt = $pdo->prepare('
                        UPDATE leave_balances
                        SET used_hours = GREATEST(0, used_hours - :hrs)
                        WHERE employee_id = :emp_id AND leave_type_id = :type_id AND fiscal_year = :year
                    ');
                    $refundStmt->execute([
                        'hrs'     => $req['total_hours'],
                        'emp_id'  => $req['employee_id'],
                        'type_id' => $req['leave_type_id'],
                        'year'    => $year,
                    ]);
                    $hoursRefunded = true;
                }

                // Remove the leave request entry
                $delStmt = $pdo->prepare('DELETE FROM leave_requests WHERE request_id = :id');
                $delStmt->execute(['id' => $requestId]);

                $pdo->commit();

                // Notify the affected employee via email queue
                $recipientEmail = trim((string)($req['work_email'] ?? ''));
                if ($recipientEmail === '') {
                    $recipientEmail = trim((string)($req['user_email'] ?? ''));
                }

                $empFullName   = trim((string)($req['first_name'] ?? '') . ' ' . (string)($req['last_name'] ?? ''));
                $cancelledBy   = trim((string)($_SESSION['first_name'] ?? '') . ' ' . (string)($_SESSION['last_name'] ?? ''));
                $dateRangeText = date('M j, Y', strtotime($req['start_date'])) . ' to ' . date('M j, Y', strtotime($req['end_date']));
                $emailQueued   = false;

                if ($recipientEmail !== '' && filter_var($recipientEmail, FILTER_VALIDATE_EMAIL)) {
                    $subject  = 'Time-Off Cancelled: ' . $req['type_name'] . ' (' . $dateRangeText . ')';
                    $bodyText = "Hi " . ($empFullName !== '' ? $empFullName : 'there') . ",\n\n"
                              . "Your scheduled " . $req['type_name'] . " time off from " . $dateRangeText
                              . " (" . number_format((float)$req['total_hours'], 1) . " hrs) has been cancelled and removed from the calendar"
                              . ($cancelledBy !== '' ? " by {$cancelledBy}" : "") . ".\n\n"
                              . ($cancelReason !== '' ? "Reason: {$cancelReason}\n\n" : '')
                              . ($hoursRefunded ? "Your " . number_format((float)$req['total_hours'], 1) . " hours have been restored to your leave balance.\n\n" : '')
                              . "Please check your dashboard or speak with your supervisor if you have any questions.\n";

                    $queueId = enqueueEmail(
                        $pdo,
                        $recipientEmail,
                        $subject,
                        $bodyText,
                        $empFullName !== '' ? $empFullName : null
                    );
                    $emailQueued = ($queueId !== false);
                }

                logAudit(
                    $pdo,
                    'leave.cancelled',
                    'leave_request',
                    $requestId,
                    'Cancelled and deleted ' . $req['type_name'] . ' request #' . $requestId . ' for employee #' . $req['employee_id'] . ' (' . $req['start_date'] . ' to ' . $req['end_date'] . ')',
                    [
                        'status'        => $req['status'],
                        'employee_id'   => (int)$req['employee_id'],
                        'leave_type_id' => (int)$req['leave_type_id'],
                        'start_date'    => $req['start_date'],
                        'end_date'      => $req['end_date'],
                        'total_hours'   => (float)$req['total_hours'],
                    ],
                    [
                        'deleted'        => true,
                        'hours_refunded' => $hoursRefunded,
                        'cancel_reason'  => $cancelReason !== '' ? $cancelReason : null,
                        'notified_email' => $emailQueued ? $recipientEmail : null,
                    ]
                );

                $success = 'Time-off entry #' . $requestId . ' for ' . htmlspecialchars($empFullName) . ' has been cancelled and deleted.';
                if ($hoursRefunded) {
                    $success .= ' Restored ' . number_format((float)$req['total_hours'], 1) . ' hrs to their leave balance.';
                }
                if ($emailQueued) {
                    $success .= ' Notification sent to ' . htmlspecialchars($recipientEmail) . '.';
                }
            }
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            $error = 'Failed to cancel time-off entry: ' . $e->getMessage();
        }
    }
}

// Query Pending Requests
$pendingRequests = $pdo->query('
    SELECT lr.*, e.first_name, e.last_name, e.work_email, lt.type_name
    FROM leave_requests lr
    JOIN employees e ON lr.employee_id = e.employee_id
    JOIN leave_types lt ON lr.leave_type_id = lt.leave_type_id
    WHERE lr.status = "pending"
    ORDER BY lr.start_date ASC
')->fetchAll();

// Query Processed Requests History
$processedRequests = $pdo->query('
    SELECT lr.*, e.first_name, e.last_name, lt.type_name, 
           app.first_name AS app_first, app.last_name AS app_last
    FROM leave_requests lr
    JOIN employees e ON lr.employee_id = e.employee_id
    JOIN leave_types lt ON lr.leave_type_id = lt.leave_type_id
    LEFT JOIN employees app ON lr.approver_id = app.employee_id
    WHERE lr.status IN ("approved", "rejected")
    ORDER BY lr.updated_at DESC
    LIMIT 20
')->fetchAll();

$pageTitle = 'Approve Time Off Requests';
require_once __DIR__ . '/../includes/header.php';
?>

<div class="admin-page">
    <div class="page-header">
        <div>
            <h2>Manage &amp; Approve Leave Requests</h2>
            <p class="page-subtitle">Review pending employee time-off applications, issue decisions, or cancel existing time off.</p>
        </div>
        <div class="page-header-actions">
            <a href="approve_leave.php?export=approved_csv" class="btn btn--secondary btn--sm">Export Approved Time Off</a>
        </div>
    </div>

    <?php if ($error): ?>
        <div class="alert-box alert-box--error"><?= htmlspecialchars($error) ?></div>
    <?php endif; ?>
    <?php if ($success): ?>
        <div class="alert-box alert-box--success"><?= htmlspecialchars($success) ?></div>
    <?php endif; ?>

    <!-- Pending Requests Card -->
    <div class="card section-gap">
        <div class="card-head">
            <h3>Pending Approvals (<?= count($pendingRequests) ?>)</h3>
        </div>
        <div class="table-responsive mobile-card-table-wrap">
            <table class="mobile-card-table">
                <thead>
                    <tr>
                        <th>Employee</th>
                        <th>Type</th>
                        <th>Dates</th>
                        <th>Hours</th>
                        <th>Reason</th>
                        <th>Actions</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (!empty($pendingRequests)): ?>
                        <?php foreach ($pendingRequests as $pr):
                            $empName = $pr['first_name'] . ' ' . $pr['last_name'];
                            $dateLabel = date('M j, Y', strtotime($pr['start_date'])) . ' – ' . date('M j, Y', strtotime($pr['end_date']));
                        ?>
                            <tr>
                                <td data-label="Employee" class="mobile-card-primary">
                                    <div class="cell-stack">
                                        <strong><?= htmlspecialchars($empName) ?></strong>
                                        <span class="cell-sub cell-link-break"><?= htmlspecialchars($pr['work_email']) ?></span>
                                    </div>
                                </td>
                                <td data-label="Type"><strong><?= htmlspecialchars($pr['type_name']) ?></strong></td>
                                <td data-label="Dates"><?= htmlspecialchars($dateLabel) ?></td>
                                <td data-label="Hours" class="mobile-card-accent"><strong><?= number_format($pr['total_hours'], 1) ?> hrs</strong></td>
                                <td data-label="Reason"><?= htmlspecialchars($pr['reason'] ?? 'N/A') ?></td>
                                <td data-label="Actions" class="cell-actions">
                                    <div class="action-btn-group">
                                        <form method="POST" action="approve_leave.php" class="inline-form">
                                            <?= csrfField() ?>
                                            <input type="hidden" name="request_id" value="<?= $pr['request_id'] ?>">
                                            <input type="hidden" name="action" value="approved">
                                            <button type="submit" class="btn btn--sm">Approve</button>
                                        </form>
                                        <form method="POST" action="approve_leave.php" class="inline-form">
                                            <?= csrfField() ?>
                                            <input type="hidden" name="request_id" value="<?= $pr['request_id'] ?>">
                                            <input type="hidden" name="action" value="rejected">
                                            <button type="submit" class="btn btn--danger btn--sm">Deny</button>
                                        </form>
                                        <form method="POST" action="approve_leave.php" class="inline-form" onsubmit="return promptCancelReason(this, <?= htmlspecialchars(json_encode($empName), ENT_QUOTES) ?>, <?= htmlspecialchars(json_encode($dateLabel), ENT_QUOTES) ?>);">
                                            <?= csrfField() ?>
                                            <input type="hidden" name="request_id" value="<?= $pr['request_id'] ?>">
                                            <input type="hidden" name="action" value="delete_leave">
                                            <input type="hidden" name="cancel_reason" value="">
                                            <button type="submit" class="btn btn--secondary btn--sm">Delete</button>
                                        </form>
                                    </div>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    <?php else: ?>
                        <tr>
                            <td colspan="6" class="empty-state">No pending leave requests requiring approval.</td>
                        </tr>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>

    <!-- Recent Decisions Log -->
    <div class="card">
        <div class="card-head">
            <h3>Recent Decisions Log</h3>
        </div>
        <div class="table-responsive mobile-card-table-wrap">
            <table class="mobile-card-table">
                <thead>
                    <tr>
                        <th>Employee</th>
                        <th>Type</th>
                        <th>Dates</th>
                        <th>Status</th>
                        <th>Processed By</th>
                        <th>Actions</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (!empty($processedRequests)): ?>
                        <?php foreach ($processedRequests as $rec):
                            $empName = $rec['first_name'] . ' ' . $rec['last_name'];
                            $dateLabel = date('M j, Y', strtotime($rec['start_date'])) . ' – ' . date('M j, Y', strtotime($rec['end_date']));
                        ?>
                            <tr>
                                <td data-label="Employee" class="mobile-card-primary">
                                    <strong><?= htmlspecialchars($empName) ?></strong>
                                </td>
                                <td data-label="Type"><?= htmlspecialchars($rec['type_name']) ?></td>
                                <td data-label="Dates"><?= htmlspecialchars($dateLabel) ?></td>
                                <td data-label="Status">
                                    <?php if ($rec['status'] === 'approved'): ?>
                                        <span class="status-badge status-badge--info">Approved</span>
                                    <?php else: ?>
                                        <span class="status-badge status-badge--urgent">Denied</span>
                                    <?php endif; ?>
                                </td>
                                <td data-label="Processed By">
                                    <span class="cell-sub"><?= htmlspecialchars(($rec['app_first'] ?? 'System') . ' ' . ($rec['app_last'] ?? '')) ?></span>
                                </td>
                                <td data-label="Actions" class="cell-actions">
                                    <form method="POST" action="approve_leave.php" class="inline-form" onsubmit="return promptCancelReason(this, <?= htmlspecialchars(json_encode($empName), ENT_QUOTES) ?>, <?= htmlspecialchars(json_encode($dateLabel), ENT_QUOTES) ?>);">
                                        <?= csrfField() ?>
                                        <input type="hidden" name="request_id" value="<?= $rec['request_id'] ?>">
                                        <input type="hidden" name="action" value="delete_leave">
                                        <input type="hidden" name="cancel_reason" value="">
                                        <button type="submit" class="btn btn--danger btn--sm">Cancel / Delete</button>
                                    </form>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    <?php else: ?>
                        <tr>
                            <td colspan="6" class="empty-state">No processed leave requests found.</td>
                        </tr>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>
</div>

<script>
function promptCancelReason(form, employeeName, dateLabel) {
    const reason = window.prompt(
        'Cancel and delete time off for ' + employeeName + ' (' + dateLabel + ')?\n\nEnter an optional reason to include in their notification (or leave blank):',
        ''
    );
    if (reason === null) {
        return false; // User clicked Cancel in the dialog
    }
    const input = form.querySelector('input[name="cancel_reason"]');
    if (input) {
        input.value = reason.trim();
    }
    return true;
}
</script>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>
