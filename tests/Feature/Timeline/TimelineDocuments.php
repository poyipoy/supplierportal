<?php

namespace Tests\Feature\Timeline;

use App\Models\MaterialClaim;
use App\Models\PurchaseOrder;
use App\Models\QcInspection;
use App\Models\Shipment;

/**
 * Bare rows for timeline tests. The workflows that create these documents have their own suites.
 * Needs ProcurementFixtures on the same test.
 */
trait TimelineDocuments
{
    private int $documentSequence = 0;

    /** @param  array<string, mixed>  $attributes */
    protected function purchaseOrder(array $attributes = []): PurchaseOrder
    {
        $quotation = $this->createQuotation($this->createRequisition(), status: 'accepted');
        $po = PurchaseOrder::create([
            'po_number' => 'PO/TL/'.++$this->documentSequence,
            'supplier_id' => $quotation->supplier_id,
            'currency' => 'USD',
            'exchange_rate_id' => $this->usdRate->id,
            'status' => 'active',
            'created_by' => $this->purchasing->id,
            ...$attributes,
        ]);
        $po->quotations()->attach($quotation->id);

        return $po->fresh(['quotations.items.prItem']);
    }

    /** @param  array<string, mixed>  $attributes */
    protected function shipment(array $attributes = []): Shipment
    {
        return Shipment::create([
            'shipment_number' => 'SHP/TL/'.++$this->documentSequence,
            'supplier_id' => $this->supplier->id,
            'status' => Shipment::STATUS_DRAFT,
            'created_by' => $this->supplier->id,
            ...$attributes,
        ]);
    }

    /** @param  array<string, mixed>  $attributes */
    protected function inspection(PurchaseOrder $po, array $attributes = []): QcInspection
    {
        return QcInspection::create([
            'po_id' => $po->id,
            'inspected_by' => $this->purchasing->id,
            'status' => 'ok',
            'inspected_at' => now(),
            ...$attributes,
        ]);
    }

    /** @param  array<string, mixed>  $attributes */
    protected function claim(QcInspection $inspection, array $attributes = []): MaterialClaim
    {
        return MaterialClaim::create([
            'inspection_id' => $inspection->id,
            'po_id' => $inspection->po_id,
            'submitted_by' => $this->purchasing->id,
            'supplier_id' => $inspection->purchaseOrder->supplier_id,
            'status' => 'pending',
            'description' => 'Damaged coil',
            'deadline' => now()->addWeek()->toDateString(),
            ...$attributes,
        ]);
    }
}
