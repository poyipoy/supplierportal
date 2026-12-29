<?php

namespace App\Services\Analytics;

use App\Data\Scorecard\ImportSupplierScorecardData;
use App\Data\Scorecard\ScorecardPeriod;
use App\Models\User;
use App\Services\Scorecard\ImportSupplierScorecardService;
use App\Support\Analytics\AnalyticsCacheVersion;
use App\Support\Analytics\AnalyticsMath;
use App\Support\Analytics\ChartPayload;

class ImportScorecardAnalyticsService
{
    public function __construct(
        private readonly ImportSupplierScorecardService $scorecardService,
    ) {}

    /**
     * Internal multi-supplier analytics payload for ranked bars, average delivery time, and KPI matrix.
     *
     * @return array<string,mixed>
     */
    public function overview(
        ScorecardPeriod $period,
        ?string $gradeFilter = null,
        string $routePrefix = 'purchasing',
    ): array {
        $gradeFilter = in_array($gradeFilter, ['A', 'B', 'C'], true) ? $gradeFilter : null;
        $routePrefix = $routePrefix === 'admin' ? 'admin' : 'purchasing';

        return AnalyticsCacheVersion::remember(
            'scorecard',
            [
                'kind' => 'overview',
                'months' => $period->months,
                'end' => $period->evaluationDateString(),
                'grade' => $gradeFilter,
                'prefix' => $routePrefix,
            ],
            (int) config('analytics.cache.ttl_internal_seconds', 180),
            fn (): array => $this->buildOverview($period, $gradeFilter, $routePrefix),
        );
    }

    /**
     * C5: Head-to-Head Diverging Bar (2 suppliers) + optional unweighted Radar (max 3 suppliers).
     *
     * @param  list<User>  $vendors
     * @return array<string,mixed>
     */
    public function headToHead(array $vendors, ScorecardPeriod $period): array
    {
        $formulaVersion = (string) config('analytics.scorecard.formula_version', 'scorecard-v2.0');
        $kpiKeys = ['price', 'quality', 'delivery', 'quantity', 'after_sales', 'legality'];
        $scorecards = array_values($this->scorecardService->evaluateMany(collect($vendors), $period));

        $items = [];
        foreach ($scorecards as $sc) {
            $raw = [];
            $weighted = [];
            foreach ($kpiKeys as $key) {
                $kpi = $sc->kpi($key);
                $raw[$key] = ($kpi !== null && $kpi->isAvailable && $kpi->rawAverageDisplay !== null)
                    ? (float) $kpi->rawAverageDisplay
                    : null;
                $weighted[$key] = ($kpi !== null && $kpi->isAvailable && $kpi->weightedScoreDisplay !== null)
                    ? (float) $kpi->weightedScoreDisplay
                    : 0.0;
            }
            $items[] = [
                'supplier_hashid' => $sc->supplierHash,
                'supplier_name' => $sc->companyName,
                'grade' => $sc->grade,
                'total_score' => $sc->totalScoreDisplay !== null ? (float) $sc->totalScoreDisplay : null,
                'po_count' => $sc->evaluatedPoCount,
                'is_normalized' => $sc->isNormalized,
                'raw_kpis' => $raw,
                'weighted_kpis' => $weighted,
            ];
        }

        $diverging = [];
        if (count($items) >= 2) {
            $a = $items[0];
            $b = $items[1];
            foreach ($kpiKeys as $key) {
                $va = $a['raw_kpis'][$key];
                $vb = $b['raw_kpis'][$key];
                $diverging[] = [
                    'key' => $key,
                    'label' => __('scorecard.kpis.'.$key),
                    'supplier_a_score' => $va,
                    'supplier_b_score' => $vb,
                    'delta' => ($va !== null && $vb !== null) ? round($va - $vb, 2) : null,
                ];
            }
        }

        return ChartPayload::make(
            chartId: 'import-scorecard-head-to-head',
            title: __('charts.scorecard.h2h_title'),
            meta: [
                'formula_version' => $formulaVersion,
                'direction' => 'higher_is_better',
                'window' => [
                    'months' => $period->months,
                    'start_date' => $period->startDateWib->toDateString(),
                    'end_date' => $period->endDateWib->toDateString(),
                ],
                'scope' => [
                    'supplier_count' => count($items),
                    'radar_allowed' => count($items) >= 2 && count($items) <= 3,
                ],
            ],
            data: [
                'suppliers' => $items,
                'diverging_deltas' => $diverging,
            ],
        );
    }

