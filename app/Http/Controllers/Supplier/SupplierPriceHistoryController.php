<?php

namespace App\Http\Controllers\Supplier;

use App\Exports\SupplierPriceHistoryExport;
use App\Http\Controllers\Controller;
use App\Http\Requests\Export\AdvancedExportRequest;
use App\Models\ExchangeRate;
use App\Models\ExportJob;
use App\Models\PrItem;
use App\Services\RegionalDisplayFormatter;
use App\Services\UserPreferenceService;
use App\Support\BusinessTime;
use App\Support\ExportConfirmation;
use App\Support\ExportDispatcher;
use App\Support\Grid\GridAction;
use App\Support\Grid\GridCells;
use App\Support\Grid\GridColumn;
use App\Support\Grid\GridColumnMap;
use App\Support\Grid\GridQueryApplier;
use App\Support\Grid\GridRequest;
use App\Support\Grid\GridResponse;
use App\Support\Grid\TableViewRegistry;
use App\Support\Money;
use App\Support\NumberFormat;
use App\Support\PortalPath;
use App\Support\SupplierPriceHistoryBuilder;
use App\Support\Ui\RowAction;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Yajra\DataTables\Facades\DataTables;

class SupplierPriceHistoryController extends Controller
{
    public function __construct(private readonly SupplierPriceHistoryBuilder $historyBuilder) {}

    /**
     * Sub-view 1: display the supplier's material summary.
     */
    public function index(Request $request, UserPreferenceService $preferences)
    {
        $supplierId = auth()->id();
        $stats = $this->getOverviewStats($supplierId);

        if ($request->ajax()) {
            return $this->getOverviewData($request, $supplierId);
        }

        $userPrefs = $request->user() ? $preferences->for($request->user()) : [];
        $pageSize = (int) ($userPrefs['page_size'] ?? GridRequest::DEFAULT_PAGE_SIZE);
        $tableViewPayload = TableViewRegistry::ssrPayload($request->user(), 'supplier.price_history', $request);
        $gridColumns = $this->gridColumnDefinitions();

        return view('supplier.price-history.index', compact('stats', 'pageSize', 'tableViewPayload', 'gridColumns'));
    }

    /**
     * Structured, typed, zero-raw-HTML AG Grid endpoint (opt-in InfiniteRowModel) for Supplier Price History.
     * STRICT ISOLATION: scoped to `quotations.supplier_id = auth()->id()` AND `purchase_orders.supplier_id = auth()->id()`.
     */
    public function gridData(Request $request, RegionalDisplayFormatter $regionalFormatter): GridResponse
    {
        $supplierId = (int) auth()->id();
        $gridRequest = GridRequest::fromHttpRequest($request);

        $page = GridQueryApplier::apply(
            query: $this->buildOverviewQuery($supplierId),
            request: $gridRequest,
            columns: $this->gridColumnMap(),
            defaultOrder: static function (QueryBuilder $q): void {
                $q->orderBy('overview_rows.material_name', 'asc')
                    ->orderBy('overview_rows.currency', 'asc');
            },
            tieBreaker: static function (QueryBuilder $q): void {
                $q->orderBy('overview_rows.material_name', 'asc')
                    ->orderBy('overview_rows.currency', 'asc');
            },
        );

        return GridResponse::fromPage(
            page: $page,
            rowMapper: function (object $row) use ($request, $regionalFormatter): array {
                $historicalUrl = PortalPath::routePath('supplier.price-history.historical', [
                    'material_name' => $row->material_name,
                    'currency' => $row->currency,
                ], $request);

                $latest = $row->latest_price ?? 0;
                $min = $row->min_price ?? 0;
                $max = $row->max_price ?? 0;
                $latestRaw = Money::normalize((string) $latest, 4);
                $pricePrimary = NumberFormat::maxDecimals($latest).' '.$row->currency.'/Kg';
                $priceSub = 'Min: '.NumberFormat::maxDecimals($min).' | Max: '.NumberFormat::maxDecimals($max);

                $status = (string) ($row->latest_status ?? '');
                $statusTone = match ($status) {
                    'submitted' => 'info',
                    'accepted' => 'success',
                    'rejected' => 'error',
                    default => 'neutral',
                };

                $submittedDate = $row->last_submitted_at ? BusinessTime::toBusiness($row->last_submitted_at) : null;

                return GridResponse::row(
                    id: sha1($row->material_name.'|'.$row->currency),
                    cells: [
                        'material_name' => GridCells::link(
                            (string) $row->material_name,
                            $historicalUrl,
                            (string) $row->material_name,
                        ),
                        'currency' => GridCells::status((string) $row->currency, (string) $row->currency, 'neutral'),
                        'total_quotations' => GridCells::number((int) $row->total_quotations, (string) ((int) $row->total_quotations), 0),
                        'latest_price' => GridCells::text(
                            raw: $latestRaw,
                            formatted: $pricePrimary,
                            tooltip: $priceSub,
                            subtitle: $priceSub,
                        ),
                        'last_submitted_at' => GridCells::date(
                            $submittedDate?->toDateString(),
                            $submittedDate ? $regionalFormatter->date($submittedDate, 'human') : '—',
                        ),
                        'latest_status' => GridCells::status(
                            $status,
                            $this->historyBuilder->statusLabel($status),
                            $statusTone,
                        ),
                    ],
                    actions: [
                        GridAction::make(
                            key: 'detail',
                            label: __('common.actions.details'),
                            url: $historicalUrl,
                            method: 'GET',
                            primary: true,
                            tone: 'primary',
                            icon: 'trending-up',
                        ),
                    ],
                );
            },
        );
    }

