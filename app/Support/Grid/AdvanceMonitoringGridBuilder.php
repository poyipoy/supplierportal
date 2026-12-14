<?php

namespace App\Support\Grid;

use App\Http\Requests\Export\Filters\AdvanceMonitoringFilters;
use App\Models\GaClaim;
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
 * Server-side AG Grid builder for Finance -> Advance Payment Monitoring (`finance.ga_advances`).
 *
 * Reuses `AdvanceMonitoringFilters` so the SSR table, AG Grid AJAX endpoint, and Tier 1 export
 * always query the exact same queue/filter dataset with O(1) query count and BCMath totals.
 */
final class AdvanceMonitoringGridBuilder
{
    public const TABLE_KEY = 'finance.ga_advances';

    private const EMPLOYEE_NAME_SQL = "COALESCE((SELECT e.name FROM employees AS e WHERE e.id = ga_claims.employee_id LIMIT 1), '')";

    private const VOUCHER_NUMBER_SQL = "COALESCE((SELECT pv.voucher_number FROM payment_vouchers AS pv WHERE pv.ga_claim_id = ga_claims.id ORDER BY pv.id DESC LIMIT 1), '')";

    private const REALIZATION_SQL = '(SELECT s.realization_amount FROM ga_advance_settlements AS s WHERE s.advance_claim_id = ga_claims.id LIMIT 1)';

    private const DIFFERENCE_SQL = '(SELECT s.difference_amount FROM ga_advance_settlements AS s WHERE s.advance_claim_id = ga_claims.id LIMIT 1)';

    public function __construct(
        private readonly RegionalDisplayFormatter $formatter,
        private readonly UserPreferenceService $preferences,
    ) {}

    /**
     * @return list<array<string, mixed>>
     */
    public function columnDefinitions(): array
    {
        $categoryOptions = array_map(
            static fn (string $cat): array => ['value' => $cat, 'label' => GaClaim::advanceCategoryLabel($cat)],
            GaClaim::ADVANCE_CATEGORIES,
        );
        $stateOptions = array_map(
            static fn (string $state): array => ['value' => $state, 'label' => StatusHelper::gaAdvanceStateLabel($state)],
            GaClaim::ADVANCE_STATES,
        );

        return [
            ['field' => 'claim_number', 'headerName' => __('ga.monitoring.columns.advance_number'), 'type' => 'link', 'filter' => 'text', 'sortable' => true, 'pinned' => 'left', 'lockPinned' => true, 'lockVisible' => true, 'width' => 185, 'minWidth' => 150],
            ['field' => 'voucher_number', 'headerName' => __('payment_voucher.labels.voucher_number'), 'type' => 'link', 'filter' => 'text', 'sortable' => true, 'width' => 175, 'minWidth' => 145],
            ['field' => 'employee_name', 'headerName' => __('ga.monitoring.columns.employee'), 'type' => 'text', 'filter' => 'text', 'sortable' => true, 'width' => 225, 'minWidth' => 175],
            ['field' => 'advance_category', 'headerName' => __('ga.advance.category'), 'type' => 'text', 'filter' => 'select', 'filterOptions' => $categoryOptions, 'sortable' => true, 'width' => 145, 'minWidth' => 120],
            ['field' => 'amount', 'headerName' => __('ga.monitoring.columns.amount'), 'type' => 'money', 'filter' => 'number', 'sortable' => true, 'align' => 'right', 'width' => 175, 'minWidth' => 145],
            ['field' => 'disbursed_on', 'headerName' => __('ga.advance.disbursed_on'), 'type' => 'date', 'filter' => 'date', 'sortable' => true, 'width' => 140, 'minWidth' => 120],
            ['field' => 'days_open', 'headerName' => __('ga.monitoring.columns.days'), 'type' => 'number', 'filter' => false, 'sortable' => false, 'align' => 'right', 'width' => 130, 'minWidth' => 105],
            ['field' => 'advance_state', 'headerName' => __('ga.monitoring.columns.status'), 'type' => 'status', 'filter' => 'select', 'filterOptions' => $stateOptions, 'sortable' => false, 'width' => 210, 'minWidth' => 165],
            ['field' => 'realization_amount', 'headerName' => __('ga.settlement.realization'), 'type' => 'money', 'filter' => 'number', 'sortable' => true, 'align' => 'right', 'width' => 175, 'minWidth' => 145],
            ['field' => 'difference_amount', 'headerName' => __('ga.monitoring.columns.difference'), 'type' => 'money', 'filter' => 'number', 'sortable' => true, 'align' => 'right', 'width' => 180, 'minWidth' => 145],
            ['field' => 'actions', 'headerName' => __('common.table.action'), 'type' => 'actions', 'sortable' => false, 'filter' => false, 'pinned' => 'right', 'lockPinned' => true, 'lockVisible' => true, 'width' => 145, 'minWidth' => 115, 'align' => 'right'],
        ];
    }

