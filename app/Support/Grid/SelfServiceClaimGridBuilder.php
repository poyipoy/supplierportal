<?php

namespace App\Support\Grid;

use App\Enums\GaClaimStatus;
use App\Models\Employee;
use App\Models\GaClaim;
use App\Models\User;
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
 * Server-side AG Grid builder for Self-Service Employee & QC Claims (`employee.claims`).
 *
 * Security & correctness invariants:
 * - Strictly owner-scoped (`submitted_by = auth()->id() OR employee_id = $employee->id`), `team_eligible: false`.
 * - Global search and QBE filters are parenthesized inside GridQueryApplier and can NEVER escape ownership scope.
 * - Zero raw HTML in cells; BCMath pinned bottom totals across the actor's filtered claims.
 */
final class SelfServiceClaimGridBuilder
{
    public const TABLE_KEY = 'employee.claims';

    private const VOUCHER_NUMBER_SQL = "COALESCE((SELECT pv.voucher_number FROM payment_vouchers AS pv WHERE pv.ga_claim_id = ga_claims.id ORDER BY pv.id DESC LIMIT 1), '')";

    public function __construct(
        private readonly RegionalDisplayFormatter $formatter,
        private readonly UserPreferenceService $preferences,
    ) {}

    /**
     * @return list<array<string, mixed>>
     */
    public function columnDefinitions(): array
    {
        $typeOptions = array_map(
            static fn (string $type): array => ['value' => $type, 'label' => GaClaim::claimTypeLabel($type)],
            GaClaim::CLAIM_TYPES,
        );
        $statusOptions = array_map(
            static fn (GaClaimStatus $case): array => ['value' => $case->value, 'label' => $case->label()],
            GaClaimStatus::cases(),
        );

        return [
            ['field' => 'claim_number', 'headerName' => __('ga.detail.number'), 'type' => 'link', 'filter' => 'text', 'sortable' => true, 'pinned' => 'left', 'lockPinned' => true, 'lockVisible' => true, 'width' => 230, 'minWidth' => 175],
            ['field' => 'claim_type', 'headerName' => __('ga.labels.claim_type'), 'type' => 'status', 'filter' => 'select', 'filterOptions' => $typeOptions, 'sortable' => true, 'width' => 180, 'minWidth' => 145],
            ['field' => 'claim_date', 'headerName' => __('local_invoice.labels.date'), 'type' => 'date', 'filter' => 'date', 'sortable' => true, 'width' => 140, 'minWidth' => 115],
            ['field' => 'voucher_number', 'headerName' => __('payment_voucher.labels.voucher_number'), 'type' => 'text', 'filter' => 'text', 'sortable' => true, 'width' => 185, 'minWidth' => 145],
            ['field' => 'amount', 'headerName' => __('ga.labels.claim_amount'), 'type' => 'money', 'filter' => 'number', 'sortable' => true, 'align' => 'right', 'width' => 180, 'minWidth' => 145],
            ['field' => 'status', 'headerName' => __('local_invoice.labels.status'), 'type' => 'status', 'filter' => 'select', 'filterOptions' => $statusOptions, 'sortable' => true, 'width' => 210, 'minWidth' => 165],
            ['field' => 'actions', 'headerName' => __('common.table.action'), 'type' => 'actions', 'sortable' => false, 'filter' => false, 'pinned' => 'right', 'lockPinned' => true, 'lockVisible' => true, 'width' => 145, 'minWidth' => 120, 'align' => 'right'],
        ];
    }

