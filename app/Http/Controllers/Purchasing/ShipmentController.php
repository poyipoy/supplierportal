<?php

namespace App\Http\Controllers\Purchasing;

use App\Exceptions\PoShipmentDocumentBatchRefused;
use App\Http\Controllers\Controller;
use App\Http\Requests\Export\Filters\ShipmentExportFilters;
use App\Http\Requests\Purchasing\BatchUpdateShipmentDocumentStatusRequest;
use App\Models\Shipment;
use App\Models\ShipmentDocument;
use App\Models\User;
use App\Services\PoShipmentDocumentStatusService;
use App\Services\RegionalDisplayFormatter;
use App\Services\ShipmentService;
use App\Services\UserPreferenceService;
use App\Support\BusinessTime;
use App\Support\Grid\GridAction;
use App\Support\Grid\GridCells;
use App\Support\Grid\GridColumn;
use App\Support\Grid\GridColumnMap;
use App\Support\Grid\GridEloquentFilters;
use App\Support\Grid\GridFilterCriterion;
use App\Support\Grid\GridQueryApplier;
use App\Support\Grid\GridRequest;
use App\Support\Grid\GridResponse;
use App\Support\Grid\TableViewRegistry;
use App\Support\Money;
use App\Support\NumberFormat;
use App\Support\PortalPath;
use App\Support\PurchasingNavigation;
use App\Support\StatusHelper;
use App\Support\Ui\RowAction;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Yajra\DataTables\Facades\DataTables;

class ShipmentController extends Controller
{
    public function __construct(
        protected ShipmentService $shipmentService
    ) {}

