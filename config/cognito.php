<?php

return [
    // Trust configuration, never token-supplied URLs. Commercial and China partitions only.
    'region' => env('COGNITO_REGION'),
    'pool_id' => env('COGNITO_POOL_ID'),
    'domain' => env('COGNITO_DOMAIN'), // Host only; HTTPS is enforced.
    'client_id' => env('COGNITO_CLIENT_ID'),
    'client_secret' => env('COGNITO_CLIENT_SECRET'), // Null/empty means a public client.
    'callback_uri' => env('COGNITO_CALLBACK_URI'),
    'logout_uri' => env('COGNITO_LOGOUT_URI'), // Must also appear in AWS's allowed sign-out URLs.
    'allow_local_http' => (bool) env('COGNITO_ALLOW_LOCAL_HTTP', false), // localhost/127.0.0.1 only.
    'guard' => env('COGNITO_GUARD', 'web'), // Must be a session guard.
    'routes' => [
        'enabled' => (bool) env('COGNITO_ROUTES_ENABLED', true),
        'prefix' => env('COGNITO_ROUTE_PREFIX', 'cognito'),
        'name_prefix' => env('COGNITO_ROUTE_NAME_PREFIX', 'cognito.'),
    ],
    'fallback' => env('COGNITO_FALLBACK', '/'), // Relative local path only.
    'identity_providers' => [], // Explicit allowed provider names for the login query parameter.
    'attempt_lifetime' => (int) env('COGNITO_ATTEMPT_LIFETIME', 300),
    'attempt_limit' => (int) env('COGNITO_ATTEMPT_LIMIT', 5),
    'clock_skew' => (int) env('COGNITO_CLOCK_SKEW', 30), // Bounded to 0..120 seconds.
    'connect_timeout' => (int) env('COGNITO_CONNECT_TIMEOUT', 3),
    'request_timeout' => (int) env('COGNITO_REQUEST_TIMEOUT', 10),
    'cache_store' => env('COGNITO_CACHE_STORE', 'file'), // Shared store on multiple servers.
    'cache_prefix' => env('COGNITO_CACHE_PREFIX', 'cognito:jwks:'),
    'jwks_ttl' => (int) env('COGNITO_JWKS_TTL', 3600),
    'jwks_refresh_interval' => (int) env('COGNITO_JWKS_REFRESH_INTERVAL', 30),
    // Bind these contracts in the application's provider, or set implementation class names.
    'user_resolver' => null,
    'access_policy' => null,
    'admin' => [
        'enabled' => (bool) env('COGNITO_ADMIN_ENABLED', false),
        'authorization' => null, // Host AdminAuthorization implementation; deny if missing.
        'features' => [
            'create' => false, 'update' => false, 'delete_attributes' => false,
            'confirm_signup' => false, 'set_password' => false, 'delete_identity' => false,
            'verify_email' => false,
        ],
        // Empty allowlists deliberately deny attribute changes by default.
        'create_attributes' => [],
        'update_attributes' => [],
        'delete_attributes' => [],
    ],
];
