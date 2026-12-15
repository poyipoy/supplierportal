<?php

namespace App\Http\Controllers\Purchasing;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Purchasing\Concerns\PriceComparisonSharedTrait;
use App\Models\ExchangeRate;
use App\Models\MaterialReferencePrice;
use App\Models\PrItem;
use App\Models\PurchaseRequisition;
use App\Services\Pricing\HistoricalPriceQueryService;
use App\Services\Pricing\QuotationHistoryService;
use App\Services\RegionalDisplayFormatter;
use App\Support\BusinessTime;
use App\Support\Grid\GridPageResult;
use App\Support\Grid\GridRequest;
use App\Support\Grid\GridResponse;
use App\Support\Grid\HistoricalSupportingQbe;
use App\Support\Grid\PriceComparisonLocalGrids;
use App\Support\HashidCodec;
use App\Support\Money;
use App\Support\Pricing\EvaluationContext;
use App\Support\Procurement\LogisticsTerms;
use App\Support\PurchasingNavigation;
use App\Support\ServerTabsResponse;
use App\Support\StatusHelper;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\View\View;

class HistoricalPriceComparisonController extends Controller
{
    use PriceComparisonSharedTrait;

    public const HISTORICAL_CHART_MODES = ['current_previous', 'quote_trend', 'po_history'];

    public function __construct(
        private ?HistoricalPriceQueryService $queryService = null,
        ?RegionalDisplayFormatter $regionalFormatter = null
    ) {
        $this->queryService ??= app(HistoricalPriceQueryService::class);
        $this->regionalFormatter = $regionalFormatter ?? app(RegionalDisplayFormatter::class);
    }

