<?php

namespace App\Services\Pricing;

use App\Models\AwardReferencePriceSnapshot;
use App\Models\PrItem;
use App\Models\PrItemAward;
use App\Models\PurchaseOrder;
use App\Models\QuotationItem;
use App\Models\ReferencePriceCalculationSnapshot;
use App\Models\ReferencePriceCalculationSource;
use App\Support\BusinessTime;
use App\Support\Money;
use DateTimeInterface;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * Captures immutable historical benchmark calculations and per-award snapshots
 * prior to PO row creation so no batch PO ever includes itself or peer batch POs.
 */
class ReferencePriceSnapshotService
{
    public function __construct(
        private readonly ReferencePriceRuleResolver $ruleResolver,
        private readonly HistoricalReferencePriceService $historicalService,
        private readonly ReferencePriceBenchmarkResolver $benchmarkResolver,
    ) {}

    /**
     * Precompute and persist calculation snapshots + sources for all awards in a PO generation batch
     * before the first PurchaseOrder record is inserted.
     *
     * @param  Collection<int, PrItemAward>  $awards
     * @param  array<int, string>  $currencyByAwardId
     * @return array{
     *     history_as_of_at: DateTimeInterface,
     *     evaluation_date: string,
     *     by_award: array<int, array{
     *         benchmark: ReferencePriceBenchmarkResult,
     *         mainSnapshot: ReferencePriceCalculationSnapshot,
     *         altSnapshot: ?ReferencePriceCalculationSnapshot,
     *         currency: string,
     *     }>
     * }
     */
    public function precomputeForAwards(
        Collection $awards,
        array $currencyByAwardId,
        ?DateTimeInterface $historyAsOfAt = null,
    ): array {
        $asOf = $historyAsOfAt ?? BusinessTime::now();
        $evaluationDate = BusinessTime::toBusiness($asOf)->toDateString();

        $this->historicalService->clearMemo();
        $this->ruleResolver->preload();

        $prItems = collect();
        $quotationItems = collect();

        foreach ($awards as $award) {
            if (! $award instanceof PrItemAward) {
                continue;
            }
            $prItem = $award->prItem;
            $qItem = $award->quotationItem;
            if ($prItem instanceof PrItem) {
                $prItems->push($prItem);
            }
            if ($qItem instanceof QuotationItem) {
                if ($prItem instanceof PrItem && ! $qItem->relationLoaded('prItem')) {
                    $qItem->setRelation('prItem', $prItem);
                }
                if ($award->quotation !== null && ! $qItem->relationLoaded('quotation')) {
                    $qItem->setRelation('quotation', $award->quotation);
                }
                $quotationItems->push($qItem);
            }
        }

        $this->historicalService->preloadForBenchmarkPairs($prItems, $quotationItems, $asOf);

        $batchToken = (string) Str::ulid();
        /** @var array<string, ReferencePriceCalculationSnapshot> $batchCalcCache */
        $batchCalcCache = [];
        $byAward = [];

        foreach ($awards as $award) {
            if (! $award instanceof PrItemAward || ! $award->prItem instanceof PrItem) {
                continue;
            }

            $currency = strtoupper((string) ($currencyByAwardId[$award->id] ?? $award->quotation?->currency ?? 'IDR'));
            $benchmark = $this->benchmarkResolver->resolve(
                prItem: $award->prItem,
                quotationItem: $award->quotationItem,
                targetCurrency: $currency,
                historyAsOfAt: $asOf,
                allYears: false,
            );

            $mainSnapshot = $this->persistCalculationSnapshot($benchmark->main, $asOf, $batchToken, $batchCalcCache);
            $altSnapshot = ($benchmark->hasAlternative && $benchmark->supplierAlternative !== null)
                ? $this->persistCalculationSnapshot($benchmark->supplierAlternative, $asOf, $batchToken, $batchCalcCache)
                : null;

            $byAward[$award->id] = [
                'benchmark' => $benchmark,
                'mainSnapshot' => $mainSnapshot,
                'altSnapshot' => $altSnapshot,
                'currency' => $currency,
            ];
        }

        return [
            'history_as_of_at' => $asOf,
            'evaluation_date' => $evaluationDate,
            'by_award' => $byAward,
        ];
    }

