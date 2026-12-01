<?php
// includes/header.php - Global Layout Header & Navigation
require_once __DIR__ . '/auth.php';

$canViewAlertBell = isset($_SESSION['user_id']) && (hasRole('admin') || hasRole('manager'));
$unreadNotifCount = 0;

if ($canViewAlertBell && isset($pdo) && ($pdo instanceof PDO)) {
    require_once __DIR__ . '/in_app_notifications.php';
    $unreadNotifCount = getUnreadNotificationCount($pdo, (int)$_SESSION['user_id']);
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= htmlspecialchars($pageTitle ?? 'HR Management System') ?></title>
    <link rel="stylesheet" href="css/style.css">
    <style>
        .nav-bell-link {
            position: relative;
            display: inline-flex;
            align-items: center;
            justify-content: center;
            margin-left: 0.75rem;
            padding: 0.25rem 0.45rem;
            color: inherit;
            text-decoration: none;
            vertical-align: middle;
        }
        .nav-bell-badge {
            margin-left: 0.25rem;
            background: #e53e3e;
            color: #ffffff;
            border-radius: 999px;
            padding: 0.05rem 0.42rem;
            font-size: 0.72rem;
            font-weight: 700;
            line-height: 1.2;
        }
    </style>
</head>
<body>

<?php if (isset($_SESSION['user_id'])): ?>
<nav class="navbar">
    <div class="nav-brand">
        <a href="dashboard.php" style="color: white; text-decoration: none; font-weight: 700;">HR Management Portal</a>
    </div>

    <div class="nav-menu">
        <a href="dashboard.php" class="nav-link">Dashboard</a>
        <a href="time_clock.php" class="nav-link">Time Clock</a>
        <a href="schedule.php" class="nav-link">Schedule</a>
        <a href="request_leave.php" class="nav-link">Request Time Off</a>
        <a href="announcements.php" class="nav-link">Announcements</a>

        <!-- Manager Role Dropdown -->
        <?php if (hasRole('manager') || hasRole('admin') || hasRole('hr_specialist')): ?>
            <div class="dropdown">
                <button class="dropdown-toggle">Manager ▼</button>
                <div class="dropdown-menu">
                    <a href="admin_time_entry.php">Timesheets & Time Entry</a>
                    <a href="payroll_report.php">Payroll & Wage Summary</a>
                    <a href="kiosk_clock.php" target="_blank">Launch Kiosk PIN Terminal ↗</a>
                    <a href="schedule.php">Schedules Roster</a>
                    <a href="employees.php">Staff Directory</a>
                    <div class="dropdown-divider"></div>
                    <a href="admin_add_leave.php">Add Employee Time Off</a>
                    <a href="approve_leave.php">Approve Time Off</a>
                    <a href="leave_calendar.php">Leave Calendar</a>
                </div>
            </div>
        <?php endif; ?>

        <!-- Admin Audit Log Link -->
        <?php if (hasRole('admin')): ?>
            <a href="audit_log.php" class="nav-link">Audit Log</a>
        <?php endif; ?>
    </div>

    <div class="user-info">
        Signed in as <strong><?= htmlspecialchars($_SESSION['first_name'] ?? 'User') ?></strong>
        <?php if ($canViewAlertBell): ?>
            <a href="notifications.php" class="nav-bell-link" title="Notifications" aria-label="Notifications">
                <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                    <path d="M18 8A6 6 0 0 0 6 8c0 7-3 9-3 9h18s-3-2-3-9"></path>
                    <path d="M13.73 21a2 2 0 0 1-3.46 0"></path>
                </svg>
                <?php if ($unreadNotifCount > 0): ?>
                    <span class="nav-bell-badge"><?= $unreadNotifCount > 99 ? '99+' : (int)$unreadNotifCount ?></span>
                <?php endif; ?>
            </a>
        <?php endif; ?>
        <a href="settings.php" class="nav-link" style="margin-left: 0.75rem;">Settings</a>
        <a href="logout.php" class="btn-logout" style="margin-left: 0.5rem;">Logout</a>
    </div>
</nav>
<?php endif; ?>

<main class="main-content">
