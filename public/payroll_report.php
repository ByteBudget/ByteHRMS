<?php
// public/payroll_report.php - Employee Earnings & Pay Period Selection Report
require_once __DIR__ . '/../includes/auth.php';

requireLogin();

if (!hasRole('admin') && !hasRole('manager') && !hasRole('hr_specialist')) {
    http_response_code(403);
    $pageTitle = 'Access Denied';
    require_once __DIR__ . '/../includes/header.php';
    echo '<div class="alert-box alert-box--error"><strong>Access Denied:</strong> Manager privileges required.</div>';
    require_once __DIR__ . '/../includes/footer.php';
    exit;
}

// 1. Load Payroll Settings & Helper Generator
$configFile = __DIR__ . '/../config/payroll_settings.php';
$payrollSettings = file_exists($configFile) ? require $configFile : [
    'pay_frequency'       => 'bi_weekly',
    'anchor_start_date'   => '2026-01-05',
    'pay_day_offset'      => 5,
    'overtime_multiplier' => 1.50,
];
if (!is_array($payrollSettings)) {
    $payrollSettings = [
        'pay_frequency'       => 'bi_weekly',
        'anchor_start_date'   => '2026-01-05',
        'pay_day_offset'      => 5,
        'overtime_multiplier' => 1.50,
    ];
}

/**
 * Generates a list of pay periods around the current date based on company settings.
 */
function generatePayPeriods(array $settings, int $numPeriods = 8): array
{
    $periods   = [];
    $frequency = $settings['pay_frequency'] ?? 'bi_weekly';
    $anchor    = strtotime((string)($settings['anchor_start_date'] ?? '2026-01-05'));
    if ($anchor === false) {
        $anchor = strtotime('2026-01-05');
    }
    $today = time();

    if ($frequency === 'bi_weekly' || $frequency === 'weekly') {
        $daysInCycle = ($frequency === 'bi_weekly') ? 14 : 7;
        $cycleSecs   = $daysInCycle * 86400;

        $diff = $today - $anchor;
        $cyclesPassed = (int)floor($diff / $cycleSecs);
        $currentCycleStart = $anchor + ($cyclesPassed * $cycleSecs);

        for ($i = -$numPeriods; $i <= 2; $i++) {
            $pStart = $currentCycleStart + ($i * $cycleSecs);
            $pEnd   = $pStart + (($daysInCycle - 1) * 86400);

            $periods[] = [
                'key'        => date('Y-m-d', $pStart) . '|' . date('Y-m-d', $pEnd),
                'label'      => date('M j, Y', $pStart) . ' – ' . date('M j, Y', $pEnd),
                'start_date' => date('Y-m-d', $pStart),
                'end_date'   => date('Y-m-d', $pEnd),
                'is_current' => ($today >= $pStart && $today <= ($pEnd + 86400)),
            ];
        }
    } else {
        $curYear  = (int)date('Y');
        $curMonth = (int)date('n');

        for ($i = -$numPeriods; $i <= 2; $i++) {
            $m = $curMonth + $i;
            $y = $curYear;
            while ($m < 1) {
                $m += 12;
                $y--;
            }
            while ($m > 12) {
                $m -= 12;
                $y++;
            }

            $pStart = sprintf('%04d-%02d-01', $y, $m);
            $pEnd   = date('Y-m-t', strtotime($pStart));

            $periods[] = [
                'key'        => $pStart . '|' . $pEnd,
                'label'      => date('F Y', strtotime($pStart)) . ' (' . date('M 1', strtotime($pStart)) . ' - ' . date('M t', strtotime($pStart)) . ')',
                'start_date' => $pStart,
                'end_date'   => $pEnd,
                'is_current' => (date('Y-m') === sprintf('%04d-%02d', $y, $m)),
            ];
        }
    }

    return $periods;
}

/**
 * Calculates gross pay for an annual salary based on pay frequency or custom date range.
 */
function calculateSalaryGrossPay(float $annualSalary, string $frequency, string $startDate, string $endDate, bool $isStandardPeriod): float
{
    if ($annualSalary <= 0) {
        return 0.0;
    }

    if ($isStandardPeriod) {
        $divisors = [
            'weekly'       => 52,
            'bi_weekly'    => 26,
            'semi_monthly' => 24,
            'monthly'      => 12,
        ];
        $periodsPerYear = $divisors[$frequency] ?? 26;
        return $annualSalary / $periodsPerYear;
    }

    $startTs = strtotime($startDate);
    $endTs   = strtotime($endDate);
    if ($startTs === false || $endTs === false || $endTs < $startTs) {
        return 0.0;
    }
    $daysInclusive = (int)round(($endTs - $startTs) / 86400) + 1;
    return ($annualSalary / 365.0) * $daysInclusive;
}

