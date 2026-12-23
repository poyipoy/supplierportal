<?php

return [
    'evidence' => 'Negotiation evidence',
    'open_workspace' => 'Open negotiation',
    'discard_drawer_draft' => 'Discard the unsent draft in this conversation?',
    'include_internal' => 'Include internal notes',
    'baseline' => 'Initial snapshot when negotiations were enabled',
    'offer_submitted' => 'Supplier submitted offer v:version.',
    'participant_joined' => ':name joined the conversation.',
    'buyer_reviewing' => 'Under buyer review',
    'file_format_checked' => 'File format inspected',
    'system' => 'System',
    'internal_note' => 'Internal note',
    'errors' => [
        'no_active_buyer' => 'No active purchasing owner is available for this quotation.',
        'offer_version_conflict' => 'Reload the page and review the latest offer before continuing.',
        'invalid_transition' => 'This action is unavailable for the current negotiation status.',
        'idempotency_key_required' => 'A valid UUID v4 Idempotency-Key header is required.',
        'idempotency_key_reused' => 'This Idempotency-Key was already used with a different request payload.',
        'invalid_client_message_id' => 'The client message identifier must be a valid UUID.',
    ],
];
