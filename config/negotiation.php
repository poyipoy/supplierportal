<?php

return [
    'workspace_enabled' => (bool) env('NEGOTIATION_WORKSPACE_ENABLED', false),

    'counter_offer_enabled' => (bool) env('NEGOTIATION_COUNTER_OFFER_ENABLED', false),

    'realtime_signal_enabled' => (bool) env('NEGOTIATION_REALTIME_SIGNAL_ENABLED', true),

    'default_response_days' => max(1, (int) env('NEGOTIATION_DEFAULT_RESPONSE_DAYS', 3)),

    'queue' => (string) env('NEGOTIATION_QUEUE', 'default'),

    'audit' => [
        'key' => (string) env('NEGOTIATION_AUDIT_KEY', ''),
        'key_id' => (string) env('NEGOTIATION_AUDIT_KEY_ID', ''),
        // Rotated verification keys (JSON {"old-id":"old-secret"} or "id:secret,id2:secret2").
        'previous_keys' => env('NEGOTIATION_AUDIT_PREVIOUS_KEYS', ''),
    ],
];

