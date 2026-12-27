<?php

namespace App\Http\Controllers\Purchasing;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Purchasing\Concerns\PriceComparisonSharedTrait;
use App\Models\HistoricalBenchmarkLine;
use App\Models\PrItem;
use App\Models\PurchaseOrder;
use App\Models\QuotationItem;
use App\Services\Pricing\HistoricalReferencePriceService;
use App\Services\Pricing\ReferencePriceBenchmarkResolver;
use App\Services\Pricing\ReferencePriceRuleResolver;
use App\Services\Pricing\VsBestPriceQueryService;
use App\Services\RegionalDisplayFormatter;
use App\Services\UserPreferenceService;
use App\Support\Analytics\AnalyticsMath;
use App\Support\Grid\GridAction;
use App\Support\Grid\GridCells;
use App\Support\Grid\GridColumn;
use App\Support\Grid\GridColumnMap;
use App\Support\Grid\GridFilterCriterion;
use App\Support\Grid\GridPageResult;
use App\Support\Grid\GridQueryApplier;
use App\Support\Grid\GridRequest;
use App\Support\Grid\GridResponse;
use App\Support\Grid\TableViewRegistry;
use App\Support\HashidCodec;
use App\Support\Money;
use App\Support\PortalPath;
use App\Support\Pricing\EvaluationContext;
use App\Support\PurchasingNavigation;
use App\Support\ServerTabsResponse;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Lang;
use Illuminate\View\View;

class VsBestPriceComparisonController extends Controller
{
    use PriceComparisonSharedTrait;

    public function __construct(
        private ?VsBestPriceQueryService $queryService = null,
        ?RegionalDisplayFormatter $regionalFormatter = null
    ) {
        $this->queryService ??= app(VsBestPriceQueryService::class);
        $this->regionalFormatter = $regionalFormatter ?? app(RegionalDisplayFormatter::class);
    }

    public function vsBestPrice(Request $request, UserPreferenceService $preferences): View|JsonResponse
    {
        [$dateFrom, $dateTo] = $this->queryService->vsBestDateRange($request);
        $currency = $this->analysisCurrency($request);
        $context = EvaluationContext::current();
        $evaluation = $this->evaluationMeta($currency, $context);
        $dateFromInput = $request->input('date_from');
        $dateToInput = $request->input('date_to');
        $competitiveThreshold = 2.0;

        $summary = $this->queryService->getCachedDefaultVsBestSummary($competitiveThreshold, $currency, $context);

        $vsBestMaterials = $this->queryService->vsBestMaterialOptions();
        $requestedMaterial = $this->queryService->vsBestMaterialFilter($request);
        $selectedVsBestMaterial = $requestedMaterial === null ? null : $vsBestMaterials->first(
            fn (array $option) => $option['name'] === $requestedMaterial['name'] && $option['shape'] === $requestedMaterial['shape']
        );
        $vsBestMaterialIgnored = $requestedMaterial !== null && $selectedVsBestMaterial === null;

        $userPrefs = $request->user() ? $preferences->for($request->user()) : [];
        $pageSize = (int) ($userPrefs['page_size'] ?? GridRequest::DEFAULT_PAGE_SIZE);
        $tableViewPayload = TableViewRegistry::ssrPayload($request->user(), 'purchasing.comparison.vs_best', $request);
        $gridColumns = $this->gridColumnDefinitions($currency);

        $viewData = compact(
            'dateFromInput',
            'dateToInput',
            'summary',
            'competitiveThreshold',
            'currency',
            'evaluation',
            'vsBestMaterials',
            'selectedVsBestMaterial',
            'vsBestMaterialIgnored',
            'pageSize',
            'tableViewPayload',
            'gridColumns',
        );

        if (ServerTabsResponse::wants($request) || $request->ajax()) {
            return ServerTabsResponse::make(
                view('purchasing.comparison._vs_best_content', $viewData)->render(),
                'vs-best',
                $request,
            );
        }

        return view('purchasing.comparison.vs-best', $viewData);
    }

