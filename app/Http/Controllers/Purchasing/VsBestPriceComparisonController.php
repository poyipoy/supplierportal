<?php

namespace App\Http\Controllers\Purchasing;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Purchasing\Concerns\PriceComparisonSharedTrait;
use App\Models\PrItem;
use App\Services\Pricing\VsBestPriceQueryService;
use App\Services\RegionalDisplayFormatter;
use App\Services\UserPreferenceService;
use App\Support\Grid\GridAction;
use App\Support\Grid\GridCells;
use App\Support\Grid\GridColumn;
use App\Support\Grid\GridColumnMap;
use App\Support\Grid\GridFilterCriterion;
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
use App\Support\Ui\RowAction;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;
use Yajra\DataTables\Facades\DataTables;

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

    public function vsBestPriceData(Request $request)
    {
        [$dateFrom, $dateTo] = $this->queryService->vsBestDateRange($request);
        $competitiveThreshold = 2.0;
        $currency = $this->analysisCurrency($request);
        $context = EvaluationContext::current();

        $keyword = trim((string) $request->input('search.value', ''));
        $material = $this->queryService->vsBestMaterialFilter($request);
        $returnUrl = PortalPath::routePath('purchasing.comparison.vs-best', $request->only([
            'date_from',
            'date_to',
            'currency',
            'material_name',
            'shape',
        ]), $request);

        $isUnfilteredDefault = $dateFrom === null && $dateTo === null && $keyword === '' && $material === null;

        if ($isUnfilteredDefault) {
            $summary = Cache::remember(
                $this->queryService->vsBestSummaryCacheKey($currency, $context),
                now()->addMinutes(5),
                function () use ($competitiveThreshold, $currency, $context) {
                    $summaryQuery = $this->queryService->buildVsBestQuery(null, null, $currency, $context, applyDefaultOrder: false);

                    return $this->queryService->buildVsBestSummary($summaryQuery, $competitiveThreshold);
                }
            );
        } else {
            $summaryKey = 'purchasing:vs_best_summary_filtered:v2:'.sha1(json_encode([
                'date' => $context->dateString(),
                'currency' => $currency,
                'threshold' => $competitiveThreshold,
                'date_from' => $dateFrom?->toDateString(),
                'date_to' => $dateTo?->toDateString(),
                'material' => $material,
                'keyword' => $keyword,
            ], JSON_THROW_ON_ERROR));
            $summary = Cache::remember(
                $summaryKey,
                now()->addSeconds(60),
                function () use ($dateFrom, $dateTo, $currency, $context, $material, $keyword, $competitiveThreshold) {
                    $summaryQuery = $this->queryService->applyVsBestKeywordFilter(
                        $this->queryService->buildVsBestQuery($dateFrom, $dateTo, $currency, $context, $material, applyDefaultOrder: false),
                        $keyword
                    );

                    return $this->queryService->buildVsBestSummary($summaryQuery, $competitiveThreshold);
                }
            );
        }

        $dataTable = DataTables::query($this->queryService->buildVsBestQuery($dateFrom, $dateTo, $currency, $context, $material, applyDefaultOrder: false))
            ->defaultOrder(fn ($query) => $this->queryService->applyDefaultVsBestOrder($query))
            ->filter(function ($query) use ($keyword) {
                $this->queryService->applyVsBestKeywordFilter($query, $keyword);
            })
            ->setFilteredRecords($summary['total_rows']);

        if ($keyword === '') {
            $dataTable->setTotalRecords($summary['total_rows']);
        }

        return $dataTable
            ->addColumn('material_display', function ($row) use ($returnUrl) {
                $prUrl = $this->routeWithReturn(
                    'purchasing.requisitions.show',
                    HashidCodec::encode((int) $row->current_pr_id),
                    $returnUrl
                );

                return '<div class="tw:font-bold">'.e($row->material_name).'</div>'
                    .'<div class="tw:text-on-surface-variant tw:text-ui-xs">Qty: '.$this->regionalFormatter->number(number_format((int) ($row->quantity ?? 1), 0, ',', '.'), 'indonesian').'</div>'
                    .'<div class="tw:text-on-surface-variant tw:text-ui-xs">Berat/unit: '.$this->formatNumber($row->weight_needed).' kg</div>'
                    .'<div class="tw:text-on-surface-variant tw:text-ui-xs">Total weight: '.$this->formatNumber($row->total_weight).' kg</div>'
                    .'<a href="'.e($prUrl).'" class="tw:text-ui-xs tw:text-primary tw:no-underline">'
                    .e($row->current_pr_number ?: '-')
                    .'</a>';
            })
            ->addColumn('dimensions_display', function ($row): string {
                return $this->formatVsBestDimensions($row);
            })
            ->orderColumn('dimensions_display', function ($query, string $order): void {
                $direction = strtolower($order) === 'desc' ? 'DESC' : 'ASC';
                $query->orderByRaw("COALESCE(current_pr_items.shape, '') {$direction}")
                    ->orderByRaw("COALESCE(current_pr_items.thickness, current_pr_items.d_outer, 0) {$direction}")
                    ->orderByRaw("COALESCE(current_pr_items.width, current_pr_items.d_inner, 0) {$direction}")
                    ->orderByRaw("COALESCE(current_pr_items.length, 0) {$direction}");
            })
            ->addColumn('current_price_display', function ($row) use ($currency) {
                return '<div class="tw:font-bold tw:text-primary">'.$this->formatAnalyticAmount($row->current_price_idr, $currency).'</div>'
                    .'<div class="tw:text-on-surface-variant tw:text-ui-xs">'.$this->formatPrice($row->current_price, 4).' '.e($row->current_currency).'/kg</div>'
                    .'<div class="tw:text-on-surface-variant tw:text-ui-xs">'.e($row->current_supplier ?: '-').'</div>'
                    .'<div class="tw:text-on-surface-variant tw:text-ui-xs">'.e($this->formatDate($row->current_submitted_at) ?? __('purchasing.copy.draft')).'</div>';
            })
            ->addColumn('best_price_display', function ($row) use ($returnUrl, $currency) {
                $html = '<div class="tw:font-bold tw:text-success">'.$this->formatAnalyticAmount($row->best_price_idr, $currency).'</div>'
                    .'<div class="tw:text-on-surface-variant tw:text-ui-xs">'.$this->formatPrice($row->best_price, 4).' '.e($row->best_currency).'/kg</div>'
                    .'<div class="tw:text-on-surface-variant tw:text-ui-xs">'.e($row->best_supplier ?: '-').'</div>';

                if ($row->best_pr_id) {
                    $bestPrUrl = $this->routeWithReturn(
                        'purchasing.requisitions.show',
                        HashidCodec::encode((int) $row->best_pr_id),
                        $returnUrl
                    );
                    $html .= '<a href="'.e($bestPrUrl).'" class="tw:text-ui-xs tw:text-primary tw:no-underline">'
                        .e($row->best_pr_number ?: '-')
                        .'</a>';
                } else {
                    $html .= '<div class="tw:text-on-surface-variant tw:text-ui-xs">PR: -</div>';
                }

                return $html.'<div class="tw:text-on-surface-variant tw:text-ui-xs">'.e($this->formatDate($row->best_submitted_at) ?? '-').'</div>';
            })
            ->addColumn('diff_display', function ($row) use ($currency) {
                $diff = $row->diff_idr_per_kg !== null ? (float) $row->diff_idr_per_kg : null;
                $class = $diff > 0 ? 'tw:text-error' : ($diff < 0 ? 'tw:text-success' : 'tw:text-on-surface-variant');

                return '<div class="tw:font-bold '.$class.'">'.$this->formatAnalyticAmount($diff, $currency, true).'</div>'
                    .'<div class="tw:text-ui-xs '.$class.'">'.$this->formatPercent($row->diff_percent).'</div>';
            })
            ->addColumn('potential_difference_display', fn ($row) => '<span class="tw:font-bold">'.$this->formatAnalyticAmount($row->potential_difference_idr, $currency).'</span>')
            ->addColumn('status_badge', function ($row) use ($competitiveThreshold) {
                $status = $this->priceCompetitivenessStatus(
                    $row->diff_percent !== null ? (float) $row->diff_percent : null,
                    $competitiveThreshold
                );

                $tone = str_contains($status['class'], 'danger')
                    ? 'error'
                    : (str_contains($status['class'], 'warning')
                        ? 'warning'
                        : (str_contains($status['class'], 'success') ? 'success' : 'neutral'));

                return '<span class="ui-status-chip ui-status-chip--'.$tone.'">'
                    .e($status['label'])
                    .'</span><div class="tw:text-on-surface-variant tw:text-ui-xs tw:mt-1">'.e($status['recommendation']).'</div>';
            })
            ->addColumn('action', function ($row) use ($returnUrl) {
                $currentQuotationUrl = $this->routeWithReturn(
                    'purchasing.quotations.show',
                    HashidCodec::encode((int) $row->current_quotation_id),
                    $returnUrl
                );
                $html = '<div class="tw:inline-flex tw:items-center tw:gap-1" role="group" aria-label="'.e(__('purchasing.copy.quotation_comparison_actions')).'">'
                    .RowAction::link($currentQuotationUrl, __('purchasing.copy.current'), 'primary', null, [
                        'aria-label' => __('purchasing.copy.current').' - '.__('purchasing.copy.view_current_quotation'),
                    ]);

                if ($row->best_quotation_id) {
                    $bestQuotationUrl = $this->routeWithReturn(
                        'purchasing.quotations.show',
                        HashidCodec::encode((int) $row->best_quotation_id),
                        $returnUrl
                    );
                    $html .= RowAction::link($bestQuotationUrl, __('purchasing.copy.best'), 'success', null, [
                        'aria-label' => __('purchasing.copy.best').' - '.__('purchasing.copy.view_historical_best_quotation'),
                    ]);
                }

                return $html.'</div>';
            })
            ->rawColumns([
                'material_display',
                'dimensions_display',
                'current_price_display',
                'best_price_display',
                'diff_display',
                'potential_difference_display',
                'status_badge',
                'action',
            ])
            ->with('summary', $summary)
            ->with('currency', $currency)
            ->make(true);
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
        );

        $hasQbeFilters = $page->appliedFilters !== [];
        $isUnfilteredDefault = $dateFrom === null && $dateTo === null && $keyword === '' && $material === null && ! $hasQbeFilters;

        if ($isUnfilteredDefault) {
            $summary = Cache::remember(
                $this->queryService->vsBestSummaryCacheKey($currency, $context),
                now()->addMinutes(5),
                function () use ($competitiveThreshold, $currency, $context) {
                    $summaryQuery = $this->queryService->buildVsBestQuery(null, null, $currency, $context, applyDefaultOrder: false);

                    return $this->queryService->buildVsBestSummary($summaryQuery, $competitiveThreshold);
                }
            );
        } elseif (! $hasQbeFilters) {
            $summaryKey = 'purchasing:vs_best_summary_filtered:v2:'.sha1(json_encode([
                'date' => $context->dateString(),
                'currency' => $currency,
                'threshold' => $competitiveThreshold,
                'date_from' => $dateFrom?->toDateString(),
                'date_to' => $dateTo?->toDateString(),
                'material' => $material,
                'keyword' => $keyword,
            ], JSON_THROW_ON_ERROR));

            $summary = Cache::remember(
                $summaryKey,
                now()->addSeconds(60),
                function () use ($dateFrom, $dateTo, $currency, $context, $material, $keyword, $competitiveThreshold) {
                    $summaryQuery = $this->queryService->applyVsBestKeywordFilter(
                        $this->queryService->buildVsBestQuery($dateFrom, $dateTo, $currency, $context, $material, applyDefaultOrder: false),
                        $keyword
                    );

                    return $this->queryService->buildVsBestSummary($summaryQuery, $competitiveThreshold);
                }
            );
        } else {
            $qbeSummaryKey = 'purchasing:vs_best_summary_qbe:v1:'.sha1(json_encode([
                'date' => $context->dateString(),
                'currency' => $currency,
                'threshold' => $competitiveThreshold,
                'date_from' => $dateFrom?->toDateString(),
                'date_to' => $dateTo?->toDateString(),
                'material' => $material,
                'keyword' => $keyword,
                'filters' => $page->appliedFilters,
            ], JSON_THROW_ON_ERROR));

            $summary = Cache::remember(
                $qbeSummaryKey,
                now()->addSeconds(60),
                function () use ($dateFrom, $dateTo, $currency, $context, $material, $gridRequest, $columnMap, $competitiveThreshold) {
                    $filteredSummaryQuery = GridQueryApplier::applySearchAndFilters(
                        DB::query()->fromSub(
                            $this->queryService->buildVsBestQuery($dateFrom, $dateTo, $currency, $context, $material, applyDefaultOrder: false),
                            'vs_best_rows',
                        ),
                        $gridRequest,
                        $columnMap,
                    )['query'];

                    return $this->queryService->buildVsBestSummary($filteredSummaryQuery, $competitiveThreshold);
                }
            );
        }

        $scale = $currency === 'IDR' ? 2 : 4;

        return GridResponse::fromPage(
            page: $page,
            rowMapper: function (object $row) use ($request, $returnUrl, $currency, $competitiveThreshold, $scale): array {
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

                $currentSub = implode(' · ', array_filter([
                    $this->formatPrice($row->current_price, 4).' '.($row->current_currency ?: '').'/kg',
                    $row->current_supplier ?: null,
                    $this->formatDate($row->current_submitted_at) ?? __('purchasing.copy.draft'),
                ]));
                $bestSub = implode(' · ', array_filter([
                    $row->best_price !== null ? $this->formatPrice($row->best_price, 4).' '.($row->best_currency ?: '').'/kg' : null,
                    $row->best_supplier ?: null,
                    $row->best_pr_number ?: null,
                    $this->formatDate($row->best_submitted_at),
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
                            tooltip: $currentSub !== '' ? $currentSub : null,
                            subtitle: $currentSub !== '' ? $currentSub : null,
                        ),
                        'best_price' => GridCells::text(
                            raw: $row->best_price_idr !== null ? Money::normalize((string) $row->best_price_idr, $scale) : null,
                            formatted: $this->formatAnalyticAmount($row->best_price_idr, $currency),
                            tooltip: $bestSub !== '' ? $bestSub : null,
                            subtitle: $bestSub !== '' ? $bestSub : null,
                        ),
                        'diff_per_kg' => GridCells::text(
                            raw: $row->diff_idr_per_kg !== null ? Money::normalize((string) $row->diff_idr_per_kg, $scale) : null,
                            formatted: $diffFormatted,
                            tooltip: $diffPctText !== '-' ? $diffPctText : null,
                            subtitle: $diffPctText !== '-' ? $diffPctText : null,
                        ),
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
                'filter' => false,
                'sortable' => true,
                'width' => 195,
                'minWidth' => 150,
            ],
            [
                'field' => 'current_price',
                'headerName' => __('purchasing.copy.current_price'),
                'type' => 'text',
                'filter' => 'number',
                'sortable' => true,
                'align' => 'right',
                'width' => 195,
                'minWidth' => 155,
            ],
            [
                'field' => 'best_price',
                'headerName' => __('purchasing.copy.historical_best_price'),
                'type' => 'text',
                'filter' => 'number',
                'sortable' => true,
                'align' => 'right',
                'width' => 205,
                'minWidth' => 155,
            ],
            [
                'field' => 'diff_per_kg',
                'headerName' => __('purchasing.comparison_analytics.difference_per_kg', ['currency' => $currency]),
                'type' => 'text',
                'filter' => 'number',
                'sortable' => true,
                'align' => 'right',
                'width' => 160,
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
                        GridQueryApplier::applyLike($sub, 'vs_best_rows.current_supplier', $term, boolean: 'or');
                        GridQueryApplier::applyLike($sub, 'vs_best_rows.best_supplier', $term, boolean: 'or');
                    });
                },
            ),
            GridColumn::text(
                key: 'dimensions',
                dbColumn: null,
                searchable: false,
                filterable: false,
                sortable: true,
                sortUsing: static function (QueryBuilder $q, string $dir): void {
                    $direction = strtolower($dir) === 'desc' ? 'DESC' : 'ASC';
                    $q->orderByRaw("COALESCE(vs_best_rows.shape, '') {$direction}")
                        ->orderByRaw("COALESCE(vs_best_rows.thickness, vs_best_rows.d_outer, 0) {$direction}")
                        ->orderByRaw("COALESCE(vs_best_rows.width, vs_best_rows.d_inner, 0) {$direction}")
                        ->orderByRaw("COALESCE(vs_best_rows.length, 0) {$direction}");
                },
            ),
            GridColumn::number('current_price', 'vs_best_rows.current_price_idr', searchable: false, filterable: true, sortable: true),
            GridColumn::number('best_price', 'vs_best_rows.best_price_idr', searchable: false, filterable: true, sortable: true),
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

    private function formatVsBestDimensions(object $row): string
    {
        $shape = PrItem::canonicalShape($row->shape ?? null) ?? ($row->shape ?? null);
        $fields = match ($shape) {
            PrItem::SHAPE_FLAT => ['thickness', 'width', 'length'],
            PrItem::SHAPE_ROUND => ['d_outer', 'length'],
            PrItem::SHAPE_HOLLOW => ['d_outer', 'd_inner', 'length'],
            default => [],
        };

        if ($fields === []) {
            return '<span class="tw:text-on-surface-variant">-</span>';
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
        $html = '<div class="tw:font-semibold tw:text-on-surface ui-tabular-nums">'.e($requestedText).'</div>';
        if ($shapeLabel !== '') {
            $html .= '<div class="tw:text-on-surface-variant tw:text-ui-xs">'.e($shapeLabel).'</div>';
        }

        if ($hasOffered) {
            $offeredText = implode(' × ', $offeredParts).' mm';
            if ($offeredText !== $requestedText) {
                $html .= '<div class="tw:text-on-surface-variant tw:text-ui-xs ui-tabular-nums">'
                    .e(__('purchasing.copy.offered')).' '.e($offeredText)
                    .'</div>';
            }
        }

        return $html;
    }
}
