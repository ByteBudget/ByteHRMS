<?php
// public/oidc_callback.php - Handles OpenID Connect (OIDC) Provider Callback & Session Setup

declare(strict_types=1);

require_once __DIR__ . '/../includes/oidc.php';

if (session_status() !== PHP_SESSION_ACTIVE) {
    session_start();
}

$failRedirect = static function (string $message): void {
    $_SESSION['oidc_login_error'] = $message;
    header('Location: login.php?sso_error=1');
    exit;
};

try {
    $cfg = getOidcConfig();
    if (!oidcIsConfigured($cfg)) {
        $failRedirect('OIDC Single Sign-On is not enabled or is missing required configuration.');
    }

    // Surface provider-reported OAuth/OIDC errors cleanly
    $providerError = trim((string)($_GET['error'] ?? ''));
    if ($providerError !== '') {
        $providerDesc = trim((string)($_GET['error_description'] ?? ''));
        $msg = 'SSO sign-in failed (' . $providerError . ')';
        if ($providerDesc !== '') {
            $msg .= ': ' . $providerDesc;
        }
        $failRedirect($msg);
    }

    $authState = $_SESSION['oidc_auth_state'] ?? null;
    unset($_SESSION['oidc_auth_state']);

    if (!is_array($authState) || empty($authState['state'])) {
        $failRedirect('Invalid or expired SSO login session. Please try signing in again.');
    }

    $createdAt = (int)($authState['created_at'] ?? 0);
    if ($createdAt <= 0 || (time() - $createdAt) > 600) {
        $failRedirect('Your SSO sign-in request timed out. Please try signing in again.');
    }

    $receivedState = (string)($_GET['state'] ?? '');
    if ($receivedState === '' || !hash_equals((string)$authState['state'], $receivedState)) {
        $failRedirect('SSO state parameter mismatch. Please try signing in again.');
    }

    $code = trim((string)($_GET['code'] ?? ''));
    if ($code === '') {
        $failRedirect('Authorization code was not returned by the SSO provider.');
    }

    $expectedNonce = isset($authState['nonce']) ? (string)$authState['nonce'] : null;
    $codeVerifier  = isset($authState['code_verifier']) ? (string)$authState['code_verifier'] : null;
    $returnTo      = (string)($authState['return_to'] ?? 'dashboard.php');

    if ($returnTo === '' || str_contains($returnTo, '://') || str_starts_with($returnTo, '//')) {
        $returnTo = 'dashboard.php';
    }
    $returnTo = ltrim($returnTo, '/');

    $claims = oidcExchangeCodeAndExtractClaims($code, $cfg, $expectedNonce, $codeVerifier);
    $user   = oidcResolveOrProvisionUser($pdo, $claims, $cfg);
    oidcEstablishSession($pdo, $user);

    header('Location: ' . $returnTo);
    exit;
} catch (Throwable $e) {
    $failRedirect($e->getMessage());
}