/**
 * Neutralize spreadsheet formula prefixes (=, +, -, @) on exported CSV cells.
 */
function sanitizePayrollCsvCell(string $value): string
{
    $trimmedStart = ltrim($value, " \t\r\n");
    if ($trimmedStart !== '' && in_array($trimmedStart[0], ['=', '+', '-', '@'], true)) {
        return "'" . $value;
    }
    return $value;
}

$availablePeriods = generatePayPeriods($payrollSettings, 6);

// 2. Resolve Selected Date Range & Filters
$selectedPeriodKey = trim((string)($_GET['period_key'] ?? ''));
$startDate         = trim((string)($_GET['start_date'] ?? ''));
$endDate           = trim((string)($_GET['end_date'] ?? ''));
$departmentId      = filter_input(INPUT_GET, 'department_id', FILTER_VALIDATE_INT) ?: 0;
$searchQuery       = trim((string)($_GET['q'] ?? ''));

if ($selectedPeriodKey !== '') {
    $parts = explode('|', $selectedPeriodKey);
    if (count($parts) === 2) {
        $startDate = $parts[0];
        $endDate   = $parts[1];
    }
}

if ($startDate === '' || $endDate === '') {
    foreach ($availablePeriods as $p) {
        if (!empty($p['is_current'])) {
            $startDate = $p['start_date'];
            $endDate   = $p['end_date'];
            $selectedPeriodKey = $p['key'];
            break;
        }
    }
    if ($startDate === '' || $endDate === '') {
        $startDate = date('Y-m-01');
        $endDate   = date('Y-m-t');
    }
}

$startObj = DateTimeImmutable::createFromFormat('Y-m-d', $startDate);
$endObj   = DateTimeImmutable::createFromFormat('Y-m-d', $endDate);
if (!$startObj || !$endObj) {
    $startDate = date('Y-m-01');
    $endDate   = date('Y-m-t');
    $startObj  = new DateTimeImmutable($startDate);
    $endObj    = new DateTimeImmutable($endDate);
}
if ($endObj < $startObj) {
    [$startDate, $endDate] = [$endDate, $startDate];
    $startObj = new DateTimeImmutable($startDate);
    $endObj   = new DateTimeImmutable($endDate);
}

$isStandardPeriod = ($selectedPeriodKey !== '');
$payDayOffset     = max(0, min(60, (int)($payrollSettings['pay_day_offset'] ?? 5)));
$payDateStr       = $endObj->modify('+' . $payDayOffset . ' days')->format('M j, Y');

// Fetch Departments for Filter Dropdown
$departmentsList = $pdo->query('SELECT department_id, department_name FROM departments ORDER BY department_name ASC')->fetchAll(PDO::FETCH_ASSOC);

// 3. Fetch Payroll Data (using latest applicable compensation record per employee)
$whereClauses = ['e.employment_status = "active"'];
$params = [
    'start_date' => $startDate,
    'end_date1'  => $endDate,
    'end_date2'  => $endDate,
    'end_date3'  => $endDate,
];

if ($departmentId > 0) {
    $whereClauses[] = 'e.department_id = :department_id';
    $params['department_id'] = $departmentId;
}

if ($searchQuery !== '') {
    $whereClauses[] = '(e.first_name LIKE :q_first OR e.last_name LIKE :q_last OR CONCAT(e.first_name, " ", e.last_name) LIKE :q_full)';
    $like = '%' . $searchQuery . '%';
    $params['q_first'] = $like;
    $params['q_last']  = $like;
    $params['q_full']  = $like;
}

