<?php
// config/db.php

require_once __DIR__ . '/bootstrap.php';

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

date_default_timezone_set((string) env('APP_TIMEZONE', 'America/New_York'));

$host    = env('DB_HOST', '127.0.0.1');
$port    = env('DB_PORT', '3306');
$db      = env('DB_DATABASE', 'hrmsdb');
$user    = env('DB_USERNAME');
$pass    = env('DB_PASSWORD');
$charset = env('DB_CHARSET', 'utf8mb4');

$dsn = "mysql:host={$host};port={$port};dbname={$db};charset={$charset}";
$options = [
    PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    PDO::ATTR_EMULATE_PREPARES   => false,
];

try {
    $pdo = new PDO($dsn, $user, $pass, $options);
    $offset = date('P');
    $pdo->exec("SET time_zone = '{$offset}'");
} catch (PDOException $e) {
    // Log the actual error internally without leaking credentials to the browser
    error_log('Database connection failed: ' . $e->getMessage());
    http_response_code(500);
    exit('Service temporarily unavailable.');
}
