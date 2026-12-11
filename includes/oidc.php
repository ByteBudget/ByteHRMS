<?php
// includes/oidc.php - OpenID Connect (OIDC) Helper Functions (Coexists with Local & LDAP Auth)

declare(strict_types=1);

require_once __DIR__ . '/../config/oidc.php';
require_once __DIR__ . '/auth.php';

function oidcIsConfigured(?array $cfg = null): bool
{
    $cfg = $cfg ?? getOidcConfig();

    if (empty($cfg['enabled'])) {
        return false;
    }

    if ($cfg['issuer'] === '' || $cfg['client_id'] === '' || $cfg['redirect_uri'] === '') {
        return false;
    }

    $hasAuthEndpoint  = $cfg['authorization_endpoint'] !== '';
    $hasTokenEndpoint = $cfg['token_endpoint'] !== '';

    if (!$hasAuthEndpoint || !$hasTokenEndpoint) {
        try {
            $meta = oidcDiscoverMetadata($cfg);
            $hasAuthEndpoint  = $hasAuthEndpoint || !empty($meta['authorization_endpoint']);
            $hasTokenEndpoint = $hasTokenEndpoint || !empty($meta['token_endpoint']);
        } catch (Throwable $e) {
            return false;
        }
    }

    return $hasAuthEndpoint && $hasTokenEndpoint;
}

function oidcHttpRequest(
    string $method,
    string $url,
    array $postFields = [],
    array $headers = [],
    array $cfg = []
): array {
    $cfg = $cfg ?: getOidcConfig();

    if (!filter_var($url, FILTER_VALIDATE_URL)) {
        throw new RuntimeException('Invalid OIDC endpoint URL.');
    }

    if (!function_exists('curl_init')) {
        throw new RuntimeException('PHP cURL extension is required for OIDC authentication.');
    }

    $ch = curl_init($url);
    if ($ch === false) {
        throw new RuntimeException('Unable to initialize HTTP client for OIDC request.');
    }

    $upperMethod = strtoupper($method);
    $defaultHeaders = ['Accept: application/json'];
    $mergedHeaders = array_merge($defaultHeaders, $headers);

    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_TIMEOUT        => (int)($cfg['http_timeout'] ?? 10),
        CURLOPT_CONNECTTIMEOUT => 5,
        CURLOPT_SSL_VERIFYPEER => !empty($cfg['verify_ssl']),
        CURLOPT_SSL_VERIFYHOST => !empty($cfg['verify_ssl']) ? 2 : 0,
        CURLOPT_HTTPHEADER     => $mergedHeaders,
        CURLOPT_USERAGENT      => 'ByteHRMS-OIDC/1.0',
    ]);

    if ($upperMethod === 'POST') {
        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query($postFields, '', '&', PHP_QUERY_RFC3986));
    }

    $rawBody = curl_exec($ch);
    $errno   = curl_errno($ch);
    $error   = curl_error($ch);
    $status  = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    if ($errno !== 0 || !is_string($rawBody)) {
        throw new RuntimeException('OIDC HTTP request failed: ' . ($error !== '' ? $error : 'cURL error #' . $errno));
    }

    if ($status < 200 || $status >= 300) {
        throw new RuntimeException('OIDC provider returned HTTP ' . $status . '.');
    }

    $decoded = json_decode($rawBody, true);
    if (!is_array($decoded)) {
        throw new RuntimeException('OIDC provider returned invalid JSON.');
    }

    return $decoded;
}

