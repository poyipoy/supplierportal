<?php

namespace Tests\Support;

use App\Models\ExchangeRate;
use App\Models\Period;
use App\Models\PrItem;
use App\Models\PrItemAward;
use App\Models\PurchaseOrder;
use App\Models\PurchaseRequisition;
use App\Models\QcInspection;
use App\Models\QcItem;
use App\Models\Quotation;
use App\Models\QuotationItem;
use App\Models\Shipment;
use App\Models\ShipmentItem;
use App\Models\User;
use Illuminate\Support\Collection;
use Tests\TestCase;

/**
 * Direct rows for QC screens: a PO whose shipment has arrived, with one shipment line per material.
 * The award, shipment and QC services have their own workflow suites; these fixtures only set up
 * what the QC pages read.
 *
 * @mixin TestCase
 */
trait QcInspectionFixtures
{
    protected User $qc;

    protected User $purchasing;

    protected User $supplier;

    private ?Period $qcPeriod = null;

    private ?ExchangeRate $qcRate = null;

    private int $qcSequence = 0;

    protected function setUpQcUsers(): void
    {
        $this->qc = User::factory()->create(['role' => 'qc', 'name' => 'QC Inspector One']);
        $this->purchasing = User::factory()->create(['role' => 'purchasing']);
        $this->supplier = User::factory()->create(['role' => 'supplier', 'name' => 'Nippon Steel Trading']);
    }

    /** @return list<array<string, mixed>> */
    protected function qcMaterials(int $count): array
    {
        return array_map(fn (int $index): array => $index % 2 === 0
            ? ['material_name' => 'SKD11-'.($index + 1), 'shape' => 'Round', 'd_outer' => 50 + $index, 'length' => 300, 'weight_needed' => 12.5, 'quantity' => 4]
            : ['material_name' => 'S45C-'.($index + 1), 'shape' => 'Flat', 'thickness' => 10 + $index, 'width' => 100, 'length' => 200, 'weight_needed' => 8, 'quantity' => 2],
            range(0, $count - 1));
    }

    /**
     * @param  list<array<string, mixed>>  $materials  PrItem attributes; `offer` overrides the quotation line,
     *                                                 `shipped` false quotes the line without awarding or shipping it
     * @param  array<string, mixed>  $attributes
     * @return array{0: PurchaseOrder, 1: Shipment, 2: Collection<int, PrItem>}
     */
    protected function arrivedPurchaseOrder(string $poNumber, array $materials, array $attributes = []): array
    {
        [$po, $lines] = $this->quotedPurchaseOrder($poNumber, $materials, $attributes);
        $shipment = Shipment::create([
            'shipment_number' => sprintf('SHP/10/2026/%03d', $this->qcSequence),
            'supplier_id' => $this->supplier->id,
            'status' => Shipment::STATUS_ARRIVED,
            'shipment_date' => '2026-10-01',
            'estimated_arrival_date' => '2026-10-10',
            'actual_arrival_date' => $po->actual_arrival?->toDateString() ?? '2026-10-12',
            'created_by' => $this->supplier->id,
        ]);

        $shipped = collect();
        foreach ($lines as [$prItem, $quotationItem, $isShipped]) {
            if (! $isShipped) {
                continue;
            }
            $award = PrItemAward::create([
                'pr_id' => $prItem->pr_id,
                'pr_item_id' => $prItem->id,
                'quotation_id' => $quotationItem->quotation_id,
                'quotation_item_id' => $quotationItem->id,
                'supplier_id' => $this->supplier->id,
                'purchase_order_id' => $po->id,
                'awarded_by' => $this->purchasing->id,
                'awarded_at' => now(),
            ]);
            ShipmentItem::create([
                'shipment_id' => $shipment->id,
                'purchase_order_id' => $po->id,
                'quotation_item_id' => $quotationItem->id,
                'pr_item_award_id' => $award->id,
                'shipped_qty' => (int) $prItem->quantity,
                'actual_weight_kg' => (float) $prItem->weight_needed * (int) $prItem->quantity,
            ]);
            $shipped->push($prItem);
        }

        return [$po->fresh(), $shipment->fresh(), $shipped];
    }

