<?php

namespace App\Support\Grid;

use App\Enums\GaClaimStatus;
use App\Models\Department;
use App\Models\GaClaim;
use App\Services\Ga\GaDeptHeadApprovalService;
use App\Services\RegionalDisplayFormatter;
use App\Services\UserPreferenceService;
use App\Support\Money;
use App\Support\PortalPath;
use App\Support\PurchasingNavigation;
use App\Support\StatusHelper;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Str;

/**
 * Server-side AG Grid builder for Department Head Approvals (`dept_head.approvals`).
 *
 * Security & correctness invariants:
 * - Strictly actor/department-scoped via `GaDeptHeadApprovalService::scopedQueueQuery()` (`team_eligible: false`).
 * - Timestamp column (`activity_at`) uses `GridColumn::datetime()` + BusinessTime-aligned UTC filtering.
 * - Parameterized LIKE queries with explicit `ESCAPE '!'`.
 */
final class DeptHeadApprovalGridBuilder
{
    public const TABLE_KEY = 'dept_head.approvals';

    private const EMPLOYEE_NAME_SQL = "COALESCE((SELECT e.name FROM employees AS e WHERE e.id = ga_claims.employee_id LIMIT 1), '')";

    private const HISTORY_ACTIVITY_SQL = 'COALESCE(ga_claims.dept_head_approved_at, ga_claims.dept_head_rejected_at, ga_claims.updated_at)';

    public function __construct(
        private readonly GaDeptHeadApprovalService $service,
        private readonly RegionalDisplayFormatter $formatter,
        private readonly UserPreferenceService $preferences,
    ) {}

    /**
     * @return list<array<string, mixed>>
     */
    public function columnDefinitions(string $tab = 'pending'): array
    {
        $isHistory = $tab === 'history';
        $typeOptions = array_map(
            static fn (string $type): array => ['value' => $type, 'label' => GaClaim::claimTypeLabel($type)],
            GaClaim::CLAIM_TYPES,
        );
        $statusOptions = array_map(
            static fn (GaClaimStatus $case): array => ['value' => $case->value, 'label' => $case->label()],
            GaClaimStatus::cases(),
        );

        return [
            ['field' => 'claim_number', 'headerName' => __('ga.dept_head.table.claim_voucher'), 'type' => 'link', 'filter' => 'text', 'sortable' => true, 'pinned' => 'left', 'lockPinned' => true, 'lockVisible' => true, 'width' => 195, 'minWidth' => 160],
            ['field' => 'employee_name', 'headerName' => __('ga.dept_head.table.employee_dept'), 'type' => 'text', 'filter' => 'text', 'sortable' => true, 'width' => 225, 'minWidth' => 175],
            ['field' => 'claim_type', 'headerName' => __('ga.dept_head.table.category_purpose'), 'type' => 'text', 'filter' => 'select', 'filterOptions' => $typeOptions, 'sortable' => true, 'width' => 235, 'minWidth' => 185],
            ['field' => 'amount', 'headerName' => __('ga.dept_head.table.amount'), 'type' => 'money', 'filter' => 'number', 'sortable' => true, 'align' => 'right', 'width' => 175, 'minWidth' => 145],
            ['field' => 'status', 'headerName' => __('ga.dept_head.table.status'), 'type' => 'status', 'filter' => 'select', 'filterOptions' => $statusOptions, 'sortable' => true, 'width' => 205, 'minWidth' => 160],
            ['field' => 'activity_at', 'headerName' => $isHistory ? __('ga.dept_head.table.decision') : __('ga.dept_head.table.submitted'), 'type' => 'datetime', 'filter' => 'date', 'sortable' => true, 'width' => 185, 'minWidth' => 150],
            ['field' => 'actions', 'headerName' => __('ga.dept_head.table.actions'), 'type' => 'actions', 'sortable' => false, 'filter' => false, 'pinned' => 'right', 'lockPinned' => true, 'lockVisible' => true, 'width' => 135, 'minWidth' => 115, 'align' => 'right'],
        ];
    }

