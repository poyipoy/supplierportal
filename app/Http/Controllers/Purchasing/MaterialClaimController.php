<?php

namespace App\Http\Controllers\Purchasing;

use App\Enums\MaterialClaimStatus;
use App\Exceptions\BusinessRuleException;
use App\Exceptions\BusinessRuleViolation;
use App\Http\Controllers\Controller;
use App\Models\MaterialClaim;
use App\Models\PurchaseOrder;
use App\Models\QcInspection;
use App\Models\User;
use App\Services\NotificationService;
use App\Services\Procurement\MaterialClaimStateEngine;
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
use App\Support\NotificationCategory;
use App\Support\PortalPath;
use App\Support\PurchasingNavigation;
use App\Support\StatusHelper;
use App\Support\Ui\RowAction;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Yajra\DataTables\Facades\DataTables;

class MaterialClaimController extends Controller
{
    public function __construct(private readonly NotificationService $notifications) {}

    public function index(Request $request, UserPreferenceService $preferences)
    {
        // Counts for tab badges
        $actionCount = PurchaseOrder::where('status', 'claim_needed')
            ->whereDoesntHave('materialClaims', function ($q) {
                $q->whereIn('status', ['pending', 'responded', 'escalated']);
            })->count();

        $historyCount = MaterialClaim::count();

        $userPrefs = $request->user() ? $preferences->for($request->user()) : [];
        $pageSize = (int) ($userPrefs['page_size'] ?? GridRequest::DEFAULT_PAGE_SIZE);
        $actionTableViewPayload = TableViewRegistry::ssrPayload($request->user(), 'purchasing.claims.action_needed', $request);
        $actionGridColumns = $this->actionGridColumnDefinitions();
        $historyTableViewPayload = TableViewRegistry::ssrPayload($request->user(), 'purchasing.claims.history', $request);
        $historyGridColumns = $this->historyGridColumnDefinitions();

        return view('purchasing.claims.index', compact(
            'actionCount',
            'historyCount',
            'pageSize',
            'actionTableViewPayload',
            'actionGridColumns',
            'historyTableViewPayload',
            'historyGridColumns',
        ));
    }

    public function dataActionNeeded(Request $request)
    {
        $query = PurchaseOrder::with([
            'supplier:id,name',
            // PUR-08: has_any_claim counts soft-deleted claims, matching claims.store.
            'qcInspections' => fn ($query) => $query
                ->withExists(['materialClaims as has_any_claim' => fn ($claims) => $claims->withTrashed()])
                ->orderByDesc('inspected_at')
                ->orderByDesc('id'),
        ])
            ->where('status', 'claim_needed')
            ->whereDoesntHave('materialClaims', function ($q) {
                $q->whereIn('status', ['pending', 'responded', 'escalated']);
            });

        return DataTables::eloquent($query)
            ->addColumn('po_number_display', fn ($po) => $po->po_number)
            ->addColumn('supplier_name', fn ($po) => $po->supplier->name ?? '-')
            ->addColumn('inspection_date', fn ($po) => $po->qcInspections->first()?->inspected_at ? BusinessTime::format($po->qcInspections->first()->inspected_at, 'd M Y', false) : '-')
            ->addColumn('status_badge', fn ($po) => StatusHelper::badge(
                StatusHelper::poBadge($po->status),
                StatusHelper::poLabel($po->status)
            ))
            ->addColumn('action', function ($po) {
                // The claim target is the latest NG inspection without any claim.
                $target = $po->qcInspections->first(fn ($inspection) => $inspection->status === 'ng' && ! $inspection->has_any_claim);
                if ($target) {
                    return RowAction::link(
                        PurchasingNavigation::toRoute('purchasing.claims.create', $target),
                        'Create Claim',
                        'danger',
                        $po->po_number
                    );
                }

                return '-';
            })
            ->rawColumns(['status_badge', 'action'])
            ->only(['id', 'po_number_display', 'supplier_name', 'inspection_date', 'status_badge', 'action'])
            ->make(true);
    }

