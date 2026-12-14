<?php

namespace App\Support\Grid;

use App\Enums\GaClaimStatus;
use App\Models\Department;
use App\Models\GaClaim;
use App\Models\PaymentVoucher;
use App\Services\RegionalDisplayFormatter;
use App\Services\UserPreferenceService;
use App\Support\BusinessTime;
use App\Support\HashidCodec;
use App\Support\Money;
use App\Support\PortalPath;
use App\Support\PurchasingNavigation;
use App\Support\StatusHelper;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Throwable;

/**
 * Shared server-side AG Grid builder for Payment Vouchers & Employee Claims tabs
 * across Finance (`finance.payment-vouchers`), Purchasing (`purchasing.payment-vouchers`),
 * and GA (`ga.payment-vouchers`).
 *
 * Security & correctness invariants:
 * - Zero raw HTML in cells (100% typed GridCells / GridAction payloads).
 * - Parameterized LIKE queries with explicit `ESCAPE '!'`.
 * - Strict Hashid decoding on `department` / `payee_department` (raw digits or invalid hash -> 404).
 * - Authoritative server-side BCMath pinned bottom totals across the entire filtered dataset.
 */
final class PaymentVoucherGridBuilder
{
    private const CLAIM_EMPLOYEE_NAME_SQL = "COALESCE((SELECT e.name FROM employees AS e WHERE e.id = ga_claims.employee_id LIMIT 1), '')";

    private const CLAIM_VOUCHER_NUMBER_SQL = "COALESCE((SELECT pv.voucher_number FROM payment_vouchers AS pv WHERE pv.ga_claim_id = ga_claims.id ORDER BY pv.id DESC LIMIT 1), '')";

    private const VOUCHER_CLAIM_TYPE_SQL = "COALESCE((SELECT gc.claim_type FROM ga_claims AS gc WHERE gc.id = payment_vouchers.ga_claim_id LIMIT 1), '')";

    public function __construct(
        private readonly RegionalDisplayFormatter $formatter,
        private readonly UserPreferenceService $preferences,
    ) {}

    public static function tableKey(string $routePrefix, string $tab): string
    {
        $base = match ($routePrefix) {
            'purchasing.payment-vouchers' => 'purchasing.payment_vouchers',
            'ga.payment-vouchers' => 'ga.payment_vouchers',
            default => 'finance.payment_vouchers',
        };

        return $tab === 'claims' ? $base.'.claims' : $base;
    }

    public function gridResponse(Request $request, string $routePrefix): GridResponse
    {
        $tab = $request->query('tab') === 'claims' ? 'claims' : 'vouchers';

        return $tab === 'claims'
            ? $this->claimsGridResponse($request, $routePrefix)
            : $this->vouchersGridResponse($request, $routePrefix);
    }

    // ---------------------------------------------------------------------
    // Tab 1: Payment Vouchers
    // ---------------------------------------------------------------------