    /**
     * Display a listing of all shipments.
     */
    public function index(Request $request, RegionalDisplayFormatter $regionalFormatter, UserPreferenceService $preferences)
    {
        Gate::authorize('viewAny', Shipment::class);
        $filters = ShipmentExportFilters::validated($request);

        if ($request->ajax()) {
            $query = $this->buildIndexQuery($filters);

            $actualWeights = [];
            $resolveActualWeight = static function (Shipment $shp) use (&$actualWeights): float {
                return $actualWeights[$shp->id] ??= (float) $shp->items->sum('actual_weight_kg');
            };

            $payload = DataTables::eloquent($query)
                ->defaultOrder(fn ($query) => $query->latest('shipment_date'))
                ->filter(fn ($query) => null)
                ->setRowId(fn (Shipment $shp): string => $shp->getRouteKey())
                ->addColumn('shipment_number_display', function ($shp) {
                    $url = route('purchasing.shipments.show', $shp);

                    return '<a href="'.e($url).'" class="tw:font-bold tw:text-primary tw:no-underline">'.e($shp->shipment_number).'</a>';
                })
                ->addColumn('supplier_name', fn ($shp) => e($shp->supplier->company_name ?? $shp->supplier->name ?? '-'))
                ->addColumn('consolidated_pos', function ($shp) {
                    $pos = $shp->purchaseOrders();
                    if ($pos->isEmpty()) {
                        return '<span class="tw:text-on-surface-variant">-</span>';
                    }

                    return $pos->map(fn ($po) => '<span class="ui-status-chip ui-status-chip--neutral tw:me-1">'.e($po->po_number).'</span>')->implode('');
                })
                ->addColumn('items_count', fn ($shp) => '<span class="ui-tabular-nums">'.e($regionalFormatter->number((string) $shp->items->count(), 'plain')).'</span>')
                ->addColumn('total_qty', function ($shp) use ($regionalFormatter) {
                    $total = (int) $shp->items->sum('shipped_qty');
                    $text = number_format($total);

                    return '<span class="tw:font-bold tw:text-primary ui-tabular-nums">'.e($regionalFormatter->number($text, 'international')).' pcs</span>';
                })
                ->addColumn('actual_weight', function ($shp) use ($regionalFormatter, $resolveActualWeight) {
                    $text = NumberFormat::maxDecimals($resolveActualWeight($shp));

                    return '<span class="ui-tabular-nums">'.e($regionalFormatter->number($text, 'decimal')).' Kg</span>';
                })
                ->addColumn('total_weight', function ($shp) use ($resolveActualWeight) {
                    return '<span class="tw:font-bold tw:text-primary ui-tabular-nums">'.NumberFormat::maxDecimals($resolveActualWeight($shp)).' Kg</span>';
                })
                ->editColumn('shipment_date', fn ($shp) => $shp->shipment_date ? '<span class="ui-tabular-nums">'.e($shp->shipment_date->format('d M Y')).'</span>' : '-')
                ->addColumn('shipment_date_display', fn ($shp) => $shp->shipment_date ? '<span class="ui-tabular-nums">'.e($regionalFormatter->date($shp->shipment_date, 'human')).'</span>' : '-')
                ->addColumn('estimated_arrival', fn ($shp) => $shp->estimated_arrival_date ? '<span class="ui-tabular-nums">'.e($regionalFormatter->date($shp->estimated_arrival_date, 'human')).'</span>' : '-')
                ->addColumn('actual_arrival', function ($shp) use ($regionalFormatter) {
                    if ($shp->actual_arrival_date) {
                        return '<span class="ui-tabular-nums tw:text-success tw:font-semibold">'.e($regionalFormatter->date($shp->actual_arrival_date, 'human')).'</span>';
                    }

                    return '<span class="tw:text-on-surface-variant">-</span>';
                })
                ->addColumn('missing_documents', fn ($shp) => StatusHelper::shipmentMissingDocumentsHtml($shp))
                ->addColumn('status_badge', function ($shp) {
                    return StatusHelper::badge(
                        StatusHelper::shipmentBadge($shp->status),
                        StatusHelper::shipmentLabel($shp->status)
                    );
                })
                ->addColumn('action', function ($shp) {
                    return RowAction::detail(route('purchasing.shipments.show', $shp), $shp->shipment_number);
                })
                ->rawColumns(['shipment_number_display', 'consolidated_pos', 'items_count', 'total_qty', 'actual_weight', 'total_weight', 'shipment_date', 'shipment_date_display', 'estimated_arrival', 'actual_arrival', 'missing_documents', 'status_badge', 'action'])
                ->only(['DT_RowId', 'shipment_number_display', 'supplier_name', 'consolidated_pos', 'items_count', 'total_qty', 'actual_weight', 'total_weight', 'shipment_date', 'shipment_date_display', 'estimated_arrival', 'actual_arrival', 'missing_documents', 'status_badge', 'action'])
                ->toArray();

            PurchasingNavigation::rememberRecordWindowFromDataTable('purchasing.shipments.index', $payload, $request);

            return response()->json($payload);
        }

        $suppliers = User::importEligible()
            ->orWhereIn('id', DB::table('purchase_orders')->distinct()->pluck('supplier_id'))
            ->orderBy('name')->get();

        $userPrefs = $request->user() ? $preferences->for($request->user()) : [];
        $pageSize = (int) ($userPrefs['page_size'] ?? GridRequest::DEFAULT_PAGE_SIZE);
        $tableViewPayload = TableViewRegistry::ssrPayload($request->user(), 'purchasing.shipments', $request);
        $gridColumns = $this->gridColumnDefinitions();

        return view('purchasing.shipments.index', compact(
            'suppliers',
            'pageSize',
            'tableViewPayload',
            'gridColumns',
        ));
    }