    /**
     * View 2: historical material pricing for one supplier across periods.
     */
    public function historical(Request $request): View|JsonResponse|RedirectResponse
    {
        if ($request->boolean('clear_pr')) {
            PurchasingNavigation::forgetComparisonPrContext();

            return redirect()->route('purchasing.comparison.historical', array_filter(['currency' => $request->query('currency')]));
        }

        if ($request->filled('pr_id')) {
            return $this->historicalForPr($request);
        }

        $isDataPayloadRequest = $request->input('view') === 'json';
        $state = $this->resolveHistoricalFilterState($request);
        $currency = $state['currency'];
        $context = $state['context'];
        $suppliers = $isDataPayloadRequest
            ? collect()
            : $this->queryService->historicalSuppliers();
        $selectedSupplierFilter = $state['selectedSupplierFilter'];
        $selectedSupplierId = $state['selectedSupplierId'];
        $periodView = $state['periodView'];
        $sortDir = $state['sortDir'];
        $range = $state['range'];
        $monthlyRangeOptions = $this->queryService->historicalRangeOptions('monthly');
        $yearlyRangeOptions = $this->queryService->historicalRangeOptions('yearly');
        $rangeOptions = $this->queryService->historicalRangeOptions($periodView);
        $categoryOptions = $state['categoryOptions'];
        $supportingFilters = $state['supportingFilters'];
        $materials = $state['materials'];
        $selectedMaterials = $state['selectedMaterials'];
        $selectedMaterial = $selectedMaterials[0] ?? null;
        $selectedMaterialName = $selectedMaterial['name'] ?? null;
        $selectedMaterialKeys = array_values(array_map(
            fn (array $m) => $m['key'] ?? HistoricalPriceQueryService::encodeMaterialKey($m['name'], $m['shape'] ?? null),
            $selectedMaterials
        ));
        $distinctSelectedShapes = collect($selectedMaterials)->pluck('shape')->filter()->unique()->values();
        $selectedShape = $distinctSelectedShapes->count() === 1 ? $distinctSelectedShapes->first() : null;
        $keyDimension = $state['keyDimension'];

        $chartData = null;
        $tableData = collect();
        $tablePagination = null;
        $summary = [
            'average_change_pct' => null,
            'total_change_pct' => null,
            'weighted_average' => null,
            'best' => null,
            'highest' => null,
            'line_count' => 0,
            'po_count' => 0,
            'total_kg' => '0.0000',
            'excluded' => ['lines' => 0, 'kg' => '0.0000', 'currencies' => []],
            'is_multi' => count($selectedMaterials) > 1,
            'per_material' => [],
        ];

        if ($selectedMaterials !== []) {
            [$chartData, $tableData, $tablePagination, $summary] = $this->queryService->buildMultiHistoricalData(
                $selectedMaterials,
                $state['baseFilter'],
                $periodView,
                $currency,
                $context,
                max(1, $request->integer('history_page', 1))
            );
        }

        $evaluation = $this->evaluationMeta($currency, $context, true);
        $selectedRefRuleId = HashidCodec::decode((string) $request->query('ref_rule', ''));
        $companyReferenceBenchmarks = $this->queryService->buildCompanyWideReferenceBenchmarks(
            $selectedMaterials,
            $currency,
            $keyDimension,
            $selectedRefRuleId,
        );
        // Built only for the page and for include_grid=1, so the bare JSON contract (tableData rows included) stays as it was.
        $buildHistoricalGrids = function () use ($tableData, $companyReferenceBenchmarks, $periodView, $currency, $summary, $categoryOptions): array {
            // Company Ref. / Δ vs Ref. grid columns read the same benchmark the References dialog shows.
            $referencedRows = HistoricalPriceQueryService::attachCompanyReference($tableData, $companyReferenceBenchmarks);
            $supportingGrid = $periodView === 'yearly'
                ? PriceComparisonLocalGrids::historicalYearly($referencedRows, $currency, $this->regionalFormatter)
                : PriceComparisonLocalGrids::historicalMonthly($referencedRows, $currency, $this->regionalFormatter);

            return [
                'supporting' => [
                    ...$supportingGrid,
                    'columns' => PriceComparisonLocalGrids::historicalSupportingColumns($currency, $periodView, $this->regionalFormatter, $categoryOptions->all()),
                ],
                'summary' => PriceComparisonLocalGrids::historicalPerMaterialSummary($summary['per_material'] ?? [], $currency, $this->regionalFormatter),
            ];
        };

        $payload = [
            'chartData' => $chartData,
            'tableData' => $tableData->values(),
            'summary' => $summary,
            'pagination' => $tablePagination,
            'periodView' => $periodView,
            'range' => $range,
            'rangeOptions' => $rangeOptions,
            'materialName' => $selectedMaterialName,
            'shape' => $selectedShape,
            'keyOptions' => $selectedMaterial['key_options'] ?? [],
            'supplierName' => $selectedSupplierFilter?->displayName ?? '',
            'currency' => $currency,
            'evaluation' => $evaluation,
            'keyDimension' => $keyDimension,
        ];

        if ($isDataPayloadRequest) {
            if ($request->boolean('include_reference')) {
                $payload['companyReferenceBenchmarks'] = $companyReferenceBenchmarks;
                $payload['companyReferenceHtml'] = self::companyReferenceItemsHtml(
                    is_array($companyReferenceBenchmarks['items'] ?? null) ? $companyReferenceBenchmarks['items'] : [],
                    $currency,
                    false,
                );
            }
            // Opt-in like include_reference: the bare JSON contract keeps its 14 keys.
            if ($request->boolean('include_grid')) {
                $historicalGrids = $buildHistoricalGrids();
                $payload['tableGrid'] = [
                    'periodView' => $periodView === 'yearly' ? 'yearly' : 'monthly',
                    'rows' => $historicalGrids['supporting']['rows'],
                    'total' => $historicalGrids['supporting']['total'],
                    'truncated' => $historicalGrids['supporting']['truncated'],
                ];
                $payload['summaryGrid'] = [
                    'rows' => $historicalGrids['summary']['rows'],
                    'total' => $historicalGrids['summary']['total'],
                    'truncated' => $historicalGrids['summary']['truncated'],
                ];
            }

            return response()->json($payload);
        }

        $historicalGrids = $buildHistoricalGrids();
        $materials = $materials->map(fn (array $material) => HistoricalPriceQueryService::historicalMaterialOption($material))->values();
        $sourceCurrencyOptions = array_map(
            static fn (string $code): array => ['value' => $code, 'label' => $code],
            ExchangeRate::CURRENCIES
        );
        $activeSupportingFilterCount = HistoricalPriceQueryService::countActiveSupportingFilters($supportingFilters);
        $viewData = compact(
            'suppliers',
            'materials',
            'chartData',
            'tableData',
            'summary',
            'tablePagination',
            'selectedSupplierId',
            'selectedMaterialName',
            'selectedMaterials',
            'selectedMaterialKeys',
            'selectedShape',
            'periodView',
            'sortDir',
            'range',
            'rangeOptions',
            'monthlyRangeOptions',
            'yearlyRangeOptions',
            'payload',
            'currency',
            'evaluation',
            'keyDimension',
            'categoryOptions',
            'sourceCurrencyOptions',
            'supportingFilters',
            'activeSupportingFilterCount',
            'companyReferenceBenchmarks',
            'historicalGrids',
        );

        if (ServerTabsResponse::wants($request) || $request->ajax()) {
            return ServerTabsResponse::make(
                view('purchasing.comparison._historical_content', $viewData)->render(),
                'historical',
                $request,
            );
        }

        return view('purchasing.comparison.historical', $viewData);
    }

