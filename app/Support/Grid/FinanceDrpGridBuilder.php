<?php

namespace App\Support\Grid;

use App\Models\GaClaim;
use App\Models\LocalInvoice;
use App\Models\PaymentBatch;
use App\Models\PaymentGroup;
use App\Models\PaymentItem;
use App\Models\SupplierOverpaymentRefund;
use App\Models\User;
use App\Services\Payment\PaymentTransferGuard;
use App\Services\RegionalDisplayFormatter;
use App\Services\UserPreferenceService;
use App\Support\BusinessTime;
use App\Support\Money;
use App\Support\PortalPath;
use App\Support\PurchasingNavigation;
use App\Support\StatusHelper;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Throwable;

/**
 * Shared server-side AG Grid builder for Finance DRP bulk-action surfaces:
 * - DRP Supplier: Candidate Invoices (`finance.drp.supplier_candidates`) & Batches (`finance.drp.supplier_batches`)
 * - DRP GA: Candidate Claims (`finance.drp.ga_candidates`) & Batches (`finance.drp.ga_batches`)
 * - DRP Paid: Payment Execution & Overpayment Monitor (`finance.drp.paid`)
 *
 * Security & correctness invariants:
 * - Zero raw HTML in cells (100% typed GridCells / GridAction payloads).
 * - Parameterized LIKE queries with explicit `ESCAPE '!'`.
 * - Strict Hashid decoding on `supplier_id` (raw digits or invalid hash -> 404).
 * - Authoritative server-side BCMath pinned bottom totals across the entire filtered dataset.
 * - Business dates converted via `App\Support\BusinessTime`.
 */
final class FinanceDrpGridBuilder
{
    private const SUPPLIER_NAME_SQL = "COALESCE(NULLIF((SELECT s.company_name FROM suppliers AS s WHERE s.user_id = local_invoices.supplier_id LIMIT 1), ''), (SELECT u.name FROM users AS u WHERE u.id = local_invoices.supplier_id LIMIT 1), '')";

    private const EMPLOYEE_NAME_SQL = "COALESCE((SELECT e.name FROM employees AS e WHERE e.id = ga_claims.employee_id LIMIT 1), '')";

    private const GROUPS_COUNT_SQL = '(SELECT COUNT(*) FROM payment_groups AS pg WHERE pg.payment_batch_id = payment_batches.id)';

    public function __construct(
        private readonly RegionalDisplayFormatter $formatter,
        private readonly UserPreferenceService $preferences,
    ) {}

    public function resolveSupplierFilter(mixed $value): ?User
    {
        if ($value === null || $value === '') {
            return null;
        }
        abort_unless(is_string($value) && ! ctype_digit($value), 404);
        $supplier = (new User)->resolveRouteBinding($value);
        abort_unless($supplier instanceof User && $supplier->isLocalEligible(), 404);

        return $supplier;
    }

    // ---------------------------------------------------------------------
    // 1. DRP Supplier — Candidate Invoices
    // ---------------------------------------------------------------------

    /**
     * @return list<array<string, mixed>>
     */
    public function supplierCandidateColumnDefinitions(): array
    {
        return [
            ['field' => 'payee_account', 'headerName' => __('finance.drp.payee_account'), 'type' => 'text', 'filter' => 'text', 'sortable' => true, 'pinned' => 'left', 'lockPinned' => true, 'lockVisible' => true, 'width' => 260, 'minWidth' => 200],
            ['field' => 'invoice_number', 'headerName' => __('finance.drp_surface.invoice_po'), 'type' => 'text', 'filter' => 'text', 'sortable' => true, 'width' => 210, 'minWidth' => 170],
            ['field' => 'due_date', 'headerName' => __('local_invoice.labels.due_date'), 'type' => 'date', 'filter' => 'date', 'sortable' => true, 'width' => 155, 'minWidth' => 130],
            ['field' => 'verification_date', 'headerName' => __('finance.candidates.verification_date'), 'type' => 'datetime', 'filter' => 'date', 'sortable' => true, 'width' => 175, 'minWidth' => 145],
            ['field' => 'dpp_amount', 'headerName' => __('local_invoice.labels.dpp_amount'), 'type' => 'money', 'filter' => 'number', 'sortable' => true, 'align' => 'right', 'width' => 155, 'minWidth' => 130],
            ['field' => 'ppn_amount', 'headerName' => __('finance.drp_ui.ppn_amount'), 'type' => 'money', 'filter' => 'number', 'sortable' => true, 'align' => 'right', 'width' => 145, 'minWidth' => 120],
            ['field' => 'total_payment', 'headerName' => __('finance.drp.total_payment'), 'type' => 'money', 'filter' => false, 'sortable' => true, 'align' => 'right', 'width' => 165, 'minWidth' => 135],
        ];
    }