function oidcDiscoverMetadata(?array $cfg = null): array
{
    $cfg = $cfg ?? getOidcConfig();
    static $cache = [];

    $issuer = rtrim((string)($cfg['issuer'] ?? ''), '/');
    if ($issuer === '') {
        throw new RuntimeException('OIDC issuer URL is not configured.');
    }

    if (isset($cache[$issuer])) {
        $meta = $cache[$issuer];
    } else {
        $wellKnownUrl = $issuer . '/.well-known/openid-configuration';
        $meta = oidcHttpRequest('GET', $wellKnownUrl, [], [], $cfg);
        $cache[$issuer] = $meta;
    }

    if (!empty($cfg['authorization_endpoint'])) {
        $meta['authorization_endpoint'] = $cfg['authorization_endpoint'];
    }
    if (!empty($cfg['token_endpoint'])) {
        $meta['token_endpoint'] = $cfg['token_endpoint'];
    }
    if (!empty($cfg['userinfo_endpoint'])) {
        $meta['userinfo_endpoint'] = $cfg['userinfo_endpoint'];
    }
    if (!empty($cfg['jwks_uri'])) {
        $meta['jwks_uri'] = $cfg['jwks_uri'];
    }
    if (!empty($cfg['end_session_endpoint'])) {
        $meta['end_session_endpoint'] = $cfg['end_session_endpoint'];
    }

    return $meta;
}

function oidcBase64UrlDecode(string $input): string
{
    $remainder = strlen($input) % 4;
    if ($remainder > 0) {
        $input .= str_repeat('=', 4 - $remainder);
    }
    $decoded = base64_decode(strtr($input, '-_', '+/'), true);
    if ($decoded === false) {
        throw new RuntimeException('Invalid base64url segment in OIDC token.');
    }
    return $decoded;
}

function oidcBase64UrlEncode(string $data): string
{
    return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
}

function oidcPkceChallenge(string $codeVerifier): string
{
    return oidcBase64UrlEncode(hash('sha256', $codeVerifier, true));
}

function oidcStartAuthorization(?array $cfg = null, string $returnTo = 'dashboard.php'): string
{
    $cfg = $cfg ?? getOidcConfig();
    if (!oidcIsConfigured($cfg)) {
        throw new RuntimeException('OIDC Single Sign-On is not properly configured.');
    }

    $meta = oidcDiscoverMetadata($cfg);
    $authEndpoint = (string)($meta['authorization_endpoint'] ?? '');
    if ($authEndpoint === '' || !filter_var($authEndpoint, FILTER_VALIDATE_URL)) {
        throw new RuntimeException('OIDC authorization endpoint is missing or invalid.');
    }

    if (session_status() !== PHP_SESSION_ACTIVE) {
        session_start();
    }

    $state         = bin2hex(random_bytes(24));
    $nonce         = bin2hex(random_bytes(24));
    $codeVerifier  = bin2hex(random_bytes(32));
    $codeChallenge = oidcPkceChallenge($codeVerifier);

    $safeReturnTo = 'dashboard.php';
    if ($returnTo !== '' && !str_contains($returnTo, '://') && !str_starts_with($returnTo, '//')) {
        $candidate = ltrim($returnTo, '/');
        if ($candidate !== '' && !str_contains($candidate, "\r") && !str_contains($candidate, "\n")) {
            $safeReturnTo = $candidate;
        }
    }

    $_SESSION['oidc_auth_state'] = [
        'state'         => $state,
        'nonce'         => $nonce,
        'code_verifier' => $codeVerifier,
        'return_to'     => $safeReturnTo,
        'created_at'    => time(),
    ];

    $params = [
        'response_type'         => 'code',
        'client_id'             => $cfg['client_id'],
        'redirect_uri'          => $cfg['redirect_uri'],
        'scope'                 => implode(' ', $cfg['scopes']),
        'state'                 => $state,
        'nonce'                 => $nonce,
        'code_challenge'        => $codeChallenge,
        'code_challenge_method' => 'S256',
    ];

    $separator = str_contains($authEndpoint, '?') ? '&' : '?';
    return $authEndpoint . $separator . http_build_query($params, '', '&', PHP_QUERY_RFC3986);
}