    /**
     * Records-window feed (`mode=records`) for the Supporting Data grid. It reuses the page's own JSON pipeline,
     * so filters, supplier scope, annual rates, change % order and Company Ref. stay identical; the window's
     * offset is mapped onto the service's fixed server pages. Filter Row criteria are translated to the
     * pipeline's supporting filter parameters ({@see HistoricalSupportingQbe}) and narrow these rows only:
     * the page's chart and KPIs are loaded by their own request.
     */
    public function historicalSupportingGridData(Request $request): GridResponse
    {
        $gridRequest = GridRequest::fromHttpRequest($request, HistoricalPriceQueryService::HISTORICAL_TABLE_PER_PAGE);
        $startRow = $gridRequest->offset();
        $endRow = $startRow + $gridRequest->limit();
        $periodView = $request->input('period_view', 'monthly') === 'yearly' ? 'yearly' : 'monthly';
        $filterRowParams = HistoricalSupportingQbe::toRequestParams(
            $gridRequest->filters,
            $periodView,
        );

        $effectiveParams = array_merge(
            $request->except([
                'mode', 'page', 'per_page', 'start_row', 'end_row', 'sort', 'filters', 'search', 'pr_id', 'clear_pr',
                'categories', 'doc_search', 'pr_search', 'po_search', 'source_currencies',
                'start_date', 'end_date', 'price_min', 'price_max', 'change_direction',
            ]),
            $filterRowParams,
        );

        if ($periodView === 'yearly') {
            $inner = Request::create($request->url(), 'GET', array_merge(
                $effectiveParams,
                ['view' => 'json', 'include_grid' => '1', 'history_page' => 1],
            ));
            $inner->setUserResolver($request->getUserResolver());
            $response = $this->historical($inner);
            $payload = $response instanceof JsonResponse ? (array) $response->getData(true) : [];
            $rows = $payload['tableGrid']['rows'] ?? [];
            $total = count($rows);
            $windowRows = array_slice($rows, $startRow, $endRow - $startRow);
        } else {
            $effectiveRequest = Request::create($request->url(), 'GET', $effectiveParams);
            $effectiveRequest->setUserResolver($request->getUserResolver());
            $state = $this->resolveHistoricalFilterState($effectiveRequest);

            if ($state['selectedMaterials'] === []) {
                $total = 0;
                $windowRows = [];
            } else {
                $window = $this->queryService->buildMonthlySupportingWindow(
                    $state['selectedMaterials'],
                    $state['baseFilter'],
                    $state['currency'],
                    $state['context'],
                    $startRow,
                    $endRow - $startRow,
                );
                $total = $window['total'];

                if ($window['rows']->isEmpty()) {
                    $windowRows = [];
                } else {
                    $selectedRefRuleId = HashidCodec::decode((string) $effectiveRequest->query('ref_rule', ''));
                    $companyReferenceBenchmarks = $this->queryService->buildCompanyWideReferenceBenchmarks(
                        $state['selectedMaterials'],
                        $state['currency'],
                        $state['keyDimension'],
                        $selectedRefRuleId,
                    );
                    $referencedRows = HistoricalPriceQueryService::attachCompanyReference(
                        $window['rows'],
                        $companyReferenceBenchmarks,
                    );
                    $windowRows = PriceComparisonLocalGrids::historicalMonthly(
                        $referencedRows,
                        $state['currency'],
                        $this->regionalFormatter,
                    )['rows'];
                }
            }
        }

        // Row ids must be unique across windows; the local builders number rows per server page.
        $windowRows = array_map(
            static fn (array $row, int $index): array => ['id' => 'hist-r-'.($startRow + $index)] + $row,
            $windowRows,
            array_keys($windowRows),
        );

        return new GridResponse(
            page: new GridPageResult(collect($windowRows), $total, $gridRequest),
            rows: $windowRows,
        );
    }

