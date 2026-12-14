<?php

namespace App\Support\Grid;

use App\Enums\GaAdvanceSettlementStatus;
use App\Enums\GaClaimStatus;
use App\Http\Controllers\Ga\GaApprovalController;
use App\Models\GaClaim;
use App\Services\Ga\GaApprovalService;
use App\Services\RegionalDisplayFormatter;
use App\Services\UserPreferenceService;
use App\Support\Money;
use App\Support\PortalPath;
use App\Support\PurchasingNavigation;
use App\Support\StatusHelper;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;

/**
 * Server-side AG Grid builder for GA Approvals Queue (`ga.approvals`).
 *
 * Security & correctness invariants:
 * - Preserves payee SoD exclusion via `GaApprovalService::scopedQueueQuery()`.
 * - Timestamp column (`activity_at`) uses `GridColumn::datetime()` + BusinessTime-aligned UTC filtering.
 * - Authoritative server-side BCMath pinned bottom totals across the entire filtered dataset.
 */
final class GaApprovalGridBuilder
{
    public const TABLE_KEY = 'ga.approvals';

    private const EMPLOYEE_NAME_SQL = "COALESCE((SELECT e.name FROM employees AS e WHERE e.id = ga_claims.employee_id LIMIT 1), '')";

    private const EFFECTIVE_AMOUNT_SQL = "CASE WHEN ga_claims.claim_type = 'Advance Payment' AND ga_claims.advance_claim_id IS NULL THEN COALESCE((SELECT s.realization_amount FROM ga_advance_settlements AS s WHERE s.advance_claim_id = ga_claims.id LIMIT 1), ga_claims.amount) ELSE ga_claims.amount END";

    private const PENDING_ACTIVITY_SQL = "CASE WHEN ga_claims.claim_type = 'Advance Payment' AND ga_claims.advance_claim_id IS NULL THEN COALESCE((SELECT s.submitted_at FROM ga_advance_settlements AS s WHERE s.advance_claim_id = ga_claims.id LIMIT 1), ga_claims.submitted_at) ELSE ga_claims.submitted_at END";

    private const HISTORY_ACTIVITY_SQL = 'COALESCE(ga_claims.ga_approved_at, ga_claims.ga_rejected_at, (SELECT s.ga_approved_at FROM ga_advance_settlements AS s WHERE s.advance_claim_id = ga_claims.id LIMIT 1), ga_claims.updated_at)';

    public function __construct(
        private readonly GaApprovalService $service,
        private readonly RegionalDisplayFormatter $formatter,
        private readonly UserPreferenceService $preferences,
    ) {}

    /**
     * @return list<string>
     */
    public static function allowedTypeFilters(): array
    {
        return [...GaClaim::GA_APPROVAL_CLAIM_TYPES, GaApprovalController::FILTER_SETTLEMENT];
    }

