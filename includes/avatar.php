<?php
// includes/avatar.php - Employee Profile Picture Upload, Removal & Helper Functions

declare(strict_types=1);

function getAvatarStorageRoot(): string
{
    return dirname(__DIR__) . '/storage/avatars';
}

function getAllowedAvatarMimeMap(): array
{
    return [
        'image/jpeg' => 'jpg',
        'image/png'  => 'png',
        'image/webp' => 'webp',
    ];
}

function uploadEmployeeAvatar(PDO $pdo, int $employeeId, array $file): string
{
    $maxBytes = 5 * 1024 * 1024; // 5 MB

    if (!isset($file['error']) || is_array($file['error']) || $file['error'] !== UPLOAD_ERR_OK) {
        throw new RuntimeException('Please select a valid image file to upload.');
    }

    $tmpPath  = (string)($file['tmp_name'] ?? '');
    $fileSize = (int)($file['size'] ?? 0);

    if ($tmpPath === '' || !is_uploaded_file($tmpPath)) {
        throw new RuntimeException('Invalid or unverified uploaded image.');
    }
    if ($fileSize <= 0 || $fileSize > $maxBytes) {
        throw new RuntimeException('Profile picture must be 5 MB or smaller.');
    }

    $finfo = new finfo(FILEINFO_MIME_TYPE);
    $detectedMime = (string)$finfo->file($tmpPath);
    $mimeMap = getAllowedAvatarMimeMap();

    if (!isset($mimeMap[$detectedMime])) {
        throw new RuntimeException('Profile picture must be a JPG, PNG, or WebP image.');
    }

    $root = getAvatarStorageRoot();
    $subDir = date('Y/m');
    $targetDir = $root . '/' . $subDir;

    if (!is_dir($targetDir) && !@mkdir($targetDir, 0750, true) && !is_dir($targetDir)) {
        throw new RuntimeException('Unable to initialize avatar storage directory.');
    }

    $htaccessPath = dirname($root) . '/.htaccess';
    if (!file_exists($htaccessPath)) {
        @file_put_contents($htaccessPath, "Require all denied\n");
    }

    $ext = $mimeMap[$detectedMime];
    $diskName = 'emp_' . $employeeId . '_' . bin2hex(random_bytes(12)) . '.' . $ext;
    $destPath = $targetDir . '/' . $diskName;
    $relPath = $subDir . '/' . $diskName;

    if (!move_uploaded_file($tmpPath, $destPath)) {
        throw new RuntimeException('Failed to save uploaded profile picture.');
    }
    @chmod($destPath, 0640);

    // Fetch existing avatar path to clean up old file after DB update
    $oldStmt = $pdo->prepare('SELECT profile_picture FROM employees WHERE employee_id = :id LIMIT 1');
    $oldStmt->execute(['id' => $employeeId]);
    $oldRelPath = (string)($oldStmt->fetchColumn() ?: '');

    $upd = $pdo->prepare('UPDATE employees SET profile_picture = :pic WHERE employee_id = :id');
    $upd->execute(['pic' => $relPath, 'id' => $employeeId]);

    if ($oldRelPath !== '' && $oldRelPath !== $relPath) {
        $oldDisk = $root . '/' . ltrim(str_replace(['..', '\\'], ['', '/'], $oldRelPath), '/');
        if (is_file($oldDisk)) {
            @unlink($oldDisk);
        }
    }

    if (function_exists('logAudit')) {
        logAudit($pdo, 'employee.avatar_updated', 'employee', $employeeId, 'Updated profile picture for employee #' . $employeeId);
    }

    return $relPath;
}

function removeEmployeeAvatar(PDO $pdo, int $employeeId): void
{
    $stmt = $pdo->prepare('SELECT profile_picture FROM employees WHERE employee_id = :id LIMIT 1');
    $stmt->execute(['id' => $employeeId]);
    $oldRelPath = (string)($stmt->fetchColumn() ?: '');

    $upd = $pdo->prepare('UPDATE employees SET profile_picture = NULL WHERE employee_id = :id');
    $upd->execute(['id' => $employeeId]);

    if ($oldRelPath !== '') {
        $oldDisk = getAvatarStorageRoot() . '/' . ltrim(str_replace(['..', '\\'], ['', '/'], $oldRelPath), '/');
        if (is_file($oldDisk)) {
            @unlink($oldDisk);
        }
    }

    if (function_exists('logAudit')) {
        logAudit($pdo, 'employee.avatar_removed', 'employee', $employeeId, 'Removed profile picture for employee #' . $employeeId);
    }
}
