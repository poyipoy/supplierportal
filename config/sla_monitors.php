<?php

return [
    'enabled' => (bool) env('SLA_WATCHDOG_ENABLED', true),

    'rules' => [
        'import_po_unacknowledged' => [
            'enabled' => true,
            'reminder_hours' => (int) env('SLA_IMPORT_PO_ACK_REMINDER_HOURS', 48),
            'escalation_hours' => (int) env('SLA_IMPORT_PO_ACK_ESCALATION_HOURS', 96),
        ],
        'pr_bidding_stale' => [
            'enabled' => true,
            'reminder_hours' => (int) env('SLA_PR_BIDDING_REMINDER_HOURS', 72),
            'escalation_hours' => (int) env('SLA_PR_BIDDING_ESCALATION_HOURS', 120),
        ],
        'qc_waiting_inspection' => [
            'enabled' => true,
            'reminder_hours' => (int) env('SLA_QC_WAITING_REMINDER_HOURS', 48),
            'escalation_hours' => (int) env('SLA_QC_WAITING_ESCALATION_HOURS', 96),
        ],
        'local_invoice_verification_pending' => [
            'enabled' => true,
            'reminder_hours' => (int) env('SLA_LOCAL_INVOICE_VERIFY_REMINDER_HOURS', 72),
            'escalation_hours' => (int) env('SLA_LOCAL_INVOICE_VERIFY_ESCALATION_HOURS', 120),
        ],
        // One reminder per open Advance Payment past ga_claims.advance_settlement_alert_days; no escalation.
        'ga_advance_settlement_overdue' => [
            'enabled' => (bool) env('SLA_GA_ADVANCE_SETTLEMENT_REMINDER_ENABLED', true),
        ],
        // Hours since negotiation_threads.turn_started_at. The reminder goes to the turn holder,
        // the escalation to the buyer owner, once per stage per turn. ConversationPresenter::slaMeta
        // reads reminder_hours from here instead of a hardcoded 24.
        'negotiation_turn_overdue' => [
            'enabled' => (bool) env('SLA_NEGOTIATION_TURN_ENABLED', true),
            'reminder_hours' => (int) env('SLA_NEGOTIATION_TURN_REMINDER_HOURS', 24),
            'escalation_hours' => (int) env('SLA_NEGOTIATION_TURN_ESCALATION_HOURS', 48),
        ],
    ],
];
