<?php

namespace App\Http\Controllers\Qc;

use App\Exceptions\BusinessRuleViolation;
use App\Http\Controllers\Controller;
use App\Http\Requests\Export\Filters\InspectionExportFilters;
use App\Http\Requests\Qc\StoreQcInspectionRequest;
use App\Models\PrItem;
use App\Models\PurchaseOrder;
use App\Models\QcInspection;
use App\Models\QuotationItem;
use App\Models\Shipment;
use App\Models\ShipmentItem;
use App\Services\FileSecurity\FileInspectionService;
use App\Services\NotificationService;
use App\Services\Qc\QcInspectionSubmissionService;
use App\Services\RegionalDisplayFormatter;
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
use App\Support\NumberFormat;
use App\Support\PortalPath;
use App\Support\PurchasingNavigation;
use App\Support\StatusHelper;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;

class QcInspectionController extends Controller
{
    public function __construct(private readonly NotificationService $notifications) {}

    /**
     * Display inspection lists for waiting and history tabs.
     */
    public function index(Request $request, UserPreferenceService $preferences, RegionalDisplayFormatter $regionalFormatter)
    {
        $historyFilters = InspectionExportFilters::validated($request);
        $waitingCount = PurchaseOrder::query()->awaitingQcInspection()->count();
        $historyCount = QcInspection::count();

        $userPrefs = $request->user() ? $preferences->for($request->user()) : [];
        $pageSize = (int) ($userPrefs['page_size'] ?? GridRequest::DEFAULT_PAGE_SIZE);
        $waitingTableViewPayload = TableViewRegistry::ssrPayload($request->user(), 'qc.inspections.waiting', $request);
        $waitingGridColumns = self::waitingGridColumnDefinitions();
        $historyTableViewPayload = TableViewRegistry::ssrPayload($request->user(), 'qc.inspections.history', $request);
        $historyGridColumns = $this->historyGridColumnDefinitions();

        // Grid-first deep links (dashboard tiles): the outcome lands in the History Status filter cell, the
        // inspection-date window becomes scope chips, and either one, or ?tab=history alone, opens the
        // History tab server-side.
        $historyInitialFilters = isset($historyFilters['status']) ? ['status' => ['op' => 'eq', 'val' => $historyFilters['status']]] : [];
        $historyScopeChips = [];
        foreach (['start_date' => 'inspection_date_from', 'end_date' => 'inspection_date_to'] as $key => $labelKey) {
            if (! empty($historyFilters[$key])) {
                $date = BusinessTime::parseDate((string) $historyFilters[$key]);
                $historyScopeChips[] = [
                    'name' => $key,
                    'value' => $date->toDateString(),
                    'label' => __('qc.copy.'.$labelKey),
                    'valueLabel' => (string) $regionalFormatter->date($date),
                ];
            }
        }
        $activeTab = $historyInitialFilters !== [] || $historyScopeChips !== [] || $request->query('tab') === 'history' ? 'history' : 'waiting';

        return view('qc.inspections.index', compact(
            'waitingCount',
            'historyCount',
            'pageSize',
            'waitingTableViewPayload',
            'waitingGridColumns',
            'historyTableViewPayload',
            'historyGridColumns',
            'historyInitialFilters',
            'historyScopeChips',
            'activeTab',
        ));
    }

