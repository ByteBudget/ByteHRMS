<?php
// public/dashboard.php - Responsive Command Center Dashboard
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/announcements.php';
require_once __DIR__ . '/../includes/holidays.php';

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

// Determine viewed calendar month (YYYY-MM), defaulting to current month
$currentMonthYm = date('Y-m');
$requestedMonth = trim((string)($_GET['cal_month'] ?? $currentMonthYm));
if (!preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $requestedMonth)) {
    $requestedMonth = $currentMonthYm;
}
$calFirstDayObj = DateTimeImmutable::createFromFormat('Y-m-d', $requestedMonth . '-01');
if (!$calFirstDayObj) {
    $calFirstDayObj = new DateTimeImmutable(date('Y-m-01'));
}
$calYear         = (int)$calFirstDayObj->format('Y');
$calMonthNum     = (int)$calFirstDayObj->format('m');
$calMonthLabel   = $calFirstDayObj->format('F Y');
$calDaysInMonth  = (int)$calFirstDayObj->format('t');
$calStartStr     = $calFirstDayObj->format('Y-m-01');
$calEndStr       = $calFirstDayObj->format('Y-m-t');
$calLeadingBlanks = (int)$calFirstDayObj->format('w'); // 0 (Sun) .. 6 (Sat)
$prevMonthParam  = $calFirstDayObj->modify('-1 month')->format('Y-m');
$nextMonthParam  = $calFirstDayObj->modify('+1 month')->format('Y-m');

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

$empLocationId = (!empty($empDetails['location_id'])) ? (int)$empDetails['location_id'] : null;

// 2. Fetch Upcoming Assigned Shifts (for Today KPI & Upcoming table)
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

// 2b. Fetch Month Shifts, Time Off & Company Holidays for the Employee Calendar
$monthShiftsByDay   = [];
$monthTimeOffByDay  = [];
$monthHolidaysByDay = getCompanyHolidaysByDay($pdo, $calStartStr, $calEndStr, $empLocationId);
$monthShiftCount    = 0;
$monthLeaveDayCount = 0;

