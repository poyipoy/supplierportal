<?php

return [
    /*
    | Entertainment types for the daftar nominatif form. Keys are stored per claim;
    | labels live in lang/{en,id}/ga.php under entertainment.types. Removing a key
    | keeps stored claims readable (the raw key is shown).
    */
    'entertainment_types' => ['meal', 'entertainment', 'sport_recreation', 'souvenir', 'other'],

    // The type that requires a free-text note.
    'entertainment_other_type' => 'other',

    'max_relations' => 20,

    'evidence_max_files' => 5,

    'settlement_receipt_max_files' => 10,

    'refund_proof_max_files' => 2,

    'draft_payload_max_bytes' => 65536,
];