    public function dataHistory(Request $request, RegionalDisplayFormatter $regionalFormatter)
    {
        $query = MaterialClaim::with(['purchaseOrder:id,po_number,supplier_id', 'purchaseOrder.supplier:id,name', 'inspection']);

        $payload = DataTables::eloquent($query)
            ->defaultOrder(fn ($query) => $query->orderBy('material_claims.created_at', 'desc'))
            ->setRowId(fn (MaterialClaim $c): string => $c->getRouteKey())
            ->addColumn('claim_id', fn ($c) => $c->claim_number)
            ->addColumn('po_number', fn ($c) => $c->purchaseOrder->po_number ?? '-')
            ->addColumn('supplier_name', fn ($c) => $c->purchaseOrder->supplier->name ?? '-')
            ->addColumn('created_date', fn ($c) => BusinessTime::format($c->created_at, 'd M Y', false))
            ->addColumn('deadline_display', function ($c) use ($regionalFormatter) {
                $meta = StatusHelper::claimDeadlineMeta($c->deadline, $c->status);
                $date = $c->deadline ? $regionalFormatter->date($c->deadline, 'human') : '-';

                return '<div class="tw:flex tw:flex-col tw:items-start tw:gap-1">'
                    .'<span>'.e($date).'</span>'
                    .StatusHelper::badgeWithTooltip($meta['class'], $meta['label'], $meta['description'])
                    .'</div>';
            })
            ->addColumn('status_badge', function ($c) {
                return StatusHelper::badge(
                    StatusHelper::claimBadge($c->status),
                    StatusHelper::claimLabel($c->status)
                );
            })
            ->addColumn('action', fn ($c) => RowAction::detail(PurchasingNavigation::toRoute('purchasing.claims.show', $c), $c->claim_number))
            ->rawColumns(['deadline_display', 'status_badge', 'action'])
            ->only(['DT_RowId', 'id', 'claim_id', 'po_number', 'supplier_name', 'created_date', 'deadline_display', 'status_badge', 'action'])
            ->toArray();

        PurchasingNavigation::rememberRecordWindowFromDataTable('purchasing.claims.index', $payload, $request);

        return response()->json($payload);
    }

    /**
     * Structured, typed, zero-raw-HTML AG Grid endpoint for Purchasing Claims (Action Needed tab).
     */
    public function gridDataAction(Request $request): GridResponse
    {
        $gridRequest = GridRequest::fromHttpRequest($request);

        $query = PurchaseOrder::query()
            ->with([
                'supplier:id,name',
                'qcInspections' => fn ($query) => $query
                    ->withExists(['materialClaims as has_any_claim' => fn ($claims) => $claims->withTrashed()])
                    ->orderByDesc('inspected_at')
                    ->orderByDesc('id'),
            ])
            ->where('purchase_orders.status', 'claim_needed')
            ->whereDoesntHave('materialClaims', static function (Builder $q): void {
                $q->whereIn('status', ['pending', 'responded', 'escalated']);
            });

        $page = GridQueryApplier::apply(
            query: $query,
            request: $gridRequest,
            columns: $this->actionGridColumnMap(),
            defaultOrder: static function (Builder $q): void {
                $q->orderByDesc('purchase_orders.updated_at');
            },
            tieBreaker: static function (Builder $q): void {
                $q->orderByDesc('purchase_orders.id');
            },
        );

        return GridResponse::fromPage(
            page: $page,
            rowMapper: function (PurchaseOrder $po) use ($request): array {
                $latestInspection = $po->qcInspections->first();
                $target = $po->qcInspections->first(static fn ($inspection): bool => $inspection->status === 'ng' && ! $inspection->has_any_claim);
                $actions = [];

                if ($target) {
                    $actions[] = GridAction::make(
                        key: 'create_claim',
                        label: __('claims.copy.submit_material_claim'),
                        url: PortalPath::httpPath(PurchasingNavigation::toRoute('purchasing.claims.create', $target, false), $request),
                        method: 'GET',
                        primary: true,
                        tone: 'danger',
                        icon: 'shield-alert',
                    );
                }

                return GridResponse::row(
                    id: (string) $po->getRouteKey(),
                    cells: [
                        'po_number' => GridCells::text($po->po_number, $po->po_number),
                        'supplier_name' => GridCells::text($po->supplier?->name, $po->supplier?->name ?? '—'),
                        'inspection_date' => GridCells::date(
                            $latestInspection?->inspected_at ? BusinessTime::toBusiness($latestInspection->inspected_at)->toDateString() : null,
                            $latestInspection?->inspected_at ? BusinessTime::format($latestInspection->inspected_at, 'd M Y', false) : '—',
                        ),
                        'status' => GridCells::status(
                            (string) $po->status,
                            StatusHelper::poLabel($po->status),
                            StatusHelper::poTone($po->status),
                        ),
                    ],
                    actions: $actions,
                );
            },
        );
    }

