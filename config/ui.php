<?php

return [
    'auth_splash' => [
        'enabled' => (bool) env('AUTH_SPLASH_ENABLED', true),
        'login_page_enabled' => (bool) env('AUTH_SPLASH_LOGIN_PAGE_ENABLED', false),
        // The login page shows the logo and prepares the portal page before the browser leaves it.
        'prepare_enabled' => (bool) env('AUTH_SPLASH_PREPARE_ENABLED', true),
        'pending_ttl_seconds' => 30,
        'min_visible_ms' => (int) env('AUTH_SPLASH_MIN_VISIBLE_MS', 600),
        'max_visible_ms' => (int) env('AUTH_SPLASH_MAX_VISIBLE_MS', 60000),
        'media_fallback_ms' => (int) env('AUTH_SPLASH_MEDIA_FALLBACK_MS', 500),
        'hard_timeout_ms' => (int) env('AUTH_SPLASH_MAX_VISIBLE_MS', 60000),
        'slow_after_ms' => 2000,
        'fade_ms' => (int) env('AUTH_SPLASH_FADE_MS', 500),
        'cleanup_ms' => (int) env('AUTH_SPLASH_CLEANUP_MS', 600),
    ],

    'workspace_shell' => [
        'enabled' => (bool) env('WORKSPACE_SHELL_ENABLED', true),
        'max_sessions' => (int) env('WORKSPACE_SHELL_MAX_SESSIONS', env('WORKSPACE_SHELL_MAX_TABS', 36)),
        'max_tabs' => (int) env('WORKSPACE_SHELL_MAX_SESSIONS', env('WORKSPACE_SHELL_MAX_TABS', 36)),
        'max_live_frames' => (int) env('WORKSPACE_SHELL_MAX_LIVE_FRAMES', 18),
        'stale_after_seconds' => (int) env('WORKSPACE_SHELL_STALE_AFTER_SECONDS', 180),
        'slot_timeout_ms' => (int) env('WORKSPACE_SHELL_SLOT_TIMEOUT_MS', 30000),
        'data_ready_timeout_ms' => (int) env('WORKSPACE_SHELL_DATA_READY_TIMEOUT_MS', 12000),
        'queue_wait_timeout_ms' => (int) env('WORKSPACE_SHELL_QUEUE_WAIT_TIMEOUT_MS', 60000),
        'server_tabs_timeout_ms' => (int) env('UI_SERVER_TABS_TIMEOUT_MS', 30000),
    ],

    // Infor LN "flush session" surface: pages render edge-to-edge inside the
    // workspace panel instead of cards on a grey canvas. Off restores the card
    // layout byte-for-byte; run config:cache after changing it.
    'flush_layout' => [
        'enabled' => (bool) env('UI_FLUSH_LAYOUT_ENABLED', true),
    ],

    // Infor LN-style outer shell chrome: Right Side Utility Rail (Slide-Over Context
    // & Utility Apps) and Bottom Operational Status Bar. Off keeps the legacy topbar
    // layout byte-identical; run config:cache after changing it.
    'shell_chrome' => [
        'enabled' => (bool) env('UI_SHELL_CHROME_ENABLED', true),
    ],

    'environment_tag' => [
        'enabled' => (bool) env('UI_ENVIRONMENT_TAG_ENABLED', false),
        'label' => env('UI_ENVIRONMENT_TAG_LABEL'),
    ],

    'navigation' => [
        'slow_loader_threshold_ms' => (int) env('UI_SLOW_LOADER_THRESHOLD_MS', 2300),
        'page_fade_ms' => (int) env('UI_PAGE_FADE_MS', 500),
        // Load a page in a hidden panel while the pointer rests on its menu link or record arrow; the click only reveals it.
        'menu_preload' => [
            'enabled' => (bool) env('UI_MENU_PRELOAD', false),
            'dwell_ms' => (int) env('UI_MENU_PRELOAD_DWELL_MS', 65),
            'ttl_ms' => (int) env('UI_MENU_PRELOAD_TTL_MS', 10000),
        ],
    ],
];
