<?php
// public/dashboard.php - Classic System Command Center Dashboard
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/announcements.php';

requireLogin();

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'dismiss_announcement') {
    verifyCsrf();
    $dismissId = filter_input(INPUT_POST, 'announcement_id', FILTER_VALIDATE_INT) ?: 0;
    if ($dismissId > 0) {
        $_SESSION['dismissed_announcements'][$dismissId] = true;
    }
    header('Location: dashboard.php');
    exit;
}

$userId     = $_SESSION['user_id'] ?? null;
$employeeId = $_SESSION['employee_id'] ?? null;
$userRoles  = $_SESSION['roles'] ?? [];

// Fallback Resolution: Find Employee ID if not set in session
if (!$employeeId && $userId) {
    $findEmp = $pdo->prepare('SELECT employee_id FROM employees WHERE user_id = :user_id LIMIT 1');
    $findEmp->execute(['user_id' => $userId]);
    if ($empRow = $findEmp->fetch()) {
        $employeeId = $empRow['employee_id'];
        $_SESSION['employee_id'] = $employeeId;
    }
}

// 1. Fetch Employee Profile & Manager Details
$empDetails = null;
if ($employeeId) {
    $empStmt = $pdo->prepare('
        SELECT e.*, d.department_name, jp.job_title,
               m.first_name AS mgr_first, m.last_name AS mgr_last
        FROM employees e
        LEFT JOIN departments d ON e.department_id = d.department_id
        LEFT JOIN job_positions jp ON e.position_id = jp.position_id
        LEFT JOIN employees m ON e.manager_id = m.employee_id
        WHERE e.employee_id = :employee_id
        LIMIT 1
    ');
    $empStmt->execute(['employee_id' => $employeeId]);
    $empDetails = $empStmt->fetch();
}

// 2. Fetch Upcoming Assigned Shifts
$upcomingShifts = [];
if ($employeeId) {
    $shiftStmt = $pdo->prepare('
        SELECT sa.*, st.template_name 
        FROM shift_assignments sa
        LEFT JOIN shift_templates st ON sa.shift_template_id = st.shift_template_id
        WHERE sa.employee_id = :employee_id AND sa.shift_date >= CURRENT_DATE()
        ORDER BY sa.shift_date ASC LIMIT 6
    ');
    $shiftStmt->execute(['employee_id' => $employeeId]);
    $upcomingShifts = $shiftStmt->fetchAll();
}

// 3. Fetch Leave Balances for Current Year
$currentYear = date('Y');
$leaveBalances = [];
if ($employeeId) {
    $lbStmt = $pdo->prepare('
        SELECT lb.*, lt.type_name
        FROM leave_balances lb
        JOIN leave_types lt ON lb.leave_type_id = lt.leave_type_id
        WHERE lb.employee_id = :employee_id AND lb.fiscal_year = :year
    ');
    $lbStmt->execute(['employee_id' => $employeeId, 'year' => $currentYear]);
    $leaveBalances = $lbStmt->fetchAll();
}

// 4. Fetch Pending Approvals Queue for Supervisors
$pendingApprovals = [];
if (hasRole('admin') || hasRole('manager') || hasRole('hr_specialist')) {
    $appStmt = $pdo->query('
        SELECT lr.*, e.first_name, e.last_name, lt.type_name
        FROM leave_requests lr
        JOIN employees e ON lr.employee_id = e.employee_id
        JOIN leave_types lt ON lr.leave_type_id = lt.leave_type_id
        WHERE lr.status = "pending"
        ORDER BY lr.created_at ASC LIMIT 6
    ');
    $pendingApprovals = $appStmt->fetchAll();
}

// 5. Fetch Active Login Banner Announcements (excluding ones dismissed in this session)
$dismissedMap = $_SESSION['dismissed_announcements'] ?? [];
$bannerAnnouncements = array_values(array_filter(
    getActiveBannerAnnouncements($pdo, 3),
    static fn(array $row): bool => empty($dismissedMap[(int)$row['announcement_id']])
));

$pageTitle = 'Dashboard - Command Center';
require_once __DIR__ . '/../includes/header.php';
?>

<div class="widescreen-container" style="max-width: 1440px; margin: 0 auto; padding: 0 1.5rem 2rem;">

    <!-- TOP SYSTEM DIRECTORY HEADER -->
    <div class="directory-header" style="margin-top: 1.5rem; margin-bottom: 1.5rem; display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 1rem;">
        <div>
            <h2>Welcome back, <?= htmlspecialchars($_SESSION['first_name'] ?? 'Employee') ?> <?= htmlspecialchars($_SESSION['last_name'] ?? '') ?>!</h2>
            <p class="subtitle"><?= date('l, F j, Y') ?> • <?= htmlspecialchars($empDetails['job_title'] ?? 'Staff Member') ?> (<?= htmlspecialchars($empDetails['department_name'] ?? 'Unassigned') ?>)</p>
        </div>
        <div>
            <?php foreach ($userRoles as $role): ?>
                <span class="badge <?= ($role === 'admin') ? 'badge-admin' : (($role === 'manager') ? 'badge-manager' : 'badge-shift') ?>" style="text-transform: capitalize; padding: 0.35rem 0.75rem; font-size: 0.85rem;">
                    <?= htmlspecialchars($role) ?>
                </span>
            <?php endforeach; ?>
        </div>
    </div>

    <?php if (!empty($bannerAnnouncements)): ?>
        <div style="display: flex; flex-direction: column; gap: 0.75rem; margin-bottom: 1.5rem;">
            <?php foreach ($bannerAnnouncements as $ann):
                $sev = (string)($ann['severity'] ?? 'info');
                $borderColor = $sev === 'urgent' ? '#c53030' : ($sev === 'warning' ? '#d69e2e' : '#3182ce');
                $bgColor     = $sev === 'urgent' ? '#fff5f5' : ($sev === 'warning' ? '#fffff0' : '#ebf8ff');
                $titleColor  = $sev === 'urgent' ? '#9b2c2c' : ($sev === 'warning' ? '#975a16' : '#2b6cb0');
            ?>
                <div class="card" style="margin: 0; padding: 0.9rem 1.15rem; background: <?= $bgColor ?>; border-left: 4px solid <?= $borderColor ?>;">
                    <div style="display: flex; justify-content: space-between; align-items: flex-start; gap: 1rem;">
                        <div>
                            <div style="display: flex; align-items: center; gap: 0.5rem; flex-wrap: wrap;">
                                <?php if (!empty($ann['is_pinned'])): ?>
                                    <span class="badge badge-shift" style="font-size: 0.72rem;">Pinned</span>
                                <?php endif; ?>
                                <strong style="color: <?= $titleColor ?>; font-size: 0.98rem;">
                                    <?= htmlspecialchars((string)$ann['title']) ?>
                                </strong>
                                <span style="color: #718096; font-size: 0.8rem;">
                                    • <?= htmlspecialchars((string)$ann['author_name']) ?> • <?= date('M j, Y', strtotime((string)$ann['created_at'])) ?>
                                </span>
                            </div>
                            <p style="margin: 0.4rem 0 0; color: #2d3748; font-size: 0.9rem; white-space: pre-line;">
                                <?= htmlspecialchars((string)$ann['body']) ?>
                            </p>
                        </div>

                        <div style="display: flex; align-items: center; gap: 0.5rem; flex-shrink: 0;">
                            <a href="announcements.php" style="font-size: 0.8rem; color: <?= $titleColor ?>; font-weight: 600; text-decoration: none;">History</a>
                            <form method="POST" action="dashboard.php" style="margin: 0;">
                                <?= csrfField() ?>
                                <input type="hidden" name="action" value="dismiss_announcement">
                                <input type="hidden" name="announcement_id" value="<?= (int)$ann['announcement_id'] ?>">
                                <button type="submit" style="background: none; border: 1px solid #cbd5e0; border-radius: 4px; color: #4a5568; font-size: 0.78rem; padding: 0.2rem 0.5rem; cursor: pointer;">Dismiss</button>
                            </form>
                        </div>
                    </div>
                </div>
            <?php endforeach; ?>
        </div>
    <?php endif; ?>

    <!-- MAIN DASHBOARD CONTENT GRID -->
    <div style="display: grid; grid-template-columns: 2fr 1fr 280px; gap: 1.25rem; align-items: flex-start; margin-bottom: 1.5rem;">
        
        <!-- COLUMN 1: UPCOMING SCHEDULE TABLE -->
        <div class="card" style="margin: 0;">
            <div style="display: flex; justify-content: space-between; align-items: center; border-bottom: 2px solid #edf2f7; padding-bottom: 0.5rem; margin-bottom: 1rem;">
                <h3 style="margin: 0; color: #2b6cb0;">Upcoming Shift Schedule</h3>
                <a href="schedule.php" class="btn-reset" style="font-size: 0.85rem; text-decoration: none;">Full Roster →</a>
            </div>

            <?php if (!empty($upcomingShifts)): ?>
                <div class="table-responsive">
                    <table class="table" style="width: 100%; font-size: 0.88rem;">
                        <thead>
                            <tr>
                                <th>Date & Day</th>
                                <th>Shift Pattern</th>
                                <th>Schedule Hours</th>
                                <th>Location</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($upcomingShifts as $shift): 
                                $isToday = ($shift['shift_date'] === date('Y-m-d'));
                            ?>
                                <tr style="<?= $isToday ? 'background: #ebf8ff; font-weight: 600;' : '' ?>">
                                    <td>
                                        <strong><?= date('M j, Y', strtotime($shift['shift_date'])) ?></strong> (<?= date('D', strtotime($shift['shift_date'])) ?>)
                                        <?php if ($isToday): ?>
                                            <span class="badge badge-active" style="margin-left: 0.3rem;">Today</span>
                                        <?php endif; ?>
                                    </td>
                                    <td>
                                        <span class="badge badge-shift">
                                            <?= htmlspecialchars($shift['template_name'] ?? 'Standard Shift') ?>
                                        </span>
                                    </td>
                                    <td><?= date('g:i A', strtotime($shift['start_time'])) ?> – <?= date('g:i A', strtotime($shift['end_time'])) ?></td>
                                    <td><?= htmlspecialchars($shift['location'] ?? 'Headquarters') ?></td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php else: ?>
                <div style="text-align: center; padding: 2rem 1rem; color: #a0aec0;">
                    <p style="font-size: 0.95rem; margin: 0;">No upcoming shifts scheduled.</p>
                </div>
            <?php endif; ?>
        </div>

        <!-- COLUMN 2: LEAVE BALANCES TABLE -->
        <div class="card" style="margin: 0;">
            <div style="display: flex; justify-content: space-between; align-items: center; border-bottom: 2px solid #edf2f7; padding-bottom: 0.5rem; margin-bottom: 0.75rem;">
                <h3 style="margin: 0; color: #2b6cb0;">Leave Balances (<?= $currentYear ?>)</h3>
                <a href="request_leave.php" style="font-size: 0.82rem; color: #3182ce; font-weight: 600;">Request PTO</a>
            </div>

            <?php if (!empty($leaveBalances)): ?>
                <table class="table" style="width: 100%; font-size: 0.85rem;">
                    <thead>
                        <tr>
                            <th>Category</th>
                            <th>Allocated</th>
                            <th>Remaining</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($leaveBalances as $b): 
                            $remaining = ($b['total_allocated'] + $b['carryover_hours']) - $b['used_hours'];
                        ?>
                            <tr>
                                <td><strong><?= htmlspecialchars($b['type_name']) ?></strong></td>
                                <td><?= number_format($b['total_allocated'], 1) ?>h</td>
                                <td><strong style="color: #2b6cb0;"><?= number_format($remaining, 1) ?>h</strong></td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            <?php else: ?>
                <p style="color: #a0aec0; font-size: 0.88rem;">No leave balances found.</p>
            <?php endif; ?>
        </div>

        <!-- COLUMN 3: QUICK NAVIGATION CARDS -->
        <div style="display: flex; flex-direction: column; gap: 1rem;">
            
            <div class="card" style="margin: 0; padding: 1.1rem;">
                <h3 style="margin-top: 0; color: #2b6cb0; font-size: 0.95rem;">Quick Navigation</h3>
                <div style="display: flex; flex-direction: column; gap: 0.5rem; margin-top: 0.75rem;">
                    <a href="request_leave.php" class="btn-reset" style="text-align: left; padding: 0.5rem 0.75rem; font-size: 0.85rem; text-decoration: none;">Request Time Off</a>
                    <a href="announcements.php" class="btn-reset" style="text-align: left; padding: 0.5rem 0.75rem; font-size: 0.85rem; text-decoration: none;">Announcements History</a>
                </div>
            </div>

            <div class="card" style="margin: 0; padding: 1.1rem;">
                <h3 style="margin-top: 0; color: #2b6cb0; font-size: 0.95rem;">Profile Summary</h3>
                <div style="font-size: 0.85rem; display: flex; flex-direction: column; gap: 0.4rem; margin-top: 0.5rem;">
                    <div><span style="color: #718096;">Manager:</span> <?= htmlspecialchars($empDetails['mgr_first'] ? $empDetails['mgr_first'].' '.$empDetails['mgr_last'] : 'None') ?></div>
                    <div><span style="color: #718096;">Hire Date:</span> <?= $empDetails ? date('M j, Y', strtotime($empDetails['hire_date'])) : 'N/A' ?></div>
                    <div><span style="color: #718096;">Status:</span> <span class="badge badge-active"><?= htmlspecialchars(ucwords($empDetails['employment_status'] ?? 'active')) ?></span></div>
                </div>
            </div>

        </div>

    </div>

    <!-- BOTTOM SECTION: SUPERVISOR APPROVAL QUEUE -->
    <?php if (hasRole('admin') || hasRole('manager') || hasRole('hr_specialist')): ?>
        <div class="card" style="margin-bottom: 1rem;">
            <div style="display: flex; justify-content: space-between; align-items: center; border-bottom: 2px solid #edf2f7; padding-bottom: 0.5rem; margin-bottom: 1rem;">
                <h3 style="margin: 0; color: #2b6cb0;">Pending Leave Approvals Queue</h3>
                <a href="approve_leave.php" class="btn-reset" style="font-size: 0.85rem; text-decoration: none;">Manage All Approvals →</a>
            </div>

            <?php if (!empty($pendingApprovals)): ?>
                <div class="table-responsive">
                    <table class="table" style="width: 100%; font-size: 0.88rem;">
                        <thead>
                            <tr>
                                <th>Employee</th>
                                <th>Category</th>
                                <th>Dates</th>
                                <th>Total Hours</th>
                                <th>Reason / Notes</th>
                                <th>Action</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($pendingApprovals as $req): ?>
                                <tr>
                                    <td><strong><?= htmlspecialchars($req['first_name'] . ' ' . $req['last_name']) ?></strong></td>
                                    <td><?= htmlspecialchars($req['type_name']) ?></td>
                                    <td><?= date('M j, Y', strtotime($req['start_date'])) ?> – <?= date('M j, Y', strtotime($req['end_date'])) ?></td>
                                    <td><strong><?= number_format($req['total_hours'], 1) ?> hrs</strong></td>
                                    <td><?= htmlspecialchars($req['reason'] ?? 'N/A') ?></td>
                                    <td>
                                        <a href="approve_leave.php" style="color: #3182ce; font-weight: 600; font-size: 0.82rem;">Review Request →</a>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php else: ?>
                <p style="color: #a0aec0; padding: 0.5rem 0; font-size: 0.9rem;">No pending leave requests requiring approval.</p>
            <?php endif; ?>
        </div>
    <?php endif; ?>

</div>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>