    /**
     * Structured, typed, zero-raw-HTML AG Grid endpoint for Purchasing Claims (History tab).
     */
    public function gridDataHistory(Request $request, RegionalDisplayFormatter $regionalFormatter): GridResponse
    {
        $gridRequest = GridRequest::fromHttpRequest($request);
        $query = MaterialClaim::query()->with([
            'purchaseOrder:id,po_number,supplier_id',
            'purchaseOrder.supplier:id,name',
            'inspection',
        ]);

        $page = GridQueryApplier::apply(
            query: $query,
            request: $gridRequest,
            columns: $this->historyGridColumnMap(),
            defaultOrder: static function (Builder $q): void {
                $q->orderByDesc('material_claims.created_at');
            },
            tieBreaker: static function (Builder $q): void {
                $q->orderByDesc('material_claims.id');
            },
        );

        PurchasingNavigation::rememberRecordWindow(
            'purchasing.claims.index',
            $page->rows->map(static fn (MaterialClaim $c): string => (string) $c->getRouteKey())->all(),
        );

        return GridResponse::fromPage(
            page: $page,
            rowMapper: function (MaterialClaim $claim) use ($request, $regionalFormatter): array {
                $detailUrl = PortalPath::httpPath(PurchasingNavigation::toRoute('purchasing.claims.show', $claim, false), $request);
                $deadlineMeta = StatusHelper::claimDeadlineMeta($claim->deadline, $claim->status);
                $deadlineDate = $claim->deadline ? $regionalFormatter->date($claim->deadline, 'human') : '—';
                $deadlineTone = StatusHelper::toneFromBadge($deadlineMeta['class']);

                return GridResponse::row(
                    id: (string) $claim->getRouteKey(),
                    cells: [
                        'claim_number' => GridCells::link($claim->claim_number, $detailUrl, $claim->claim_number),
                        'po_number' => GridCells::text($claim->purchaseOrder?->po_number, $claim->purchaseOrder?->po_number ?? '—'),
                        'supplier_name' => GridCells::text($claim->purchaseOrder?->supplier?->name, $claim->purchaseOrder?->supplier?->name ?? '—'),
                        'created_at' => GridCells::date(
                            $claim->created_at ? BusinessTime::toBusiness($claim->created_at)->toDateString() : null,
                            $claim->created_at ? BusinessTime::format($claim->created_at, 'd M Y', false) : '—',
                        ),
                        'deadline' => GridCells::status(
                            raw: $claim->deadline?->toDateString(),
                            label: $deadlineDate.' · '.$deadlineMeta['label'],
                            tone: $deadlineTone,
                            tooltip: $deadlineMeta['description'],
                        ),
                        'status' => GridCells::status(
                            (string) $claim->status,
                            StatusHelper::claimLabel($claim->status),
                            StatusHelper::claimTone($claim->status),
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
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function actionGridColumnDefinitions(): array
    {
        return [
            [
                'field' => 'po_number',
                'headerName' => __('claims.copy.po_number'),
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
                'headerName' => __('claims.copy.supplier'),
                'type' => 'text',
                'filter' => 'text',
                'sortable' => false,
                'width' => 220,
                'minWidth' => 160,
            ],
            [
                'field' => 'inspection_date',
                'headerName' => __('claims.copy.inspection_date'),
                'type' => 'date',
                'filter' => false,
                'sortable' => false,
                'width' => 155,
                'minWidth' => 130,
            ],
            [
                'field' => 'status',
                'headerName' => __('claims.copy.po_status'),
                'type' => 'status',
                'filter' => 'select',
                'filterOptions' => [
                    ['value' => 'claim_needed', 'label' => StatusHelper::poLabel('claim_needed')],
                    ['value' => 'waiting_qc', 'label' => StatusHelper::poLabel('waiting_qc')],
                ],
                'sortable' => true,
                'width' => 160,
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

    /**
     * @return list<array<string, mixed>>
     */
    private function historyGridColumnDefinitions(): array
    {
        $statusValues = ['pending', 'in_progress', 'responded', 'resolved', 'escalated', 'rejected', 'closed'];
        $statusOptions = array_map(
            static fn (string $st): array => ['value' => $st, 'label' => StatusHelper::claimLabel($st)],
            $statusValues,
        );

        return [
            [
                'field' => 'claim_number',
                'headerName' => __('claims.copy.claim_id'),
                'type' => 'link',
                'filter' => 'text',
                'sortable' => true,
                'pinned' => 'left',
                'lockPinned' => true,
                'lockVisible' => true,
                'width' => 165,
                'minWidth' => 135,
            ],
            [
                'field' => 'po_number',
                'headerName' => __('claims.copy.po_number'),
                'type' => 'text',
                'filter' => 'text',
                'sortable' => false,
                'width' => 175,
                'minWidth' => 140,
            ],
            [
                'field' => 'supplier_name',
                'headerName' => __('claims.copy.supplier'),
                'type' => 'text',
                'filter' => 'text',
                'sortable' => false,
                'width' => 200,
                'minWidth' => 150,
            ],
            [
                'field' => 'created_at',
                'headerName' => __('claims.copy.date_submitted'),
                'type' => 'date',
                'filter' => 'date',
                'sortable' => true,
                'width' => 145,
                'minWidth' => 125,
            ],
            [
                'field' => 'deadline',
                'headerName' => __('claims.copy.response_deadline'),
                'type' => 'status',
                'filter' => 'date',
                'sortable' => true,
                'width' => 225,
                'minWidth' => 170,
            ],
            [
                'field' => 'status',
                'headerName' => __('claims.copy.claim_status'),
                'type' => 'status',
                'filter' => 'select',
                'filterOptions' => $statusOptions,
                'sortable' => true,
                'width' => 150,
                'minWidth' => 125,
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

    private function actionGridColumnMap(): GridColumnMap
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
            GridColumn::enum('status', 'purchase_orders.status', ['claim_needed', 'waiting_qc'], searchable: false, filterable: true, sortable: true),
        ]);
    }

    private function historyGridColumnMap(): GridColumnMap
    {
        return GridColumnMap::make([
            GridColumn::text(
                key: 'claim_number',
                dbColumn: 'material_claims.id',
                searchable: true,
                filterable: true,
                sortable: true,
                searchUsing: static function (Builder $q, string $term): void {
                    GridEloquentFilters::applyClaimNumberSearch($q, $term);
                },
                filterUsing: static function (Builder $q, GridFilterCriterion $criterion): void {
                    GridEloquentFilters::applyClaimNumberFilter($q, $criterion);
                },
            ),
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
            GridColumn::datetime('created_at', 'material_claims.created_at', filterable: true, sortable: true),
            GridColumn::date('deadline', 'material_claims.deadline', filterable: true, sortable: true),
            GridColumn::enum(
                'status',
                'material_claims.status',
                ['pending', 'in_progress', 'responded', 'resolved', 'escalated', 'rejected', 'closed'],
                searchable: false,
                filterable: true,
                sortable: true,
            ),
        ]);
    }

    public function create($inspection_id)
    {
        $inspection = QcInspection::with(['purchaseOrder.supplier', 'items.prItem', 'attachments'])
            ->findOrFail($inspection_id);

        if ($inspection->status !== 'ng') {
            return redirect(PurchasingNavigation::backUrl('purchasing.claims.index'))->with('error', __('claims.copy.this_inspection_is_not_ng_and_does_not_require_a_claim'));
        }

        // One inspection has one claim lifecycle, including resolved history.
        if (MaterialClaim::withTrashed()->where('inspection_id', $inspection_id)->exists()) {
            return redirect(PurchasingNavigation::backUrl('purchasing.claims.index'))->with('error', __('claims.copy.a_claim_has_already_been_created_for_this_inspection'));
        }

        return view('purchasing.claims.create', compact('inspection'));
    }

    public function store(Request $request)
    {
        $request->validate([
            'inspection_id' => 'required|exists:qc_inspections,id',
            'description' => 'required|string',
            'resolution_expected' => 'required|string',
            'deadline' => 'required|date|after:today',
        ]);

        $inspectionReference = QcInspection::findOrFail($request->inspection_id);
        [$claim, $inspection] = DB::transaction(function () use ($request, $inspectionReference) {
            $po = PurchaseOrder::whereKey($inspectionReference->po_id)->lockForUpdate()->firstOrFail();
            $inspection = QcInspection::whereKey($inspectionReference->id)
                ->where('po_id', $po->id)->lockForUpdate()->firstOrFail();
            $inspection->setRelation('purchaseOrder', $po->load('supplier'));

            if ($inspection->status !== 'ng') {
                throw ValidationException::withMessages([
                    'inspection_id' => __('claims.copy.only_ng_inspections_can_be_claimed'),
                ]);
            }

            if (! $inspection->purchaseOrder) {
                throw ValidationException::withMessages([
                    'inspection_id' => __('claims.copy.inspection_po_was_not_found'),
                ]);
            }

            if (MaterialClaim::withTrashed()->where('inspection_id', $inspection->id)
                ->orderBy('id')->lockForUpdate()->get()->isNotEmpty()) {
                throw ValidationException::withMessages([
                    'inspection_id' => __('claims.copy.a_claim_already_exists_for_this_inspection_including_resolved_history'),
                ]);
            }

            $claim = MaterialClaim::create([
                'inspection_id' => $inspection->id,
                'po_id' => $inspection->po_id,
                'submitted_by' => auth()->id(),
                'supplier_id' => $inspection->purchaseOrder->supplier_id,
                'status' => 'pending',
                'description' => $request->description,
                'resolution_expected' => $request->resolution_expected,
                'deadline' => $request->deadline,
            ]);

            $po->reconcileOperationalStatus();

            return [$claim, $inspection];
        });

        // Notify the supplier.
        $supplierUser = $inspection->purchaseOrder->supplier;
        if ($supplierUser) {
            $this->notifications->send(
                $supplierUser,
                'claim.created',
                "claim.created:{$claim->id}",
                'claims.copy.new_material_claim',
                'claims.notify.created_body',
                route('supplier.claims.show', $claim, absolute: false),
                'octagon-alert text-danger',
                [
                    'category' => NotificationCategory::OTHER,
                    'claim_id' => $claim->id,
                    'inspection_id' => $claim->inspection_id,
                    'po_id' => $claim->po_id,
                    'po_number' => $inspection->purchaseOrder->po_number,
                ],
                replace: ['po' => $inspection->purchaseOrder->po_number],
                localizedReplace: ['deadline' => '@date:'.Carbon::parse($claim->deadline)->toDateString()],
            );
        }

        $showParameters = [$claim];
        if (PurchasingNavigation::isSafeUrl($request->input('return_url'))) {
            $showParameters['return_url'] = $request->input('return_url');
        }

        return redirect()->route('purchasing.claims.show', $showParameters)->with('success', __('claims.copy.claim_successfully_sent_to_the_supplier'));
    }

    public function show($id)
    {
        $claim = MaterialClaim::with([
            'purchaseOrder.supplier',
            'inspection.items.prItem',
            'inspection.attachments',
            'submitter',
        ])->findOrFail($id);

        $recordNav = PurchasingNavigation::recordWindowNavigation(
            'purchasing.claims.index',
            'purchasing.claims.show',
            $claim->getRouteKey(),
        );

        return view('purchasing.claims.show', compact('claim', 'recordNav'));
    }

    public function resolve($id)
    {
        $claimReference = MaterialClaim::findOrFail($id);

        try {
            $claim = DB::transaction(function () use ($claimReference) {
                $po = $claimReference->po_id
                    ? PurchaseOrder::whereKey($claimReference->po_id)->lockForUpdate()->first()
                    : null;
                QcInspection::withTrashed()->whereKey($claimReference->inspection_id)->lockForUpdate()->firstOrFail();
                $claim = MaterialClaim::whereKey($claimReference->id)->lockForUpdate()->firstOrFail();

                if ($claim->status !== 'responded') {
                    throw new BusinessRuleException(__('claims.copy.only_responded_claims_can_be_resolved'));
                }

                $claim = app(MaterialClaimStateEngine::class)->transition(
                    model: $claim,
                    target: MaterialClaimStatus::RESOLVED,
                    actor: auth()->user()
                );
                $po?->reconcileOperationalStatus();

                return $claim->fresh('purchaseOrder');
            });
        } catch (\DomainException|BusinessRuleViolation $exception) {
            return back()->with('error', $exception->getMessage());
        }

        // Notify supplier: claim completed
        /** @var User $supplierUser */
        $supplierUser = User::find($claim->supplier_id);
        if ($supplierUser) {
            $this->notifications->send(
                $supplierUser,
                'claim.resolved',
                "claim.resolved:{$claim->id}",
                'claims.copy.material_claim_completed',
                'claims.notify.resolved_body',
                route('supplier.claims.show', $claim, absolute: false),
                'check-circle text-success',
                [
                    'category' => NotificationCategory::OTHER,
                    'claim_id' => $claim->id,
                    'inspection_id' => $claim->inspection_id,
                    'po_id' => $claim->po_id,
                    'po_number' => $claim->purchaseOrder->po_number ?? null,
                ],
                ['po' => $claim->purchaseOrder->po_number ?? '-'],
            );
        }

        return back()->with('success', __('claims.copy.claim_has_been_marked_completed'));
    }
}