    /**
     * @return list<string>
     */
    public static function allowedStatusFilters(): array
    {
        return array_values(array_unique([
            ...GaClaimStatus::values(),
            ...GaAdvanceSettlementStatus::values(),
        ]));
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function columnDefinitions(string $tab = 'pending'): array
    {
        $isHistory = $tab === 'history';
        $typeOptions = array_map(
            static fn (string $type): array => ['value' => $type, 'label' => GaClaim::claimTypeLabel($type)],
            GaClaim::GA_APPROVAL_CLAIM_TYPES,
        );
        $typeOptions[] = [
            'value' => GaApprovalController::FILTER_SETTLEMENT,
            'label' => __('ga.ga_approval.filters.advance_settlement'),
        ];

        $statusOptions = [];
        foreach (GaClaimStatus::cases() as $case) {
            $statusOptions[$case->value] = ['value' => $case->value, 'label' => $case->label()];
        }
        foreach (GaAdvanceSettlementStatus::cases() as $case) {
            $statusOptions[$case->value] ??= ['value' => $case->value, 'label' => $case->label()];
        }

        return [
            ['field' => 'claim_number', 'headerName' => __('ga.ga_approval.table.claim_voucher'), 'type' => 'link', 'filter' => 'text', 'sortable' => true, 'pinned' => 'left', 'lockPinned' => true, 'lockVisible' => true, 'width' => 195, 'minWidth' => 160],
            ['field' => 'employee_name', 'headerName' => __('ga.ga_approval.table.employee_dept'), 'type' => 'text', 'filter' => 'text', 'sortable' => true, 'width' => 225, 'minWidth' => 175],
            ['field' => 'claim_type', 'headerName' => __('ga.ga_approval.table.type'), 'type' => 'text', 'filter' => 'select', 'filterOptions' => $typeOptions, 'sortable' => true, 'width' => 205, 'minWidth' => 165],
            ['field' => 'amount', 'headerName' => __('ga.ga_approval.table.amount'), 'type' => 'money', 'filter' => 'number', 'sortable' => true, 'align' => 'right', 'width' => 175, 'minWidth' => 145],
            ['field' => 'status', 'headerName' => __('ga.ga_approval.table.status'), 'type' => 'status', 'filter' => 'select', 'filterOptions' => array_values($statusOptions), 'sortable' => true, 'width' => 195, 'minWidth' => 155],
            ['field' => 'activity_at', 'headerName' => $isHistory ? __('ga.ga_approval.table.decision') : __('ga.ga_approval.table.submitted'), 'type' => 'datetime', 'filter' => 'date', 'sortable' => true, 'width' => 185, 'minWidth' => 150],
            ['field' => 'actions', 'headerName' => __('ga.ga_approval.table.actions'), 'type' => 'actions', 'sortable' => false, 'filter' => false, 'pinned' => 'right', 'lockPinned' => true, 'lockVisible' => true, 'width' => 135, 'minWidth' => 115, 'align' => 'right'],
        ];
    }

    /**
     * @param  array<string, mixed>  $filters
     */
    public function gridResponse(Request $request, string $tab, array $filters): GridResponse
    {
        $resolved = $this->execute($request, $tab, $filters);

        return new GridResponse(page: $resolved['page'], rows: $resolved['rows'], totals: $resolved['totals']);
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    public function ssrPayload(Request $request, string $tab, array $filters): array
    {
        $pageSize = $this->resolvedPageSize($request);
        $resolved = $this->execute($request, $tab, $filters, $pageSize);

        /** @var GridPageResult $page */
        $page = $resolved['page'];
        $paginator = new LengthAwarePaginator(
            items: $page->rows,
            total: $page->total,
            perPage: $page->request->perPage,
            currentPage: $page->request->page,
            options: ['path' => $request->url(), 'query' => $request->query()],
        );

        return [
            'claims' => $paginator,
            'gridColumns' => $this->columnDefinitions($tab),
            'gridInitialRows' => $resolved['rows'],
            'gridInitialPagination' => $page->pagination(),
            'gridInitialTotals' => $resolved['totals'],
            'gridPageSize' => $pageSize,
            'tableViewPayload' => TableViewRegistry::ssrPayload($request->user(), self::TABLE_KEY, $request),
        ];
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return array{page: GridPageResult, rows: list<array<string, mixed>>, totals: array<string, array<string, mixed>>}
     */
    private function execute(Request $request, string $tab, array $filters, ?int $defaultPerPage = null): array
    {
        $user = $request->user();
        $isHistory = $tab === 'history';
        $gridRequest = GridRequest::fromHttpRequest($request, $defaultPerPage);

        $query = $this->service->scopedQueueQuery($user, $tab)->with([
            'employee:id,user_id,name,department,department_id',
            'department:id,name',
            'paymentVoucher:id,ga_claim_id,voucher_number,status,net_amount',
            'advanceSettlement:id,advance_claim_id,status,outcome,realization_amount,difference_amount,submitted_at,ga_approved_by,ga_approved_at,revision_number',
            'advanceSettlement.gaApprover:id,name',
            'gaApprover:id,name',
            'gaRejector:id,name',
        ]);

        $topQ = trim((string) ($filters['q'] ?? ''));
        if ($topQ !== '' && $gridRequest->search === '') {
            $this->applyQueueSearch($query, $topQ);
        }

        $type = $filters['type'] ?? null;
        if ($type === GaApprovalController::FILTER_SETTLEMENT) {
            $query->advanceRequests()->where('ga_claims.advance_category', GaClaim::ADVANCE_ENTERTAINMENT);
        } elseif (filled($type)) {
            $query->where('ga_claims.claim_type', (string) $type)->whereNull('ga_claims.advance_claim_id');
        }

        $activitySql = $isHistory ? self::HISTORY_ACTIVITY_SQL : self::PENDING_ACTIVITY_SQL;

        $columns = new GridColumnMap([
            GridColumn::text('claim_number', dbColumn: 'ga_claims.claim_number', sortable: true, filterable: true, searchable: true),
            GridColumn::text('description_search', dbColumn: 'ga_claims.description', searchable: true),
            GridColumn::text(
                key: 'employee_name',
                sortable: true,
                sortUsing: static fn (Builder $q, string $dir) => $q->orderByRaw('('.self::EMPLOYEE_NAME_SQL.') '.($dir === 'desc' ? 'DESC' : 'ASC')),
                filterable: true,
                filterUsing: static fn (Builder $q, GridFilterCriterion $c) => GridEloquentFilters::applySubqueryText($q, self::EMPLOYEE_NAME_SQL, $c),
                searchable: true,
                searchUsing: fn (Builder $q, string $term) => $this->applyQueueSearch($q, $term),
            ),
            GridColumn::enum(
                key: 'claim_type',
                allowedValues: self::allowedTypeFilters(),
                sortable: true,
                sortUsing: static fn (Builder $q, string $dir) => $q->orderBy('ga_claims.claim_type', $dir === 'desc' ? 'desc' : 'asc'),
                filterable: true,
                filterUsing: static fn (Builder $q, GridFilterCriterion $c) => self::applyTypeFilter($q, $c),
            ),
            GridColumn::number(
                key: 'amount',
                sortable: true,
                sortUsing: static fn (Builder $q, string $dir) => $q->orderByRaw('('.self::EFFECTIVE_AMOUNT_SQL.') '.($dir === 'desc' ? 'DESC' : 'ASC')),
                filterable: true,
                filterUsing: static fn (Builder $q, GridFilterCriterion $c) => GridEloquentFilters::applySubqueryNumeric($q, self::EFFECTIVE_AMOUNT_SQL, [], $c),
            ),
            GridColumn::enum(
                key: 'status',
                allowedValues: self::allowedStatusFilters(),
                sortable: true,
                sortUsing: static fn (Builder $q, string $dir) => $q->orderBy('ga_claims.status', $dir === 'desc' ? 'desc' : 'asc'),
                filterable: true,
                filterUsing: static fn (Builder $q, GridFilterCriterion $c) => self::applyEffectiveStatusFilter($q, $c),
            ),
            GridColumn::datetime(
                key: 'activity_at',
                sortable: true,
                sortUsing: static fn (Builder $q, string $dir) => $q->orderByRaw('('.$activitySql.') '.($dir === 'desc' ? 'DESC' : 'ASC')),
                filterable: true,
                filterUsing: static fn (Builder $q, GridFilterCriterion $c) => GridEloquentFilters::applySubqueryDateTime($q, $activitySql, [], $c),
            ),
        ]);

        $page = GridQueryApplier::apply(
            query: $query,
            request: $gridRequest,
            columns: $columns,
            defaultOrder: static function (Builder $q) use ($isHistory): void {
                if ($isHistory) {
                    $q->orderByDesc('ga_claims.updated_at')->orderByDesc('ga_claims.id');
                } else {
                    $q->orderBy('ga_claims.updated_at')->orderBy('ga_claims.id');
                }
            },
            tieBreaker: static fn (Builder $q) => $q->orderByDesc('ga_claims.id'),
        );

        $filtered = GridQueryApplier::applySearchAndFilters($query, $gridRequest, $columns)['query'];
        $sumAmount = Money::zero(2);
        $hasRows = false;
        $filtered->setEagerLoads([])
            ->select(['ga_claims.id'])
            ->selectRaw('('.self::EFFECTIVE_AMOUNT_SQL.') as effective_amount')
            ->reorder()
            ->chunkById(500, static function ($chunk) use (&$sumAmount, &$hasRows): void {
                foreach ($chunk as $row) {
                    $hasRows = true;
                    $sumAmount = Money::add($sumAmount, Money::normalize($row->effective_amount ?? '0', 2), 2);
                }
            }, 'ga_claims.id', 'id');

        $totals = $hasRows
            ? [
                'claim_number' => GridCells::text(__('table.totals.label'), __('table.totals.label')),
                'amount' => GridCells::money($sumAmount, 'Rp '.$this->formatter->money($sumAmount, 2), 'IDR', 2),
            ]
            : [];

        $rows = [];
        /** @var GaClaim $claim */
        foreach ($page->rows as $claim) {
            $showUrl = PortalPath::routePath('ga.approvals.show', $claim, $request);
            $settlement = $claim->advanceSettlement;
            $isSettlement = $claim->isAdvanceRequest() && $settlement !== null;
            $settlementStatus = $isSettlement ? $settlement->statusEnum() : null;

            $effectiveAmount = Money::normalize($isSettlement ? ($settlement->realization_amount ?? '0') : ($claim->amount ?? '0'), 2);
            $statusRaw = $settlementStatus?->value ?? (string) $claim->status;
            $statusTone = $settlementStatus?->tone() ?? StatusHelper::gaClaimTone((string) $claim->status);
            $statusLabel = $settlementStatus?->label() ?? StatusHelper::gaClaimLabel((string) $claim->status);

            $decidedBy = null;
            $decidedAt = null;
            $rejected = false;
            if ($claim->ga_approved_at) {
                [$decidedBy, $decidedAt] = [$claim->gaApprover?->name, $claim->ga_approved_at];
            } elseif ($claim->ga_rejected_at) {
                [$decidedBy, $decidedAt, $rejected] = [$claim->gaRejector?->name, $claim->ga_rejected_at, true];
            } elseif ($isSettlement && $settlement->ga_approved_at) {
                [$decidedBy, $decidedAt] = [$settlement->gaApprover?->name, $settlement->ga_approved_at];
            }

            if ($isHistory) {
                $activityCell = $decidedAt !== null
                    ? GridCells::datetime(
                        raw: $decidedAt,
                        formatted: $this->formatter->timestamp($decidedAt, 'short_datetime'),
                        tz: '',
                        subtitle: $decidedBy ?? '—',
                        subtitleTone: $rejected ? 'error' : null,
                    )
                    : GridCells::datetime(null, '—');
            } else {
                $submittedAt = $isSettlement ? $settlement->submitted_at : $claim->submitted_at;
                $activityCell = GridCells::datetime(
                    raw: $submittedAt,
                    formatted: $submittedAt ? $this->formatter->timestamp($submittedAt, 'short_datetime') : '—',
                    tz: '',
                );
            }

            $rows[] = GridResponse::row(
                id: (string) $claim->getRouteKey(),
                cells: [
                    'claim_number' => GridCells::link(
                        raw: (string) $claim->claim_number,
                        href: $showUrl,
                        formatted: (string) $claim->claim_number,
                        subtitle: $claim->paymentVoucher?->voucher_number
                            ? (string) $claim->paymentVoucher->voucher_number
                            : '—',
                    ),
                    'employee_name' => GridCells::text(
                        raw: (string) ($claim->employee?->name ?? '—'),
                        formatted: (string) ($claim->employee?->name ?? '—'),
                        subtitle: $claim->resolvedDepartmentName() ?? '—',
                    ),
                    'claim_type' => GridCells::text(
                        raw: $isSettlement ? GaApprovalController::FILTER_SETTLEMENT : (string) $claim->claim_type,
                        formatted: $claim->typeDisplay(),
                        subtitle: $isSettlement ? __('ga.ga_approval.badges.settlement') : null,
                        subtitleTone: $isSettlement ? 'info' : null,
                    ),
                    'amount' => GridCells::money(
                        raw: $effectiveAmount,
                        formatted: 'Rp '.$this->formatter->money($effectiveAmount, 2),
                        currency: 'IDR',
                        scale: 2,
                    ),
                    'status' => GridCells::status(
                        raw: $statusRaw,
                        label: $statusLabel,
                        tone: $statusTone,
                    ),
                    'activity_at' => $activityCell,
                ],
                actions: [
                    GridAction::make(
                        key: 'review',
                        label: __('ga.ga_approval.table.review'),
                        url: $showUrl,
                        primary: true,
                        icon: 'eye',
                    ),
                ],
            );
        }

        PurchasingNavigation::rememberRowWindow('ga.approvals.index', $rows);

        return ['page' => $page, 'rows' => $rows, 'totals' => $totals];
    }

    private function applyQueueSearch(Builder $query, string $term): void
    {
        $query->where(static function (Builder $sub) use ($term): void {
            GridQueryApplier::applyLike($sub, 'ga_claims.claim_number', $term, GridFilterCriterion::OP_CONTAINS, false, 'or');
            GridQueryApplier::applyLike($sub, 'ga_claims.description', $term, GridFilterCriterion::OP_CONTAINS, false, 'or');
            $sub->orWhereHas('paymentVoucher', static fn (Builder $pv) => GridQueryApplier::applyLike($pv, 'payment_vouchers.voucher_number', $term, GridFilterCriterion::OP_CONTAINS));
            $sub->orWhereHas('employee', static fn (Builder $emp) => GridQueryApplier::applyLike($emp, 'employees.name', $term, GridFilterCriterion::OP_CONTAINS));
        });
    }

    private static function applyTypeFilter(Builder $query, GridFilterCriterion $criterion): void
    {
        $op = $criterion->op;
        if ($op === GridFilterCriterion::OP_EMPTY) {
            $query->whereRaw('1 = 0');

            return;
        }
        if ($op === GridFilterCriterion::OP_NOT_EMPTY) {
            return;
        }

        $values = $op === GridFilterCriterion::OP_IN
            ? $criterion->values
            : ($criterion->val !== null ? [$criterion->val] : []);
        if ($values === []) {
            return;
        }

        $matcher = static function (Builder $sub) use ($values): void {
            foreach ($values as $val) {
                if ($val === GaApprovalController::FILTER_SETTLEMENT) {
                    $sub->orWhere(static fn (Builder $adv) => $adv->advanceRequests()->where('ga_claims.advance_category', GaClaim::ADVANCE_ENTERTAINMENT));
                } elseif (in_array($val, GaClaim::GA_APPROVAL_CLAIM_TYPES, true)) {
                    $sub->orWhere(static fn (Builder $c) => $c->where('ga_claims.claim_type', $val)->whereNull('ga_claims.advance_claim_id'));
                }
            }
        };

        if ($op === GridFilterCriterion::OP_NEQ) {
            $query->whereNot($matcher);

            return;
        }

        $query->where($matcher);
    }

    private static function applyEffectiveStatusFilter(Builder $query, GridFilterCriterion $criterion): void
    {
        $expr = "CASE WHEN ga_claims.claim_type = 'Advance Payment' AND ga_claims.advance_claim_id IS NULL THEN COALESCE((SELECT s.status FROM ga_advance_settlements AS s WHERE s.advance_claim_id = ga_claims.id LIMIT 1), ga_claims.status) ELSE ga_claims.status END";
        GridEloquentFilters::applySubqueryEnum($query, $expr, $criterion);
    }

    private function resolvedPageSize(Request $request): int
    {
        $user = $request->user();
        $prefs = $user ? $this->preferences->for($user) : [];
        $pageSize = (int) ($prefs['page_size'] ?? GridRequest::DEFAULT_PAGE_SIZE);

        return in_array($pageSize, GridRequest::ALLOWED_PAGE_SIZES, true)
            ? $pageSize
            : GridRequest::DEFAULT_PAGE_SIZE;
    }
}