    /**
     * Single-supplier analytics payload (KPI breakdown + monthly operational trend).
     * External supplier callers MUST pass $isExternal = true so peer data is structurally withheld unless feature-flagged.
     *
     * @return array<string,mixed>
     */
    public function supplierDetail(User $supplier, ScorecardPeriod $period, bool $isExternal = false): array
    {
        $ttl = $isExternal
            ? (int) config('analytics.cache.ttl_external_seconds', 120)
            : (int) config('analytics.cache.ttl_internal_seconds', 180);

        return AnalyticsCacheVersion::remember(
            'scorecard',
            [
                'kind' => $isExternal ? 'supplier_own' : 'supplier_internal',
                'supplier_id' => (int) $supplier->id,
                'months' => $period->months,
                'end' => $period->evaluationDateString(),
                'peer_band' => $isExternal && (bool) config('analytics.supplier_peer_benchmark.enabled', false),
            ],
            $ttl,
            fn (): array => $this->buildSupplierDetail($supplier, $period, $isExternal),
        );
    }

    /**
     * @return array<string,mixed>
     */
    private function buildOverview(
        ScorecardPeriod $period,
        ?string $gradeFilter,
        string $routePrefix,
    ): array {
        $suppliers = User::importEligible()
            ->with('supplier')
            ->orderBy('name')
            ->get();

        $allScorecards = array_values($this->scorecardService->evaluateMany($suppliers, $period));

        $minLowSample = (int) config('analytics.scorecard.min_low_sample', 3);
        $formulaVersion = (string) config('analytics.scorecard.formula_version', 'scorecard-v2.0');

        usort($allScorecards, static function (ImportSupplierScorecardData $a, ImportSupplierScorecardData $b): int {
            if ($a->hasSufficientData !== $b->hasSufficientData) {
                return $a->hasSufficientData ? -1 : 1;
            }
            if ($a->hasSufficientData && $a->totalScoreExact !== null && $b->totalScoreExact !== null) {
                $cmp = bccomp($b->totalScoreExact, $a->totalScoreExact, 12);
                if ($cmp !== 0) {
                    return $cmp;
                }
            }

            return strcasecmp($a->companyName, $b->companyName);
        });

        $ratedAll = array_values(array_filter($allScorecards, static fn (ImportSupplierScorecardData $sc): bool => $sc->hasSufficientData && $sc->totalScoreDisplay !== null));
        $naCount = count($allScorecards) - count($ratedAll);
        $lowSampleCount = 0;

        $rankedBars = [];
        $deliveryAverages = [];

        $kpiKeys = ['price', 'quality', 'delivery', 'quantity', 'after_sales', 'legality'];
        $columnValues = ['total' => []];
        foreach ($kpiKeys as $key) {
            $columnValues[$key] = [];
        }

        foreach ($ratedAll as $sc) {
            $isLowSample = $sc->evaluatedPoCount < $minLowSample;
            if ($isLowSample) {
                $lowSampleCount++;
            }

            $weighted = [];
            $raw = [];
            foreach ($kpiKeys as $key) {
                $kpi = $sc->kpi($key);
                $weighted[$key] = ($kpi !== null && $kpi->isAvailable && $kpi->weightedScoreDisplay !== null)
                    ? (float) $kpi->weightedScoreDisplay
                    : 0.0;
                $raw[$key] = ($kpi !== null && $kpi->isAvailable && $kpi->rawAverageDisplay !== null)
                    ? (float) $kpi->rawAverageDisplay
                    : null;
                if ($raw[$key] !== null) {
                    $columnValues[$key][] = $raw[$key];
                }
            }

            $totalScore = (float) $sc->totalScoreDisplay;
            $columnValues['total'][] = $totalScore;

            if ($gradeFilter !== null && $sc->grade !== $gradeFilter) {
                continue;
            }

            $detailUrl = route($routePrefix.'.supplier-scorecards.show', ['vendor' => $sc->supplierHash, 'period' => $period->months]);

            $rankedBars[] = [
                'supplier_hashid' => $sc->supplierHash,
                'supplier_name' => $sc->companyName,
                'grade' => $sc->grade,
                'total_score' => $totalScore,
                'po_count' => $sc->evaluatedPoCount,
                'is_low_sample' => $isLowSample,
                'is_normalized' => $sc->isNormalized,
                'weighted_kpis' => $weighted,
                'raw_kpis' => $raw,
                'detail_url' => $detailUrl,
            ];

            $deliverySummary = AnalyticsMath::summary($this->extractDeliveryDays($sc));
            if ($deliverySummary !== null) {
                $deliveryAverages[] = [
                    'supplier_hashid' => $sc->supplierHash,
                    'supplier_name' => $sc->companyName,
                    'sample_n' => $deliverySummary['sample_n'],
                    'avg_days' => $deliverySummary['avg'],
                    'min_days' => $deliverySummary['min'],
                    'max_days' => $deliverySummary['max'],
                    'detail_url' => $detailUrl,
                ];
            }
        }

        // Percentile heatmap thresholds & per-row heat buckets (C8a).
        $heatThresholds = [];
        foreach ($columnValues as $colKey => $vals) {
            $heatThresholds[$colKey] = AnalyticsMath::quintileThresholds($vals);
        }
        foreach ($rankedBars as &$bar) {
            $buckets = ['total' => AnalyticsMath::heatBucket($bar['total_score'], $heatThresholds['total'], true)];
            foreach ($kpiKeys as $k) {
                $buckets[$k] = AnalyticsMath::heatBucket($bar['raw_kpis'][$k], $heatThresholds[$k], true);
            }
            $bar['heat_buckets'] = $buckets;
        }
        unset($bar);

        // Sort delivery bars fastest average first, breaking ties alphabetically.
        usort($deliveryAverages, static function (array $a, array $b): int {
            $cmp = $a['avg_days'] <=> $b['avg_days'];

            return $cmp !== 0 ? $cmp : strcasecmp($a['supplier_name'], $b['supplier_name']);
        });

        $warnings = [];
        if ($lowSampleCount > 0) {
            $warnings[] = [
                'code' => 'low_sample_hatched',
                'message' => __('charts.scorecard.low_sample_warning', ['count' => $lowSampleCount, 'min' => $minLowSample]),
            ];
        }

        return ChartPayload::make(
            chartId: 'import-scorecard-overview',
            title: __('charts.scorecard.overview_title'),
            meta: [
                'formula_version' => $formulaVersion,
                'direction' => [
                    'ranked' => 'higher_is_better',
                    'delivery' => 'lower_is_better',
                ],
                'window' => [
                    'months' => $period->months,
                    'start_date' => $period->startDateWib->toDateString(),
                    'end_date' => $period->endDateWib->toDateString(),
                ],
                'scope' => [
                    'rated_count' => count($ratedAll),
                    'visible_count' => count($rankedBars),
                    'total_suppliers' => count($allScorecards),
                    'low_sample_count' => $lowSampleCount,
                    'na_count' => $naCount,
                    'min_low_sample' => $minLowSample,
                ],
            ],
            data: [
                'ranked_bars' => $rankedBars,
                'delivery_averages' => $deliveryAverages,
                'heat_thresholds' => $heatThresholds,
            ],
            warnings: $warnings,
        );
    }

