<?php

namespace App\Http\Controllers\Supplier;

use App\Http\Controllers\Controller;
use App\Models\Period;
use App\Models\PurchaseRequisition;
use App\Models\Quotation;
use App\Services\RegionalDisplayFormatter;
use App\Services\UserPreferenceService;
use App\Support\Grid\GridAction;
use App\Support\Grid\GridCells;
use App\Support\Grid\GridColumn;
use App\Support\Grid\GridColumnMap;
use App\Support\Grid\GridEloquentFilters;
use App\Support\Grid\GridFilterCriterion;
use App\Support\Grid\GridQueryApplier;
use App\Support\Grid\GridRequest;
use App\Support\Grid\GridResponse;
use App\Support\Grid\QuotationDeadlineGrid;
use App\Support\Grid\TableViewRegistry;
use App\Support\PortalPath;
use App\Support\PurchasingNavigation;
use App\Support\StatusHelper;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

/**
 * Read-only Purchasing Request Overview (Gate 2 SUP-01). Visibility comes from
 * PurchaseRequisition::accessibleBySupplier(); actions come from
 * supplierQuotationAction(), so the overview never offers more than create()/show().
 */
class PurchasingRequestController extends Controller
{
    private const STATUS_FILTERS = ['unresponded', 'draft', 'revision_requested', 'submitted', 'accepted', 'rejected', 'all_unavailable', 'cancelled'];

    private const STATUS_CHIP_TONES = [
        'draft' => 'neutral',
        'revision_requested' => 'warning',
        'submitted' => 'success',
        'accepted' => 'info',
        'rejected' => 'error',
        'all_unavailable' => 'neutral',
    ];

    public function index(Request $request, UserPreferenceService $preferences)
    {
        Gate::authorize('viewAny', Quotation::class);

        $filters = $request->validate([
            'search' => ['nullable', 'string', 'max:100'],
            'period_id' => ['nullable', 'integer', 'min:1'],
            'status' => ['nullable', Rule::in(self::STATUS_FILTERS)],
        ]);

        $supplierId = (int) auth()->id();
        $userPrefs = $request->user() ? $preferences->for($request->user()) : [];
        $pageSize = (int) ($userPrefs['page_size'] ?? GridRequest::DEFAULT_PAGE_SIZE);

        $initialSearch = trim((string) ($filters['search'] ?? ''));
        $initialFilters = [];
        if (! empty($filters['status'])) {
            $initialFilters['status'] = [
                'op' => GridFilterCriterion::OP_EQ,
                'val' => (string) $filters['status'],
            ];
        }

        $scopeChips = [];
        if (! empty($filters['period_id'])) {
            $selectedPeriod = Period::query()
                ->where('id', (int) $filters['period_id'])
                ->whereHas('purchaseRequisitions', fn ($q) => $q->accessibleBySupplier($supplierId))
                ->first();

            $scopeChips[] = [
                'name' => 'period_id',
                'value' => (string) $filters['period_id'],
                'label' => __('supplier_requests.period'),
                'valueLabel' => $selectedPeriod?->display_label ?? (string) $filters['period_id'],
            ];
        }

        return view('supplier.requests.index', [
            'pageSize' => $pageSize,
            'tableViewPayload' => TableViewRegistry::ssrPayload($request->user(), 'supplier.requests', $request),
            'gridColumns' => $this->gridColumnDefinitions(),
            'initialSearch' => $initialSearch,
            'initialFilters' => $initialFilters,
            'scopeChips' => $scopeChips,
        ]);
    }