    /**
     * Sub-view 2: price-history chart and table by material.
     */
    public function historical(Request $request)
    {
        $supplierId = auth()->id();
        $selectedMaterialName = $request->input('material_name');
        $periodView = $request->input('period_view', 'monthly') === 'yearly' ? 'yearly' : 'monthly';
        $range = $this->historyBuilder->normalizeRange($periodView, $request->input('range'));
        $monthlyRangeOptions = $this->historyBuilder->rangeOptions('monthly');
        $yearlyRangeOptions = $this->historyBuilder->rangeOptions('yearly');
        $rangeOptions = $this->historyBuilder->rangeOptions($periodView);
        $dateFrom = $this->historyBuilder->dateFromRange($range);

        $materials = $this->getSupplierMaterials($supplierId);

        if ($selectedMaterialName && ! $materials->pluck('name')->contains($selectedMaterialName)) {
            $selectedMaterialName = null;
        }

        $chartData = null;
        $tableData = collect();
        $summary = [
            'average_change_pct' => null,
            'total_change_pct' => null,
        ];

        $dimensionFilters = $this->dimensionFilters($request);
        $currencyOptions = collect();
        $selectedCurrency = null;

        if ($selectedMaterialName) {
            $currencyOptions = $this->historyBuilder->availableCurrencies(
                (int) $supplierId,
                $selectedMaterialName,
                $dimensionFilters,
            );
            $requestedCurrency = strtoupper(trim((string) $request->input('currency')));
            $selectedCurrency = $currencyOptions->contains($requestedCurrency)
                ? $requestedCurrency
                : $currencyOptions->first();

            [$chartData, $tableData] = $this->historyBuilder->build(
                (int) $supplierId,
                $selectedMaterialName,
                $periodView,
                $dateFrom,
                $dimensionFilters,
                $selectedCurrency,
            );

            if ($tableData->isEmpty()) {
                $chartData = null;
            } else {
                $summary = $this->buildHistorycalSummary($tableData);
            }
        }

        $payload = [
            'chartData' => $chartData,
            'tableData' => $tableData->values(),
            'summary' => $summary,
            'periodView' => $periodView,
            'range' => $range,
            'rangeOptions' => $rangeOptions,
            'materialName' => $selectedMaterialName,
            'currency' => $selectedCurrency,
            'currencyOptions' => $currencyOptions->values(),
        ];

        if ($request->ajax() && ($request->wantsJson() || $request->input('view') === 'json')) {
            return response()->json($payload);
        }

        return view('supplier.price-history.historical', compact(
            'materials',
            'chartData',
            'tableData',
            'summary',
            'selectedMaterialName',
            'periodView',
            'range',
            'rangeOptions',
            'monthlyRangeOptions',
            'yearlyRangeOptions',
            'currencyOptions',
            'selectedCurrency',
            'payload',
        ));
    }

    public function materials()
    {
        return response()->json([
            'materials' => $this->getSupplierMaterials(auth()->id())->values(),
        ]);
    }