function oidcJwkToPem(array $jwk): ?string
{
    $kty = (string)($jwk['kty'] ?? '');
    if ($kty === 'RSA') {
        $n = (string)($jwk['n'] ?? '');
        $e = (string)($jwk['e'] ?? '');
        if ($n === '' || $e === '') {
            return null;
        }
        $nBin = oidcBase64UrlDecode($n);
        $eBin = oidcBase64UrlDecode($e);

        $encodeDerLength = static function (int $len): string {
            if ($len < 128) {
                return chr($len);
            }
            $bytes = '';
            while ($len > 0) {
                $bytes = chr($len & 0xff) . $bytes;
                $len >>= 8;
            }
            return chr(0x80 | strlen($bytes)) . $bytes;
        };

        $encodeDerInt = static function (string $bin) use ($encodeDerLength): string {
            if ($bin === '' || (ord($bin[0]) & 0x80) !== 0) {
                $bin = "\x00" . $bin;
            }
            return "\x02" . $encodeDerLength(strlen($bin)) . $bin;
        };

        $rsaSeq = "\x30" . $encodeDerLength(strlen($encodeDerInt($nBin) . $encodeDerInt($eBin)))
            . $encodeDerInt($nBin) . $encodeDerInt($eBin);

        $bitString = "\x03" . $encodeDerLength(strlen($rsaSeq) + 1) . "\x00" . $rsaSeq;
        $rsaOid    = "\x30\x0d\x06\x09\x2a\x86\x48\x86\xf7\x0d\x01\x01\x01\x05\x00";
        $spkiSeq   = "\x30" . $encodeDerLength(strlen($rsaOid . $bitString)) . $rsaOid . $bitString;

        return "-----BEGIN PUBLIC KEY-----\n"
            . chunk_split(base64_encode($spkiSeq), 64, "\n")
            . "-----END PUBLIC KEY-----\n";
    }

    return null;
}

function oidcVerifyIdTokenSignature(string $idToken, array $jwksUri, array $cfg): bool
{
    $parts = explode('.', $idToken);
    if (count($parts) !== 3) {
        throw new RuntimeException('Malformed OIDC ID token.');
    }

    [$headerB64, $payloadB64, $sigB64] = $parts;
    $header = json_decode(oidcBase64UrlDecode($headerB64), true);
    if (!is_array($header)) {
        throw new RuntimeException('Invalid OIDC ID token header.');
    }

    $alg = (string)($header['alg'] ?? '');
    if ($alg === '' || strtolower($alg) === 'none') {
        throw new RuntimeException('Unsupported or unsigned OIDC ID token algorithm.');
    }

    $uri = (string)($jwksUri['jwks_uri'] ?? '');
    if ($uri === '') {
        return false;
    }

    $jwks = oidcHttpRequest('GET', $uri, [], [], $cfg);
    $keys = $jwks['keys'] ?? [];
    if (!is_array($keys) || empty($keys)) {
        return false;
    }

    $kid = (string)($header['kid'] ?? '');
    $opensslAlg = match ($alg) {
        'RS256' => OPENSSL_ALGO_SHA256,
        'RS384' => OPENSSL_ALGO_SHA384,
        'RS512' => OPENSSL_ALGO_SHA512,
        default => null,
    };

    if ($opensslAlg === null || !function_exists('openssl_verify')) {
        return false;
    }

    $signedData = $headerB64 . '.' . $payloadB64;
    $signature  = oidcBase64UrlDecode($sigB64);

    foreach ($keys as $jwk) {
        if (!is_array($jwk)) {
            continue;
        }
        if ($kid !== '' && isset($jwk['kid']) && (string)$jwk['kid'] !== $kid) {
            continue;
        }
        $pem = oidcJwkToPem($jwk);
        if ($pem === null) {
            continue;
        }
        $pubKey = openssl_pkey_get_public($pem);
        if ($pubKey === false) {
            continue;
        }
        $verified = openssl_verify($signedData, $signature, $pubKey, $opensslAlg);
        if ($verified === 1) {
            return true;
        }
    }

    return false;
}