    /**
     * Resolve shared Historical mode filter inputs so page rendering and grid slicing never diverge.
     *
     * @return array<string, mixed>
     */
    private function resolveHistoricalFilterState(Request $request): array
    {
        $currency = $this->analysisCurrency($request);
        $context = EvaluationContext::current();
        $selectedSupplierValue = $request->query('supplier_id', $request->query('supplier'));
        $selectedSupplierFilter = $this->resolveHistoricalSupplierQuery($selectedSupplierValue);
        $selectedSupplierId = $selectedSupplierFilter?->token;
        $selectedSupplierKey = $selectedSupplierFilter?->userId;
        $periodView = $request->input('period_view', 'monthly') === 'yearly' ? 'yearly' : 'monthly';
        $sortDir = HistoricalPriceQueryService::normalizeSortDirection($request->input('sort_dir'));
        $range = $this->queryService->normalizeHistoricalRange($periodView, $request->input('range'));
        $categoryOptions = $this->queryService->activeCategoryOptions();
        $supportingFilters = $this->queryService->extractSupportingFilters($request, $categoryOptions);
        $hasExplicitDateRange = $supportingFilters['start_date'] !== null || $supportingFilters['end_date'] !== null;
        $dateFrom = $hasExplicitDateRange
            ? ($supportingFilters['start_date'] !== null ? BusinessTime::parseDate($supportingFilters['start_date'])->startOfDay() : null)
            : $this->queryService->dateFromRange($range);
        $dateTo = $supportingFilters['end_date'] !== null
            ? BusinessTime::parseDate($supportingFilters['end_date'])->endOfDay()
            : null;
        $materials = $this->queryService->historicalMaterialsForSupplier($selectedSupplierFilter);
        $selectedMaterials = $this->queryService->selectHistoricalMaterials($materials, $request);
        $keyDimension = $this->queryService->keyDimensionRangeForMaterials($request, $selectedMaterials);

        return [
            'currency' => $currency,
            'context' => $context,
            'selectedSupplierFilter' => $selectedSupplierFilter,
            'selectedSupplierId' => $selectedSupplierId,
            'selectedSupplierKey' => $selectedSupplierKey,
            'periodView' => $periodView,
            'sortDir' => $sortDir,
            'range' => $range,
            'categoryOptions' => $categoryOptions,
            'supportingFilters' => $supportingFilters,
            'materials' => $materials,
            'selectedMaterials' => $selectedMaterials,
            'keyDimension' => $keyDimension,
            'baseFilter' => [
                'key_min' => $keyDimension['min'],
                'key_max' => $keyDimension['max'],
                'supplier_filter' => $selectedSupplierFilter,
                'supplier_id' => $selectedSupplierKey,
                'date_from' => $dateFrom,
                'date_to' => $dateTo,
                'category_ranges' => $supportingFilters['category_ranges'],
                'source_currencies' => $supportingFilters['source_currencies'],
                'document_search' => $supportingFilters['doc_search'],
                'pr_search' => $supportingFilters['pr_search'],
                'po_search' => $supportingFilters['po_search'],
                'price_min' => $supportingFilters['price_min'],
                'price_max' => $supportingFilters['price_max'],
                'change_direction' => $supportingFilters['change_direction'],
                'sort_direction' => $sortDir,
            ],
        ];
    }

    /**
     * Server-rendered Company-Wide Reference items (KPIs plus yearly and PO-source
     * AG Grids) so client refreshes render the same grids as the initial page.
     *
     * @param  array<int, array<string, mixed>>  $items
     */
    private static function companyReferenceItemsHtml(array $items, string $currency, bool $prMode): string
    {
        if ($items === []) {
            return '';
        }

        return view('purchasing.comparison._company_reference_items', [
            'itemsList' => array_values($items),
            'currency' => $currency,
            'prMode' => $prMode,
            'regionalFormatter' => app(RegionalDisplayFormatter::class),
        ])->render();
    }

    public function historicalMaterials(Request $request)
    {
        $supplierValue = $request->query('supplier_id', $request->query('supplier'));
        $supplierFilter = $this->resolveHistoricalSupplierQuery($supplierValue);

        return response()->json([
            'materials' => $this->queryService->historicalMaterialsForSupplier($supplierFilter)
                ->map(fn (array $material) => HistoricalPriceQueryService::historicalMaterialOption($material))
                ->values(),
        ]);
    }

