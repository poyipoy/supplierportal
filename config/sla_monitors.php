<?php

return [
    'enabled' => (bool) env('SLA_WATCHDOG_ENABLED', true),

    // reminder_hours and escalation_hours: with business_calendar.sla_enabled on, only working days
    // are counted, 24 hours each (48 = 2 working days); off, they are calendar hours.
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
        // Requisitions with a quotation deadline (they leave pr_bidding_stale): reminders to
        // invited suppliers who have not answered, 48 and 24 hours before the deadline
        // (2 and 1 working days), then one notice to the creator once it passed.
        'pr_quotation_deadline' => [
            'enabled' => (bool) env('SLA_PR_DEADLINE_ENABLED', true),
            'reminder_hours' => 48,
            'final_reminder_hours' => 24,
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
        // Hours (counted as above) since negotiation_threads.turn_started_at. The reminder goes to the turn holder,
        // the escalation to the buyer owner, once per stage per turn. ConversationPresenter::slaMeta
        // reads reminder_hours from here instead of a hardcoded 24.
        'negotiation_turn_overdue' => [
            'enabled' => (bool) env('SLA_NEGOTIATION_TURN_ENABLED', true),
            'reminder_hours' => (int) env('SLA_NEGOTIATION_TURN_REMINDER_HOURS', 24),
            'escalation_hours' => (int) env('SLA_NEGOTIATION_TURN_ESCALATION_HOURS', 48),
        ],
    ],
];