function oidcExchangeCodeAndExtractClaims(string $code, ?array $cfg = null, ?string $expectedNonce = null, ?string $codeVerifier = null): array
{
    $cfg = $cfg ?? getOidcConfig();
    if (!oidcIsConfigured($cfg)) {
        throw new RuntimeException('OIDC Single Sign-On is not properly configured.');
    }

    $meta = oidcDiscoverMetadata($cfg);
    $tokenEndpoint = (string)($meta['token_endpoint'] ?? '');
    if ($tokenEndpoint === '' || !filter_var($tokenEndpoint, FILTER_VALIDATE_URL)) {
        throw new RuntimeException('OIDC token endpoint is missing or invalid.');
    }

    $tokenParams = [
        'grant_type'   => 'authorization_code',
        'code'         => $code,
        'redirect_uri' => $cfg['redirect_uri'],
        'client_id'    => $cfg['client_id'],
    ];
    if ($cfg['client_secret'] !== '') {
        $tokenParams['client_secret'] = $cfg['client_secret'];
    }
    if ($codeVerifier !== null && $codeVerifier !== '') {
        $tokenParams['code_verifier'] = $codeVerifier;
    }

    $tokenResponse = oidcHttpRequest('POST', $tokenEndpoint, $tokenParams, [
        'Content-Type: application/x-www-form-urlencoded',
    ], $cfg);

    $claims = [];
    $idToken = (string)($tokenResponse['id_token'] ?? '');

    if ($idToken !== '') {
        $parts = explode('.', $idToken);
        if (count($parts) !== 3) {
            throw new RuntimeException('Invalid ID token format received from OIDC provider.');
        }

        if (!empty($meta['jwks_uri'])) {
            $sigOk = oidcVerifyIdTokenSignature($idToken, ['jwks_uri' => (string)$meta['jwks_uri']], $cfg);
            if (!$sigOk) {
                throw new RuntimeException('OIDC ID token signature verification failed.');
            }
        }

        $decodedClaims = json_decode(oidcBase64UrlDecode($parts[1]), true);
        if (!is_array($decodedClaims)) {
            throw new RuntimeException('Failed to decode OIDC ID token claims.');
        }

        $now = time();
        $clockSkew = 60;

        $expectedIssuer = rtrim((string)$cfg['issuer'], '/');
        $actualIssuer   = rtrim((string)($decodedClaims['iss'] ?? ''), '/');
        if ($expectedIssuer !== '' && $actualIssuer !== $expectedIssuer) {
            throw new RuntimeException('OIDC token issuer mismatch.');
        }

        $aud = $decodedClaims['aud'] ?? null;
        $audValid = false;
        if (is_string($aud)) {
            $audValid = hash_equals($cfg['client_id'], $aud);
        } elseif (is_array($aud)) {
            foreach ($aud as $item) {
                if (is_string($item) && hash_equals($cfg['client_id'], $item)) {
                    $audValid = true;
                    break;
                }
            }
        }
        if (!$audValid) {
            throw new RuntimeException('OIDC token audience mismatch.');
        }

        if (isset($decodedClaims['exp']) && (int)$decodedClaims['exp'] < ($now - $clockSkew)) {
            throw new RuntimeException('OIDC ID token has expired.');
        }

        if (isset($decodedClaims['nbf']) && (int)$decodedClaims['nbf'] > ($now + $clockSkew)) {
            throw new RuntimeException('OIDC ID token is not yet valid.');
        }

        if ($expectedNonce !== null && $expectedNonce !== '') {
            $tokenNonce = (string)($decodedClaims['nonce'] ?? '');
            if ($tokenNonce === '' || !hash_equals($expectedNonce, $tokenNonce)) {
                throw new RuntimeException('OIDC nonce validation failed.');
            }
        }

        $claims = array_merge($claims, $decodedClaims);
    }

    $accessToken = (string)($tokenResponse['access_token'] ?? '');
    $userinfoEndpoint = (string)($meta['userinfo_endpoint'] ?? '');
    if ($accessToken !== '' && $userinfoEndpoint !== '' && filter_var($userinfoEndpoint, FILTER_VALIDATE_URL)) {
        try {
            $userinfo = oidcHttpRequest('GET', $userinfoEndpoint, [], [
                'Authorization: Bearer ' . $accessToken,
            ], $cfg);
            if (empty($claims['sub']) && !empty($userinfo['sub'])) {
                $claims['sub'] = $userinfo['sub'];
            }
            foreach ($userinfo as $k => $v) {
                if (!array_key_exists($k, $claims) || $claims[$k] === null || $claims[$k] === '') {
                    $claims[$k] = $v;
                } elseif ($k === ($cfg['groups_claim'] ?? 'groups') && is_array($v)) {
                    $claims[$k] = $v;
                }
            }
        } catch (Throwable $e) {
            if (empty($claims['sub'])) {
                throw $e;
            }
        }
    }

    if (empty($claims['sub']) || !is_string($claims['sub'])) {
        throw new RuntimeException('OIDC identity response did not include a valid subject (sub) claim.');
    }

    $claims['_issuer'] = rtrim((string)($claims['iss'] ?? $cfg['issuer']), '/');
    return $claims;
}

