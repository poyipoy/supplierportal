<?php

namespace App\Support\Procurement;

/**
 * Single reader of the effective Import-procurement feature flags.
 *
 * Callers must not read config('procurement.*') flags directly: the surplus
 * permission is only effective while the ordered-quantity write path is on,
 * so an inconsistent environment fails closed instead of crashing.
 */
final class ProcurementFeatures
{
    public static function poGenerationEnabled(): bool
    {
        return (bool) config('procurement.po_generation_enabled', true);
    }

    public static function orderedQuantityWriteEnabled(): bool
    {
        return (bool) config('procurement.ordered_quantity_write_enabled', false);
    }

    public static function surplusOffersAllowed(): bool
    {
        return (bool) config('procurement.allow_offer_surplus', false)
            && self::orderedQuantityWriteEnabled();
    }

    /**
     * Mission 05 switch: shipment-level MTC (optional) and the
     * retirement of new quotation MTC uploads, enabled or disabled together.
     */
    public static function shipmentMtcEnabled(): bool
    {
        return (bool) config('procurement.shipment_mtc_enabled', true);
    }

    /**
     * Ready to Ship gate: a supplier may only draft or submit shipment lines
     * whose awarded item is at the Ready to Ship progress stage. Off restores
     * the previous behaviour (progress never blocks shipments).
     */
    public static function requireReadyToShipForShipment(): bool
    {
        return (bool) config('procurement.require_ready_to_ship_for_shipment', true);
    }

    /** A requisition cannot be submitted without a quotation deadline. */
    public static function requireQuotationDeadline(): bool
    {
        return (bool) config('procurement.require_quotation_deadline', true);
    }

    /** Purchasing may seal the offers of a requisition until its deadline. */
    public static function sealedBiddingEnabled(): bool
    {
        return (bool) config('procurement.sealed_bidding_enabled', false);
    }

    public static function requirePoAcknowledgementBeforeShipment(): bool
    {
        return (bool) config('procurement.require_po_acknowledgement_before_shipment', false);
    }

    public static function requireSalesContractBeforeShipment(): bool
    {
        return (bool) config('procurement.require_sales_contract_before_shipment', true);
    }

    public static function requireCommercialInvoiceForShipment(): bool
    {
        return (bool) config('procurement.require_commercial_invoice_for_shipment', true);
    }

    public static function requirePreshipmentForShipment(): bool
    {
        return (bool) config('procurement.require_preshipment_for_shipment', true);
    }

    public static function poDocumentStatusReadOnly(): bool
    {
        return (bool) config('procurement.po_document_status_read_only', true);
    }

    public static function legacyReferencePriceWritesEnabled(): bool
    {
        return (bool) config('procurement.legacy_reference_price_writes_enabled', false);
    }

    /**
     * Surplus requested without the write path that can order it.
     */
    public static function hasInconsistentFlags(): bool
    {
        return (bool) config('procurement.allow_offer_surplus', false)
            && ! self::orderedQuantityWriteEnabled();
    }
}