    /**
     * Persist the immutable award-level reference price snapshot pointing to precomputed calculations.
     *
     * @param  array{
     *     history_as_of_at: DateTimeInterface,
     *     evaluation_date: string,
     *     by_award: array<int, array{
     *         benchmark: ReferencePriceBenchmarkResult,
     *         mainSnapshot: ReferencePriceCalculationSnapshot,
     *         altSnapshot: ?ReferencePriceCalculationSnapshot,
     *         currency: string,
     *     }>
     * }  $precomputedBatch
     */
    public function persistAwardSnapshot(PrItemAward $award, PurchaseOrder $po, array $precomputedBatch): AwardReferencePriceSnapshot
    {
        $entry = $precomputedBatch['by_award'][$award->id] ?? null;

        if ($entry === null) {
            $fallbackSnapshot = ReferencePriceCalculationSnapshot::create([
                'calculation_key' => ((string) Str::ulid()).':'.sha1('missing|'.$award->id),
                'material_master_id' => $award->prItem?->material_master_id,
                'shape' => $award->prItem?->shape,
                'benchmark_year' => BusinessTime::toBusiness($precomputedBatch['history_as_of_at'])->year,
                'basis_scope' => ReferencePriceCalculationSnapshot::BASIS_CURRENT_YEAR_YTD,
                'history_as_of_at' => BusinessTime::toStorage($precomputedBatch['history_as_of_at']),
                'target_currency' => (string) $po->currency,
                'calculation_method' => 'weighted_average_kg',
                'status' => ReferencePriceCalculationSnapshot::STATUS_NOT_AVAILABLE,
                'reason_code' => 'missing_dimension',
            ]);

            return AwardReferencePriceSnapshot::create([
                'pr_item_award_id' => $award->id,
                'purchase_order_id' => $po->id,
                'snapshot_mode' => AwardReferencePriceSnapshot::MODE_HISTORICAL_RULES,
                'material_reference_price_id' => null,
                'main_calculation_snapshot_id' => $fallbackSnapshot->id,
                'status' => AwardReferencePriceSnapshot::STATUS_NOT_AVAILABLE,
                'reason_code' => 'missing_dimension',
                'evaluation_date' => $precomputedBatch['evaluation_date'],
                'po_currency' => (string) $po->currency,
                'offer_price_per_kg' => $award->quotationItem?->price_per_kg !== null
                    ? Money::normalize((string) $award->quotationItem->price_per_kg, 4)
                    : null,
            ]);
        }

        /** @var ReferencePriceBenchmarkResult $benchmark */
        $benchmark = $entry['benchmark'];
        /** @var ReferencePriceCalculationSnapshot $mainSnap */
        $mainSnap = $entry['mainSnapshot'];
        /** @var ?ReferencePriceCalculationSnapshot $altSnap */
        $altSnap = $entry['altSnapshot'];
        $poCurrency = $entry['currency'];
        $mainCalc = $benchmark->main;
        $altCalc = $benchmark->supplierAlternative;

        $mainMatched = $mainCalc->isMatched();
        $mainReason = $mainMatched ? null : ($mainCalc->reasonCode ?? 'no_eligible_historical_line');
        $altStatus = null;
        $altReason = null;
        if ($benchmark->hasAlternative && $altCalc !== null) {
            $altStatus = $altCalc->isMatched()
                ? AwardReferencePriceSnapshot::STATUS_MATCHED
                : AwardReferencePriceSnapshot::STATUS_NOT_AVAILABLE;
            $altReason = $altCalc->isMatched() ? null : ($altCalc->reasonCode ?? 'no_eligible_historical_line');
        }

        return AwardReferencePriceSnapshot::create([
            'pr_item_award_id' => $award->id,
            'purchase_order_id' => $po->id,
            'snapshot_mode' => AwardReferencePriceSnapshot::MODE_HISTORICAL_RULES,
            'material_reference_price_id' => null,
            'main_calculation_snapshot_id' => $mainSnap->id,
            'alternative_calculation_snapshot_id' => $altSnap?->id,
            'status' => $mainMatched ? AwardReferencePriceSnapshot::STATUS_MATCHED : AwardReferencePriceSnapshot::STATUS_NOT_AVAILABLE,
            'reason_code' => $mainReason,
            'alternative_status' => $altStatus,
            'alternative_reason_code' => $altReason,
            'evaluation_date' => $precomputedBatch['evaluation_date'],
            'dimension_field' => $mainCalc->dimensionField,
            'dimension_value' => $mainCalc->rawDimension,
            'reference_currency' => $poCurrency,
            'reference_price_per_kg' => $mainCalc->weightedAveragePricePerKg,
            'po_currency' => $poCurrency,
            'reference_rate_id' => null,
            'po_rate_id' => null,
            'converted_reference_price_per_kg' => $mainCalc->weightedAveragePricePerKg,
            'alternative_reference_price_per_kg' => $altCalc?->weightedAveragePricePerKg,
            'offer_price_per_kg' => $benchmark->convertedOfferedPricePerKg ?? $benchmark->offeredPricePerKg,
            'diff_amount_per_kg' => $benchmark->mainDelta,
            'diff_percent' => $this->normalizePercent($benchmark->mainDeltaPercent),
            'alternative_diff_amount_per_kg' => $benchmark->alternativeDelta,
            'alternative_diff_percent' => $this->normalizePercent($benchmark->alternativeDeltaPercent),
        ]);
    }