    /**
     * @return array<string,mixed>
     */
    private function buildSupplierDetail(User $supplier, ScorecardPeriod $period, bool $isExternal): array
    {
        $sc = $this->scorecardService->evaluate($supplier, $period);
        $minLowSample = (int) config('analytics.scorecard.min_low_sample', 3);
        $formulaVersion = (string) config('analytics.scorecard.formula_version', 'scorecard-v2.0');

        $kpiBreakdown = [];
        foreach ($sc->orderedKpis() as $kpi) {
            $kpiBreakdown[] = [
                'key' => $kpi->key,
                'label' => __('scorecard.kpis.'.$kpi->key),
                'weight' => $kpi->weight,
                'raw_score' => ($kpi->isAvailable && $kpi->rawAverageDisplay !== null) ? (float) $kpi->rawAverageDisplay : null,
                'weighted_score' => ($kpi->isAvailable && $kpi->weightedScoreDisplay !== null) ? (float) $kpi->weightedScoreDisplay : 0.0,
                'is_available' => $kpi->isAvailable,
            ];
        }

        // Aggregate monthly WIB operational series (defect rate % & average delivery lead time).
        $monthlyBuckets = [];
        $cursor = $period->startDateWib->startOfMonth();
        $endMonth = $period->endDateWib->startOfMonth();
        while ($cursor <= $endMonth) {
            $ym = $cursor->format('Y-m');
            $monthlyBuckets[$ym] = [
                'month' => $ym,
                'label' => $cursor->translatedFormat('M Y'),
                'ordered_qty' => 0,
                'ng_qty' => 0,
                'delivery_days' => [],
            ];
            $cursor = $cursor->addMonth();
        }

        foreach (($sc->kpi('quality')?->breakdown ?? []) as $row) {
            if (! empty($row['excluded'])) {
                continue;
            }
            $qcDate = is_string($row['qc_date'] ?? null) ? substr($row['qc_date'], 0, 7) : null;
            if ($qcDate !== null && isset($monthlyBuckets[$qcDate])) {
                $monthlyBuckets[$qcDate]['ordered_qty'] += (int) ($row['ordered_qty'] ?? 0);
                $monthlyBuckets[$qcDate]['ng_qty'] += (int) ($row['ng_qty'] ?? 0);
            }
        }

        foreach (($sc->kpi('delivery')?->breakdown ?? []) as $poRow) {
            foreach (($poRow['shipments'] ?? []) as $ship) {
                if (! is_numeric($ship['days'] ?? null)) {
                    continue;
                }
                $days = (float) $ship['days'];
                $ym = is_string($ship['qc_date'] ?? null) ? substr($ship['qc_date'], 0, 7) : null;
                if ($ym !== null && isset($monthlyBuckets[$ym])) {
                    $monthlyBuckets[$ym]['delivery_days'][] = $days;
                }
            }
        }

        $monthlyTrend = [];
        foreach ($monthlyBuckets as $bucket) {
            $defectRate = $bucket['ordered_qty'] > 0
                ? round(($bucket['ng_qty'] / $bucket['ordered_qty']) * 100, 2)
                : null;
            $delivSummary = AnalyticsMath::summary($bucket['delivery_days']);
            $monthlyTrend[] = [
                'month' => $bucket['month'],
                'label' => $bucket['label'],
                'defect_rate_pct' => $defectRate,
                'avg_delivery_days' => $delivSummary['avg'] ?? null,
                'shipment_count' => count($bucket['delivery_days']),
            ];
        }

        // Strictly peer-free for external accounts in MVP (peer_band stays null while feature flag is OFF).
        $peerBand = null;
        if ($isExternal && (bool) config('analytics.supplier_peer_benchmark.enabled', false)) {
            $peerBand = $this->computeAnonymizedPeerBand($period);
        }

        return ChartPayload::make(
            chartId: $isExternal ? 'supplier-own-scorecard-detail' : 'internal-supplier-scorecard-detail',
            title: __('charts.scorecard.detail_title'),
            meta: [
                'formula_version' => $formulaVersion,
                'audience' => $isExternal ? 'supplier_own' : 'internal',
                'direction' => [
                    'kpi_breakdown' => 'higher_is_better',
                    'defect_rate' => 'lower_is_better',
                    'delivery_days' => 'lower_is_better',
                ],
                'window' => [
                    'months' => $period->months,
                    'start_date' => $period->startDateWib->toDateString(),
                    'end_date' => $period->endDateWib->toDateString(),
                ],
                'scope' => [
                    'po_count' => $sc->evaluatedPoCount,
                    'is_low_sample' => $sc->evaluatedPoCount > 0 && $sc->evaluatedPoCount < $minLowSample,
                    'min_low_sample' => $minLowSample,
                ],
            ],
            data: [
                'summary' => [
                    'grade' => $sc->grade,
                    'total_score' => $sc->totalScoreDisplay !== null ? (float) $sc->totalScoreDisplay : null,
                    'po_count' => $sc->evaluatedPoCount,
                    'is_low_sample' => $sc->evaluatedPoCount > 0 && $sc->evaluatedPoCount < $minLowSample,
                    'is_normalized' => $sc->isNormalized,
                ],
                'kpi_breakdown' => $kpiBreakdown,
                'monthly_trend' => $monthlyTrend,
                'peer_band' => $peerBand,
            ],
        );
    }

