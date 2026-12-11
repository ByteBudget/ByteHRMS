<?php
// public/avatar.php - Authenticated Employee Profile Picture Streamer
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/avatar.php';

requireLogin();

$employeeId = filter_input(INPUT_GET, 'id', FILTER_VALIDATE_INT) ?: 0;
if ($employeeId <= 0) {
    http_response_code(400);
    exit;
}

$stmt = $pdo->prepare('SELECT profile_picture FROM employees WHERE employee_id = :id LIMIT 1');
$stmt->execute(['id' => $employeeId]);
$relPath = (string)($stmt->fetchColumn() ?: '');

if ($relPath === '') {
    http_response_code(404);
    exit;
}

$diskPath = getAvatarStorageRoot() . '/' . ltrim(str_replace(['..', '\\'], ['', '/'], $relPath), '/');
if (!is_file($diskPath) || !is_readable($diskPath)) {
    http_response_code(404);
    exit;
}

$finfo = new finfo(FILEINFO_MIME_TYPE);
$mimeType = (string)$finfo->file($diskPath);
if (!isset(getAllowedAvatarMimeMap()[$mimeType])) {
    http_response_code(415);
    exit;
}

while (ob_get_level() > 0) {
    ob_end_clean();
}

header('Content-Type: ' . $mimeType);
header('Content-Length: ' . (string)filesize($diskPath));
header('X-Content-Type-Options: nosniff');
header('Cache-Control: private, max-age=3600');

readfile($diskPath);
exit;