    public function export(AdvancedExportRequest $request)
    {
        $validated = $request->validate([
            'material_name' => ['required', 'string', 'max:255'],
            'period_view' => ['nullable', Rule::in(['monthly', 'yearly'])],
            'range' => ['nullable', Rule::in(['3m', '6m', '12m', '24m', '1y', '2y', '3y', '5y', 'all'])],
            'currency' => ['nullable', Rule::in(ExchangeRate::CURRENCIES)],
            'thickness' => ['nullable', 'numeric'],
            'd_inner' => ['nullable', 'numeric'],
            'd_outer' => ['nullable', 'numeric'],
            'width' => ['nullable', 'numeric'],
            'length' => ['nullable', 'numeric'],
        ]);

        $supplierId = (int) $request->user()->getKey();
        $materialName = $validated['material_name'];
        $periodView = ($validated['period_view'] ?? 'monthly') === 'yearly' ? 'yearly' : 'monthly';
        $range = $this->historyBuilder->normalizeRange($periodView, $validated['range'] ?? null);
        $dateFrom = $this->historyBuilder->dateFromRange($range);
        $dimensionFilters = $this->dimensionFilters($request);
        $currency = $this->historyBuilder->resolveCurrency(
            $supplierId,
            $materialName,
            $dimensionFilters,
            $validated['currency'] ?? null,
        );
        $currencySuffix = $currency ? '_'.$currency : '';
        $fileName = 'Price_History_'.str_replace([' ', '/'], '_', $materialName).$currencySuffix.'_'.now()->format('YmdHis').'.xlsx'; // biz-time:ignore instant filename

        if ($request->isMethod('get')) {
            return ExportConfirmation::make($request, __('supplier.copy.supplier_price_history'));
        }

        $exportJob = ExportDispatcher::dispatch(
            __('supplier.copy.supplier_price_history'),
            SupplierPriceHistoryExport::class,
            [
                $supplierId,
                $periodView,
                $materialName,
                $dateFrom?->toIso8601String(),
                $dimensionFilters,
                $currency,
            ],
            $fileName,
            $request->exportOptions('supplier.price-history'),
        );

        return $this->dispatchResponse($request, $exportJob);
    }

    private function getOverviewStats($supplierId): array
    {
        $baseQuery = DB::table('quotation_items')
            ->join('po_quotations', 'quotation_items.quotation_id', '=', 'po_quotations.quotation_id')
            ->join('purchase_orders', 'po_quotations.po_id', '=', 'purchase_orders.id')
            ->join('quotations', 'quotation_items.quotation_id', '=', 'quotations.id')
            ->join('pr_items', 'quotation_items.pr_item_id', '=', 'pr_items.id')
            ->where('purchase_orders.supplier_id', $supplierId)
            ->whereNull('purchase_orders.deleted_at')
            ->whereNull('quotations.deleted_at')
            ->where(function ($query) {
                $query->whereNull('quotation_items.is_available')
                    ->orWhere('quotation_items.is_available', true);
            });

        return [
            'total_materials' => (clone $baseQuery)->distinct('pr_items.material_name')->count('pr_items.material_name'),
            'total_quotations' => (clone $baseQuery)
                ->selectRaw('COUNT(DISTINCT CONCAT(purchase_orders.id, ":", quotation_items.id)) as aggregate')
                ->value('aggregate'),
        ];
    }