    /**
     * Structured, typed, zero-raw-HTML AG Grid endpoint for Purchasing Shipments.
     */
    public function gridData(Request $request, RegionalDisplayFormatter $regionalFormatter): GridResponse
    {
        Gate::authorize('viewAny', Shipment::class);

        $filters = ShipmentExportFilters::validated($request);
        $gridRequest = GridRequest::fromHttpRequest($request);
        $columnMap = $this->gridColumnMap();

        $page = GridQueryApplier::apply(
            query: $this->buildIndexQuery($filters),
            request: $gridRequest,
            columns: $columnMap,
            defaultOrder: static function (Builder $q): void {
                $q->orderBy('shipments.shipment_date', 'desc');
            },
            tieBreaker: static function (Builder $q): void {
                $q->orderBy('shipments.id', 'desc');
            },
        );

        $filteredBaseQuery = GridQueryApplier::applySearchAndFilters(
            $this->buildBaseFilterQuery($filters),
            $gridRequest,
            $columnMap,
        )['query'];

        $totals = $this->computeFilteredTotals($filteredBaseQuery, $page->total, $regionalFormatter);

        $rows = $page->rows->map(static function (Shipment $shp) use ($request, $regionalFormatter): array {
            $detailUrl = PortalPath::routePath('purchasing.shipments.show', $shp, $request);
            $poNumbers = $shp->purchaseOrders()
                ->pluck('po_number')
                ->filter(static fn (mixed $no): bool => is_string($no) && trim($no) !== '')
                ->values()
                ->all();

            $itemsCount = $shp->items->count();
            $totalQty = (int) $shp->items->sum('shipped_qty');
            // Single authoritative weight sum per shipment row (BCMath).
            $actualWeightKg = Money::sum($shp->items->pluck('actual_weight_kg')->map(static fn ($w) => $w ?? '0'), 4);
            $actualWeightFormatted = $regionalFormatter->number(NumberFormat::maxDecimals((float) $actualWeightKg), 'decimal').' Kg';

            return GridResponse::row(
                id: $shp->getRouteKey(),
                cells: [
                    'shipment_number' => GridCells::link($shp->shipment_number, $detailUrl),
                    'supplier_name' => GridCells::text($shp->supplier?->name, $shp->supplier?->name ?? '—'),
                    'consolidated_pos' => GridCells::badgeList($poNumbers),
                    'items_count' => GridCells::number(
                        raw: $itemsCount,
                        formatted: $regionalFormatter->number((string) $itemsCount, 'plain'),
                        maxDecimals: 0,
                    ),
                    'total_qty' => GridCells::number(
                        raw: $totalQty,
                        formatted: $regionalFormatter->number(number_format($totalQty), 'international').' pcs',
                        maxDecimals: 0,
                        unit: 'pcs',
                    ),
                    'actual_weight' => GridCells::number(
                        raw: $actualWeightKg,
                        formatted: $actualWeightFormatted,
                        maxDecimals: 4,
                        unit: 'Kg',
                    ),
                    'shipment_date' => GridCells::date(
                        raw: $shp->shipment_date,
                        formatted: $shp->shipment_date ? $regionalFormatter->date($shp->shipment_date, 'human') : '—',
                    ),
                    'estimated_arrival' => GridCells::date(
                        raw: $shp->estimated_arrival_date,
                        formatted: $shp->estimated_arrival_date ? $regionalFormatter->date($shp->estimated_arrival_date, 'human') : '—',
                    ),
                    'actual_arrival' => GridCells::date(
                        raw: $shp->actual_arrival_date,
                        formatted: $shp->actual_arrival_date ? $regionalFormatter->date($shp->actual_arrival_date, 'human') : '—',
                    ),
                    'missing_documents' => GridEloquentFilters::shipmentMissingDocumentsCell($shp),
                    'status' => GridCells::status(
                        raw: (string) $shp->status,
                        label: StatusHelper::shipmentLabel($shp->status),
                        tone: StatusHelper::shipmentTone($shp->status),
                    ),
                ],
                actions: [
                    GridAction::make(
                        key: 'detail',
                        label: __('common.actions.details'),
                        url: $detailUrl,
                        primary: true,
                        icon: 'eye',
                    ),
                ],
                mmtRef: (string) ($shp->shipment_number ?? $shp->getRouteKey()),
            );
        })->values()->all();

        $hashids = array_map(static fn (array $row): string => $row['id'], $rows);
        PurchasingNavigation::rememberRecordWindow('purchasing.shipments.index', $hashids);

        return new GridResponse(
            page: $page,
            rows: $rows,
            totals: $totals,
        );
    }

    /**
     * @param  array<string, mixed>  $filters
     */
    private function buildBaseFilterQuery(array $filters): Builder
    {
        $query = Shipment::query()->select(['shipments.id']);
        ShipmentExportFilters::apply($query, $filters);

        return $query;
    }

    /**
     * @param  array<string, mixed>  $filters
     */
    private function buildIndexQuery(array $filters): Builder
    {
        $query = Shipment::query()
            ->with(['supplier:id,name', 'items.purchaseOrder', 'documents.latestAttachment'])
            ->withCount('mtcAttachments');
        ShipmentExportFilters::apply($query, $filters);

        return $query;
    }

