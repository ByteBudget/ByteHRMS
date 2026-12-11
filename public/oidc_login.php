<?php
// public/oidc_login.php - Initiates OpenID Connect (OIDC) Authorization Flow

declare(strict_types=1);

require_once __DIR__ . '/../includes/oidc.php';

if (session_status() !== PHP_SESSION_ACTIVE) {
    session_start();
}

// If already logged in, send straight to target or dashboard
if (!empty($_SESSION['user_id'])) {
    $existingReturn = (string)($_GET['return_to'] ?? 'dashboard.php');
    if ($existingReturn === '' || str_contains($existingReturn, '://') || str_starts_with($existingReturn, '//')) {
        $existingReturn = 'dashboard.php';
    }
    header('Location: ' . ltrim($existingReturn, '/'));
    exit;
}

$returnTo = trim((string)($_GET['return_to'] ?? 'dashboard.php'));

try {
    $cfg = getOidcConfig();
    if (!oidcIsConfigured($cfg)) {
        throw new RuntimeException('OIDC Single Sign-On is not enabled or is missing required configuration.');
    }

    $authUrl = oidcStartAuthorization($cfg, $returnTo);
    header('Location: ' . $authUrl);
    exit;
} catch (Throwable $e) {
    $_SESSION['oidc_login_error'] = $e->getMessage();
    header('Location: login.php?sso_error=1');
    exit;
}
