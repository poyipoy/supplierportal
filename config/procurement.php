<?php

/*
|--------------------------------------------------------------------------
| Import Procurement
|--------------------------------------------------------------------------
|
| Read the feature flags through App\Support\Procurement\ProcurementFeatures,
| never directly: the effective surplus permission couples two flags so an
| inconsistent environment fails closed.
|
| Toggling a flag is an operational action (env change + config:clear or
| config:cache); it never requires a code deploy.
|
*/

return [
    'logistics' => [
        // Must match the CHECK constraints on purchase_requisitions and
        // purchase_orders (migrations 2026_10_14_000002 / 000003).
        'ports_of_discharge' => ['TANJUNG_PRIOK', 'TANJUNG_PERAK'],
        'incoterms' => ['CFR', 'CIF', 'FOB'],
    ],

    // Kill switch enforced at PurchaseOrderGenerationService::generateFromAwards().
    'po_generation_enabled' => (bool) env('PROCUREMENT_PO_GENERATION_ENABLED', true),

    // Ordered-quantity write path (Mission 04-W). Off until that release.
    'ordered_quantity_write_enabled' => (bool) env('PROCUREMENT_ORDERED_QUANTITY_WRITE_ENABLED', false),

    // Supplier offers above the PR quantity. Only effective together with
    // ordered_quantity_write_enabled.
    'allow_offer_surplus' => (bool) env('PROCUREMENT_ALLOW_OFFER_SURPLUS', false),

    // Mission 05 atomic MTC switch (Q6B): MTC per shipment (optional) and the
    // retirement of new quotation MTC uploads. false = pre-R3 behaviour.
    'shipment_mtc_enabled' => (bool) env('PROCUREMENT_SHIPMENT_MTC_ENABLED', true),

    // Ready to Ship gate (3 Nov 2026): shipment drafts and submits only accept
    // awarded items whose latest supplier progress is ready_to_ship. false =
    // previous behaviour (progress never blocks a shipment). Rollback switch.
    'require_ready_to_ship_for_shipment' => (bool) env('PROCUREMENT_REQUIRE_READY_TO_SHIP', true),

    // Historical quotation comparison (Gate 1 D-3, info flag only): a snapshot
    // rate older than this many days before its quotation date is marked stale.
    'historical_comparison' => [
        'stale_rate_days' => (int) env('PROCUREMENT_HISTORY_STALE_RATE_DAYS', 31),
    ],

    // K5 (23 Dec 2026): a requisition needs a quotation deadline to be
    // submitted. Off only drops the obligation; a deadline that exists is
    // still enforced.
    'require_quotation_deadline' => (bool) env('PROCUREMENT_REQUIRE_QUOTATION_DEADLINE', true),

    // HRG-02: allow Purchasing to seal offers until the deadline. Off only
    // stops new sealed requisitions; sealed ones stay sealed and can be opened.
    'sealed_bidding_enabled' => (bool) env('PROCUREMENT_SEALED_BIDDING_ENABLED', false),

    'require_po_acknowledgement_before_shipment' => (bool) env('PROCUREMENT_REQUIRE_PO_ACK', false),

    // D4/E1: POs that carry the sales contract handshake (generated after the
    // 19 Nov 2026 release) need a Purchasing-signed sales contract and a
    // supplier acknowledgement before any shipment line can reference them.
    // Legacy POs (sales_contract_status NULL) are never affected.
    'require_sales_contract_before_shipment' => (bool) env('PROCUREMENT_REQUIRE_SALES_CONTRACT', true),

    // E5: Commercial Invoice required before submitting shipment delivery.
    'require_commercial_invoice_for_shipment' => (bool) env('PROCUREMENT_SHIPMENT_INVOICE_REQUIRED', true),

    // PSI: complete Pre-Shipment Inspection snapshot required before submitting shipment delivery.
    'require_preshipment_for_shipment' => (bool) env('PROCUREMENT_REQUIRE_PSI', true),

    // D3: Document status updates happen only in Shipment menu; PO menu is read-only.
    'po_document_status_read_only' => (bool) env('PROCUREMENT_PO_DOCUMENTS_READ_ONLY', true),

    // Legacy Archive reference prices are read-only archive after cutover to Historical Rules.
    'legacy_reference_price_writes_enabled' => (bool) env('PROCUREMENT_LEGACY_REFERENCE_PRICE_WRITES_ENABLED', false),
];
