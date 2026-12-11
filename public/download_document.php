<?php
// public/download_document.php - Authenticated Secure Document Streamer
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/documents.php';

requireLogin();

$documentId = filter_input(INPUT_GET, 'id', FILTER_VALIDATE_INT) ?: 0;
$forceDownload = (($_GET['download'] ?? '') === '1');

if ($documentId <= 0) {
    http_response_code(400);
    exit('Invalid document request.');
}

$doc = getDocumentById($pdo, $documentId);
if (!$doc) {
    http_response_code(404);
    exit('Document not found.');
}

if (!canAccessDocument($pdo, $doc, $_SESSION)) {
    http_response_code(403);
    exit('You do not have permission to access this document.');
}

$diskPath = getDocumentDiskPath((string)$doc['stored_filename']);
if (!is_file($diskPath) || !is_readable($diskPath)) {
    http_response_code(404);
    exit('Document file is missing from storage.');
}

if (function_exists('logAudit')) {
    logAudit(
        $pdo,
        'document.downloaded',
        'documents',
        $documentId,
        sprintf('Accessed "%s" (%s)', $doc['title'], $doc['original_filename'])
    );
}

// Clear any buffered output so binary files are never corrupted
while (ob_get_level() > 0) {
    ob_end_clean();
}

$mimeType = (string)($doc['mime_type'] ?? 'application/octet-stream');
$inlineAllowed = [
    'application/pdf',
    'image/jpeg',
    'image/png',
    'image/webp',
    'text/plain',
];
$disposition = (!$forceDownload && in_array($mimeType, $inlineAllowed, true)) ? 'inline' : 'attachment';

$safeFilename = str_replace(['"', "\r", "\n"], '', (string)$doc['original_filename']);
$encodedFilename = rawurlencode($safeFilename);

header('Content-Type: ' . $mimeType);
header('Content-Length: ' . (string)filesize($diskPath));
header('Content-Disposition: ' . $disposition . '; filename="' . $safeFilename . '"; filename*=UTF-8\'\'' . $encodedFilename);
header('X-Content-Type-Options: nosniff');
header('Cache-Control: private, no-store, no-cache, must-revalidate, max-age=0');
header('Pragma: no-cache');

readfile($diskPath);
exit;