    /**
     * @param  array<string, mixed>  $filters
     */
    public function gridResponse(Request $request, array $filters): GridResponse
    {
        $resolved = $this->execute($request, $filters);

        return new GridResponse(page: $resolved['page'], rows: $resolved['rows'], totals: $resolved['totals']);
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    public function ssrPayload(Request $request, array $filters): array
    {
        $pageSize = $this->resolvedPageSize($request);
        $resolved = $this->execute($request, $filters, $pageSize);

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
            'advances' => $paginator,
            'totalAmount' => $resolved['total_amount'],
            'gridColumns' => $this->columnDefinitions(),
            'gridInitialRows' => $resolved['rows'],
            'gridInitialPagination' => $page->pagination(),
            'gridInitialTotals' => $resolved['totals'],
            'gridPageSize' => $pageSize,
            'tableViewPayload' => TableViewRegistry::ssrPayload($request->user(), self::TABLE_KEY, $request),
        ];
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return array{page: GridPageResult, rows: list<array<string, mixed>>, totals: array<string, array<string, mixed>>, total_amount: string}
     */
    private function execute(Request $request, array $filters, ?int $defaultPerPage = null): array
    {
        $gridRequest = GridRequest::fromHttpRequest($request, $defaultPerPage);
        $queue = (string) ($filters['queue'] ?? AdvanceMonitoringFilters::DEFAULT_QUEUE);
        [$disbursedSql, $disbursedBindings] = GaClaim::disbursedOnSql();

        // Filter `q` with explicit ESCAPE '!' while delegating queue/department/category/disbursed/overdue to AdvanceMonitoringFilters.
        $baseFilters = $filters;
        $topQ = trim((string) ($baseFilters['q'] ?? ''));
        unset($baseFilters['q']);

        $query = AdvanceMonitoringFilters::apply(GaClaim::query()->withDisbursedOn(), $baseFilters)
            ->with(AdvanceMonitoringFilters::eagerLoads());

        if ($topQ !== '' && $gridRequest->search === '') {
            $this->applyAdvanceSearch($query, $topQ);
        }

        $columns = new GridColumnMap([
            GridColumn::text('claim_number', dbColumn: 'ga_claims.claim_number', sortable: true, filterable: true, searchable: true),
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
            GridColumn::text(
                key: 'employee_name',
                sortable: true,
                sortUsing: static fn (Builder $q, string $dir) => $q->orderByRaw('('.self::EMPLOYEE_NAME_SQL.') '.($dir === 'desc' ? 'DESC' : 'ASC')),
                filterable: true,
                filterUsing: static fn (Builder $q, GridFilterCriterion $c) => GridEloquentFilters::applySubqueryText($q, self::EMPLOYEE_NAME_SQL, $c),
                searchable: true,
                searchUsing: static fn (Builder $q, string $term) => $q->whereHas(
                    'employee',
                    static fn (Builder $e) => GridQueryApplier::applyLike($e, 'employees.name', $term, GridFilterCriterion::OP_CONTAINS)
                ),
            ),
            GridColumn::enum('advance_category', dbColumn: 'ga_claims.advance_category', allowedValues: GaClaim::ADVANCE_CATEGORIES, sortable: true, filterable: true),
            GridColumn::number('amount', dbColumn: 'ga_claims.amount', sortable: true, filterable: true),
            GridColumn::date(
                key: 'disbursed_on',
                sortable: true,
                sortUsing: static fn (Builder $q, string $dir) => $q->orderBy('disbursed_on', $dir === 'desc' ? 'desc' : 'asc'),
                filterable: true,
                filterUsing: static fn (Builder $q, GridFilterCriterion $c) => GridEloquentFilters::applySubqueryDate($q, $disbursedSql, $disbursedBindings, $c),
            ),
            GridColumn::enum(
                key: 'advance_state',
                allowedValues: GaClaim::ADVANCE_STATES,
                filterable: true,
                filterUsing: static fn (Builder $q, GridFilterCriterion $c) => self::applyAdvanceStateFilter($q, $c),
            ),
            GridColumn::number(
                key: 'realization_amount',
                sortable: true,
                sortUsing: static fn (Builder $q, string $dir) => $q->orderByRaw('('.self::REALIZATION_SQL.') '.($dir === 'desc' ? 'DESC' : 'ASC')),
                filterable: true,
                filterUsing: static fn (Builder $q, GridFilterCriterion $c) => GridEloquentFilters::applySubqueryNumeric($q, self::REALIZATION_SQL, [], $c),
            ),
            GridColumn::number(
                key: 'difference_amount',
                sortable: true,
                sortUsing: static fn (Builder $q, string $dir) => $q->orderByRaw('('.self::DIFFERENCE_SQL.') '.($dir === 'desc' ? 'DESC' : 'ASC')),
                filterable: true,
                filterUsing: static fn (Builder $q, GridFilterCriterion $c) => GridEloquentFilters::applySubqueryNumeric($q, self::DIFFERENCE_SQL, [], $c),
            ),
        ]);

        $page = GridQueryApplier::apply(
            query: $query,
            request: $gridRequest,
            columns: $columns,
            defaultOrder: static fn (Builder $q) => AdvanceMonitoringFilters::applyOrder($q, $queue),
            tieBreaker: static fn (Builder $q) => $q->orderByDesc('ga_claims.id'),
        );

        // Compute BCMath totals over the entire filtered dataset in a single chunked O(1) pass.
        $filtered = GridQueryApplier::applySearchAndFilters($query, $gridRequest, $columns)['query'];
        $sumAmount = Money::zero(2);
        $sumRealization = Money::zero(2);
        $hasRows = false;
        $hasRealization = false;
        $filtered->setEagerLoads([])
            ->select(['ga_claims.id', 'ga_claims.amount'])
            ->selectRaw(self::REALIZATION_SQL.' as settlement_realization_amount')
            ->reorder()
            ->chunkById(500, static function ($chunk) use (&$sumAmount, &$sumRealization, &$hasRows, &$hasRealization): void {
                foreach ($chunk as $row) {
                    $hasRows = true;
                    $sumAmount = Money::add($sumAmount, Money::normalize($row->amount ?? '0', 2), 2);
                    if ($row->settlement_realization_amount !== null) {
                        $hasRealization = true;
                        $sumRealization = Money::add($sumRealization, Money::normalize($row->settlement_realization_amount, 2), 2);
                    }
                }
            }, 'ga_claims.id', 'id');

        $totals = [];
        if ($hasRows) {
            $totals['claim_number'] = GridCells::text(__('table.totals.label'), __('table.totals.label'));
            $totals['amount'] = GridCells::money($sumAmount, 'Rp '.$this->formatter->money($sumAmount, 2), 'IDR', 2);
            if ($hasRealization) {
                $totals['realization_amount'] = GridCells::money($sumRealization, 'Rp '.$this->formatter->money($sumRealization, 2), 'IDR', 2);
            }
        }

        $agedStates = [
            GaClaim::ADVANCE_STATE_OPEN,
            GaClaim::ADVANCE_STATE_AWAITING_FINANCE,
            GaClaim::ADVANCE_STATE_AWAITING_SHORTFALL_PAYMENT,
        ];
        $alertDays = GaClaim::advanceSettlementAlertDays();
        $rows = [];

        /** @var GaClaim $advance */
        foreach ($page->rows as $advance) {
            $state = $advance->advanceState();
            $settlement = $advance->advanceSettlement;
            $disbursedOn = $advance->disbursedOn();
            $detailUrl = PortalPath::routePath('finance.ga-claims.show', $advance, $request);
            $voucher = $advance->paymentVoucher;
            $days = in_array($state, $agedStates, true) ? $advance->daysSinceDisbursement() : null;
            $overdue = $advance->isAdvanceSettlementOverdue();

            $note = match (true) {
                $state === GaClaim::ADVANCE_STATE_OPEN && $settlement?->status === 'NEED_REVISION' => __('ga.monitoring.status_note.revision_requested'),
                in_array($state, [GaClaim::ADVANCE_STATE_AWAITING_FINANCE, GaClaim::ADVANCE_STATE_AWAITING_SHORTFALL_PAYMENT], true) && $settlement?->submitted_at !== null => __('ga.monitoring.status_note.submitted', ['date' => $this->formatter->timestamp($settlement->submitted_at, 'date')]),
                $state === GaClaim::ADVANCE_STATE_SETTLED && $settlement?->completed_at !== null => __('ga.monitoring.status_note.settled', ['date' => $this->formatter->timestamp($settlement->completed_at, 'date')]),
                default => null,
            };

            $directionKey = AdvanceMonitoringFilters::differenceDirectionKey($settlement?->outcome);
            $directionLabel = $directionKey !== null ? __($directionKey) : null;

            $amountExact = Money::normalize($advance->amount ?? '0', 2);
            $realizationCell = $settlement?->realization_amount !== null
                ? GridCells::money(
                    raw: Money::normalize($settlement->realization_amount, 2),
                    formatted: 'Rp '.$this->formatter->money((string) $settlement->realization_amount, 2),
                    currency: 'IDR',
                    scale: 2,
                )
                : GridCells::money(null, '—', 'IDR', 2);

            $differenceCell = ($settlement !== null && $directionLabel !== null)
                ? GridCells::money(
                    raw: Money::normalize($settlement->difference_amount ?? '0', 2),
                    formatted: 'Rp '.$this->formatter->money((string) $settlement->difference_amount, 2),
                    currency: 'IDR',
                    scale: 2,
                    subtitle: $directionLabel,
                )
                : GridCells::money(null, '—', 'IDR', 2);

            $stateBadges = [];
            if ($overdue) {
                $stateBadges[] = [
                    'label' => __('ga.advance.overdue_badge', ['days' => $alertDays]),
                    'tone' => 'warning',
                ];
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
            if ($state === GaClaim::ADVANCE_STATE_OPEN && $advance->isPaid()) {
                $actions[] = GridAction::make(
                    key: 'settlement',
                    label: __('ga.settlement.title'),
                    url: PortalPath::routePath('finance.ga-claims.settlement.create', $advance, $request),
                    icon: 'file-text',
                );
            }

            $rows[] = GridResponse::row(
                id: (string) $advance->getRouteKey(),
                cells: [
                    'claim_number' => GridCells::link((string) $advance->claim_number, $detailUrl, (string) $advance->claim_number),
                    'voucher_number' => $voucher
                        ? GridCells::link(
                            raw: (string) $voucher->voucher_number,
                            href: PortalPath::routePath('finance.payment-vouchers.show', $voucher, $request),
                            formatted: (string) $voucher->voucher_number,
                        )
                        : GridCells::text(null, '—'),
                    'employee_name' => GridCells::text(
                        raw: (string) ($advance->employee?->name ?? '—'),
                        formatted: (string) ($advance->employee?->name ?? '—'),
                        subtitle: $advance->resolvedDepartmentName(),
                    ),
                    'advance_category' => GridCells::text(
                        raw: (string) ($advance->advance_category ?? ''),
                        formatted: GaClaim::advanceCategoryLabel($advance->advance_category),
                    ),
                    'amount' => GridCells::money(
                        raw: $amountExact,
                        formatted: 'Rp '.$this->formatter->money($amountExact, 2),
                        currency: 'IDR',
                        scale: 2,
                    ),
                    'disbursed_on' => $disbursedOn !== null
                        ? GridCells::date($disbursedOn, $this->formatter->date($disbursedOn) ?? '—')
                        : GridCells::date(null, '—'),
                    'days_open' => GridCells::number(
                        raw: $days,
                        formatted: $days !== null ? (string) $days : '—',
                        maxDecimals: 0,
                        subtitle: $overdue ? __('ga.advance.overdue_badge', ['days' => $alertDays]) : null,
                        subtitleTone: $overdue ? 'warning' : null,
                    ),
                    'advance_state' => GridCells::status(
                        raw: $state,
                        label: StatusHelper::gaAdvanceStateLabel($state),
                        tone: StatusHelper::gaAdvanceStateTone($state),
                        badges: $stateBadges,
                        subtitle: $note,
                    ),
                    'realization_amount' => $realizationCell,
                    'difference_amount' => $differenceCell,
                ],
                actions: $actions,
            );
        }

        PurchasingNavigation::rememberRowWindow('finance.ga-claims.advances.index', $rows);

        return [
            'page' => $page,
            'rows' => $rows,
            'totals' => $totals,
            'total_amount' => $sumAmount,
        ];
    }

    private function applyAdvanceSearch(Builder $query, string $term): void
    {
        $query->where(static function (Builder $sub) use ($term): void {
            GridQueryApplier::applyLike($sub, 'ga_claims.claim_number', $term, GridFilterCriterion::OP_CONTAINS, false, 'or');
            $sub->orWhereHas('paymentVoucher', static fn (Builder $pv) => GridQueryApplier::applyLike($pv, 'payment_vouchers.voucher_number', $term, GridFilterCriterion::OP_CONTAINS));
            $sub->orWhereHas('employee', static fn (Builder $e) => GridQueryApplier::applyLike($e, 'employees.name', $term, GridFilterCriterion::OP_CONTAINS));
        });
    }

    private static function applyAdvanceStateFilter(Builder $query, GridFilterCriterion $criterion): void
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
            ? array_values(array_intersect($criterion->values, GaClaim::ADVANCE_STATES))
            : ($criterion->val !== null && in_array($criterion->val, GaClaim::ADVANCE_STATES, true) ? [$criterion->val] : []);

        if ($values === []) {
            return;
        }

        if ($op === GridFilterCriterion::OP_NEQ) {
            $target = $values[0];
            $query->whereNot(static fn (Builder $sub) => $sub->whereAdvanceState($target));

            return;
        }

        $query->where(static function (Builder $sub) use ($values): void {
            foreach ($values as $state) {
                $sub->orWhere(static fn (Builder $one) => $one->whereAdvanceState($state));
            }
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
