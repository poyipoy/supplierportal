<?php

namespace App\Services\Analytics;

use App\Data\Scorecard\ImportSupplierScorecardData;
use App\Data\Scorecard\ScorecardPeriod;
use App\Models\MaterialMaster;
use App\Models\SupplierScorecardSnapshot;
use App\Models\User;
use App\Services\Scorecard\ImportSupplierScorecardService;
use App\Support\Analytics\AnalyticsCacheVersion;
use App\Support\Analytics\AnalyticsMath;
use App\Support\Analytics\ChartPayload;
use Illuminate\Support\Facades\DB;

class ImportScorecardAnalyticsService
{
    public const HS_FAMILIES = [
        MaterialMaster::HS_CATEGORY_ALLOY,
        MaterialMaster::HS_CATEGORY_HIGH_SPEED,
        MaterialMaster::HS_CATEGORY_CARBON,
        MaterialMaster::HS_CATEGORY_HONED_TUBE,
        MaterialMaster::HS_CATEGORY_STRIP,
    ];

    public function __construct(
        private readonly ImportSupplierScorecardService $scorecardService,
    ) {}

    /**
     * Internal multi-supplier analytics payload for C1, C2, C3, and C8a.
     *
     * @return array<string,mixed>
     */
    public function overview(
        ScorecardPeriod $period,
        string $hsFamily = 'all',
        string $xMetric = 'price_score',
        ?string $gradeFilter = null,
        string $routePrefix = 'purchasing',
        bool $includeTrajectory = false,
    ): array {
        $hsFamily = in_array($hsFamily, self::HS_FAMILIES, true) ? $hsFamily : 'all';
        $xMetric = in_array($xMetric, ['price_score', 'delivery_median_days'], true) ? $xMetric : 'price_score';
        $gradeFilter = in_array($gradeFilter, ['A', 'B', 'C'], true) ? $gradeFilter : null;
        $routePrefix = $routePrefix === 'admin' ? 'admin' : 'purchasing';

        return AnalyticsCacheVersion::remember(
            'scorecard',
            [
                'kind' => 'overview',
                'months' => $period->months,
                'end' => $period->evaluationDateString(),
                'hs_family' => $hsFamily,
                'x_metric' => $xMetric,
                'grade' => $gradeFilter,
                'prefix' => $routePrefix,
                'trajectory' => $includeTrajectory,
            ],
            (int) config('analytics.cache.ttl_internal_seconds', 180),
            fn (): array => $this->buildOverview($period, $hsFamily, $xMetric, $gradeFilter, $routePrefix, $includeTrajectory),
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
     * Single-supplier analytics payload (C3 + C4). External supplier callers MUST pass
     * $isExternal = true so peer data is structurally withheld unless feature-flagged.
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
        string $hsFamily,
        string $xMetric,
        ?string $gradeFilter,
        string $routePrefix,
        bool $includeTrajectory = false,
    ): array {
        $suppliers = User::importEligible()
            ->with('supplier')
            ->orderBy('name')
            ->get();

        $allScorecards = array_values($this->scorecardService->evaluateMany($suppliers, $period));
        $supplierIds = array_map(static fn (ImportSupplierScorecardData $sc): int => $sc->supplierId, $allScorecards);
        $hsFamiliesBySupplier = $this->loadSupplierHsFamilies($supplierIds, $period);

        $minPareto = (int) config('analytics.scorecard.min_pareto_sample', 3);
        $minWhisker = (int) config('analytics.scorecard.min_whisker_sample', 5);
        $formulaVersion = (string) config('analytics.scorecard.formula_version', 'scorecard-v2.0');

        // Scope suppliers to selected HS commodity family (when chosen) before ranking/Pareto.
        $scopedScorecards = array_values(array_filter(
            $allScorecards,
            static function (ImportSupplierScorecardData $sc) use ($hsFamily, $hsFamiliesBySupplier): bool {
                if ($hsFamily === 'all') {
                    return true;
                }

                return in_array($hsFamily, $hsFamiliesBySupplier[$sc->supplierId] ?? [], true);
            },
        ));

        usort($scopedScorecards, static function (ImportSupplierScorecardData $a, ImportSupplierScorecardData $b): int {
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

        $ratedAll = array_values(array_filter($scopedScorecards, static fn (ImportSupplierScorecardData $sc): bool => $sc->hasSufficientData && $sc->totalScoreDisplay !== null));
        $naCount = count($scopedScorecards) - count($ratedAll);
        $lowSampleCount = 0;

        $rankedBars = [];
        $deliveryWhiskers = [];
        $allScatterCandidates = [];

        $kpiKeys = ['price', 'quality', 'delivery', 'quantity', 'after_sales', 'legality'];
        $columnValues = ['total' => []];
        foreach ($kpiKeys as $key) {
            $columnValues[$key] = [];
        }

        foreach ($ratedAll as $sc) {
            $isLowSample = $sc->evaluatedPoCount < $minPareto;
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

            $deliveryDays = $this->extractDeliveryDays($sc);
            $deliveryPct = AnalyticsMath::percentiles($deliveryDays);
            $medianDeliveryDays = $deliveryPct['p50'] ?? null;

            $qdScores = array_values(array_filter([$raw['quality'], $raw['delivery']], static fn ($v) => $v !== null));
            $qdComposite = $qdScores !== [] ? round(array_sum($qdScores) / count($qdScores), 2) : null;

            $xVal = $xMetric === 'delivery_median_days' ? $medianDeliveryDays : $raw['price'];
            $matchesGrade = $gradeFilter === null || $sc->grade === $gradeFilter;

            if ($xVal !== null && $qdComposite !== null) {
                $allScatterCandidates[] = [
                    'supplier_hashid' => $sc->supplierHash,
                    'supplier_name' => $sc->companyName,
                    'grade' => $sc->grade,
                    'x' => round((float) $xVal, 2),
                    'y' => $qdComposite,
                    'po_count' => $sc->evaluatedPoCount,
                    'is_low_sample' => $isLowSample,
                    'is_normalized' => $sc->isNormalized,
                    'matches_filter' => $matchesGrade,
                    'detail_url' => route($routePrefix.'.supplier-scorecards.show', ['vendor' => $sc->supplierHash, 'period' => $period->months]),
                ];
            }

            if (! $matchesGrade) {
                continue;
            }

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
                'hs_families' => $hsFamiliesBySupplier[$sc->supplierId] ?? [],
                'detail_url' => route($routePrefix.'.supplier-scorecards.show', ['vendor' => $sc->supplierHash, 'period' => $period->months]),
            ];

            if ($deliveryPct !== null) {
                $mode = $deliveryPct['sample_n'] >= $minWhisker ? 'whisker' : 'dots';
                $deliveryWhiskers[] = [
                    'supplier_hashid' => $sc->supplierHash,
                    'supplier_name' => $sc->companyName,
                    'sample_n' => $deliveryPct['sample_n'],
                    'mode' => $mode,
                    'p10' => $mode === 'whisker' ? $deliveryPct['p10'] : null,
                    'p25' => $mode === 'whisker' ? $deliveryPct['p25'] : null,
                    'p50' => $deliveryPct['p50'],
                    'p75' => $mode === 'whisker' ? $deliveryPct['p75'] : null,
                    'p90' => $mode === 'whisker' ? $deliveryPct['p90'] : null,
                    'raw_days' => $mode === 'dots' ? array_values($deliveryDays) : null,
                    'sla_thresholds' => [60, 90],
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

        // Sort whiskers fastest median first.
        usort($deliveryWhiskers, static fn (array $a, array $b): int => $a['p50'] <=> $b['p50']);

        // Category-scoped Pareto frontier (AA Flaw #2 fix: never compute global cross-HS Pareto).
        $xDirection = $xMetric === 'delivery_median_days' ? 'lower_is_better' : 'higher_is_better';
        $paretoEnabled = $hsFamily !== 'all';
        $paretoDisabledReason = $paretoEnabled ? null : 'select_single_category';
        $paretoFrontier = [];
        $paretoHashes = [];

        if ($paretoEnabled) {
            $frontier = AnalyticsMath::paretoFrontier($allScatterCandidates, $xDirection, 'higher_is_better');
            if (count($frontier) < 2) {
                $paretoDisabledReason = 'insufficient_eligible_points';
            } else {
                foreach ($frontier as $pt) {
                    $paretoHashes[$pt['supplier_hashid']] = true;
                    $paretoFrontier[] = [
                        'supplier_hashid' => $pt['supplier_hashid'],
                        'supplier_name' => $pt['supplier_name'],
                        'x' => $pt['x'],
                        'y' => $pt['y'],
                    ];
                }
            }
        }

        // Include matched points PLUS out-of-filter Pareto context dots so filtering cannot cherry-pick.
        $scatterPoints = [];
        $xValues = [];
        foreach ($allScatterCandidates as $pt) {
            $isPareto = isset($paretoHashes[$pt['supplier_hashid']]);
            if (! $pt['matches_filter'] && ! $isPareto) {
                continue;
            }
            $xValues[] = $pt['x'];
            $scatterPoints[] = [
                'supplier_hashid' => $pt['supplier_hashid'],
                'supplier_name' => $pt['supplier_name'],
                'grade' => $pt['grade'],
                'x' => $pt['x'],
                'y' => $pt['y'],
                'po_count' => $pt['po_count'],
                'is_low_sample' => $pt['is_low_sample'],
                'is_normalized' => $pt['is_normalized'],
                'is_pareto' => $isPareto,
                'is_context_only' => ! $pt['matches_filter'] && $isPareto,
                'detail_url' => $pt['detail_url'],
            ];
        }

        $recommendedXScale = $xMetric === 'delivery_median_days'
            && AnalyticsMath::shouldUseLogScale($xValues, (float) config('analytics.scorecard.log_scale_ratio_threshold', 5.0))
            ? 'log'
            : 'linear';

        $quadrantThresholdX = $xMetric === 'delivery_median_days' ? 60.0 : 80.0;
        $quadrantThresholdY = 80.0;

        $warnings = [];
        if (! $paretoEnabled) {
            $warnings[] = [
                'code' => 'select_single_category',
                'message' => __('charts.scorecard.pareto_requires_category'),
            ];
        }
        if ($lowSampleCount > 0) {
            $warnings[] = [
                'code' => 'low_sample_hatched',
                'message' => __('charts.scorecard.low_sample_warning', ['count' => $lowSampleCount, 'min' => $minPareto]),
            ];
        }

        $hsFamilyOptions = [
            ['key' => 'all', 'label' => __('charts.scorecard.all_hs_families')],
        ];
        foreach (self::HS_FAMILIES as $fam) {
            $hsFamilyOptions[] = [
                'key' => $fam,
                'label' => MaterialMaster::hsCategoryLabel($fam),
            ];
        }

        $trajectoryVectors = [];
        $previousSnapshotDate = null;
        if ($includeTrajectory && $scatterPoints !== []) {
            [$trajectoryVectors, $previousSnapshotDate] = $this->buildTrajectoryVectors(
                $ratedAll,
                $scatterPoints,
                $period,
                $xMetric,
                $formulaVersion,
            );
        }

        return ChartPayload::make(
            chartId: 'import-scorecard-overview',
            title: __('charts.scorecard.overview_title'),
            meta: [
                'formula_version' => $formulaVersion,
                'direction' => [
                    'ranked' => 'higher_is_better',
                    'x' => $xDirection,
                    'y' => 'higher_is_better',
                    'whisker' => 'lower_is_better',
                ],
                'window' => [
                    'months' => $period->months,
                    'start_date' => $period->startDateWib->toDateString(),
                    'end_date' => $period->endDateWib->toDateString(),
                ],
                'scope' => [
                    'hs_family' => $hsFamily,
                    'hs_family_label' => $hsFamily === 'all'
                        ? __('charts.scorecard.all_hs_families')
                        : MaterialMaster::hsCategoryLabel($hsFamily),
                    'rated_count' => count($ratedAll),
                    'visible_count' => count($rankedBars),
                    'total_suppliers' => count($scopedScorecards),
                    'low_sample_count' => $lowSampleCount,
                    'na_count' => $naCount,
                    'min_pareto_sample' => $minPareto,
                    'min_whisker_sample' => $minWhisker,
                    'previous_snapshot_date' => $previousSnapshotDate,
                ],
                'hs_families' => $hsFamilyOptions,
            ],
            data: [
                'ranked_bars' => $rankedBars,
                'scatter' => [
                    'x_metric' => $xMetric,
                    'x_direction' => $xDirection,
                    'pareto_enabled' => $paretoEnabled && $paretoFrontier !== [],
                    'pareto_disabled_reason' => $paretoDisabledReason,
                    'recommended_x_scale' => $recommendedXScale,
                    'quadrant_thresholds' => ['x' => $quadrantThresholdX, 'y' => $quadrantThresholdY],
                    'points' => $scatterPoints,
                    'pareto_frontier' => $paretoFrontier,
                    'trajectory' => $trajectoryVectors,
                ],
                'delivery_whiskers' => $deliveryWhiskers,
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
        $minPareto = (int) config('analytics.scorecard.min_pareto_sample', 3);
        $minWhisker = (int) config('analytics.scorecard.min_whisker_sample', 5);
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

        // Aggregate monthly WIB operational series (defect rate % & median delivery lead time).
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

        $allDeliveryDays = [];
        foreach (($sc->kpi('delivery')?->breakdown ?? []) as $poRow) {
            foreach (($poRow['shipments'] ?? []) as $ship) {
                if (! is_numeric($ship['days'] ?? null)) {
                    continue;
                }
                $days = (float) $ship['days'];
                $allDeliveryDays[] = $days;
                $ym = is_string($ship['qc_date'] ?? null) ? substr($ship['qc_date'], 0, 7) : null;
                if ($ym !== null && isset($monthlyBuckets[$ym])) {
                    $monthlyBuckets[$ym]['delivery_days'][] = $days;
                }
            }
        }

        $responseDays = [];
        foreach (($sc->kpi('after_sales')?->breakdown ?? []) as $row) {
            $resp = $row['response']['avg_days_display'] ?? null;
            if (is_numeric($resp)) {
                $responseDays[] = (float) $resp;
            }
        }

        $monthlyTrend = [];
        foreach ($monthlyBuckets as $bucket) {
            $defectRate = $bucket['ordered_qty'] > 0
                ? round(($bucket['ng_qty'] / $bucket['ordered_qty']) * 100, 2)
                : null;
            $delivPct = AnalyticsMath::percentiles($bucket['delivery_days']);
            $monthlyTrend[] = [
                'month' => $bucket['month'],
                'label' => $bucket['label'],
                'defect_rate_pct' => $defectRate,
                'median_delivery_days' => $delivPct['p50'] ?? null,
                'shipment_count' => count($bucket['delivery_days']),
            ];
        }

        $formatSpread = static function (array $values) use ($minWhisker): array {
            $pct = AnalyticsMath::percentiles($values);
            if ($pct === null) {
                return ['sample_n' => 0, 'mode' => 'empty', 'p10' => null, 'p25' => null, 'p50' => null, 'p75' => null, 'p90' => null, 'raw_days' => null];
            }
            $mode = $pct['sample_n'] >= $minWhisker ? 'whisker' : 'dots';

            return [
                'sample_n' => $pct['sample_n'],
                'mode' => $mode,
                'p10' => $mode === 'whisker' ? $pct['p10'] : null,
                'p25' => $mode === 'whisker' ? $pct['p25'] : null,
                'p50' => $pct['p50'],
                'p75' => $mode === 'whisker' ? $pct['p75'] : null,
                'p90' => $mode === 'whisker' ? $pct['p90'] : null,
                'raw_days' => $mode === 'dots' ? array_values($values) : null,
            ];
        };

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
                    'is_low_sample' => $sc->evaluatedPoCount > 0 && $sc->evaluatedPoCount < $minPareto,
                    'min_pareto_sample' => $minPareto,
                    'min_whisker_sample' => $minWhisker,
                ],
            ],
            data: [
                'summary' => [
                    'grade' => $sc->grade,
                    'total_score' => $sc->totalScoreDisplay !== null ? (float) $sc->totalScoreDisplay : null,
                    'po_count' => $sc->evaluatedPoCount,
                    'is_low_sample' => $sc->evaluatedPoCount > 0 && $sc->evaluatedPoCount < $minPareto,
                    'is_normalized' => $sc->isNormalized,
                ],
                'kpi_breakdown' => $kpiBreakdown,
                'monthly_trend' => $monthlyTrend,
                'lead_time_spread' => [
                    'delivery_days' => $formatSpread($allDeliveryDays),
                    'quotation_response_days' => $formatSpread($responseDays),
                ],
                'peer_band' => $peerBand,
            ],
        );
    }

    /**
     * Single O(1) batch query deriving HS commodity families per supplier from active POs in window.
     *
     * @param  list<int>  $supplierIds
     * @return array<int, list<string>>
     */
    private function loadSupplierHsFamilies(array $supplierIds, ScorecardPeriod $period): array
    {
        if ($supplierIds === []) {
            return [];
        }

        $rows = DB::table('purchase_orders as po')
            ->join('pr_item_awards as a', 'a.purchase_order_id', '=', 'po.id')
            ->join('pr_items as pi', 'pi.id', '=', 'a.pr_item_id')
            ->join('material_masters as mm', 'mm.id', '=', 'pi.material_master_id')
            ->whereIn('po.supplier_id', $supplierIds)
            ->whereNull('po.deleted_at')
            ->whereNotIn('po.status', ['draft', 'cancelled'])
            ->whereNotNull('mm.hs_category')
            ->where('po.created_at', '>=', $period->startStorageString())
            ->where('po.created_at', '<', $period->endExclusiveStorageString())
            ->select('po.supplier_id', 'mm.hs_category')
            ->distinct()
            ->get();

        $map = [];
        foreach ($rows as $row) {
            $family = MaterialMaster::hsCategoryFamily((string) $row->hs_category);
            if ($family !== null && in_array($family, self::HS_FAMILIES, true)) {
                $sid = (int) $row->supplier_id;
                $map[$sid][$family] = true;
            }
        }

        $result = [];
        foreach ($map as $sid => $families) {
            $result[$sid] = array_keys($families);
        }

        return $result;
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

    /**
     * Load previous frozen snapshot vectors (t-1 -> t) in a single indexed query.
     *
     * @param  list<ImportSupplierScorecardData>  $ratedAll
     * @param  list<array<string,mixed>>  $scatterPoints
     * @return array{0: list<array<string,mixed>>, 1: ?string}
     */
    private function buildTrajectoryVectors(
        array $ratedAll,
        array $scatterPoints,
        ScorecardPeriod $period,
        string $xMetric,
        string $formulaVersion,
    ): array {
        $prevDate = SupplierScorecardSnapshot::query()
            ->where('window_months', $period->months)
            ->where('formula_version', $formulaVersion)
            ->whereDate('period_end_date', '<', $period->evaluationDateString())
            ->max('period_end_date');

        if (! is_string($prevDate) || $prevDate === '') {
            return [[], null];
        }

        $idByHash = [];
        $currentTotalByHash = [];
        foreach ($ratedAll as $sc) {
            $idByHash[$sc->supplierHash] = $sc->supplierId;
            $currentTotalByHash[$sc->supplierHash] = $sc->totalScoreDisplay !== null ? (float) $sc->totalScoreDisplay : null;
        }

        $supplierIds = array_values(array_unique(array_values($idByHash)));
        if ($supplierIds === []) {
            return [[], $prevDate];
        }

        $snapshots = SupplierScorecardSnapshot::query()
            ->whereIn('supplier_id', $supplierIds)
            ->whereDate('period_end_date', $prevDate)
            ->where('window_months', $period->months)
            ->where('formula_version', $formulaVersion)
            ->get()
            ->keyBy('supplier_id');

        $vectors = [];
        foreach ($scatterPoints as $pt) {
            $sid = $idByHash[$pt['supplier_hashid']] ?? null;
            if ($sid === null || ! $snapshots->has($sid)) {
                continue;
            }
            /** @var SupplierScorecardSnapshot $snap */
            $snap = $snapshots->get($sid);
            $fromX = $xMetric === 'delivery_median_days'
                ? ($snap->median_delivery_days !== null ? (float) $snap->median_delivery_days : null)
                : ($snap->price_score !== null ? (float) $snap->price_score : null);
            $qdParts = array_values(array_filter([
                $snap->quality_score !== null ? (float) $snap->quality_score : null,
                $snap->delivery_score !== null ? (float) $snap->delivery_score : null,
            ], static fn ($v) => $v !== null));
            $fromY = $qdParts !== [] ? round(array_sum($qdParts) / count($qdParts), 2) : null;

            if ($fromX === null || $fromY === null) {
                continue;
            }

            $curTotal = $currentTotalByHash[$pt['supplier_hashid']] ?? null;
            $prevTotal = $snap->total_score !== null ? (float) $snap->total_score : null;

            $vectors[] = [
                'supplier_hashid' => $pt['supplier_hashid'],
                'supplier_name' => $pt['supplier_name'],
                'from_x' => $fromX,
                'from_y' => $fromY,
                'to_x' => $pt['x'],
                'to_y' => $pt['y'],
                'from_date' => $prevDate,
                'to_date' => $period->evaluationDateString(),
                'delta_score' => ($curTotal !== null && $prevTotal !== null) ? round($curTotal - $prevTotal, 2) : 0.0,
            ];
        }

        return [$vectors, $prevDate];
    }
}
