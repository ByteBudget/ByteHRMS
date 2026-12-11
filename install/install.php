<?php
// install/install.php - Step 1: Database Setup & Master Schema Creation
session_start();

$configFile = __DIR__ . '/../config/db.php';
$envFile    = __DIR__ . '/../.env';

/**
 * Checks whether database credentials have already been configured in .env.
 */
function isDbConfiguredInEnv(string $path): bool
{
    if (!is_file($path)) {
        return false;
    }

    $lines = file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
    if ($lines === false) {
        return false;
    }

    $found = [];
    foreach ($lines as $line) {
        $trimmed = ltrim($line);
        if ($trimmed === '' || str_starts_with($trimmed, '#') || !str_contains($line, '=')) {
            continue;
        }
        [$key, $val] = explode('=', $line, 2);
        $key = trim($key);
        if (str_starts_with($key, 'export ')) {
            $key = trim(substr($key, 7));
        }
        $clean = trim($val, " \t\n\r\0\x0B\"'");
        if ($clean !== '') {
            $found[$key] = $clean;
        }
    }

    return !empty($found['DB_HOST'])
        && !empty($found['DB_DATABASE'])
        && !empty($found['DB_USERNAME']);
}

if (isDbConfiguredInEnv($envFile) && !isset($_GET['reinstall'])) {
    header('Location: install_admin.php');
    exit;
}

/**
 * Formats a scalar value safely for a .env file.
 */
function formatEnvValue(string $value): string
{
    if ($value === '') {
        return '""';
    }

    if (preg_match('/^[A-Za-z0-9_.:\/@-]+$/', $value) === 1) {
        return $value;
    }

    $escaped = str_replace(
        ['\\', '"', "\n", "\r", '$'],
        ['\\\\', '\\"', '\\n', '\\r', '\\$'],
        $value
    );

    return '"' . $escaped . '"';
}

/**
 * Updates or appends KEY=VALUE entries in a .env file while preserving other lines.
 */
function upsertEnvFile(string $path, array $updates): void
{
    $existingLines = is_file($path)
        ? file($path, FILE_IGNORE_NEW_LINES)
        : [];

    if ($existingLines === false) {
        $existingLines = [];
    }

    $remaining = $updates;
    $newLines  = [];

    foreach ($existingLines as $line) {
        $trimmed = ltrim($line);
        if ($trimmed === '' || str_starts_with($trimmed, '#') || !str_contains($line, '=')) {
            $newLines[] = $line;
            continue;
        }

        [$key] = explode('=', $line, 2);
        $key = trim($key);
        if (str_starts_with($key, 'export ')) {
            $key = trim(substr($key, 7));
        }

        if (array_key_exists($key, $remaining)) {
            $newLines[] = $key . '=' . formatEnvValue((string) $remaining[$key]);
            unset($remaining[$key]);
        } else {
            $newLines[] = $line;
        }
    }

    if (!empty($remaining)) {
        if (!empty($newLines) && trim((string) end($newLines)) !== '') {
            $newLines[] = '';
        }
        $newLines[] = '# Database Configuration (written by install/install.php)';
        foreach ($remaining as $key => $val) {
            $newLines[] = $key . '=' . formatEnvValue((string) $val);
        }
    }

    $content = implode(PHP_EOL, $newLines) . PHP_EOL;
    if (file_put_contents($path, $content, LOCK_EX) === false) {
        throw new RuntimeException('Unable to write .env file at ' . $path);
    }
}

/**
 * Checks whether APP_KEY is already configured in an existing .env file.
 */
function envHasAppKey(string $path): bool
{
    if (!is_file($path)) {
        return false;
    }

    $lines = file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
    if ($lines === false) {
        return false;
    }

    foreach ($lines as $line) {
        $trimmed = ltrim($line);
        if ($trimmed === '' || str_starts_with($trimmed, '#') || !str_contains($line, '=')) {
            continue;
        }
        [$key, $val] = explode('=', $line, 2);
        $key = trim($key);
        if (str_starts_with($key, 'export ')) {
            $key = trim(substr($key, 7));
        }
        if ($key === 'APP_KEY') {
            $clean = trim($val, " \t\n\r\0\x0B\"'");
            if ($clean !== '' && !str_starts_with($clean, 'replace_with_')) {
                return true;
            }
        }
    }

    return false;
}