$query = '
    SELECT
        e.employee_id,
        e.first_name,
        e.last_name,
        d.department_name,
        ch.pay_rate,
        ch.pay_frequency,
        pt.type_name AS pay_model,
        COALESCE(SUM(tal.total_hours_worked), 0) AS total_hours,
        COALESCE(SUM(tal.overtime_hours), 0) AS total_overtime,
        (COALESCE(SUM(tal.total_hours_worked), 0) - COALESCE(SUM(tal.overtime_hours), 0)) AS regular_hours
    FROM employees e
    LEFT JOIN departments d ON e.department_id = d.department_id
    LEFT JOIN compensation_history ch ON ch.comp_id = (
        SELECT ch2.comp_id
        FROM compensation_history ch2
        WHERE ch2.employee_id = e.employee_id
          AND ch2.effective_date <= :end_date1
          AND (ch2.end_date IS NULL OR ch2.end_date >= :end_date2)
        ORDER BY ch2.effective_date DESC, ch2.comp_id DESC
        LIMIT 1
    )
    LEFT JOIN pay_types pt ON ch.pay_type_id = pt.pay_type_id
    LEFT JOIN time_attendance_logs tal ON e.employee_id = tal.employee_id
        AND DATE(tal.clock_in) BETWEEN :start_date AND :end_date3
    WHERE ' . implode(' AND ', $whereClauses) . '
    GROUP BY e.employee_id, e.first_name, e.last_name, d.department_name, ch.pay_rate, ch.pay_frequency, pt.type_name
    ORDER BY e.last_name ASC, e.first_name ASC
';

$stmt = $pdo->prepare($query);
$stmt->execute($params);
$payrollData = $stmt->fetchAll(PDO::FETCH_ASSOC);

$otMultiplier    = (float)($payrollSettings['overtime_multiplier'] ?? 1.50);
$defaultFreq     = (string)($payrollSettings['pay_frequency'] ?? 'bi_weekly');
$grandTotalHours = 0.0;
$grandTotalPay   = 0.0;

$computedRows = [];
foreach ($payrollData as $row) {
    $rate       = (float)($row['pay_rate'] ?? 0);
    $regHours   = (float)$row['regular_hours'];
    $otHours    = (float)$row['total_overtime'];
    $totalHours = (float)$row['total_hours'];
    $payModel   = strtolower(trim((string)($row['pay_model'] ?? 'hourly')));
    $empFreq    = !empty($row['pay_frequency']) ? strtolower(trim((string)$row['pay_frequency'])) : $defaultFreq;
    $isSalaried = in_array($payModel, ['salary', 'salaried'], true);

    if ($isSalaried) {
        $grossPay = calculateSalaryGrossPay($rate, $empFreq, $startDate, $endDate, $isStandardPeriod);
        $baseRateLabel = $rate > 0 ? '$' . number_format($rate, 2, '.', '') . '/yr (' . str_replace('_', '-', $empFreq) . ')' : 'No Rate Set';
    } else {
        $grossPay = ($regHours * $rate) + ($otHours * ($rate * $otMultiplier));
        $baseRateLabel = $rate > 0 ? '$' . number_format($rate, 2, '.', '') . '/hr' : 'No Rate Set';
    }

    $grandTotalHours += $totalHours;
    $grandTotalPay   += $grossPay;

    $computedRows[] = [
        'raw'             => $row,
        'rate'            => $rate,
        'reg_hours'       => $regHours,
        'ot_hours'        => $otHours,
        'total_hours'     => $totalHours,
        'pay_model_label' => (string)($row['pay_model'] ?? 'Hourly'),
        'emp_freq'        => $empFreq,
        'is_salaried'     => $isSalaried,
        'gross_pay'       => $grossPay,
        'base_rate_label' => $baseRateLabel,
    ];
}