if ($employeeId) {
    $calShiftStmt = $pdo->prepare('
        SELECT sa.shift_date, sa.start_time, sa.end_time, sa.location, st.template_name
        FROM shift_assignments sa
        LEFT JOIN shift_templates st ON sa.shift_template_id = st.shift_template_id
        WHERE sa.employee_id = :employee_id
          AND sa.shift_date BETWEEN :start_date AND :end_date
        ORDER BY sa.shift_date ASC, sa.start_time ASC
    ');
    $calShiftStmt->execute([
        'employee_id' => $employeeId,
        'start_date'  => $calStartStr,
        'end_date'    => $calEndStr,
    ]);
    foreach ($calShiftStmt->fetchAll() as $mShift) {
        $dKey = (string)$mShift['shift_date'];
        $monthShiftsByDay[$dKey][] = $mShift;
        $monthShiftCount++;
    }

    $calLeaveStmt = $pdo->prepare('
        SELECT lr.request_id, lr.start_date, lr.end_date, lr.total_hours, lr.status, lt.type_name
        FROM leave_requests lr
        JOIN leave_types lt ON lr.leave_type_id = lt.leave_type_id
        WHERE lr.employee_id = :employee_id
          AND lr.status IN ("approved", "pending")
          AND lr.start_date <= :end_date
          AND lr.end_date >= :start_date
        ORDER BY lr.start_date ASC
    ');
    $calLeaveStmt->execute([
        'employee_id' => $employeeId,
        'start_date'  => $calStartStr,
        'end_date'    => $calEndStr,
    ]);

    $leaveDaysSeen = [];
    foreach ($calLeaveStmt->fetchAll() as $lv) {
        $rangeStart = max($calStartStr, (string)$lv['start_date']);
        $rangeEnd   = min($calEndStr, (string)$lv['end_date']);

        $iter = DateTimeImmutable::createFromFormat('Y-m-d', $rangeStart);
        $endObj = DateTimeImmutable::createFromFormat('Y-m-d', $rangeEnd);
        if ($iter && $endObj) {
            while ($iter <= $endObj) {
                $dayIso = $iter->format('Y-m-d');
                $monthTimeOffByDay[$dayIso][] = $lv;
                $leaveDaysSeen[$dayIso] = true;
                $iter = $iter->modify('+1 day');
            }
        }
    }
    $monthLeaveDayCount = count($leaveDaysSeen);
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
$canApproveLeave = hasRole('admin') || hasRole('manager') || hasRole('hr_specialist');
if ($canApproveLeave) {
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

$todayStr = date('Y-m-d');
$todayShift = null;
foreach ($upcomingShifts as $sh) {
    if (($sh['shift_date'] ?? '') === $todayStr) {
        $todayShift = $sh;
        break;
    }
}

$totalRemainingLeaveHours = 0.0;
foreach ($leaveBalances as $b) {
    $totalRemainingLeaveHours += ((float)$b['total_allocated'] + (float)$b['carryover_hours']) - (float)$b['used_hours'];
}

$pageTitle = 'Dashboard - Command Center';
require_once __DIR__ . '/../includes/header.php';
?>

<div class="dash-wrap">

    <!-- TOP HEADER -->
    <div class="dash-hero">
        <div>
            <h2>Welcome back, <?= htmlspecialchars($_SESSION['first_name'] ?? 'Employee') ?> <?= htmlspecialchars($_SESSION['last_name'] ?? '') ?>!</h2>
            <p class="dash-subtitle">
                <?= date('l, F j, Y') ?> &bull;
                <?= htmlspecialchars($empDetails['job_title'] ?? 'Staff Member') ?>
                (<?= htmlspecialchars($empDetails['department_name'] ?? 'Unassigned') ?>)
            </p>
        </div>

        <div class="role-pills">
            <?php foreach ($userRoles as $role): ?>
                <span class="role-pill"><?= htmlspecialchars($role) ?></span>
            <?php endforeach; ?>
        </div>
    </div>

    <!-- ACTIVE BANNER ANNOUNCEMENTS -->
    <?php if (!empty($bannerAnnouncements)): ?>
        <div class="dash-banner-list">
            <?php foreach ($bannerAnnouncements as $ann):
                $sev = (string)($ann['severity'] ?? 'info');
                $sevClass = in_array($sev, ['info', 'warning', 'urgent'], true) ? "dash-banner--{$sev}" : 'dash-banner--info';
            ?>
                <div class="dash-banner <?= $sevClass ?>">
                    <div class="dash-banner-top">
                        <div>
                            <div class="dash-banner-meta">
                                <?php if (!empty($ann['is_pinned'])): ?>
                                    <span class="pill-shift">Pinned</span>
                                <?php endif; ?>
                                <strong class="dash-banner-title"><?= htmlspecialchars((string)$ann['title']) ?></strong>
                                <span class="dash-banner-sub">
                                    &bull; <?= htmlspecialchars((string)$ann['author_name']) ?>
                                    &bull; <?= date('M j, Y', strtotime((string)$ann['created_at'])) ?>
                                </span>
                            </div>
                            <p class="dash-banner-body"><?= htmlspecialchars((string)$ann['body']) ?></p>
                        </div>

                        <div class="dash-banner-actions">
                            <a href="announcements.php" class="card-action-link">History</a>
                            <form method="POST" action="dashboard.php" class="inline-form">
                                <?= csrfField() ?>
                                <input type="hidden" name="action" value="dismiss_announcement">
                                <input type="hidden" name="announcement_id" value="<?= (int)$ann['announcement_id'] ?>">
                                <button type="submit" class="dash-dismiss-btn">Dismiss</button>
                            </form>
                        </div>
                    </div>
                </div>
            <?php endforeach; ?>
        </div>
    <?php endif; ?>

    <!-- SUMMARY METRIC TILES -->
    <div class="dash-kpi-grid">
        <div class="kpi-tile">
            <span class="kpi-badge"><?= $todayShift ? '1' : '0' ?></span>
            <div>
                <div class="kpi-label">Today's Shift</div>
                <div class="kpi-value">
                    <?php if ($todayShift): ?>
                        <?= date('g:i A', strtotime($todayShift['start_time'])) ?> &ndash; <?= date('g:i A', strtotime($todayShift['end_time'])) ?>
                    <?php else: ?>
                        No shift scheduled
                    <?php endif; ?>
                </div>
            </div>
        </div>

        <div class="kpi-tile">
            <span class="kpi-badge"><?= number_format($totalRemainingLeaveHours, 0) ?>h</span>
            <div>
                <div class="kpi-label">Leave Balance (<?= $currentYear ?>)</div>
                <div class="kpi-value"><?= number_format($totalRemainingLeaveHours, 1) ?> hrs remaining</div>
            </div>
        </div>

        <?php if ($canApproveLeave): ?>
            <div class="kpi-tile">
                <span class="kpi-badge"><?= count($pendingApprovals) ?></span>
                <div>
                    <div class="kpi-label">Pending Approvals</div>
                    <div class="kpi-value">
                        <a href="approve_leave.php" class="card-action-link">Review queue &rarr;</a>
                    </div>
                </div>
            </div>
        <?php endif; ?>
    </div>

    <!-- QUICK ACTIONS (MOBILE & DESKTOP FRIENDLY) -->
    <div class="quick-actions-row">
        <a href="request_leave.php" class="quick-tile">
            <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"/><polyline points="14 2 14 8 20 8"/></svg>
            <span>Leave Request</span>
        </a>
        <a href="schedule.php" class="quick-tile">
            <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><rect x="3" y="4" width="18" height="18" rx="2"/><path d="M16 2v4M8 2v4M3 10h18"/></svg>
            <span>View Shifts</span>
        </a>
        <a href="time_clock.php" class="quick-tile">
            <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><circle cx="12" cy="12" r="10"/><polyline points="12 6 12 12 16 14"/></svg>
            <span>Time Clock</span>
        </a>
    </div>

    <!-- PRIMARY EMPLOYEE CALENDAR: WORK SCHEDULE, TIME OFF & HOLIDAYS -->
    <section class="card dash-calendar-card" aria-label="My Monthly Schedule, Time Off and Holidays Calendar">
        <div class="card-head dash-cal-head">
            <div class="dash-cal-title-group">
                <h3>My Schedule &amp; Time Off &mdash; <?= htmlspecialchars($calMonthLabel) ?></h3>
                <div class="dash-cal-summary">
                    <span class="dash-cal-stat"><strong><?= $monthShiftCount ?></strong> <?= $monthShiftCount === 1 ? 'shift' : 'shifts' ?></span>
                    <span class="dash-cal-stat dash-cal-stat--leave"><strong><?= $monthLeaveDayCount ?></strong> <?= $monthLeaveDayCount === 1 ? 'time-off day' : 'time-off days' ?></span>
                </div>
            </div>

            <div class="dash-cal-controls">
                <div class="dash-cal-legend" aria-label="Calendar Legend">
                    <span class="cal-legend-item"><i class="cal-dot cal-dot--shift" aria-hidden="true"></i> Work Shift</span>
                    <span class="cal-legend-item"><i class="cal-dot cal-dot--approved" aria-hidden="true"></i> Approved Time Off</span>
                    <span class="cal-legend-item"><i class="cal-dot cal-dot--pending" aria-hidden="true"></i> Pending Time Off</span>
                    <span class="cal-legend-item"><i class="cal-dot cal-dot--holiday" aria-hidden="true"></i> Company Holiday</span>
                </div>

                <div class="dash-cal-nav">
                    <a href="dashboard.php?cal_month=<?= urlencode($prevMonthParam) ?>" class="btn btn--secondary btn--sm">&larr; Prev</a>
                    <?php if ($requestedMonth !== $currentMonthYm): ?>
                        <a href="dashboard.php?cal_month=<?= urlencode($currentMonthYm) ?>" class="btn btn--secondary btn--sm">This Month</a>
                    <?php endif; ?>
                    <a href="dashboard.php?cal_month=<?= urlencode($nextMonthParam) ?>" class="btn btn--secondary btn--sm">Next &rarr;</a>
                </div>
            </div>
        </div>

        <!-- DESKTOP / TABLET FULL MONTH GRID -->
        <div class="dash-cal-desktop">
            <div class="dash-cal-grid" role="grid" aria-label="<?= htmlspecialchars($calMonthLabel) ?>">
                <?php foreach (['Sun', 'Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat'] as $dow): ?>
                    <div class="dash-cal-dow" role="columnheader"><?= $dow ?></div>
                <?php endforeach; ?>

                <?php for ($blank = 0; $blank < $calLeadingBlanks; $blank++): ?>
                    <div class="dash-cal-cell dash-cal-cell--empty" aria-hidden="true"></div>
                <?php endfor; ?>

                <?php for ($day = 1; $day <= $calDaysInMonth; $day++):
                    $dayIso      = sprintf('%04d-%02d-%02d', $calYear, $calMonthNum, $day);
                    $dayShifts   = $monthShiftsByDay[$dayIso] ?? [];
                    $dayLeaves   = $monthTimeOffByDay[$dayIso] ?? [];
                    $dayHolidays = $monthHolidaysByDay[$dayIso] ?? [];
                    $isTodayCell = ($dayIso === $todayStr);
                    $hasEvents   = !empty($dayShifts) || !empty($dayLeaves) || !empty($dayHolidays);

                    $cellClasses = ['dash-cal-cell'];
                    if ($isTodayCell) {
                        $cellClasses[] = 'dash-cal-cell--today';
                    }
                    if (!empty($dayHolidays)) {
                        $cellClasses[] = 'dash-cal-cell--holiday';
                    } elseif (!empty($dayLeaves)) {
                        $cellClasses[] = 'dash-cal-cell--has-leave';
                    } elseif (!empty($dayShifts)) {
                        $cellClasses[] = 'dash-cal-cell--has-shift';
                    }
                ?>
                    <div class="<?= implode(' ', $cellClasses) ?>" role="gridcell" data-cal-day="<?= htmlspecialchars($dayIso) ?>">
                        <div class="dash-cal-day-top">
                            <span class="dash-cal-day-num"><?= $day ?></span>
                            <?php if ($isTodayCell): ?>
                                <span class="pill-today">Today</span>
                            <?php endif; ?>
                        </div>

                        <?php if ($hasEvents): ?>
                            <div class="dash-cal-events">
                                <?php foreach ($dayHolidays as $hol):
                                    $holTitle = (string)$hol['holiday_name'];
                                ?>
                                    <div class="cal-event cal-event--holiday" title="<?= htmlspecialchars($holTitle . ' (Company Holiday)') ?>">
                                        <span class="cal-event-title"><?= htmlspecialchars($holTitle) ?></span>
                                    </div>
                                <?php endforeach; ?>

                                <?php foreach ($dayLeaves as $lv):
                                    $lvStatus = ($lv['status'] ?? 'pending') === 'approved' ? 'approved' : 'pending';
                                    $lvLabel  = htmlspecialchars($lv['type_name']) . ($lvStatus === 'pending' ? ' (Pending)' : '');
                                ?>
                                    <div class="cal-event cal-event--leave cal-event--<?= $lvStatus ?>" title="<?= htmlspecialchars($lv['type_name'] . ' (' . ucfirst($lvStatus) . ')') ?>">
                                        <span class="cal-event-title"><?= $lvLabel ?></span>
                                    </div>
                                <?php endforeach; ?>

                                <?php foreach ($dayShifts as $sh):
                                    $timeRange = date('g:i A', strtotime($sh['start_time'])) . '–' . date('g:i A', strtotime($sh['end_time']));
                                    $shiftTitle = $sh['template_name'] ?? 'Shift';
                                    $shiftLoc   = trim((string)($sh['location'] ?? ''));
                                    $tooltip    = $shiftTitle . ': ' . $timeRange . ($shiftLoc !== '' ? ' · ' . $shiftLoc : '');
                                ?>
                                    <div class="cal-event cal-event--shift" title="<?= htmlspecialchars($tooltip) ?>">
                                        <span class="cal-event-time"><?= htmlspecialchars($timeRange) ?></span>
                                        <span class="cal-event-sub"><?= htmlspecialchars($shiftTitle) ?></span>
                                        <?php if ($shiftLoc !== ''): ?>
                                            <span class="cal-event-loc"><?= htmlspecialchars($shiftLoc) ?></span>
                                        <?php endif; ?>
                                    </div>
                                <?php endforeach; ?>

                            </div>
                        <?php else: ?>
                            <div class="dash-cal-off-label">Off</div>
                        <?php endif; ?>
                    </div>
                <?php endfor; ?>

                <?php
                $totalCells = $calLeadingBlanks + $calDaysInMonth;
                $trailingBlanks = (7 - ($totalCells % 7)) % 7;
                for ($tBlank = 0; $tBlank < $trailingBlanks; $tBlank++):
                ?>
                    <div class="dash-cal-cell dash-cal-cell--empty" aria-hidden="true"></div>
                <?php endfor; ?>
            </div>
        </div>

        <!-- MOBILE VERTICAL AGENDA LIST (NO HORIZONTAL SCROLL) -->
        <div class="dash-cal-mobile">
            <?php
            $mobileAgendaDays = [];
            for ($day = 1; $day <= $calDaysInMonth; $day++) {
                $dayIso = sprintf('%04d-%02d-%02d', $calYear, $calMonthNum, $day);
                $dShifts = $monthShiftsByDay[$dayIso] ?? [];
                $dLeaves = $monthTimeOffByDay[$dayIso] ?? [];
                $dHolidays = $monthHolidaysByDay[$dayIso] ?? [];
                if (!empty($dShifts) || !empty($dLeaves) || !empty($dHolidays) || $dayIso === $todayStr) {
                    $mobileAgendaDays[] = [
                        'iso'      => $dayIso,
                        'day'      => $day,
                        'dow'      => date('D', strtotime($dayIso)),
                        'shifts'   => $dShifts,
                        'leaves'   => $dLeaves,
                        'holidays' => $dHolidays,
                        'today'    => ($dayIso === $todayStr),
                    ];
                }
            }
            ?>

            <?php if (!empty($mobileAgendaDays)): ?>
                <div class="mobile-agenda-list">
                    <?php foreach ($mobileAgendaDays as $item):
                        $itemClasses = ['mobile-agenda-row'];
                        if ($item['today']) {
                            $itemClasses[] = 'mobile-agenda-row--today';
                        } elseif (!empty($item['leaves'])) {
                            $itemClasses[] = 'mobile-agenda-row--leave';
                        }
                    ?>
                        <div class="<?= implode(' ', $itemClasses) ?>">
                            <div class="mobile-agenda-date">
                                <span class="mobile-agenda-dow"><?= htmlspecialchars($item['dow']) ?></span>
                                <strong class="mobile-agenda-num"><?= $item['day'] ?></strong>
                                <?php if ($item['today']): ?>
                                    <span class="pill-today">Today</span>
                                <?php endif; ?>
                            </div>

                            <div class="mobile-agenda-items">
                                <?php foreach ($item['holidays'] as $hol): ?>
                                    <div class="cal-event cal-event--holiday">
                                        <span class="cal-event-title"><?= htmlspecialchars((string)$hol['holiday_name']) ?> &mdash; Holiday</span>
                                    </div>
                                <?php endforeach; ?>

                                <?php foreach ($item['leaves'] as $lv):
                                    $lvStatus = ($lv['status'] ?? 'pending') === 'approved' ? 'approved' : 'pending';
                                ?>
                                    <div class="cal-event cal-event--leave cal-event--<?= $lvStatus ?>">
                                        <span class="cal-event-title">
                                            <?= htmlspecialchars($lv['type_name']) ?> &mdash; <?= ucfirst($lvStatus) ?>
                                        </span>
                                        <?php if (!empty($lv['total_hours'])): ?>
                                            <span class="cal-event-sub"><?= number_format((float)$lv['total_hours'], 1) ?> hrs</span>
                                        <?php endif; ?>
                                    </div>
                                <?php endforeach; ?>

                                <?php foreach ($item['shifts'] as $sh):
                                    $timeRange = date('g:i A', strtotime($sh['start_time'])) . ' – ' . date('g:i A', strtotime($sh['end_time']));
                                ?>
                                    <div class="cal-event cal-event--shift">
                                        <span class="cal-event-time"><?= htmlspecialchars($timeRange) ?></span>
                                        <span class="cal-event-sub">
                                            <?= htmlspecialchars($sh['template_name'] ?? 'Shift') ?>
                                            <?php if (!empty($sh['location'])): ?>
                                                &bull; <?= htmlspecialchars($sh['location']) ?>
                                            <?php endif; ?>
                                        </span>
                                    </div>
                                <?php endforeach; ?>

                                <?php if (empty($item['leaves']) && empty($item['shifts']) && empty($item['holidays']) && $item['today']): ?>
                                    <span class="mobile-agenda-free">No shift or time off scheduled today.</span>
                                <?php endif; ?>
                            </div>
                        </div>
                    <?php endforeach; ?>
                </div>
            <?php else: ?>
                <p class="empty-state">No shifts, time off, or holidays scheduled for <?= htmlspecialchars($calMonthLabel) ?>.</p>
            <?php endif; ?>
        </div>
    </section>

    <!-- MAIN DASHBOARD CONTENT GRID -->
    <div class="dash-main-grid">

        <!-- COLUMN 1: UPCOMING SCHEDULE -->
        <div class="card">
            <div class="card-head">
                <h3>Upcoming Shift Schedule</h3>
                <a href="schedule.php" class="card-action-link">Full Roster &rarr;</a>
            </div>

            <?php if (!empty($upcomingShifts)): ?>
                <div class="table-responsive mobile-card-table-wrap">
                    <table class="mobile-card-table">
                        <thead>
                            <tr>
                                <th>Date &amp; Day</th>
                                <th>Shift Pattern</th>
                                <th>Hours</th>
                                <th>Location</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($upcomingShifts as $shift):
                                $isToday = ($shift['shift_date'] === $todayStr);
                            ?>
                                <tr class="<?= $isToday ? 'row-today' : '' ?>">
                                    <td data-label="Date & Day" class="mobile-card-primary">
                                        <span>
                                            <strong><?= date('M j, Y', strtotime($shift['shift_date'])) ?></strong>
                                            (<?= date('D', strtotime($shift['shift_date'])) ?>)
                                            <?php if ($isToday): ?>
                                                <span class="pill-today">Today</span>
                                            <?php endif; ?>
                                        </span>
                                    </td>
                                    <td data-label="Shift Pattern">
                                        <span class="pill-shift"><?= htmlspecialchars($shift['template_name'] ?? 'Standard Shift') ?></span>
                                    </td>
                                    <td data-label="Hours"><?= date('g:i A', strtotime($shift['start_time'])) ?> &ndash; <?= date('g:i A', strtotime($shift['end_time'])) ?></td>
                                    <td data-label="Location"><?= htmlspecialchars($shift['location'] ?? 'Headquarters') ?></td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php else: ?>
                <p class="empty-state">No upcoming shifts scheduled.</p>
            <?php endif; ?>
        </div>

        <!-- COLUMN 2: LEAVE BALANCES -->
        <div class="card">
            <div class="card-head">
                <h3>Leave Balances (<?= $currentYear ?>)</h3>
                <a href="request_leave.php" class="card-action-link">Request PTO</a>
            </div>

            <?php if (!empty($leaveBalances)): ?>
                <div class="table-responsive mobile-card-table-wrap">
                    <table class="mobile-card-table">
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
                                    <td data-label="Category" class="mobile-card-primary">
                                        <strong><?= htmlspecialchars($b['type_name']) ?></strong>
                                    </td>
                                    <td data-label="Allocated"><?= number_format($b['total_allocated'], 1) ?>h</td>
                                    <td data-label="Remaining" class="mobile-card-accent">
                                        <strong class="leave-remaining"><?= number_format($remaining, 1) ?>h</strong>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php else: ?>
                <p class="empty-state">No leave balances found.</p>
            <?php endif; ?>
        </div>

        <!-- COLUMN 3: PROFILE SUMMARY -->
        <div class="dash-side-stack">
            <div class="card">
                <div class="card-head">
                    <h3>Profile Summary</h3>
                </div>
                <div class="profile-rows">
                    <div class="profile-row">
                        <span class="profile-key">Manager</span>
                        <span class="profile-val"><?= htmlspecialchars($empDetails['mgr_first'] ? $empDetails['mgr_first'] . ' ' . $empDetails['mgr_last'] : 'None') ?></span>
                    </div>
                    <div class="profile-row">
                        <span class="profile-key">Hire Date</span>
                        <span class="profile-val"><?= $empDetails ? date('M j, Y', strtotime($empDetails['hire_date'])) : 'N/A' ?></span>
                    </div>
                    <div class="profile-row">
                        <span class="profile-key">Status</span>
                        <span class="profile-val"><span class="pill-shift"><?= htmlspecialchars(ucwords($empDetails['employment_status'] ?? 'active')) ?></span></span>
                    </div>
                </div>
            </div>
        </div>

    </div>

    <!-- BOTTOM SECTION: SUPERVISOR APPROVAL QUEUE -->
    <?php if ($canApproveLeave): ?>
        <div class="card">
            <div class="card-head">
                <h3>Pending Leave Approvals Queue</h3>
                <a href="approve_leave.php" class="card-action-link">Manage All Approvals &rarr;</a>
            </div>

            <?php if (!empty($pendingApprovals)): ?>
                <div class="table-responsive mobile-card-table-wrap">
                    <table class="mobile-card-table">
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
                                    <td data-label="Employee" class="mobile-card-primary">
                                        <strong><?= htmlspecialchars($req['first_name'] . ' ' . $req['last_name']) ?></strong>
                                    </td>
                                    <td data-label="Category"><?= htmlspecialchars($req['type_name']) ?></td>
                                    <td data-label="Dates"><?= date('M j, Y', strtotime($req['start_date'])) ?> &ndash; <?= date('M j, Y', strtotime($req['end_date'])) ?></td>
                                    <td data-label="Total Hours" class="mobile-card-accent">
                                        <strong><?= number_format($req['total_hours'], 1) ?> hrs</strong>
                                    </td>
                                    <td data-label="Reason / Notes"><?= htmlspecialchars($req['reason'] ?? 'N/A') ?></td>
                                    <td data-label="Action">
                                        <a href="approve_leave.php" class="card-action-link">Review Request &rarr;</a>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php else: ?>
                <p class="empty-state">No pending leave requests requiring approval.</p>
            <?php endif; ?>
        </div>
    <?php endif; ?>

</div>

<script>
document.addEventListener('DOMContentLoaded', function () {
    const cells = document.querySelectorAll('.dash-cal-cell[data-cal-day]');
    cells.forEach(function (cell) {
        cell.addEventListener('click', function () {
            const wasSelected = cell.classList.contains('is-selected-day');
            cells.forEach(function (c) { c.classList.remove('is-selected-day'); });
            if (!wasSelected) {
                cell.classList.add('is-selected-day');
            }
        });
    });
});
</script>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>