    /**
     * @param  list<array<string, mixed>>  $materials
     * @param  array<string, mixed>  $attributes
     * @return array{0: PurchaseOrder, 1: list<array{0: PrItem, 1: QuotationItem, 2: bool}>}
     */
    protected function quotedPurchaseOrder(string $poNumber, array $materials, array $attributes = []): array
    {
        $this->qcSequence++;
        $this->qcPeriod ??= Period::create(['name' => 'October 2026', 'year' => 2026, 'month' => 10, 'status' => 'open', 'created_by' => $this->purchasing->id]);
        $this->qcRate ??= ExchangeRate::create(['currency' => 'USD', 'rate_to_idr' => 16000, 'valid_from' => '2026-09-01', 'created_by' => $this->purchasing->id]);

        $pr = PurchaseRequisition::create([
            'period_id' => $this->qcPeriod->id,
            'pr_number' => sprintf('REQ/10/2026/%03d', $this->qcSequence),
            'status' => 'completed',
            'created_by' => $this->purchasing->id,
        ]);
        $quotation = Quotation::create([
            'pr_id' => $pr->id,
            'supplier_id' => $this->supplier->id,
            'exchange_rate_id' => $this->qcRate->id,
            'currency' => 'USD',
            'status' => 'accepted',
            'submitted_at' => '2026-10-01 02:00:00',
        ]);

        $lines = [];
        foreach ($materials as $material) {
            $offer = $material['offer'] ?? [];
            $isShipped = $material['shipped'] ?? true;
            unset($material['offer'], $material['shipped']);
            $prItem = PrItem::create(['pr_id' => $pr->id, 'quantity' => 1, 'weight_needed' => 10, ...$material]);
            $quotationItem = QuotationItem::create([
                'quotation_id' => $quotation->id,
                'pr_item_id' => $prItem->id,
                'price_per_kg' => 5,
                'amount' => 50,
                'is_available' => true,
                'available_qty' => (int) $prItem->quantity,
            ]);
            if ($offer !== []) {
                $quotationItem->forceFill($offer)->saveQuietly();
            }
            $lines[] = [$prItem, $quotationItem->fresh(), $isShipped];
        }

        $po = PurchaseOrder::create([
            'supplier_id' => $this->supplier->id,
            'currency' => 'USD',
            'exchange_rate_id' => $this->qcRate->id,
            'po_number' => $poNumber,
            'status' => 'waiting_qc',
            'actual_arrival' => '2026-10-12',
            'created_by' => $this->purchasing->id,
            ...$attributes,
        ]);
        $po->quotations()->attach($quotation->id);

        return [$po, $lines];
    }

    /**
     * A saved inspection of every shipped line of the shipment.
     *
     * @param  array<int, array<string, mixed>>  $results  QcItem attributes by line index; the rest are OK
     * @param  array<string, mixed>  $attributes
     */
    protected function inspectionFor(PurchaseOrder $po, ?Shipment $shipment, Collection $prItems, array $results = [], array $attributes = []): QcInspection
    {
        $statuses = array_column($results, 'status');
        $inspection = QcInspection::create([
            'po_id' => $po->id,
            'shipment_id' => $shipment?->id,
            'inspected_by' => $this->qc->id,
            'status' => in_array('ng', $statuses, true) ? 'ng' : 'ok',
            'inspected_at' => '2026-10-13 02:15:00',
            ...$attributes,
        ]);

        foreach ($prItems->values() as $index => $prItem) {
            $shipmentItem = $shipment === null ? null : ShipmentItem::query()->where('shipment_id', $shipment->id)
                ->whereHas('quotationItem', fn ($query) => $query->where('pr_item_id', $prItem->id))->first();
            $measured = [];
            foreach (PrItem::relevantDimensionFields(PrItem::canonicalShape($prItem->shape)) as $dimension) {
                $measured['actual_'.$dimension] = $prItem->{$dimension};
            }
            QcItem::create([
                'inspection_id' => $inspection->id,
                'pr_item_id' => $prItem->id,
                'shipment_item_id' => $shipmentItem?->id,
                'actual_weight' => $prItem->weight_needed,
                'status' => 'ok',
                ...$measured,
                ...($results[$index] ?? []),
            ]);
        }

        return $inspection->fresh();
    }

    /**
     * What the entry form posts for this shipment: every material measured as ordered, and OK.
     *
     * @param  iterable<PrItem>  $prItems
     * @return array<string, mixed>
     */
    protected function inspectionPayload(Shipment $shipment, iterable $prItems): array
    {
        $items = [];
        foreach ($prItems as $prItem) {
            $items[] = [
                'pr_item_id' => $prItem->id,
                'status' => 'ok',
                ...array_filter([
                    'actual_thickness' => $prItem->thickness,
                    'actual_d_outer' => $prItem->d_outer,
                    'actual_width' => $prItem->width,
                    'actual_length' => $prItem->length,
                ], fn ($value): bool => $value !== null),
            ];
        }

        return ['shipment_id' => $shipment->getRouteKey(), 'items' => $items];
    }

    /** @return array<string, mixed> */
    protected function gridConfig(string $html, string $gridId): array
    {
        $start = strpos($html, 'id="'.$gridId.'"');
        $this->assertNotFalse($start, "grid #$gridId rendered");
        $this->assertSame(1, preg_match('/<script type="application\/json" data-adasi-grid-config>(.*?)<\/script>/s', $html, $match, 0, $start));

        return json_decode($match[1], true, flags: JSON_THROW_ON_ERROR);
    }
}