    public function supplierCandidatesGridResponse(Request $request): GridResponse
    {
        $supplier = $this->resolveSupplierFilter($request->query('supplier_id'));
        $filters = [
            'due_date_from' => self::safeCalendarDate($request->query('due_date_from')),
            'due_date_to' => self::safeCalendarDate($request->query('due_date_to')),
            'verification_date_from' => self::safeCalendarDate($request->query('verification_date_from')),
            'verification_date_to' => self::safeCalendarDate($request->query('verification_date_to')),
        ];
        [$defaultSort, $defaultDir] = $this->resolveSupplierCandidateDefaultSort($request);

        $resolved = $this->executeSupplierCandidates($request, $filters, $supplier, $defaultSort, $defaultDir);

        return new GridResponse(
            page: $resolved['page'],
            rows: $resolved['rows'],
            totals: $resolved['totals'],
        );
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    public function supplierCandidatesSsr(
        Request $request,
        array $filters,
        ?User $supplier,
        string $candidateSort,
        string $candidateDirection,
    ): array {
        $pageSize = $this->resolvedPageSize($request);
        $tableKey = 'finance.drp.supplier_candidates';
        $ssrRequest = $this->cloneRequestWithPageParam($request, 'candidate_page');
        $resolved = $this->executeSupplierCandidates($ssrRequest, $filters, $supplier, $candidateSort, $candidateDirection, $pageSize);

        /** @var GridPageResult $page */
        $page = $resolved['page'];
        $paginator = new LengthAwarePaginator(
            items: $page->rows,
            total: $page->total,
            perPage: $page->request->perPage,
            currentPage: $page->request->page,
            options: [
                'path' => $request->url(),
                'pageName' => 'candidate_page',
                'query' => $request->query(),
            ],
        );

        return [
            'eligibleInvoices' => $paginator,
            'candidateGridColumns' => $this->supplierCandidateColumnDefinitions(),
            'candidateGridInitialRows' => $resolved['rows'],
            'candidateGridInitialPagination' => $page->pagination(),
            'candidateGridInitialTotals' => $resolved['totals'],
            'candidateGridInitialSort' => [['col' => $candidateSort, 'dir' => $candidateDirection]],
            'candidateGridPageSize' => $pageSize,
            'candidateTableViewPayload' => TableViewRegistry::ssrPayload($request->user(), $tableKey, $request),
        ];
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return array{page: GridPageResult, rows: list<array<string, mixed>>, totals: array<string, array<string, mixed>>}
     */
    private function executeSupplierCandidates(
        Request $request,
        array $filters,
        ?User $supplier,
        string $defaultSort,
        string $defaultDirection,
        ?int $defaultPerPage = null,
    ): array {
        $gridRequest = GridRequest::fromHttpRequest($request, $defaultPerPage);
        $query = $this->supplierCandidatesBaseQuery($filters, $supplier);
        $columns = $this->supplierCandidatesColumnMap();

        $defaultColumn = $defaultSort === 'verification_date' ? 'local_invoices.ready_to_pay_at' : 'local_invoices.due_date';
        $dir = $defaultDirection === 'desc' ? 'desc' : 'asc';

        $page = GridQueryApplier::apply(
            query: $query,
            request: $gridRequest,
            columns: $columns,
            defaultOrder: static function (Builder $q) use ($defaultColumn, $dir): void {
                $q->orderBy($defaultColumn, $dir)->orderBy('local_invoices.id');
            },
            tieBreaker: static function (Builder $q): void {
                $q->orderBy('local_invoices.id');
            },
        );

        $totals = $this->computeSupplierCandidatesTotals($query, $gridRequest, $columns);
        $rows = [];
        foreach ($page->rows as $inv) {
            $rows[] = $this->mapSupplierCandidateRow($inv, $request);
        }

        return ['page' => $page, 'rows' => $rows, 'totals' => $totals];
    }

    /**
     * @param  array<string, mixed>  $filters
     */
    private function supplierCandidatesBaseQuery(array $filters, ?User $supplier): Builder
    {
        return LocalInvoice::eligibleForPaymentBatch()
            ->when($supplier, static fn (Builder $q) => $q->where('local_invoices.supplier_id', $supplier->id))
            ->when($filters['due_date_from'] ?? null, static fn (Builder $q, string $date) => $q->where('local_invoices.due_date', '>=', $date))
            ->when($filters['due_date_to'] ?? null, static fn (Builder $q, string $date) => $q->where('local_invoices.due_date', '<=', $date))
            ->when($filters['verification_date_from'] ?? null, static fn (Builder $q, string $date) => $q->where('local_invoices.ready_to_pay_at', '>=', BusinessTime::toStorage(BusinessTime::parseDate($date))))
            ->when($filters['verification_date_to'] ?? null, static fn (Builder $q, string $date) => $q->where('local_invoices.ready_to_pay_at', '<', BusinessTime::toStorage(BusinessTime::parseDate($date)->addDay())))
            ->whereDoesntHave('paymentItem', static function (Builder $q): void {
                $q->where('status', PaymentItem::STATUS_ACTIVE)
                    ->whereHas('group', static fn (Builder $g) => $g->where('status', PaymentGroup::STATUS_UNPAID)
                        ->whereHas('batch', static fn (Builder $b) => $b->whereIn('status', PaymentBatch::ACTIVE_STATUSES)));
            })
            ->with(['supplier.supplier', 'supplier.activeSupplierBankAccount', 'currentVerification']);
    }

    private function supplierCandidatesColumnMap(): GridColumnMap
    {
        return new GridColumnMap([
            GridColumn::text(
                key: 'payee_account',
                sortable: true,
                sortUsing: static function (Builder $q, string $dir): void {
                    $q->orderByRaw('('.self::SUPPLIER_NAME_SQL.') '.($dir === 'desc' ? 'DESC' : 'ASC'));
                },
                filterable: true,
                filterUsing: static function (Builder $q, GridFilterCriterion $c): void {
                    self::applySubqueryText($q, self::SUPPLIER_NAME_SQL, $c);
                },
                searchable: true,
                searchUsing: static function (Builder $q, string $term): void {
                    $pattern = '%'.GridQueryApplier::escapeLike($term, '!').'%';
                    $q->whereRaw('('.self::SUPPLIER_NAME_SQL.") LIKE ? ESCAPE '!'", [$pattern]);
                },
            ),
            GridColumn::text(
                key: 'invoice_number',
                dbColumn: 'local_invoices.invoice_number',
                sortable: true,
                filterable: true,
                searchable: true,
            ),
            GridColumn::text(
                key: 'po_number_search',
                dbColumn: 'local_invoices.po_number',
                searchable: true,
            ),
            GridColumn::date(
                key: 'due_date',
                dbColumn: 'local_invoices.due_date',
                sortable: true,
                filterable: true,
            ),
            GridColumn::datetime(
                key: 'verification_date',
                dbColumn: 'local_invoices.ready_to_pay_at',
                sortable: true,
                filterable: true,
            ),
            GridColumn::number(
                key: 'dpp_amount',
                dbColumn: 'local_invoices.invoice_amount',
                sortable: true,
                filterable: true,
            ),
            GridColumn::number(
                key: 'ppn_amount',
                dbColumn: 'local_invoices.tax_amount',
                sortable: true,
                filterable: true,
            ),
            GridColumn::number(
                key: 'total_payment',
                sortable: true,
                sortUsing: static function (Builder $q, string $dir): void {
                    $q->orderByRaw('(COALESCE(local_invoices.invoice_amount, 0) + COALESCE(local_invoices.tax_amount, 0)) '.($dir === 'desc' ? 'DESC' : 'ASC'));
                },
            ),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function mapSupplierCandidateRow(LocalInvoice $inv, Request $request): array
    {
        $bank = $inv->supplier?->activeSupplierBankAccount;
        $companyName = (string) ($inv->supplier?->supplier?->company_name ?: $inv->supplier?->name ?: '—');
        $bankSubtitle = $bank
            ? __('finance.drp_ui.bank_details', [
                'bank' => $bank->bank_name,
                'account' => $bank->account_number,
                'holder' => $bank->account_holder_name,
            ])
            : __('finance.drp_ui.no_active_bank_account');

        $dppExact = Money::normalize($inv->invoice_amount ?? '0', 2);
        $ppnExact = Money::normalize($inv->tax_amount ?? '0', 2);
        $netExact = $inv->currentVerification
            ? $inv->currentVerification->netPayableExact($dppExact)
            : Money::add($dppExact, $ppnExact, 2);

        $isOverdue = $inv->isOverdue();

        return GridResponse::row(
            id: (string) $inv->getRouteKey(),
            cells: [
                'payee_account' => GridCells::text($companyName, $companyName, subtitle: $bankSubtitle),
                'invoice_number' => GridCells::text(
                    (string) $inv->invoice_number,
                    (string) $inv->invoice_number,
                    subtitle: __('finance.drp_ui.po_reference', ['number' => $inv->po_number]),
                ),
                'due_date' => GridCells::date(
                    raw: $inv->due_date,
                    formatted: $this->formatter->date($inv->due_date, 'human') ?? '—',
                    subtitle: $isOverdue ? __('local_invoice.filters.overdue') : null,
                    subtitleTone: $isOverdue ? 'error' : null,
                ),
                'verification_date' => GridCells::datetime(
                    raw: $inv->ready_to_pay_at,
                    formatted: $inv->ready_to_pay_at ? BusinessTime::format($inv->ready_to_pay_at) : '—',
                    tz: '',
                ),
                'dpp_amount' => GridCells::money($dppExact, $this->formatIdr($dppExact), 'IDR', 2),
                'ppn_amount' => GridCells::money($ppnExact, $this->formatIdr($ppnExact), 'IDR', 2),
                'total_payment' => GridCells::money($netExact, $this->formatIdr($netExact), 'IDR', 2),
            ],
            smartPanelUrl: PortalPath::routePath('context-panel.show', [
                'entityType' => 'local-invoice',
                'hash' => $inv->getRouteKey(),
            ], $request),
            actions: [
                GridAction::make(
                    key: 'detail',
                    label: __('common.actions.details'),
                    url: PortalPath::routePath('finance.invoices.show', $inv, $request),
                    method: 'GET',
                    primary: true,
                ),
            ],
            selectable: true,
            extraMeta: [
                'amount_raw' => $netExact,
                'currency' => 'IDR',
                'invoice_number' => (string) $inv->invoice_number,
            ],
        );
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    private function computeSupplierCandidatesTotals(Builder $baseQuery, GridRequest $gridRequest, GridColumnMap $columns): array
    {
        $filtered = GridQueryApplier::applySearchAndFilters($baseQuery, $gridRequest, $columns)['query'];
        $sumDpp = Money::zero(2);
        $sumPpn = Money::zero(2);
        $sumNet = Money::zero(2);
        $hasRows = false;

        $filtered->setEagerLoads([])
            ->with('currentVerification')
            ->select(['local_invoices.id', 'local_invoices.invoice_amount', 'local_invoices.tax_amount'])
            ->reorder()
            ->chunkById(500, static function ($chunk) use (&$sumDpp, &$sumPpn, &$sumNet, &$hasRows): void {
                foreach ($chunk as $inv) {
                    $hasRows = true;
                    $dpp = Money::normalize($inv->invoice_amount ?? '0', 2);
                    $ppn = Money::normalize($inv->tax_amount ?? '0', 2);
                    $net = $inv->currentVerification
                        ? $inv->currentVerification->netPayableExact($dpp)
                        : Money::add($dpp, $ppn, 2);

                    $sumDpp = Money::add($sumDpp, $dpp, 2);
                    $sumPpn = Money::add($sumPpn, $ppn, 2);
                    $sumNet = Money::add($sumNet, $net, 2);
                }
            }, 'local_invoices.id', 'id');

        if (! $hasRows) {
            return [];
        }

        return [
            'payee_account' => GridCells::text(__('table.totals.label'), __('table.totals.label')),
            'dpp_amount' => GridCells::money($sumDpp, $this->formatIdr($sumDpp), 'IDR', 2),
            'ppn_amount' => GridCells::money($sumPpn, $this->formatIdr($sumPpn), 'IDR', 2),
            'total_payment' => GridCells::money($sumNet, $this->formatIdr($sumNet), 'IDR', 2),
        ];
    }

    /**
     * @return array{0: string, 1: 'asc'|'desc'}
     */
    private function resolveSupplierCandidateDefaultSort(Request $request): array
    {
        $rawSort = $request->query('sort');
        $validSort = is_string($rawSort) && in_array($rawSort, ['due_date', 'verification_date'], true);
        $sort = $validSort ? $rawSort : 'due_date';
        $rawDir = $request->query('direction');
        $dir = $validSort && in_array($rawDir, ['asc', 'desc'], true) ? $rawDir : 'asc';

        return [$sort, $dir];
    }

    // ---------------------------------------------------------------------
    // 2. DRP Supplier — Batches
    // ---------------------------------------------------------------------

    /**
     * @return list<array<string, mixed>>
     */
    public function supplierBatchColumnDefinitions(): array
    {
        return [
            ['field' => 'batch_number', 'headerName' => __('finance.drp_surface.batch_number'), 'type' => 'link', 'filter' => 'text', 'sortable' => true, 'pinned' => 'left', 'lockPinned' => true, 'lockVisible' => true, 'width' => 195, 'minWidth' => 160],
            ['field' => 'created_at', 'headerName' => __('local_invoice.labels.date'), 'type' => 'date', 'filter' => 'date', 'sortable' => true, 'width' => 135, 'minWidth' => 115],
            ['field' => 'groups_count', 'headerName' => __('finance.drp.group_payee'), 'type' => 'number', 'filter' => 'number', 'sortable' => true, 'align' => 'right', 'width' => 145, 'minWidth' => 120],
            ['field' => 'total_subtotal', 'headerName' => __('finance.drp.total_amount_rp'), 'type' => 'money', 'filter' => 'number', 'sortable' => true, 'align' => 'right', 'width' => 165, 'minWidth' => 135],
            ['field' => 'total_bank_fee', 'headerName' => __('finance.drp.total_fee_rp'), 'type' => 'money', 'filter' => 'number', 'sortable' => true, 'align' => 'right', 'width' => 145, 'minWidth' => 120],
            ['field' => 'status', 'headerName' => __('local_invoice.labels.status'), 'type' => 'status', 'filter' => 'select', 'filterOptions' => $this->batchStatusOptions(), 'sortable' => true, 'width' => 155, 'minWidth' => 130],
            ['field' => 'actions', 'headerName' => __('common.table.action'), 'type' => 'actions', 'sortable' => false, 'filter' => false, 'pinned' => 'right', 'lockPinned' => true, 'lockVisible' => true, 'width' => 135, 'minWidth' => 115, 'align' => 'right'],
        ];
    }

    public function supplierBatchesGridResponse(Request $request, bool $readOnly = false): GridResponse
    {
        $resolved = $this->executeBatches($request, PaymentBatch::TYPE_SUPPLIER, null, $readOnly);

        return new GridResponse(page: $resolved['page'], rows: $resolved['rows'], totals: $resolved['totals']);
    }

    /**
     * @return array<string, mixed>
     */
    public function supplierBatchesSsr(Request $request, bool $readOnly = false): array
    {
        $pageSize = $this->resolvedPageSize($request);
        $tableKey = $readOnly ? 'purchasing.drp.supplier' : 'finance.drp.supplier_batches';
        $resolved = $this->executeBatches($request, PaymentBatch::TYPE_SUPPLIER, $pageSize, $readOnly);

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
            'batches' => $paginator,
            'batchGridColumns' => $this->supplierBatchColumnDefinitions(),
            'batchGridInitialRows' => $resolved['rows'],
            'batchGridInitialPagination' => $page->pagination(),
            'batchGridInitialTotals' => $resolved['totals'],
            'batchGridPageSize' => $pageSize,
            'batchTableViewPayload' => TableViewRegistry::ssrPayload($request->user(), $tableKey, $request),
        ];
    }

    // ---------------------------------------------------------------------
    // 3. DRP GA — Candidate Claims
    // ---------------------------------------------------------------------

    /**
     * @return list<array<string, mixed>>
     */
    public function gaCandidateColumnDefinitions(): array
    {
        $typeOptions = array_map(
            static fn (string $type): array => ['value' => $type, 'label' => GaClaim::claimTypeLabel($type)],
            GaClaim::CLAIM_TYPES,
        );

        return [
            ['field' => 'payee_account', 'headerName' => __('finance.drp.payee_account'), 'type' => 'text', 'filter' => 'text', 'sortable' => true, 'pinned' => 'left', 'lockPinned' => true, 'lockVisible' => true, 'width' => 270, 'minWidth' => 210],
            ['field' => 'claim_number', 'headerName' => __('ga.review.claim_number'), 'type' => 'text', 'filter' => 'text', 'sortable' => true, 'width' => 195, 'minWidth' => 160],
            ['field' => 'claim_type', 'headerName' => __('ga.labels.claim_type'), 'type' => 'text', 'filter' => 'select', 'filterOptions' => $typeOptions, 'sortable' => true, 'width' => 185, 'minWidth' => 150],
            ['field' => 'verification_date', 'headerName' => __('finance.candidates.verification_date'), 'type' => 'datetime', 'filter' => 'date', 'sortable' => true, 'width' => 175, 'minWidth' => 145],
            ['field' => 'amount', 'headerName' => __('finance.drp.total_amount_rp'), 'type' => 'money', 'filter' => 'number', 'sortable' => true, 'align' => 'right', 'width' => 165, 'minWidth' => 135],
        ];
    }

    public function gaCandidatesGridResponse(Request $request): GridResponse
    {
        $rawType = $request->query('claim_type');
        $filters = [
            'q' => GridRequest::queryString($request, 'q'),
            'claim_type' => is_string($rawType) && in_array($rawType, GaClaim::CLAIM_TYPES, true) ? $rawType : null,
        ];
        $resolved = $this->executeGaCandidates($request, $filters);

        return new GridResponse(page: $resolved['page'], rows: $resolved['rows'], totals: $resolved['totals']);
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    public function gaCandidatesSsr(Request $request, array $filters): array
    {
        $pageSize = $this->resolvedPageSize($request);
        $tableKey = 'finance.drp.ga_candidates';
        $ssrRequest = $this->cloneRequestWithPageParam($request, 'candidate_page');
        $resolved = $this->executeGaCandidates($ssrRequest, $filters, $pageSize);

        /** @var GridPageResult $page */
        $page = $resolved['page'];
        $paginator = new LengthAwarePaginator(
            items: $page->rows,
            total: $page->total,
            perPage: $page->request->perPage,
            currentPage: $page->request->page,
            options: ['path' => $request->url(), 'pageName' => 'candidate_page', 'query' => $request->query()],
        );

        return [
            'eligibleClaims' => $paginator,
            'candidateGridColumns' => $this->gaCandidateColumnDefinitions(),
            'candidateGridInitialRows' => $resolved['rows'],
            'candidateGridInitialPagination' => $page->pagination(),
            'candidateGridInitialTotals' => $resolved['totals'],
            'candidateGridPageSize' => $pageSize,
            'candidateTableViewPayload' => TableViewRegistry::ssrPayload($request->user(), $tableKey, $request),
        ];
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return array{page: GridPageResult, rows: list<array<string, mixed>>, totals: array<string, array<string, mixed>>}
     */
    private function executeGaCandidates(Request $request, array $filters, ?int $defaultPerPage = null): array
    {
        $gridRequest = GridRequest::fromHttpRequest($request, $defaultPerPage);
        $topSearch = trim((string) ($filters['q'] ?? ''));

        $query = GaClaim::eligibleForPaymentBatch()
            ->when($filters['claim_type'] ?? null, static fn (Builder $q, string $type) => $q->where('ga_claims.claim_type', $type))
            ->when($topSearch !== '', static function (Builder $query) use ($topSearch): void {
                $query->where(static function (Builder $sub) use ($topSearch): void {
                    GridQueryApplier::applyLike($sub, 'ga_claims.claim_number', $topSearch, GridFilterCriterion::OP_CONTAINS, false, 'or');
                    $sub->orWhereHas('employee', static function (Builder $employee) use ($topSearch): void {
                        $employee->where(static function (Builder $empSub) use ($topSearch): void {
                            GridQueryApplier::applyLike($empSub, 'employees.name', $topSearch, GridFilterCriterion::OP_CONTAINS, false, 'or');
                            GridQueryApplier::applyLike($empSub, 'employees.department', $topSearch, GridFilterCriterion::OP_CONTAINS, false, 'or');
                        });
                    });
                    $sub->orWhereHas('paymentVoucher', static function (Builder $voucher) use ($topSearch): void {
                        GridQueryApplier::applyLike($voucher, 'payment_vouchers.voucher_number', $topSearch, GridFilterCriterion::OP_CONTAINS);
                    });
                });
            })
            ->with(['employee', 'bankAccount', 'paymentVoucher']);

        $columns = new GridColumnMap([
            GridColumn::text(
                key: 'payee_account',
                sortable: true,
                sortUsing: static function (Builder $q, string $dir): void {
                    $q->orderByRaw('('.self::EMPLOYEE_NAME_SQL.') '.($dir === 'desc' ? 'DESC' : 'ASC'));
                },
                filterable: true,
                filterUsing: static function (Builder $q, GridFilterCriterion $c): void {
                    self::applySubqueryText($q, self::EMPLOYEE_NAME_SQL, $c);
                },
                searchable: true,
                searchUsing: static function (Builder $q, string $term): void {
                    $q->whereHas('employee', static function (Builder $emp) use ($term): void {
                        $emp->where(static function (Builder $empSub) use ($term): void {
                            GridQueryApplier::applyLike($empSub, 'employees.name', $term, GridFilterCriterion::OP_CONTAINS, false, 'or');
                            GridQueryApplier::applyLike($empSub, 'employees.department', $term, GridFilterCriterion::OP_CONTAINS, false, 'or');
                        });
                    });
                },
            ),
            GridColumn::text(
                key: 'claim_number',
                dbColumn: 'ga_claims.claim_number',
                sortable: true,
                filterable: true,
                searchable: true,
            ),
            GridColumn::text(
                key: 'voucher_search',
                searchable: true,
                searchUsing: static function (Builder $q, string $term): void {
                    $q->whereHas('paymentVoucher', static function (Builder $voucher) use ($term): void {
                        GridQueryApplier::applyLike($voucher, 'payment_vouchers.voucher_number', $term, GridFilterCriterion::OP_CONTAINS);
                    });
                },
            ),
            GridColumn::enum(
                key: 'claim_type',
                dbColumn: 'ga_claims.claim_type',
                allowedValues: GaClaim::CLAIM_TYPES,
                sortable: true,
                filterable: true,
            ),
            GridColumn::datetime(
                key: 'verification_date',
                dbColumn: 'ga_claims.ready_to_pay_at',
                sortable: true,
                filterable: true,
            ),
            GridColumn::number(
                key: 'amount',
                dbColumn: 'ga_claims.amount',
                sortable: true,
                filterable: true,
            ),
        ]);

        $page = GridQueryApplier::apply(
            query: $query,
            request: $gridRequest,
            columns: $columns,
            defaultOrder: static fn (Builder $q) => $q->orderBy('ga_claims.ready_to_pay_at')->orderBy('ga_claims.id'),
            tieBreaker: static fn (Builder $q) => $q->orderBy('ga_claims.id'),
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
                'payee_account' => GridCells::text(__('table.totals.label'), __('table.totals.label')),
                'amount' => GridCells::money($sumAmount, $this->formatIdr($sumAmount), 'IDR', 2),
            ]
            : [];

        $rows = [];
        foreach ($page->rows as $claim) {
            $bank = $claim->resolvedBankDetails();
            $empName = (string) ($claim->employee?->name ?? '—');
            $empDept = trim((string) ($claim->employee?->department ?? ''));
            $payeeDisplay = $empDept !== '' ? "{$empName} · {$empDept}" : $empName;
            $bankLine = __('finance.drp_ui.bank_details', [
                'bank' => $bank['bank_name'],
                'account' => $bank['account_number'],
                'holder' => $bank['account_holder_name'],
            ]);
            if (! empty($bank['label'])) {
                $bankLine .= ' ['.$bank['label'].']';
            }
            $exactAmount = Money::normalize($claim->amount ?? '0', 2);

            $rows[] = GridResponse::row(
                id: (string) $claim->getRouteKey(),
                cells: [
                    'payee_account' => GridCells::text($empName, $payeeDisplay, subtitle: $bankLine),
                    'claim_number' => GridCells::text(
                        (string) $claim->claim_number,
                        (string) $claim->claim_number,
                        subtitle: $claim->paymentVoucher?->voucher_number,
                        subtitleTone: $claim->paymentVoucher ? 'info' : null,
                    ),
                    'claim_type' => GridCells::text((string) $claim->claim_type, $claim->typeDisplay()),
                    'verification_date' => GridCells::datetime(
                        raw: $claim->ready_to_pay_at,
                        formatted: $claim->ready_to_pay_at ? BusinessTime::format($claim->ready_to_pay_at) : '—',
                        tz: '',
                    ),
                    'amount' => GridCells::money($exactAmount, $this->formatIdr($exactAmount), 'IDR', 2),
                ],
                selectable: true,
                actions: [
                    GridAction::make(
                        key: 'detail',
                        label: __('common.actions.details'),
                        url: PortalPath::routePath('finance.ga-claims.show', $claim, $request),
                        method: 'GET',
                        primary: true,
                    ),
                ],
                extraMeta: [
                    'amount_raw' => $exactAmount,
                    'currency' => 'IDR',
                    'claim_number' => (string) $claim->claim_number,
                ],
            );
        }

        return ['page' => $page, 'rows' => $rows, 'totals' => $totals];
    }

    // ---------------------------------------------------------------------
    // 4. DRP GA — Batches
    // ---------------------------------------------------------------------

    /**
     * @return list<array<string, mixed>>
     */
    public function gaBatchColumnDefinitions(): array
    {
        return [
            ['field' => 'batch_number', 'headerName' => __('finance.drp_surface.batch_number'), 'type' => 'link', 'filter' => 'text', 'sortable' => true, 'pinned' => 'left', 'lockPinned' => true, 'lockVisible' => true, 'width' => 210, 'minWidth' => 170],
            ['field' => 'created_at', 'headerName' => __('local_invoice.labels.date'), 'type' => 'date', 'filter' => 'date', 'sortable' => true, 'width' => 135, 'minWidth' => 115],
            ['field' => 'groups_count', 'headerName' => __('ga.labels.active_employees'), 'type' => 'number', 'filter' => 'number', 'sortable' => true, 'align' => 'right', 'width' => 150, 'minWidth' => 125],
            ['field' => 'total_subtotal', 'headerName' => __('finance.drp.total_amount_rp'), 'type' => 'money', 'filter' => 'number', 'sortable' => true, 'align' => 'right', 'width' => 165, 'minWidth' => 135],
            ['field' => 'status', 'headerName' => __('local_invoice.labels.status'), 'type' => 'status', 'filter' => 'select', 'filterOptions' => $this->batchStatusOptions(), 'sortable' => true, 'width' => 155, 'minWidth' => 130],
            ['field' => 'actions', 'headerName' => __('common.table.action'), 'type' => 'actions', 'sortable' => false, 'filter' => false, 'pinned' => 'right', 'lockPinned' => true, 'lockVisible' => true, 'width' => 155, 'minWidth' => 130, 'align' => 'right'],
        ];
    }

    public function gaBatchesGridResponse(Request $request, bool $readOnly = false): GridResponse
    {
        $resolved = $this->executeBatches($request, PaymentBatch::TYPE_GA, null, $readOnly);

        return new GridResponse(page: $resolved['page'], rows: $resolved['rows'], totals: $resolved['totals']);
    }

    /**
     * @return array<string, mixed>
     */
    public function gaBatchesSsr(Request $request, bool $readOnly = false): array
    {
        $pageSize = $this->resolvedPageSize($request);
        $tableKey = $readOnly ? 'purchasing.drp.ga' : 'finance.drp.ga_batches';
        $resolved = $this->executeBatches($request, PaymentBatch::TYPE_GA, $pageSize, $readOnly);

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
            'batches' => $paginator,
            'batchGridColumns' => $this->gaBatchColumnDefinitions(),
            'batchGridInitialRows' => $resolved['rows'],
            'batchGridInitialPagination' => $page->pagination(),
            'batchGridInitialTotals' => $resolved['totals'],
            'batchGridPageSize' => $pageSize,
            'batchTableViewPayload' => TableViewRegistry::ssrPayload($request->user(), $tableKey, $request),
        ];
    }

    /**
     * @return array{page: GridPageResult, rows: list<array<string, mixed>>, totals: array<string, array<string, mixed>>}
     */
    private function executeBatches(Request $request, string $batchType, ?int $defaultPerPage = null, bool $readOnly = false): array
    {
        $gridRequest = GridRequest::fromHttpRequest($request, $defaultPerPage);
        $query = PaymentBatch::query()
            ->where('payment_batches.batch_type', $batchType)
            ->withCount('groups');

        $columns = new GridColumnMap([
            GridColumn::text('batch_number', dbColumn: 'payment_batches.batch_number', sortable: true, filterable: true, searchable: true),
            GridColumn::datetime('created_at', dbColumn: 'payment_batches.created_at', sortable: true, filterable: true),
            GridColumn::number(
                key: 'groups_count',
                sortable: true,
                sortUsing: static fn (Builder $q, string $dir) => $q->orderByRaw(self::GROUPS_COUNT_SQL.' '.($dir === 'desc' ? 'DESC' : 'ASC')),
                filterable: true,
                filterUsing: static fn (Builder $q, GridFilterCriterion $c) => GridEloquentFilters::applySubqueryNumeric($q, self::GROUPS_COUNT_SQL, [], $c),
            ),
            GridColumn::number('total_subtotal', dbColumn: 'payment_batches.total_subtotal', sortable: true, filterable: true),
            GridColumn::number('total_bank_fee', dbColumn: 'payment_batches.total_bank_fee', sortable: true, filterable: true),
            GridColumn::enum(
                key: 'status',
                dbColumn: 'payment_batches.status',
                allowedValues: [
                    PaymentBatch::STATUS_DRAFT,
                    PaymentBatch::STATUS_FINALIZED,
                    PaymentBatch::STATUS_PARTIALLY_PAID,
                    PaymentBatch::STATUS_PAID,
                    PaymentBatch::STATUS_CANCELLED,
                ],
                sortable: true,
                filterable: true,
            ),
        ]);

        $page = GridQueryApplier::apply(
            query: $query,
            request: $gridRequest,
            columns: $columns,
            defaultOrder: static fn (Builder $q) => $q->orderByDesc('payment_batches.id'),
            tieBreaker: static fn (Builder $q) => $q->orderByDesc('payment_batches.id'),
        );

        $filtered = GridQueryApplier::applySearchAndFilters($query, $gridRequest, $columns)['query'];
        $sumSubtotal = Money::zero(2);
        $sumFee = Money::zero(2);
        $hasRows = false;
        $filtered->setEagerLoads([])
            ->select(['payment_batches.id', 'payment_batches.total_subtotal', 'payment_batches.total_bank_fee'])
            ->reorder()
            ->chunkById(500, static function ($chunk) use (&$sumSubtotal, &$sumFee, &$hasRows): void {
                foreach ($chunk as $batch) {
                    $hasRows = true;
                    $sumSubtotal = Money::add($sumSubtotal, Money::normalize($batch->total_subtotal ?? '0', 2), 2);
                    $sumFee = Money::add($sumFee, Money::normalize($batch->total_bank_fee ?? '0', 2), 2);
                }
            }, 'payment_batches.id', 'id');

        $isSupplier = $batchType === PaymentBatch::TYPE_SUPPLIER;
        $totals = [];
        if ($hasRows) {
            $totals['batch_number'] = GridCells::text(__('table.totals.label'), __('table.totals.label'));
            $totals['total_subtotal'] = GridCells::money($sumSubtotal, $this->formatIdr($sumSubtotal), 'IDR', 2);
            if ($isSupplier) {
                $totals['total_bank_fee'] = GridCells::money($sumFee, $this->formatIdr($sumFee), 'IDR', 2);
            }
        }

        $rows = [];
        foreach ($page->rows as $batch) {
            $showRouteName = $readOnly ? 'purchasing.drp.show' : 'finance.drp.show';
            $showUrl = PortalPath::routePath($showRouteName, $batch, $request);
            $subtotalExact = Money::normalize($batch->total_subtotal ?? '0', 2);
            $feeExact = Money::normalize($batch->total_bank_fee ?? '0', 2);
            $statusVal = (string) $batch->status;
            $selectable = $readOnly
                ? false
                : ($isSupplier
                    ? $statusVal !== PaymentBatch::STATUS_CANCELLED
                    : in_array($statusVal, PaymentTransferGuard::ELIGIBLE_STATUSES, true));

            $cells = [
                'batch_number' => GridCells::link(
                    raw: (string) $batch->batch_number,
                    href: $showUrl,
                    formatted: (string) $batch->batch_number,
                    subtitle: ! $isSupplier && $batch->transfer_exported_at ? __('finance.drp_surface.transfer_exported_badge') : null,
                    subtitleTone: ! $isSupplier && $batch->transfer_exported_at ? 'success' : null,
                ),
                'created_at' => GridCells::date(
                    raw: $batch->created_at ? BusinessTime::toBusiness($batch->created_at)->toDateString() : null,
                    formatted: $batch->created_at ? $this->formatter->timestamp($batch->created_at, 'date') : '—',
                ),
                'groups_count' => GridCells::number(
                    raw: (int) $batch->groups_count,
                    formatted: $isSupplier
                        ? trans_choice('finance.copy_review.accounts_count', (int) $batch->groups_count, ['count' => (int) $batch->groups_count])
                        : trans_choice('common.final_copy.employee_count', (int) $batch->groups_count),
                    maxDecimals: 0,
                ),
                'total_subtotal' => GridCells::money($subtotalExact, $this->formatIdr($subtotalExact), 'IDR', 2),
                'status' => GridCells::status(
                    raw: $statusVal,
                    label: StatusHelper::localFinanceLabel($statusVal),
                    tone: StatusHelper::paymentBatchTone($statusVal),
                ),
            ];

            if ($isSupplier) {
                $cells['total_bank_fee'] = GridCells::money($feeExact, $this->formatIdr($feeExact), 'IDR', 2);
            }

            $rows[] = GridResponse::row(
                id: (string) $batch->getRouteKey(),
                cells: $cells,
                smartPanelUrl: PortalPath::routePath('context-panel.show', [
                    'entityType' => 'payment-batch',
                    'hash' => $batch->getRouteKey(),
                ], $request),
                selectable: $selectable,
                actions: [
                    GridAction::make(
                        key: 'detail',
                        label: ($readOnly || $isSupplier) ? __('common.actions.details') : __('finance.drp.review_pay'),
                        url: $showUrl,
                        primary: true,
                        icon: 'eye',
                    ),
                ],
                extraMeta: [
                    'amount_raw' => $subtotalExact,
                    'currency' => 'IDR',
                    'batch_number' => (string) $batch->batch_number,
                ],
            );
        }

        PurchasingNavigation::rememberRowWindow(
            ($readOnly ? 'purchasing' : 'finance').'.drp.'.($batchType === PaymentBatch::TYPE_GA ? 'ga' : 'supplier'),
            $rows,
        );

        return ['page' => $page, 'rows' => $rows, 'totals' => $totals];
    }

    // ---------------------------------------------------------------------
    // 5. DRP Paid — Execution & Overpayment Monitor
    // ---------------------------------------------------------------------

    /**
     * @return list<array<string, mixed>>
     */
    public function paidColumnDefinitions(): array
    {
        $typeOptions = [
            ['value' => PaymentBatch::TYPE_SUPPLIER, 'label' => __('finance.closure.batch_type_supplier')],
            ['value' => PaymentBatch::TYPE_GA, 'label' => __('finance.closure.batch_type_ga')],
        ];
        $statusOptions = array_map(
            static fn (string $st): array => ['value' => $st, 'label' => StatusHelper::localFinanceLabel($st)],
            [PaymentBatch::STATUS_DRAFT, PaymentBatch::STATUS_FINALIZED, PaymentBatch::STATUS_PARTIALLY_PAID, PaymentBatch::STATUS_PAID],
        );

        return [
            ['field' => 'batch_number', 'headerName' => __('finance.drp_surface.batch_number'), 'type' => 'link', 'filter' => 'text', 'sortable' => true, 'pinned' => 'left', 'lockPinned' => true, 'lockVisible' => true, 'width' => 195, 'minWidth' => 160],
            ['field' => 'batch_type', 'headerName' => __('common.labels_review.type_date'), 'type' => 'status', 'filter' => 'select', 'filterOptions' => $typeOptions, 'sortable' => true, 'width' => 180, 'minWidth' => 150],
            ['field' => 'created_at', 'headerName' => __('finance.drp_surface.created_column'), 'type' => 'date', 'filter' => 'date', 'sortable' => true, 'width' => 140, 'minWidth' => 120],
            ['field' => 'groups_count', 'headerName' => __('finance.drp.group_items'), 'type' => 'number', 'filter' => 'number', 'sortable' => true, 'align' => 'right', 'width' => 130, 'minWidth' => 110],
            ['field' => 'total_net_amount', 'headerName' => __('common.final_copy.net_payment_rp'), 'type' => 'money', 'filter' => 'number', 'sortable' => true, 'align' => 'right', 'width' => 200, 'minWidth' => 160],
            ['field' => 'status', 'headerName' => __('local_invoice.labels.status'), 'type' => 'status', 'filter' => 'select', 'filterOptions' => $statusOptions, 'sortable' => true, 'width' => 150, 'minWidth' => 130],
            ['field' => 'payment_info', 'headerName' => __('local_invoice.labels.payment_info'), 'type' => 'text', 'filter' => false, 'sortable' => false, 'width' => 260, 'minWidth' => 200],
            ['field' => 'actions', 'headerName' => __('common.table.action'), 'type' => 'actions', 'sortable' => false, 'filter' => false, 'pinned' => 'right', 'lockPinned' => true, 'lockVisible' => true, 'width' => 210, 'minWidth' => 170, 'align' => 'right'],
        ];
    }

    public function paidGridResponse(Request $request, bool $readOnly = false): GridResponse
    {
        $filters = $this->extractPaidFilters($request);
        $resolved = $this->executePaid($request, $filters, null, $readOnly);

        return new GridResponse(page: $resolved['page'], rows: $resolved['rows'], totals: $resolved['totals']);
    }

    /**
     * @return array<string, mixed>
     */
    public function paidSsr(Request $request, bool $readOnly = false): array
    {
        $filters = $this->extractPaidFilters($request);
        $pageSize = $this->resolvedPageSize($request);
        $tableKey = $readOnly ? 'purchasing.drp.paid' : 'finance.drp.paid';
        $resolved = $this->executePaid($request, $filters, $pageSize, $readOnly);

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
            'batches' => $paginator,
            'paidFilters' => $filters,
            'paidGridColumns' => $this->paidColumnDefinitions(),
            'paidGridInitialRows' => $resolved['rows'],
            'paidGridInitialPagination' => $page->pagination(),
            'paidGridInitialTotals' => $resolved['totals'],
            'paidGridPageSize' => $pageSize,
            'paidTableViewPayload' => TableViewRegistry::ssrPayload($request->user(), $tableKey, $request),
        ];
    }

    /**
     * @return array{tab: string, type: ?string, q: string, date_from: ?string, date_to: ?string, overpayment_status: ?string}
     */
    public function extractPaidFilters(Request $request): array
    {
        $rawTab = strtolower(GridRequest::queryString($request, 'tab', 'unpaid'));
        $tab = in_array($rawTab, ['unpaid', 'paid', 'all'], true) ? $rawTab : 'unpaid';
        $rawType = strtoupper(GridRequest::queryString($request, 'type'));
        $type = in_array($rawType, [PaymentBatch::TYPE_SUPPLIER, PaymentBatch::TYPE_GA], true) ? $rawType : null;
        $rawOp = strtolower(GridRequest::queryString($request, 'overpayment_status'));
        $overpaymentStatus = in_array($rawOp, ['all', 'has_overpayment', 'open', 'settled'], true) ? $rawOp : null;

        return [
            'tab' => $tab,
            'type' => $type,
            'q' => GridRequest::queryString($request, 'q'),
            'date_from' => self::safeCalendarDate($request->query('date_from')),
            'date_to' => self::safeCalendarDate($request->query('date_to')),
            'overpayment_status' => $overpaymentStatus,
        ];
    }

    /**
     * Query rules shared by the DRP Paid page and its grid-data feed: array values
     * (`?tab[]=`) must answer 422 instead of reaching the string-only extractor. Enum values are
     * matched case-insensitively, like extractPaidFilters(), so older links (`?type=supplier`) keep working.
     *
     * @return array<string, list<mixed>>
     */
    public static function paidQueryRules(): array
    {
        $oneOf = static fn (array $values): string => 'regex:/^('.implode('|', array_map(static fn (string $v): string => preg_quote($v, '/'), $values)).')$/i';

        return [
            'tab' => ['nullable', 'string', $oneOf(['unpaid', 'paid', 'all'])],
            'type' => ['nullable', 'string', $oneOf([PaymentBatch::TYPE_SUPPLIER, PaymentBatch::TYPE_GA])],
            'q' => ['nullable', 'string', 'max:100'],
            'overpayment_status' => ['nullable', 'string', $oneOf(['all', 'has_overpayment', 'open', 'settled'])],
            'date_from' => ['nullable', 'date_format:Y-m-d'],
            'date_to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:date_from'],
        ];
    }

    /**
     * Tab counts and amounts for DRP Paid (cancelled and zero-amount batches excluded).
     *
     * @return array{total_batches: int, unpaid_count: int, unpaid_amount: float, paid_count: int, paid_amount: float}
     */
    public function paidMetrics(): array
    {
        $unpaidBatchesQuery = PaymentBatch::whereIn('status', [
            PaymentBatch::STATUS_DRAFT,
            PaymentBatch::STATUS_FINALIZED,
            PaymentBatch::STATUS_PARTIALLY_PAID,
        ])->where('total_net_amount', '>', 0);
        $paidBatchesQuery = PaymentBatch::where('status', PaymentBatch::STATUS_PAID);

        $unpaidCount = (int) (clone $unpaidBatchesQuery)->count();
        $paidCount = (int) (clone $paidBatchesQuery)->count();

        return [
            'total_batches' => $unpaidCount + $paidCount,
            'unpaid_count' => $unpaidCount,
            'unpaid_amount' => (float) (clone $unpaidBatchesQuery)->sum('total_net_amount'),
            'paid_count' => $paidCount,
            'paid_amount' => (float) (clone $paidBatchesQuery)->sum('total_net_amount'),
        ];
    }

    /**
     * Deep-link state for the DRP Paid command bar: `?type=` becomes the `batch_type` QBE criterion;
     * criteria without a column (creation date range, overpayment state) stay removable scope chips.
     *
     * @param  array{tab: string, type: ?string, q: string, date_from: ?string, date_to: ?string, overpayment_status: ?string}  $filters
     * @return array{initialFilters: array<string, array<string, string>>, scopeChips: list<array<string, string>>}
     */
    public function paidCommandBarState(array $filters): array
    {
        $initialFilters = [];
        if ($filters['type'] !== null) {
            $initialFilters['batch_type'] = ['op' => GridFilterCriterion::OP_EQ, 'val' => $filters['type']];
        }

        $scopeChips = [];
        foreach (['date_from' => 'created_from', 'date_to' => 'created_to'] as $param => $labelKey) {
            if ($filters[$param] !== null) {
                $scopeChips[] = [
                    'name' => $param,
                    'value' => $filters[$param],
                    'label' => __('finance.drp_surface.'.$labelKey),
                    'valueLabel' => (string) $this->formatter->date(BusinessTime::parseDate($filters[$param]), 'human'),
                ];
            }
        }

        $overpayment = $filters['overpayment_status'];
        if ($overpayment !== null && $overpayment !== 'all') {
            $scopeChips[] = [
                'name' => 'overpayment_status',
                'value' => $overpayment,
                'label' => __('finance.drp_surface.overpayment_status'),
                'valueLabel' => match ($overpayment) {
                    'has_overpayment' => __('local_invoice.labels.overpayment'),
                    'open' => __('local_invoice.filters.refund_open'),
                    default => __('finance.refund.completed_status'),
                },
            ];
        }

        return ['initialFilters' => $initialFilters, 'scopeChips' => $scopeChips];
    }

    /**
     * @param  array{tab: string, type: ?string, q: string, date_from: ?string, date_to: ?string, overpayment_status: ?string}  $filters
     * @return array{page: GridPageResult, rows: list<array<string, mixed>>, totals: array<string, array<string, mixed>>}
     */
    private function executePaid(Request $request, array $filters, ?int $defaultPerPage = null, bool $readOnly = false): array
    {
        $gridRequest = GridRequest::fromHttpRequest($request, $defaultPerPage);
        $unpaidStatuses = [
            PaymentBatch::STATUS_DRAFT,
            PaymentBatch::STATUS_FINALIZED,
            PaymentBatch::STATUS_PARTIALLY_PAID,
        ];

        $query = PaymentBatch::with([
            'creator',
            'finalizer',
            'groups.items.localInvoiceVoucher',
            'groups.items.localInvoicePayment.overpayment',
            'groups.items.payable',
        ])
            ->withCount('groups')
            ->where('payment_batches.status', '!=', PaymentBatch::STATUS_CANCELLED);

        if ($filters['tab'] === 'paid') {
            $query->where('payment_batches.status', PaymentBatch::STATUS_PAID);
        } elseif ($filters['tab'] === 'unpaid') {
            $query->whereIn('payment_batches.status', $unpaidStatuses)
                ->where('payment_batches.total_net_amount', '>', 0);
        } else {
            $query->where(static function (Builder $sub) use ($unpaidStatuses): void {
                $sub->where('payment_batches.status', PaymentBatch::STATUS_PAID)
                    ->orWhere(static function (Builder $active) use ($unpaidStatuses): void {
                        $active->whereIn('payment_batches.status', $unpaidStatuses)
                            ->where('payment_batches.total_net_amount', '>', 0);
                    });
            });
        }

        $topQ = $filters['q'];
        if ($topQ !== '') {
            $query->where(static function (Builder $sub) use ($topQ): void {
                GridQueryApplier::applyLike($sub, 'payment_batches.batch_number', $topQ, GridFilterCriterion::OP_CONTAINS, false, 'or');
                $sub->orWhereHas('groups', static function (Builder $g) use ($topQ): void {
                    $g->where(static function (Builder $gSub) use ($topQ): void {
                        GridQueryApplier::applyLike($gSub, 'payment_groups.payee_name', $topQ, GridFilterCriterion::OP_CONTAINS, false, 'or');
                        GridQueryApplier::applyLike($gSub, 'payment_groups.transfer_reference', $topQ, GridFilterCriterion::OP_CONTAINS, false, 'or');
                    });
                });
            });
        }

        if ($filters['type'] !== null) {
            $query->where('payment_batches.batch_type', $filters['type']);
        }

        $os = $filters['overpayment_status'];
        if ($os !== null && $os !== 'all') {
            if ($os === 'has_overpayment') {
                $query->whereHas('groups.items.localInvoicePayment.overpayment');
            } elseif ($os === 'open') {
                $query->whereHas('groups.items.localInvoicePayment.overpayment', static fn (Builder $op) => $op->where('status', SupplierOverpaymentRefund::STATUS_OPEN));
            } elseif ($os === 'settled') {
                $query->whereHas('groups.items.localInvoicePayment.overpayment', static fn (Builder $op) => $op->where('status', SupplierOverpaymentRefund::STATUS_SETTLED))
                    ->whereDoesntHave('groups.items.localInvoicePayment.overpayment', static fn (Builder $op) => $op->where('status', SupplierOverpaymentRefund::STATUS_OPEN));
            }
        }

        if ($filters['date_from'] !== null) {
            $query->where('payment_batches.created_at', '>=', BusinessTime::toStorage(BusinessTime::parseDate($filters['date_from'])));
        }
        if ($filters['date_to'] !== null) {
            $query->where('payment_batches.created_at', '<', BusinessTime::toStorage(BusinessTime::parseDate($filters['date_to'])->addDay()));
        }

        $columns = new GridColumnMap([
            GridColumn::text('batch_number', dbColumn: 'payment_batches.batch_number', sortable: true, filterable: true, searchable: true),
            GridColumn::text(
                key: 'payee_search',
                searchable: true,
                searchUsing: static function (Builder $q, string $term): void {
                    $q->whereHas('groups', static function (Builder $g) use ($term): void {
                        $g->where(static function (Builder $gSub) use ($term): void {
                            GridQueryApplier::applyLike($gSub, 'payment_groups.payee_name', $term, GridFilterCriterion::OP_CONTAINS, false, 'or');
                            GridQueryApplier::applyLike($gSub, 'payment_groups.transfer_reference', $term, GridFilterCriterion::OP_CONTAINS, false, 'or');
                        });
                    });
                },
            ),
            GridColumn::enum(
                key: 'batch_type',
                dbColumn: 'payment_batches.batch_type',
                allowedValues: [PaymentBatch::TYPE_SUPPLIER, PaymentBatch::TYPE_GA],
                sortable: true,
                filterable: true,
            ),
            GridColumn::number(
                key: 'groups_count',
                sortable: true,
                sortUsing: static fn (Builder $q, string $dir) => $q->orderByRaw(self::GROUPS_COUNT_SQL.' '.($dir === 'desc' ? 'DESC' : 'ASC')),
                filterable: true,
                filterUsing: static fn (Builder $q, GridFilterCriterion $c) => GridEloquentFilters::applySubqueryNumeric($q, self::GROUPS_COUNT_SQL, [], $c),
            ),
            GridColumn::number('total_net_amount', dbColumn: 'payment_batches.total_net_amount', sortable: true, filterable: true),
            GridColumn::enum(
                key: 'status',
                dbColumn: 'payment_batches.status',
                allowedValues: [
                    PaymentBatch::STATUS_DRAFT,
                    PaymentBatch::STATUS_FINALIZED,
                    PaymentBatch::STATUS_PARTIALLY_PAID,
                    PaymentBatch::STATUS_PAID,
                ],
                sortable: true,
                filterable: true,
            ),
            GridColumn::datetime('created_at', dbColumn: 'payment_batches.created_at', sortable: true, filterable: true),
            GridColumn::datetime('finalized_at', dbColumn: 'payment_batches.finalized_at', sortable: true),
            GridColumn::datetime('paid_at', dbColumn: 'payment_batches.paid_at', sortable: true),
        ]);

        $page = GridQueryApplier::apply(
            query: $query,
            request: $gridRequest,
            columns: $columns,
            defaultOrder: static fn (Builder $q) => $q->orderByDesc('payment_batches.id'),
            tieBreaker: static fn (Builder $q) => $q->orderByDesc('payment_batches.id'),
        );

        $filtered = GridQueryApplier::applySearchAndFilters($query, $gridRequest, $columns)['query'];
        $sumNet = Money::zero(2);
        $hasRows = false;
        $filtered->setEagerLoads([])
            ->select(['payment_batches.id', 'payment_batches.total_net_amount'])
            ->reorder()
            ->chunkById(500, static function ($chunk) use (&$sumNet, &$hasRows): void {
                foreach ($chunk as $batch) {
                    $hasRows = true;
                    $sumNet = Money::add($sumNet, Money::normalize($batch->total_net_amount ?? '0', 2), 2);
                }
            }, 'payment_batches.id', 'id');

        $totals = $hasRows
            ? [
                'batch_number' => GridCells::text(__('table.totals.label'), __('table.totals.label')),
                'total_net_amount' => GridCells::money($sumNet, $this->formatIdr($sumNet), 'IDR', 2),
            ]
            : [];

        $rows = [];
        foreach ($page->rows as $batch) {
            $rows[] = $this->mapPaidRow($batch, $request, $readOnly);
        }

        PurchasingNavigation::rememberRowWindow(($readOnly ? 'purchasing' : 'finance').'.drp.paid.index', $rows);

        return ['page' => $page, 'rows' => $rows, 'totals' => $totals];
    }

    /**
     * @return array<string, mixed>
     */
    private function mapPaidRow(PaymentBatch $batch, Request $request, bool $readOnly = false): array
    {
        $showUrl = PortalPath::routePath($readOnly ? 'purchasing.drp.show' : 'finance.drp.show', $batch, $request);
        $netExact = Money::normalize($batch->total_net_amount ?? '0', 2);
        $statusVal = (string) $batch->status;
        $typeVal = (string) $batch->batch_type;
        $selectable = $readOnly
            ? false
            : (in_array($typeVal, PaymentTransferGuard::ELIGIBLE_BATCH_TYPES, true)
                && in_array($statusVal, PaymentTransferGuard::ELIGIBLE_STATUSES, true));

        $dateStr = $this->formatter->date($batch->created_at, 'human') ?? '—';
        $actorStr = __('ga.detail.actor', ['name' => $batch->creator?->name ?? __('ga.detail.system')]);

        $netSubParts = [];
        if ($batch->hasOverpayment()) {
            $netSubParts[] = __('finance.paid_ui.transferred', [
                'amount' => $this->formatter->money($batch->actual_transferred_amount, 0, 'indonesian'),
            ]);
        }
        if ($statusVal === PaymentBatch::STATUS_PARTIALLY_PAID) {
            $netSubParts[] = __('finance.paid_ui.remaining', [
                'amount' => $this->formatter->money($batch->remaining_amount, 0, 'indonesian'),
            ]);
        }

        $paymentInfoCell = $this->buildPaidPaymentInfoCell($batch, $request, $readOnly);

        $canShowMarkPaid = ! $readOnly && in_array($statusVal, [PaymentBatch::STATUS_FINALIZED, PaymentBatch::STATUS_PARTIALLY_PAID], true);
        $unvoucheredCount = $canShowMarkPaid ? $batch->unvoucheredSupplierItemsCount() : 0;
        $canOpenModal = $canShowMarkPaid && $unvoucheredCount === 0;

        $actions = [];
        if ($canShowMarkPaid) {
            $actions[] = GridAction::make(
                key: 'mark_paid',
                label: __('finance.payment.mark_paid'),
                url: PortalPath::routePath('finance.drp.paid.mark-paid', $batch, $request),
                method: 'POST',
                primary: true,
                tone: $unvoucheredCount > 0 ? 'default' : 'success',
                icon: 'badge-check',
                disabled: $unvoucheredCount > 0,
                tooltip: $unvoucheredCount > 0 ? __('finance.paid_ui.missing_vouchers', ['count' => $unvoucheredCount]) : null,
            );
        }
        $actions[] = GridAction::make(
            key: 'detail',
            label: __('common.actions.details'),
            url: $showUrl,
            primary: ! $canShowMarkPaid,
            icon: 'eye',
        );

        return GridResponse::row(
            id: (string) $batch->getRouteKey(),
            cells: [
                'batch_number' => GridCells::link((string) $batch->batch_number, $showUrl, (string) $batch->batch_number),
                'batch_type' => GridCells::status(
                    raw: $typeVal,
                    label: __('finance.closure.batch_type_'.strtolower($typeVal)),
                    tone: $typeVal === PaymentBatch::TYPE_SUPPLIER ? 'info' : 'neutral',
                    subtitle: "{$dateStr} · {$actorStr}",
                ),
                'created_at' => GridCells::date(
                    $batch->created_at !== null ? BusinessTime::toBusiness($batch->created_at)->toDateString() : null,
                    $dateStr,
                ),
                'groups_count' => GridCells::number(
                    raw: (int) $batch->groups_count,
                    formatted: ((int) $batch->groups_count).' '.__('finance.paid_ui.accounts'),
                    maxDecimals: 0,
                ),
                'total_net_amount' => GridCells::money(
                    raw: $netExact,
                    formatted: $this->formatIdr($netExact),
                    currency: 'IDR',
                    scale: 2,
                    subtitle: $netSubParts !== [] ? implode(' · ', $netSubParts) : null,
                    subtitleTone: $netSubParts !== [] ? 'warning' : null,
                ),
                'status' => GridCells::status(
                    raw: $statusVal,
                    label: StatusHelper::localFinanceLabel($statusVal),
                    tone: StatusHelper::paymentBatchTone($statusVal),
                ),
                'payment_info' => $paymentInfoCell,
            ],
            smartPanelUrl: PortalPath::routePath('context-panel.show', [
                'entityType' => 'payment-batch',
                'hash' => $batch->getRouteKey(),
            ], $request),
            selectable: $selectable,
            actions: $actions,
            extraMeta: [
                'amount_raw' => $netExact,
                'currency' => 'IDR',
                'batch_number' => (string) $batch->batch_number,
                'mark_paid_modal_url' => $canOpenModal
                    ? PortalPath::routePath('finance.drp.paid.mark-paid-modal', $batch, $request)
                    : null,
            ],
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function buildPaidPaymentInfoCell(PaymentBatch $batch, Request $request, bool $readOnly = false): array
    {
        $statusVal = (string) $batch->status;
        $overpaymentUrl = $readOnly ? null : PortalPath::routePath('finance.overpayments.index', ['q' => $batch->batch_number], $request);

        if ($statusVal === PaymentBatch::STATUS_PAID) {
            $sampleGroup = $batch->groups->firstWhere('status', PaymentGroup::STATUS_PAID);
            $paidDateText = __('finance.paid_ui.paid_date', ['date' => $this->formatter->date($batch->paid_at, 'human') ?? '-']);
            $refText = $sampleGroup?->transfer_reference
                ? __('finance.drp_ui.transfer_reference_short', ['reference' => $sampleGroup->transfer_reference])
                : null;

            if ($batch->hasOverpayment()) {
                $opAmount = $this->formatter->money($batch->total_overpayment_amount, 0, 'indonesian');
                $opLabel = $batch->hasOpenOverpayment()
                    ? __('finance.paid_ui.overpayment', ['amount' => $opAmount])
                    : __('finance.paid_ui.overpayment_settled', ['amount' => $opAmount]);

                if ($readOnly) {
                    return GridCells::status(
                        raw: $batch->hasOpenOverpayment() ? 'overpayment_open' : 'overpayment_settled',
                        label: $opLabel,
                        tone: $batch->hasOpenOverpayment() ? 'warning' : 'success',
                        icon: $batch->hasOpenOverpayment() ? 'triangle-alert' : 'circle-check',
                        subtitle: $refText ? "{$paidDateText} · {$refText}" : $paidDateText,
                        subtitleTone: 'success',
                    );
                }

                return GridCells::link(
                    raw: $opLabel,
                    href: $overpaymentUrl,
                    formatted: $opLabel,
                    tooltip: $batch->hasOpenOverpayment() ? __('finance.drp_surface.open_refund') : __('finance.drp_surface.refund_history'),
                    subtitle: $refText ? "{$paidDateText} · {$refText}" : $paidDateText,
                    subtitleTone: 'success',
                );
            }

            return GridCells::status(
                raw: 'paid',
                label: $paidDateText,
                tone: 'success',
                icon: 'circle-check',
                subtitle: $refText,
            );
        }

        if ($statusVal === PaymentBatch::STATUS_PARTIALLY_PAID) {
            $paidStr = __('finance.paid_ui.paid_amount', ['amount' => $this->formatter->money($batch->actual_paid_amount, 0, 'indonesian')]);
            $remStr = __('finance.paid_ui.remaining', ['amount' => $this->formatter->money($batch->remaining_amount, 0, 'indonesian')]);
            $summary = __('finance.paid_ui.partial').' · '.$paidStr.' · '.$remStr;

            if ($batch->hasOverpayment()) {
                $opAmount = $this->formatter->money($batch->total_overpayment_amount, 0, 'indonesian');
                $opLabel = $batch->hasOpenOverpayment()
                    ? __('finance.paid_ui.overpayment', ['amount' => $opAmount])
                    : __('finance.paid_ui.overpayment_settled', ['amount' => $opAmount]);

                if ($readOnly) {
                    return GridCells::status(
                        raw: $batch->hasOpenOverpayment() ? 'overpayment_open' : 'overpayment_settled',
                        label: $opLabel,
                        tone: $batch->hasOpenOverpayment() ? 'warning' : 'success',
                        subtitle: $summary,
                        subtitleTone: 'warning',
                    );
                }

                return GridCells::link(
                    raw: $opLabel,
                    href: $overpaymentUrl,
                    formatted: $opLabel,
                    subtitle: $summary,
                    subtitleTone: 'warning',
                );
            }

            $badges = $batch->hasUnvoucheredSupplierItems()
                ? [['label' => __('finance.voucher.pending'), 'tone' => 'warning', 'icon' => 'triangle-alert']]
                : [];

            return GridCells::status(
                raw: 'partial',
                label: __('finance.paid_ui.partial'),
                tone: 'info',
                icon: 'clock',
                badges: $badges,
                subtitle: "{$paidStr} · {$remStr}",
            );
        }

        if ($statusVal === PaymentBatch::STATUS_FINALIZED) {
            if ($batch->hasUnvoucheredSupplierItems()) {
                return GridCells::status(
                    raw: 'voucher_incomplete',
                    label: __('finance.voucher.incomplete'),
                    tone: 'warning',
                    icon: 'triangle-alert',
                    subtitle: __('finance.paid_ui.generate_detail'),
                );
            }

            return GridCells::text('ready', __('finance.paid_ui.ready'));
        }

        if ($statusVal === PaymentBatch::STATUS_DRAFT) {
            return GridCells::status(
                raw: 'draft',
                label: __('finance.paid_ui.finalize_required'),
                tone: 'warning',
                icon: 'clock',
            );
        }

        return GridCells::text(null, '—');
    }

    // ---------------------------------------------------------------------
    // Shared Helpers
    // ---------------------------------------------------------------------

    /**
     * @return list<array{value: string, label: string}>
     */
    private function batchStatusOptions(): array
    {
        return array_map(
            static fn (string $st): array => ['value' => $st, 'label' => StatusHelper::localFinanceLabel($st)],
            [
                PaymentBatch::STATUS_DRAFT,
                PaymentBatch::STATUS_FINALIZED,
                PaymentBatch::STATUS_PARTIALLY_PAID,
                PaymentBatch::STATUS_PAID,
                PaymentBatch::STATUS_CANCELLED,
            ],
        );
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

    private function formatIdr(string $exact): string
    {
        return 'Rp '.$this->formatter->money($exact, 0, 'indonesian');
    }

    private function cloneRequestWithPageParam(Request $request, string $legacyPageParam): Request
    {
        if ($request->query->has('page') || ! $request->query->has($legacyPageParam)) {
            return $request;
        }
        $cloned = $request->duplicate();
        $cloned->query->set('page', $request->query($legacyPageParam));

        return $cloned;
    }

    private static function safeCalendarDate(mixed $value): ?string
    {
        if (! is_string($value)) {
            return null;
        }
        $trimmed = trim($value);
        if (preg_match('/\A\d{4}-\d{2}-\d{2}\z/', $trimmed) !== 1) {
            return null;
        }
        try {
            BusinessTime::parseDate($trimmed);

            return $trimmed;
        } catch (Throwable) {
            return null;
        }
    }

    private static function applySubqueryText(Builder $query, string $subSql, GridFilterCriterion $criterion): void
    {
        $op = $criterion->op;
        if ($op === GridFilterCriterion::OP_EMPTY) {
            $query->whereRaw("({$subSql}) = ''");

            return;
        }
        if ($op === GridFilterCriterion::OP_NOT_EMPTY) {
            $query->whereRaw("({$subSql}) != ''");

            return;
        }
        $val = $criterion->val;
        if ($val === null || $val === '') {
            return;
        }
        if ($op === GridFilterCriterion::OP_EQ) {
            $query->whereRaw("({$subSql}) = ?", [$val]);

            return;
        }
        if ($op === GridFilterCriterion::OP_NEQ) {
            $query->whereRaw("({$subSql}) != ?", [$val]);

            return;
        }

        $escaped = GridQueryApplier::escapeLike($val, '!');
        $pattern = match ($op) {
            GridFilterCriterion::OP_CONTAINS, GridFilterCriterion::OP_NOT_CONTAINS => '%'.$escaped.'%',
            GridFilterCriterion::OP_STARTS => $escaped.'%',
            GridFilterCriterion::OP_ENDS => '%'.$escaped,
            default => null,
        };
        if ($pattern === null) {
            return;
        }

        $sqlOp = $op === GridFilterCriterion::OP_NOT_CONTAINS ? 'NOT LIKE' : 'LIKE';
        $query->whereRaw("({$subSql}) {$sqlOp} ? ESCAPE '!'", [$pattern]);
    }
}
