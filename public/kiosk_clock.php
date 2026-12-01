<?php
// public/kiosk_clock.php - Light Split-Screen Employee Directory & PIN Punch Kiosk
require_once __DIR__ . '/../includes/auth.php';

$error     = '';
$success   = '';
$autoReset = false;

// View State: 'idle' (no user selected), 'pin' (user clicked, enter PIN), 'actions' (PIN verified, punch controls)
$viewState    = 'idle';
$selectedUser = null;
$employeeData = null;
$activeLog    = null;
$verifiedPin  = '';

// Fetch all active employees who have configured a 4-digit PIN
$activeEmployeesStmt = $pdo->query('
    SELECT u.user_id, u.username, e.employee_id, e.first_name, e.last_name, d.department_name
    FROM users u
    JOIN employees e ON u.user_id = e.user_id
    LEFT JOIN departments d ON e.department_id = d.department_id
    WHERE u.is_active = TRUE AND u.is_pin_set = TRUE AND e.employment_status != "terminated"
    ORDER BY e.first_name ASC, e.last_name ASC
');
$employeeDirectory = $activeEmployeesStmt->fetchAll();

// Map directory by user_id for quick lookup
$directoryById = [];
foreach ($employeeDirectory as $emp) {
    $directoryById[(int)$emp['user_id']] = $emp;
}

// Allow selecting a user via GET (?uid=123) or POST
$requestedUid = filter_input(INPUT_POST, 'user_id', FILTER_VALIDATE_INT)
    ?: filter_input(INPUT_GET, 'uid', FILTER_VALIDATE_INT);

if ($requestedUid && isset($directoryById[$requestedUid])) {
    $selectedUser = $directoryById[$requestedUid];
    $viewState    = 'pin';
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verifyCsrf();

    $postStep = $_POST['step'] ?? 'verify_pin';
    $userId   = filter_input(INPUT_POST, 'user_id', FILTER_VALIDATE_INT);
    $pin      = trim($_POST['pin_code'] ?? '');

    if (!$userId || !isset($directoryById[$userId])) {
        $error     = 'Please select your name from the employee list on the left.';
        $viewState = 'idle';
    } elseif (!preg_match('/^\d{4}$/', $pin)) {
        $error        = 'PIN must be exactly 4 numeric digits.';
        $selectedUser = $directoryById[$userId];
        $viewState    = 'pin';
    } else {
        $userStmt = $pdo->prepare('
            SELECT u.user_id, u.username, u.pin_code, e.employee_id, e.first_name, e.last_name, d.department_name
            FROM users u
            JOIN employees e ON u.user_id = e.user_id
            LEFT JOIN departments d ON e.department_id = d.department_id
            WHERE u.user_id = :uid AND u.is_active = TRUE
            LIMIT 1
        ');
        $userStmt->execute(['uid' => $userId]);
        $employeeData = $userStmt->fetch();

        if (!$employeeData || !password_verify($pin, $employeeData['pin_code'])) {
            $error        = 'Incorrect 4-digit PIN. Please try again.';
            $selectedUser = $directoryById[$userId];
            $viewState    = 'pin';

            logAudit(
                $pdo,
                'kiosk.pin_failed',
                'user',
                $userId,
                'Failed 4-digit PIN attempt on kiosk for user #' . $userId,
                null,
                ['user_id' => $userId],
                [
                    'user_id'           => $employeeData['user_id'] ?? $userId,
                    'username'          => $employeeData['username'] ?? null,
                    'actor_employee_id' => $employeeData['employee_id'] ?? null,
                ]
            );
        } else {
            $selectedUser = $employeeData;
            $verifiedPin  = $pin;
            $viewState    = 'actions';

            $empId = (int)$employeeData['employee_id'];
            $kioskActor = [
                'user_id'           => (int)$employeeData['user_id'],
                'username'          => $employeeData['username'] ?? null,
                'actor_employee_id' => $empId,
            ];

            // Helper closure to load current active log
            $fetchActiveLog = function () use ($pdo, $empId) {
                $stmt = $pdo->prepare('
                    SELECT * FROM time_attendance_logs
                    WHERE employee_id = :emp_id AND clock_out IS NULL
                    ORDER BY clock_in DESC LIMIT 1
                ');
                $stmt->execute(['emp_id' => $empId]);
                return $stmt->fetch();
            };

            $activeLog = $fetchActiveLog();

            if ($postStep === 'punch') {
                $action = $_POST['action'] ?? '';
                $name   = $employeeData['first_name'] . ' ' . $employeeData['last_name'];

                try {
                    if ($action === 'clock_in') {
                        if ($activeLog) {
                            $error = "{$name} is already clocked in.";
                        } else {
                            $shiftStmt = $pdo->prepare('SELECT shift_id FROM shift_assignments WHERE employee_id = :e AND shift_date = CURRENT_DATE() LIMIT 1');
                            $shiftStmt->execute(['e' => $empId]);
                            $shiftId = $shiftStmt->fetchColumn() ?: null;

                            $ins = $pdo->prepare('
                                INSERT INTO time_attendance_logs (employee_id, shift_id, clock_in, log_status)
                                VALUES (:e, :s, NOW(), "clocked_in")
                            ');
                            $ins->execute(['e' => $empId, 's' => $shiftId]);
                            $newLogId = $pdo->lastInsertId();

                            logAudit(
                                $pdo,
                                'kiosk.clock_in',
                                'time_attendance_log',
                                $newLogId,
                                'Kiosk clock-in for employee #' . $empId . ' (log #' . $newLogId . ')',
                                null,
                                [
                                    'log_id'      => (int)$newLogId,
                                    'employee_id' => $empId,
                                    'shift_id'    => $shiftId ? (int)$shiftId : null,
                                    'log_status'  => 'clocked_in',
                                ],
                                $kioskActor
                            );

                            $success   = "Welcome, {$name}! Clocked IN at " . date('g:i A') . '.';
                            $autoReset = true;
                        }
                    } elseif ($action === 'start_break') {
                        if (!$activeLog || $activeLog['log_status'] === 'on_break') {
                            $error = 'Cannot start break. You must be actively clocked in.';
                        } else {
                            $upd = $pdo->prepare('
                                UPDATE time_attendance_logs
                                SET break_start = NOW(), log_status = "on_break"
                                WHERE log_id = :id
                            ');
                            $upd->execute(['id' => $activeLog['log_id']]);

                            logAudit(
                                $pdo,
                                'kiosk.break_start',
                                'time_attendance_log',
                                $activeLog['log_id'],
                                'Kiosk break started for employee #' . $empId . ' (log #' . $activeLog['log_id'] . ')',
                                ['log_status' => $activeLog['log_status']],
                                [
                                    'log_id'      => (int)$activeLog['log_id'],
                                    'employee_id' => $empId,
                                    'log_status'  => 'on_break',
                                ],
                                $kioskActor
                            );

                            $success   = "{$name} started break at " . date('g:i A') . '.';
                            $autoReset = true;
                        }
                    } elseif ($action === 'end_break') {
                        if (!$activeLog || $activeLog['log_status'] !== 'on_break') {
                            $error = 'You are not currently recorded as being on break.';
                        } else {
                            $bStart         = strtotime($activeLog['break_start']);
                            $bEnd           = time();
                            $addedMins      = round(($bEnd - $bStart) / 60);
                            $totalBreakMins = (int)$activeLog['break_duration_minutes'] + $addedMins;

                            $upd = $pdo->prepare('
                                UPDATE time_attendance_logs
                                SET break_end = NOW(),
                                    break_duration_minutes = :bMins,
                                    log_status = "clocked_in"
                                WHERE log_id = :id
                            ');
                            $upd->execute(['bMins' => $totalBreakMins, 'id' => $activeLog['log_id']]);

                            logAudit(
                                $pdo,
                                'kiosk.break_end',
                                'time_attendance_log',
                                $activeLog['log_id'],
                                'Kiosk break ended for employee #' . $empId . ' (+' . $addedMins . ' mins, log #' . $activeLog['log_id'] . ')',
                                [
                                    'log_status'             => 'on_break',
                                    'break_duration_minutes' => (int)$activeLog['break_duration_minutes'],
                                ],
                                [
                                    'log_id'                 => (int)$activeLog['log_id'],
                                    'employee_id'            => $empId,
                                    'log_status'             => 'clocked_in',
                                    'added_break_minutes'    => (int)$addedMins,
                                    'break_duration_minutes' => $totalBreakMins,
                                ],
                                $kioskActor
                            );

                            $success   = "Welcome back, {$name}! Break ended at " . date('g:i A') . '.';
                            $autoReset = true;
                        }
                    } elseif ($action === 'clock_out') {
                        if (!$activeLog) {
                            $error = "{$name} is not clocked in.";
                        } else {
                            $clockInTs  = strtotime($activeLog['clock_in']);
                            $clockOutTs = time();
                            $breakMins  = (int)$activeLog['break_duration_minutes'];

                            if ($activeLog['log_status'] === 'on_break' && $activeLog['break_start']) {
                                $breakMins += round(($clockOutTs - strtotime($activeLog['break_start'])) / 60);
                            }

                            $totalSec      = $clockOutTs - $clockInTs;
                            $totalHours    = round(($totalSec / 3600) - ($breakMins / 60), 2);
                            if ($totalHours < 0) { $totalHours = 0.00; }
                            $overtimeHours = ($totalHours > 8.0) ? round($totalHours - 8.0, 2) : 0.00;

                            $upd = $pdo->prepare('
                                UPDATE time_attendance_logs
                                SET clock_out = NOW(),
                                    break_duration_minutes = :b,
                                    total_hours_worked = :t,
                                    overtime_hours = :o,
                                    log_status = "clocked_out"
                                WHERE log_id = :id
                            ');
                            $upd->execute([
                                'b'  => $breakMins,
                                't'  => $totalHours,
                                'o'  => $overtimeHours,
                                'id' => $activeLog['log_id']
                            ]);

                            logAudit(
                                $pdo,
                                'kiosk.clock_out',
                                'time_attendance_log',
                                $activeLog['log_id'],
                                'Kiosk clock-out for employee #' . $empId . ' (' . $totalHours . ' net hrs, log #' . $activeLog['log_id'] . ')',
                                [
                                    'log_status'             => $activeLog['log_status'],
                                    'break_duration_minutes' => (int)$activeLog['break_duration_minutes'],
                                ],
                                [
                                    'log_id'                 => (int)$activeLog['log_id'],
                                    'employee_id'            => $empId,
                                    'log_status'             => 'clocked_out',
                                    'break_duration_minutes' => $breakMins,
                                    'total_hours_worked'     => $totalHours,
                                    'overtime_hours'         => $overtimeHours,
                                ],
                                $kioskActor
                            );

                            $success   = "Goodbye, {$name}! Clocked OUT. Net Hours: {$totalHours} hrs.";
                            $autoReset = true;
                        }
                    }

                    // Refresh active log so the visible buttons immediately reflect the new state
                    $activeLog = $fetchActiveLog();
                } catch (Exception $e) {
                    $error = 'Punch operation failed: ' . $e->getMessage();
                }
            }
        }
    }
}

$isClockedIn = (bool)$activeLog;
$isOnBreak   = ($activeLog && ($activeLog['log_status'] ?? '') === 'on_break');
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Employee Punch Terminal Kiosk</title>
    <style>
        :root {
            --bg-page: #f1f5f9;
            --bg-card: #ffffff;
            --border: #e2e8f0;
            --primary: #2b6cb0;
            --primary-hover: #2c5282;
            --primary-soft: #ebf8ff;
            --primary-border: #3182ce;
            --text-main: #1e293b;
            --text-muted: #64748b;
            --green: #2f855a;
            --green-bg: #f0fff4;
            --green-border: #9ae6b4;
            --amber: #b7791f;
            --amber-bg: #fffbeb;
            --amber-border: #f6e05e;
            --red: #c53030;
            --red-bg: #fff5f5;
            --red-border: #feb2b2;
        }

        * { box-sizing: border-box; }

        body {
            font-family: system-ui, -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, sans-serif;
            background: var(--bg-page);
            color: var(--text-main);
            margin: 0;
            min-height: 100vh;
            display: flex;
            flex-direction: column;
        }

        /* Top Bar */
        .kiosk-topbar {
            background: var(--bg-card);
            border-bottom: 1px solid var(--border);
            padding: 0.9rem 1.75rem;
            display: flex;
            justify-content: space-between;
            align-items: center;
            flex-wrap: wrap;
            gap: 0.75rem;
        }
        .kiosk-brand {
            display: flex;
            align-items: center;
            gap: 0.65rem;
        }
        .kiosk-brand-badge {
            background: var(--primary);
            color: #fff;
            font-weight: 700;
            font-size: 0.85rem;
            padding: 0.35rem 0.65rem;
            border-radius: 6px;
            letter-spacing: 0.03em;
        }
        .kiosk-brand h1 {
            margin: 0;
            font-size: 1.15rem;
            color: var(--text-main);
        }
        .kiosk-clock-box {
            text-align: right;
        }
        .kiosk-clock-time {
            font-size: 1.35rem;
            font-weight: 700;
            color: var(--primary);
            font-variant-numeric: tabular-nums;
        }
        .kiosk-clock-date {
            font-size: 0.8rem;
            color: var(--text-muted);
        }

        /* Split Shell */
        .kiosk-shell {
            flex: 1;
            max-width: 1180px;
            width: 100%;
            margin: 1.5rem auto;
            padding: 0 1.25rem;
            display: grid;
            grid-template-columns: 360px 1fr;
            gap: 1.5rem;
            align-items: stretch;
        }
        @media (max-width: 840px) {
            .kiosk-shell {
                grid-template-columns: 1fr;
            }
        }

        .panel {
            background: var(--bg-card);
            border: 1px solid var(--border);
            border-radius: 12px;
            box-shadow: 0 2px 8px rgba(15, 23, 42, 0.05);
            display: flex;
            flex-direction: column;
            overflow: hidden;
        }

        /* Left Pane: Employee List */
        .roster-header {
            padding: 1.1rem 1.25rem 0.85rem;
            border-bottom: 1px solid var(--border);
        }
        .roster-header h2 {
            margin: 0 0 0.65rem 0;
            font-size: 1rem;
            color: var(--text-main);
        }
        .roster-search {
            width: 100%;
            padding: 0.55rem 0.75rem;
            border: 1px solid #cbd5e1;
            border-radius: 8px;
            font-size: 0.9rem;
            background: #f8fafc;
            color: var(--text-main);
        }
        .roster-search:focus {
            outline: none;
            border-color: var(--primary-border);
            background: #fff;
        }

        .roster-list {
            padding: 0.75rem;
            overflow-y: auto;
            max-height: calc(100vh - 215px);
            display: flex;
            flex-direction: column;
            gap: 0.45rem;
        }
        @media (max-width: 840px) {
            .roster-list { max-height: 280px; }
        }

        .user-tile {
            display: flex;
            align-items: center;
            gap: 0.75rem;
            width: 100%;
            text-align: left;
            text-decoration: none;
            background: #ffffff;
            border: 1px solid var(--border);
            border-radius: 8px;
            padding: 0.65rem 0.8rem;
            color: var(--text-main);
            cursor: pointer;
            transition: all 0.15s ease;
        }
        .user-tile:hover {
            border-color: #90cdf4;
            background: #f8fafc;
        }
        .user-tile.active {
            background: var(--primary-soft);
            border: 2px solid var(--primary-border);
        }
        .user-avatar {
            width: 38px;
            height: 38px;
            border-radius: 50%;
            background: #e2e8f0;
            color: var(--primary);
            font-weight: 700;
            font-size: 0.88rem;
            display: flex;
            align-items: center;
            justify-content: center;
            flex-shrink: 0;
        }
        .user-tile.active .user-avatar {
            background: var(--primary);
            color: #fff;
        }
        .user-tile-name {
            font-weight: 600;
            font-size: 0.94rem;
            display: block;
        }
        .user-tile-meta {
            font-size: 0.78rem;
            color: var(--text-muted);
            display: block;
        }

        /* Right Pane: Action Stage */
        .stage-body {
            flex: 1;
            padding: 2rem;
            display: flex;
            flex-direction: column;
            justify-content: center;
            align-items: center;
        }

        .idle-box {
            text-align: center;
            max-width: 380px;
            padding: 2rem 1rem;
        }
        .idle-icon {
            width: 64px;
            height: 64px;
            border-radius: 16px;
            background: var(--primary-soft);
            color: var(--primary);
            font-size: 1.75rem;
            display: flex;
            align-items: center;
            justify-content: center;
            margin: 0 auto 1rem;
        }
        .idle-box h2 {
            margin: 0 0 0.5rem;
            font-size: 1.35rem;
            color: var(--text-main);
        }
        .idle-box p {
            margin: 0;
            color: var(--text-muted);
            font-size: 0.95rem;
            line-height: 1.5;
        }

        /* Selected User Header Banner */
        .selected-header {
            width: 100%;
            max-width: 480px;
            background: #f8fafc;
            border: 1px solid var(--border);
            border-radius: 10px;
            padding: 1rem 1.25rem;
            margin-bottom: 1.25rem;
            display: flex;
            justify-content: space-between;
            align-items: center;
            gap: 1rem;
        }
        .selected-header h3 {
            margin: 0;
            font-size: 1.15rem;
            color: var(--text-main);
        }
        .selected-header small {
            color: var(--text-muted);
            font-size: 0.82rem;
        }

        .status-pill {
            padding: 0.35rem 0.75rem;
            border-radius: 999px;
            font-size: 0.8rem;
            font-weight: 700;
            white-space: nowrap;
        }
        .status-out { background: #e2e8f0; color: #475569; }
        .status-in { background: var(--green-bg); color: var(--green); border: 1px solid var(--green-border); }
        .status-break { background: var(--amber-bg); color: var(--amber); border: 1px solid var(--amber-border); }

        /* PIN Pad */
        .pin-wrapper {
            width: 100%;
            max-width: 340px;
            text-align: center;
        }
        .pin-label {
            font-size: 0.85rem;
            font-weight: 600;
            color: var(--text-muted);
            margin-bottom: 0.5rem;
        }
        .pin-dots {
            display: flex;
            justify-content: center;
            gap: 0.75rem;
            margin-bottom: 1.25rem;
        }
        .pin-dot {
            width: 44px;
            height: 48px;
            border: 2px solid #cbd5e1;
            border-radius: 8px;
            background: #f8fafc;
            display: flex;
            align-items: center;
            justify-content: center;
            font-size: 1.5rem;
            font-weight: 700;
            color: var(--primary);
        }
        .pin-dot.filled {
            border-color: var(--primary-border);
            background: var(--primary-soft);
        }

        .keypad {
            display: grid;
            grid-template-columns: repeat(3, 1fr);
            gap: 0.6rem;
            margin-bottom: 1.25rem;
        }
        .key-btn {
            background: #f8fafc;
            color: var(--text-main);
            border: 1px solid #cbd5e1;
            font-size: 1.35rem;
            font-weight: 700;
            padding: 0.85rem 0;
            border-radius: 8px;
            cursor: pointer;
            transition: all 0.12s ease;
        }
        .key-btn:hover {
            background: #edf2f7;
            border-color: #94a3b8;
        }
        .key-btn:active {
            background: var(--primary);
            color: #fff;
            border-color: var(--primary);
        }
        .key-btn.key-clear {
            background: var(--red-bg);
            color: var(--red);
            border-color: var(--red-border);
            font-size: 1rem;
        }
        .key-btn.key-back {
            background: #f1f5f9;
            color: var(--text-muted);
            font-size: 1.1rem;
        }

        /* Action Buttons Stage */
        .actions-wrapper {
            width: 100%;
            max-width: 480px;
        }
        .punch-btn-grid {
            display: grid;
            grid-template-columns: repeat(3, 1fr);
            gap: 0.85rem;
            margin-bottom: 1.25rem;
        }
        @media (max-width: 540px) {
            .punch-btn-grid { grid-template-columns: 1fr; }
        }

        .punch-btn {
            border: 2px solid transparent;
            border-radius: 10px;
            padding: 1.2rem 0.75rem;
            cursor: pointer;
            text-align: center;
            font-family: inherit;
            transition: transform 0.12s ease, box-shadow 0.12s ease, opacity 0.12s ease;
            display: flex;
            flex-direction: column;
            align-items: center;
            gap: 0.35rem;
        }
        .punch-btn:hover:not(:disabled) {
            transform: translateY(-2px);
            box-shadow: 0 6px 14px rgba(15, 23, 42, 0.1);
        }
        .punch-btn:disabled {
            opacity: 0.42;
            cursor: not-allowed;
        }
        .punch-btn-icon {
            font-size: 1.5rem;
            line-height: 1;
        }
        .punch-btn-title {
            font-size: 0.98rem;
            font-weight: 700;
        }
        .punch-btn-sub {
            font-size: 0.75rem;
            opacity: 0.85;
        }

        .btn-in {
            background: var(--green-bg);
            border-color: #48bb78;
            color: #22543d;
        }
        .btn-break {
            background: var(--amber-bg);
            border-color: #ecc94b;
            color: #744210;
        }
        .btn-resume {
            background: var(--primary-soft);
            border-color: var(--primary-border);
            color: #2a4365;
        }
        .btn-out {
            background: var(--red-bg);
            border-color: #f56565;
            color: #742a2a;
        }

        .btn-primary {
            width: 100%;
            padding: 0.8rem;
            background: var(--primary);
            color: #fff;
            border: none;
            border-radius: 8px;
            font-size: 1rem;
            font-weight: 600;
            cursor: pointer;
        }
        .btn-primary:hover { background: var(--primary-hover); }

        .btn-secondary-link {
            display: block;
            text-align: center;
            margin-top: 0.85rem;
            padding: 0.6rem;
            border: 1px solid var(--border);
            border-radius: 8px;
            color: var(--text-muted);
            text-decoration: none;
            font-size: 0.85rem;
            font-weight: 600;
        }
        .btn-secondary-link:hover {
            background: #f8fafc;
            color: var(--text-main);
        }

        /* Alerts & Reset Banner */
        .alert-success, .alert-danger {
            width: 100%;
            max-width: 480px;
            padding: 0.85rem 1rem;
            border-radius: 8px;
            margin-bottom: 1rem;
            font-size: 0.92rem;
            font-weight: 600;
        }
        .alert-success {
            background: var(--green-bg);
            border: 1px solid var(--green-border);
            color: #22543d;
        }
        .alert-danger {
            background: var(--red-bg);
            border: 1px solid var(--red-border);
            color: #742a2a;
        }
        .reset-bar {
            width: 100%;
            max-width: 480px;
            background: #edf2f7;
            color: #475569;
            font-size: 0.82rem;
            font-weight: 600;
            text-align: center;
            padding: 0.5rem 0.75rem;
            border-radius: 6px;
            margin-top: 0.5rem;
        }
    </style>
</head>
<body>

<header class="kiosk-topbar">
    <div class="kiosk-brand">
        <span class="kiosk-brand-badge">ByteHRMS</span>
        <h1>Time Clock Kiosk</h1>
    </div>
    <div class="kiosk-clock-box">
        <div class="kiosk-clock-time" id="kiosk-clock"><?= date('g:i:s A') ?></div>
        <div class="kiosk-clock-date"><?= date('l, F j, Y') ?></div>
    </div>
</header>

<main class="kiosk-shell">
    <!-- LEFT COLUMN: EMPLOYEE DIRECTORY -->
    <section class="panel">
        <div class="roster-header">
            <h2>1. Select Your Name</h2>
            <input type="text" id="rosterSearch" class="roster-search" placeholder="Search name or department..." onkeyup="filterRoster()">
        </div>

        <div class="roster-list" id="rosterList">
            <?php if (empty($employeeDirectory)): ?>
                <div style="padding: 1.5rem; text-align: center; color: var(--text-muted); font-size: 0.9rem;">
                    No active employees with a configured PIN found.
                </div>
            <?php else: ?>
                <?php foreach ($employeeDirectory as $emp):
                    $uid      = (int)$emp['user_id'];
                    $isActive = ($selectedUser && (int)$selectedUser['user_id'] === $uid);
                    $initials = strtoupper(substr($emp['first_name'], 0, 1) . substr($emp['last_name'], 0, 1));
                ?>
                    <a href="kiosk_clock.php?uid=<?= $uid ?>"
                       class="user-tile <?= $isActive ? 'active' : '' ?>"
                       data-search="<?= htmlspecialchars(strtolower($emp['first_name'] . ' ' . $emp['last_name'] . ' ' . ($emp['department_name'] ?? '') . ' ' . $emp['username'])) ?>">
                        <div class="user-avatar"><?= htmlspecialchars($initials) ?></div>
                        <div>
                            <span class="user-tile-name"><?= htmlspecialchars($emp['first_name'] . ' ' . $emp['last_name']) ?></span>
                            <span class="user-tile-meta"><?= htmlspecialchars($emp['department_name'] ?? 'General Staff') ?></span>
                        </div>
                    </a>
                <?php endforeach; ?>
            <?php endif; ?>
        </div>
    </section>

    <!-- RIGHT COLUMN: PIN ENTRY & PUNCH ACTIONS -->
    <section class="panel">
        <div class="stage-body">

            <?php if ($error): ?>
                <div class="alert-danger"><?= htmlspecialchars($error) ?></div>
            <?php endif; ?>

            <?php if ($success): ?>
                <div class="alert-success"><?= htmlspecialchars($success) ?></div>
            <?php endif; ?>

            <?php if ($viewState === 'idle'): ?>
                <!-- IDLE PROMPT -->
                <div class="idle-box">
                    <div class="idle-icon">👈</div>
                    <h2>Tap Your Name to Begin</h2>
                    <p>Select your profile from the employee list on the left to enter your 4-digit PIN and record your shift punch.</p>
                </div>

            <?php elseif ($viewState === 'pin' && $selectedUser): ?>
                <!-- STEP 1: PIN PROMPT FOR SELECTED USER -->
                <div class="selected-header">
                    <div>
                        <h3><?= htmlspecialchars($selectedUser['first_name'] . ' ' . $selectedUser['last_name']) ?></h3>
                        <small><?= htmlspecialchars($selectedUser['department_name'] ?? 'Employee') ?></small>
                    </div>
                    <span class="status-pill status-out">PIN Required</span>
                </div>

                <form id="pinVerifyForm" method="POST" action="kiosk_clock.php" class="pin-wrapper">
                    <?= csrfField() ?>
                    <input type="hidden" name="step" value="verify_pin">
                    <input type="hidden" name="user_id" value="<?= (int)$selectedUser['user_id'] ?>">
                    <input type="hidden" name="pin_code" id="pin_code" value="">

                    <div class="pin-label">2. Enter Your 4-Digit PIN</div>
                    <div class="pin-dots" id="pin-dots">
                        <div class="pin-dot" id="dot-0"></div>
                        <div class="pin-dot" id="dot-1"></div>
                        <div class="pin-dot" id="dot-2"></div>
                        <div class="pin-dot" id="dot-3"></div>
                    </div>

                    <div class="keypad">
                        <?php for ($i = 1; $i <= 9; $i++): ?>
                            <button type="button" class="key-btn" onclick="pressKey('<?= $i ?>')"><?= $i ?></button>
                        <?php endfor; ?>
                        <button type="button" class="key-btn key-clear" onclick="clearPin()">Clear</button>
                        <button type="button" class="key-btn" onclick="pressKey('0')">0</button>
                        <button type="button" class="key-btn key-back" onclick="backspacePin()">⌫</button>
                    </div>

                    <button type="button" class="btn-primary" onclick="submitPin()">Unlock Punch Controls →</button>
                    <a href="kiosk_clock.php" class="btn-secondary-link">Cancel</a>
                </form>

            <?php elseif ($viewState === 'actions' && $selectedUser): ?>
                <!-- STEP 2: PUNCH ACTION BUTTONS (PIN PAD HIDDEN, BUTTONS STAY VISIBLE AFTER PUNCH) -->
                <div class="selected-header">
                    <div>
                        <h3><?= htmlspecialchars($selectedUser['first_name'] . ' ' . $selectedUser['last_name']) ?></h3>
                        <small>
                            <?php if ($isClockedIn && !empty($activeLog['clock_in'])): ?>
                                Clocked in since <?= date('g:i A', strtotime($activeLog['clock_in'])) ?>
                            <?php else: ?>
                                Currently off the clock
                            <?php endif; ?>
                        </small>
                    </div>
                    <?php if (!$isClockedIn): ?>
                        <span class="status-pill status-out">Clocked Out</span>
                    <?php elseif ($isOnBreak): ?>
                        <span class="status-pill status-break">On Break</span>
                    <?php else: ?>
                        <span class="status-pill status-in">Clocked In</span>
                    <?php endif; ?>
                </div>

                <form method="POST" action="kiosk_clock.php" class="actions-wrapper">
                    <?= csrfField() ?>
                    <input type="hidden" name="step" value="punch">
                    <input type="hidden" name="user_id" value="<?= (int)$selectedUser['user_id'] ?>">
                    <input type="hidden" name="pin_code" value="<?= htmlspecialchars($verifiedPin) ?>">

                    <div class="punch-btn-grid">
                        <!-- 1. CLOCK IN -->
                        <button type="submit" name="action" value="clock_in" class="punch-btn btn-in" <?= $isClockedIn ? 'disabled' : '' ?>>
                            <span class="punch-btn-icon">🟢</span>
                            <span class="punch-btn-title">Clock IN</span>
                            <span class="punch-btn-sub">Start shift</span>
                        </button>

                        <!-- 2. TAKE A BREAK / END BREAK (Single dynamic slot) -->
                        <?php if ($isOnBreak): ?>
                            <button type="submit" name="action" value="end_break" class="punch-btn btn-resume">
                                <span class="punch-btn-icon">▶️</span>
                                <span class="punch-btn-title">End Break</span>
                                <span class="punch-btn-sub">Resume work</span>
                            </button>
                        <?php else: ?>
                            <button type="submit" name="action" value="start_break" class="punch-btn btn-break" <?= !$isClockedIn ? 'disabled' : '' ?>>
                                <span class="punch-btn-icon">☕</span>
                                <span class="punch-btn-title">Take a Break</span>
                                <span class="punch-btn-sub">Pause shift</span>
                            </button>
                        <?php endif; ?>

                        <!-- 3. CLOCK OUT -->
                        <button type="submit" name="action" value="clock_out" class="punch-btn btn-out" <?= !$isClockedIn ? 'disabled' : '' ?>>
                            <span class="punch-btn-icon">🔴</span>
                            <span class="punch-btn-title">Clock OUT</span>
                            <span class="punch-btn-sub">End shift</span>
                        </button>
                    </div>

                    <?php if ($autoReset): ?>
                        <div class="reset-bar">
                            Signing out of kiosk screen in <span id="countdown">5</span> seconds...
                        </div>
                    <?php endif; ?>

                    <a href="kiosk_clock.php" class="btn-secondary-link">Done / Switch Employee</a>
                </form>
            <?php endif; ?>

        </div>
    </section>
</main>

<script>
let currentPin = '';

function updatePinDots() {
    for (let i = 0; i < 4; i++) {
        const dot = document.getElementById('dot-' + i);
        if (!dot) return;
        if (i < currentPin.length) {
            dot.textContent = '•';
            dot.classList.add('filled');
        } else {
            dot.textContent = '';
            dot.classList.remove('filled');
        }
    }
}

function pressKey(num) {
    if (currentPin.length < 4) {
        currentPin += num;
        updatePinDots();
        if (currentPin.length === 4) {
            submitPin();
        }
    }
}

function clearPin() {
    currentPin = '';
    updatePinDots();
}

function backspacePin() {
    currentPin = currentPin.slice(0, -1);
    updatePinDots();
}

function submitPin() {
    if (currentPin.length !== 4) {
        alert('Please enter your 4-digit PIN.');
        return;
    }
    document.getElementById('pin_code').value = currentPin;
    document.getElementById('pinVerifyForm').submit();
}

// Support physical keyboard digits on PIN screen
document.addEventListener('keydown', function (e) {
    const pinForm = document.getElementById('pinVerifyForm');
    if (!pinForm) return;
    if (e.key >= '0' && e.key <= '9') {
        pressKey(e.key);
    } else if (e.key === 'Backspace') {
        backspacePin();
    } else if (e.key === 'Escape') {
        clearPin();
    }
});

// Live Directory Filter
function filterRoster() {
    const query = (document.getElementById('rosterSearch').value || '').toLowerCase().trim();
    const tiles = document.querySelectorAll('#rosterList .user-tile');
    tiles.forEach(tile => {
        const hay = tile.getAttribute('data-search') || '';
        tile.style.display = hay.includes(query) ? 'flex' : 'none';
    });
}

// Live Clock Ticker
setInterval(() => {
    const clockEl = document.getElementById('kiosk-clock');
    if (clockEl) clockEl.textContent = new Date().toLocaleTimeString();
}, 1000);

// Auto-reset terminal screen after 5 seconds upon punch completion
<?php if ($autoReset): ?>
let secondsLeft = 5;
const timerInterval = setInterval(() => {
    secondsLeft--;
    const cdEl = document.getElementById('countdown');
    if (cdEl) cdEl.textContent = secondsLeft;
    if (secondsLeft <= 0) {
        clearInterval(timerInterval);
        window.location.href = 'kiosk_clock.php';
    }
}, 1000);
<?php endif; ?>
</script>
</body>
</html>
