<?php

return [
    /*
    | Entertainment types for the daftar nominatif form. Keys are stored per event;
    | labels live in lang/{en,id}/ga.php under entertainment.types. Removing a key
    | keeps stored claims readable (the raw key is shown). Legacy 'meal' remains
    | valid for historical rows and drafts.
    */
    'entertainment_types' => [
        'breakfast',
        'lunch',
        'dinner',
        'refreshment',
        'meal',
        'entertainment',
        'sport_recreation',
        'souvenir',
        'other',
    ],

    // Options displayed in new entertainment forms (legacy 'meal' is shown only when already selected).
    'entertainment_form_types' => [
        'breakfast',
        'lunch',
        'dinner',
        'refreshment',
        'entertainment',
        'sport_recreation',
        'souvenir',
        'other',
    ],

    // The type that requires a free-text note.
    'entertainment_other_type' => 'other',

    'max_entertainment_items' => 25,

    'max_relations' => 20,

    'evidence_max_files' => 5,

    'settlement_receipt_max_files' => 10,

    'refund_proof_max_files' => 2,

    'draft_payload_max_bytes' => 65536,

    /*
    | Calendar days after disbursement before an open Advance Payment is flagged as late
    | on the monitoring page and its one-time reminder is sent. Display only: nothing is
    | blocked. Placeholder default until Finance confirms its policy.
    */
    'advance_settlement_alert_days' => (int) env('GA_ADVANCE_SETTLEMENT_ALERT_DAYS', 14),

    /*
    | GA approval stage (4 Dec 2026): Entertainment Sales, Business Travel, UPD Employee and
    | UPD Sales claims, plus Entertainment advance settlements, wait in PENDING_GA until a GA
    | user approves them. Rollback switch for new submissions only: rows already PENDING_GA
    | can still be approved or rejected while it is off.
    */
    'ga_approval' => [
        'enabled' => (bool) env('GA_APPROVAL_ENABLED', true),
    ],
];
