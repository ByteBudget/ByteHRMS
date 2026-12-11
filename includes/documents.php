<?php
// includes/documents.php - Polymorphic Document Storage, RBAC & Audit Helpers

declare(strict_types=1);

/**
 * Allowed entity types that can own documents.
 */
function getAllowedDocumentEntityTypes(): array
{
    return [
        'employee',
        'department',
        'location',
        'company',
        'benefit_plan',
        'leave_request',
    ];
}

/**
 * Human-readable category options for document classification.
 */
function getDocumentCategories(): array
{
    return [
        'general'         => 'General Document',
        'contract'        => 'Employment Contract / Offer Letter',
        'id_verification' => 'ID / Right-to-Work Verification',
        'tax_form'        => 'Tax / Payroll Form (W-4, I-9, Direct Deposit)',
        'certification'   => 'Certification / License',
        'policy'          => 'Policy / SOP / Handbook',
        'safety'          => 'Safety / Compliance Record',
        'performance'     => 'Performance / Disciplinary Review',
        'leave_note'      => 'Leave / Medical Supporting Note',
    ];
}

/**
 * Allowed visibility levels.
 */
function getDocumentVisibilities(): array
{
    return [
        'hr_only'        => 'HR & Admin Only',
        'manager_and_hr' => 'Managers, HR & Admin',
        'employee_self'  => 'Employee Self-Service, Managers & HR',
    ];
}

/**
 * Whitelisted MIME types mapped to safe canonical extensions.
 */
function getAllowedDocumentMimeMap(): array
{
    return [
        'application/pdf'                                                         => 'pdf',
        'image/jpeg'                                                              => 'jpg',
        'image/png'                                                               => 'png',
        'image/webp'                                                              => 'webp',
        'text/plain'                                                              => 'txt',
        'text/csv'                                                                => 'csv',
        'application/msword'                                                      => 'doc',
        'application/vnd.openxmlformats-officedocument.wordprocessingml.document' => 'docx',
        'application/vnd.ms-excel'                                                => 'xls',
        'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'       => 'xlsx',
    ];
}

/**
 * Base private storage path outside Apache DocumentRoot (/public).
 */
function getDocumentStorageRoot(): string
{
    return dirname(__DIR__) . '/storage/documents';
}

/**
 * Ensure the private storage directory and .htaccess deny rule exist.
 */
function ensureDocumentStorageDirectory(string $subDir = ''): string
{
    $root = getDocumentStorageRoot();
    if (!is_dir($root) && !mkdir($root, 0750, true) && !is_dir($root)) {
        throw new RuntimeException('Unable to initialize private document storage directory.');
    }

    $htaccessPath = dirname($root) . '/.htaccess';
    if (!file_exists($htaccessPath)) {
        @file_put_contents($htaccessPath, "Require all denied\n");
    }

    if ($subDir === '') {
        return $root;
    }

    $cleanSub = trim(str_replace(['..', '\\'], ['', '/'], $subDir), '/');
    $fullPath = $root . '/' . $cleanSub;
    if (!is_dir($fullPath) && !mkdir($fullPath, 0750, true) && !is_dir($fullPath)) {
        throw new RuntimeException('Unable to create document storage subdirectory.');
    }

    return $fullPath;
}

/**
 * Resolve absolute disk path for a stored_filename (e.g., "2026/12/a1b2c3.pdf").
 */
function getDocumentDiskPath(string $storedFilename): string
{
    $clean = ltrim(str_replace(['..', '\\'], ['', '/'], $storedFilename), '/');
    return getDocumentStorageRoot() . '/' . $clean;
}

/**
 * Upload, validate, store on disk, insert DB metadata, and log audit trail.
 *
 * @param PDO   $pdo
 * @param array $file $_FILES['document'] entry
 * @param array $meta Keys: entity_type, entity_id, category, title, visibility, expires_at, uploaded_by
 * @return int Newly created document_id
 */
