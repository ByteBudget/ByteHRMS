<?php
// public/document_action.php - POST Handler for Document Uploads & Deletions
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/documents.php';

requireLogin();

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: dashboard.php');
    exit;
}

verifyCsrf();

/**
 * Only allow relative internal redirect targets to prevent open-redirect vulnerabilities.
 */
function resolveSafeDocumentRedirect(string $candidate): string
{
    $candidate = trim($candidate);
    if ($candidate === '' || preg_match('#^(?:[a-z]+:)?//#i', $candidate) || str_contains($candidate, "\n") || str_contains($candidate, "\r")) {
        return 'dashboard.php';
    }
    return ltrim($candidate, '/');
}

$action      = trim((string)($_POST['action'] ?? ''));
$redirectUrl = resolveSafeDocumentRedirect((string)($_POST['redirect_to'] ?? 'dashboard.php'));

try {
    if ($action === 'upload_document') {
        $entityType = trim((string)($_POST['entity_type'] ?? ''));
        $entityId   = (int)($_POST['entity_id'] ?? 0);

        if (!in_array($entityType, getAllowedDocumentEntityTypes(), true)) {
            throw new RuntimeException('Invalid target entity type.');
        }

        if (!canManageDocumentsForEntity($entityType, $entityId, $_SESSION)) {
            throw new RuntimeException('You do not have permission to upload documents here.');
        }

        if (!isset($_FILES['document_file'])) {
            throw new RuntimeException('No file was received by the server.');
        }

        uploadDocument($pdo, $_FILES['document_file'], [
            'entity_type' => $entityType,
            'entity_id'   => $entityId,
            'category'    => $_POST['category'] ?? 'general',
            'title'       => $_POST['title'] ?? '',
            'visibility'  => $_POST['visibility'] ?? 'hr_only',
            'expires_at'  => $_POST['expires_at'] ?? '',
            'uploaded_by' => $_SESSION['user_id'] ?? null,
        ]);

        $_SESSION['flash_success'] = 'Document uploaded successfully.';
    } elseif ($action === 'delete_document') {
        $documentId = filter_input(INPUT_POST, 'document_id', FILTER_VALIDATE_INT) ?: 0;
        $doc = getDocumentById($pdo, $documentId);

        if (!$doc) {
            throw new RuntimeException('Document not found.');
        }

        if (!canManageDocumentsForEntity((string)$doc['entity_type'], (int)$doc['entity_id'], $_SESSION)) {
            throw new RuntimeException('You do not have permission to delete this document.');
        }

        deleteDocument($pdo, $documentId);
        $_SESSION['flash_success'] = 'Document deleted.';
    } else {
        throw new RuntimeException('Unsupported document action.');
    }
} catch (Throwable $e) {
    $_SESSION['flash_error'] = $e->getMessage();
}

header('Location: ' . $redirectUrl);
exit;
