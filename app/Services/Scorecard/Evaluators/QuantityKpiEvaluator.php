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

            $inspectedShipmentIdSet = [];
            foreach ($po->qcInspections as $inspection) {
                if ($inspection->shipment_id) {
                    $inspectedShipmentIdSet[(int) $inspection->shipment_id] = true;
                }
            }

            $hasInTransit = false;
            $hasUninspectedArrived = false;
            $isReplacementByShipment = [];
            foreach ($po->shipmentItems as $si) {
                $s = $si->shipment;
                if (! $s instanceof Shipment) {
                    continue;
                }
                $sid = (int) $s->id;
                $isReplacement = (bool) $s->is_replacement;
                $isReplacementByShipment[$sid] = $isReplacement;

                if (! $isReplacement) {
                    if ($s->status === Shipment::STATUS_SUBMITTED) {
                        $hasInTransit = true;
                    } elseif ($s->status === Shipment::STATUS_ARRIVED && ! isset($inspectedShipmentIdSet[$sid])) {
                        $hasUninspectedArrived = true;
                    }
                }
            }

            $goodQty = 0;
            $ngQty = 0;
            $hasAnyNonReplacementItem = false;
            $hasNullQc = false;
            foreach ($po->qcInspections as $inspection) {
                if ($inspection->shipment_id !== null && ($isReplacementByShipment[(int) $inspection->shipment_id] ?? false)) {
                    continue;
                }
                foreach ($inspection->items as $item) {
                    $hasAnyNonReplacementItem = true;
                    if ($item->good_qty === null || $item->ng_qty === null) {
                        $hasNullQc = true;
                        break 2;
                    }
                    $goodQty += (int) $item->good_qty;
                    $ngQty += (int) $item->ng_qty;
                }
            }

            if (! $hasAnyNonReplacementItem || $hasNullQc) {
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