// Handle CSV Export before any HTML output
if (($_GET['export'] ?? '') === 'csv') {
    if (function_exists('logAudit')) {
        try {
            logAudit(
                $pdo,
                'payroll.report_exported',
                'payroll_report',
                null,
                'Exported payroll summary CSV (' . $startDate . ' to ' . $endDate . ', ' . count($computedRows) . ' employee(s))',
                null,
                [
                    'format'        => 'csv',
                    'start_date'    => $startDate,
                    'end_date'      => $endDate,
                    'department_id' => $departmentId ?: null,
                    'search_query'  => $searchQuery !== '' ? $searchQuery : null,
                    'employee_count'=> count($computedRows),
                    'total_hours'   => round($grandTotalHours, 2),
                    'total_gross'   => round($grandTotalPay, 2),
                ]
            );
        } catch (Throwable $auditEx) {
            error_log('Audit log failed in payroll CSV export: ' . $auditEx->getMessage());
        }
    }

    $filename = sprintf('payroll_report_%s_to_%s.csv', $startDate, $endDate);
    header('Content-Type: text/csv; charset=UTF-8');
    header('Content-Disposition: attachment; filename="' . $filename . '"');
    header('X-Content-Type-Options: nosniff');

    $out = fopen('php://output', 'w');
    fwrite($out, "\xEF\xBB\xBF");

    fputcsv($out, [
        'Employee ID',
        'Employee Name',
        'Department',
        'Pay Model',
        'Base Rate',
        'Regular Hours',
        'Overtime Hours',
        'Total Hours',
        'Est. Gross Pay',
        'Period Start',
        'Period End',
        'Est. Pay Date',
    ]);

    foreach ($computedRows as $item) {
        $r = $item['raw'];
        $fullName = trim((string)$r['last_name'] . ', ' . (string)$r['first_name']);
        $deptName = !empty($r['department_name']) ? (string)$r['department_name'] : 'Unassigned';

        fputcsv($out, [
            (int)$r['employee_id'],
            sanitizePayrollCsvCell($fullName),
            sanitizePayrollCsvCell($deptName),
            sanitizePayrollCsvCell($item['pay_model_label']),
            sanitizePayrollCsvCell($item['base_rate_label']),
            number_format($item['reg_hours'], 2, '.', ''),
            number_format($item['ot_hours'], 2, '.', ''),
            number_format($item['total_hours'], 2, '.', ''),
            number_format($item['gross_pay'], 2, '.', ''),
            $startDate,
            $endDate,
            $payDateStr,
        ]);
    }

    fputcsv($out, [
        '',
        'TOTAL',
        '',
        '',
        '',
        '',
        '',
        number_format($grandTotalHours, 2, '.', ''),
        number_format($grandTotalPay, 2, '.', ''),
        $startDate,
        $endDate,
        $payDateStr,
    ]);

    fclose($out);
    exit;
}

$exportUrlParams = http_build_query([
    'export'        => 'csv',
    'period_key'    => $selectedPeriodKey,
    'start_date'    => $startDate,
    'end_date'      => $endDate,
    'department_id' => $departmentId ?: '',
    'q'             => $searchQuery,
]);

$pageTitle = 'Payroll & Wage Summary';
require_once __DIR__ . '/../includes/header.php';
?>