    private function getOverviewData(Request $request, $supplierId)
    {
        $query = $this->buildOverviewQuery((int) $supplierId);

        return DataTables::query($query)
            ->filter(function ($query) use ($request) {
                $search = trim((string) $request->input('search.value', ''));
                if ($search !== '') {
                    $like = '%'.str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $search).'%';
                    $query->where(function ($sub) use ($like) {
                        $sub->where('material_name', 'like', $like)
                            ->orWhere('currency', 'like', $like);
                    });
                }
            })
            ->addColumn('action', function ($row) {
                $url = route('supplier.price-history.historical', [
                    'material_name' => $row->material_name,
                    'currency' => $row->currency,
                ]);

                return RowAction::detail($url, $row->material_name.' ('.$row->currency.')');
            })
            ->addColumn('price_info', function ($row) {
                $latest = $row->latest_price ?? 0;
                $min = $row->min_price ?? 0;
                $max = $row->max_price ?? 0;

                return '<div class="tw:font-bold tw:text-primary">'.NumberFormat::maxDecimals($latest).' '.e($row->currency).'/Kg</div>'
                    .'<div class="tw:text-ui-xs tw:text-on-surface-variant">'
                    .'Min: '.NumberFormat::maxDecimals($min).' | '
                    .'Max: '.NumberFormat::maxDecimals($max)
                    .'</div>';
            })
            ->addColumn('latest_status_badge', fn ($row) => $this->historyBuilder->statusBadge($row->latest_status ?? ''))
            ->rawColumns(['action', 'price_info', 'latest_status_badge'])
            ->make(true);
    }

    private function buildOverviewQuery(int $supplierId): QueryBuilder
    {
        $baseQuery = DB::table('quotation_items')
            ->join('po_quotations', 'quotation_items.quotation_id', '=', 'po_quotations.quotation_id')
            ->join('purchase_orders', 'po_quotations.po_id', '=', 'purchase_orders.id')
            ->join('quotations', 'quotation_items.quotation_id', '=', 'quotations.id')
            ->join('pr_items', 'quotation_items.pr_item_id', '=', 'pr_items.id')
            ->where('quotations.supplier_id', $supplierId)
            ->where('purchase_orders.supplier_id', $supplierId)
            ->whereNull('purchase_orders.deleted_at')
            ->whereNull('quotations.deleted_at')
            ->where(function ($query) {
                $query->whereNull('quotation_items.is_available')
                    ->orWhere('quotation_items.is_available', true);
            });

        $rankedLatest = (clone $baseQuery)
            ->select([
                'pr_items.material_name',
                'quotations.currency',
                DB::raw('CAST(quotation_items.price_per_kg AS DECIMAL(20,4)) as latest_price'),
                'quotations.status as latest_status',
                DB::raw('ROW_NUMBER() OVER (PARTITION BY pr_items.material_name, quotations.currency ORDER BY purchase_orders.created_at DESC, purchase_orders.id DESC, quotation_items.id DESC) as rn'),
            ]);

        $latestPerMaterial = DB::query()
            ->fromSub($rankedLatest, 'ranked_latest')
            ->where('rn', 1)
            ->select(['material_name', 'currency', 'latest_price', 'latest_status']);

        $aggregated = (clone $baseQuery)
            ->select([
                'pr_items.material_name',
                'quotations.currency',
                DB::raw('COUNT(DISTINCT CONCAT(purchase_orders.id, ":", quotation_items.id)) as total_quotations'),
                DB::raw('MIN(quotation_items.price_per_kg) as min_price'),
                DB::raw('MAX(quotation_items.price_per_kg) as max_price'),
                DB::raw('MAX(purchase_orders.created_at) as last_submitted_at'),
            ])
            ->groupBy('pr_items.material_name', 'quotations.currency');

        $overviewSub = DB::query()
            ->fromSub($aggregated, 'agg')
            ->joinSub($latestPerMaterial, 'latest', function ($join) {
                $join->on('latest.material_name', '=', 'agg.material_name')
                    ->on('latest.currency', '=', 'agg.currency');
            })
            ->select([
                'agg.material_name',
                'agg.currency',
                'agg.total_quotations',
                'agg.min_price',
                'agg.max_price',
                'latest.latest_price',
                'latest.latest_status',
                'agg.last_submitted_at',
            ]);

        return DB::query()->fromSub($overviewSub, 'overview_rows');
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function gridColumnDefinitions(): array
    {
        $currencyOptions = array_map(
            static fn (string $c): array => ['value' => $c, 'label' => $c],
            ExchangeRate::CURRENCIES,
        );

        return [
            [
                'field' => 'material_name',
                'headerName' => __('supplier.copy.material_name'),
                'type' => 'link',
                'filter' => 'text',
                'sortable' => true,
                'pinned' => 'left',
                'lockPinned' => true,
                'lockVisible' => true,
                'width' => 225,
                'minWidth' => 170,
            ],
            [
                'field' => 'currency',
                'headerName' => __('supplier.copy.currency'),
                'type' => 'status',
                'filter' => 'select',
                'filterOptions' => $currencyOptions,
                'sortable' => true,
                'align' => 'center',
                'width' => 110,
                'minWidth' => 96,
            ],
            [
                'field' => 'total_quotations',
                'headerName' => __('supplier.copy.total_offers'),
                'type' => 'number',
                'filter' => 'number',
                'sortable' => true,
                'align' => 'center',
                'width' => 125,
                'minWidth' => 100,
            ],
            [
                'field' => 'latest_price',
                'headerName' => __('supplier.copy.latest_price_kg_range'),
                'type' => 'text',
                'filter' => 'number',
                'sortable' => true,
                'align' => 'right',
                'width' => 220,
                'minWidth' => 165,
            ],
            [
                'field' => 'last_submitted_at',
                'headerName' => __('supplier.copy.last_quoted_date'),
                'type' => 'date',
                'filter' => 'date',
                'sortable' => true,
                'width' => 150,
                'minWidth' => 125,
            ],
            [
                'field' => 'latest_status',
                'headerName' => __('supplier.copy.latest_status'),
                'type' => 'status',
                'filter' => 'select',
                'filterOptions' => [
                    ['value' => 'submitted', 'label' => $this->historyBuilder->statusLabel('submitted')],
                    ['value' => 'accepted', 'label' => $this->historyBuilder->statusLabel('accepted')],
                    ['value' => 'rejected', 'label' => $this->historyBuilder->statusLabel('rejected')],
                ],
                'sortable' => true,
                'width' => 145,
                'minWidth' => 120,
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
                'width' => 130,
                'minWidth' => 110,
                'align' => 'right',
            ],
        ];
    }

    private function gridColumnMap(): GridColumnMap
    {
        return GridColumnMap::make([
            GridColumn::text('material_name', 'overview_rows.material_name', searchable: true, filterable: true, sortable: true),
            GridColumn::enum('currency', 'overview_rows.currency', ExchangeRate::CURRENCIES, searchable: true, filterable: true, sortable: true),
            GridColumn::number('total_quotations', 'overview_rows.total_quotations', searchable: false, filterable: true, sortable: true),
            GridColumn::number('latest_price', 'overview_rows.latest_price', searchable: false, filterable: true, sortable: true),
            GridColumn::datetime('last_submitted_at', 'overview_rows.last_submitted_at', filterable: true, sortable: true),
            GridColumn::enum('latest_status', 'overview_rows.latest_status', ['submitted', 'accepted', 'rejected'], searchable: false, filterable: true, sortable: true),
        ]);
    }

    private function getSupplierMaterials($supplierId)
    {
        return PrItem::query()
            ->select('material_name', 'shape')
            ->distinct()
            ->whereNotNull('material_name')
            ->where('material_name', '<>', '')
            ->whereHas('quotationItems', function ($query) use ($supplierId) {
                $query->where(function ($query) {
                    $query->whereNull('quotation_items.is_available')
                        ->orWhere('quotation_items.is_available', true);
                })->whereHas('quotation.purchaseOrders', function ($query) use ($supplierId) {
                    $query->where('purchase_orders.supplier_id', $supplierId)
                        ->whereNull('purchase_orders.deleted_at');
                });
            })
            ->orderBy('material_name')
            ->get()
            ->map(fn ($item) => [
                'name' => $item->material_name,
                'shape' => $item->shape,
            ]);
    }

    private function dimensionFilters(Request $request): array
    {
        $filters = [];

        foreach (['thickness', 'd_inner', 'd_outer', 'width', 'length'] as $field) {
            $value = $request->input($field);

            if ($value !== null && trim((string) $value) !== '') {
                $filters[$field] = trim((string) $value);
            }
        }

        return $filters;
    }

    private function buildHistorycalSummary($tableData): array
    {
        if ($tableData->isEmpty()) {
            return [
                'average_change_pct' => null,
                'total_change_pct' => null,
            ];
        }

        $changes = $tableData->pluck('change_pct')->filter(fn ($value) => $value !== null)->values();
        $firstPrice = $tableData->first()['price_per_kg'] ?? null;
        $lastPrice = $tableData->last()['price_per_kg'] ?? null;
        $averageChangePct = $changes->isNotEmpty() ? $changes->average() : null;
        $totalChangePct = null;

        if ($firstPrice > 0 && $lastPrice !== null) {
            $totalChangePct = (($lastPrice - $firstPrice) / $firstPrice) * 100;
        }

        return [
            'average_change_pct' => $averageChangePct,
            'total_change_pct' => $totalChangePct,
        ];
    }

    private function dispatchResponse(Request $request, ExportJob $exportJob)
    {
        $message = __('supplier.copy.the_export_request_was_accepted_the_file_will_download_automatically_when_ready');

        if ($request->wantsJson()) {
            return response()->json([
                'message' => $message,
                'export_job_id' => $exportJob->getRouteKey(),
                'exports_url' => PortalPath::routePath('exports.index', [], $request),
                'status_url' => PortalPath::routePath('exports.status', $exportJob, $request),
                'cancel_url' => PortalPath::routePath('exports.cancel', $exportJob, $request),
            ], 202);
        }

        return back()->with('info', $message);
    }
}