$error   = '';
$success = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $dbHost      = trim($_POST['db_host'] ?? '127.0.0.1');
    $dbPort      = (int)($_POST['db_port'] ?? 3306);
    $dbName      = trim($_POST['db_name'] ?? 'hrms_db');
    $dbUser      = trim($_POST['db_user'] ?? 'root');
    $dbPass      = $_POST['db_pass'] ?? '';
    $includeSeed = isset($_POST['include_seed_data']);

    if (empty($dbHost) || empty($dbName) || empty($dbUser)) {
        $error = 'Database host, name, and user are required.';
    } else {
        try {
            // 1. Connect to MySQL/MariaDB server instance
            $dsnNoDb = "mysql:host={$dbHost};port={$dbPort};charset=utf8mb4";
            $pdoNoDb = new PDO($dsnNoDb, $dbUser, $dbPass, [
                PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            ]);

            // Create target database
            $pdoNoDb->exec("CREATE DATABASE IF NOT EXISTS `{$dbName}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;");

            // 2. Connect to the created database
            $dsn = "mysql:host={$dbHost};port={$dbPort};dbname={$dbName};charset=utf8mb4";
            $pdo = new PDO($dsn, $dbUser, $dbPass, [
                PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            ]);

            // 3. Import Master Schema DDL across all 34 tables from schema_lock
            $sql = "
            SET FOREIGN_KEY_CHECKS = 0;

            DROP TABLE IF EXISTS `user_notifications`;
            DROP TABLE IF EXISTS `user_alert_preferences`;
            DROP TABLE IF EXISTS `user_account_roles`;
            DROP TABLE IF EXISTS `password_reset_tokens`;
            DROP TABLE IF EXISTS `email_queue`;
            DROP TABLE IF EXISTS `documents`;
            DROP TABLE IF EXISTS `company_holidays`;
            DROP TABLE IF EXISTS `audit_logs`;
            DROP TABLE IF EXISTS `announcements`;
            DROP TABLE IF EXISTS `employee_certifications`;
            DROP TABLE IF EXISTS `certifications`;
            DROP TABLE IF EXISTS `citations`;
            DROP TABLE IF EXISTS `benefit_enrollments`;
            DROP TABLE IF EXISTS `benefit_eligibility_rules`;
            DROP TABLE IF EXISTS `benefit_plans`;
            DROP TABLE IF EXISTS `time_attendance_logs`;
            DROP TABLE IF EXISTS `shift_assignments`;
            DROP TABLE IF EXISTS `shift_templates`;
            DROP TABLE IF EXISTS `business_hours`;
            DROP TABLE IF EXISTS `absences`;
            DROP TABLE IF EXISTS `leave_requests`;
            DROP TABLE IF EXISTS `leave_balances`;
            DROP TABLE IF EXISTS `leave_types`;
            DROP TABLE IF EXISTS `compensation_history`;
            DROP TABLE IF EXISTS `pay_types`;
            DROP TABLE IF EXISTS `emergency_contacts`;
            DROP TABLE IF EXISTS `employees`;
            DROP TABLE IF EXISTS `job_positions`;
            DROP TABLE IF EXISTS `departments`;
            DROP TABLE IF EXISTS `locations`;
            DROP TABLE IF EXISTS `role_permissions`;
            DROP TABLE IF EXISTS `permissions`;
            DROP TABLE IF EXISTS `roles`;
            DROP TABLE IF EXISTS `users`;

            CREATE TABLE `users` (
              `user_id` int(10) unsigned NOT NULL AUTO_INCREMENT,
              `username` varchar(50) NOT NULL,
              `email` varchar(100) NOT NULL,
              `password_hash` varchar(255) DEFAULT NULL,
              `pin_code` varchar(255) DEFAULT NULL,
              `is_pin_set` tinyint(1) NOT NULL DEFAULT 0,
              `is_active` tinyint(1) NOT NULL DEFAULT 1,
              `is_ldap_user` tinyint(1) NOT NULL DEFAULT 0,
              `ldap_dn` varchar(255) DEFAULT NULL,
              `auth_provider` enum('local','ldap','oidc') NOT NULL DEFAULT 'local',
              `oidc_issuer` varchar(255) DEFAULT NULL,
              `oidc_subject` varchar(255) DEFAULT NULL,
              `failed_login_attempts` int(10) unsigned NOT NULL DEFAULT 0,
              `locked_until` datetime DEFAULT NULL,
              `last_login_at` datetime DEFAULT NULL,
              `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
              `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
              PRIMARY KEY (`user_id`),
              UNIQUE KEY `username` (`username`),
              UNIQUE KEY `email` (`email`),
              UNIQUE KEY `uq_users_oidc_issuer_sub` (`oidc_issuer`,`oidc_subject`),
              KEY `idx_users_username` (`username`),
              KEY `idx_users_email` (`email`),
              KEY `idx_users_auth_provider` (`auth_provider`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

            CREATE TABLE `roles` (
              `role_id` int(10) unsigned NOT NULL AUTO_INCREMENT,
              `role_name` varchar(50) NOT NULL,
              `description` varchar(255) DEFAULT NULL,
              `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
              `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
              PRIMARY KEY (`role_id`),
              UNIQUE KEY `role_name` (`role_name`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

            CREATE TABLE `permissions` (
              `permission_id` int(10) unsigned NOT NULL AUTO_INCREMENT,
              `permission_code` varchar(100) NOT NULL,
              `description` varchar(255) DEFAULT NULL,
              `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
              `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
              PRIMARY KEY (`permission_id`),
              UNIQUE KEY `permission_code` (`permission_code`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

            CREATE TABLE `role_permissions` (
              `role_id` int(10) unsigned NOT NULL,
              `permission_id` int(10) unsigned NOT NULL,
              PRIMARY KEY (`role_id`,`permission_id`),
              KEY `fk_rp_permission` (`permission_id`),
              CONSTRAINT `fk_rp_permission` FOREIGN KEY (`permission_id`) REFERENCES `permissions` (`permission_id`) ON DELETE CASCADE,
              CONSTRAINT `fk_rp_role` FOREIGN KEY (`role_id`) REFERENCES `roles` (`role_id`) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

            CREATE TABLE `user_account_roles` (
              `user_id` int(10) unsigned NOT NULL,
              `role_id` int(10) unsigned NOT NULL,
              PRIMARY KEY (`user_id`,`role_id`),
              KEY `fk_uar_role` (`role_id`),
              CONSTRAINT `fk_uar_role` FOREIGN KEY (`role_id`) REFERENCES `roles` (`role_id`) ON DELETE CASCADE,
              CONSTRAINT `fk_uar_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`user_id`) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

            CREATE TABLE `locations` (
              `location_id` int(10) unsigned NOT NULL AUTO_INCREMENT,
              `location_name` varchar(100) NOT NULL,
              `address_line1` varchar(150) NOT NULL,
              `address_line2` varchar(150) DEFAULT NULL,
              `city` varchar(50) NOT NULL,
              `state_province` varchar(50) NOT NULL,
              `postal_code` varchar(20) NOT NULL,
              `country` varchar(50) NOT NULL DEFAULT 'USA',
              `phone_number` varchar(20) DEFAULT NULL,
              `is_active` tinyint(1) NOT NULL DEFAULT 1,
              `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
              `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
              PRIMARY KEY (`location_id`),
              UNIQUE KEY `location_name` (`location_name`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

            CREATE TABLE `departments` (
              `department_id` int(10) unsigned NOT NULL AUTO_INCREMENT,
              `department_name` varchar(100) NOT NULL,
              `parent_department_id` int(10) unsigned DEFAULT NULL,
              `location_id` int(10) unsigned DEFAULT NULL,
              `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
              `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
              PRIMARY KEY (`department_id`),
              KEY `fk_dept_parent` (`parent_department_id`),
              KEY `fk_dept_location` (`location_id`),
              CONSTRAINT `fk_dept_location` FOREIGN KEY (`location_id`) REFERENCES `locations` (`location_id`) ON DELETE SET NULL,
              CONSTRAINT `fk_dept_parent` FOREIGN KEY (`parent_department_id`) REFERENCES `departments` (`department_id`) ON DELETE SET NULL
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

            CREATE TABLE `job_positions` (
              `position_id` int(10) unsigned NOT NULL AUTO_INCREMENT,
              `job_title` varchar(100) NOT NULL,
              `min_salary` decimal(10,2) NOT NULL DEFAULT 0.00,
              `max_salary` decimal(10,2) NOT NULL DEFAULT 0.00,
              `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
              `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
              PRIMARY KEY (`position_id`),
              CONSTRAINT `chk_salary_range` CHECK (`max_salary` >= `min_salary`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

            CREATE TABLE `employees` (
              `employee_id` int(10) unsigned NOT NULL AUTO_INCREMENT,
              `user_id` int(10) unsigned DEFAULT NULL,
              `first_name` varchar(50) NOT NULL,
              `last_name` varchar(50) NOT NULL,
              `work_email` varchar(100) NOT NULL,
              `personal_email` varchar(255) DEFAULT NULL,
              `phone_number` varchar(255) DEFAULT NULL,
              `business_phone` varchar(255) DEFAULT NULL,
              `business_extension` varchar(25) DEFAULT NULL,
              `bio` text DEFAULT NULL,
              `profile_picture` varchar(255) DEFAULT NULL,
              `department_id` int(10) unsigned DEFAULT NULL,
              `position_id` int(10) unsigned DEFAULT NULL,
              `manager_id` int(10) unsigned DEFAULT NULL,
              `location_id` int(10) unsigned DEFAULT NULL,
              `hire_date` date NOT NULL,
              `termination_date` date DEFAULT NULL,
              `employment_status` enum('active','on_leave','terminated') NOT NULL DEFAULT 'active',
              `employment_type` enum('full_time','part_time','contractor') NOT NULL DEFAULT 'full_time',
              `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
              `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
              PRIMARY KEY (`employee_id`),
              UNIQUE KEY `work_email` (`work_email`),
              UNIQUE KEY `user_id` (`user_id`),
              KEY `fk_emp_dept` (`department_id`),
              KEY `fk_emp_pos` (`position_id`),
              KEY `fk_emp_mgr` (`manager_id`),
              KEY `fk_emp_loc` (`location_id`),
              KEY `idx_emp_name` (`last_name`,`first_name`),
              KEY `idx_emp_status` (`employment_status`),
              CONSTRAINT `fk_emp_dept` FOREIGN KEY (`department_id`) REFERENCES `departments` (`department_id`) ON DELETE SET NULL,
              CONSTRAINT `fk_emp_loc` FOREIGN KEY (`location_id`) REFERENCES `locations` (`location_id`) ON DELETE SET NULL,
              CONSTRAINT `fk_emp_mgr` FOREIGN KEY (`manager_id`) REFERENCES `employees` (`employee_id`) ON DELETE SET NULL,
              CONSTRAINT `fk_emp_pos` FOREIGN KEY (`position_id`) REFERENCES `job_positions` (`position_id`) ON DELETE SET NULL,
              CONSTRAINT `fk_emp_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`user_id`) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

            CREATE TABLE `emergency_contacts` (
              `contact_id` int(10) unsigned NOT NULL AUTO_INCREMENT,
              `employee_id` int(10) unsigned NOT NULL,
              `contact_name` varchar(100) NOT NULL,
              `relationship` varchar(50) NOT NULL,
              `phone_number` varchar(255) NOT NULL,
              `alternate_phone` varchar(255) DEFAULT NULL,
              `is_primary` tinyint(1) NOT NULL DEFAULT 1,
              `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
              `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
              PRIMARY KEY (`contact_id`),
              KEY `fk_ec_employee` (`employee_id`),
              CONSTRAINT `fk_ec_employee` FOREIGN KEY (`employee_id`) REFERENCES `employees` (`employee_id`) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

            CREATE TABLE `pay_types` (
              `pay_type_id` int(10) unsigned NOT NULL AUTO_INCREMENT,
              `type_name` varchar(50) NOT NULL,
              `description` varchar(255) DEFAULT NULL,
              PRIMARY KEY (`pay_type_id`),
              UNIQUE KEY `type_name` (`type_name`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

            CREATE TABLE `compensation_history` (
              `comp_id` int(10) unsigned NOT NULL AUTO_INCREMENT,
              `employee_id` int(10) unsigned NOT NULL,
              `pay_type_id` int(10) unsigned NOT NULL,
              `pay_rate` decimal(10,2) NOT NULL,
              `pay_frequency` enum('weekly','bi_weekly','semi_monthly','monthly') NOT NULL DEFAULT 'bi_weekly',
              `commission_percentage` decimal(5,2) DEFAULT 0.00,
              `effective_date` date NOT NULL,
              `end_date` date DEFAULT NULL,
              `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
              `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
              PRIMARY KEY (`comp_id`),
              KEY `fk_ch_employee` (`employee_id`),
              KEY `fk_ch_paytype` (`pay_type_id`),
              CONSTRAINT `fk_ch_employee` FOREIGN KEY (`employee_id`) REFERENCES `employees` (`employee_id`) ON DELETE CASCADE,
              CONSTRAINT `fk_ch_paytype` FOREIGN KEY (`pay_type_id`) REFERENCES `pay_types` (`pay_type_id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

            CREATE TABLE `leave_types` (
              `leave_type_id` int(10) unsigned NOT NULL AUTO_INCREMENT,
              `type_name` varchar(50) NOT NULL,
              `is_paid` tinyint(1) NOT NULL DEFAULT 1,
              PRIMARY KEY (`leave_type_id`),
              UNIQUE KEY `type_name` (`type_name`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

            CREATE TABLE `leave_balances` (
              `balance_id` int(10) unsigned NOT NULL AUTO_INCREMENT,
              `employee_id` int(10) unsigned NOT NULL,
              `leave_type_id` int(10) unsigned NOT NULL,
              `fiscal_year` smallint(5) unsigned NOT NULL,
              `total_allocated` decimal(6,2) NOT NULL DEFAULT 0.00,
              `used_hours` decimal(6,2) NOT NULL DEFAULT 0.00,
              `pending_hours` decimal(6,2) NOT NULL DEFAULT 0.00,
              `carryover_hours` decimal(6,2) NOT NULL DEFAULT 0.00,
              `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
              `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
              PRIMARY KEY (`balance_id`),
              UNIQUE KEY `uq_emp_leave_year` (`employee_id`,`leave_type_id`,`fiscal_year`),
              KEY `fk_lb_leavetype` (`leave_type_id`),
              CONSTRAINT `fk_lb_employee` FOREIGN KEY (`employee_id`) REFERENCES `employees` (`employee_id`) ON DELETE CASCADE,
              CONSTRAINT `fk_lb_leavetype` FOREIGN KEY (`leave_type_id`) REFERENCES `leave_types` (`leave_type_id`) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

            CREATE TABLE `leave_requests` (
              `request_id` int(10) unsigned NOT NULL AUTO_INCREMENT,
              `employee_id` int(10) unsigned NOT NULL,
              `leave_type_id` int(10) unsigned NOT NULL,
              `start_date` date NOT NULL,
              `end_date` date NOT NULL,
              `total_hours` decimal(6,2) NOT NULL,
              `reason` text DEFAULT NULL,
              `status` enum('pending','approved','rejected','cancelled') NOT NULL DEFAULT 'pending',
              `approver_id` int(10) unsigned DEFAULT NULL,
              `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
              `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
              PRIMARY KEY (`request_id`),
              KEY `fk_lr_employee` (`employee_id`),
              KEY `fk_lr_leavetype` (`leave_type_id`),
              KEY `fk_lr_approver` (`approver_id`),
              CONSTRAINT `fk_lr_approver` FOREIGN KEY (`approver_id`) REFERENCES `employees` (`employee_id`) ON DELETE SET NULL,
              CONSTRAINT `fk_lr_employee` FOREIGN KEY (`employee_id`) REFERENCES `employees` (`employee_id`) ON DELETE CASCADE,
              CONSTRAINT `fk_lr_leavetype` FOREIGN KEY (`leave_type_id`) REFERENCES `leave_types` (`leave_type_id`) ON DELETE CASCADE,
              CONSTRAINT `chk_leave_dates` CHECK (`end_date` >= `start_date`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

            CREATE TABLE `absences` (
              `absence_id` int(10) unsigned NOT NULL AUTO_INCREMENT,
              `employee_id` int(10) unsigned NOT NULL,
              `absence_date` date NOT NULL,
              `reason_code` enum('unexcused','tardy','no_call_no_show','other') NOT NULL DEFAULT 'unexcused',
              `notes` text DEFAULT NULL,
              `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
              PRIMARY KEY (`absence_id`),
              KEY `fk_abs_employee` (`employee_id`),
              CONSTRAINT `fk_abs_employee` FOREIGN KEY (`employee_id`) REFERENCES `employees` (`employee_id`) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

            CREATE TABLE `business_hours` (
              `day_id` tinyint(3) unsigned NOT NULL,
              `day_name` varchar(10) NOT NULL,
              `is_open` tinyint(1) NOT NULL DEFAULT 1,
              `open_time` time DEFAULT '08:00:00',
              `close_time` time DEFAULT '17:00:00',
              `break_duration` int(10) unsigned NOT NULL DEFAULT 60,
              `break_start` time DEFAULT '12:00:00',
              `break_end` time DEFAULT '13:00:00',
              `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
              `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
              PRIMARY KEY (`day_id`),
              UNIQUE KEY `day_name` (`day_name`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

            CREATE TABLE `shift_templates` (
              `shift_template_id` int(10) unsigned NOT NULL AUTO_INCREMENT,
              `template_name` varchar(50) NOT NULL,
              `default_start_time` time NOT NULL,
              `default_end_time` time NOT NULL,
              `unpaid_break_minutes` int(10) unsigned NOT NULL DEFAULT 30,
              `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
              `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
              PRIMARY KEY (`shift_template_id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

            CREATE TABLE `shift_assignments` (
              `shift_id` int(10) unsigned NOT NULL AUTO_INCREMENT,
              `employee_id` int(10) unsigned NOT NULL,
              `shift_template_id` int(10) unsigned DEFAULT NULL,
              `shift_date` date NOT NULL,
              `start_time` time NOT NULL,
              `end_time` time NOT NULL,
              `location` varchar(100) DEFAULT 'Headquarters',
              `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
              `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
              PRIMARY KEY (`shift_id`),
              KEY `fk_sa_employee` (`employee_id`),
              KEY `fk_sa_template` (`shift_template_id`),
              KEY `idx_shift_date` (`shift_date`),
              CONSTRAINT `fk_sa_employee` FOREIGN KEY (`employee_id`) REFERENCES `employees` (`employee_id`) ON DELETE CASCADE,
              CONSTRAINT `fk_sa_template` FOREIGN KEY (`shift_template_id`) REFERENCES `shift_templates` (`shift_template_id`) ON DELETE SET NULL
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

            CREATE TABLE `time_attendance_logs` (
              `log_id` int(10) unsigned NOT NULL AUTO_INCREMENT,
              `employee_id` int(10) unsigned NOT NULL,
              `shift_id` int(10) unsigned DEFAULT NULL,
              `clock_in` datetime NOT NULL,
              `break_start` datetime DEFAULT NULL,
              `break_end` datetime DEFAULT NULL,
              `clock_out` datetime DEFAULT NULL,
              `break_duration_minutes` int(10) unsigned DEFAULT 0,
              `log_status` enum('clocked_in','on_break','clocked_out') NOT NULL DEFAULT 'clocked_in',
              `total_hours_worked` decimal(5,2) DEFAULT NULL,
              `overtime_hours` decimal(5,2) NOT NULL DEFAULT 0.00,
              `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
              `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
              PRIMARY KEY (`log_id`),
              KEY `fk_tal_employee` (`employee_id`),
              KEY `fk_tal_shift` (`shift_id`),
              CONSTRAINT `fk_tal_employee` FOREIGN KEY (`employee_id`) REFERENCES `employees` (`employee_id`) ON DELETE CASCADE,
              CONSTRAINT `fk_tal_shift` FOREIGN KEY (`shift_id`) REFERENCES `shift_assignments` (`shift_id`) ON DELETE SET NULL,
              CONSTRAINT `chk_clock_times` CHECK (`clock_out` is null or `clock_out` >= `clock_in`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

            CREATE TABLE `benefit_plans` (
              `plan_id` int(10) unsigned NOT NULL AUTO_INCREMENT,
              `plan_name` varchar(100) NOT NULL,
              `provider_name` varchar(100) NOT NULL,
              `plan_type` enum('medical','dental','vision','401k','life','disability') NOT NULL,
              `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
              `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
              PRIMARY KEY (`plan_id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

            CREATE TABLE `benefit_eligibility_rules` (
              `rule_id` int(10) unsigned NOT NULL AUTO_INCREMENT,
              `plan_id` int(10) unsigned NOT NULL,
              `waiting_period_days` int(10) unsigned NOT NULL DEFAULT 30,
              `min_weekly_hours` decimal(4,2) NOT NULL DEFAULT 30.00,
              `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
              PRIMARY KEY (`rule_id`),
              KEY `fk_ber_plan` (`plan_id`),
              CONSTRAINT `fk_ber_plan` FOREIGN KEY (`plan_id`) REFERENCES `benefit_plans` (`plan_id`) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

            CREATE TABLE `benefit_enrollments` (
              `enrollment_id` int(10) unsigned NOT NULL AUTO_INCREMENT,
              `employee_id` int(10) unsigned NOT NULL,
              `plan_id` int(10) unsigned NOT NULL,
              `coverage_tier` enum('individual','spouse','family') NOT NULL DEFAULT 'individual',
              `employee_contribution` decimal(10,2) NOT NULL DEFAULT 0.00,
              `employer_contribution` decimal(10,2) NOT NULL DEFAULT 0.00,
              `start_date` date NOT NULL,
              `end_date` date DEFAULT NULL,
              `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
              `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
              PRIMARY KEY (`enrollment_id`),
              KEY `fk_be_employee` (`employee_id`),
              KEY `fk_be_plan` (`plan_id`),
              CONSTRAINT `fk_be_employee` FOREIGN KEY (`employee_id`) REFERENCES `employees` (`employee_id`) ON DELETE CASCADE,
              CONSTRAINT `fk_be_plan` FOREIGN KEY (`plan_id`) REFERENCES `benefit_plans` (`plan_id`) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

            CREATE TABLE `citations` (
              `citation_id` int(10) unsigned NOT NULL AUTO_INCREMENT,
              `employee_id` int(10) unsigned NOT NULL,
              `issued_by` int(10) unsigned NOT NULL,
              `citation_type` enum('verbal_warning','written_warning','final_warning','suspension') NOT NULL,
              `incident_date` date NOT NULL,
              `description` text NOT NULL,
              `action_plan` text DEFAULT NULL,
              `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
              PRIMARY KEY (`citation_id`),
              KEY `fk_cit_employee` (`employee_id`),
              KEY `fk_cit_issuer` (`issued_by`),
              CONSTRAINT `fk_cit_employee` FOREIGN KEY (`employee_id`) REFERENCES `employees` (`employee_id`) ON DELETE CASCADE,
              CONSTRAINT `fk_cit_issuer` FOREIGN KEY (`issued_by`) REFERENCES `employees` (`employee_id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

            CREATE TABLE `certifications` (
              `certification_id` int(10) unsigned NOT NULL AUTO_INCREMENT,
              `cert_name` varchar(100) NOT NULL,
              `issuing_organization` varchar(100) NOT NULL,
              `renewal_period_months` int(10) unsigned DEFAULT NULL,
              PRIMARY KEY (`certification_id`),
              UNIQUE KEY `cert_name` (`cert_name`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

            CREATE TABLE `employee_certifications` (
              `emp_cert_id` int(10) unsigned NOT NULL AUTO_INCREMENT,
              `employee_id` int(10) unsigned NOT NULL,
              `certification_id` int(10) unsigned NOT NULL,
              `issue_date` date NOT NULL,
              `expiration_date` date DEFAULT NULL,
              `credential_id` varchar(100) DEFAULT NULL,
              `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
              PRIMARY KEY (`emp_cert_id`),
              KEY `fk_ecert_employee` (`employee_id`),
              KEY `fk_ecert_cert` (`certification_id`),
              CONSTRAINT `fk_ecert_cert` FOREIGN KEY (`certification_id`) REFERENCES `certifications` (`certification_id`) ON DELETE CASCADE,
              CONSTRAINT `fk_ecert_employee` FOREIGN KEY (`employee_id`) REFERENCES `employees` (`employee_id`) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

            CREATE TABLE `announcements` (
              `announcement_id` int(10) unsigned NOT NULL AUTO_INCREMENT,
              `title` varchar(180) NOT NULL,
              `body` text NOT NULL,
              `severity` enum('info','warning','urgent') NOT NULL DEFAULT 'info',
              `is_pinned` tinyint(1) NOT NULL DEFAULT 0,
              `is_active` tinyint(1) NOT NULL DEFAULT 1,
              `starts_at` datetime NOT NULL DEFAULT current_timestamp(),
              `expires_at` datetime DEFAULT NULL,
              `created_by` int(10) unsigned DEFAULT NULL,
              `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
              PRIMARY KEY (`announcement_id`),
              KEY `idx_active_window` (`is_active`,`is_pinned`,`starts_at`,`expires_at`,`announcement_id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

            CREATE TABLE `audit_logs` (
              `audit_id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
              `user_id` int(10) unsigned DEFAULT NULL,
              `actor_employee_id` int(10) unsigned DEFAULT NULL,
              `actor_username` varchar(100) DEFAULT NULL,
              `action_type` varchar(60) NOT NULL,
              `entity_type` varchar(60) NOT NULL,
              `entity_id` varchar(64) DEFAULT NULL,
              `description` varchar(255) NOT NULL,
              `old_values` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (`old_values` is null or json_valid(`old_values`)),
              `new_values` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (`new_values` is null or json_valid(`new_values`)),
              `ip_address` varchar(45) DEFAULT NULL,
              `user_agent` varchar(255) DEFAULT NULL,
              `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
              PRIMARY KEY (`audit_id`),
              KEY `idx_audit_created` (`created_at`),
              KEY `idx_audit_user` (`user_id`,`created_at`),
              KEY `idx_audit_entity` (`entity_type`,`entity_id`),
              KEY `idx_audit_action` (`action_type`),
              KEY `fk_audit_actor_emp` (`actor_employee_id`),
              CONSTRAINT `fk_audit_actor_emp` FOREIGN KEY (`actor_employee_id`) REFERENCES `employees` (`employee_id`) ON DELETE SET NULL,
              CONSTRAINT `fk_audit_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`user_id`) ON DELETE SET NULL
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

            CREATE TABLE `company_holidays` (
              `holiday_id` int(10) unsigned NOT NULL AUTO_INCREMENT,
              `holiday_name` varchar(120) NOT NULL,
              `start_date` date NOT NULL,
              `end_date` date NOT NULL,
              `location_id` int(10) unsigned DEFAULT NULL,
              `is_paid` tinyint(1) NOT NULL DEFAULT 1,
              `notes` text DEFAULT NULL,
              `created_by` int(10) unsigned DEFAULT NULL,
              `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
              `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
              PRIMARY KEY (`holiday_id`),
              KEY `idx_holiday_dates` (`start_date`,`end_date`),
              KEY `fk_holiday_location` (`location_id`),
              KEY `fk_holiday_creator` (`created_by`),
              CONSTRAINT `fk_holiday_creator` FOREIGN KEY (`created_by`) REFERENCES `users` (`user_id`) ON DELETE SET NULL,
              CONSTRAINT `fk_holiday_location` FOREIGN KEY (`location_id`) REFERENCES `locations` (`location_id`) ON DELETE CASCADE,
              CONSTRAINT `chk_holiday_dates` CHECK (`end_date` >= `start_date`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

            CREATE TABLE `documents` (
              `document_id` int(10) unsigned NOT NULL AUTO_INCREMENT,
              `entity_type` enum('employee','department','location','company','benefit_plan','leave_request') NOT NULL,
              `entity_id` int(10) unsigned NOT NULL DEFAULT 0,
              `category` varchar(60) NOT NULL DEFAULT 'general',
              `title` varchar(150) NOT NULL,
              `original_filename` varchar(255) NOT NULL,
              `stored_filename` varchar(255) NOT NULL,
              `mime_type` varchar(100) NOT NULL,
              `file_size` int(10) unsigned NOT NULL,
              `visibility` enum('hr_only','manager_and_hr','employee_self') NOT NULL DEFAULT 'hr_only',
              `expires_at` date DEFAULT NULL,
              `uploaded_by` int(10) unsigned DEFAULT NULL,
              `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
              PRIMARY KEY (`document_id`),
              KEY `idx_doc_entity` (`entity_type`,`entity_id`),
              KEY `idx_doc_category` (`category`),
              KEY `fk_doc_uploader` (`uploaded_by`),
              CONSTRAINT `fk_doc_uploader` FOREIGN KEY (`uploaded_by`) REFERENCES `users` (`user_id`) ON DELETE SET NULL
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

            CREATE TABLE `email_queue` (
              `queue_id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
              `recipient_email` varchar(150) NOT NULL,
              `recipient_name` varchar(150) DEFAULT NULL,
              `subject` varchar(255) NOT NULL,
              `body_text` longtext NOT NULL,
              `status` enum('pending','processing','sent','failed') NOT NULL DEFAULT 'pending',
              `attempts` tinyint(3) unsigned NOT NULL DEFAULT 0,
              `max_attempts` tinyint(3) unsigned NOT NULL DEFAULT 3,
              `last_error` varchar(500) DEFAULT NULL,
              `scheduled_at` datetime NOT NULL DEFAULT current_timestamp(),
              `sent_at` datetime DEFAULT NULL,
              `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
              `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
              PRIMARY KEY (`queue_id`),
              KEY `idx_queue_status_sched` (`status`,`scheduled_at`),
              KEY `idx_queue_created` (`created_at`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

            CREATE TABLE `password_reset_tokens` (
              `token_id` int(10) unsigned NOT NULL AUTO_INCREMENT,
              `user_id` int(10) unsigned NOT NULL,
              `token_hash` char(64) NOT NULL,
              `expires_at` datetime NOT NULL,
              `used_at` datetime DEFAULT NULL,
              `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
              PRIMARY KEY (`token_id`),
              UNIQUE KEY `uq_password_reset_token_hash` (`token_hash`),
              KEY `idx_password_reset_user` (`user_id`),
              KEY `idx_password_reset_expires` (`expires_at`),
              CONSTRAINT `fk_password_reset_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`user_id`) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

            CREATE TABLE `user_alert_preferences` (
              `pref_id` int(10) unsigned NOT NULL AUTO_INCREMENT,
              `user_id` int(10) unsigned NOT NULL,
              `event_key` varchar(64) NOT NULL,
              `email_enabled` tinyint(1) NOT NULL DEFAULT 1,
              `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
              PRIMARY KEY (`pref_id`),
              UNIQUE KEY `uq_user_alert_event` (`user_id`,`event_key`),
              KEY `idx_user_alert_user` (`user_id`),
              CONSTRAINT `fk_user_alert_pref_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`user_id`) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

            CREATE TABLE `user_notifications` (
              `notification_id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
              `user_id` int(10) unsigned NOT NULL,
              `event_key` varchar(60) NOT NULL,
              `title` varchar(150) NOT NULL,
              `message` varchar(255) NOT NULL,
              `entity_type` varchar(60) DEFAULT NULL,
              `entity_id` varchar(64) DEFAULT NULL,
              `is_read` tinyint(1) NOT NULL DEFAULT 0,
              `read_at` datetime DEFAULT NULL,
              `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
              PRIMARY KEY (`notification_id`),
              KEY `idx_user_unread` (`user_id`,`is_read`,`created_at`),
              KEY `idx_user_created` (`user_id`,`created_at`),
              CONSTRAINT `fk_notif_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`user_id`) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

            SET FOREIGN_KEY_CHECKS = 1;
            ";

            $pdo->exec($sql);

            // 4. Populate Core System Lookups & Default Operating Schedule
            $pdo->exec("
                INSERT IGNORE INTO roles (role_id, role_name, description) VALUES
                (1, 'admin', 'System Administrator with full access'),
                (2, 'manager', 'Department Manager'),
                (3, 'employee', 'Standard Employee Account'),
                (4, 'hr_specialist', 'HR Personnel');

                INSERT IGNORE INTO pay_types (pay_type_id, type_name, description) VALUES
                (1, 'Hourly', 'Paid by total logged working hours'),
                (2, 'Salary', 'Fixed annual or monthly compensation'),
                (3, 'Commission', 'Paid based on percentage of sales volume'),
                (4, 'Hybrid', 'Base salary plus commission structure');

                INSERT IGNORE INTO leave_types (leave_type_id, type_name, is_paid) VALUES
                (1, 'Paid Time Off (PTO)', 1),
                (2, 'Sick Leave', 1),
                (3, 'Unpaid Leave', 0),
                (4, 'Bereavement', 1),
                (5, 'Parental Leave', 1);

                INSERT IGNORE INTO business_hours (day_id, day_name, is_open, open_time, close_time, break_duration, break_start, break_end) VALUES
                (1, 'Monday', 1, '08:00:00', '17:00:00', 60, '12:00:00', '13:00:00'),
                (2, 'Tuesday', 1, '08:00:00', '17:00:00', 60, '12:00:00', '13:00:00'),
                (3, 'Wednesday', 1, '08:00:00', '17:00:00', 60, '12:00:00', '13:00:00'),
                (4, 'Thursday', 1, '08:00:00', '17:00:00', 60, '12:00:00', '13:00:00'),
                (5, 'Friday', 1, '08:00:00', '17:00:00', 60, '12:00:00', '13:00:00'),
                (6, 'Saturday', 0, '09:00:00', '14:00:00', 0, NULL, NULL),
                (7, 'Sunday', 0, '09:00:00', '14:00:00', 0, NULL, NULL);
            ");

            // 5. Seed Optional Demo Baseline Data
            if ($includeSeed) {
                $pdo->exec("
                    INSERT IGNORE INTO locations (location_id, location_name, address_line1, city, state_province, postal_code, country) VALUES
                    (1, 'Corporate HQ', '100 Corporate Parkway', 'Denver', 'CO', '80202', 'USA');

                    INSERT IGNORE INTO departments (department_id, department_name, location_id) VALUES
                    (1, 'Executive Leadership', 1),
                    (2, 'Software Engineering', 1),
                    (3, 'Human Resources', 1);

                    INSERT IGNORE INTO job_positions (position_id, job_title, min_salary, max_salary) VALUES
                    (1, 'VP of Engineering', 130000.00, 200000.00),
                    (2, 'Engineering Manager', 100000.00, 150000.00),
                    (3, 'Software Engineer', 70000.00, 120000.00);

                    INSERT IGNORE INTO shift_templates (template_name, default_start_time, default_end_time, unpaid_break_minutes) VALUES
                    ('Standard Day Shift', '08:00:00', '17:00:00', 60),
                    ('Morning Shift', '08:00:00', '16:30:00', 30),
                    ('Swing Shift', '16:00:00', '00:30:00', 30);
                ");
            }

            // 6. Write Database Credentials to .env & Ensure config/db.php Uses config/bootstrap.php
            $configDir = __DIR__ . '/../config';
            if (!is_dir($configDir)) {
                mkdir($configDir, 0755, true);
            }

            $envUpdates = [
                'DB_HOST'     => $dbHost,
                'DB_PORT'     => (string) $dbPort,
                'DB_DATABASE' => $dbName,
                'DB_USERNAME' => $dbUser,
                'DB_PASSWORD' => $dbPass,
                'DB_CHARSET'  => 'utf8mb4',
            ];

            if (!envHasAppKey($envFile)) {
                $envUpdates['APP_KEY'] = bin2hex(random_bytes(32));
            }

            upsertEnvFile($envFile, $envUpdates);

            if (!file_exists($configFile) || !str_contains((string) file_get_contents($configFile), 'bootstrap.php')) {
                $dbConfigCode = "<?php\n"
                              . "// config/db.php - Database Connection & Session Initialization\n\n"
                              . "require_once __DIR__ . '/bootstrap.php';\n\n"
                              . "if (session_status() === PHP_SESSION_NONE) {\n"
                              . "    session_start();\n"
                              . "}\n\n"
                              . "date_default_timezone_set((string) env('APP_TIMEZONE', 'America/Denver'));\n\n"
                              . "\$dbHost    = (string) env('DB_HOST', '127.0.0.1');\n"
                              . "\$dbPort    = (int) env('DB_PORT', 3306);\n"
                              . "\$dbName    = (string) env('DB_DATABASE', 'hrms_db');\n"
                              . "\$dbUser    = (string) env('DB_USERNAME', '');\n"
                              . "\$dbPass    = (string) env('DB_PASSWORD', '');\n"
                              . "\$dbCharset = (string) env('DB_CHARSET', 'utf8mb4');\n\n"
                              . "try {\n"
                              . "    \$pdo = new PDO(\"mysql:host=\$dbHost;port=\$dbPort;dbname=\$dbName;charset=\$dbCharset\", \$dbUser, \$dbPass, [\n"
                              . "        PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,\n"
                              . "        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,\n"
                              . "        PDO::ATTR_EMULATE_PREPARES   => false,\n"
                              . "    ]);\n"
                              . "    \$offset = date('P');\n"
                              . "    \$pdo->exec(\"SET time_zone = '\$offset'\");\n"
                              . "} catch (PDOException \$e) {\n"
                              . "    error_log('Database connection failed: ' . \$e->getMessage());\n"
                              . "    die('Database Connection Error: ' . \$e->getMessage());\n"
                              . "}\n";

                if (file_put_contents($configFile, $dbConfigCode, LOCK_EX) === false) {
                    throw new RuntimeException('Unable to write config/db.php at ' . $configFile);
                }
            }

            // Create initial config/business_hours.php array file
            $bizConfigFile = $configDir . '/business_hours.php';
            if (!file_exists($bizConfigFile)) {
                $bizHoursArray = [
                    'Monday'    => ['is_open' => true,  'open_time' => '08:00', 'close_time' => '17:00', 'break_duration' => 60, 'break_start' => '12:00', 'break_end' => '13:00'],
                    'Tuesday'   => ['is_open' => true,  'open_time' => '08:00', 'close_time' => '17:00', 'break_duration' => 60, 'break_start' => '12:00', 'break_end' => '13:00'],
                    'Wednesday' => ['is_open' => true,  'open_time' => '08:00', 'close_time' => '17:00', 'break_duration' => 60, 'break_start' => '12:00', 'break_end' => '13:00'],
                    'Thursday'  => ['is_open' => true,  'open_time' => '08:00', 'close_time' => '17:00', 'break_duration' => 60, 'break_start' => '12:00', 'break_end' => '13:00'],
                    'Friday'    => ['is_open' => true,  'open_time' => '08:00', 'close_time' => '17:00', 'break_duration' => 60, 'break_start' => '12:00', 'break_end' => '13:00'],
                    'Saturday'  => ['is_open' => false, 'open_time' => '09:00', 'close_time' => '14:00', 'break_duration' => 0,  'break_start' => '',      'break_end' => ''],
                    'Sunday'    => ['is_open' => false, 'open_time' => '09:00', 'close_time' => '14:00', 'break_duration' => 0,  'break_start' => '',      'break_end' => ''],
                ];
                $bizCode = "<?php\n// config/business_hours.php - Operating Business Hours & Break Schedules\n\nreturn " . var_export($bizHoursArray, true) . ";\n";
                file_put_contents($bizConfigFile, $bizCode);
            }

            header('Location: install_admin.php');
            exit;

        } catch (Exception $ex) {
            $error = 'Setup Error: ' . $ex->getMessage();
        }
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>HRMS Setup - Step 1: Database Setup</title>
    <style>
        body { font-family: system-ui, -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, sans-serif; background: #edf2f7; color: #2d3748; padding: 2rem 1rem; margin: 0; }
        .box { max-width: 550px; margin: 0 auto; background: white; padding: 2rem; border-radius: 8px; box-shadow: 0 4px 10px rgba(0,0,0,0.08); }
        h1 { margin-top: 0; color: #2b6cb0; font-size: 1.5rem; }
        .form-group { margin-bottom: 1rem; }
        label { display: block; font-weight: 600; font-size: 0.85rem; margin-bottom: 0.35rem; color: #4a5568; }
        input[type="text"], input[type="password"], input[type="number"] { width: 100%; padding: 0.6rem; border: 1px solid #cbd5e0; border-radius: 4px; box-sizing: border-box; }
        .btn { background: #3182ce; color: white; border: none; padding: 0.75rem 1.5rem; border-radius: 4px; font-weight: 700; cursor: pointer; width: 100%; font-size: 1rem; margin-top: 1rem; }
        .btn:hover { background: #2b6cb0; }
        .alert-danger { background: #fed7d7; color: #9b2c2c; padding: 0.75rem; border-radius: 4px; margin-bottom: 1rem; }
    </style>
</head>
<body>
<div class="box">
    <h1>Step 1: Database Setup & Master Schema Creation</h1>
    <p style="color: #718096; font-size: 0.9rem;">Enter your database connection credentials to initialize the schema tables, seed baseline lookups, write your <code>.env</code> configuration, and configure local settings.</p>

    <?php if ($error): ?><div class="alert-danger"><?= htmlspecialchars($error) ?></div><?php endif; ?>

    <form method="POST" action="install.php">
        <div class="form-group">
            <label>Database Host *</label>
            <input type="text" name="db_host" required value="127.0.0.1">
        </div>
        <div class="form-group">
            <label>Port *</label>
            <input type="number" name="db_port" required value="3306">
        </div>
        <div class="form-group">
            <label>Database Name *</label>
            <input type="text" name="db_name" required value="hrms_db">
        </div>
        <div class="form-group">
            <label>Database User *</label>
            <input type="text" name="db_user" required value="root">
        </div>
        <div class="form-group">
            <label>Database Password</label>
            <input type="password" name="db_pass" placeholder="Leave blank if none">
        </div>
        <div class="form-group">
            <label style="font-weight: normal; cursor: pointer;">
                <input type="checkbox" name="include_seed_data" value="1" checked> Include sample seed data (Departments, Job Positions, Shift Templates, Locations)
            </label>
        </div>
        <button type="submit" class="btn">Connect, Build Master Schema & Continue →</button>
    </form>
</div>
</body>
</html>
