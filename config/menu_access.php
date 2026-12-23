<?php

return [
    /*
    |--------------------------------------------------------------------------
    | Menu Access Enforcement Rollout Flag
    |--------------------------------------------------------------------------
    |
    | Allows immediate safe rollback without rolling back migrations.
    | When disabled, EnforceMenuAccess passes through and existing middleware
    | and Policies continue enforcing role/scope/entity boundaries.
    |
    */
    'enforcement_enabled' => (bool) env('MENU_ACCESS_ENFORCEMENT_ENABLED', true),

    /*
    |--------------------------------------------------------------------------
    | Cache Settings (Versioned Keys, Compatible with file/database/array)
    |--------------------------------------------------------------------------
    */
    'cache_ttl_seconds' => (int) env('MENU_ACCESS_CACHE_TTL', 1800),

    /*
    |--------------------------------------------------------------------------
    | Canonical Operational Profiles (8 Profiles; legacy accounting -> finance)
    |--------------------------------------------------------------------------
    */
    'profiles' => [
        'admin' => [
            'label_key' => 'menu_access.profiles.admin.label',
            'description_key' => 'menu_access.profiles.admin.description',
            'icon' => 'shield-check',
            'roles' => ['admin'],
            'supplier_scope' => null,
            'sort_order' => 10,
        ],
        'purchasing' => [
            'label_key' => 'menu_access.profiles.purchasing.label',
            'description_key' => 'menu_access.profiles.purchasing.description',
            'icon' => 'briefcase',
            'roles' => ['purchasing'],
            'supplier_scope' => null,
            'sort_order' => 20,
        ],
        'finance' => [
            'label_key' => 'menu_access.profiles.finance.label',
            'description_key' => 'menu_access.profiles.finance.description',
            'icon' => 'wallet',
            'roles' => ['finance', 'accounting'],
            'supplier_scope' => null,
            'sort_order' => 30,
        ],
        'ga' => [
            'label_key' => 'menu_access.profiles.ga.label',
            'description_key' => 'menu_access.profiles.ga.description',
            'icon' => 'building-2',
            'roles' => ['ga'],
            'supplier_scope' => null,
            'sort_order' => 40,
        ],
        'qc' => [
            'label_key' => 'menu_access.profiles.qc.label',
            'description_key' => 'menu_access.profiles.qc.description',
            'icon' => 'clipboard-check',
            'roles' => ['qc'],
            'supplier_scope' => null,
            'sort_order' => 50,
        ],
        'employee' => [
            'label_key' => 'menu_access.profiles.employee.label',
            'description_key' => 'menu_access.profiles.employee.description',
            'icon' => 'user',
            'roles' => ['employee'],
            'supplier_scope' => null,
            'sort_order' => 60,
        ],
        'supplier:import' => [
            'label_key' => 'menu_access.profiles.supplier_import.label',
            'description_key' => 'menu_access.profiles.supplier_import.description',
            'icon' => 'globe',
            'roles' => ['supplier'],
            'supplier_scope' => 'import',
            'sort_order' => 70,
        ],
        'supplier:local' => [
            'label_key' => 'menu_access.profiles.supplier_local.label',
            'description_key' => 'menu_access.profiles.supplier_local.description',
            'icon' => 'receipt-text',
            'roles' => ['supplier'],
            'supplier_scope' => 'local',
            'sort_order' => 80,
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Always-Allowed Core, Authentication, Public & Infrastructure Routes
    |--------------------------------------------------------------------------
    |
    | These routes are never blocked by Menu Access Management. Authentication,
    | role/scope middleware, EnforceSupplierDomain, and Policies still apply.
    |
    */
    'always_allowed_routes' => [
        // Public, Auth, SSO, MFA, Session & Locale
        'login',
        'login.*',
        'logout',
        'password.*',
        'two-factor.*',
        'passport.*',
        'sso.*',
        'session.*',
        'locale.*',
        'receipts.*',
        'supplier.register',
        'supplier.register.*',
        'supplier.registration.*',

        // Core Account & Portal Context (Q3 decision)
        'dashboard',
        'supplier-context.*',
        'profile.*',
        'notifications.*',

        // Portal Shell, Lookup & Shared UI Helpers
        'portal.page',
        'ui.lookups.*',
        'table-views.*',
        'context-panel.*',
        'print-preview.*',
        'grid-record-detail.*',

        // Entity-Policy Protected Document & PDF Streamers
        'attachments.*',
        'local-invoice-documents.*',
        'supplier-master-documents.*',
        'ga-claim-documents.*',
        'shared.pdf.*',

        // Inline Export Helpers & Topbar Chat Unread Poller
        'exports.preview-count',
        'exports.search-suggestions',
        'exports.document-lookup',
        'exports.definitions.*',
        'export-presets.*',
        'exports.status',
        'exports.cancel',
        'exports.rerun',
        'exports.download',
        'conversations.unread-count',
    ],
];
