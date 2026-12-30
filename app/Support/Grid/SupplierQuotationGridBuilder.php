<?php

namespace App\Support\Grid;

use App\Http\Requests\Export\Filters\QuotationExportFilters;
use App\Models\Period;
use App\Models\PurchaseRequisition;
use App\Models\Quotation;
use App\Models\User;
use App\Services\RegionalDisplayFormatter;
use App\Support\BusinessTime;
use App\Support\PortalPath;
use App\Support\PurchasingNavigation;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

/**
 * Server-side AG Grid builder for Supplier -> Quotations -> one period (`supplier.quotations.period`):
 * one row per requisition.
 *
 * The caller authorizes the request and passes the supplier the rows belong to.
 */
final class SupplierQuotationGridBuilder
{
    public const TABLE_KEY = 'supplier.quotations.period';

    public function __construct(private readonly RegionalDisplayFormatter $formatter) {}

    /**
     * @return list<array<string, mixed>>
     */
    public function columnDefinitions(): array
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
                'field' => 'updated_at',
                'headerName' => __('supplier.copy.date_issued'),
                'type' => 'datetime',
                'sortable' => true,
                'filter' => 'date',
                'width' => 180,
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
                'headerName' => __('supplier.copy.my_quotation_status'),
                'type' => 'status',
                'sortable' => true,
                'filter' => 'select',
                'flex' => 1.2,
                'minWidth' => 196,
                'filterOptions' => [
                    ['value' => 'unresponded', 'label' => __('supplier.copy.awaiting_quotation')],
                    ['value' => 'draft', 'label' => __('supplier.copy.draft')],
                    ['value' => 'revision_requested', 'label' => __('supplier.copy.revision_requested')],
                    ['value' => 'submitted', 'label' => __('supplier.copy.submitted')],
                    ['value' => 'all_unavailable', 'label' => __('supplier.copy.all_unavailable')],
                    ['value' => 'accepted', 'label' => __('supplier.copy.accepted')],
                    ['value' => 'rejected', 'label' => __('supplier.copy.rejected')],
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
                'width' => 188,
                'minWidth' => 160,
            ],
        ];
    }

    /**
     * @param  int  $supplierId  Owner (`users.id`) every row and count is limited to.
     */
    public function gridResponse(Request $request, Period $period, int $supplierId): GridResponse
    {
        $filters = QuotationExportFilters::validated($request, supplier: true);
        $gridRequest = GridRequest::fromHttpRequest($request);
        $columnMap = $this->columnMap($supplierId);

        $baseQuery = $this->baseQuery($period->id, $supplierId, $filters);

        if ($search = trim((string) ($filters['search'] ?? ''))) {
            $baseQuery->where(static function (Builder $group) use ($search): void {
                GridQueryApplier::applyLike($group, 'purchase_requisitions.pr_number', $search, GridFilterCriterion::OP_CONTAINS, false, 'and');
                GridQueryApplier::applyLike($group, 'purchase_requisitions.updated_at', $search, GridFilterCriterion::OP_CONTAINS, false, 'or');
            });
        }

        $page = GridQueryApplier::apply(
            query: $baseQuery,
            request: $gridRequest,
            columns: $columnMap,
            defaultOrder: static function (Builder $q): void {
                $q->orderByDesc('purchase_requisitions.updated_at');
            },
            tieBreaker: static function (Builder $q): void {
                $q->orderByDesc('purchase_requisitions.id');
            },
        );

        $actor = $request->user();
        // Rows are PRs; only the rows that open a quotation belong to the quotation record window.
        $viewQuotationKeys = [];
        $rows = [];
        foreach ($page->rows as $pr) {
            $rows[] = $this->mapRow($pr, $request, $supplierId, $actor, $viewQuotationKeys);
        }

        PurchasingNavigation::rememberRecordWindow('supplier.quotations.index', $viewQuotationKeys);

        return new GridResponse(
            page: $page,
            rows: $rows,
        );
    }

    /**
     * @param  list<mixed>  $viewQuotationKeys  Collects the quotations the rows open, in row order.
     * @return array<string, mixed>
     */
    private function mapRow(PurchaseRequisition $pr, Request $request, int $supplierId, ?User $actor, array &$viewQuotationKeys): array
    {
        $isCancelled = $pr->isCancelledForSupplier($supplierId);
        $quotation = $pr->quotations->first();
        $effectiveStatus = $isCancelled ? 'cancelled' : ($quotation ? (string) $quotation->status : 'unresponded');

        $actions = [];
        $primaryLinkUrl = null;

        if ($isCancelled) {
            $requestUrl = PortalPath::routePath('supplier.requests.show', $pr, $request);
            $primaryLinkUrl = $requestUrl;
            $actions[] = GridAction::make(
                key: 'detail',
                label: __('common.actions.details'),
                url: $requestUrl,
                primary: true,
                icon: 'eye',
            );
        } else {
            // Delegate write vs read-only action eligibility to the authoritative Gate 2 SUP-01 resolver
            // so de-invited drafts, completed PR drafts, and PO/award-frozen quotations never link to create().
            $resolvedAction = $actor !== null
                ? $pr->supplierQuotationAction($actor)
                : ['type' => null, 'url' => null, 'quotation' => $quotation];
            $createUrl = PortalPath::routePath('supplier.quotations.create', $pr, $request);
            $resolvedQuotation = $resolvedAction['quotation'] ?? $quotation;
            $showUrl = $resolvedQuotation ? PortalPath::routePath('supplier.quotations.show', $resolvedQuotation, $request) : null;

            if ($resolvedAction['type'] === 'create') {
                $primaryLinkUrl = $createUrl;
                $actions[] = GridAction::make(
                    key: 'create_quotation',
                    label: __('supplier.copy.create_quotation'),
                    url: $createUrl,
                    primary: true,
                    tone: 'primary',
                    icon: 'plus',
                );
                $actions[] = GridAction::make(
                    key: 'detail',
                    label: __('supplier.copy.create_quotation'),
                    url: $createUrl,
                    icon: 'eye',
                );
            } elseif ($resolvedAction['type'] === 'continue') {
                $primaryLinkUrl = $createUrl;
                $actions[] = GridAction::make(
                    key: 'continue_quotation',
                    label: __('supplier.copy.continue'),
                    url: $createUrl,
                    primary: true,
                    tone: 'primary',
                    icon: 'pencil',
                );
                $actions[] = GridAction::make(
                    key: 'detail',
                    label: __('supplier.copy.continue'),
                    url: $createUrl,
                    icon: 'eye',
                );
            } elseif ($resolvedAction['type'] === 'revise') {
                $primaryLinkUrl = $createUrl;
                $actions[] = GridAction::make(
                    key: 'revise_quotation',
                    label: __('supplier.copy.revise_quotation'),
                    url: $createUrl,
                    primary: true,
                    tone: 'warning',
                    icon: 'pencil',
                );
                $actions[] = GridAction::make(
                    key: 'detail',
                    label: __('supplier.copy.revise_quotation'),
                    url: $createUrl,
                    icon: 'eye',
                );
            } elseif ($resolvedAction['type'] === 'view' && $showUrl !== null) {
                $viewQuotationKeys[] = $resolvedQuotation->getRouteKey();
                $primaryLinkUrl = $showUrl;
                $actions[] = GridAction::make(
                    key: 'detail',
                    label: __('common.actions.details'),
                    url: $showUrl,
                    primary: true,
                    icon: 'eye',
                );
            }
        }

        $statusCell = match ($effectiveStatus) {
            'cancelled' => GridCells::status('cancelled', __('status.pr.cancelled'), 'error', 'circle-x'),
            'unresponded' => GridCells::status('unresponded', __('supplier.copy.not_responded'), 'error'),
            'draft' => GridCells::status('draft', __('supplier.copy.draft'), 'neutral'),
            'revision_requested' => GridCells::status('revision_requested', __('supplier.copy.revision_requested'), 'warning'),
            'submitted' => GridCells::status(
                raw: 'submitted',
                label: __('supplier.copy.submitted').($quotation?->submitted_at ? ' ('.BusinessTime::format($quotation->submitted_at, 'd M Y H:i').')' : ''),
                tone: 'success',
            ),
            'all_unavailable' => GridCells::status('all_unavailable', __('supplier.copy.all_unavailable'), 'neutral'),
            'accepted' => GridCells::status('accepted', __('supplier.copy.accepted'), 'info'),
            'rejected' => GridCells::status('rejected', __('supplier.copy.rejected'), 'error'),
            default => GridCells::status($effectiveStatus, ucwords($effectiveStatus), 'neutral'),
        };

        $itemCount = (int) $pr->items_count;
        $itemCountCell = $isCancelled
            ? GridCells::number(raw: null, formatted: '—', maxDecimals: 0)
            : GridCells::number(
                raw: $itemCount,
                formatted: trans_choice('purchasing.copy.item_count', $itemCount, ['count' => $itemCount]),
                maxDecimals: 0,
            );

        return GridResponse::row(
            id: $pr->getRouteKey(),
            cells: [
                'pr_number' => $primaryLinkUrl !== null
                    ? GridCells::link($pr->pr_number, $primaryLinkUrl)
                    : GridCells::text($pr->pr_number, $pr->pr_number ?? '—'),
                'updated_at' => GridCells::datetime(
                    raw: $pr->updated_at,
                    formatted: $pr->updated_at ? BusinessTime::format($pr->updated_at, 'd M Y, H:i') : '—',
                ),
                'quotation_deadline_at' => $isCancelled
                    ? GridCells::datetime(null, '—', tz: '')
                    : QuotationDeadlineGrid::cell($pr->quotation_deadline_at, (string) $pr->status, $this->formatter),
                'item_count' => $itemCountCell,
                'status' => $statusCell,
            ],
            actions: $actions,
            mmtRef: (string) ($pr->pr_number ?? $pr->getRouteKey()),
            smartPanelUrl: PortalPath::routePath('context-panel.show', ['entityType' => 'import-pr', 'hash' => $pr->getRouteKey()], $request),
        );
    }

    /**
     * @param  array<string, mixed>  $filters
     */
    private function baseQuery(int $periodId, int $supplierId, array $filters): Builder
    {
        $query = PurchaseRequisition::query()
            ->select([
                'purchase_requisitions.id',
                'purchase_requisitions.period_id',
                'purchase_requisitions.pr_number',
                'purchase_requisitions.status',
                'purchase_requisitions.updated_at',
                'purchase_requisitions.quotation_deadline_at',
            ])
            ->with([
                'quotations' => static fn ($q) => $q
                    ->select(['id', 'pr_id', 'supplier_id', 'status', 'submitted_at'])
                    ->where('supplier_id', $supplierId),
            ])
            ->withCount('items')
            ->withExists([
                'allInvitedSuppliers as has_any_invitations',
                'invitedSuppliers as has_invitations',
                'invitedSuppliers as is_invited' => static fn ($q) => $q->where('users.id', $supplierId),
                'cancelledInvitedSuppliers as is_cancelled_invitation' => static fn ($q) => $q->where('users.id', $supplierId),
            ])
            ->where('purchase_requisitions.period_id', $periodId)
            ->accessibleBySupplier($supplierId);

        if ($prNumber = trim((string) ($filters['pr_number'] ?? ''))) {
            GridQueryApplier::applyLike($query, 'purchase_requisitions.pr_number', $prNumber, GridFilterCriterion::OP_CONTAINS);
        }

        if (! empty($filters['status'])) {
            self::applyStatusFilter($query, $supplierId, (string) $filters['status']);
        }

        return $query;
    }

    private function columnMap(int $supplierId): GridColumnMap
    {
        // Mask cancelled PR item counts as NULL in SQL too so numeric QBE filters/sorts cannot leak them.
        $visibleItemCountSub = "CASE WHEN purchase_requisitions.status = 'cancelled' OR EXISTS (SELECT 1 FROM purchase_requisition_suppliers AS prs_c WHERE prs_c.pr_id = purchase_requisitions.id AND prs_c.supplier_id = ? AND prs_c.cancelled_at IS NOT NULL) THEN NULL ELSE (SELECT COUNT(*) FROM pr_items AS pi_cnt WHERE pi_cnt.pr_id = purchase_requisitions.id) END";
        $effectiveStatusSub = "CASE WHEN purchase_requisitions.status = 'cancelled' OR EXISTS (SELECT 1 FROM purchase_requisition_suppliers AS prs_s WHERE prs_s.pr_id = purchase_requisitions.id AND prs_s.supplier_id = ? AND prs_s.cancelled_at IS NOT NULL) THEN 'cancelled' ELSE COALESCE((SELECT q_st.status FROM quotations AS q_st WHERE q_st.pr_id = purchase_requisitions.id AND q_st.supplier_id = ? AND q_st.deleted_at IS NULL ORDER BY q_st.id DESC LIMIT 1), 'unresponded') END";

        return GridColumnMap::make([
            GridColumn::text(
                key: 'pr_number',
                dbColumn: 'purchase_requisitions.pr_number',
                sortable: true,
                filterable: true,
            ),
            GridColumn::datetime(
                key: 'updated_at',
                dbColumn: 'purchase_requisitions.updated_at',
                sortable: true,
                filterable: true,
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
                allowedValues: ['unresponded', 'draft', 'revision_requested', 'submitted', 'all_unavailable', 'accepted', 'rejected', 'cancelled'],
                sortable: true,
                sortUsing: static function (Builder $q, string $dir) use ($effectiveStatusSub, $supplierId): void {
                    $direction = strtolower($dir) === 'asc' ? 'ASC' : 'DESC';
                    $q->orderByRaw("({$effectiveStatusSub}) {$direction}", [$supplierId, $supplierId]);
                },
                filterable: true,
                filterUsing: static function (Builder $q, GridFilterCriterion $criterion) use ($supplierId): void {
                    self::applyStatusCriterion($q, $supplierId, $criterion);
                },
            ),
        ]);
    }

    private static function applyStatusFilter(Builder $query, int $supplierId, string $status): void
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

    private static function applyStatusCriterion(Builder $query, int $supplierId, GridFilterCriterion $criterion): void
    {
        $allowed = ['unresponded', 'draft', 'revision_requested', 'submitted', 'all_unavailable', 'accepted', 'rejected', 'cancelled'];
        $op = $criterion->op;

        if ($op === GridFilterCriterion::OP_EMPTY) {
            // Every visible requisition has a computed effective status (never blank).
            $query->whereRaw('1 = 0');

            return;
        }
        if ($op === GridFilterCriterion::OP_NOT_EMPTY) {
            return;
        }

        if ($op === GridFilterCriterion::OP_IN) {
            $valid = array_values(array_intersect($criterion->values, $allowed));
            if ($valid === []) {
                return;
            }
            $query->where(static function (Builder $group) use ($supplierId, $valid): void {
                foreach ($valid as $idx => $status) {
                    $method = $idx === 0 ? 'where' : 'orWhere';
                    $group->{$method}(static function (Builder $branch) use ($supplierId, $status): void {
                        self::applyStatusFilter($branch, $supplierId, $status);
                    });
                }
            });

            return;
        }

        $val = $criterion->val;
        if ($val === null || ! in_array($val, $allowed, true)) {
            return;
        }

        if ($op === GridFilterCriterion::OP_EQ) {
            self::applyStatusFilter($query, $supplierId, $val);

            return;
        }

        if ($op === GridFilterCriterion::OP_NEQ) {
            $query->whereNot(static function (Builder $branch) use ($supplierId, $val): void {
                self::applyStatusFilter($branch, $supplierId, $val);
            });
        }
    }
}