    /**
     * @param  array<string, ReferencePriceCalculationSnapshot>  $batchCalcCache
     */
    private function persistCalculationSnapshot(
        HistoricalCalculationResult $calc,
        DateTimeInterface $asOf,
        string $batchToken,
        array &$batchCalcCache,
    ): ReferencePriceCalculationSnapshot {
        $basisScope = $calc->isCurrentYear
            ? ReferencePriceCalculationSnapshot::BASIS_CURRENT_YEAR_YTD
            : ReferencePriceCalculationSnapshot::BASIS_HISTORICAL_YEAR;

        $resolvedBenchmarkYear = $calc->benchmarkYear ?? BusinessTime::toBusiness($asOf)->year;

        $dedupSignature = implode('|', [
            (string) ($calc->materialMasterId ?? 0),
            (string) ($calc->shape ?? ''),
            (string) ($calc->ruleId ?? 0),
            $calc->currency,
            (string) $resolvedBenchmarkYear,
            $basisScope,
            $calc->status,
            (string) ($calc->reasonCode ?? ''),
            $calc->ruleId === null ? (string) ($calc->roundedDimension ?? '') : 'rule',
        ]);

        if (isset($batchCalcCache[$dedupSignature])) {
            return $batchCalcCache[$dedupSignature];
        }

        $snapshot = ReferencePriceCalculationSnapshot::create([
            'calculation_key' => $batchToken.':'.sha1($dedupSignature),
            'material_master_id' => $calc->materialMasterId,
            'shape' => $calc->shape,
            'dimension_field' => $calc->dimensionField,
            'raw_dimension' => $calc->rawDimension,
            'rounded_dimension' => $calc->roundedDimension,
            'rule_id' => $calc->ruleId,
            'category_key_snapshot' => $calc->categoryKey,
            'category_name_snapshot' => $calc->rule?->category_name,
            'dimension_min_snapshot' => $calc->rule?->dimension_min,
            'dimension_max_snapshot' => $calc->rule?->dimension_max,
            'benchmark_year' => $resolvedBenchmarkYear,
            'basis_scope' => $basisScope,
            'history_as_of_at' => BusinessTime::toStorage($asOf),
            'target_currency' => $calc->currency,
            'calculation_method' => $calc->calculationMethod,
            'weighted_average_price_per_kg' => $calc->weightedAveragePricePerKg,
            'lowest_price_per_kg' => $calc->lowestPricePerKg,
            'highest_price_per_kg' => $calc->highestPricePerKg,
            'last_purchase_price_per_kg' => $calc->lastPurchasePricePerKg,
            'latest_po_at' => $calc->latestPoAt,
            'line_count' => $calc->lineCount,
            'po_count' => $calc->poCount,
            'total_kg' => $calc->totalKg,
            'excluded_line_count' => $calc->excludedLineCount,
            'excluded_total_kg' => $calc->excludedTotalKg,
            'status' => $calc->isMatched()
                ? ReferencePriceCalculationSnapshot::STATUS_MATCHED
                : ReferencePriceCalculationSnapshot::STATUS_NOT_AVAILABLE,
            'reason_code' => $calc->isMatched() ? null : ($calc->reasonCode ?? 'no_eligible_historical_line'),
        ]);

        if ($calc->sourceLines !== []) {
            $createdAt = BusinessTime::toStorage(BusinessTime::now());
            $rows = [];
            foreach ($calc->sourceLines as $src) {
                $rows[] = [
                    'calculation_snapshot_id' => $snapshot->id,
                    'source_type' => (string) ($src['source_type'] ?? 'portal_po'),
                    'purchase_order_id' => $src['po_id'] ?? null,
                    'quotation_item_id' => $src['quotation_item_id'] ?? null,
                    'benchmark_line_id' => $src['benchmark_line_id'] ?? null,
                    'po_number_snapshot' => $src['po_number'] ?? null,
                    'supplier_name_snapshot' => $src['supplier_name'] ?? null,
                    'po_created_at' => $src['po_created_at'] ?? null,
                    'source_currency' => (string) ($src['currency'] ?? 'IDR'),
                    'source_price_per_kg' => (string) ($src['price_per_kg'] ?? '0.0000'),
                    'source_kg' => (string) ($src['kg'] ?? '0.0000'),
                    'raw_dimension' => $src['raw_dimension'] ?? null,
                    'rounded_dimension' => $src['rounded_dimension'] ?? null,
                    'annual_rate_year' => (int) ($src['annual_rate_year'] ?? $calc->benchmarkYear),
                    'source_rate_value' => $src['source_rate_value'] ?? null,
                    'source_rate_revision' => $src['source_rate_revision'] ?? null,
                    'target_rate_value' => $src['target_rate_value'] ?? null,
                    'target_rate_revision' => $src['target_rate_revision'] ?? null,
                    'converted_price_per_kg' => $src['converted_price_per_kg'] ?? null,
                    'converted_total_amount' => $src['converted_total'] ?? null,
                    'is_excluded' => (bool) ($src['is_excluded'] ?? false),
                    'exclusion_reason' => $src['exclusion_reason'] ?? null,
                    'created_at' => $createdAt,
                ];
            }
            ReferencePriceCalculationSource::insert($rows);
        }

        $batchCalcCache[$dedupSignature] = $snapshot;

        return $snapshot;
    }

    private function normalizePercent(?float $percent): ?string
    {
        if ($percent === null) {
            return null;
        }

        $clamped = max(-99999.9999, min(99999.9999, $percent));

        return Money::normalize(number_format($clamped, 4, '.', ''), 4);
    }
}
