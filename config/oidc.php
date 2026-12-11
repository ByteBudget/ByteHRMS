<?php
// config/oidc.php - OpenID Connect (OIDC) Single Sign-On Configuration

declare(strict_types=1);

require_once __DIR__ . '/bootstrap.php';

function getOidcConfig(): array
{
    $rawScopes = (string)env('OIDC_SCOPES', 'openid profile email');
    $scopes = preg_split('/[\s,]+/', trim($rawScopes), -1, PREG_SPLIT_NO_EMPTY) ?: ['openid', 'profile', 'email'];
    if (!in_array('openid', $scopes, true)) {
        array_unshift($scopes, 'openid');
    }

    $rawGroupMap = (string)env('OIDC_ROLE_MAP_JSON', '');
    $roleMap = [];
    if ($rawGroupMap !== '') {
        $decodedMap = json_decode($rawGroupMap, true);
        if (is_array($decodedMap)) {
            foreach ($decodedMap as $claimValue => $roleName) {
                $k = trim((string)$claimValue);
                $v = trim((string)$roleName);
                if ($k !== '' && $v !== '') {
                    $roleMap[$k] = $v;
                }
            }
        }
    }

    $httpTimeout = (int)env('OIDC_HTTP_TIMEOUT', 10);
    if ($httpTimeout < 3) {
        $httpTimeout = 3;
    } elseif ($httpTimeout > 60) {
        $httpTimeout = 60;
    }

    $config = [
        'enabled'                      => filter_var(env('OIDC_ENABLED', false), FILTER_VALIDATE_BOOLEAN),
        'provider_name'                => trim((string)env('OIDC_PROVIDER_NAME', 'SSO (OIDC)')),
        'issuer'                       => rtrim(trim((string)env('OIDC_ISSUER', '')), '/'),
        'client_id'                    => trim((string)env('OIDC_CLIENT_ID', '')),
        'client_secret'                => (string)env('OIDC_CLIENT_SECRET', ''),
        'redirect_uri'                 => trim((string)env('OIDC_REDIRECT_URI', '')),
        'scopes'                       => array_values(array_unique($scopes)),
        // Optional explicit endpoint overrides (if empty, fetched from /.well-known/openid-configuration)
        'authorization_endpoint'       => trim((string)env('OIDC_AUTHORIZATION_ENDPOINT', '')),
        'token_endpoint'               => trim((string)env('OIDC_TOKEN_ENDPOINT', '')),
        'userinfo_endpoint'            => trim((string)env('OIDC_USERINFO_ENDPOINT', '')),
        'jwks_uri'                     => trim((string)env('OIDC_JWKS_URI', '')),
        'end_session_endpoint'         => trim((string)env('OIDC_END_SESSION_ENDPOINT', '')),
        // Account linking & provisioning behavior
        'auto_provision_users'         => filter_var(env('OIDC_AUTO_PROVISION', false), FILTER_VALIDATE_BOOLEAN),
        'allow_link_existing_by_email' => filter_var(env('OIDC_LINK_BY_EMAIL', true), FILTER_VALIDATE_BOOLEAN),
        'allow_link_ldap_accounts'     => filter_var(env('OIDC_ALLOW_LINK_LDAP', false), FILTER_VALIDATE_BOOLEAN),
        'default_role'                 => trim((string)env('OIDC_DEFAULT_ROLE', 'employee')),
        'groups_claim'                 => trim((string)env('OIDC_GROUPS_CLAIM', 'groups')),
        'role_map'                     => $roleMap,
        'sync_roles_on_login'          => filter_var(env('OIDC_SYNC_ROLES_ON_LOGIN', false), FILTER_VALIDATE_BOOLEAN),
        'require_verified_email'       => filter_var(env('OIDC_REQUIRE_VERIFIED_EMAIL', true), FILTER_VALIDATE_BOOLEAN),
        'verify_ssl'                   => filter_var(env('OIDC_VERIFY_SSL', true), FILTER_VALIDATE_BOOLEAN),
        'http_timeout'                 => $httpTimeout,
    ];

    $savedFile = __DIR__ . '/oidc_settings.json';
    if (is_file($savedFile) && is_readable($savedFile)) {
        $decodedSaved = json_decode((string)file_get_contents($savedFile), true);
        if (is_array($decodedSaved)) {
            $savedScopes = $config['scopes'];
            if (isset($decodedSaved['scopes'])) {
                if (is_array($decodedSaved['scopes'])) {
                    $parsedScopes = array_values(array_unique(array_filter(array_map('trim', array_map('strval', $decodedSaved['scopes'])))));
                } else {
                    $parsedScopes = preg_split('/[\s,]+/', trim((string)$decodedSaved['scopes']), -1, PREG_SPLIT_NO_EMPTY) ?: [];
                }
                if (!empty($parsedScopes)) {
                    if (!in_array('openid', $parsedScopes, true)) {
                        array_unshift($parsedScopes, 'openid');
                    }
                    $savedScopes = array_values(array_unique($parsedScopes));
                }
            }

            $savedRoleMap = $config['role_map'];
            if (isset($decodedSaved['role_map']) && is_array($decodedSaved['role_map'])) {
                $normalizedMap = [];
                foreach ($decodedSaved['role_map'] as $claimValue => $roleName) {
                    $k = trim((string)$claimValue);
                    $v = trim((string)$roleName);
                    if ($k !== '' && $v !== '') {
                        $normalizedMap[$k] = $v;
                    }
                }
                $savedRoleMap = $normalizedMap;
            }

            $savedTimeout = isset($decodedSaved['http_timeout']) ? (int)$decodedSaved['http_timeout'] : $config['http_timeout'];
            if ($savedTimeout < 3) {
                $savedTimeout = 3;
            } elseif ($savedTimeout > 60) {
                $savedTimeout = 60;
            }

            $config = [
                'enabled'                      => array_key_exists('enabled', $decodedSaved)
                    ? filter_var($decodedSaved['enabled'], FILTER_VALIDATE_BOOLEAN)
                    : $config['enabled'],
                'provider_name'                => array_key_exists('provider_name', $decodedSaved)
                    ? (trim((string)$decodedSaved['provider_name']) !== '' ? trim((string)$decodedSaved['provider_name']) : 'SSO (OIDC)')
                    : $config['provider_name'],
                'issuer'                       => array_key_exists('issuer', $decodedSaved)
                    ? rtrim(trim((string)$decodedSaved['issuer']), '/')
                    : $config['issuer'],
                'client_id'                    => array_key_exists('client_id', $decodedSaved)
                    ? trim((string)$decodedSaved['client_id'])
                    : $config['client_id'],
                'client_secret'                => array_key_exists('client_secret', $decodedSaved)
                    ? (string)$decodedSaved['client_secret']
                    : $config['client_secret'],
                'redirect_uri'                 => array_key_exists('redirect_uri', $decodedSaved)
                    ? trim((string)$decodedSaved['redirect_uri'])
                    : $config['redirect_uri'],
                'scopes'                       => $savedScopes,
                'authorization_endpoint'       => array_key_exists('authorization_endpoint', $decodedSaved)
                    ? trim((string)$decodedSaved['authorization_endpoint'])
                    : $config['authorization_endpoint'],
                'token_endpoint'               => array_key_exists('token_endpoint', $decodedSaved)
                    ? trim((string)$decodedSaved['token_endpoint'])
                    : $config['token_endpoint'],
                'userinfo_endpoint'            => array_key_exists('userinfo_endpoint', $decodedSaved)
                    ? trim((string)$decodedSaved['userinfo_endpoint'])
                    : $config['userinfo_endpoint'],
                'jwks_uri'                     => array_key_exists('jwks_uri', $decodedSaved)
                    ? trim((string)$decodedSaved['jwks_uri'])
                    : $config['jwks_uri'],
                'end_session_endpoint'         => array_key_exists('end_session_endpoint', $decodedSaved)
                    ? trim((string)$decodedSaved['end_session_endpoint'])
                    : $config['end_session_endpoint'],
                'auto_provision_users'         => array_key_exists('auto_provision_users', $decodedSaved)
                    ? filter_var($decodedSaved['auto_provision_users'], FILTER_VALIDATE_BOOLEAN)
                    : $config['auto_provision_users'],
                'allow_link_existing_by_email' => array_key_exists('allow_link_existing_by_email', $decodedSaved)
                    ? filter_var($decodedSaved['allow_link_existing_by_email'], FILTER_VALIDATE_BOOLEAN)
                    : $config['allow_link_existing_by_email'],
                'allow_link_ldap_accounts'     => array_key_exists('allow_link_ldap_accounts', $decodedSaved)
                    ? filter_var($decodedSaved['allow_link_ldap_accounts'], FILTER_VALIDATE_BOOLEAN)
                    : $config['allow_link_ldap_accounts'],
                'default_role'                 => array_key_exists('default_role', $decodedSaved)
                    ? (trim((string)$decodedSaved['default_role']) !== '' ? trim((string)$decodedSaved['default_role']) : 'employee')
                    : $config['default_role'],
                'groups_claim'                 => array_key_exists('groups_claim', $decodedSaved)
                    ? (trim((string)$decodedSaved['groups_claim']) !== '' ? trim((string)$decodedSaved['groups_claim']) : 'groups')
                    : $config['groups_claim'],
                'role_map'                     => $savedRoleMap,
                'sync_roles_on_login'          => array_key_exists('sync_roles_on_login', $decodedSaved)
                    ? filter_var($decodedSaved['sync_roles_on_login'], FILTER_VALIDATE_BOOLEAN)
                    : $config['sync_roles_on_login'],
                'require_verified_email'       => array_key_exists('require_verified_email', $decodedSaved)
                    ? filter_var($decodedSaved['require_verified_email'], FILTER_VALIDATE_BOOLEAN)
                    : $config['require_verified_email'],
                'verify_ssl'                   => array_key_exists('verify_ssl', $decodedSaved)
                    ? filter_var($decodedSaved['verify_ssl'], FILTER_VALIDATE_BOOLEAN)
                    : $config['verify_ssl'],
                'http_timeout'                 => $savedTimeout,
            ];
        }
    }

    return $config;
}