    /**
     * Structured, typed, zero-raw-HTML AG Grid endpoint for Supplier Purchasing Requests.
     * STRICT ISOLATION: scoped to `PurchaseRequisition::accessibleBySupplier(auth()->id())`.
     */
    public function gridData(Request $request, RegionalDisplayFormatter $regionalFormatter): GridResponse
    {
        Gate::authorize('viewAny', Quotation::class);

        $filters = $request->validate([
            'period_id' => ['nullable', 'integer', 'min:1'],
            'status' => ['nullable', Rule::in(self::STATUS_FILTERS)],
        ]);

        $supplierId = (int) auth()->id();
        $gridRequest = GridRequest::fromHttpRequest($request);

        $query = $this->accessibleQuery($supplierId)
            ->with('period:id,name,month,year')
            ->withCount('items');

        if (! empty($filters['period_id'])) {
            $query->where('purchase_requisitions.period_id', (int) $filters['period_id']);
        }
        if (! empty($filters['status'])) {
            self::applySupplierQuotationStatusFilter($query, $supplierId, (string) $filters['status']);
        }

        $page = GridQueryApplier::apply(
            query: $query,
            request: $gridRequest,
            columns: $this->gridColumnMap($supplierId),
            defaultOrder: static function (Builder $q): void {
                $q->orderByDesc('purchase_requisitions.updated_at');
            },
            tieBreaker: static function (Builder $q): void {
                $q->orderByDesc('purchase_requisitions.id');
            },
        );

        $response = GridResponse::fromPage(
            page: $page,
            rowMapper: function (PurchaseRequisition $pr) use ($request, $supplierId, $regionalFormatter): array {
                $isCancelled = $pr->isCancelledForSupplier($supplierId);
                $quotation = $pr->quotations->first();
                $quotationStatus = $quotation?->status;
                $effectiveStatus = $isCancelled ? 'cancelled' : ($quotationStatus ? (string) $quotationStatus : 'unresponded');

                $detailUrl = PortalPath::routePath('supplier.requests.show', $pr, $request);

                $statusCell = match (true) {
                    $isCancelled => GridCells::status('cancelled', __('status.pr.cancelled'), 'error', 'x-circle'),
                    $quotationStatus !== null => GridCells::status(
                        (string) $quotationStatus,
                        StatusHelper::quotationLabel((string) $quotationStatus),
                        self::STATUS_CHIP_TONES[(string) $quotationStatus] ?? 'neutral',
                    ),
                    default => GridCells::status('unresponded', __('supplier_requests.not_responded'), 'error'),
                };

                $itemCount = (int) $pr->items_count;
                $itemCountCell = $isCancelled
                    ? GridCells::number(raw: null, formatted: '—', maxDecimals: 0)
                    : GridCells::number(
                        raw: $itemCount,
                        formatted: trans_choice('supplier_requests.item_count', $itemCount, ['count' => $itemCount]),
                        maxDecimals: 0,
                    );

                return GridResponse::row(
                    id: $pr->getRouteKey(),
                    cells: [
                        'pr_number' => GridCells::link($pr->pr_number, $detailUrl, $pr->pr_number ?? '—'),
                        'period_name' => GridCells::text($pr->period?->display_label, $pr->period?->display_label ?? '—'),
                        'updated_at' => GridCells::datetime(
                            $pr->updated_at,
                            $pr->updated_at ? $regionalFormatter->timestamp($pr->updated_at, 'datetime') : '—',
                        ),
                        'quotation_deadline_at' => $isCancelled
                            ? GridCells::datetime(null, '—', tz: '')
                            : QuotationDeadlineGrid::cell($pr->quotation_deadline_at, (string) $pr->status, $regionalFormatter),
                        'item_count' => $itemCountCell,
                        'status' => $statusCell,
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
                    mmtRef: (string) ($pr->pr_number ?? $pr->getRouteKey()),
                    smartPanelUrl: PortalPath::routePath('context-panel.show', ['entityType' => 'import-pr', 'hash' => $pr->getRouteKey()], $request),
                );
            },
        );

        PurchasingNavigation::rememberRowWindow('supplier.requests.index', $response->rows);

        return $response;
    }

    public function show($pr_id)
    {
        Gate::authorize('viewAny', Quotation::class);
        $supplierId = (int) auth()->id();

        $pr = $this->accessibleQuery($supplierId)
            ->with([
                'period',
                'cancelledInvitedSuppliers' => fn ($q) => $q->where('users.id', $supplierId),
            ])
            ->findOrFail($pr_id);

        $recordNav = PurchasingNavigation::recordWindowNavigation('supplier.requests.index', 'supplier.requests.show', $pr->getRouteKey());

        $isCancelledForSupplier = $pr->isCancelledForSupplier($supplierId);
        if ($isCancelledForSupplier) {
            $cancelledAt = $pr->supplierCancelledAt($supplierId);
            $action = ['type' => null, 'url' => null, 'quotation' => null];

            return view('supplier.requests.show', compact('pr', 'action', 'isCancelledForSupplier', 'cancelledAt', 'recordNav'));
        }

        $pr->load(['items' => fn ($q) => $q->orderBy('id')]);
        $action = $pr->supplierQuotationAction(auth()->user());
        $cancelledAt = null;

        return view('supplier.requests.show', compact('pr', 'action', 'isCancelledForSupplier', 'cancelledAt', 'recordNav'));
    }

    /** Only the supplier's own quotation and invitation flags; never the full invitation list. */
    private function accessibleQuery(int $supplierId): Builder
    {
        return PurchaseRequisition::query()
            ->accessibleBySupplier($supplierId)
            ->with(['quotations' => fn ($q) => $q->where('supplier_id', $supplierId)])
            ->withExists([
                'allInvitedSuppliers as has_any_invitations',
                'invitedSuppliers as has_invitations',
                'invitedSuppliers as is_invited' => fn ($q) => $q->where('users.id', $supplierId),
                'cancelledInvitedSuppliers as is_cancelled_invitation' => fn ($q) => $q->where('users.id', $supplierId),
            ]);
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function gridColumnDefinitions(): array
    {
        return [
            [
                'field' => 'pr_number',
                'headerName' => __('supplier.copy.pr_number'),
                'type' => 'link',
                'pinned' => 'left',
                'lockPinned' => true,
                'lockPosition' => 'left',
                'required' => true,
                'sortable' => true,
                'filter' => 'text',
                'width' => 196,
                'minWidth' => 156,
            ],
            [
                'field' => 'period_name',
                'headerName' => __('supplier_requests.columns.period'),
                'type' => 'text',
                'sortable' => true,
                'filter' => 'text',
                'width' => 190,
                'minWidth' => 145,
            ],
            [
                'field' => 'updated_at',
                'headerName' => __('supplier_requests.columns.updated'),
                'type' => 'datetime',
                'sortable' => true,
                'filter' => 'date',
                'width' => 185,
                'minWidth' => 156,
            ],
            QuotationDeadlineGrid::definition(),
            [
                'field' => 'item_count',
                'headerName' => __('supplier.copy.items'),
                'type' => 'number',
                'align' => 'end',
                'sortable' => true,
                'filter' => 'number',
                'width' => 132,
                'minWidth' => 104,
            ],
            [
                'field' => 'status',
                'headerName' => __('supplier_requests.columns.my_quotation'),
                'type' => 'status',
                'sortable' => true,
                'filter' => 'select',
                'flex' => 1.2,
                'minWidth' => 196,
                'filterOptions' => [
                    ['value' => 'unresponded', 'label' => __('supplier.copy.awaiting_quotation')],
                    ['value' => 'draft', 'label' => StatusHelper::quotationLabel('draft')],
                    ['value' => 'revision_requested', 'label' => StatusHelper::quotationLabel('revision_requested')],
                    ['value' => 'submitted', 'label' => StatusHelper::quotationLabel('submitted')],
                    ['value' => 'accepted', 'label' => StatusHelper::quotationLabel('accepted')],
                    ['value' => 'rejected', 'label' => StatusHelper::quotationLabel('rejected')],
                    ['value' => 'all_unavailable', 'label' => StatusHelper::quotationLabel('all_unavailable')],
                    ['value' => 'cancelled', 'label' => __('status.pr.cancelled')],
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
                'width' => 124,
                'minWidth' => 108,
            ],
        ];
    }

    private function gridColumnMap(int $supplierId): GridColumnMap
    {
        $visibleItemCountSub = "CASE WHEN purchase_requisitions.status = 'cancelled' OR EXISTS (SELECT 1 FROM purchase_requisition_suppliers AS prs_c WHERE prs_c.pr_id = purchase_requisitions.id AND prs_c.supplier_id = ? AND prs_c.cancelled_at IS NOT NULL) THEN NULL ELSE (SELECT COUNT(*) FROM pr_items AS pi_cnt WHERE pi_cnt.pr_id = purchase_requisitions.id) END";
        $effectiveStatusSub = "CASE WHEN purchase_requisitions.status = 'cancelled' OR EXISTS (SELECT 1 FROM purchase_requisition_suppliers AS prs_s WHERE prs_s.pr_id = purchase_requisitions.id AND prs_s.supplier_id = ? AND prs_s.cancelled_at IS NOT NULL) THEN 'cancelled' ELSE COALESCE((SELECT q_st.status FROM quotations AS q_st WHERE q_st.pr_id = purchase_requisitions.id AND q_st.supplier_id = ? AND q_st.deleted_at IS NULL ORDER BY q_st.id DESC LIMIT 1), 'unresponded') END";

        return GridColumnMap::make([
            GridColumn::text(
                key: 'pr_number',
                dbColumn: 'purchase_requisitions.pr_number',
                searchable: true,
                filterable: true,
                sortable: true,
            ),
            GridColumn::text(
                key: 'period_name',
                dbColumn: null,
                searchable: true,
                filterable: true,
                sortable: true,
                searchUsing: static function (Builder $q, string $term): void {
                    GridEloquentFilters::applyPeriodDisplay(
                        $q,
                        'period',
                        new GridFilterCriterion('period_name', GridFilterCriterion::OP_CONTAINS, $term),
                    );
                },
                filterUsing: static function (Builder $q, GridFilterCriterion $criterion): void {
                    GridEloquentFilters::applyPeriodDisplay($q, 'period', $criterion);
                },
                sortUsing: static function (Builder $q, string $dir): void {
                    GridEloquentFilters::applyPeriodOrder($q, $dir, 'purchase_requisitions.period_id');
                },
            ),
            GridColumn::datetime(
                key: 'updated_at',
                dbColumn: 'purchase_requisitions.updated_at',
                filterable: true,
                sortable: true,
            ),
            QuotationDeadlineGrid::supplierColumn($supplierId),
            GridColumn::number(
                key: 'item_count',
                sortable: true,
                sortUsing: static function (Builder $q, string $dir) use ($visibleItemCountSub, $supplierId): void {
                    $direction = strtolower($dir) === 'asc' ? 'ASC' : 'DESC';
                    $q->orderByRaw(
                        "(({$visibleItemCountSub}) IS NULL) ASC, ({$visibleItemCountSub}) {$direction}",
                        [$supplierId, $supplierId],
                    );
                },
                filterable: true,
                filterUsing: static function (Builder $q, GridFilterCriterion $criterion) use ($visibleItemCountSub, $supplierId): void {
                    GridEloquentFilters::applySubqueryNumeric($q, $visibleItemCountSub, [$supplierId], $criterion);
                },
            ),
            GridColumn::enum(
                key: 'status',
                allowedValues: self::STATUS_FILTERS,
                sortable: true,
                sortUsing: static function (Builder $q, string $dir) use ($effectiveStatusSub, $supplierId): void {
                    $direction = strtolower($dir) === 'asc' ? 'ASC' : 'DESC';
                    $q->orderByRaw("({$effectiveStatusSub}) {$direction}", [$supplierId, $supplierId]);
                },
                filterable: true,
                filterUsing: static function (Builder $q, GridFilterCriterion $criterion) use ($supplierId): void {
                    self::applySupplierQuotationStatusCriterion($q, $supplierId, $criterion);
                },
            ),
        ]);
    }

    private static function applySupplierQuotationStatusFilter(Builder $query, int $supplierId, string $status): void
    {
        if ($status === 'cancelled') {
            $query->cancelledForSupplier($supplierId);

            return;
        }

        if ($status === 'unresponded') {
            $query->whereIn('purchase_requisitions.status', ['submitted', 'bidding'])
                ->whereDoesntHave('cancelledInvitedSuppliers', static fn ($s) => $s->where('users.id', $supplierId))
                ->whereDoesntHave('quotations', static fn ($q) => $q->where('supplier_id', $supplierId));

            return;
        }

        $query->whereNot(static fn (Builder $cancelled) => $cancelled->cancelledForSupplier($supplierId))
            ->whereHas('quotations', static function (Builder $q) use ($supplierId, $status): void {
                $q->where('supplier_id', $supplierId)->where('status', $status);
            });
    }

    private static function applySupplierQuotationStatusCriterion(Builder $query, int $supplierId, GridFilterCriterion $criterion): void
    {
        $op = $criterion->op;

        if ($op === GridFilterCriterion::OP_EMPTY) {
            $query->whereRaw('1 = 0');

            return;
        }
        if ($op === GridFilterCriterion::OP_NOT_EMPTY) {
            return;
        }

        if ($op === GridFilterCriterion::OP_IN) {
            $valid = array_values(array_intersect($criterion->values, self::STATUS_FILTERS));
            if ($valid === []) {
                return;
            }
            $query->where(static function (Builder $group) use ($supplierId, $valid): void {
                foreach ($valid as $idx => $status) {
                    $method = $idx === 0 ? 'where' : 'orWhere';
                    $group->{$method}(static function (Builder $branch) use ($supplierId, $status): void {
                        self::applySupplierQuotationStatusFilter($branch, $supplierId, $status);
                    });
                }
            });

            return;
        }

        $val = $criterion->val;
        if ($val === null || ! in_array($val, self::STATUS_FILTERS, true)) {
            return;
        }

        if ($op === GridFilterCriterion::OP_EQ) {
            self::applySupplierQuotationStatusFilter($query, $supplierId, $val);

            return;
        }

        if ($op === GridFilterCriterion::OP_NEQ) {
            $query->whereNot(static function (Builder $branch) use ($supplierId, $val): void {
                self::applySupplierQuotationStatusFilter($branch, $supplierId, $val);
            });
        }
    }
}