    private function gridColumnMap(): GridColumnMap
    {
        $itemsCountSub = 'SELECT COUNT(*) FROM shipment_items AS si_cnt WHERE si_cnt.shipment_id = shipments.id';
        $totalQtySub = 'SELECT COALESCE(SUM(si_qty.shipped_qty), 0) FROM shipment_items AS si_qty WHERE si_qty.shipment_id = shipments.id';
        $actualWeightSub = 'SELECT COALESCE(SUM(COALESCE(si_wt.actual_weight_kg, 0)), 0) FROM shipment_items AS si_wt WHERE si_wt.shipment_id = shipments.id';

        return GridColumnMap::make([
            GridColumn::text(
                key: 'shipment_number',
                dbColumn: 'shipments.shipment_number',
                sortable: true,
                filterable: true,
            ),
            GridColumn::text(
                key: 'supplier_name',
                sortable: true,
                sortUsing: static function (Builder $q, string $dir): void {
                    $direction = strtolower($dir) === 'asc' ? 'ASC' : 'DESC';
                    $q->orderByRaw('(SELECT u.name FROM users AS u WHERE u.id = shipments.supplier_id LIMIT 1) '.$direction);
                },
                filterable: true,
                filterUsing: static function (Builder $q, GridFilterCriterion $criterion): void {
                    GridEloquentFilters::applyRelatedText($q, 'supplier', 'users.name', $criterion);
                },
            ),
            GridColumn::text(
                key: 'consolidated_pos',
                sortable: false,
                filterable: true,
                filterUsing: static function (Builder $q, GridFilterCriterion $criterion): void {
                    GridEloquentFilters::applyRelatedText($q, 'items.purchaseOrder', 'purchase_orders.po_number', $criterion);
                },
            ),
            GridColumn::number(
                key: 'items_count',
                sortable: true,
                sortUsing: static function (Builder $q, string $dir) use ($itemsCountSub): void {
                    $direction = strtolower($dir) === 'asc' ? 'ASC' : 'DESC';
                    $q->orderByRaw("({$itemsCountSub}) {$direction}");
                },
                filterable: true,
                filterUsing: static function (Builder $q, GridFilterCriterion $criterion) use ($itemsCountSub): void {
                    GridEloquentFilters::applySubqueryNumeric($q, $itemsCountSub, [], $criterion);
                },
            ),
            GridColumn::number(
                key: 'total_qty',
                sortable: true,
                sortUsing: static function (Builder $q, string $dir) use ($totalQtySub): void {
                    $direction = strtolower($dir) === 'asc' ? 'ASC' : 'DESC';
                    $q->orderByRaw("({$totalQtySub}) {$direction}");
                },
                filterable: true,
                filterUsing: static function (Builder $q, GridFilterCriterion $criterion) use ($totalQtySub): void {
                    GridEloquentFilters::applySubqueryNumeric($q, $totalQtySub, [], $criterion);
                },
            ),
            GridColumn::number(
                key: 'actual_weight',
                sortable: true,
                sortUsing: static function (Builder $q, string $dir) use ($actualWeightSub): void {
                    $direction = strtolower($dir) === 'asc' ? 'ASC' : 'DESC';
                    $q->orderByRaw("({$actualWeightSub}) {$direction}");
                },
                filterable: true,
                filterUsing: static function (Builder $q, GridFilterCriterion $criterion) use ($actualWeightSub): void {
                    GridEloquentFilters::applySubqueryNumeric($q, $actualWeightSub, [], $criterion);
                },
            ),
            GridColumn::date(
                key: 'shipment_date',
                dbColumn: 'shipments.shipment_date',
                sortable: true,
                filterable: true,
            ),
            GridColumn::date(
                key: 'estimated_arrival',
                dbColumn: 'shipments.estimated_arrival_date',
                sortable: true,
                filterable: true,
            ),
            GridColumn::date(
                key: 'actual_arrival',
                dbColumn: 'shipments.actual_arrival_date',
                sortable: true,
                filterable: true,
            ),
            GridColumn::enum(
                key: 'status',
                dbColumn: 'shipments.status',
                allowedValues: ['draft', 'submitted', 'arrived', 'cancelled'],
                sortable: true,
                filterable: true,
            ),
            GridColumn::datetime(
                key: 'created_at',
                dbColumn: 'shipments.created_at',
                sortable: true,
                filterable: false,
            ),
        ]);
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function gridColumnDefinitions(): array
    {
        return [
            [
                'field' => 'shipment_number',
                'headerName' => __('shipments.copy.shipment_no'),
                'type' => 'link',
                'pinned' => 'left',
                'lockPinned' => true,
                'lockPosition' => 'left',
                'required' => true,
                'sortable' => true,
                'filter' => 'text',
                'width' => 176,
                'minWidth' => 144,
            ],
            [
                'field' => 'supplier_name',
                'headerName' => __('shipments.copy.supplier'),
                'type' => 'text',
                'sortable' => true,
                'filter' => 'text',
                'flex' => 1.1,
                'minWidth' => 160,
            ],
            [
                'field' => 'consolidated_pos',
                'headerName' => __('shipments.copy.consolidated_pos'),
                'type' => 'badge_list',
                'sortable' => false,
                'filter' => 'text',
                'width' => 196,
                'minWidth' => 152,
            ],
            [
                'field' => 'items_count',
                'headerName' => __('shipments.copy.items'),
                'type' => 'number',
                'align' => 'end',
                'sortable' => true,
                'filter' => 'number',
                'width' => 96,
                'minWidth' => 84,
            ],
            [
                'field' => 'total_qty',
                'headerName' => __('shipments.copy.total_qty'),
                'type' => 'number',
                'align' => 'end',
                'sortable' => true,
                'filter' => 'number',
                'width' => 124,
                'minWidth' => 104,
            ],
            [
                'field' => 'actual_weight',
                'headerName' => __('shipments.copy.actual_weight'),
                'type' => 'number',
                'align' => 'end',
                'sortable' => true,
                'filter' => 'number',
                'width' => 136,
                'minWidth' => 112,
            ],
            [
                'field' => 'shipment_date',
                'headerName' => __('shipments.copy.shipment_date'),
                'type' => 'date',
                'sortable' => true,
                'filter' => 'date',
                'width' => 140,
                'minWidth' => 124,
            ],
            [
                'field' => 'estimated_arrival',
                'headerName' => __('shipments.copy.est_arrival'),
                'type' => 'date',
                'sortable' => true,
                'filter' => 'date',
                'width' => 140,
                'minWidth' => 124,
            ],
            [
                'field' => 'actual_arrival',
                'headerName' => __('shipments.copy.actual_arrival'),
                'type' => 'date',
                'sortable' => true,
                'filter' => 'date',
                'width' => 140,
                'minWidth' => 124,
            ],
            [
                'field' => 'missing_documents',
                'headerName' => __('shipments.copy.missing_documents'),
                'type' => 'badge_list',
                'sortable' => false,
                'filter' => false,
                'flex' => 1.2,
                'minWidth' => 196,
            ],
            [
                'field' => 'status',
                'headerName' => __('shipments.copy.status'),
                'type' => 'status',
                'sortable' => true,
                'filter' => 'select',
                'width' => 152,
                'minWidth' => 132,
                'filterOptions' => [
                    ['value' => 'draft', 'label' => __('shipments.copy.draft')],
                    ['value' => 'submitted', 'label' => __('shipments.copy.in_transit')],
                    ['value' => 'arrived', 'label' => __('shipments.copy.arrived_at_plant')],
                    ['value' => 'cancelled', 'label' => __('shipments.copy.cancelled')],
                ],
            ],
            [
                'field' => 'actions',
                'headerName' => __('common.table.action'),
                'type' => 'actions',
                'pinned' => 'right',
                'lockPinned' => true,
                'required' => true,
                'sortable' => false,
                'filter' => false,
                'width' => 136,
                'minWidth' => 120,
            ],
        ];
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    private function computeFilteredTotals(
        Builder $filteredQuery,
        int $totalRows,
        RegionalDisplayFormatter $regionalFormatter,
    ): array {
        if ($totalRows <= 0) {
            return [];
        }

        $totalQty = 0;
        $totalWeight = Money::zero(4);

        (clone $filteredQuery)
            ->reorder()
            ->select(['shipments.id'])
            ->selectSub(
                DB::table('shipment_items')->selectRaw('COALESCE(SUM(shipped_qty), 0)')->whereColumn('shipment_items.shipment_id', 'shipments.id'),
                'sum_qty',
            )
            ->selectSub(
                DB::table('shipment_items')->selectRaw('COALESCE(SUM(COALESCE(actual_weight_kg, 0)), 0)')->whereColumn('shipment_items.shipment_id', 'shipments.id'),
                'sum_weight_kg',
            )
            ->toBase()
            ->chunkById(1000, static function ($rows) use (&$totalQty, &$totalWeight): void {
                foreach ($rows as $row) {
                    $totalQty += (int) ($row->sum_qty ?? 0);
                    $totalWeight = Money::add($totalWeight, Money::normalize((string) ($row->sum_weight_kg ?? '0'), 4), 4);
                }
            }, 'shipments.id', 'id');

        return [
            'shipment_number' => GridCells::text(__('table.totals.filtered_total')),
            'total_qty' => GridCells::number(
                raw: $totalQty,
                formatted: $regionalFormatter->number(number_format($totalQty), 'international').' pcs',
                maxDecimals: 0,
                unit: 'pcs',
            ),
            'actual_weight' => GridCells::number(
                raw: $totalWeight,
                formatted: $regionalFormatter->number(NumberFormat::maxDecimals((float) $totalWeight), 'decimal').' Kg',
                maxDecimals: 4,
                unit: 'Kg',
            ),
        ];
    }

    private function resolveSupplierFilter(mixed $value): ?User
    {
        if ($value === null || $value === '') {
            return null;
        }

        abort_unless(is_string($value) && ! ctype_digit($value), 404);

        $supplier = (new User)->resolveRouteBinding($value);
        abort_unless($supplier instanceof User && $supplier->role === 'supplier', 404);

        return $supplier;
    }

    /**
     * Display shipment details.
     */
    public function show($id)
    {
        $shipment = Shipment::query()
            ->with([
                'supplier',
                'items.purchaseOrder.creator',
                'items.quotationItem.prItem.purchaseRequisition',
                'documents.latestAttachment',
                'documents.attachments',
                'preshipmentInspection',
                'mtcAttachments.fileInspection',
                'mtcAttachments.uploader',
                'qcInspections.inspector',
                'qcInspections.items.prItem',
            ])
            ->findOrFail($id);

        Gate::authorize('view', $shipment);

        $recordNav = PurchasingNavigation::recordWindowNavigation(
            'purchasing.shipments.index',
            'purchasing.shipments.show',
            $shipment->getRouteKey(),
        );

        return view('purchasing.shipments.show', compact('shipment', 'recordNav'));
    }

    /**
     * Confirm physical arrival of a shipment.
     */
    public function confirmArrival(Request $request, $id)
    {
        $validated = $request->validate([
            'actual_arrival_date' => 'nullable|date|before_or_equal:'.BusinessTime::today()->toDateString(),
        ]);
        $shipment = Shipment::findOrFail($id);
        Gate::authorize('confirmArrival', $shipment);

        try {
            $arrived = $this->shipmentService->confirmArrival($shipment, auth()->user(), [
                'actual_arrival_date' => $validated['actual_arrival_date'] ?? BusinessTime::today()->toDateString(),
            ]);

            return redirect()->route('purchasing.shipments.show', $arrived)
                ->with('success', __('shipments.feedback.arrived', ['shipment' => $arrived->shipment_number]));
        } catch (\InvalidArgumentException|\DomainException $e) {
            return back()->with('error', $e->getMessage());
        } catch (\Throwable $e) {
            report($e);

            return back()->with('error', __('shipments.copy.an_unexpected_error_occurred_while_confirming_shipment_arrival_please_try_again'));
        }
    }

    /**
     * Update status of a shipment document. Same rules, locks, audit trail and
     * notifications as the PO page dialog (PoShipmentDocumentStatusService).
     */
    public function updateDocumentStatus(Request $request, $id, $document_id, PoShipmentDocumentStatusService $documentStatus)
    {
        $shipment = Shipment::findOrFail($id);
        Gate::authorize('reviewDocument', $shipment);
        $document = ShipmentDocument::where('shipment_id', $shipment->id)->findOrFail($document_id);

        $validated = $request->validate([
            'status' => ['required', 'string', Rule::in(PoShipmentDocumentStatusService::ALLOWED_TARGETS[$document->doc_type] ?? [])],
            'reason' => ['nullable', 'string', 'max:1000'],
            'expected_status' => ['nullable', 'string', Rule::in(ShipmentDocument::STATUSES)],
            'expected_attachment' => ['nullable', 'string', 'max:64'],
        ]);

        $expectations = ['expected_status' => $validated['expected_status'] ?? null];
        if ($request->has('expected_attachment')) {
            $expectations['expected_attachment'] = $validated['expected_attachment'] ?? null;
        }

        try {
            $result = $documentStatus->updateShipmentDocument(
                $shipment,
                $document->doc_type,
                $expectations,
                $validated['status'],
                $validated['reason'] ?? null,
                $request->user(),
            );
        } catch (PoShipmentDocumentBatchRefused $refused) {
            if ($request->expectsJson()) {
                return response()->json($refused->toPayload(), $refused->httpStatus);
            }

            $rowMessage = collect($refused->rows)->pluck('message')->filter()->first();

            return back()->withInput()->with('error', trim($refused->getMessage().' '.$rowMessage));
        }

        if ($request->expectsJson()) {
            return response()->json($result);
        }

        return back()->with('success', __('shipments.feedback.document_status', ['status' => StatusHelper::shipmentDocLabel($validated['status'])]));
    }

    /**
     * Batch update multiple document statuses for a shipment.
     */
    public function updateDocumentStatusesBatch(
        BatchUpdateShipmentDocumentStatusRequest $request,
        $id,
        PoShipmentDocumentStatusService $documentStatus
    ) {
        $shipment = Shipment::findOrFail($id);
        Gate::authorize('reviewDocument', $shipment);

        try {
            $result = $documentStatus->updateShipmentDocumentsBatch(
                $shipment,
                $request->validated('documents'),
                $request->user(),
            );
        } catch (PoShipmentDocumentBatchRefused $refused) {
            if ($request->expectsJson()) {
                return response()->json($refused->toPayload(), $refused->httpStatus);
            }

            $rowMessage = collect($refused->rows)->pluck('message')->filter()->first();

            return back()->withInput()->with('error', trim($refused->getMessage().' '.$rowMessage));
        }

        if ($request->expectsJson()) {
            return response()->json($result);
        }

        return back()->with('success', __('shipments.copy.batch_status_update_success'));
    }

    /**
     * 1-Click action to verify all eligible documents on a shipment.
     */
    public function verifyAllDocuments(
        Request $request,
        $id,
        PoShipmentDocumentStatusService $documentStatus
    ) {
        $shipment = Shipment::findOrFail($id);
        Gate::authorize('reviewDocument', $shipment);

        // Eligible documents: have latest attachment and are not yet verified or done
        $eligibleDocs = $shipment->documents()
            ->with('latestAttachment')
            ->whereNotIn('status', [ShipmentDocument::STATUS_VERIFIED, ShipmentDocument::STATUS_DONE])
            ->get()
            ->filter(fn ($d) => $d->latestAttachment !== null);

        if ($eligibleDocs->isEmpty()) {
            if ($request->expectsJson()) {
                return response()->json([
                    'success' => true,
                    'message' => __('shipments.copy.batch_status_update_success'),
                    'counts' => ['updated' => 0, 'skipped' => 0, 'total' => 0],
                ]);
            }

            return back()->with('info', __('shipments.copy.batch_status_update_success'));
        }

        $specs = [];
        foreach ($eligibleDocs as $doc) {
            $specs[] = [
                'document_id' => $doc->id,
                'doc_type' => $doc->doc_type,
                'status' => ShipmentDocument::STATUS_VERIFIED,
                'reason' => null,
                'expected_status' => $doc->status,
                'expected_attachment' => $doc->latestAttachment?->hash,
            ];
        }

        try {
            $result = $documentStatus->updateShipmentDocumentsBatch(
                $shipment,
                $specs,
                $request->user(),
            );
        } catch (PoShipmentDocumentBatchRefused $refused) {
            if ($request->expectsJson()) {
                return response()->json($refused->toPayload(), $refused->httpStatus);
            }

            $rowMessage = collect($refused->rows)->pluck('message')->filter()->first();

            return back()->withInput()->with('error', trim($refused->getMessage().' '.$rowMessage));
        }

        if ($request->expectsJson()) {
            return response()->json($result);
        }

        return back()->with('success', __('shipments.copy.batch_status_update_success'));
    }
}