    /**
     * @param  array<string, mixed>  $filters
     */
    public function gridResponse(Request $request, string $tab, array $filters, ?Department $selectedDepartment): GridResponse
    {
        $resolved = $this->execute($request, $tab, $filters, $selectedDepartment);

        return new GridResponse(page: $resolved['page'], rows: $resolved['rows'], totals: $resolved['totals']);
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    public function ssrPayload(
        Request $request,
        string $tab,
        array $filters,
        ?Department $selectedDepartment,
    ): array {
        $pageSize = $this->resolvedPageSize($request);
        $resolved = $this->execute($request, $tab, $filters, $selectedDepartment, $pageSize);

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
    private function execute(
        Request $request,
        string $tab,
        array $filters,
        ?Department $selectedDepartment,
        ?int $defaultPerPage = null,
    ): array {
        $user = $request->user();
        $isHistory = $tab === 'history';
        $gridRequest = GridRequest::fromHttpRequest($request, $defaultPerPage);

        $query = $this->service->scopedQueueQuery($user, $tab)
            ->with([
                'employee:id,user_id,name,department,department_id',
                'department:id,name,head_employee_id,is_active',
                'paymentVoucher:id,ga_claim_id,voucher_number,status,net_amount',
                'deptHeadApprover:id,name',
                'deptHeadRejector:id,name',
            ]);

        $topQ = trim((string) ($filters['q'] ?? ''));
        if ($topQ !== '' && $gridRequest->search === '') {
            $this->applyQueueSearch($query, $topQ);
        }

        if ($selectedDepartment !== null) {
            $query->where('ga_claims.department_id', $selectedDepartment->id);
        }

        if (filled($filters['category'] ?? null)) {
            $query->where('ga_claims.advance_category', (string) $filters['category']);
        }

        if (filled($filters['claim_type'] ?? null)) {
            $query->where('ga_claims.claim_type', (string) $filters['claim_type']);
        }

        $activityColumn = $isHistory
            ? GridColumn::datetime(
                key: 'activity_at',
                sortable: true,
                sortUsing: static fn (Builder $q, string $dir) => $q->orderByRaw('('.self::HISTORY_ACTIVITY_SQL.') '.($dir === 'desc' ? 'DESC' : 'ASC')),
                filterable: true,
                filterUsing: static fn (Builder $q, GridFilterCriterion $c) => GridEloquentFilters::applySubqueryDateTime($q, self::HISTORY_ACTIVITY_SQL, [], $c),
            )
            : GridColumn::datetime(
                key: 'activity_at',
                dbColumn: 'ga_claims.submitted_at',
                sortable: true,
                filterable: true,
            );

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
            GridColumn::enum('claim_type', dbColumn: 'ga_claims.claim_type', allowedValues: GaClaim::CLAIM_TYPES, sortable: true, filterable: true),
            GridColumn::number('amount', dbColumn: 'ga_claims.amount', sortable: true, filterable: true),
            GridColumn::enum('status', dbColumn: 'ga_claims.status', allowedValues: GaClaimStatus::values(), sortable: true, filterable: true),
            $activityColumn,
        ]);

        $page = GridQueryApplier::apply(
            query: $query,
            request: $gridRequest,
            columns: $columns,
            defaultOrder: static function (Builder $q) use ($isHistory): void {
                if ($isHistory) {
                    $q->orderByDesc('ga_claims.updated_at')->orderByDesc('ga_claims.id');
                } else {
                    $q->orderBy('ga_claims.submitted_at')->orderBy('ga_claims.id');
                }
            },
            tieBreaker: static fn (Builder $q) => $q->orderByDesc('ga_claims.id'),
        );

        $filtered = GridQueryApplier::applySearchAndFilters($query, $gridRequest, $columns)['query'];
        $sumAmount = Money::zero(2);
        $hasRows = false;
        $filtered->setEagerLoads([])
            ->select(['ga_claims.id', 'ga_claims.amount'])
            ->reorder()
            ->chunkById(500, static function ($chunk) use (&$sumAmount, &$hasRows): void {
                foreach ($chunk as $claim) {
                    $hasRows = true;
                    $sumAmount = Money::add($sumAmount, Money::normalize($claim->amount ?? '0', 2), 2);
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
            $showUrl = PortalPath::routePath('dept-head.approvals.show', $claim, $request);
            $amountExact = Money::normalize($claim->amount ?? '0', 2);
            $isEscalated = $claim->requiresDeptHeadEscalation($claim->department);

            $statusBadges = [];
            if ($isEscalated) {
                $statusBadges[] = [
                    'label' => __('ga.dept_head.badges.escalated'),
                    'tone' => 'info',
                ];
            }

            if ($isHistory) {
                if ($claim->dept_head_approved_at) {
                    $activityCell = GridCells::datetime(
                        raw: $claim->dept_head_approved_at,
                        formatted: $this->formatter->timestamp($claim->dept_head_approved_at, 'short_datetime'),
                        tz: '',
                        subtitle: $claim->deptHeadApprover?->name ?? '—',
                    );
                } elseif ($claim->dept_head_rejected_at) {
                    $activityCell = GridCells::datetime(
                        raw: $claim->dept_head_rejected_at,
                        formatted: $this->formatter->timestamp($claim->dept_head_rejected_at, 'short_datetime'),
                        tz: '',
                        subtitle: $claim->deptHeadRejector?->name ?? '—',
                        subtitleTone: 'error',
                    );
                } else {
                    $activityCell = GridCells::datetime(null, '—');
                }
            } else {
                $activityCell = GridCells::datetime(
                    raw: $claim->submitted_at,
                    formatted: $claim->submitted_at ? $this->formatter->timestamp($claim->submitted_at, 'short_datetime') : '—',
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
                        raw: (string) $claim->claim_type,
                        formatted: $claim->typeDisplay(),
                        tooltip: $claim->description ? (string) $claim->description : null,
                        subtitle: $claim->description ? Str::limit((string) $claim->description, 70) : null,
                    ),
                    'amount' => GridCells::money(
                        raw: $amountExact,
                        formatted: 'Rp '.$this->formatter->money($amountExact, 2),
                        currency: 'IDR',
                        scale: 2,
                    ),
                    'status' => GridCells::status(
                        raw: (string) $claim->status,
                        label: StatusHelper::gaClaimLabel((string) $claim->status),
                        tone: StatusHelper::gaClaimTone((string) $claim->status),
                        badges: $statusBadges,
                    ),
                    'activity_at' => $activityCell,
                ],
                actions: [
                    GridAction::make(
                        key: 'review',
                        label: __('ga.dept_head.table.review'),
                        url: $showUrl,
                        primary: true,
                        icon: 'eye',
                    ),
                ],
            );
        }

        PurchasingNavigation::rememberRowWindow('dept-head.approvals.index', $rows);

        return ['page' => $page, 'rows' => $rows, 'totals' => $totals];
    }

    private function applyQueueSearch(Builder $query, string $term): void
    {
        $query->where(static function (Builder $sub) use ($term): void {
            GridQueryApplier::applyLike($sub, 'ga_claims.claim_number', $term, GridFilterCriterion::OP_CONTAINS, false, 'or');
            GridQueryApplier::applyLike($sub, 'ga_claims.description', $term, GridFilterCriterion::OP_CONTAINS, false, 'or');
            $sub->orWhereHas('paymentVoucher', static fn (Builder $pv) => GridQueryApplier::applyLike($pv, 'payment_vouchers.voucher_number', $term, GridFilterCriterion::OP_CONTAINS));
            $sub->orWhereHas('employee', static fn (Builder $emp) => GridQueryApplier::applyLike($emp, 'employees.name', $term, GridFilterCriterion::OP_CONTAINS));
            $sub->orWhereHas('department', static fn (Builder $dept) => GridQueryApplier::applyLike($dept, 'departments.name', $term, GridFilterCriterion::OP_CONTAINS));
        });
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
