<?php

namespace App\Services\Scorecard;

use App\Data\Scorecard\ImportSupplierScorecardData;
use App\Data\Scorecard\KpiScoreResult;
use App\Data\Scorecard\ScorecardPeriod;
use App\Models\User;
use App\Services\Scorecard\Evaluators\AfterSalesKpiEvaluator;
use App\Services\Scorecard\Evaluators\DeliveryKpiEvaluator;
use App\Services\Scorecard\Evaluators\LegalityKpiEvaluator;
use App\Services\Scorecard\Evaluators\PriceKpiEvaluator;
use App\Services\Scorecard\Evaluators\QualityKpiEvaluator;
use App\Services\Scorecard\Evaluators\QuantityKpiEvaluator;
use App\Support\BusinessTime;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;

/**
 * Live Import Supplier Performance Scorecard v2 orchestrator (Revisi Final v2, 24 Dec 2026).
 * Computes all 6 weighted KPIs in full BCMath precision, applies proportional normalization
 * when >= 1 PO has QC in period and 1+ KPI has no samples, and derives Grade from the
 * 2-decimal half-up display Total Score.
 */
class ImportSupplierScorecardService
{
    public function __construct(
        private readonly ScorecardDatasetLoader $loader,
        private readonly QualityKpiEvaluator $quality,
        private readonly QuantityKpiEvaluator $quantity,
        private readonly PriceKpiEvaluator $price,
        private readonly DeliveryKpiEvaluator $delivery,
        private readonly AfterSalesKpiEvaluator $afterSales,
        private readonly LegalityKpiEvaluator $legality,
    ) {}

    public function evaluate(User $supplier, ?ScorecardPeriod $period = null): ImportSupplierScorecardData
    {
        $resolvedPeriod = $period ?? ScorecardPeriod::rolling();
        $supplier->loadMissing('supplier');
        $results = $this->evaluateMany(collect([$supplier]), $resolvedPeriod);

        return $results[(int) $supplier->id];
    }

    /**
     * The supplier's own scores for their dashboard, at most five minutes old. Detail pages and exports
     * stay live through evaluate().
     */
    public function recentSummary(User $supplier, ScorecardPeriod $period): ImportSupplierScorecardData
    {
        return Cache::remember(
            sprintf('supplier_scorecard_summary_%d_%d_%s', $supplier->id, $period->months, $period->evaluationDateString()),
            now()->addMinutes(5),
            fn (): ImportSupplierScorecardData => $this->evaluate($supplier, $period)->summary(),
        );
    }

    /**
     * Batch-evaluate a collection of Import Suppliers with constant O(1) SQL queries.
     *
     * @param  Collection<int, User>  $suppliers
     * @return array<int, ImportSupplierScorecardData>
     */
    public function evaluateMany(Collection $suppliers, ?ScorecardPeriod $period = null): array
    {
        $resolvedPeriod = $period ?? ScorecardPeriod::rolling();
        if ($suppliers->isEmpty()) {
            return [];
        }

        $datasets = $this->loader->loadMany($suppliers, $resolvedPeriod);
        $evaluatedAt = BusinessTime::now();
        $output = [];

        foreach ($suppliers as $supplier) {
            $dataset = $datasets[(int) $supplier->id];
            $output[(int) $supplier->id] = $this->assembleScorecard($dataset, $evaluatedAt);
        }

        return $output;
    }

    private function assembleScorecard(ScorecardSupplierDataset $dataset, CarbonImmutable $evaluatedAt): ImportSupplierScorecardData
    {
        /** @var array<string, KpiScoreResult> $kpis */
        $kpis = [
            QualityKpiEvaluator::KEY => $this->quality->evaluate($dataset),
            QuantityKpiEvaluator::KEY => $this->quantity->evaluate($dataset),
            PriceKpiEvaluator::KEY => $this->price->evaluate($dataset),
            DeliveryKpiEvaluator::KEY => $this->delivery->evaluate($dataset),
            AfterSalesKpiEvaluator::KEY => $this->afterSales->evaluate($dataset),
            LegalityKpiEvaluator::KEY => $this->legality->evaluate($dataset),
        ];

        $evaluatedPoCount = $dataset->qcWindowPos->count();
        $hasSufficientData = $evaluatedPoCount >= 1;

        $activeWeightSum = 0;
        $rawWeightedSumExact = ScorecardMath::normalize('0');
        foreach ($kpis as $kpi) {
            if ($kpi->isAvailable && $kpi->weightedScoreExact !== null) {
                $activeWeightSum += $kpi->weight;
                $rawWeightedSumExact = ScorecardMath::add($rawWeightedSumExact, $kpi->weightedScoreExact);
            }
        }

        if (! $hasSufficientData) {
            $totalExact = null;
            $totalDisplay = null;
            $rawSumDisplay = null;
            $rawSumExactOut = null;
            $isNormalized = false;
            $grade = 'N/A';
        } else {
            $rawSumExactOut = $rawWeightedSumExact;
            $rawSumDisplay = ScorecardMath::roundDisplay($rawWeightedSumExact);
            $totalExact = ScorecardMath::normalizeTotalExact($rawWeightedSumExact, $activeWeightSum);
            $totalDisplay = $totalExact !== null ? ScorecardMath::roundDisplay($totalExact) : null;
            $isNormalized = $activeWeightSum > 0 && $activeWeightSum < 100;
            $grade = ScorecardMath::gradeFromDisplayScore($totalDisplay, true);
        }

        $supplier = $dataset->supplier;

        return new ImportSupplierScorecardData(
            supplierId: (int) $supplier->id,
            supplierHash: (string) $supplier->hash,
            supplierName: (string) $supplier->name,
            companyName: (string) ($supplier->supplier?->company_name ?: $supplier->name),
            email: (string) $supplier->email,
            period: $dataset->period,
            evaluatedPoCount: $evaluatedPoCount,
            kpis: $kpis,
            activeWeightSum: $activeWeightSum,
            isNormalized: $isNormalized,
            rawWeightedSumExact: $rawSumExactOut,
            rawWeightedSumDisplay: $rawSumDisplay,
            totalScoreExact: $totalExact,
            totalScoreDisplay: $totalDisplay,
            grade: $grade,
            hasSufficientData: $hasSufficientData,
            evaluatedAt: $evaluatedAt,
        );
    }
}
