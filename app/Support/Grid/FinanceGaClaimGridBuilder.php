<?php

namespace App\Support\Grid;

use App\Enums\GaClaimStatus;
use App\Models\Department;
use App\Models\Employee;
use App\Models\GaClaim;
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
 * Server-side AG Grid builder for Finance -> GA Claims Register (`finance.ga_claims`).
 *
 * Security & correctness invariants:
 * - Zero raw HTML in cells (100% typed GridCells / GridAction payloads).
 * - Parameterized LIKE queries with explicit `ESCAPE '!'`.
 * - Strict Hashid decoding on `employee_id` and `department` (raw digits or unknown hash -> 404).
 * - Authoritative server-side BCMath pinned bottom totals across the entire filtered dataset.
 */
final class FinanceGaClaimGridBuilder
{
    public const TABLE_KEY = 'finance.ga_claims';

    private const EMPLOYEE_NAME_SQL = "COALESCE((SELECT e.name FROM employees AS e WHERE e.id = ga_claims.employee_id LIMIT 1), '')";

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
            ['field' => 'claim_number', 'headerName' => __('finance.ga.claim_number'), 'type' => 'link', 'filter' => 'text', 'sortable' => true, 'pinned' => 'left', 'lockPinned' => true, 'lockVisible' => true, 'width' => 190, 'minWidth' => 155],
            ['field' => 'claim_date', 'headerName' => __('local_invoice.labels.date'), 'type' => 'date', 'filter' => 'date', 'sortable' => true, 'width' => 135, 'minWidth' => 115],
            ['field' => 'employee_name', 'headerName' => __('ga.labels.employee_department'), 'type' => 'text', 'filter' => 'text', 'sortable' => true, 'width' => 230, 'minWidth' => 180],
            ['field' => 'claim_type', 'headerName' => __('ga.labels.claim_type'), 'type' => 'status', 'filter' => 'select', 'filterOptions' => $typeOptions, 'sortable' => true, 'width' => 175, 'minWidth' => 145],
            ['field' => 'amount', 'headerName' => __('finance.ga.amount_rupiah'), 'type' => 'money', 'filter' => 'number', 'sortable' => true, 'align' => 'right', 'width' => 180, 'minWidth' => 145],
            ['field' => 'bank_destination', 'headerName' => __('finance.drp.transfer_destination'), 'type' => 'text', 'filter' => false, 'sortable' => false, 'width' => 240, 'minWidth' => 190],
            ['field' => 'status', 'headerName' => __('local_invoice.labels.status'), 'type' => 'status', 'filter' => 'select', 'filterOptions' => $statusOptions, 'sortable' => true, 'width' => 195, 'minWidth' => 155],
            ['field' => 'actions', 'headerName' => __('common.table.action'), 'type' => 'actions', 'sortable' => false, 'filter' => false, 'pinned' => 'right', 'lockPinned' => true, 'lockVisible' => true, 'width' => 145, 'minWidth' => 120, 'align' => 'right'],
        ];
    }

    public function gridResponse(Request $request): GridResponse
    {
        $resolved = $this->execute($request);

        return new GridResponse(page: $resolved['page'], rows: $resolved['rows'], totals: $resolved['totals']);
    }

    /**
     * @return array<string, mixed>
     */
    public function ssrPayload(Request $request): array
    {
        $pageSize = $this->resolvedPageSize($request);
        $resolved = $this->execute($request, $pageSize);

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
            'tableViewPayload' => TableViewRegistry::ssrPayload($request->user(), self::TABLE_KEY, $request),
        ];
    }

    /**
     * @return array{page: GridPageResult, rows: list<array<string, mixed>>, totals: array<string, array<string, mixed>>}
     */
    private function execute(Request $request, ?int $defaultPerPage = null): array
    {
        $gridRequest = GridRequest::fromHttpRequest($request, $defaultPerPage);
        $selectedEmployee = $this->resolveEmployeeFilter($request);
        $selectedDepartment = $this->resolveDepartmentFilter($request);

        $query = GaClaim::query()
            ->withDisbursedOn()
            ->with(['employee', 'department:id,name', 'bankAccount', 'paymentVoucher', 'advanceSettlement']);

        $topQ = GridRequest::queryString($request, 'q');
        if ($topQ === '') {
            $topQ = GridRequest::queryString($request, 'search');
        }
        if ($topQ !== '' && $gridRequest->search === '') {
            $this->applyClaimSearch($query, $topQ);
        }

        $rawStatus = $request->query('status');
        if (is_string($rawStatus) && in_array($rawStatus, GaClaimStatus::values(), true)) {
            $query->where('ga_claims.status', $rawStatus);
        }

        $rawType = $request->query('claim_type');
        if (is_string($rawType) && in_array($rawType, GaClaim::CLAIM_TYPES, true)) {
            $query->where('ga_claims.claim_type', $rawType);
        }

        if ($selectedEmployee !== null) {
            $query->where('ga_claims.employee_id', $selectedEmployee->id);
        }

        if ($selectedDepartment !== null) {
            $query->where('ga_claims.department_id', $selectedDepartment->id);
        }

        if (($dateFrom = self::safeCalendarDate($request->query('date_from'))) !== null) {
            $query->where('ga_claims.claim_date', '>=', $dateFrom);
        }
        if (($dateTo = self::safeCalendarDate($request->query('date_to'))) !== null) {
            $query->where('ga_claims.claim_date', '<=', $dateTo);
        }

        $columns = new GridColumnMap([
            GridColumn::text('claim_number', dbColumn: 'ga_claims.claim_number', sortable: true, filterable: true, searchable: true),
            GridColumn::text('description_search', dbColumn: 'ga_claims.description', searchable: true),
            GridColumn::date('claim_date', dbColumn: 'ga_claims.claim_date', sortable: true, filterable: true),
            GridColumn::text(
                key: 'employee_name',
                sortable: true,
                sortUsing: static fn (Builder $q, string $dir) => $q->orderByRaw('('.self::EMPLOYEE_NAME_SQL.') '.($dir === 'desc' ? 'DESC' : 'ASC')),
                filterable: true,
                filterUsing: static fn (Builder $q, GridFilterCriterion $c) => GridEloquentFilters::applySubqueryText($q, self::EMPLOYEE_NAME_SQL, $c),
                searchable: true,
                searchUsing: fn (Builder $q, string $term) => $this->applyEmployeeSearch($q, $term),
            ),
            GridColumn::enum('claim_type', dbColumn: 'ga_claims.claim_type', allowedValues: GaClaim::CLAIM_TYPES, sortable: true, filterable: true),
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
            $detailUrl = PortalPath::routePath('finance.ga-claims.show', $claim, $request);
            $amountExact = Money::normalize($claim->amount ?? '0', 2);
            $claimBank = $claim->resolvedBankDetails();
            $bankLine = trim(($claimBank['bank_name'] ?? '').' · '.($claimBank['account_number'] ?? ''), ' ·');
            $holderLine = ($claimBank['account_holder_name'] ?? '') !== ''
                ? __('finance.drp_surface.account_holder').' '.$claimBank['account_holder_name']
                : null;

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
                    url: PortalPath::routePath('finance.ga-claims.voucher.print', $claim, $request),
                    target: '_blank',
                    icon: 'printer',
                );
            }

            $rows[] = GridResponse::row(
                id: (string) $claim->getRouteKey(),
                cells: [
                    'claim_number' => GridCells::link((string) $claim->claim_number, $detailUrl, (string) $claim->claim_number),
                    'claim_date' => GridCells::date(
                        raw: $claim->claim_date,
                        formatted: $this->formatter->date($claim->claim_date, 'dmy') ?? '—',
                    ),
                    'employee_name' => GridCells::text(
                        raw: (string) ($claim->employee?->name ?? '—'),
                        formatted: (string) ($claim->employee?->name ?? '—'),
                        subtitle: $claim->resolvedDepartmentName(),
                    ),
                    'claim_type' => GridCells::status(
                        raw: (string) $claim->claim_type,
                        label: $claim->typeDisplay(),
                        tone: 'primary',
                    ),
                    'amount' => GridCells::money(
                        raw: $amountExact,
                        formatted: 'Rp '.$this->formatter->money($amountExact, 2),
                        currency: 'IDR',
                        scale: 2,
                    ),
                    'bank_destination' => GridCells::text(
                        raw: $bankLine !== '' ? $bankLine : null,
                        formatted: $bankLine !== '' ? $bankLine : '—',
                        subtitle: $holderLine,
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

        PurchasingNavigation::rememberRowWindow('finance.ga-claims.index', $rows);

        return ['page' => $page, 'rows' => $rows, 'totals' => $totals];
    }

    private function applyClaimSearch(Builder $query, string $term): void
    {
        $query->where(function (Builder $sub) use ($term): void {
            GridQueryApplier::applyLike($sub, 'ga_claims.claim_number', $term, GridFilterCriterion::OP_CONTAINS, false, 'or');
            GridQueryApplier::applyLike($sub, 'ga_claims.description', $term, GridFilterCriterion::OP_CONTAINS, false, 'or');
            $sub->orWhere(fn (Builder $e) => $this->applyEmployeeSearch($e, $term));
        });
    }

    private function applyEmployeeSearch(Builder $query, string $term): void
    {
        $query->where(static function (Builder $sub) use ($term): void {
            $sub->whereHas('department', static fn (Builder $d) => GridQueryApplier::applyLike($d, 'departments.name', $term, GridFilterCriterion::OP_CONTAINS))
                ->orWhereHas('employee', static function (Builder $emp) use ($term): void {
                    $emp->where(static function (Builder $empSub) use ($term): void {
                        GridQueryApplier::applyLike($empSub, 'employees.name', $term, GridFilterCriterion::OP_CONTAINS, false, 'or');
                        GridQueryApplier::applyLike($empSub, 'employees.department', $term, GridFilterCriterion::OP_CONTAINS, false, 'or');
                    });
                });
        });
    }

    private function resolveEmployeeFilter(Request $request): ?Employee
    {
        if (! $request->filled('employee_id')) {
            return null;
        }
        $raw = $request->query('employee_id');
        abort_unless(is_string($raw) && ! ctype_digit(trim($raw)), 404);
        $decodedId = HashidCodec::decode(trim($raw));
        abort_if($decodedId === null, 404);
        $employee = Employee::query()->find($decodedId);
        abort_unless($employee instanceof Employee, 404);

        return $employee;
    }

    private function resolveDepartmentFilter(Request $request): ?Department
    {
        if (! $request->filled('department')) {
            return null;
        }
        $raw = $request->query('department');
        abort_unless(is_string($raw) && ! ctype_digit(trim($raw)), 404);
        $decodedId = HashidCodec::decode(trim($raw));
        abort_if($decodedId === null, 404);
        $department = Department::query()->find($decodedId);
        abort_unless($department instanceof Department, 404);

        return $department;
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
}