    /**
     * @return list<array<string, mixed>>
     */
    public function voucherColumnDefinitions(): array
    {
        $deptOptions = array_map(
            static fn (string $dept): array => ['value' => $dept, 'label' => PaymentVoucher::departmentLabel($dept)],
            PaymentVoucher::DEPARTMENTS,
        );
        $claimTypeOptions = array_map(
            static fn (string $type): array => ['value' => $type, 'label' => GaClaim::claimTypeLabel($type)],
            GaClaim::CLAIM_TYPES,
        );
        $methodOptions = [
            ['value' => PaymentVoucher::METHOD_BANK, 'label' => __('payment_voucher.methods.bank')],
            ['value' => PaymentVoucher::METHOD_KAS, 'label' => __('payment_voucher.methods.kas')],
        ];
        $statusOptions = array_map(
            static fn (string $status): array => ['value' => $status, 'label' => StatusHelper::localFinanceLabel($status)],
            PaymentVoucher::STATUSES,
        );

        return [
            ['field' => 'voucher_number', 'headerName' => __('payment_voucher.labels.voucher_number'), 'type' => 'link', 'filter' => 'text', 'sortable' => true, 'pinned' => 'left', 'lockPinned' => true, 'lockVisible' => true, 'width' => 205, 'minWidth' => 165],
            ['field' => 'payee_name', 'headerName' => __('payment_voucher.labels.payee'), 'type' => 'text', 'filter' => 'text', 'sortable' => true, 'width' => 260, 'minWidth' => 200],
            ['field' => 'source_department', 'headerName' => __('payment_voucher.labels.department'), 'type' => 'text', 'filter' => 'select', 'filterOptions' => $deptOptions, 'sortable' => true, 'width' => 145, 'minWidth' => 120],
            ['field' => 'claim_type', 'headerName' => __('ga.labels.claim_type'), 'type' => 'status', 'filter' => 'select', 'filterOptions' => $claimTypeOptions, 'sortable' => true, 'width' => 175, 'minWidth' => 145],
            ['field' => 'voucher_date', 'headerName' => __('payment_voucher.labels.voucher_date'), 'type' => 'date', 'filter' => 'date', 'sortable' => true, 'width' => 140, 'minWidth' => 120],
            ['field' => 'payment_method', 'headerName' => __('payment_voucher.labels.payment_method'), 'type' => 'text', 'filter' => 'select', 'filterOptions' => $methodOptions, 'sortable' => true, 'width' => 135, 'minWidth' => 115],
            ['field' => 'net_amount', 'headerName' => __('payment_voucher.labels.net_amount'), 'type' => 'money', 'filter' => 'number', 'sortable' => true, 'align' => 'right', 'width' => 180, 'minWidth' => 145],
            ['field' => 'status', 'headerName' => __('payment_voucher.labels.status'), 'type' => 'status', 'filter' => 'select', 'filterOptions' => $statusOptions, 'sortable' => true, 'width' => 155, 'minWidth' => 130],
            ['field' => 'actions', 'headerName' => __('common.table.action'), 'type' => 'actions', 'sortable' => false, 'filter' => false, 'pinned' => 'right', 'lockPinned' => true, 'lockVisible' => true, 'width' => 145, 'minWidth' => 120, 'align' => 'right'],
        ];
    }

