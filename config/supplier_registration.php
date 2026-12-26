<?php

return [
    /*
    |--------------------------------------------------------------------------
    | Supplier Company Titles
    |--------------------------------------------------------------------------
    |
    | Recognised legal entity prefixes/titles. "Other" triggers a custom
    | free-text title field in the registration form.
    |
    */
    'company_titles' => [
        'PT',
        'CV',
        'UD',
        'PD',
        'VPD',
        'Firma',
        'Koperasi',
        'Yayasan',
        'Company',
        'Other',
    ],

    /*
    |--------------------------------------------------------------------------
    | Supplier Business Categories
    |--------------------------------------------------------------------------
    */
    'categories' => [
        'Steel Manufacturer',
        'Machining & Fabrication',
        'Distributor / Agent',
        'Service Provider',
        'General Supplier',
        'Other',
    ],

    /*
    |--------------------------------------------------------------------------
    | Registration Documents Policy
    |--------------------------------------------------------------------------
    |
    | Maximum file size in kilobytes and allowed MIME types / extensions.
    |
    */
    'documents' => [
        'max_size_kb' => 5120, // 5 MB
        'allowed_mimes' => ['application/pdf', 'image/jpeg', 'image/png'],
        'allowed_extensions' => ['pdf', 'jpg', 'jpeg', 'png'],
    ],

    /*
    |--------------------------------------------------------------------------
    | Registration Access Credential Settings
    |--------------------------------------------------------------------------
    */
    'access' => [
        'token_ttl_days' => 30,
        'session_ttl_minutes' => 60,
        'max_login_attempts_per_window' => 5,
        'rate_limit_window_minutes' => 10,
    ],

    /*
    |--------------------------------------------------------------------------
    | Public Registration & Tracking Country Geofencing (Zero Third-Party)
    |--------------------------------------------------------------------------
    |
    | Pure-PHP IP-to-country gate backed by a locally compiled binary index
    | built from official NRO Extended Delegated Statistics (all 5 RIRs).
    | Keep disabled until `php artisan geoip:sync` has populated the index.
    |
    */
    'geo' => [
        'enabled' => filter_var(env('SUPPLIER_REGISTRATION_GEO_ENABLED', false), FILTER_VALIDATE_BOOLEAN),
        'allowed_countries' => env('SUPPLIER_REGISTRATION_GEO_COUNTRIES', 'ID'),
        'allowlist_cidrs' => env('SUPPLIER_REGISTRATION_GEO_ALLOWLIST_CIDRS', ''),
        'fail_open' => filter_var(env('SUPPLIER_REGISTRATION_GEO_FAIL_OPEN', true), FILTER_VALIDATE_BOOLEAN),
        'storage_path' => env('SUPPLIER_REGISTRATION_GEO_PATH', storage_path('app/private/geoip')),
        'stale_after_days' => (int) env('SUPPLIER_REGISTRATION_GEO_STALE_DAYS', 14),
        'source_url' => env(
            'SUPPLIER_REGISTRATION_GEO_SOURCE_URL',
            'https://ftp.ripe.net/pub/stats/ripencc/nro-stats/latest/nro-delegated-stats'
        ),
        'checksum_url' => env(
            'SUPPLIER_REGISTRATION_GEO_CHECKSUM_URL',
            'https://ftp.ripe.net/pub/stats/ripencc/nro-stats/latest/nro-delegated-stats.sha256'
        ),
        'allowed_hosts' => env('SUPPLIER_REGISTRATION_GEO_ALLOWED_HOSTS', 'ftp.ripe.net,ftp.apnic.net'),
        'sync_timeout_seconds' => (int) env('SUPPLIER_REGISTRATION_GEO_SYNC_TIMEOUT', 300),
        'max_checksum_bytes' => 65_536,
        'max_source_bytes' => 128 * 1024 * 1024,
        'min_v4_records' => 10_000,
        'min_v6_records' => 1_000,
    ],
];
