<?php

namespace App\Services\Scorecard\Evaluators;

use App\Data\Scorecard\KpiScoreResult;
use App\Models\PurchaseOrder;
use App\Models\Shipment;
use App\Services\Scorecard\ScorecardMath;
use App\Services\Scorecard\ScorecardSupplierDataset;
use App\Support\BusinessTime;

/**
 * KPI 2 — Quantity (Weight: 15%).
 * Unit: Per PO after all scheduled shipments are QC-inspected or PO is completed/closed (incl. short-close).
 * Anti-double-penalty: physical arrived pcs = Good + NG across non-replacement shipments only.
 */
class QuantityKpiEvaluator
{
    public const KEY = 'quantity';

    public const WEIGHT = 15;

    public function evaluate(ScorecardSupplierDataset $dataset): KpiScoreResult
    {
        $poScores = [];
        $excludedCount = 0;
        $breakdown = [];

        foreach ($dataset->qcWindowPos as $po) {
            /** @var PurchaseOrder $po */
            $orderedQty = (int) $dataset->orderedLines($po)->sum('qty');
            $qcDate = isset($dataset->poMaxInspectedAt[$po->id])
                ? BusinessTime::toBusiness($dataset->poMaxInspectedAt[$po->id])->toDateString()
                : null;

            if ($orderedQty <= 0) {
                $excludedCount++;
                $breakdown[] = [
                    'po_id' => $po->id,
                    'po_hash' => $po->hash,
                    'po_number' => $po->po_number,
                    'qc_date' => $qcDate,
                    'ordered_qty' => 0,
                    'arrived_qty' => null,
                    'qty_ratio_display' => null,
                    'score' => null,
                    'is_short_closed' => $po->isShortClosed(),
                    'excluded' => true,
                    'exclusion_reason' => 'zero_ordered_qty',
                ];

                continue;
            }

            $inspectedShipmentIds = $po->qcInspections
                ->pluck('shipment_id')
                ->filter()
                ->map(static fn ($id): int => (int) $id)
                ->unique()
                ->all();

            $activeShipments = $po->shipmentItems
                ->map(static fn ($item) => $item->shipment)
                ->filter(static fn ($s): bool => $s instanceof Shipment && ! $s->is_replacement && in_array((string) $s->status, [Shipment::STATUS_SUBMITTED, Shipment::STATUS_ARRIVED], true))
                ->unique('id')
                ->values();

            $hasInTransit = $activeShipments->contains(static fn (Shipment $s): bool => $s->status === Shipment::STATUS_SUBMITTED);
            $hasUninspectedArrived = $activeShipments->contains(
                static fn (Shipment $s): bool => $s->status === Shipment::STATUS_ARRIVED && ! in_array((int) $s->id, $inspectedShipmentIds, true)
            );

            $isReplacementByShipment = [];
            foreach ($po->shipmentItems as $si) {
                if ($si->shipment instanceof Shipment) {
                    $isReplacementByShipment[(int) $si->shipment->id] = (bool) $si->shipment->is_replacement;
                }
            }

            $nonReplacementInspections = $po->qcInspections->filter(static function ($inspection) use ($isReplacementByShipment): bool {
                if ($inspection->shipment_id === null) {
                    return true;
                }

                return ! ($isReplacementByShipment[(int) $inspection->shipment_id] ?? false);
            });

            $nonReplacementItems = $nonReplacementInspections->flatMap(static fn ($inspection) => $inspection->items);
            if ($nonReplacementItems->isEmpty() || $nonReplacementItems->contains(static fn ($item): bool => $item->good_qty === null || $item->ng_qty === null)) {
                $excludedCount++;
                $breakdown[] = [
                    'po_id' => $po->id,
                    'po_hash' => $po->hash,
                    'po_number' => $po->po_number,
                    'qc_date' => $qcDate,
                    'ordered_qty' => $orderedQty,
                    'arrived_qty' => null,
                    'qty_ratio_display' => null,
                    'score' => null,
                    'is_short_closed' => $po->isShortClosed(),
                    'excluded' => true,
                    'exclusion_reason' => 'legacy_null_qc',
                ];

                continue;
            }

            $goodQty = (int) $nonReplacementItems->sum('good_qty');
            $ngQty = (int) $nonReplacementItems->sum('ng_qty');
            $physicalArrivedQty = $goodQty + $ngQty;

            $isFinalizedStatus = in_array((string) $po->status, ['completed', 'closed'], true);
            $isEligible = $isFinalizedStatus
                || (! $hasInTransit && ! $hasUninspectedArrived && $physicalArrivedQty >= $orderedQty);

            if (! $isEligible) {
                $excludedCount++;
                $breakdown[] = [
                    'po_id' => $po->id,
                    'po_hash' => $po->hash,
                    'po_number' => $po->po_number,
                    'qc_date' => $qcDate,
                    'ordered_qty' => $orderedQty,
                    'arrived_qty' => $physicalArrivedQty,
                    'good_qty' => $goodQty,
                    'ng_qty' => $ngQty,
                    'qty_ratio_display' => null,
                    'score' => null,
                    'is_short_closed' => $po->isShortClosed(),
                    'excluded' => true,
                    'exclusion_reason' => 'pending_shipments',
                ];

                continue;
            }

            $qtyRatioExact = ScorecardMath::div(
                ScorecardMath::mul((string) $physicalArrivedQty, '100'),
                (string) $orderedQty,
            );
            $score = ScorecardMath::quantityScore($qtyRatioExact);
            $poScores[] = (string) $score;

            $breakdown[] = [
                'po_id' => $po->id,
                'po_hash' => $po->hash,
                'po_number' => $po->po_number,
                'qc_date' => $qcDate,
                'ordered_qty' => $orderedQty,
                'arrived_qty' => $physicalArrivedQty,
                'good_qty' => $goodQty,
                'ng_qty' => $ngQty,
                'qty_ratio_exact' => $qtyRatioExact,
                'qty_ratio_display' => ScorecardMath::roundDisplay($qtyRatioExact),
                'score' => $score,
                'is_short_closed' => $po->isShortClosed(),
                'excluded' => false,
                'exclusion_reason' => null,
            ];
        }

        $avg = ScorecardMath::avg($poScores);
        if ($avg === null) {
            return KpiScoreResult::unavailable(self::KEY, self::WEIGHT, $excludedCount, $breakdown);
        }

        return KpiScoreResult::available(self::KEY, self::WEIGHT, $avg, count($poScores), $excludedCount, $breakdown);
    }
}