    public function vouchersGridResponse(Request $request, string $routePrefix): GridResponse
    {
        $selectedPayeeDepartment = $this->resolveDepartmentFilter($request, 'payee_department');
        $filters = $this->extractVoucherFilters($request);
        $resolved = $this->executeVouchers($request, $routePrefix, $filters, $selectedPayeeDepartment);

        return new GridResponse(page: $resolved['page'], rows: $resolved['rows'], totals: $resolved['totals']);
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    public function vouchersSsr(
        Request $request,
        string $routePrefix,
        array $filters,
        ?Department $selectedPayeeDepartment,
    ): array {
        $pageSize = $this->resolvedPageSize($request);
        $tableKey = self::tableKey($routePrefix, 'vouchers');
        $resolved = $this->executeVouchers($request, $routePrefix, $filters, $selectedPayeeDepartment, $pageSize);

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
            'vouchers' => $paginator,
            'gridTableKey' => $tableKey,
            'gridColumns' => $this->voucherColumnDefinitions(),
            'gridInitialRows' => $resolved['rows'],
            'gridInitialPagination' => $page->pagination(),
            'gridInitialTotals' => $resolved['totals'],
            'gridPageSize' => $pageSize,
            'tableViewPayload' => TableViewRegistry::ssrPayload($request->user(), $tableKey, $request),
        ];
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return array{page: GridPageResult, rows: list<array<string, mixed>>, totals: array<string, array<string, mixed>>}
     */
    private function executeVouchers(
        Request $request,
        string $routePrefix,
        array $filters,
        ?Department $selectedPayeeDepartment,
        ?int $defaultPerPage = null,
    ): array {
        $gridRequest = GridRequest::fromHttpRequest($request, $defaultPerPage);
        $query = PaymentVoucher::query()
            ->with(['creator', 'documents', 'gaClaim', 'payeeDepartment:id,name']);

        $topQ = trim((string) ($filters['q'] ?? ''));
        if ($topQ !== '') {
            $query->where(static function (Builder $sub) use ($topQ): void {
                GridQueryApplier::applyLike($sub, 'payment_vouchers.voucher_number', $topQ, GridFilterCriterion::OP_CONTAINS, false, 'or');
                GridQueryApplier::applyLike($sub, 'payment_vouchers.payee_name_snapshot', $topQ, GridFilterCriterion::OP_CONTAINS, false, 'or');
                GridQueryApplier::applyLike($sub, 'payment_vouchers.reference_number', $topQ, GridFilterCriterion::OP_CONTAINS, false, 'or');
                GridQueryApplier::applyLike($sub, 'payment_vouchers.description', $topQ, GridFilterCriterion::OP_CONTAINS, false, 'or');
            });
        }
        if (filled($filters['department'] ?? null)) {
            $query->where('payment_vouchers.source_department', (string) $filters['department']);
        }
        if (filled($filters['status'] ?? null)) {
            $query->where('payment_vouchers.status', (string) $filters['status']);
        }
        if (filled($filters['payee_type'] ?? null)) {
            $query->where('payment_vouchers.payee_type', (string) $filters['payee_type']);
        }
        if (filled($filters['claim_type'] ?? null)) {
            $claimType = (string) $filters['claim_type'];
            $query->whereHas('gaClaim', static fn (Builder $claim): Builder => $claim->where('claim_type', $claimType));
        }
        if ($selectedPayeeDepartment !== null) {
            $query->where('payment_vouchers.payee_department_id', $selectedPayeeDepartment->id);
        }
        if (filled($filters['date_from'] ?? null)) {
            $query->where('payment_vouchers.voucher_date', '>=', (string) $filters['date_from']);
        }
        if (filled($filters['date_to'] ?? null)) {
            $query->where('payment_vouchers.voucher_date', '<=', (string) $filters['date_to']);
        }

        $columns = new GridColumnMap([
            GridColumn::text('voucher_number', dbColumn: 'payment_vouchers.voucher_number', sortable: true, filterable: true, searchable: true),
            GridColumn::text('payee_name', dbColumn: 'payment_vouchers.payee_name_snapshot', sortable: true, filterable: true, searchable: true),
            GridColumn::text('reference_search', dbColumn: 'payment_vouchers.reference_number', searchable: true),
            GridColumn::text('description_search', dbColumn: 'payment_vouchers.description', searchable: true),
            GridColumn::enum('source_department', dbColumn: 'payment_vouchers.source_department', allowedValues: PaymentVoucher::DEPARTMENTS, sortable: true, filterable: true),
            GridColumn::enum(
                key: 'claim_type',
                allowedValues: GaClaim::CLAIM_TYPES,
                sortable: true,
                sortUsing: static fn (Builder $q, string $dir) => $q->orderByRaw('('.self::VOUCHER_CLAIM_TYPE_SQL.') '.($dir === 'desc' ? 'DESC' : 'ASC')),
                filterable: true,
                filterUsing: static fn (Builder $q, GridFilterCriterion $c) => self::applyVoucherClaimTypeFilter($q, $c),
            ),
            GridColumn::date('voucher_date', dbColumn: 'payment_vouchers.voucher_date', sortable: true, filterable: true),
            GridColumn::enum('payment_method', dbColumn: 'payment_vouchers.payment_method', allowedValues: PaymentVoucher::METHODS, sortable: true, filterable: true),
            GridColumn::number('net_amount', dbColumn: 'payment_vouchers.net_amount', sortable: true, filterable: true),
            GridColumn::enum('status', dbColumn: 'payment_vouchers.status', allowedValues: PaymentVoucher::STATUSES, sortable: true, filterable: true),
        ]);

        $page = GridQueryApplier::apply(
            query: $query,
            request: $gridRequest,
            columns: $columns,
            defaultOrder: static fn (Builder $q) => $q->orderByDesc('payment_vouchers.id'),
            tieBreaker: static fn (Builder $q) => $q->orderByDesc('payment_vouchers.id'),
        );

        $filtered = GridQueryApplier::applySearchAndFilters($query, $gridRequest, $columns)['query'];
        $sumNet = Money::zero(2);
        $hasRows = false;
        $filtered->setEagerLoads([])
            ->select(['payment_vouchers.id', 'payment_vouchers.net_amount'])
            ->reorder()
            ->chunkById(500, static function ($chunk) use (&$sumNet, &$hasRows): void {
                foreach ($chunk as $voucher) {
                    $hasRows = true;
                    $sumNet = Money::add($sumNet, Money::normalize($voucher->net_amount ?? '0', 2), 2);
                }
            }, 'payment_vouchers.id', 'id');

        $totals = $hasRows
            ? [
                'voucher_number' => GridCells::text(__('table.totals.label'), __('table.totals.label')),
                'net_amount' => GridCells::money($sumNet, 'Rp '.$this->formatter->money($sumNet, 2), 'IDR', 2),
            ]
            : [];

        $rows = [];
        /** @var PaymentVoucher $voucher */
        foreach ($page->rows as $voucher) {
            $showUrl = PortalPath::routePath($routePrefix.'.show', $voucher, $request);
            $printUrl = PortalPath::routePath($routePrefix.'.print', $voucher, $request);
            $netExact = Money::normalize($voucher->net_amount ?? '0', 2);

            $payeeMeta = [PaymentVoucher::payeeTypeLabel((string) $voucher->payee_type)];
            if ($voucher->payee_department_snapshot) {
                $payeeMeta[] = (string) $voucher->payee_department_snapshot;
            }
            if ($voucher->isBankMethod() && $voucher->bank_name_snapshot) {
                $payeeMeta[] = trim($voucher->bank_name_snapshot.' '.($voucher->bank_account_snapshot ?? ''));
            }

            $rows[] = GridResponse::row(
                id: (string) $voucher->getRouteKey(),
                cells: [
                    'voucher_number' => GridCells::link(
                        raw: (string) $voucher->voucher_number,
                        href: $showUrl,
                        formatted: (string) $voucher->voucher_number,
                        subtitle: $voucher->reference_number
                            ? __('payment_voucher.table.reference_prefix').' '.$voucher->reference_number
                            : null,
                    ),
                    'payee_name' => GridCells::text(
                        raw: (string) $voucher->payee_name_snapshot,
                        formatted: (string) $voucher->payee_name_snapshot,
                        subtitle: implode(' · ', $payeeMeta),
                    ),
                    'source_department' => GridCells::text(
                        raw: (string) $voucher->source_department,
                        formatted: PaymentVoucher::departmentLabel((string) $voucher->source_department),
                    ),
                    'claim_type' => $voucher->gaClaim && filled($voucher->gaClaim->claim_type)
                        ? GridCells::status((string) $voucher->gaClaim->claim_type, $voucher->gaClaim->typeDisplay(), tone: 'primary')
                        : GridCells::text(null, '—'),
                    'voucher_date' => GridCells::date(
                        raw: $voucher->voucher_date,
                        formatted: $this->formatter->date($voucher->voucher_date, 'human') ?? '—',
                    ),
                    'payment_method' => GridCells::text(
                        raw: (string) $voucher->payment_method,
                        formatted: $voucher->isBankMethod()
                            ? __('payment_voucher.methods.bank')
                            : __('payment_voucher.methods.kas'),
                    ),
                    'net_amount' => GridCells::money(
                        raw: $netExact,
                        formatted: 'Rp '.$this->formatter->money($netExact, 2),
                        currency: 'IDR',
                        scale: 2,
                    ),
                    'status' => GridCells::status(
                        raw: (string) $voucher->status,
                        label: StatusHelper::localFinanceLabel((string) $voucher->status),
                        tone: StatusHelper::localFinanceTone((string) $voucher->status),
                    ),
                ],
                actions: [
                    GridAction::make(
                        key: 'detail',
                        label: __('common.actions.details'),
                        url: $showUrl,
                        primary: true,
                        icon: 'eye',
                    ),
                    GridAction::make(
                        key: 'print',
                        label: __('payment_voucher.actions.print_pdf'),
                        url: $printUrl,
                        target: '_blank',
                        icon: 'printer',
                    ),
                ],
            );
        }

        PurchasingNavigation::rememberRowWindow($routePrefix.'.index', $rows);

        return ['page' => $page, 'rows' => $rows, 'totals' => $totals];
    }

    // ---------------------------------------------------------------------
    // Tab 2: Employee Claims
    // ---------------------------------------------------------------------

    /**
     * @return list<array<string, mixed>>
     */
    public function claimColumnDefinitions(): array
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
            ['field' => 'claim_number', 'headerName' => __('ga.detail.number'), 'type' => 'link', 'filter' => 'text', 'sortable' => true, 'pinned' => 'left', 'lockPinned' => true, 'lockVisible' => true, 'width' => 190, 'minWidth' => 155],
            ['field' => 'employee_name', 'headerName' => __('ga.labels.employee_payee'), 'type' => 'text', 'filter' => 'text', 'sortable' => true, 'width' => 235, 'minWidth' => 185],
            ['field' => 'claim_type', 'headerName' => __('ga.labels.claim_type'), 'type' => 'status', 'filter' => 'select', 'filterOptions' => $typeOptions, 'sortable' => true, 'width' => 175, 'minWidth' => 145],
            ['field' => 'claim_date', 'headerName' => __('local_invoice.labels.date'), 'type' => 'date', 'filter' => 'date', 'sortable' => true, 'width' => 135, 'minWidth' => 115],
            ['field' => 'voucher_number', 'headerName' => __('payment_voucher.labels.voucher_number'), 'type' => 'link', 'filter' => 'text', 'sortable' => true, 'width' => 180, 'minWidth' => 145],
            ['field' => 'amount', 'headerName' => __('ga.labels.claim_amount'), 'type' => 'money', 'filter' => 'number', 'sortable' => true, 'align' => 'right', 'width' => 175, 'minWidth' => 140],
            ['field' => 'status', 'headerName' => __('local_invoice.labels.status'), 'type' => 'status', 'filter' => 'select', 'filterOptions' => $statusOptions, 'sortable' => true, 'width' => 195, 'minWidth' => 155],
            ['field' => 'actions', 'headerName' => __('common.table.action'), 'type' => 'actions', 'sortable' => false, 'filter' => false, 'pinned' => 'right', 'lockPinned' => true, 'lockVisible' => true, 'width' => 145, 'minWidth' => 120, 'align' => 'right'],
        ];
    }

    public function claimsGridResponse(Request $request, string $routePrefix): GridResponse
    {
        $selectedDepartment = $this->resolveDepartmentFilter($request, 'department');
        $filters = $this->extractClaimFilters($request);
        $resolved = $this->executeClaims($request, $routePrefix, $filters, $selectedDepartment);

        return new GridResponse(page: $resolved['page'], rows: $resolved['rows'], totals: $resolved['totals']);
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    public function claimsSsr(
        Request $request,
        string $routePrefix,
        array $filters,
        ?Department $selectedDepartment,
    ): array {
        $pageSize = $this->resolvedPageSize($request);
        $tableKey = self::tableKey($routePrefix, 'claims');
        $resolved = $this->executeClaims($request, $routePrefix, $filters, $selectedDepartment, $pageSize);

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
            'gridTableKey' => $tableKey,
            'gridColumns' => $this->claimColumnDefinitions(),
            'gridInitialRows' => $resolved['rows'],
            'gridInitialPagination' => $page->pagination(),
            'gridInitialTotals' => $resolved['totals'],
            'gridPageSize' => $pageSize,
            'tableViewPayload' => TableViewRegistry::ssrPayload($request->user(), $tableKey, $request),
        ];
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return array{page: GridPageResult, rows: list<array<string, mixed>>, totals: array<string, array<string, mixed>>}
     */
    private function executeClaims(
        Request $request,
        string $routePrefix,
        array $filters,
        ?Department $selectedDepartment,
        ?int $defaultPerPage = null,
    ): array {
        $gridRequest = GridRequest::fromHttpRequest($request, $defaultPerPage);
        $query = GaClaim::query()
            ->withDisbursedOn()
            ->with(['employee', 'department:id,name', 'paymentVoucher', 'advanceSettlement']);

        $topQ = trim((string) ($filters['q'] ?? ''));
        if ($topQ !== '') {
            $query->where(static function (Builder $sub) use ($topQ): void {
                GridQueryApplier::applyLike($sub, 'ga_claims.claim_number', $topQ, GridFilterCriterion::OP_CONTAINS, false, 'or');
                GridQueryApplier::applyLike($sub, 'ga_claims.description', $topQ, GridFilterCriterion::OP_CONTAINS, false, 'or');
                $sub->orWhereHas('department', static fn (Builder $d) => GridQueryApplier::applyLike($d, 'departments.name', $topQ, GridFilterCriterion::OP_CONTAINS));
                $sub->orWhereHas('employee', static function (Builder $emp) use ($topQ): void {
                    $emp->where(static function (Builder $empSub) use ($topQ): void {
                        GridQueryApplier::applyLike($empSub, 'employees.name', $topQ, GridFilterCriterion::OP_CONTAINS, false, 'or');
                        GridQueryApplier::applyLike($empSub, 'employees.department', $topQ, GridFilterCriterion::OP_CONTAINS, false, 'or');
                    });
                });
            });
        }
        if ($selectedDepartment !== null) {
            $query->where('ga_claims.department_id', $selectedDepartment->id);
        }
        if (filled($filters['status'] ?? null)) {
            $query->where('ga_claims.status', (string) $filters['status']);
        }
        if (filled($filters['claim_type'] ?? null)) {
            $query->where('ga_claims.claim_type', (string) $filters['claim_type']);
        }
        if (filled($filters['date_from'] ?? null)) {
            $query->where('ga_claims.claim_date', '>=', (string) $filters['date_from']);
        }
        if (filled($filters['date_to'] ?? null)) {
            $query->where('ga_claims.claim_date', '<=', (string) $filters['date_to']);
        }

        $columns = new GridColumnMap([
            GridColumn::text('claim_number', dbColumn: 'ga_claims.claim_number', sortable: true, filterable: true, searchable: true),
            GridColumn::text('description_search', dbColumn: 'ga_claims.description', searchable: true),
            GridColumn::text(
                key: 'employee_name',
                sortable: true,
                sortUsing: static fn (Builder $q, string $dir) => $q->orderByRaw('('.self::CLAIM_EMPLOYEE_NAME_SQL.') '.($dir === 'desc' ? 'DESC' : 'ASC')),
                filterable: true,
                filterUsing: static fn (Builder $q, GridFilterCriterion $c) => self::applySubqueryText($q, self::CLAIM_EMPLOYEE_NAME_SQL, $c),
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
            GridColumn::enum('claim_type', dbColumn: 'ga_claims.claim_type', allowedValues: GaClaim::CLAIM_TYPES, sortable: true, filterable: true),
            GridColumn::date('claim_date', dbColumn: 'ga_claims.claim_date', sortable: true, filterable: true),
            GridColumn::text(
                key: 'voucher_number',
                sortable: true,
                sortUsing: static fn (Builder $q, string $dir) => $q->orderByRaw('('.self::CLAIM_VOUCHER_NUMBER_SQL.') '.($dir === 'desc' ? 'DESC' : 'ASC')),
                filterable: true,
                filterUsing: static fn (Builder $q, GridFilterCriterion $c) => self::applySubqueryText($q, self::CLAIM_VOUCHER_NUMBER_SQL, $c),
                searchable: true,
                searchUsing: static function (Builder $q, string $term): void {
                    $q->whereHas('paymentVoucher', static fn (Builder $v) => GridQueryApplier::applyLike($v, 'payment_vouchers.voucher_number', $term, GridFilterCriterion::OP_CONTAINS));
                },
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

        $actor = $request->user();
        $isFinanceOrAdmin = $actor && ($actor->isFinance() || $actor->isAdmin());
        $rows = [];

        /** @var GaClaim $claim */
        foreach ($page->rows as $claim) {
            $detailUrl = $isFinanceOrAdmin
                ? PortalPath::routePath('finance.ga-claims.show', $claim, $request)
                : PortalPath::routePath($routePrefix.'.claims.show', $claim, $request);
            $voucherPrintUrl = $isFinanceOrAdmin
                ? PortalPath::routePath('finance.ga-claims.voucher.print', $claim, $request)
                : PortalPath::routePath($routePrefix.'.claims.voucher.print', $claim, $request);
            $amountExact = Money::normalize($claim->amount ?? '0', 2);

            $voucherCell = $claim->paymentVoucher
                ? GridCells::link(
                    raw: (string) $claim->paymentVoucher->voucher_number,
                    href: PortalPath::routePath($routePrefix.'.show', $claim->paymentVoucher, $request),
                    formatted: (string) $claim->paymentVoucher->voucher_number,
                )
                : GridCells::text(null, '—');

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
                    url: $voucherPrintUrl,
                    target: '_blank',
                    icon: 'printer',
                );
            }

            $rows[] = GridResponse::row(
                id: (string) $claim->getRouteKey(),
                cells: [
                    'claim_number' => GridCells::link((string) $claim->claim_number, $detailUrl, (string) $claim->claim_number),
                    'employee_name' => GridCells::text(
                        raw: (string) ($claim->employee?->name ?? '—'),
                        formatted: (string) ($claim->employee?->name ?? '—'),
                        subtitle: $claim->resolvedDepartmentName(),
                    ),
                    'claim_type' => GridCells::status((string) $claim->claim_type, $claim->typeDisplay(), tone: 'primary'),
                    'claim_date' => GridCells::date(
                        raw: $claim->claim_date,
                        formatted: $this->formatter->date($claim->claim_date, 'human') ?? '—',
                    ),
                    'voucher_number' => $voucherCell,
                    'amount' => GridCells::money($amountExact, 'Rp '.$this->formatter->money($amountExact, 2), 'IDR', 2),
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

        // "#claims": the claims tab shares the voucher index route but opens a different detail page.
        PurchasingNavigation::rememberRowWindow($routePrefix.'.index#claims', $rows);

        return ['page' => $page, 'rows' => $rows, 'totals' => $totals];
    }

    // ---------------------------------------------------------------------
    // Filter & Shared Helpers
    // ---------------------------------------------------------------------

    private function resolveDepartmentFilter(Request $request, string $paramName): ?Department
    {
        if (! $request->filled($paramName)) {
            return null;
        }
        $raw = $request->query($paramName);
        abort_unless(is_string($raw) && ! ctype_digit(trim($raw)), 404);
        $decodedId = HashidCodec::decode(trim($raw));
        abort_if($decodedId === null, 404);
        $dept = Department::query()->find($decodedId);
        abort_unless($dept instanceof Department, 404);

        return $dept;
    }

    /**
     * @return array<string, mixed>
     */
    private function extractVoucherFilters(Request $request): array
    {
        $rawDept = $request->query('department');
        $rawStatus = $request->query('status');
        $rawPayee = $request->query('payee_type');

        return [
            'q' => GridRequest::queryString($request, 'q'),
            'department' => is_string($rawDept) && in_array($rawDept, PaymentVoucher::DEPARTMENTS, true) ? $rawDept : null,
            'status' => is_string($rawStatus) && in_array($rawStatus, PaymentVoucher::STATUSES, true) ? $rawStatus : null,
            'payee_type' => is_string($rawPayee) && in_array($rawPayee, PaymentVoucher::PAYEE_TYPES, true) ? $rawPayee : null,
            'date_from' => self::safeCalendarDate($request->query('date_from')),
            'date_to' => self::safeCalendarDate($request->query('date_to')),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function extractClaimFilters(Request $request): array
    {
        $rawStatus = $request->query('status');
        $rawType = $request->query('claim_type');

        return [
            'q' => GridRequest::queryString($request, 'q'),
            'status' => is_string($rawStatus) && in_array($rawStatus, GaClaimStatus::values(), true) ? $rawStatus : null,
            'claim_type' => is_string($rawType) && in_array($rawType, GaClaim::CLAIM_TYPES, true) ? $rawType : null,
            'date_from' => self::safeCalendarDate($request->query('date_from')),
            'date_to' => self::safeCalendarDate($request->query('date_to')),
        ];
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
        $escaped = GridQueryApplier::escapeLike((string) $val, '!');
        $pattern = match ($op) {
            GridFilterCriterion::OP_STARTS => $escaped.'%',
            GridFilterCriterion::OP_ENDS => '%'.$escaped,
            default => '%'.$escaped.'%',
        };
        $operator = $op === GridFilterCriterion::OP_NOT_CONTAINS ? 'NOT LIKE' : 'LIKE';
        $query->whereRaw("({$subSql}) {$operator} ? ESCAPE '!'", [$pattern]);
    }

    private static function applyVoucherClaimTypeFilter(Builder $query, GridFilterCriterion $criterion): void
    {
        $op = $criterion->op;
        if ($op === GridFilterCriterion::OP_EMPTY) {
            $query->whereDoesntHave('gaClaim', static function (Builder $claim): void {
                $claim->whereNotNull('claim_type')->where('claim_type', '!=', '');
            });

            return;
        }
        if ($op === GridFilterCriterion::OP_NOT_EMPTY) {
            $query->whereHas('gaClaim', static function (Builder $claim): void {
                $claim->whereNotNull('claim_type')->where('claim_type', '!=', '');
            });

            return;
        }
        if ($op === GridFilterCriterion::OP_NEQ && $criterion->val !== null) {
            $val = (string) $criterion->val;
            $query->whereDoesntHave('gaClaim', static fn (Builder $claim): Builder => $claim->where('claim_type', $val));

            return;
        }
        if ($op === GridFilterCriterion::OP_IN && $criterion->values !== []) {
            $values = $criterion->values;
            $query->whereHas('gaClaim', static fn (Builder $claim): Builder => $claim->whereIn('claim_type', $values));

            return;
        }
        if ($criterion->val !== null) {
            $val = (string) $criterion->val;
            $query->whereHas('gaClaim', static fn (Builder $claim): Builder => $claim->where('claim_type', $val));
        }
    }
}
