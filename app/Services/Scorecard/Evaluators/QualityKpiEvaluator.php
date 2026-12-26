<?php

namespace App\Services\Scorecard\Evaluators;

use App\Data\Scorecard\KpiScoreResult;
use App\Models\PurchaseOrder;
use App\Services\Scorecard\ScorecardMath;
use App\Services\Scorecard\ScorecardSupplierDataset;
use App\Support\BusinessTime;

/**
 * KPI 1 — Quality (Weight: 20%).
 * Unit: Per PO (cumulative across all inspected shipments on PO, including replacements).
 * NG Ratio = (Total actual NG pcs on PO / Total ordered pcs on PO) * 100%.
 */
class QualityKpiEvaluator
{
    public const KEY = 'quality';

    public const WEIGHT = 20;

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
                    'ng_qty' => null,
                    'ng_ratio_display' => null,
                    'score' => null,
                    'excluded' => true,
                    'exclusion_reason' => 'zero_ordered_qty',
                ];

                continue;
            }

            $allQcItems = $po->qcInspections->flatMap(static fn ($inspection) => $inspection->items);
            if ($allQcItems->isEmpty() || $allQcItems->contains(static fn ($item): bool => $item->ng_qty === null || $item->good_qty === null)) {
                $excludedCount++;
                $breakdown[] = [
                    'po_id' => $po->id,
                    'po_hash' => $po->hash,
                    'po_number' => $po->po_number,
                    'qc_date' => $qcDate,
                    'ordered_qty' => $orderedQty,
                    'ng_qty' => null,
                    'ng_ratio_display' => null,
                    'score' => null,
                    'excluded' => true,
                    'exclusion_reason' => 'legacy_null_qc',
                ];

                continue;
            }

            $totalNgQty = (int) $allQcItems->sum('ng_qty');
            $ngRatioExact = ScorecardMath::div(
                ScorecardMath::mul((string) $totalNgQty, '100'),
                (string) $orderedQty,
            );
            $score = ScorecardMath::qualityScore($ngRatioExact);
            $poScores[] = (string) $score;

            $breakdown[] = [
                'po_id' => $po->id,
                'po_hash' => $po->hash,
                'po_number' => $po->po_number,
                'qc_date' => $qcDate,
                'ordered_qty' => $orderedQty,
                'ng_qty' => $totalNgQty,
                'ng_ratio_exact' => $ngRatioExact,
                'ng_ratio_display' => ScorecardMath::roundDisplay($ngRatioExact),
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