<div class="payroll-page">
    <div class="page-header">
        <div>
            <h2>Payroll &amp; Wage Summary Report</h2>
            <p class="page-subtitle">Gross earnings summary (Hourly Logged Hours &amp; Prorated Annual Salary) for selected pay cycle.</p>
        </div>

        <div class="page-header-actions">
            <a href="payroll_report.php?<?= htmlspecialchars($exportUrlParams) ?>" class="btn btn--secondary btn--sm">Export CSV</a>
            <?php if (hasRole('admin')): ?>
                <a href="payroll_settings.php" class="btn btn--secondary btn--sm">Pay Period Settings</a>
            <?php endif; ?>
        </div>
    </div>

    <!-- FILTER CARD: Pay Period Selector, Filters & Custom Range -->
    <div class="card payroll-filter-card">
        <form method="GET" action="payroll_report.php" class="payroll-filter-form">
            <div class="field-group payroll-period-field">
                <label for="period_key" class="field-label">Select Pre-configured Pay Period</label>
                <select id="period_key" name="period_key" onchange="this.form.submit()" class="field-control">
                    <option value="">-- Custom Date Range --</option>
                    <?php foreach ($availablePeriods as $p): ?>
                        <option value="<?= htmlspecialchars($p['key']) ?>" <?= ($selectedPeriodKey === $p['key']) ? 'selected' : '' ?>>
                            <?= htmlspecialchars($p['label']) ?> <?= $p['is_current'] ? '(Current Cycle)' : '' ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>

            <div class="payroll-range-group">
                <div class="field-group">
                    <label for="start_date" class="field-label">Start Date</label>
                    <input type="date" id="start_date" name="start_date" value="<?= htmlspecialchars($startDate) ?>" class="field-control">
                </div>
                <span class="payroll-range-sep" aria-hidden="true">to</span>
                <div class="field-group">
                    <label for="end_date" class="field-label">End Date</label>
                    <input type="date" id="end_date" name="end_date" value="<?= htmlspecialchars($endDate) ?>" class="field-control">
                </div>
            </div>

            <div class="field-group">
                <label for="department_id" class="field-label">Department</label>
                <select id="department_id" name="department_id" class="field-control">
                    <option value="0">All Departments</option>
                    <?php foreach ($departmentsList as $dept):
                        $did = (int)$dept['department_id'];
                    ?>
                        <option value="<?= $did ?>" <?= $departmentId === $did ? 'selected' : '' ?>>
                            <?= htmlspecialchars((string)$dept['department_name']) ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>

            <div class="field-group">
                <label for="q" class="field-label">Employee</label>
                <input type="text" id="q" name="q" value="<?= htmlspecialchars($searchQuery) ?>" placeholder="Search name..." class="field-control">
            </div>

            <button type="submit" class="btn payroll-filter-submit">Apply Filter</button>
        </form>
    </div>

    <!-- PAYROLL SUMMARY TABLE -->
    <div class="card">
        <div class="card-head payroll-period-head">
            <div>
                <h3>Active Period: <?= date('M j, Y', strtotime($startDate)) ?> &ndash; <?= date('M j, Y', strtotime($endDate)) ?></h3>
                <span class="settings-subtext">Est. Pay Date: <strong><?= htmlspecialchars($payDateStr) ?></strong></span>
            </div>
            <span class="payroll-ot-meta">Overtime Rate: <strong><?= number_format($otMultiplier, 2) ?>x</strong></span>
        </div>

        <div class="table-responsive mobile-card-table-wrap">
            <table class="mobile-card-table payroll-table">
                <thead>
                    <tr>
                        <th>Employee</th>
                        <th>Department</th>
                        <th>Pay Model</th>
                        <th>Base Rate</th>
                        <th>Regular Hours</th>
                        <th>Overtime Hours</th>
                        <th>Total Hours</th>
                        <th>Est. Gross Pay</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (!empty($computedRows)): ?>
                        <?php foreach ($computedRows as $item):
                            $row        = $item['raw'];
                            $rate       = $item['rate'];
                            $regHours   = $item['reg_hours'];
                            $otHours    = $item['ot_hours'];
                            $totalHours = $item['total_hours'];
                            $empFreq    = $item['emp_freq'];
                            $isSalaried = $item['is_salaried'];
                            $grossPay   = $item['gross_pay'];
                        ?>
                            <tr>
                                <td data-label="Employee" class="mobile-card-primary">
                                    <strong>
                                        <a href="edit_employee.php?id=<?= (int)$row['employee_id'] ?>" class="payroll-emp-link">
                                            <?= htmlspecialchars($row['last_name'] . ', ' . $row['first_name']) ?>
                                        </a>
                                    </strong>
                                </td>
                                <td data-label="Department"><?= htmlspecialchars($row['department_name'] ?? 'Unassigned') ?></td>
                                <td data-label="Pay Model"><?= htmlspecialchars($item['pay_model_label']) ?></td>
                                <td data-label="Base Rate">
                                    <?php if ($rate > 0): ?>
                                        <?php if ($isSalaried): ?>
                                            <span>$<?= number_format($rate, 2) ?>/yr</span>
                                            <span class="payroll-rate-freq">(<?= htmlspecialchars(str_replace('_', '-', $empFreq)) ?>)</span>
                                        <?php else: ?>
                                            <span>$<?= number_format($rate, 2) ?>/hr</span>
                                        <?php endif; ?>
                                    <?php else: ?>
                                        <span class="payroll-rate-unset">No Rate Set</span>
                                    <?php endif; ?>
                                </td>
                                <td data-label="Regular Hours"><?= number_format($regHours, 2) ?> hrs</td>
                                <td data-label="Overtime Hours">
                                    <?php if ($otHours > 0): ?>
                                        <span class="ot-highlight"><?= number_format($otHours, 2) ?> hrs</span>
                                    <?php else: ?>
                                        <span>0.00</span>
                                    <?php endif; ?>
                                </td>
                                <td data-label="Total Hours"><strong><?= number_format($totalHours, 2) ?> hrs</strong></td>
                                <td data-label="Est. Gross Pay" class="mobile-card-accent">
                                    <strong>$<?= number_format($grossPay, 2) ?></strong>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    <?php else: ?>
                        <tr>
                            <td colspan="8" class="empty-state">No attendance records found for this pay period.</td>
                        </tr>
                    <?php endif; ?>
                </tbody>
                <tfoot>
                    <tr class="payroll-total-row">
                        <td colspan="6" class="payroll-total-label">Total Payroll Period Summary:</td>
                        <td data-label="Total Hours"><?= number_format($grandTotalHours, 2) ?> hrs</td>
                        <td data-label="Total Gross Pay" class="payroll-total-pay">$<?= number_format($grandTotalPay, 2) ?></td>
                    </tr>
                </tfoot>
            </table>
        </div>
    </div>
</div>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>
