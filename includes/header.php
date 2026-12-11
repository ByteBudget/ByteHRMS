<?php
// includes/header.php - Global Layout Header & Navigation
require_once __DIR__ . '/auth.php';

$canViewAlertBell = isset($_SESSION['user_id']) && (hasRole('admin') || hasRole('manager'));
$unreadNotifCount = 0;

if ($canViewAlertBell && isset($pdo) && ($pdo instanceof PDO)) {
    require_once __DIR__ . '/in_app_notifications.php';
    $unreadNotifCount = getUnreadNotificationCount($pdo, (int)$_SESSION['user_id']);
}

$currentPage = basename($_SERVER['PHP_SELF'] ?? '');
$isManagerOrHr = isset($_SESSION['user_id']) && (hasRole('manager') || hasRole('admin') || hasRole('hr_specialist'));
$isAdmin = isset($_SESSION['user_id']) && hasRole('admin');
$firstName = $_SESSION['first_name'] ?? 'User';
$userInitial = strtoupper(substr($firstName, 0, 1)) ?: 'U';

function hrms_is_active(string $page, array $extraPages = []): string {
    $pages = array_merge([$page], $extraPages);
    return in_array($GLOBALS['currentPage'], $pages, true) ? 'is-active' : '';
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= htmlspecialchars($pageTitle ?? 'HR Management System') ?></title>
    <link rel="stylesheet" href="css/style.css">
</head>
<body>

<?php if (isset($_SESSION['user_id'])): ?>
<header class="topbar">
    <div class="topbar-left">
        <button type="button" class="mobile-menu-btn" id="mobileMoreBtn" aria-label="Open navigation menu" aria-expanded="false">
            <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                <line x1="3" y1="6" x2="21" y2="6"></line>
                <line x1="3" y1="12" x2="21" y2="12"></line>
                <line x1="3" y1="18" x2="21" y2="18"></line>
            </svg>
        </button>
        <a href="dashboard.php" class="brand-link">
            <span class="brand-mark" aria-hidden="true">HR</span>
            <span class="brand-title">HR Management Portal</span>
        </a>
    </div>

    <div class="topbar-right">
        <span class="user-greeting">Welcome, <strong><?= htmlspecialchars($firstName) ?></strong></span>

        <?php if ($canViewAlertBell): ?>
            <a href="notifications.php" class="nav-bell-link <?= hrms_is_active('notifications.php') ?>" title="Notifications" aria-label="Notifications">
                <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                    <path d="M18 8A6 6 0 0 0 6 8c0 7-3 9-3 9h18s-3-2-3-9"></path>
                    <path d="M13.73 21a2 2 0 0 1-3.46 0"></path>
                </svg>
                <?php if ($unreadNotifCount > 0): ?>
                    <span class="nav-bell-badge"><?= $unreadNotifCount > 99 ? '99+' : (int)$unreadNotifCount ?></span>
                <?php endif; ?>
            </a>
        <?php endif; ?>

        <a href="settings.php" class="topbar-pill-link <?= hrms_is_active('settings.php') ?>">Settings</a>
        <a href="logout.php" class="btn-logout">Logout</a>
        <span class="user-avatar" title="<?= htmlspecialchars($firstName) ?>" aria-hidden="true"><?= htmlspecialchars($userInitial) ?></span>
    </div>
</header>

<div class="mobile-drawer-backdrop" id="mobileDrawerBackdrop" hidden></div>
<aside class="mobile-drawer" id="mobileDrawer" aria-label="Full navigation" hidden>
    <div class="mobile-drawer-header">
        <div>
            <div class="drawer-name"><?= htmlspecialchars($firstName) ?></div>
            <div class="drawer-sub">Navigation &amp; Tools</div>
        </div>
        <button type="button" class="drawer-close-btn" id="mobileDrawerClose" aria-label="Close navigation menu">&times;</button>
    </div>

    <div class="drawer-section">
        <div class="drawer-label">Workspace</div>
        <a href="dashboard.php" class="drawer-link <?= hrms_is_active('dashboard.php') ?>">Dashboard</a>
        <?php if ($isManagerOrHr): ?>
            <a href="employees.php" class="drawer-link <?= hrms_is_active('employees.php', ['add_employee.php', 'edit_employee.php']) ?>">Employee Directory</a>
        <?php endif; ?>
        <a href="request_leave.php" class="drawer-link <?= hrms_is_active('request_leave.php') ?>">Time Off</a>
        <a href="schedule.php" class="drawer-link <?= hrms_is_active('schedule.php') ?>">Shifts</a>
        <a href="time_clock.php" class="drawer-link <?= hrms_is_active('time_clock.php') ?>">Time Clock</a>
        <a href="announcements.php" class="drawer-link <?= hrms_is_active('announcements.php') ?>">Announcements</a>
    </div>

    <?php if ($isManagerOrHr): ?>
    <div class="drawer-section">
        <div class="drawer-label">Manager Tools</div>
        <a href="admin_time_entry.php" class="drawer-link <?= hrms_is_active('admin_time_entry.php') ?>">Timesheets &amp; Entry</a>
        <a href="payroll_report.php" class="drawer-link <?= hrms_is_active('payroll_report.php') ?>">Payroll Summary</a>
        <a href="approve_leave.php" class="drawer-link <?= hrms_is_active('approve_leave.php') ?>">Approve Time Off</a>
        <a href="admin_add_leave.php" class="drawer-link <?= hrms_is_active('admin_add_leave.php') ?>">Add Time Off</a>
        <a href="leave_calendar.php" class="drawer-link <?= hrms_is_active('leave_calendar.php') ?>">Leave Calendar</a>
        <a href="benefit_enrollments.php" class="drawer-link <?= hrms_is_active('benefit_enrollments.php') ?>">Benefit Enrollments</a>
        <a href="citations.php" class="drawer-link <?= hrms_is_active('citations.php') ?>">Write-Ups</a>
        <a href="kiosk_clock.php" target="_blank" rel="noopener" class="drawer-link">Kiosk PIN Terminal &#8599;</a>
    </div>
    <?php endif; ?>

    <div class="drawer-section">
        <div class="drawer-label">Account &amp; System</div>
        <?php if ($isAdmin): ?>
            <a href="audit_log.php" class="drawer-link <?= hrms_is_active('audit_log.php') ?>">Audit Log</a>
        <?php endif; ?>
        <a href="settings.php" class="drawer-link <?= hrms_is_active('settings.php') ?>">Settings</a>
        <a href="logout.php" class="drawer-link drawer-link--danger">Logout</a>
    </div>
</aside>

<div class="app-shell">
    <aside class="desktop-sidebar" aria-label="Primary navigation">
        <div class="sidebar-group">
            <a href="dashboard.php" class="side-nav-link <?= hrms_is_active('dashboard.php') ?>">
                <span class="side-nav-icon" aria-hidden="true">
                    <svg width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M3 10.5L12 3l9 7.5V20a1 1 0 0 1-1 1h-5v-6H9v6H4a1 1 0 0 1-1-1v-9.5z"/></svg>
                </span>
                <span>Dashboard</span>
            </a>

            <?php if ($isManagerOrHr): ?>
                <a href="employees.php" class="side-nav-link <?= hrms_is_active('employees.php', ['add_employee.php', 'edit_employee.php']) ?>">
                    <span class="side-nav-icon" aria-hidden="true">
                        <svg width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M17 21v-2a4 4 0 0 0-4-4H5a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/><path d="M23 21v-2a4 4 0 0 0-3-3.87"/><path d="M16 3.13a4 4 0 0 1 0 7.75"/></svg>
                    </span>
                    <span>Employee Directory</span>
                </a>
            <?php endif; ?>

            <a href="request_leave.php" class="side-nav-link <?= hrms_is_active('request_leave.php', ['leave_calendar.php']) ?>">
                <span class="side-nav-icon" aria-hidden="true">
                    <svg width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="12" cy="12" r="9"/><path d="M12 7v5l3 3"/></svg>
                </span>
                <span>Time Off</span>
            </a>

            <a href="schedule.php" class="side-nav-link <?= hrms_is_active('schedule.php') ?>">
                <span class="side-nav-icon" aria-hidden="true">
                    <svg width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><rect x="3" y="4" width="18" height="18" rx="2"/><path d="M16 2v4M8 2v4M3 10h18"/></svg>
                </span>
                <span>Shifts</span>
            </a>

            <a href="time_clock.php" class="side-nav-link <?= hrms_is_active('time_clock.php') ?>">
                <span class="side-nav-icon" aria-hidden="true">
                    <svg width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="12" cy="12" r="10"/><polyline points="12 6 12 12 16 14"/></svg>
                </span>
                <span>Time Clock</span>
            </a>

            <a href="announcements.php" class="side-nav-link <?= hrms_is_active('announcements.php') ?>">
                <span class="side-nav-icon" aria-hidden="true">
                    <svg width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M11 5L6 9H2v6h4l5 4V5z"/><path d="M15.54 8.46a5 5 0 0 1 0 7.07"/></svg>
                </span>
                <span>Announcements</span>
            </a>

            <?php if ($isManagerOrHr): ?>
                <div class="sidebar-divider"></div>
                <div class="sidebar-section-label">Manager Tools</div>
                <a href="admin_time_entry.php" class="side-nav-link <?= hrms_is_active('admin_time_entry.php') ?>">Timesheets &amp; Entry</a>
                <a href="payroll_report.php" class="side-nav-link <?= hrms_is_active('payroll_report.php') ?>">Payroll Summary</a>
                <a href="approve_leave.php" class="side-nav-link <?= hrms_is_active('approve_leave.php') ?>">Approve Time Off</a>
                <a href="admin_add_leave.php" class="side-nav-link <?= hrms_is_active('admin_add_leave.php') ?>">Add Time Off</a>
                <a href="leave_calendar.php" class="side-nav-link <?= hrms_is_active('leave_calendar.php') ?>">Leave Calendar</a>
                <a href="benefit_enrollments.php" class="side-nav-link <?= hrms_is_active('benefit_enrollments.php') ?>">Benefit Enrollments</a>
                <a href="citations.php" class="side-nav-link <?= hrms_is_active('citations.php') ?>">Write-Ups</a>
                <a href="kiosk_clock.php" target="_blank" rel="noopener" class="side-nav-link">Kiosk PIN Terminal &#8599;</a>
            <?php endif; ?>

            <?php if ($isAdmin): ?>
                <a href="audit_log.php" class="side-nav-link <?= hrms_is_active('audit_log.php') ?>">
                    <span class="side-nav-icon" aria-hidden="true">
                        <svg width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M3 3v18h18"/><path d="M7 16l4-4 3 3 5-6"/></svg>
                    </span>
                    <span>Audit Log</span>
                </a>
            <?php endif; ?>
        </div>

        <div class="sidebar-footer">
            <a href="settings.php" class="side-nav-link <?= hrms_is_active('settings.php') ?>">
                <span class="side-nav-icon" aria-hidden="true">
                    <svg width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="12" cy="12" r="3"/><path d="M19.4 15a1.65 1.65 0 0 0 .33 1.82l.06.06a2 2 0 1 1-2.83 2.83l-.06-.06a1.65 1.65 0 0 0-1.82-.33 1.65 1.65 0 0 0-1 1.51V21a2 2 0 0 1-4 0v-.09A1.65 1.65 0 0 0 9 19.4a1.65 1.65 0 0 0-1.82.33l-.06.06a2 2 0 1 1-2.83-2.83l.06-.06a1.65 1.65 0 0 0 .33-1.82 1.65 1.65 0 0 0-1.51-1H3a2 2 0 0 1 0-4h.09A1.65 1.65 0 0 0 4.6 9a1.65 1.65 0 0 0-.33-1.82l-.06-.06a2 2 0 1 1 2.83-2.83l.06.06a1.65 1.65 0 0 0 1.82.33H9a1.65 1.65 0 0 0 1-1.51V3a2 2 0 0 1 4 0v.09a1.65 1.65 0 0 0 1 1.51 1.65 1.65 0 0 0 1.82-.33l.06-.06a2 2 0 1 1 2.83 2.83l-.06.06a1.65 1.65 0 0 0-.33 1.82V9a1.65 1.65 0 0 0 1.51 1H21a2 2 0 0 1 0 4h-.09a1.65 1.65 0 0 0-1.51 1z"/></svg>
                </span>
                <span>Settings</span>
            </a>
        </div>
    </aside>

    <main class="main-content">
<?php endif; ?>