    public function historicalForPr(Request $request): View|JsonResponse
    {
        $pr = $this->resolveHashedQueryModel(PurchaseRequisition::class, $request->query('pr_id'));
        $currency = $this->analysisCurrency($request);
        $context = EvaluationContext::current();
        $service = app(QuotationHistoryService::class);
        $history = $service->forPr($pr, null, $currency);
        $items = $history['items'];
        $notices = [];

        $selectedSupplier = $this->resolveSupplierQuery($request->query('supplier_id'));
        if ($selectedSupplier !== null && ! in_array($selectedSupplier->id, array_column($history['suppliers'], 'id'), true)) {
            $notices[] = __('purchasing.quotation_history.notice_supplier_ignored');
            $selectedSupplier = null;
        }
        if ($selectedSupplier !== null) {
            $history['rows'] = array_values(array_filter($history['rows'], fn (array $row) => $row['supplier']['id'] === $selectedSupplier->id));
        }

        $chartItem = null;
        if ($request->filled('pr_item')) {
            $itemId = HashidCodec::decode((string) $request->query('pr_item'));
            $chartItem = $itemId === null ? null : $items->firstWhere('id', $itemId);
            abort_unless($chartItem instanceof PrItem, 404);
        }
        $focusName = trim((string) $request->query('material_name', ''));
        if ($chartItem === null && $focusName !== '') {
            $focusShape = trim((string) $request->query('shape', ''));
            $chartItem = $items->first(fn (PrItem $item) => mb_strtolower((string) $item->material_name) === mb_strtolower($focusName)
                && mb_strtolower((string) $item->shape) === mb_strtolower($focusShape));
            if ($chartItem === null) {
                $notices[] = __('purchasing.quotation_history.notice_material_not_in_pr');
            }
        }
        $chartItem ??= $items->first();
        $chartMode = in_array($request->query('chart'), self::HISTORICAL_CHART_MODES, true) ? $request->query('chart') : 'current_previous';
        $returnUrl = route('purchasing.comparison.historical', $request->except(['view', 'history', '_', PurchasingNavigation::RETURN_URL_KEY]));

        if ($request->input('view') === 'json' && $request->boolean('history')) {
            return $this->historicalDrawerResponse($request, $service, $history, $items, $returnUrl);
        }

        $charts = $chartItem === null ? null : $this->presentHistoricalCharts($service->charts($history, $chartItem));
        $poHistory = $chartItem === null ? null : $this->prItemPurchaseHistory($chartItem, $currency, $context);
        $companyReferenceBenchmark = $chartItem === null
            ? null
            : $this->queryService->buildCompanyWideReferenceBenchmarkForPrItem($chartItem, $currency);
        $rows = array_map(fn (array $row) => $this->presentHistoryRow($row, $returnUrl), $history['rows']);
        $quotationHistory = [
            'pr' => ['hash' => $pr->getRouteKey(), 'number' => $pr->pr_number, 'incoterm' => $pr->incoterm, 'port_of_discharge' => $pr->port_of_discharge],
            'chart_item' => $chartItem === null ? null : $this->presentHistoryItem($chartItem),
            'chart' => $chartMode,
            'rows' => $rows,
            'charts' => $charts,
            'notices' => $notices,
        ];
        $evaluation = $this->evaluationMeta($currency, $context, true);

        if ($request->input('view') === 'json') {
            return response()->json([
                'quotationHistory' => $quotationHistory,
                'poHistory' => $poHistory,
                'companyReferenceBenchmark' => $companyReferenceBenchmark,
                'companyReferenceHtml' => self::companyReferenceItemsHtml(
                    $companyReferenceBenchmark === null ? [] : [$companyReferenceBenchmark],
                    $currency,
                    true,
                ),
                'currency' => $currency,
                'evaluation' => $evaluation,
            ]);
        }

        $viewData = [
            'prMode' => true,
            'pr' => $pr,
            'quotationHistory' => $quotationHistory,
            'historyGroups' => $items->map(fn (PrItem $item) => [
                'item' => $this->presentHistoryItem($item),
                'rows' => array_values(array_filter($rows, fn (array $row) => $row['pr_item_hash'] === HashidCodec::encode($item->id))),
            ])->filter(fn (array $group) => $group['rows'] !== [])->values()->all(),
            'poHistory' => $poHistory,
            'companyReferenceBenchmark' => $companyReferenceBenchmark,
            'currency' => $currency,
            'evaluation' => $evaluation,
            'returnUrl' => $returnUrl,
            'interSupplierUrl' => route('purchasing.comparison.inter-supplier', array_filter(['pr_id' => $pr->getRouteKey(), 'currency' => $request->query('currency')])),
            'clearPrUrl' => route('purchasing.comparison.historical', array_filter(['currency' => $request->query('currency'), 'clear_pr' => 1])),
            'historyItems' => $items->map(fn (PrItem $item) => $this->presentHistoryItem($item))->values()->all(),
            'regionalFormatter' => $this->regionalFormatter,
        ];

        if (ServerTabsResponse::wants($request) || $request->ajax()) {
            return ServerTabsResponse::make(
                view('purchasing.comparison._historical_content', $viewData)->render(),
                'historical',
                $request,
            );
        }

        return view('purchasing.comparison.historical', $viewData);
    }

