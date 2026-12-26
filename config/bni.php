<?php

return [
    'hostname' => env('BNI_HOSTNAME', 'api.bni-ecollection.com'),
    'hostname_staging' => env('BNI_HOSTNAME_STAGING', 'apibeta.bni-ecollection.com'),
    'port' => (int) env('BNI_PORT', 443),
    'origin' => env('BNI_ORIGIN', 'your-origin'),
    'client_id' => env('BNI_CLIENT_ID', '320'),
    // VA (eCollection) credentials used by `bni:reconcile` (inquiry) — same secret BNI uses for notifications.
    'secret' => env('BNI_VA_SECRET', ''),
    'prefix' => env('BNI_VA_PREFIX', ''),
    'timeout' => (int) env('BNI_TIMEOUT', 15),
    'verify_ssl' => (bool) env('BNI_VERIFY_SSL', true),
    'oauth_timeout_minutes' => (int) env('BNI_OAUTH_TIMEOUT', 15),

    'routes' => [
        // false: the package registers no routes (callbacks, SNAP tenant routes, mock routes).
        'enabled' => true,
        // Prefix of the eCollection/QRIS callback routes. The SNAP tenant routes always live under `api/`
        // (that URL is registered at BNI).
        'prefix' => env('BNI_ROUTE_PREFIX', ''),
        // Middleware for every provider callback route (they stay public; signatures are verified in the controller).
        'webhook_middleware' => ['api'],
        // Canned mock endpoints for local development. Never enable in production.
        'mock' => (bool) env('BNI_MOCK_ROUTES', false),
    ],

    // Max allowed clock skew (seconds) for X-TIMESTAMP on inbound SNAP requests (token + QRIS notify).
    'callback_timestamp_tolerance' => (int) env('BNI_CALLBACK_TIMESTAMP_TOLERANCE', 300),

    // VA (eCollection) payment notifications: client_id => secret_key used to decrypt the BniEnc payload.
    // Notifications from unknown client_ids are rejected.
    'va_callback' => array_filter([
        (string) env('BNI_CLIENT_ID', '') => env('BNI_VA_SECRET', ''),
    ]),

    // Konfigurasi SNAP (dipakai channel qris)
    'snap' => [
        'base_url' => env('BNI_SNAP_BASE_URL', 'https://merchant-api.qris-bni.com/apisnap'),
        'base_url_staging' => env('BNI_SNAP_BASE_URL_STAGING', 'https://qris-merchant-api.spesandbox.com/apisnap'),

        'version' => env('BNI_SNAP_VERSION', 'v1.0'),

        'client_id' => env('BNI_SNAP_CLIENT_ID', env('BNI_CLIENT_ID')),
        'client_key' => env('BNI_SNAP_CLIENT_KEY', env('BNI_CLIENT_ID')),
        'client_secret' => env('BNI_SNAP_CLIENT_SECRET', ''),
        'partner_id' => env('BNI_SNAP_PARTNER_ID', ''),

        'private_key_path' => env('BNI_SNAP_PRIVATE_KEY_PATH', storage_path('app/bni/snap_private_key.pem')),
        'public_key_path' => env('BNI_SNAP_PUBLIC_KEY_PATH', storage_path('app/bni/snap_public_key.pem')),

        'signature_type' => (int) env('BNI_SNAP_SIGNATURE_TYPE', 1),

        'timeout' => (int) env('BNI_SNAP_TIMEOUT', env('BNI_TIMEOUT', 15)),
        'verify_ssl' => (bool) env('BNI_SNAP_VERIFY_SSL', env('BNI_VERIFY_SSL', true)),
    ],

    'qris' => [
        'merchant_id' => env('BNI_QRIS_MERCHANT_ID', ''),
        'terminal_id' => env('BNI_QRIS_TERMINAL_ID', ''),
        'path_access_token'  => env('BNI_QRIS_PATH_ACCESS_TOKEN', '/access-token/b2b'),
    ],

    'schedule' => [
        'enabled' => env('BNI_SCHEDULE_ENABLED', false),
        'cron' => env('BNI_SCHEDULE_CRON', '*/5 * * * *'),
    ],

    'logging' => [
        'enabled' => env('BNI_LOGGING_ENABLED', false),
    ],

    // SNAP (QRIS) inbound clients, keyed by X-CLIENT-KEY:
    // 'client-id' => [
    //     'client_secret' => '...',                      // HMAC key for signature_type 1
    //     'public_key_path' => 'storage/keys/bni.pem',   // BNI public key (token request + signature_type 2)
    //     'signature_type' => 1,
    // ],
    'callback' => [],

];