    /**
     * Structured, typed, zero-raw-HTML AG Grid endpoint (opt-in InfiniteRowModel) for Vs Best Price Comparison.
     */
    public function vsBestGridData(Request $request): GridResponse
    {
        [$dateFrom, $dateTo] = $this->queryService->vsBestDateRange($request);
        $competitiveThreshold = 2.0;
        $currency = $this->analysisCurrency($request);
        $context = EvaluationContext::current();
        $material = $this->queryService->vsBestMaterialFilter($request);
        $gridRequest = GridRequest::fromHttpRequest($request);
        $keyword = $gridRequest->search;

        $returnUrl = PortalPath::routePath('purchasing.comparison.vs-best', $request->only([
            'date_from',
            'date_to',
            'currency',
            'material_name',
            'shape',
        ]), $request);

        $innerBase = $this->queryService->buildVsBestQuery($dateFrom, $dateTo, $currency, $context, $material, applyDefaultOrder: false);
        $outerQuery = DB::query()->fromSub($innerBase, 'vs_best_rows');
        $columnMap = $this->gridColumnMap($competitiveThreshold);

        $filteredPreview = GridQueryApplier::applySearchAndFilters(clone $outerQuery, $gridRequest, $columnMap);
        $appliedFilters = $filteredPreview['applied_filters'];
        $hasQbeFilters = $appliedFilters !== [];
        $isUnfilteredDefault = $dateFrom === null && $dateTo === null && $keyword === '' && $material === null && ! $hasQbeFilters;

        if ($isUnfilteredDefault) {
            $summary = Cache::remember(
                $this->queryService->vsBestSummaryCacheKey($currency, $context),
                now()->addMinutes(5),
                fn () => $this->queryService->buildVsBestSummary(clone $filteredPreview['query'], $competitiveThreshold)
            );
        } elseif (! $hasQbeFilters) {
            $summaryKey = 'purchasing:vs_best_summary_filtered:v5:'.sha1(json_encode([
                'date' => $context->dateString(),
                'currency' => $currency,
                'threshold' => $competitiveThreshold,
                'date_from' => $dateFrom?->toIso8601String(),
                'date_to' => $dateTo?->toIso8601String(),
                'material' => $material,
                'keyword' => $keyword,
                'bench_v' => HistoricalBenchmarkLine::cacheVersion(),
                'po_v' => PurchaseOrder::totalsCacheVersion(),
            ], JSON_THROW_ON_ERROR));

            $summary = Cache::remember(
                $summaryKey,
                now()->addSeconds(60),
                fn () => $this->queryService->buildVsBestSummary(clone $filteredPreview['query'], $competitiveThreshold)
            );
        } else {
            $qbeSummaryKey = 'purchasing:vs_best_summary_qbe:v4:'.sha1(json_encode([
                'date' => $context->dateString(),
                'currency' => $currency,
                'threshold' => $competitiveThreshold,
                'date_from' => $dateFrom?->toIso8601String(),
                'date_to' => $dateTo?->toIso8601String(),
                'material' => $material,
                'keyword' => $keyword,
                'filters' => $appliedFilters,
                'bench_v' => HistoricalBenchmarkLine::cacheVersion(),
                'po_v' => PurchaseOrder::totalsCacheVersion(),
            ], JSON_THROW_ON_ERROR));

            $summary = Cache::remember(
                $qbeSummaryKey,
                now()->addSeconds(60),
                fn () => $this->queryService->buildVsBestSummary(clone $filteredPreview['query'], $competitiveThreshold)
            );
        }

        $totalRows = (int) ($summary['total_rows'] ?? 0);
        if (! $hasQbeFilters && $keyword === '' && $gridRequest->sort === []) {
            $offset = $gridRequest->offset();
            $limit = $gridRequest->limit();
            if ($totalRows === 0 || $offset >= $totalRows) {
                $rows = collect();
            } else {
                $pageIds = $this->queryService->resolveDefaultOrderedPageIds(
                    $dateFrom,
                    $dateTo,
                    $currency,
                    $context,
                    $material,
                    $offset,
                    $limit,
                );
                if ($pageIds === []) {
                    $rows = collect();
                } else {
                    $hydratedById = (clone $innerBase)
                        ->whereIntegerInRaw('current_items.id', $pageIds)
                        ->get()
                        ->keyBy(static fn (object $row): int => (int) $row->current_item_id);
                    $ordered = [];
                    foreach ($pageIds as $pageId) {
                        if ($hydratedById->has($pageId)) {
                            $ordered[] = $hydratedById->get($pageId);
                        }
                    }
                    $rows = collect($ordered);
                }
            }

            $page = new GridPageResult(
                rows: $rows,
                total: $totalRows,
                request: $gridRequest,
                appliedSort: [],
                appliedFilters: [],
            );
        } else {
            $page = GridQueryApplier::apply(
                query: $outerQuery,
                request: $gridRequest,
                columns: $columnMap,
                defaultOrder: static function (QueryBuilder $q): void {
                    $q->orderByRaw('vs_best_rows.potential_difference_idr DESC')
                        ->orderBy('vs_best_rows.material_name', 'asc');
                },
                tieBreaker: static function (QueryBuilder $q): void {
                    $q->orderBy('vs_best_rows.current_item_id', 'asc');
                },
                precomputedTotal: $totalRows,
            );
        }

        $scale = $currency === 'IDR' ? 2 : 4;
        $references = $this->benchmarkReferences($page->rows, $currency);
        $diffPercentValues = [];
        foreach ($page->rows as $pageRow) {
            if ($pageRow->diff_percent !== null && is_numeric($pageRow->diff_percent)) {
                $diffPercentValues[] = (float) $pageRow->diff_percent;
            }
        }
        $diffHeatThresholds = AnalyticsMath::quintileThresholds($diffPercentValues);

        return GridResponse::fromPage(
            page: $page,
            rowMapper: function (object $row) use ($request, $returnUrl, $currency, $competitiveThreshold, $scale, $references, $diffHeatThresholds): array {
                $prUrl = PortalPath::routePath(
                    'purchasing.requisitions.show',
                    [
                        HashidCodec::encode((int) $row->current_pr_id),
                        PurchasingNavigation::RETURN_URL_KEY => $returnUrl,
                    ],
                    $request,
                );
                $currentQuotationUrl = PortalPath::routePath(
                    'purchasing.quotations.show',
                    [
                        HashidCodec::encode((int) $row->current_quotation_id),
                        PurchasingNavigation::RETURN_URL_KEY => $returnUrl,
                    ],
                    $request,
                );

                $actions = [
                    GridAction::make(
                        key: 'detail',
                        label: __('common.actions.details'),
                        url: $prUrl,
                        method: 'GET',
                        icon: 'file-text',
                    ),
                    GridAction::make(
                        key: 'current_quotation',
                        label: __('purchasing.copy.current'),
                        url: $currentQuotationUrl,
                        method: 'GET',
                        primary: true,
                        tone: 'primary',
                        icon: 'eye',
                    ),
                ];

                if (! empty($row->best_quotation_id)) {
                    $bestQuotationUrl = PortalPath::routePath(
                        'purchasing.quotations.show',
                        [
                            HashidCodec::encode((int) $row->best_quotation_id),
                            PurchasingNavigation::RETURN_URL_KEY => $returnUrl,
                        ],
                        $request,
                    );
                    $actions[] = GridAction::make(
                        key: 'best_quotation',
                        label: __('purchasing.copy.best'),
                        url: $bestQuotationUrl,
                        method: 'GET',
                        tone: 'success',
                        icon: 'trending-up',
                    );
                }

                $qtyLabel = $this->regionalFormatter->number(number_format((int) ($row->quantity ?? 1), 0, ',', '.'), 'indonesian');
                $materialTooltip = trim(implode(' · ', array_filter([
                    'Qty: '.$qtyLabel,
                    'Total: '.$this->formatNumber($row->total_weight).' kg',
                    $row->current_pr_number ?: null,
                ])));

                [$dimPrimary, $dimSubtitle] = $this->formatVsBestDimensionsText($row);

                $currentOrigText = $this->formatPrice($row->current_price, 4).' '.($row->current_currency ?: '').'/kg';
                $currentDateText = $this->formatDate($row->current_submitted_at) ?? __('purchasing.copy.draft');
                $currentSub = implode(' · ', array_filter([
                    $currentOrigText,
                    $row->current_supplier ?: null,
                ]));

                $isImportedBest = (string) ($row->best_source_type ?? 'portal_po') === 'imported';
                $bestSourceLabel = $isImportedBest ? __('purchasing.comparison_analytics.source_imported_benchmark') : null;
                $bestDocRef = $row->best_pr_number ?: ($isImportedBest ? ($row->best_po_number ?: null) : null);

                $bestOrigText = $row->best_price !== null
                    ? $this->formatPrice($row->best_price, 4).' '.($row->best_currency ?: '').'/kg'
                    : null;
                $bestDateText = $this->formatDate($row->best_submitted_at);
                $bestSub = implode(' · ', array_filter([
                    $bestOrigText,
                    $row->best_supplier ?: null,
                    $bestDocRef,
                    $bestSourceLabel,
                ]));

                $diffVal = $row->diff_idr_per_kg !== null ? (float) $row->diff_idr_per_kg : null;
                $diffFormatted = $this->formatAnalyticAmount($diffVal, $currency, true);
                $diffPctText = $this->formatPercent($row->diff_percent);

                $status = $this->priceCompetitivenessStatus(
                    $row->diff_percent !== null ? (float) $row->diff_percent : null,
                    $competitiveThreshold
                );
                $statusKey = $this->competitivenessStatusKey(
                    $row->diff_percent !== null ? (float) $row->diff_percent : null,
                    $competitiveThreshold
                );
                $statusTone = match ($statusKey) {
                    'best_price' => 'success',
                    'competitive' => 'info',
                    'above_history' => 'warning',
                    default => 'neutral',
                };

                return GridResponse::row(
                    id: (string) $row->current_item_id,
                    cells: [
                        'material_name' => GridCells::link(
                            raw: (string) $row->material_name,
                            href: $prUrl,
                            formatted: (string) $row->material_name,
                            tooltip: $materialTooltip !== '' ? $materialTooltip : null,
                        ),
                        'dimensions' => GridCells::text(
                            raw: $dimPrimary,
                            formatted: $dimPrimary,
                            tooltip: $dimSubtitle,
                            subtitle: $dimSubtitle,
                        ),
                        'current_price' => GridCells::text(
                            raw: $row->current_price_idr !== null ? Money::normalize((string) $row->current_price_idr, $scale) : null,
                            formatted: $this->formatAnalyticAmount($row->current_price_idr, $currency),
                            tooltip: $currentSub !== '' ? $currentSub.' · '.$currentDateText : null,
                            subtitle: $currentSub !== '' ? $currentSub : null,
                        ),
                        'current_supplier' => GridCells::text(
                            raw: $row->current_supplier ?: null,
                            formatted: $row->current_supplier ?: '—',
                            tooltip: implode(' · ', array_filter([$row->current_supplier ?: null, $currentDateText])),
                            subtitle: $currentDateText,
                        ),
                        'best_price' => GridCells::text(
                            raw: $row->best_price_idr !== null ? Money::normalize((string) $row->best_price_idr, $scale) : null,
                            formatted: $this->formatAnalyticAmount($row->best_price_idr, $currency),
                            tooltip: $bestSub !== '' ? implode(' · ', array_filter([$bestSub, $bestDateText])) : null,
                            subtitle: $bestSub !== '' ? $bestSub : null,
                        ),
                        ...$this->referenceCells($references[(int) $row->current_item_id] ?? null, $currency, $scale),
                        'best_supplier' => GridCells::text(
                            raw: $row->best_supplier ?: null,
                            formatted: $row->best_supplier ?: '-',
                            tooltip: implode(' · ', array_filter([$row->best_supplier ?: null, $bestDocRef, $bestDateText, $bestSourceLabel])) ?: null,
                            subtitle: implode(' · ', array_filter([$bestDocRef, $bestDateText, $bestSourceLabel])) ?: null,
                        ),
                        'current_orig_price' => GridCells::text(
                            raw: $row->current_price !== null ? Money::normalize((string) $row->current_price, 4) : null,
                            formatted: $currentOrigText,
                        ),
                        'best_orig_price' => GridCells::text(
                            raw: $row->best_price !== null ? Money::normalize((string) $row->best_price, 4) : null,
                            formatted: $bestOrigText ?? '—',
                        ),
                        'diff_per_kg' => (function () use ($row, $scale, $diffFormatted, $diffPctText, $diffHeatThresholds): array {
                            $cell = GridCells::text(
                                raw: $row->diff_idr_per_kg !== null ? Money::normalize((string) $row->diff_idr_per_kg, $scale) : null,
                                formatted: $diffFormatted,
                                tooltip: $diffPctText !== '-' ? $diffPctText : null,
                                subtitle: $diffPctText !== '-' ? $diffPctText : null,
                            );
                            if ($row->diff_percent !== null && is_numeric($row->diff_percent)) {
                                $bucket = AnalyticsMath::heatBucket((float) $row->diff_percent, $diffHeatThresholds, higherIsBetter: false);
                                if ($bucket !== null) {
                                    $cell['heat_bucket'] = $bucket;
                                }
                            }

                            return $cell;
                        })(),
                        'potential_difference' => GridCells::money(
                            raw: $row->potential_difference_idr !== null ? Money::normalize((string) $row->potential_difference_idr, $scale) : null,
                            formatted: $this->formatAnalyticAmount($row->potential_difference_idr, $currency),
                            currency: $currency,
                            scale: $scale,
                        ),
                        'status' => GridCells::status(
                            raw: $statusKey,
                            label: $status['label'],
                            tone: $statusTone,
                            tooltip: $status['recommendation'],
                        ),
                    ],
                    actions: $actions,
                );
            },
            extraMeta: [
                'summary' => $summary,
                'currency' => $currency,
            ],
        );
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function gridColumnDefinitions(string $currency): array
    {
        return [
            [
                'field' => 'material_name',
                'headerName' => __('purchasing.copy.material'),
                'type' => 'link',
                'filter' => 'text',
                'sortable' => true,
                'nameColumn' => true,
                'pinned' => 'left',
                'lockPinned' => true,
                'lockVisible' => true,
                'width' => 210,
                'minWidth' => 165,
            ],
            [
                'field' => 'dimensions',
                'headerName' => __('purchasing.copy.dimensions'),
                'type' => 'text',
                'filter' => 'text',
                'sortable' => true,
                'stacked' => true,
                'width' => 185,
                'minWidth' => 145,
            ],
            [
                'field' => 'current_price',
                'headerName' => __('purchasing.copy.current_price'),
                'type' => 'text',
                'filter' => 'number',
                'sortable' => true,
                'stacked' => true,
                'align' => 'right',
                'width' => 180,
                'minWidth' => 145,
            ],
            [
                'field' => 'current_supplier',
                'headerName' => __('purchasing.copy.current_supplier'),
                'type' => 'text',
                'filter' => 'text',
                'sortable' => true,
                'stacked' => true,
                'flex' => 1,
                'minWidth' => 160,
            ],
            [
                'field' => 'best_price',
                'headerName' => __('purchasing.copy.historical_best_price'),
                'type' => 'text',
                'filter' => 'number',
                'sortable' => true,
                'stacked' => true,
                'align' => 'right',
                'width' => 190,
                'minWidth' => 150,
            ],
            // Historical Benchmark reference (all suppliers, portal POs and imported history): computed per page
            // row after the SQL scan, so it can be shown but not sorted or filtered.
            [
                'field' => 'reference_price',
                'headerName' => __('purchasing.comparison_analytics.company_ref_column', ['currency' => $currency]),
                'type' => 'text',
                'filter' => false,
                'sortable' => false,
                'stacked' => true,
                'align' => 'right',
                'width' => 190,
                'minWidth' => 150,
            ],
            [
                'field' => 'ref_delta',
                'headerName' => __('purchasing.comparison_analytics.company_ref_delta_column'),
                'type' => 'text',
                'filter' => false,
                'sortable' => false,
                'align' => 'right',
                'width' => 130,
                'minWidth' => 110,
            ],
            [
                'field' => 'best_supplier',
                'headerName' => __('purchasing.copy.best_supplier'),
                'type' => 'text',
                'filter' => 'text',
                'sortable' => true,
                'stacked' => true,
                'width' => 175,
                'minWidth' => 145,
            ],
            [
                'field' => 'current_orig_price',
                'headerName' => __('purchasing.copy.current_orig_price'),
                'type' => 'text',
                'filter' => 'number',
                'sortable' => true,
                'align' => 'right',
                'hide' => true,
                'width' => 155,
                'minWidth' => 130,
            ],
            [
                'field' => 'best_orig_price',
                'headerName' => __('purchasing.copy.best_orig_price'),
                'type' => 'text',
                'filter' => 'number',
                'sortable' => true,
                'align' => 'right',
                'hide' => true,
                'width' => 155,
                'minWidth' => 130,
            ],
            [
                'field' => 'diff_per_kg',
                'headerName' => __('purchasing.comparison_analytics.difference_per_kg', ['currency' => $currency]),
                'type' => 'text',
                'filter' => 'number',
                'sortable' => true,
                'stacked' => true,
                'align' => 'right',
                'heatScale' => true,
                'width' => 155,
                'minWidth' => 130,
            ],
            [
                'field' => 'potential_difference',
                'headerName' => __('purchasing.copy.potential_total_difference'),
                'type' => 'money',
                'filter' => 'number',
                'sortable' => true,
                'align' => 'right',
                'width' => 175,
                'minWidth' => 145,
            ],
            [
                'field' => 'status',
                'headerName' => __('purchasing.copy.status'),
                'type' => 'status',
                'filter' => 'select',
                'filterOptions' => [
                    ['value' => 'best_price', 'label' => __('purchasing.copy.best_price')],
                    ['value' => 'competitive', 'label' => __('purchasing.copy.competitive')],
                    ['value' => 'above_history', 'label' => __('purchasing.copy.above_history')],
                    ['value' => 'not_applicable', 'label' => __('status.meta.not_applicable')],
                ],
                'sortable' => true,
                'width' => 155,
                'minWidth' => 130,
            ],
            [
                'field' => 'actions',
                'headerName' => __('common.table.action'),
                'type' => 'actions',
                'sortable' => false,
                'filter' => false,
                'pinned' => 'right',
                'lockPinned' => true,
                'lockVisible' => true,
                'width' => 155,
                'minWidth' => 135,
                'align' => 'right',
            ],
        ];
    }

    private function gridColumnMap(float $competitiveThreshold): GridColumnMap
    {
        return GridColumnMap::make([
            GridColumn::text(
                key: 'material_name',
                dbColumn: 'vs_best_rows.material_name',
                searchable: true,
                filterable: true,
                sortable: true,
                searchUsing: static function (QueryBuilder $q, string $term): void {
                    $pattern = '%'.GridQueryApplier::escapeLike($term, '!').'%';
                    $q->where(static function (QueryBuilder $sub) use ($term, $pattern): void {
                        GridQueryApplier::applyLike($sub, 'vs_best_rows.material_name', $term);
                        GridQueryApplier::applyLike($sub, 'vs_best_rows.shape', $term, boolean: 'or');
                        $sub->whereRaw("CAST(vs_best_rows.thickness AS CHAR) LIKE ? ESCAPE '!'", [$pattern], 'or')
                            ->whereRaw("CAST(vs_best_rows.width AS CHAR) LIKE ? ESCAPE '!'", [$pattern], 'or')
                            ->whereRaw("CAST(vs_best_rows.length AS CHAR) LIKE ? ESCAPE '!'", [$pattern], 'or')
                            ->whereRaw("CAST(vs_best_rows.d_outer AS CHAR) LIKE ? ESCAPE '!'", [$pattern], 'or')
                            ->whereRaw("CAST(vs_best_rows.d_inner AS CHAR) LIKE ? ESCAPE '!'", [$pattern], 'or');
                        GridQueryApplier::applyLike($sub, 'vs_best_rows.current_pr_number', $term, boolean: 'or');
                        GridQueryApplier::applyLike($sub, 'vs_best_rows.best_pr_number', $term, boolean: 'or');
                        GridQueryApplier::applyLike($sub, 'vs_best_rows.best_po_number', $term, boolean: 'or');
                        GridQueryApplier::applyLike($sub, 'vs_best_rows.current_supplier', $term, boolean: 'or');
                        GridQueryApplier::applyLike($sub, 'vs_best_rows.best_supplier', $term, boolean: 'or');
                    });
                },
            ),
            GridColumn::text(
                key: 'dimensions',
                dbColumn: null,
                searchable: false,
                filterable: true,
                sortable: true,
                filterUsing: static function (QueryBuilder $q, GridFilterCriterion $criterion): void {
                    $dimExpr = "TRIM(CONCAT_WS(' ', COALESCE(vs_best_rows.shape, ''), COALESCE(CAST(vs_best_rows.thickness AS CHAR), ''), COALESCE(CAST(vs_best_rows.width AS CHAR), ''), COALESCE(CAST(vs_best_rows.length AS CHAR), ''), COALESCE(CAST(vs_best_rows.d_outer AS CHAR), ''), COALESCE(CAST(vs_best_rows.d_inner AS CHAR), '')))";
                    $op = $criterion->op;
                    if ($op === GridFilterCriterion::OP_EMPTY) {
                        $q->whereRaw("({$dimExpr}) = ''");

                        return;
                    }
                    if ($op === GridFilterCriterion::OP_NOT_EMPTY) {
                        $q->whereRaw("({$dimExpr}) != ''");

                        return;
                    }
                    $val = $criterion->val;
                    if ($val === null || $val === '') {
                        return;
                    }
                    if ($op === GridFilterCriterion::OP_EQ) {
                        $q->whereRaw("({$dimExpr}) = ?", [$val]);

                        return;
                    }
                    if ($op === GridFilterCriterion::OP_NEQ) {
                        $q->whereRaw("({$dimExpr}) != ?", [$val]);

                        return;
                    }
                    $escaped = GridQueryApplier::escapeLike((string) $val, '!');
                    $pattern = match ($op) {
                        GridFilterCriterion::OP_STARTS => $escaped.'%',
                        GridFilterCriterion::OP_ENDS => '%'.$escaped,
                        default => '%'.$escaped.'%',
                    };
                    $sqlOp = $op === GridFilterCriterion::OP_NOT_CONTAINS ? 'NOT LIKE' : 'LIKE';
                    $q->whereRaw("({$dimExpr}) {$sqlOp} ? ESCAPE '!'", [$pattern]);
                },
                sortUsing: static function (QueryBuilder $q, string $dir): void {
                    $direction = strtolower($dir) === 'desc' ? 'DESC' : 'ASC';
                    $q->orderByRaw("COALESCE(vs_best_rows.shape, '') {$direction}")
                        ->orderByRaw("COALESCE(vs_best_rows.thickness, vs_best_rows.d_outer, 0) {$direction}")
                        ->orderByRaw("COALESCE(vs_best_rows.width, vs_best_rows.d_inner, 0) {$direction}")
                        ->orderByRaw("COALESCE(vs_best_rows.length, 0) {$direction}");
                },
            ),
            GridColumn::number('current_price', 'vs_best_rows.current_price_idr', searchable: false, filterable: true, sortable: true),
            GridColumn::text('current_supplier', 'vs_best_rows.current_supplier', searchable: false, filterable: true, sortable: true),
            GridColumn::number('best_price', 'vs_best_rows.best_price_idr', searchable: false, filterable: true, sortable: true),
            GridColumn::text('best_supplier', 'vs_best_rows.best_supplier', searchable: false, filterable: true, sortable: true),
            GridColumn::number('current_orig_price', 'vs_best_rows.current_price', searchable: false, filterable: true, sortable: true),
            GridColumn::number('best_orig_price', 'vs_best_rows.best_price', searchable: false, filterable: true, sortable: true),
            GridColumn::number('diff_per_kg', 'vs_best_rows.diff_idr_per_kg', searchable: false, filterable: true, sortable: true),
            GridColumn::number('potential_difference', 'vs_best_rows.potential_difference_idr', searchable: false, filterable: true, sortable: true),
            GridColumn::enum(
                key: 'status',
                dbColumn: 'vs_best_rows.diff_percent',
                allowedValues: ['best_price', 'competitive', 'above_history', 'not_applicable'],
                searchable: false,
                filterable: true,
                sortable: true,
                filterUsing: static function (QueryBuilder $q, GridFilterCriterion $criterion) use ($competitiveThreshold): void {
                    $applyOne = static function (QueryBuilder $sub, string $status, string $boolean = 'and') use ($competitiveThreshold): void {
                        match ($status) {
                            'not_applicable' => $sub->whereNull('vs_best_rows.diff_percent', $boolean),
                            'best_price' => $sub->where(static fn (QueryBuilder $g) => $g->whereNotNull('vs_best_rows.diff_percent')->where('vs_best_rows.diff_percent', '<=', 0), null, null, $boolean),
                            'competitive' => $sub->where(static fn (QueryBuilder $g) => $g->where('vs_best_rows.diff_percent', '>', 0)->where('vs_best_rows.diff_percent', '<=', $competitiveThreshold), null, null, $boolean),
                            'above_history' => $sub->where('vs_best_rows.diff_percent', '>', $competitiveThreshold, $boolean),
                            default => null,
                        };
                    };

                    if ($criterion->op === GridFilterCriterion::OP_IN && $criterion->values !== []) {
                        $q->where(static function (QueryBuilder $group) use ($criterion, $applyOne): void {
                            foreach ($criterion->values as $idx => $val) {
                                $applyOne($group, $val, $idx === 0 ? 'and' : 'or');
                            }
                        });

                        return;
                    }
                    if ($criterion->val === null) {
                        return;
                    }
                    if ($criterion->op === GridFilterCriterion::OP_NEQ) {
                        $q->whereNot(static fn (QueryBuilder $neg) => $applyOne($neg, $criterion->val));

                        return;
                    }
                    $applyOne($q, $criterion->val);
                },
            ),
        ]);
    }

    /**
     * Historical Benchmark reference per current quotation item on this page: the same resolver as the
     * Inter-Supplier matrix (PR rule category, all business years, annual rates), with the benchmark lines
     * batch-loaded so a page costs a fixed number of queries instead of two per row.
     *
     * @param  Collection<int, object>  $rows
     * @return array<int, array{price: ?string, category: ?string, delta_pct: ?float, reason: ?string}>
     */
    private function benchmarkReferences(Collection $rows, string $currency): array
    {
        $itemIds = $rows->pluck('current_item_id')->filter()->map(static fn ($id): int => (int) $id)->unique()->values();
        if ($itemIds->isEmpty()) {
            return [];
        }

        $quotationItems = QuotationItem::query()
            ->with(['quotation', 'prItem'])
            ->whereIn('id', $itemIds->all())
            ->get()
            ->filter(static fn (QuotationItem $item): bool => $item->prItem !== null && $item->quotation !== null);
        if ($quotationItems->isEmpty()) {
            return [];
        }

        $historical = app(HistoricalReferencePriceService::class);
        $historical->clearMemo();
        app(ReferencePriceRuleResolver::class)->preload();
        $historical->preloadForBenchmarkPairs(
            $quotationItems->pluck('prItem')->unique('id')->values(),
            $quotationItems->values(),
            useVersionedCache: true,
        );
        $resolver = app(ReferencePriceBenchmarkResolver::class);

        $references = [];
        foreach ($quotationItems as $quotationItem) {
            $benchmark = $resolver->resolve(
                prItem: $quotationItem->prItem,
                quotationItem: $quotationItem,
                targetCurrency: $currency,
                allYears: true,
            );
            $main = $benchmark->main;
            $references[(int) $quotationItem->id] = [
                'price' => $main->isMatched() ? $main->weightedAveragePricePerKg : null,
                'category' => $main->rule?->category_name,
                'delta_pct' => $benchmark->mainDeltaPercent,
                'reason' => $main->isMatched() ? null : $main->reasonCode,
            ];
        }

        return $references;
    }

    /**
     * @param  array{price: ?string, category: ?string, delta_pct: ?float, reason: ?string}|null  $reference
     * @return array<string, array<string, mixed>>
     */
    private function referenceCells(?array $reference, string $currency, int $scale): array
    {
        $price = $reference['price'] ?? null;
        if ($price === null) {
            $reason = $reference['reason'] ?? null;

            return [
                'reference_price' => GridCells::text(
                    raw: null,
                    formatted: __('purchasing.comparison_analytics.company_ref_unavailable'),
                    tooltip: is_string($reason) && Lang::has('materials.reference_prices.reasons.'.$reason) ? __('materials.reference_prices.reasons.'.$reason) : null,
                    subtitle: $reference['category'] ?? null,
                ),
                'ref_delta' => GridCells::text(null, '—'),
            ];
        }

        $delta = $reference['delta_pct'] ?? null;

        return [
            'reference_price' => GridCells::text(
                raw: Money::normalize($price, $scale),
                formatted: $this->formatAnalyticAmount($price, $currency),
                tooltip: __('materials.reference_prices.historical.company_wide_subtitle'),
                subtitle: $reference['category'] ?? null,
            ),
            'ref_delta' => $delta === null
                ? GridCells::text(null, '—')
                : GridCells::status(
                    raw: Money::normalize((string) $delta, 2),
                    label: $this->formatPercent($delta),
                    tone: match (true) {
                        $delta > 0 => 'error',
                        $delta < 0 => 'success',
                        default => 'neutral',
                    },
                ),
        ];
    }

    private function competitivenessStatusKey(?float $diffPercent, float $competitiveThreshold): string
    {
        if ($diffPercent === null) {
            return 'not_applicable';
        }
        if ($diffPercent <= 0) {
            return 'best_price';
        }
        if ($diffPercent <= $competitiveThreshold) {
            return 'competitive';
        }

        return 'above_history';
    }

    /**
     * @return array{0: string, 1: ?string}
     */
    private function formatVsBestDimensionsText(object $row): array
    {
        $shape = PrItem::canonicalShape($row->shape ?? null) ?? ($row->shape ?? null);
        $fields = match ($shape) {
            PrItem::SHAPE_FLAT => ['thickness', 'width', 'length'],
            PrItem::SHAPE_ROUND => ['d_outer', 'length'],
            PrItem::SHAPE_HOLLOW => ['d_outer', 'd_inner', 'length'],
            default => [],
        };

        if ($fields === []) {
            return ['—', null];
        }

        $labels = ['thickness' => '', 'width' => '', 'd_outer' => 'Ø', 'd_inner' => 'Ø', 'length' => ''];
        $format = fn ($value) => $value === null || $value === ''
            ? '-'
            : $this->regionalFormatter->number(PrItem::formatDimensionValue($value), 'decimal');

        $requestedParts = [];
        $offeredParts = [];
        $hasOffered = false;

        foreach ($fields as $field) {
            $requestedParts[] = $labels[$field].$format($row->{$field} ?? null);

            $offeredField = 'available_'.$field;
            if ($field === 'length' && ($row->available_length_min ?? null) !== null && ($row->available_length_max ?? null) !== null) {
                $hasOffered = true;
                $offeredParts[] = $format($row->available_length_min).'-'.$format($row->available_length_max);
            } else {
                $offeredVal = $row->{$offeredField} ?? null;
                if ($offeredVal !== null && $offeredVal !== '') {
                    $hasOffered = true;
                }
                $offeredParts[] = $labels[$field].$format($offeredVal);
            }
        }

        $requestedText = implode(' × ', $requestedParts).' mm';
        $shapeLabel = PrItem::shapeLabel($shape);
        $subParts = [];
        if ($shapeLabel !== '') {
            $subParts[] = $shapeLabel;
        }
        if ($hasOffered) {
            $offeredText = implode(' × ', $offeredParts).' mm';
            if ($offeredText !== $requestedText) {
                $subParts[] = __('purchasing.copy.offered').' '.$offeredText;
            }
        }

        return [$requestedText, $subParts !== [] ? implode(' · ', $subParts) : null];
    }
}