    public function historicalDrawerResponse(Request $request, QuotationHistoryService $service, array $history, Collection $items, string $returnUrl): JsonResponse
    {
        $itemId = HashidCodec::decode((string) $request->query('pr_item', ''));
        $item = $itemId === null ? null : $items->firstWhere('id', $itemId);
        $supplier = $this->resolveSupplierQuery($request->query('supplier_id'));
        abort_unless($item instanceof PrItem && $supplier !== null && in_array($supplier->id, array_column($history['suppliers'], 'id'), true), 404);

        $drawer = $service->drawer($history, $item, $supplier->id);

        $price = fn (string $currency, ?string $value) => $value === null ? __('purchasing.comparison_analytics.rate_unavailable') : $currency.' '.$this->formatPrice($value, 4);
        $keyLabel = fn (?array $key) => $key === null ? null : PrItem::dimensionLabel($key['field']).' '.$key['value'];
        $current = $drawer['current'];
        $summary = $drawer['summary'];

        return response()->json([
            'total' => $drawer['total'],
            'comparable_total' => $drawer['comparable_total'],
            'other_total' => $drawer['other_total'],
            'pinned' => $drawer['pinned'],
            'current' => $current === null ? null : [
                'price' => $price($current['analysis_currency'], $current['analysis_price']),
                'original' => $price($current['currency'], $current['price_per_kg']),
                'rate' => $this->annualFxDisplay($current['annual_fx']),
                'date' => $this->formatUtcDate($current['ts']),
                'spec' => PrItem::formatDimensionLabel($current['shape'], $current['requested_spec']),
                'key' => $keyLabel($current['key_dimension']),
            ],
            'summary' => $summary === null ? null : [
                'count' => $summary['count'],
                'lowest' => $price($summary['currency'], $summary['lowest']['price_per_kg']),
                'lowest_date' => $this->formatUtcDate($summary['lowest']['ts']),
                'highest' => $price($summary['currency'], $summary['highest']['price_per_kg']),
                'highest_date' => $this->formatUtcDate($summary['highest']['ts']),
            ],
            'records' => array_map(fn (array $record) => [
                'pr_number' => $record['pr_number'] ?? '-',
                'po_number' => $record['po_number'] ?? '-',
                'date' => $this->formatUtcDate($record['ts']),
                'status' => $record['status'],
                'status_label' => StatusHelper::quotationLabel($record['status']),
                'selected' => $record['selected'],
                'spec_equal' => $record['spec_equal'],
                'key' => $keyLabel($record['key_dimension']),
                'price' => $price($record['analysis_currency'], $record['analysis_price']),
                'original' => $price($record['currency'], $record['price_per_kg']),
                'rate' => $this->annualFxDisplay($record['annual_fx']),
                'diff_pct' => $record['diff_pct'],
                'diff_display' => $record['diff_pct'] === null ? null : $this->formatPercent((float) Money::normalize($record['diff_pct'], 2)),
                'diff_converted' => $record['diff_converted'],
                'basis_note' => $record['basis_differs'] ? implode(' · ', array_filter([
                    $record['incoterm'],
                    $record['port_of_discharge'] === null ? null : LogisticsTerms::portLabel($record['port_of_discharge']),
                ])) : null,
                'detail_url' => $this->routeWithReturn('purchasing.quotations.show', $record['quotation_hash'], $returnUrl),
            ], $drawer['records']),
        ]);
    }