    /**
     * @param  array<string, mixed>  $filters
     */
    public function gridResponse(
        Request $request,
        User $user,
        ?Employee $employee,
        string $routePrefix,
        array $filters,
    ): GridResponse {
        $resolved = $this->execute($request, $user, $employee, $routePrefix, $filters);

        return new GridResponse(page: $resolved['page'], rows: $resolved['rows'], totals: $resolved['totals']);
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    public function ssrPayload(
        Request $request,
        User $user,
        ?Employee $employee,
        string $routePrefix,
        array $filters,
    ): array {
        $pageSize = $this->resolvedPageSize($request);
        $resolved = $this->execute($request, $user, $employee, $routePrefix, $filters, $pageSize);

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
            'gridColumns' => $this->columnDefinitions(),
            'gridInitialRows' => $resolved['rows'],
            'gridInitialPagination' => $page->pagination(),
            'gridInitialTotals' => $resolved['totals'],
            'gridPageSize' => $pageSize,
            'tableViewPayload' => TableViewRegistry::ssrPayload($user, self::TABLE_KEY, $request),
        ];
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return array{page: GridPageResult, rows: list<array<string, mixed>>, totals: array<string, array<string, mixed>>}
     */
    private function execute(
        Request $request,
        User $user,
        ?Employee $employee,
        string $routePrefix,
        array $filters,
        ?int $defaultPerPage = null,
    ): array {
        $gridRequest = GridRequest::fromHttpRequest($request, $defaultPerPage);

        // STRICT personal owner isolation: matches SelfServiceClaimController::index().
        $query = GaClaim::query()
            ->with(['employee', 'department:id,name', 'bankAccount', 'paymentVoucher', 'advanceSettlement'])
            ->withDisbursedOn()
            ->where(static function (Builder $sub) use ($user, $employee): void {
                $sub->where('ga_claims.submitted_by', (int) $user->id);
                if ($employee !== null) {
                    $sub->orWhere('ga_claims.employee_id', (int) $employee->id);
                }
            });

        $topQ = trim((string) ($filters['q'] ?? ''));
        if ($topQ !== '' && $gridRequest->search === '') {
            $this->applyClaimSearch($query, $topQ);
        }

        if (filled($filters['status'] ?? null)) {
            $query->where('ga_claims.status', (string) $filters['status']);
        }

        if (filled($filters['claim_type'] ?? null)) {
            $query->where('ga_claims.claim_type', (string) $filters['claim_type']);
        }

        $columns = new GridColumnMap([
            GridColumn::text('claim_number', dbColumn: 'ga_claims.claim_number', sortable: true, filterable: true, searchable: true),
            GridColumn::text('description_search', dbColumn: 'ga_claims.description', searchable: true),
            GridColumn::enum('claim_type', dbColumn: 'ga_claims.claim_type', allowedValues: GaClaim::CLAIM_TYPES, sortable: true, filterable: true),
            GridColumn::date('claim_date', dbColumn: 'ga_claims.claim_date', sortable: true, filterable: true),
            GridColumn::text(
                key: 'voucher_number',
                sortable: true,
                sortUsing: static fn (Builder $q, string $dir) => $q->orderByRaw('('.self::VOUCHER_NUMBER_SQL.') '.($dir === 'desc' ? 'DESC' : 'ASC')),
                filterable: true,
                filterUsing: static fn (Builder $q, GridFilterCriterion $c) => GridEloquentFilters::applySubqueryText($q, self::VOUCHER_NUMBER_SQL, $c),
                searchable: true,
                searchUsing: static fn (Builder $q, string $term) => $q->whereHas(
                    'paymentVoucher',
                    static fn (Builder $pv) => GridQueryApplier::applyLike($pv, 'payment_vouchers.voucher_number', $term, GridFilterCriterion::OP_CONTAINS)
                ),
            ),
            GridColumn::number('amount', dbColumn: 'ga_claims.amount', sortable: true, filterable: true),
            GridColumn::enum('status', dbColumn: 'ga_claims.status', allowedValues: GaClaimStatus::values(), sortable: true, filterable: true),
        ]);

        $page = GridQueryApplier::apply(
            query: $query,
            request: $gridRequest,
            columns: $columns,
            defaultOrder: static fn (Builder $q) => $q->orderByDesc('ga_claims.id'),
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
            $detailUrl = PortalPath::routePath($routePrefix.'.show', $claim, $request);
            $amountExact = Money::normalize($claim->amount ?? '0', 2);

            $advanceSubtitle = null;
            $advanceBadges = [];
            if ($claim->isAdvanceRequest()) {
                $noteState = $claim->advanceState();
                $noteDays = $noteState === GaClaim::ADVANCE_STATE_OPEN ? $claim->daysSinceDisbursement() : null;
                $advanceSubtitle = StatusHelper::gaAdvanceStateLabel($noteState)
                    .($noteDays !== null ? ' · '.__('ga.advance.days_open', ['days' => $noteDays]) : '');
                if ($claim->isAdvanceSettlementOverdue()) {
                    $advanceBadges[] = [
                        'label' => __('ga.advance.overdue_badge', ['days' => GaClaim::advanceSettlementAlertDays()]),
                        'tone' => 'warning',
                    ];
                }
            }

            $actions = [
                GridAction::make(
                    key: 'detail',
                    label: __('common.actions.details'),
                    url: $detailUrl,
                    primary: true,
                    icon: 'eye',
                ),
            ];
            if ($claim->paymentVoucher) {
                $actions[] = GridAction::make(
                    key: 'print_voucher',
                    label: __('payment_voucher.actions.print_pdf'),
                    url: PortalPath::routePath($routePrefix.'.voucher.print', $claim, $request),
                    target: '_blank',
                    icon: 'printer',
                );
            }

            $rows[] = GridResponse::row(
                id: (string) $claim->getRouteKey(),
                cells: [
                    'claim_number' => GridCells::link(
                        raw: (string) $claim->claim_number,
                        href: $detailUrl,
                        formatted: (string) $claim->claim_number,
                        tooltip: $claim->description ? (string) $claim->description : null,
                        subtitle: $claim->description ? Str::limit((string) $claim->description, 65) : null,
                    ),
                    'claim_type' => GridCells::status(
                        raw: (string) $claim->claim_type,
                        label: $claim->typeDisplay(),
                        tone: 'primary',
                    ),
                    'claim_date' => GridCells::date(
                        raw: $claim->claim_date,
                        formatted: $this->formatter->date($claim->claim_date, 'human') ?? '—',
                    ),
                    'voucher_number' => GridCells::text(
                        raw: $claim->paymentVoucher?->voucher_number ? (string) $claim->paymentVoucher->voucher_number : null,
                        formatted: $claim->paymentVoucher?->voucher_number ? (string) $claim->paymentVoucher->voucher_number : '—',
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
                        badges: $advanceBadges,
                        subtitle: $advanceSubtitle,
                    ),
                ],
                actions: $actions,
            );
        }

        PurchasingNavigation::rememberRowWindow($routePrefix.'.index', $rows);

        return ['page' => $page, 'rows' => $rows, 'totals' => $totals];
    }

    private function applyClaimSearch(Builder $query, string $term): void
    {
        $query->where(static function (Builder $sub) use ($term): void {
            GridQueryApplier::applyLike($sub, 'ga_claims.claim_number', $term, GridFilterCriterion::OP_CONTAINS, false, 'or');
            GridQueryApplier::applyLike($sub, 'ga_claims.description', $term, GridFilterCriterion::OP_CONTAINS, false, 'or');
            $sub->orWhereHas('paymentVoucher', static fn (Builder $pv) => GridQueryApplier::applyLike($pv, 'payment_vouchers.voucher_number', $term, GridFilterCriterion::OP_CONTAINS));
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