function oidcGenerateUniqueUsername(PDO $pdo, array $claims): string
{
    $candidates = [];
    foreach (['preferred_username', 'upn', 'nickname'] as $field) {
        if (!empty($claims[$field]) && is_string($claims[$field])) {
            $local = strstr($claims[$field], '@', true) ?: $claims[$field];
            $candidates[] = preg_replace('/[^a-zA-Z0-9._-]/', '', $local);
        }
    }
    if (!empty($claims['email']) && is_string($claims['email'])) {
        $local = strstr($claims['email'], '@', true) ?: $claims['email'];
        $candidates[] = preg_replace('/[^a-zA-Z0-9._-]/', '', $local);
    }
    $candidates[] = 'oidc_' . substr(hash('sha256', (string)$claims['sub']), 0, 12);

    $base = 'oidc_user';
    foreach ($candidates as $cand) {
        $clean = substr(strtolower(trim((string)$cand, '._-')), 0, 40);
        if (strlen($clean) >= 3) {
            $base = $clean;
            break;
        }
    }

    $username = $base;
    $suffix = 1;
    $stmt = $pdo->prepare('SELECT 1 FROM users WHERE username = :u LIMIT 1');
    while (true) {
        $stmt->execute(['u' => $username]);
        if (!$stmt->fetchColumn()) {
            return $username;
        }
        $suffixStr = '_' . $suffix;
        $username = substr($base, 0, 50 - strlen($suffixStr)) . $suffixStr;
        $suffix++;
    }
}