    /**
     * Structured, typed, zero-raw-HTML AG Grid endpoint for QC Inspections (Waiting tab).
     */
    public function gridDataWaiting(Request $request, RegionalDisplayFormatter $regionalFormatter): GridResponse
    {
        $gridRequest = GridRequest::fromHttpRequest($request);

        $query = PurchaseOrder::query()
            ->awaitingQcInspection()
            ->select('purchase_orders.*')
            ->selectRaw(PurchaseOrder::linesAwaitingQcExpression().' AS lines_awaiting_qc')
            ->with([
                'supplier:id,name',
                'shipmentItems.shipment',
                'qcInspections:id,po_id,shipment_id',
            ]);

        $page = GridQueryApplier::apply(
            query: $query,
            request: $gridRequest,
            columns: $this->waitingGridColumnMap(),
            defaultOrder: static function (Builder $q): void {
                $q->orderBy('purchase_orders.actual_arrival', 'asc');
            },
            tieBreaker: static function (Builder $q): void {
                $q->orderBy('purchase_orders.id', 'asc');
            },
        );

        return GridResponse::fromPage(
            page: $page,
            rowMapper: function (PurchaseOrder $po) use ($request, $regionalFormatter): array {
                $itemCount = (int) $po->lines_awaiting_qc;
                $inspectedShipmentIds = $po->qcInspections
                    ->whereNotNull('shipment_id')
                    ->pluck('shipment_id')
                    ->all();
                $waitingShipment = $po->shipments()
                    ->first(static fn ($s): bool => $s->status === Shipment::STATUS_ARRIVED && ! in_array($s->id, $inspectedShipmentIds, true));

                $createUrl = $waitingShipment
                    ? PortalPath::routePath('qc.inspections.create', ['po_id' => $po, 'shipment_id' => $waitingShipment], $request)
                    : PortalPath::routePath('qc.inspections.create', $po, $request);

                return GridResponse::row(
                    id: (string) $po->getRouteKey(),
                    cells: [
                        'po_number' => GridCells::text($po->po_number, $po->po_number),
                        'supplier_name' => GridCells::text($po->supplier?->name, $po->supplier?->name ?? '—'),
                        'actual_arrival' => GridCells::date(
                            $po->actual_arrival?->toDateString(),
                            $po->actual_arrival ? $regionalFormatter->date($po->actual_arrival, 'human') : '—',
                        ),
                        'item_count' => GridCells::number(
                            $itemCount,
                            trans_choice('purchasing.copy.item_count', $itemCount, ['count' => $itemCount]),
                            0,
                        ),
                    ],
                    actions: [
                        GridAction::make(
                            key: 'start_inspection',
                            label: __('qc.copy.start_inspection'),
                            url: $createUrl,
                            method: 'GET',
                            primary: true,
                            tone: 'primary',
                            icon: 'clipboard-check',
                        ),
                    ],
                );
            },
        );
    }

    /**
     * Structured, typed, zero-raw-HTML AG Grid endpoint for QC Inspections (History tab).
     */
    public function gridDataHistory(Request $request): GridResponse
    {
        $gridRequest = GridRequest::fromHttpRequest($request);

        $query = QcInspection::query()->with([
            'purchaseOrder:id,po_number,supplier_id',
            'purchaseOrder.supplier:id,name',
            'shipment',
            'inspector:id,name',
        ]);

        InspectionExportFilters::apply($query, InspectionExportFilters::validated($request));

        $page = GridQueryApplier::apply(
            query: $query,
            request: $gridRequest,
            columns: $this->historyGridColumnMap(),
            defaultOrder: static function (Builder $q): void {
                $q->orderBy('qc_inspections.inspected_at', 'desc');
            },
            tieBreaker: static function (Builder $q): void {
                $q->orderBy('qc_inspections.id', 'desc');
            },
        );

        $response = GridResponse::fromPage(
            page: $page,
            rowMapper: function (QcInspection $inspection) use ($request): array {
                $detailUrl = PortalPath::routePath('qc.inspections.show', $inspection, $request);
                $isOk = (string) $inspection->status === 'ok';

                return GridResponse::row(
                    id: (string) $inspection->getRouteKey(),
                    cells: [
                        'po_number' => GridCells::link(
                            $inspection->purchaseOrder?->po_number,
                            $detailUrl,
                            $inspection->purchaseOrder?->po_number ?? '—',
                        ),
                        'supplier_name' => GridCells::text(
                            $inspection->purchaseOrder?->supplier?->name,
                            $inspection->purchaseOrder?->supplier?->name ?? '—',
                        ),
                        'inspected_at' => GridCells::datetime(
                            $inspection->inspected_at,
                            $inspection->inspected_at ? BusinessTime::format($inspection->inspected_at, 'd M Y, H:i') : '—',
                        ),
                        'status' => GridCells::status(
                            (string) $inspection->status,
                            StatusHelper::qcLabel($inspection->status),
                            $isOk ? 'success' : 'error',
                            $isOk ? 'circle-check' : 'circle-x',
                        ),
                        'inspector_name' => GridCells::text(
                            $inspection->inspector?->name,
                            $inspection->inspector?->name ?? '—',
                        ),
                    ],
                    actions: [
                        GridAction::make(
                            key: 'detail',
                            label: __('common.actions.details'),
                            url: $detailUrl,
                            method: 'GET',
                            primary: true,
                            tone: 'primary',
                            icon: 'eye',
                        ),
                    ],
                );
            },
        );

        PurchasingNavigation::rememberRowWindow('qc.inspections.index', $response->rows);

        return $response;
    }