    public function prItemPurchaseHistory(PrItem $item, string $currency, EvaluationContext $context): array
    {
        $field = MaterialReferencePrice::DIMENSION_FIELD_BY_SHAPE[$item->shape] ?? null;
        $key = $field !== null && $item->{$field} !== null ? Money::normalize((string) $item->{$field}, 4) : null;
        [$chartData, , , $summary] = $this->queryService->buildHistoricalData([
            'material_master_id' => $item->material_master_id,
            'material_name' => $item->material_name,
            'shape' => $item->shape,
            'shape_is_null' => $item->shape === null,
            'key_min' => $key,
            'key_max' => $key,
        ], 'monthly', $currency, $context, 1);

        return ['chartData' => $chartData, 'summary' => $summary, 'currency' => $currency];
    }

    public function presentHistoryItem(PrItem $item): array
    {
        return [
            'hash' => HashidCodec::encode($item->id),
            'material' => $item->material_name,
            'shape' => $item->shape,
            'spec' => $item->dimension_label,
            'label' => trim($item->material_name.' '.($item->shape ? '('.$item->shape.')' : '').' '.$item->dimension_label),
        ];
    }

    public function presentHistoryRow(array $row, string $returnUrl): array
    {
        $side = function (?array $side) use ($returnUrl): ?array {
            if ($side === null) {
                return null;
            }

            return [
                'quotation_hash' => $side['quotation_hash'],
                'pr_number' => $side['pr_number'],
                'po_number' => $side['po_number'] ?? null,
                'status' => $side['status'],
                'status_label' => StatusHelper::quotationLabel($side['status']),
                'price_per_kg' => $side['price_per_kg'],
                'currency' => $side['currency'],
                'price_display' => array_key_exists('analysis_price', $side)
                    ? ($side['analysis_price'] === null ? __('purchasing.comparison_analytics.rate_unavailable') : $side['analysis_currency'].' '.$this->formatPrice($side['analysis_price'], 4))
                    : $side['currency'].' '.$this->formatPrice($side['price_per_kg'], 4),
                'original_display' => $side['currency'].' '.$this->formatPrice($side['price_per_kg'], 4),
                'rate_display' => isset($side['annual_fx']) ? $this->annualFxDisplay($side['annual_fx']) : null,
                'date_display' => $this->formatUtcDate($side['ts']),
                'spec' => $side['spec'],
                'spec_display' => $this->specLabel($side['spec']),
                'as_requested' => in_array('as_requested', array_column($side['spec']['fields'], 'source'), true),
                'incoterm' => $side['incoterm'],
                'port_of_discharge' => $side['port_of_discharge'],
                'weight_basis' => $side['weight_basis'],
                'detail_url' => $this->routeWithReturn('purchasing.quotations.show', $side['quotation_hash'], $returnUrl),
            ];
        };
        $comparison = $row['comparison'];
        $priced = in_array($row['status'], QuotationHistoryService::PRICED, true);

        return [
            'pr_item_hash' => $row['pr_item_hash'],
            'supplier' => ['hash' => $row['supplier']['hash'], 'name' => $row['supplier']['name']],
            'status' => $row['status'],
            'status_label' => StatusHelper::quotationHistoryLabel($row['status']),
            'status_tone' => StatusHelper::quotationHistoryTone($row['status']),
            'indicative' => $row['indicative'],
            'unverified_fields' => $row['unverified_fields'],
            'unverified_display' => implode(', ', array_unique(array_map(fn (array $field) => __('purchasing.quotation_history.basis_field_'.$field['field']), $row['unverified_fields']))),
            'sources' => array_map(fn (array $source) => $source + [
                'price_display' => $source['price_per_kg'] === null ? '-' : $source['currency'].' '.$this->formatPrice($source['price_per_kg'], 4),
                'date_display' => $this->formatUtcDate($source['ts']),
                'detail_url' => $this->routeWithReturn('purchasing.quotations.show', $source['quotation_hash'], $returnUrl),
            ], $row['sources']),
            'current' => $side($row['current']),
            'previous' => $side($row['previous']),
            'reference_only' => $row['reference_only'],
            'spec_diff' => array_map(fn (array $diff) => $diff + ['label' => PrItem::dimensionLabel($diff['field'])], $row['spec_diff']),
            'spec_diff_display' => implode(', ', array_map(fn (array $diff) => PrItem::dimensionLabel($diff['field']), $row['spec_diff'])),
            'key_dimension_display' => $row['key_dimension'] === null ? null : PrItem::dimensionLabel($row['key_dimension']['field']).' '.$row['key_dimension']['value'],
            'basis' => $row['basis'],
            'comparison' => $comparison,
            'notes' => $row['notes'],
            'diff' => $row['diff'],
            'diff_pct' => $row['diff_pct'],
            'diff_display' => $priced ? $this->signedAmount($row['diff'], $comparison['currency']) : null,
            'diff_pct_display' => $priced ? $this->formatPercent((float) Money::normalize($row['diff_pct'], 2)) : null,
            'direction' => $priced ? (bccomp($row['diff'], '0', 4) ?: bccomp($row['diff_pct'], '0', 4)) : null,
            'fx_note' => $priced && $comparison['method'] === 'idr_conversion',
            'history_count' => $row['history_count'],
            'comparable_count' => $row['comparable_count'],
        ];
    }