function oidcExtractNameParts(array $claims, string $fallbackUsername = ''): array
{
    $first = trim((string)($claims['given_name'] ?? ''));
    $last  = trim((string)($claims['family_name'] ?? ''));

    if ($first === '' && !empty($claims['name']) && is_string($claims['name'])) {
        $parts = preg_split('/\s+/', trim($claims['name']), 2) ?: [];
        $first = trim((string)($parts[0] ?? ''));
        $last  = $last !== '' ? $last : trim((string)($parts[1] ?? ''));
    }

    if ($first === '') {
        $seed = !empty($claims['email']) && is_string($claims['email'])
            ? (strstr($claims['email'], '@', true) ?: $claims['email'])
            : $fallbackUsername;
        $seed = preg_replace('/[^a-zA-Z0-9._-]/', ' ', (string)$seed);
        $tokens = preg_split('/[\s._-]+/', trim((string)$seed), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $first = ucfirst(strtolower((string)($tokens[0] ?? 'SSO')));
        if ($last === '' && isset($tokens[1])) {
            $last = ucfirst(strtolower((string)$tokens[1]));
        }
    }

    if ($first === '') {
        $first = 'SSO';
    }

    return [
        substr($first, 0, 50),
        substr($last, 0, 50),
    ];
}

function oidcEnsureEmployeeRecord(PDO $pdo, int $userId, string $email, array $claims, string $username = ''): void
{
    $checkByUser = $pdo->prepare('SELECT employee_id FROM employees WHERE user_id = :uid LIMIT 1');
    $checkByUser->execute(['uid' => $userId]);
    if ($checkByUser->fetchColumn()) {
        return;
    }

    [$firstName, $lastName] = oidcExtractNameParts($claims, $username);

    if ($email !== '') {
        $checkByEmail = $pdo->prepare('SELECT employee_id, user_id FROM employees WHERE LOWER(work_email) = :email LIMIT 1');
        $checkByEmail->execute(['email' => strtolower($email)]);
        $existingEmp = $checkByEmail->fetch(PDO::FETCH_ASSOC) ?: null;

        if ($existingEmp && empty($existingEmp['user_id'])) {
            $linkEmp = $pdo->prepare('UPDATE employees SET user_id = :uid WHERE employee_id = :eid');
            $linkEmp->execute([
                'uid' => $userId,
                'eid' => (int)$existingEmp['employee_id'],
            ]);
            return;
        }
    }

    $workEmail = $email !== '' ? $email : ($username . '@oidc.local');
    $insEmp = $pdo->prepare('
        INSERT INTO employees (
            user_id,
            first_name,
            last_name,
            work_email,
            hire_date,
            employment_status,
            employment_type
        ) VALUES (
            :user_id,
            :first_name,
            :last_name,
            :work_email,
            :hire_date,
            :employment_status,
            :employment_type
        )
    ');
    $insEmp->execute([
        'user_id'           => $userId,
        'first_name'        => $firstName,
        'last_name'         => $lastName,
        'work_email'        => substr($workEmail, 0, 100),
        'hire_date'         => date('Y-m-d'),
        'employment_status' => 'active',
        'employment_type'   => 'full_time',
    ]);
}

function oidcSyncUserRoles(PDO $pdo, int $userId, array $claims, array $cfg, bool $isNewUser): void
{
    $roleNames = [];
    $groupsClaim = (string)($cfg['groups_claim'] ?? 'groups');
    $roleMap = is_array($cfg['role_map'] ?? null) ? $cfg['role_map'] : [];

    if ($groupsClaim !== '' && !empty($claims[$groupsClaim])) {
        $rawGroups = is_array($claims[$groupsClaim]) ? $claims[$groupsClaim] : [$claims[$groupsClaim]];
        foreach ($rawGroups as $grp) {
            if (!is_string($grp) && !is_int($grp)) {
                continue;
            }
            $grpKey = trim((string)$grp);
            if ($grpKey !== '' && isset($roleMap[$grpKey])) {
                $roleNames[] = $roleMap[$grpKey];
            }
        }
    }

    $roleNames = array_values(array_unique(array_filter($roleNames, static fn($r) => is_string($r) && $r !== '')));

    if (empty($roleNames) && !empty($cfg['default_role'])) {
        $roleNames = [(string)$cfg['default_role']];
    }

    if (empty($roleNames)) {
        return;
    }

    if (!$isNewUser && empty($cfg['sync_roles_on_login'])) {
        return;
    }

    $roleIds = [];
    $selRole = $pdo->prepare('SELECT role_id FROM roles WHERE role_name = :name LIMIT 1');
    foreach ($roleNames as $roleName) {
        $selRole->execute(['name' => $roleName]);
        $rid = $selRole->fetchColumn();
        if ($rid !== false) {
            $roleIds[] = (int)$rid;
        }
    }

    if (empty($roleIds)) {
        return;
    }

    if (!$isNewUser && !empty($cfg['sync_roles_on_login'])) {
        $del = $pdo->prepare('DELETE FROM user_account_roles WHERE user_id = :uid');
        $del->execute(['uid' => $userId]);
    }

    $ins = $pdo->prepare('INSERT IGNORE INTO user_account_roles (user_id, role_id) VALUES (:uid, :rid)');
    foreach (array_unique($roleIds) as $rid) {
        $ins->execute([
            'uid' => $userId,
            'rid' => $rid,
        ]);
    }
}

function oidcResolveOrProvisionUser(PDO $pdo, array $claims, ?array $cfg = null): array
{
    $cfg = $cfg ?? getOidcConfig();

    $issuer  = (string)($claims['_issuer'] ?? $cfg['issuer']);
    $subject = (string)($claims['sub'] ?? '');
    $email   = strtolower(trim((string)($claims['email'] ?? '')));
    $emailVerified = filter_var($claims['email_verified'] ?? false, FILTER_VALIDATE_BOOLEAN);

    if ($subject === '') {
        throw new RuntimeException('OIDC subject claim is missing.');
    }

    if (!empty($cfg['require_verified_email'])) {
        if ($email === '' || !$emailVerified) {
            throw new RuntimeException('OIDC provider did not return a verified email address.');
        }
    }

    // 1. Primary lookup by OIDC issuer + subject
    $stmt = $pdo->prepare('
        SELECT *
        FROM users
        WHERE oidc_issuer = :iss AND oidc_subject = :sub
        LIMIT 1
    ');
    $stmt->execute([
        'iss' => $issuer,
        'sub' => $subject,
    ]);
    $user = $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
    $isNewUser = false;

    // 2. Optional safe match by email without disrupting LDAP users unless permitted
    if (!$user && $email !== '' && !empty($cfg['allow_link_existing_by_email'])) {
        $emailStmt = $pdo->prepare('
            SELECT *
            FROM users
            WHERE LOWER(email) = :email
            LIMIT 1
        ');
        $emailStmt->execute(['email' => $email]);
        $candidate = $emailStmt->fetch(PDO::FETCH_ASSOC) ?: null;

        if ($candidate) {
            $isLdapAccount = !empty($candidate['is_ldap_user']) || (($candidate['auth_provider'] ?? '') === 'ldap');
            if ($isLdapAccount && empty($cfg['allow_link_ldap_accounts'])) {
                throw new RuntimeException('This account is managed via LDAP. Please sign in with your LDAP credentials.');
            }

            $linkStmt = $pdo->prepare('
                UPDATE users
                SET oidc_issuer = :iss,
                    oidc_subject = :sub,
                    auth_provider = CASE
                        WHEN is_ldap_user = 1 THEN auth_provider
                        ELSE :provider
                    END
                WHERE user_id = :uid
            ');
            $linkStmt->execute([
                'iss'      => $issuer,
                'sub'      => $subject,
                'provider' => 'oidc',
                'uid'      => (int)$candidate['user_id'],
            ]);

            $reloadStmt = $pdo->prepare('SELECT * FROM users WHERE user_id = :uid LIMIT 1');
            $reloadStmt->execute(['uid' => (int)$candidate['user_id']]);
            $user = $reloadStmt->fetch(PDO::FETCH_ASSOC) ?: $candidate;
        }
    }

    // 3. Auto-provision new OIDC user if enabled
    if (!$user) {
        if (empty($cfg['auto_provision_users'])) {
            throw new RuntimeException('No ByteHRMS account is linked to your SSO identity. Contact an administrator.');
        }

        if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            throw new RuntimeException('A valid email address is required to provision an SSO account.');
        }

        $username = oidcGenerateUniqueUsername($pdo, $claims);
        $insStmt = $pdo->prepare('
            INSERT INTO users (
                username,
                email,
                password_hash,
                is_active,
                is_ldap_user,
                ldap_dn,
                auth_provider,
                oidc_issuer,
                oidc_subject
            ) VALUES (
                :username,
                :email,
                NULL,
                1,
                0,
                NULL,
                :auth_provider,
                :oidc_issuer,
                :oidc_subject
            )
        ');
        $insStmt->execute([
            'username'      => $username,
            'email'         => $email,
            'auth_provider' => 'oidc',
            'oidc_issuer'   => $issuer,
            'oidc_subject'  => $subject,
        ]);

        $newId = (int)$pdo->lastInsertId();
        $reloadStmt = $pdo->prepare('SELECT * FROM users WHERE user_id = :uid LIMIT 1');
        $reloadStmt->execute(['uid' => $newId]);
        $user = $reloadStmt->fetch(PDO::FETCH_ASSOC) ?: null;
        $isNewUser = true;

        if (!$user) {
            throw new RuntimeException('Failed to load newly provisioned OIDC user.');
        }

        oidcEnsureEmployeeRecord($pdo, (int)$user['user_id'], $email, $claims, $username);

        if (function_exists('logAudit')) {
            logAudit(
                $pdo,
                'user.oidc_provisioned',
                'user',
                (int)$user['user_id'],
                'Provisioned user via OIDC SSO: ' . (string)$user['username'],
                null,
                [
                    'username'     => (string)$user['username'],
                    'oidc_issuer'  => $issuer,
                    'oidc_subject' => $subject,
                ]
            );
        }
    }

    if (empty($user['is_active'])) {
        throw new RuntimeException('Your account is currently inactive. Contact an administrator.');
    }

    $userId = (int)$user['user_id'];
    oidcSyncUserRoles($pdo, $userId, $claims, $cfg, $isNewUser);

    return $user;
}

function oidcEstablishSession(PDO $pdo, array $user): void
{
    if (session_status() !== PHP_SESSION_ACTIVE) {
        session_start();
    }

    session_regenerate_id(true);

    $userId = (int)$user['user_id'];

    $roleStmt = $pdo->prepare('
        SELECT r.role_name
        FROM user_account_roles uar
        INNER JOIN roles r ON r.role_id = uar.role_id
        WHERE uar.user_id = :uid
    ');
    $roleStmt->execute(['uid' => $userId]);
    $roles = array_values(array_filter(array_map('strval', $roleStmt->fetchAll(PDO::FETCH_COLUMN) ?: [])));

    $empStmt = $pdo->prepare('
        SELECT employee_id, first_name, last_name, employment_status
        FROM employees
        WHERE user_id = :uid
        LIMIT 1
    ');
    $empStmt->execute(['uid' => $userId]);
    $emp = $empStmt->fetch(PDO::FETCH_ASSOC) ?: null;

    if ($emp && ($emp['employment_status'] ?? '') === 'terminated') {
        throw new RuntimeException('Access denied: employee record is terminated.');
    }

    $resolvedFirstName = trim((string)($emp['first_name'] ?? ''));
    if ($resolvedFirstName === '') {
        $resolvedFirstName = (string)$user['username'];
    }
    $resolvedLastName = trim((string)($emp['last_name'] ?? ''));

    $_SESSION['user_id']       = $userId;
    $_SESSION['username']      = (string)$user['username'];
    $_SESSION['email']         = (string)$user['email'];
    $_SESSION['first_name']    = $resolvedFirstName;
    $_SESSION['last_name']     = $resolvedLastName;
    $_SESSION['roles']         = $roles;
    $_SESSION['auth_provider'] = 'oidc';
    $_SESSION['is_ldap_user']  = !empty($user['is_ldap_user']) ? 1 : 0;
    $_SESSION['employee_id']   = $emp ? (int)$emp['employee_id'] : null;

    $updLogin = $pdo->prepare('
        UPDATE users
        SET failed_login_attempts = 0,
            locked_until = NULL,
            last_login_at = NOW()
        WHERE user_id = :uid
    ');
    $updLogin->execute(['uid' => $userId]);

    if (function_exists('logAudit')) {
        logAudit(
            $pdo,
            'auth.oidc_login',
            'user',
            $userId,
            'Signed in via OIDC SSO as ' . (string)$user['username'],
            null,
            ['auth_provider' => 'oidc']
        );
    }
}