function uploadDocument(PDO $pdo, array $file, array $meta): int
{
    $maxBytes = 10 * 1024 * 1024; // 10 MB limit

    if (!isset($file['error']) || is_array($file['error'])) {
        throw new RuntimeException('Invalid file upload payload.');
    }

    switch ($file['error']) {
        case UPLOAD_ERR_OK:
            break;
        case UPLOAD_ERR_NO_FILE:
            throw new RuntimeException('Please choose a file to upload.');
        case UPLOAD_ERR_INI_SIZE:
        case UPLOAD_ERR_FORM_SIZE:
            throw new RuntimeException('Uploaded file exceeds the maximum allowed size (10 MB).');
        default:
            throw new RuntimeException('File upload failed with error code ' . (int)$file['error'] . '.');
    }

    $tmpPath  = (string)($file['tmp_name'] ?? '');
    $fileSize = (int)($file['size'] ?? 0);

    if ($tmpPath === '' || !is_uploaded_file($tmpPath)) {
        throw new RuntimeException('Invalid or unverified uploaded file.');
    }
    if ($fileSize <= 0 || $fileSize > $maxBytes) {
        throw new RuntimeException('File size must be between 1 byte and 10 MB.');
    }

    $entityType = trim((string)($meta['entity_type'] ?? ''));
    if (!in_array($entityType, getAllowedDocumentEntityTypes(), true)) {
        throw new InvalidArgumentException('Invalid document target entity type.');
    }

    $entityId = (int)($meta['entity_id'] ?? 0);
    if ($entityType !== 'company' && $entityId <= 0) {
        throw new InvalidArgumentException('A valid target record ID is required.');
    }
    if ($entityType === 'company') {
        $entityId = 0;
    }

    $categories = getDocumentCategories();
    $category   = trim((string)($meta['category'] ?? 'general'));
    if (!array_key_exists($category, $categories)) {
        $category = 'general';
    }

    $visibilities = getDocumentVisibilities();
    $visibility   = trim((string)($meta['visibility'] ?? 'hr_only'));
    if (!array_key_exists($visibility, $visibilities)) {
        $visibility = 'hr_only';
    }

    $originalFilename = basename((string)($file['name'] ?? 'document'));
    $originalFilename = preg_replace('/[^\w.\- ()]/u', '_', $originalFilename) ?: 'document';
    $originalFilename = mb_substr($originalFilename, 0, 255);

    $title = trim((string)($meta['title'] ?? ''));
    if ($title === '') {
        $title = pathinfo($originalFilename, PATHINFO_FILENAME) ?: 'Untitled Document';
    }
    $title = mb_substr($title, 0, 150);

    $expiresAt = trim((string)($meta['expires_at'] ?? ''));
    if ($expiresAt !== '') {
        $dt = DateTimeImmutable::createFromFormat('Y-m-d', $expiresAt);
        if (!$dt || $dt->format('Y-m-d') !== $expiresAt) {
            throw new InvalidArgumentException('Expiration date must be in YYYY-MM-DD format.');
        }
    } else {
        $expiresAt = null;
    }

    $uploadedBy = isset($meta['uploaded_by']) && (int)$meta['uploaded_by'] > 0
        ? (int)$meta['uploaded_by']
        : null;

    // Detect real MIME type from file bytes
    $finfo = new finfo(FILEINFO_MIME_TYPE);
    $detectedMime = (string)$finfo->file($tmpPath);
    $mimeMap = getAllowedDocumentMimeMap();

    if (!isset($mimeMap[$detectedMime])) {
        throw new RuntimeException('Unsupported file format (' . $detectedMime . '). Allowed: PDF, JPG, PNG, WEBP, DOC, DOCX, XLS, XLSX, CSV, TXT.');
    }

    $ext       = $mimeMap[$detectedMime];
    $subDir    = date('Y/m');
    $targetDir = ensureDocumentStorageDirectory($subDir);
    $diskName  = bin2hex(random_bytes(16)) . '.' . $ext;
    $destPath  = $targetDir . '/' . $diskName;
    $relStored = $subDir . '/' . $diskName;

    if (!move_uploaded_file($tmpPath, $destPath)) {
        throw new RuntimeException('Failed to move uploaded file into private storage.');
    }
    @chmod($destPath, 0640);

    try {
        $stmt = $pdo->prepare('
            INSERT INTO documents (
                entity_type, entity_id, category, title,
                original_filename, stored_filename, mime_type, file_size,
                visibility, expires_at, uploaded_by
            ) VALUES (
                :entity_type, :entity_id, :category, :title,
                :original_filename, :stored_filename, :mime_type, :file_size,
                :visibility, :expires_at, :uploaded_by
            )
        ');
        $stmt->execute([
            'entity_type'       => $entityType,
            'entity_id'         => $entityId,
            'category'          => $category,
            'title'             => $title,
            'original_filename' => $originalFilename,
            'stored_filename'   => $relStored,
            'mime_type'         => $detectedMime,
            'file_size'         => $fileSize,
            'visibility'        => $visibility,
            'expires_at'        => $expiresAt,
            'uploaded_by'       => $uploadedBy,
        ]);

        $documentId = (int)$pdo->lastInsertId();

        if (function_exists('logAudit')) {
            logAudit(
                $pdo,
                'document.uploaded',
                'documents',
                $documentId,
                sprintf('Uploaded "%s" (%s) to %s #%d', $title, $originalFilename, $entityType, $entityId)
            );
        }

        return $documentId;
    } catch (Throwable $e) {
        if (file_exists($destPath)) {
            @unlink($destPath);
        }
        throw $e;
    }
}

/**
 * Fetch a single document record with uploader name.
 */
function getDocumentById(PDO $pdo, int $documentId): ?array
{
    if ($documentId <= 0) {
        return null;
    }

    $stmt = $pdo->prepare('
        SELECT d.*,
               COALESCE(NULLIF(TRIM(CONCAT(e.first_name, " ", e.last_name)), ""), u.username, "System") AS uploader_name
        FROM documents d
        LEFT JOIN users u ON d.uploaded_by = u.user_id
        LEFT JOIN employees e ON e.user_id = u.user_id
        WHERE d.document_id = :document_id
        LIMIT 1
    ');
    $stmt->execute(['document_id' => $documentId]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);

    return $row ?: null;
}

/**
 * Check whether the current user session can view/download a given document.
 */
function canAccessDocument(PDO $pdo, array $doc, array $session): bool
{
    $roles = $session['roles'] ?? [];
    if (in_array('admin', $roles, true) || in_array('hr_specialist', $roles, true)) {
        return true;
    }

    $viewerEmployeeId = (int)($session['employee_id'] ?? 0);
    if ($viewerEmployeeId <= 0) {
        return false;
    }

    $visibility = (string)($doc['visibility'] ?? 'hr_only');
    if ($visibility === 'hr_only') {
        return false;
    }

    $entityType = (string)($doc['entity_type'] ?? '');
    $entityId   = (int)($doc['entity_id'] ?? 0);
    $isManager  = in_array('manager', $roles, true);

    // Company-wide documents
    if ($entityType === 'company') {
        if ($visibility === 'employee_self') {
            return true;
        }
        return $isManager && $visibility === 'manager_and_hr';
    }

    // Load viewer's employee department/location for scope checks
    $viewerStmt = $pdo->prepare('SELECT department_id, location_id FROM employees WHERE employee_id = :eid LIMIT 1');
    $viewerStmt->execute(['eid' => $viewerEmployeeId]);
    $viewerEmp = $viewerStmt->fetch(PDO::FETCH_ASSOC) ?: [];

    if ($entityType === 'employee') {
        // Own profile document
        if ($entityId === $viewerEmployeeId && $visibility === 'employee_self') {
            return true;
        }
        // Manager viewing a direct report's document
        if ($isManager && in_array($visibility, ['manager_and_hr', 'employee_self'], true)) {
            $mgrCheck = $pdo->prepare('SELECT 1 FROM employees WHERE employee_id = :target AND manager_id = :mgr LIMIT 1');
            $mgrCheck->execute(['target' => $entityId, 'mgr' => $viewerEmployeeId]);
            if ($mgrCheck->fetchColumn()) {
                return true;
            }
        }
        return false;
    }

    if ($entityType === 'department') {
        $sameDept = ((int)($viewerEmp['department_id'] ?? 0) === $entityId);
        if (!$sameDept) {
            return false;
        }
        if ($visibility === 'employee_self') {
            return true;
        }
        return $isManager && $visibility === 'manager_and_hr';
    }

    if ($entityType === 'location') {
        $sameLoc = ((int)($viewerEmp['location_id'] ?? 0) === $entityId);
        if (!$sameLoc) {
            return false;
        }
        if ($visibility === 'employee_self') {
            return true;
        }
        return $isManager && $visibility === 'manager_and_hr';
    }

    if ($entityType === 'leave_request') {
        $lrStmt = $pdo->prepare('
            SELECT lr.employee_id, e.manager_id
            FROM leave_requests lr
            JOIN employees e ON lr.employee_id = e.employee_id
            WHERE lr.request_id = :rid
            LIMIT 1
        ');
        $lrStmt->execute(['rid' => $entityId]);
        $lr = $lrStmt->fetch(PDO::FETCH_ASSOC);
        if (!$lr) {
            return false;
        }
        if ((int)$lr['employee_id'] === $viewerEmployeeId && $visibility === 'employee_self') {
            return true;
        }
        if ($isManager && (int)$lr['manager_id'] === $viewerEmployeeId && in_array($visibility, ['manager_and_hr', 'employee_self'], true)) {
            return true;
        }
        return false;
    }

    if ($entityType === 'benefit_plan') {
        if ($visibility === 'employee_self') {
            return true;
        }
        return $isManager && $visibility === 'manager_and_hr';
    }

    return false;
}

/**
 * Check whether the current user can upload or delete documents for a target entity.
 */
function canManageDocumentsForEntity(string $entityType, int $entityId, array $session): bool
{
    $roles = $session['roles'] ?? [];
    if (in_array('admin', $roles, true) || in_array('hr_specialist', $roles, true)) {
        return true;
    }

    // Allow managers to upload department/location/leave notes if desired
    if (in_array('manager', $roles, true) && in_array($entityType, ['department', 'location', 'leave_request'], true)) {
        return true;
    }

    return false;
}

/**
 * Fetch all documents attached to an entity that the current session is permitted to see.
 */
function getDocumentsForEntity(PDO $pdo, string $entityType, int $entityId, array $session): array
{
    if (!in_array($entityType, getAllowedDocumentEntityTypes(), true)) {
        return [];
    }
    if ($entityType === 'company') {
        $entityId = 0;
    }

    $stmt = $pdo->prepare('
        SELECT d.*,
               COALESCE(NULLIF(TRIM(CONCAT(e.first_name, " ", e.last_name)), ""), u.username, "System") AS uploader_name
        FROM documents d
        LEFT JOIN users u ON d.uploaded_by = u.user_id
        LEFT JOIN employees e ON e.user_id = u.user_id
        WHERE d.entity_type = :entity_type
          AND d.entity_id = :entity_id
        ORDER BY d.created_at DESC, d.document_id DESC
    ');
    $stmt->execute([
        'entity_type' => $entityType,
        'entity_id'   => $entityId,
    ]);

    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

    return array_values(array_filter(
        $rows,
        static fn(array $doc): bool => canAccessDocument($pdo, $doc, $session)
    ));
}

/**
 * Delete a document from both disk and the database, logging the action.
 */
function deleteDocument(PDO $pdo, int $documentId): bool
{
    $doc = getDocumentById($pdo, $documentId);
    if (!$doc) {
        return false;
    }

    $diskPath = getDocumentDiskPath((string)$doc['stored_filename']);

    $del = $pdo->prepare('DELETE FROM documents WHERE document_id = :document_id');
    $del->execute(['document_id' => $documentId]);

    if (file_exists($diskPath) && is_file($diskPath)) {
        @unlink($diskPath);
    }

    if (function_exists('logAudit')) {
        logAudit(
            $pdo,
            'document.deleted',
            'documents',
            $documentId,
            sprintf('Deleted "%s" (%s) from %s #%d', $doc['title'], $doc['original_filename'], $doc['entity_type'], (int)$doc['entity_id'])
        );
    }

    return true;
}

/**
 * Format byte size into human-readable units.
 */
function formatDocumentFileSize(int $bytes): string
{
    if ($bytes >= 1048576) {
        return number_format($bytes / 1048576, 2) . ' MB';
    }
    if ($bytes >= 1024) {
        return number_format($bytes / 1024, 1) . ' KB';
    }
    return $bytes . ' B';
}