    public function presentHistoricalCharts(array $charts): array
    {
        $tooltip = fn (?array $meta) => $meta === null ? null : [
            'original' => $meta['currency'].' '.$this->formatPrice($meta['native'], 4),
            'method' => $meta['method'],
            'rate' => isset($meta['annual_fx']) ? $this->annualFxDisplay($meta['annual_fx']) : ($meta['rate_to_idr'] === null ? null : __('purchasing.quotation_history.fx_snapshot', ['rate' => $this->formatPrice($meta['rate_to_idr'], 4), 'date' => $this->formatPlainDate($meta['valid_from'])])),
            'pr_number' => $meta['pr_number'],
            'date' => $this->formatUtcDate($meta['ts']),
            'status' => StatusHelper::quotationLabel($meta['status']),
            'indicative' => $meta['indicative'],
        ];
        $reason = fn (string $code) => __('purchasing.quotation_history.chart_reason_'.$code);

        $currentPrevious = $charts['current_previous'];
        $currentPrevious['tooltips'] = [
            'current' => array_map($tooltip, $currentPrevious['meta']['current']),
            'previous' => array_map($tooltip, $currentPrevious['meta']['previous']),
        ];
        unset($currentPrevious['meta']);
        $currentPrevious['excluded'] = array_map(fn (array $entry) => $entry + ['reason_label' => $reason($entry['reason'])], $currentPrevious['excluded']);
        $currentPrevious['axis_label'] = $currentPrevious['basis'].'/kg · '.__('annual_rates.basis');

        $trend = $charts['quote_trend'];
        $trend['series'] = array_map(fn (array $series) => [
            'supplier' => $series['supplier'],
            'points' => array_map(fn (array $point) => ['x' => $point['x'], 'y' => $point['y'], 'tooltip' => $tooltip($point)], $series['points']),
        ], $trend['series']);
        $trend['excluded'] = array_map(fn (array $entry) => $entry + ['reason_label' => trans_choice('purchasing.quotation_history.trend_reason_'.$entry['reason'], $entry['count'], ['count' => $entry['count']])], $trend['excluded']);
        $trend['axis_label'] = $trend['basis'].'/kg · '.__('annual_rates.basis');

        return ['current_previous' => $currentPrevious, 'quote_trend' => $trend];
    }

    public function chartBasisLabel(string $basis, bool $converted): string
    {
        return $converted
            ? __('purchasing.quotation_history.basis_idr_converted')
            : __('purchasing.quotation_history.basis_native', ['currency' => $basis]);
    }

    public function specLabel(array $spec): string
    {
        $parts = [];
        foreach ($spec['fields'] as $field => $value) {
            $display = $value['kind'] === 'range'
                ? $this->formatNumber($value['min'], 4).'-'.$this->formatNumber($value['max'], 4)
                : $this->formatNumber($value['value'], 4);
            $parts[] = PrItem::dimensionLabel($field).' '.$display.($value['source'] === 'as_requested' ? ' ('.__('purchasing.quotation_history.as_requested').')' : '');
        }

        return $parts === [] ? '-' : implode(', ', $parts);
    }

    public function weightBasisLabel(?string $source): string
    {
        return match ($source) {
            'auto' => __('purchasing.quotation_history.weight_basis_auto'),
            'estimated' => __('purchasing.quotation_history.weight_basis_estimated'),
            default => __('purchasing.quotation_history.not_recorded'),
        };
    }
}