    /**
     * The waiting list on this page and on the QC dashboard.
     *
     * @return list<array<string, mixed>>
     */
    public static function waitingGridColumnDefinitions(): array
    {
        return [
            [
                'field' => 'po_number',
                'headerName' => __('qc.copy.po_number'),
                'type' => 'text',
                'filter' => 'text',
                'sortable' => true,
                'pinned' => 'left',
                'lockPinned' => true,
                'lockVisible' => true,
                'width' => 190,
                'minWidth' => 150,
            ],
            [
                'field' => 'supplier_name',
                'headerName' => __('qc.copy.supplier_name'),
                'type' => 'text',
                'filter' => 'text',
                'sortable' => false,
                'width' => 225,
                'minWidth' => 165,
            ],
            [
                'field' => 'actual_arrival',
                'headerName' => __('qc.copy.date_material_arrived'),
                'type' => 'date',
                'filter' => 'date',
                'sortable' => true,
                'width' => 170,
                'minWidth' => 135,
            ],
            [
                'field' => 'item_count',
                'headerName' => __('qc.copy.total_items'),
                'type' => 'number',
                'filter' => 'number',
                'sortable' => false,
                'align' => 'center',
                'width' => 130,
                'minWidth' => 105,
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
                'width' => 165,
                'minWidth' => 140,
                'align' => 'right',
            ],
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function historyGridColumnDefinitions(): array
    {
        return [
            [
                'field' => 'po_number',
                'headerName' => __('qc.copy.po_number'),
                'type' => 'link',
                'filter' => 'text',
                'sortable' => false,
                'pinned' => 'left',
                'lockPinned' => true,
                'lockVisible' => true,
                'width' => 185,
                'minWidth' => 145,
            ],
            [
                'field' => 'supplier_name',
                'headerName' => __('qc.copy.supplier_name'),
                'type' => 'text',
                'filter' => 'text',
                'sortable' => false,
                'width' => 210,
                'minWidth' => 155,
            ],
            [
                'field' => 'inspected_at',
                'headerName' => __('qc.copy.inspection_date'),
                'type' => 'datetime',
                'filter' => 'date',
                'sortable' => true,
                'width' => 185,
                'minWidth' => 155,
            ],
            [
                'field' => 'status',
                'headerName' => __('qc.copy.status'),
                'type' => 'status',
                'filter' => 'select',
                'filterOptions' => [
                    ['value' => 'ok', 'label' => StatusHelper::qcLabel('ok')],
                    ['value' => 'ng', 'label' => StatusHelper::qcLabel('ng')],
                ],
                'sortable' => true,
                'width' => 120,
                'minWidth' => 100,
            ],
            [
                'field' => 'inspector_name',
                'headerName' => __('qc.copy.inspected_by'),
                'type' => 'text',
                'filter' => 'text',
                'sortable' => false,
                'width' => 185,
                'minWidth' => 140,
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

    private function waitingGridColumnMap(): GridColumnMap
    {
        return GridColumnMap::make([
            GridColumn::text('po_number', 'purchase_orders.po_number', searchable: true, filterable: true, sortable: true),
            GridColumn::text(
                key: 'supplier_name',
                dbColumn: null,
                searchable: true,
                filterable: true,
                sortable: false,
                searchUsing: static function (Builder $q, string $term): void {
                    $q->whereHas('supplier', static function (Builder $rel) use ($term): void {
                        GridQueryApplier::applyLike($rel, 'users.name', $term);
                    });
                },
                filterUsing: static function (Builder $q, GridFilterCriterion $criterion): void {
                    GridEloquentFilters::applyRelatedText($q, 'supplier', 'users.name', $criterion);
                },
            ),
            GridColumn::date('actual_arrival', 'purchase_orders.actual_arrival', filterable: true, sortable: true),
            GridColumn::number(
                key: 'item_count',
                filterable: true,
                sortable: false,
                filterUsing: static function (Builder $q, GridFilterCriterion $criterion): void {
                    GridEloquentFilters::applySubqueryNumeric($q, PurchaseOrder::linesAwaitingQcExpression(), [], $criterion);
                },
            ),
        ]);
    }

    private function historyGridColumnMap(): GridColumnMap
    {
        return GridColumnMap::make([
            GridColumn::text(
                key: 'po_number',
                dbColumn: null,
                searchable: true,
                filterable: true,
                sortable: false,
                searchUsing: static function (Builder $q, string $term): void {
                    $q->whereHas('purchaseOrder', static function (Builder $rel) use ($term): void {
                        GridQueryApplier::applyLike($rel, 'purchase_orders.po_number', $term);
                    });
                },
                filterUsing: static function (Builder $q, GridFilterCriterion $criterion): void {
                    GridEloquentFilters::applyRelatedText($q, 'purchaseOrder', 'purchase_orders.po_number', $criterion);
                },
            ),
            GridColumn::text(
                key: 'supplier_name',
                dbColumn: null,
                searchable: true,
                filterable: true,
                sortable: false,
                searchUsing: static function (Builder $q, string $term): void {
                    $q->whereHas('purchaseOrder.supplier', static function (Builder $rel) use ($term): void {
                        GridQueryApplier::applyLike($rel, 'users.name', $term);
                    });
                },
                filterUsing: static function (Builder $q, GridFilterCriterion $criterion): void {
                    GridEloquentFilters::applyRelatedText($q, 'purchaseOrder.supplier', 'users.name', $criterion);
                },
            ),
            GridColumn::datetime('inspected_at', 'qc_inspections.inspected_at', filterable: true, sortable: true),
            GridColumn::enum('status', 'qc_inspections.status', ['ok', 'ng'], searchable: false, filterable: true, sortable: true),
            GridColumn::text(
                key: 'inspector_name',
                dbColumn: null,
                searchable: true,
                filterable: true,
                sortable: false,
                searchUsing: static function (Builder $q, string $term): void {
                    $q->whereHas('inspector', static function (Builder $rel) use ($term): void {
                        GridQueryApplier::applyLike($rel, 'users.name', $term);
                    });
                },
                filterUsing: static function (Builder $q, GridFilterCriterion $criterion): void {
                    GridEloquentFilters::applyRelatedText($q, 'inspector', 'users.name', $criterion);
                },
            ),
        ]);
    }

    /**
     * Start inspection form.
     */
    public function create(Request $request, $po_id)
    {
        $po = PurchaseOrder::with(['supplier', 'shipmentItems.shipment'])->findOrFail($po_id);

        if (! in_array($po->status, ['waiting_qc', 'claim_needed'], true)) {
            return redirect()->route('qc.inspections.index')->with('error', __('qc.copy.this_po_is_not_in_waiting_qc_status'));
        }

        $shipment = null;
        if ($request->filled('shipment_id')) {
            $rawShipmentId = $request->query('shipment_id');
            $shipment = (new Shipment)->resolveRouteBinding($rawShipmentId);

            if (! $shipment) {
                return redirect()->route('qc.inspections.index')->with('error', __('qc.copy.the_specified_shipment_could_not_be_found'));
            }
        }

        if (! $shipment) {
            $inspectedShipmentIds = QcInspection::where('po_id', $po->id)
                ->whereNotNull('shipment_id')
                ->pluck('shipment_id')
                ->all();

            $shipment = $po->shipments()
                ->first(fn ($s) => $s->status === Shipment::STATUS_ARRIVED && ! in_array($s->id, $inspectedShipmentIds, true));
        }

        if ($shipment) {
            $hasPoItems = $shipment->items()->where('purchase_order_id', $po->id)->exists();
            if (! $hasPoItems) {
                return redirect()->route('qc.inspections.index')->with('error', __('qc.copy.the_specified_shipment_does_not_contain_items_for_this_po'));
            }

            if (QcInspection::where('po_id', $po->id)->where('shipment_id', $shipment->id)->exists()) {
                return redirect()->route('qc.inspections.index')->with('error', __('qc.feedback.already_inspected', ['po' => $po->po_number]));
            }
        } else {
            if (QcInspection::where('po_id', $po->id)->whereNull('shipment_id')->exists()) {
                return redirect()->route('qc.inspections.index')->with('error', __('qc.copy.this_po_has_already_been_inspected'));
            }
        }

        return view('qc.inspections.create', [
            'po' => $po,
            'shipment' => $shipment,
            'lines' => $this->entryLines($po, $shipment),
            'photoLimit' => FileInspectionService::maxFilesPerRequest(),
        ]);
    }

    /**
     * The lines of the entry form, one per material: what the shipment brought for this PO, or every
     * quoted material when the PO was received without a shipment. Measurements are keyed by the
     * dimensions the shape uses plus weight per unit.
     *
     * @return list<array{pr_item_id: int, material: string, shape: ?string, shape_known: bool, quantity: int, consignment_weight: ?string, measurements: array<string, array{value: ?string, display: string, source: string, requested: ?string}>}>
     */
    private function entryLines(PurchaseOrder $po, ?Shipment $shipment): array
    {
        $rows = $shipment
            ? $shipment->items()->where('purchase_order_id', $po->id)->with('quotationItem.prItem')->orderBy('id')->get()
                ->map(static fn (ShipmentItem $line): array => [$line->quotationItem, $line])
            : $po->load('quotations.items.prItem')->quotations->flatMap(static fn ($quotation) => $quotation->items)
                ->map(static fn (QuotationItem $item): array => [$item, null]);

        return $rows->map(static function (array $row): array {
            [$quotationItem, $shipmentItem] = $row;
            $prItem = $quotationItem->prItem;
            $shape = PrItem::canonicalShape($prItem->shape);
            $weight = $prItem->weight_needed === null ? null : NumberFormat::maxDecimals($prItem->weight_needed, 4);

            return [
                'pr_item_id' => $prItem->id,
                'material' => (string) $prItem->material_name,
                'shape' => $shape === null ? $prItem->shape : PrItem::shapeLabel($shape),
                'shape_known' => $shape !== null,
                'quantity' => (int) ($shipmentItem?->shipped_qty ?? $prItem->quantity_value),
                'consignment_weight' => $shipmentItem?->actual_weight_kg,
                'measurements' => [
                    ...$quotationItem->orderedSpecification(),
                    'weight' => ['value' => $weight, 'display' => $weight ?? '-', 'source' => 'requested', 'requested' => $weight],
                ],
            ];
        })->values()->all();
    }

    /**
     * Save inspection results.
     */
    public function store(Request $request, $po_id, QcInspectionSubmissionService $submissionService)
    {
        $po = PurchaseOrder::with(['quotations.items.prItem'])->findOrFail($po_id);
        $poPrItems = $po->quotations
            ->flatMap(fn ($quotation) => $quotation->items->pluck('prItem'))
            ->filter()
            ->keyBy('id');

        $validated = StoreQcInspectionRequest::validateFor($request, $poPrItems);

        try {
            $inspection = $submissionService->submit($request, $po_id, $poPrItems, $validated);

            if ($request->expectsJson()) {
                $request->session()->flash('success', __('qc.copy.inspection_result_successfully_saved'));

                return response()->json(['redirect' => route('qc.inspections.show', $inspection)]);
            }

            return redirect()->route('qc.inspections.show', $inspection)->with('success', __('qc.copy.inspection_result_successfully_saved'));
        } catch (ValidationException $e) {
            throw $e;
        } catch (\DomainException|BusinessRuleViolation $e) {
            if ($request->expectsJson()) {
                throw ValidationException::withMessages(['attachments' => $e->getMessage()]);
            }

            return back()->withInput()->with('error', $e->getMessage());
        } catch (\Throwable $e) {
            Log::error('QC Inspection store failed', [
                'po_id' => $po_id,
                'user_id' => auth()->id(),
                'exception' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
            ]);

            if ($request->expectsJson()) {
                return response()->json([
                    'message' => __('qc.copy.an_error_occurred_while_saving_the_inspection_please_try_again'),
                ], 500);
            }

            return back()->withInput()->with('error', __('qc.copy.an_error_occurred_while_saving_the_inspection_please_try_again'));
        }
    }

    /**
     * Display inspection details.
     */
    public function show($id)
    {
        $inspection = QcInspection::with([
            'purchaseOrder.supplier',
            'shipment',
            'inspector',
            'items.prItem',
            'items.shipmentItem.quotationItem.prItem',
            'attachments',
        ])->findOrFail($id);

        $recordNav = PurchasingNavigation::recordWindowNavigation('qc.inspections.index', 'qc.inspections.show', $inspection->getRouteKey());

        return view('qc.inspections.show', [
            'inspection' => $inspection,
            'recordNav' => $recordNav,
            'photoLimit' => FileInspectionService::maxFilesPerRequest(),
        ]);
    }

    /**
     * Check if the PO is fully fulfilled and all deliveries have passed QC inspection.
     */
    protected function isPoFullyFulfilledAndInspected(PurchaseOrder $po, ?Shipment $currentShipment = null): bool
    {
        return $po->isFullyFulfilledAndInspected($currentShipment);
    }

    /**
     * Add evidence photos for a saved NG inspection.
     */
    public function storeAttachments(Request $request, $id, QcInspectionSubmissionService $submissionService)
    {
        $inspection = QcInspection::findOrFail($id);

        if ($inspection->status !== 'ng') {
            return back()->with('error', __('qc.copy.evidence_photos_can_only_be_added_for_ng_inspections'));
        }

        $request->validate([
            'attachments' => 'required|array|min:1',
            'attachments.*' => 'required|file|mimes:jpg,jpeg,png|max:10240',
        ], [
            'attachments.required' => __('qc.copy.select_at_least_1_ng_evidence_photo'),
            'attachments.min' => __('qc.copy.select_at_least_1_ng_evidence_photo'),
            'attachments.*.mimes' => __('qc.copy.ng_evidence_photos_must_be_jpg_jpeg_or_png_files'),
            'attachments.*.max' => __('qc.copy.each_ng_evidence_photo_must_not_exceed_10mb'),
        ]);

        try {
            $submissionService->storeAdditionalAttachments($request, $inspection);
        } catch (ValidationException $e) {
            throw $e;
        } catch (\Throwable $e) {
            Log::error('QC Inspection storeAttachments failed', [
                'inspection_id' => $id,
                'exception' => $e->getMessage(),
            ]);

            if ($request->expectsJson()) {
                return response()->json([
                    'message' => __('qc.copy.failed_to_save_evidence_photos_please_try_again'),
                ], 500);
            }

            return back()->with('error', __('qc.copy.failed_to_save_evidence_photos_please_try_again'));
        }

        if ($request->expectsJson()) {
            $request->session()->flash('success', __('qc.copy.qc_evidence_photos_successfully_added'));

            return response()->json(['redirect' => route('qc.inspections.show', $inspection)]);
        }

        return back()->with('success', __('qc.copy.qc_evidence_photos_successfully_added'));
    }
}