    /**
     * @return list<float>
     */
    private function extractDeliveryDays(ImportSupplierScorecardData $sc): array
    {
        $days = [];
        foreach (($sc->kpi('delivery')?->breakdown ?? []) as $poRow) {
            foreach (($poRow['shipments'] ?? []) as $ship) {
                if (is_numeric($ship['days'] ?? null)) {
                    $days[] = (float) $ship['days'];
                }
            }
        }

        return $days;
    }

    /**
     * Strictly k-anonymized peer quartile band (only when feature-flagged AND cohort >= min_cohort_size).
     * Never exposes individual peers, ranks, names, IDs, or hashes.
     *
     * @return array{cohort_label:string,p25:float,p50:float,p75:float}|null
     */
    private function computeAnonymizedPeerBand(ScorecardPeriod $period): ?array
    {
        $minCohort = (int) config('analytics.supplier_peer_benchmark.min_cohort_size', 5);
        $suppliers = User::importEligible()->with('supplier')->get();
        $scorecards = $this->scorecardService->evaluateMany($suppliers, $period);
        $totals = [];

        foreach ($scorecards as $sc) {
            if ($sc->hasSufficientData && $sc->totalScoreDisplay !== null) {
                $totals[] = (float) $sc->totalScoreDisplay;
            }
        }

        if (count($totals) < $minCohort) {
            return null;
        }

        $pct = AnalyticsMath::percentiles($totals);
        if ($pct === null) {
            return null;
        }

        return [
            'cohort_label' => __('charts.scorecard.peer_cohort_label', ['min' => $minCohort]),
            'p25' => $pct['p25'],
            'p50' => $pct['p50'],
            'p75' => $pct['p75'],
        ];
    }
}
