<?php

namespace App\Services\Scorecard\Evaluators;

use App\Data\Scorecard\KpiScoreResult;
use App\Models\PurchaseOrder;
use App\Models\Shipment;
use App\Services\Scorecard\ScorecardMath;
use App\Services\Scorecard\ScorecardSupplierDataset;
use App\Support\BusinessTime;

/**
 * KPI 4 — Pengiriman (Weight: 20%).
 * Unit: Per PO (average calendar days WIB across inspected non-replacement shipments on PO,
 * from shipment.submitted_at to MIN(qc_inspections.inspected_at) per shipment).
 */
class DeliveryKpiEvaluator
{
    public const KEY = 'delivery';

    public const WEIGHT = 20;

    public function evaluate(ScorecardSupplierDataset $dataset): KpiScoreResult
    {
        $poScores = [];
        $excludedCount = 0;
        $breakdown = [];

        foreach ($dataset->qcWindowPos as $po) {
            /** @var PurchaseOrder $po */
            $qcDate = isset($dataset->poMaxInspectedAt[$po->id])
                ? BusinessTime::toBusiness($dataset->poMaxInspectedAt[$po->id])->toDateString()
                : null;

            // Map earliest QC inspection timestamp per shipment on this PO.
            $firstQcByShipment = [];
            foreach ($po->qcInspections as $inspection) {
                if ($inspection->shipment_id === null || $inspection->inspected_at === null) {
                    continue;
                }
                $sid = (int) $inspection->shipment_id;
                if (! isset($firstQcByShipment[$sid]) || $inspection->inspected_at->lt($firstQcByShipment[$sid])) {
                    $firstQcByShipment[$sid] = $inspection->inspected_at;
                }
            }

            $nonReplacementById = [];
            foreach ($po->shipmentItems as $item) {
                $s = $item->shipment;
                if (
                    $s instanceof Shipment
                    && ! $s->is_replacement
                    && ($s->status === Shipment::STATUS_SUBMITTED || $s->status === Shipment::STATUS_ARRIVED)
                ) {
                    $nonReplacementById[(int) $s->id] = $s;
                }
            }
            ksort($nonReplacementById, SORT_NUMERIC);

            $shipmentRows = [];
            $shipmentDays = [];
            $invalidReason = null;

            foreach ($nonReplacementById as $shipment) {
                $firstQcAt = $firstQcByShipment[(int) $shipment->id] ?? null;
                if ($firstQcAt === null) {
                    continue;
                }

                if ($shipment->submitted_at === null) {
                    $invalidReason = 'missing_shipment_or_qc_timestamp';
                    break;
                }

                $submittedBiz = BusinessTime::toBusiness($shipment->submitted_at);
                $firstQcBiz = BusinessTime::toBusiness($firstQcAt);
                $days = (int) $submittedBiz->startOfDay()->diffInDays($firstQcBiz->startOfDay(), false);
                if ($days < 0) {
                    $invalidReason = 'invalid_timestamp_order';
                    break;
                }

                $shipmentDays[] = (string) $days;
                $shipmentRows[] = [
                    'shipment_id' => $shipment->id,
                    'shipment_hash' => $shipment->hash,
                    'shipment_number' => $shipment->shipment_number,
                    'submitted_date' => $submittedBiz->toDateString(),
                    'qc_date' => $firstQcBiz->toDateString(),
                    'days' => $days,
                ];
            }

            $avgDaysExact = $invalidReason === null ? ScorecardMath::avg($shipmentDays) : null;
            if ($avgDaysExact === null) {
                $excludedCount++;
                $breakdown[] = [
                    'po_id' => $po->id,
                    'po_hash' => $po->hash,
                    'po_number' => $po->po_number,
                    'qc_date' => $qcDate,
                    'shipments' => $shipmentRows,
                    'avg_days_display' => null,
                    'score' => null,
                    'excluded' => true,
                    'exclusion_reason' => $invalidReason ?? 'missing_shipment_or_qc_timestamp',
                ];

                continue;
            }

            $score = ScorecardMath::deliveryScore($avgDaysExact);
            $poScores[] = (string) $score;

            $breakdown[] = [
                'po_id' => $po->id,
                'po_hash' => $po->hash,
                'po_number' => $po->po_number,
                'qc_date' => $qcDate,
                'shipments' => $shipmentRows,
                'avg_days_exact' => $avgDaysExact,
                'avg_days_display' => ScorecardMath::roundDisplay($avgDaysExact),
                'score' => $score,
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
