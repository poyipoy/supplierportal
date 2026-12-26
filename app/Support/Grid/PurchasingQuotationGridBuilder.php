<?php

namespace App\Support\Grid;

use App\Http\Requests\Export\Filters\QuotationExportFilters;
use App\Models\ExchangeRate;
use App\Models\Quotation;
use App\Models\User;
use App\Services\RegionalDisplayFormatter;
use App\Services\UserPreferenceService;
use App\Support\BusinessTime;
use App\Support\PortalPath;
use App\Support\Procurement\SealedOffers;
use App\Support\StatusHelper;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Validation\ValidationException;

/**
 * Server-side AG Grid builder for Purchasing -> Quotations (`purchasing.quotations`).
 *
 * Security & correctness invariants:
 * - Zero raw HTML in cells (100% typed GridCells / GridAction payloads).
 * - Parameterized LIKE queries with explicit `ESCAPE '!'`.
 * - Strict Hashid decoding on `supplier_id` (raw digits or invalid hash -> 404).
 * - Business dates converted via `App\Support\BusinessTime`.
 */
final class PurchasingQuotationGridBuilder
{
    public const TABLE_KEY = 'purchasing.quotations';

    /** @var list<string> */
    public const ALLOWED_STATUSES = [
        'submitted',
        'revision_requested',
        'accepted',
        'rejected',
        'all_unavailable',
    ];

    private const SUPPLIER_NAME_SQL = "COALESCE((SELECT u.name FROM users AS u WHERE u.id = quotations.supplier_id LIMIT 1), '')";

    private const PR_NUMBER_SQL = "COALESCE((SELECT pr.pr_number FROM purchase_requisitions AS pr WHERE pr.id = quotations.pr_id LIMIT 1), '')";

    private const PERIOD_NAME_SQL = "COALESCE((SELECT p.name FROM purchase_requisitions AS pr INNER JOIN periods AS p ON p.id = pr.period_id WHERE pr.id = quotations.pr_id LIMIT 1), '')";

    private const ITEMS_COUNT_SQL = '(SELECT COUNT(*) FROM quotation_items AS qi WHERE qi.quotation_id = quotations.id)';

    public function __construct(
        private readonly RegionalDisplayFormatter $formatter,
        private readonly UserPreferenceService $preferences,
    ) {}

    /**
     * @return list<array<string, mixed>>
     */
    public function columnDefinitions(): array
    {
        $statusOptions = [
            ['value' => 'submitted', 'label' => __('purchasing.copy.submitted')],
            ['value' => 'all_unavailable', 'label' => __('purchasing.copy.all_unavailable')],
            ['value' => 'revision_requested', 'label' => __('purchasing.copy.needs_revision')],
            ['value' => 'accepted', 'label' => __('purchasing.copy.accepted')],
            ['value' => 'rejected', 'label' => __('purchasing.copy.rejected')],
        ];
        $currencyOptions = array_map(
            static fn (string $currency): array => ['value' => $currency, 'label' => ExchangeRate::currencyLabel($currency)],
            ExchangeRate::CURRENCIES,
        );

        return [
            ['field' => 'supplier_name', 'headerName' => __('purchasing.copy.supplier'), 'type' => 'text', 'filter' => 'text', 'sortable' => true, 'pinned' => 'left', 'lockPinned' => true, 'lockVisible' => true, 'width' => 230, 'minWidth' => 180],
            ['field' => 'pr_number', 'headerName' => __('purchasing.copy.pr_no'), 'type' => 'link', 'filter' => 'text', 'sortable' => true, 'width' => 185, 'minWidth' => 150],
            ['field' => 'period_name', 'headerName' => __('purchasing.copy.period'), 'type' => 'text', 'filter' => 'text', 'sortable' => true, 'width' => 165, 'minWidth' => 130],
            ['field' => 'currency', 'headerName' => __('purchasing.copy.currency'), 'type' => 'status', 'filter' => 'select', 'filterOptions' => $currencyOptions, 'sortable' => true, 'width' => 115, 'minWidth' => 95],
            ['field' => 'items_count', 'headerName' => __('purchasing.copy.items'), 'type' => 'number', 'filter' => 'number', 'sortable' => true, 'align' => 'right', 'width' => 105, 'minWidth' => 90],
            ['field' => 'status', 'headerName' => __('purchasing.copy.status'), 'type' => 'status', 'filter' => 'select', 'filterOptions' => $statusOptions, 'sortable' => true, 'width' => 165, 'minWidth' => 140],
            ['field' => 'submitted_at', 'headerName' => __('purchasing.copy.date_submitted'), 'type' => 'datetime', 'filter' => 'date', 'sortable' => true, 'width' => 185, 'minWidth' => 155],
            ['field' => 'validity_period', 'headerName' => __('purchasing.copy.valid_until'), 'type' => 'date', 'filter' => 'date', 'sortable' => true, 'width' => 195, 'minWidth' => 160],
            ['field' => 'actions', 'headerName' => __('common.table.action'), 'type' => 'actions', 'sortable' => false, 'filter' => false, 'pinned' => 'right', 'lockPinned' => true, 'lockVisible' => true, 'width' => 120, 'minWidth' => 100, 'align' => 'right'],
        ];
    }

    public function gridResponse(Request $request): GridResponse
    {
        $filters = $this->extractFilters($request);
        $resolved = $this->execute($request, $filters);

        return new GridResponse(page: $resolved['page'], rows: $resolved['rows']);
    }

    /**
     * @return array<string, mixed>
     */
    public function ssrPayload(Request $request): array
    {
        $filters = QuotationExportFilters::validated($request);
        $pageSize = $this->resolvedPageSize($request);
        $resolved = $this->execute($request, $filters, $pageSize);

        /** @var GridPageResult $page */
        $page = $resolved['page'];
        $paginator = new LengthAwarePaginator(
            items: $page->rows,
            total: $page->total,
            perPage: $page->request->perPage,
            currentPage: $page->request->page,
            options: [
                'path' => $request->url(),
                'query' => $request->query(),
            ],
        );

        return [
            'quotations' => $paginator,
            'gridColumns' => $this->columnDefinitions(),
            'gridInitialRows' => $resolved['rows'],
            'gridInitialPagination' => $page->pagination(),
            'gridPageSize' => $pageSize,
            'tableViewPayload' => TableViewRegistry::ssrPayload($request->user(), self::TABLE_KEY, $request),
        ];
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return array{page: GridPageResult, rows: list<array<string, mixed>>}
     */
    private function execute(Request $request, array $filters, ?int $defaultPerPage = null): array
    {
        $gridRequest = GridRequest::fromHttpRequest($request, $defaultPerPage);
        $query = $this->baseQuery($filters);
        $columns = $this->columnMap();

        $page = GridQueryApplier::apply(
            query: $query,
            request: $gridRequest,
            columns: $columns,
            defaultOrder: static fn (Builder $q) => $q->orderByDesc('quotations.submitted_at')->orderByDesc('quotations.id'),
            tieBreaker: static fn (Builder $q) => $q->orderByDesc('quotations.id'),
        );

        $rows = [];
        foreach ($page->rows as $quotation) {
            $rows[] = $this->mapRow($quotation, $request);
        }

        return ['page' => $page, 'rows' => $rows];
    }

    /**
     * @return array<string, mixed>
     */
    private function extractFilters(Request $request): array
    {
        $supplierId = $this->resolveSupplierFilter($request->query('supplier_id'));
        $rawStatus = $request->query('status');
        $status = is_string($rawStatus) && in_array($rawStatus, self::ALLOWED_STATUSES, true) ? $rawStatus : null;
        $rawCurrency = $request->query('currency');
        $currency = is_string($rawCurrency) && in_array($rawCurrency, ExchangeRate::CURRENCIES, true) ? $rawCurrency : null;
        $dateFrom = self::safeYearMonth($request->query('date_from'));
        $dateTo = self::safeYearMonth($request->query('date_to'));

        if ($dateFrom !== null && $dateTo !== null && $dateTo < $dateFrom) {
            throw ValidationException::withMessages([
                'date_to' => __('purchasing.copy.end_date_cannot_be_before_start_date'),
            ]);
        }

        $periodId = $request->query('period_id');
        $cleanPeriodId = is_scalar($periodId) && ctype_digit((string) $periodId) ? (int) $periodId : null;

        return [
            'supplier_id' => $supplierId,
            'status' => $status,
            'currency' => $currency,
            'period_id' => $cleanPeriodId,
            'pr_number' => GridRequest::queryString($request, 'pr_number'),
            'date_from' => $dateFrom,
            'date_to' => $dateTo,
        ];
    }

    private function resolveSupplierFilter(mixed $value): ?int
    {
        if ($value === null || $value === '') {
            return null;
        }
        abort_unless(is_string($value) && ! ctype_digit($value), 404);
        $user = (new User)->resolveRouteBinding($value);
        abort_unless($user instanceof User && $user->role === 'supplier', 404);

        return (int) $user->id;
    }

    /**
     * @param  array<string, mixed>  $filters
     */
    private function baseQuery(array $filters): Builder
    {
        $query = Quotation::query()
            ->with(['supplier.supplier', 'purchaseRequisition.period'])
            ->withCount('items')
            ->whereIn('quotations.status', self::ALLOWED_STATUSES);

        if (! empty($filters['supplier_id'])) {
            $query->where('quotations.supplier_id', (int) $filters['supplier_id']);
        }
        if (! empty($filters['status'])) {
            $query->whereRaw('('.self::effectiveStatusSql().') = ?', [(string) $filters['status']]);
        }
        if (! empty($filters['currency'])) {
            // A currency filter must not tell which currency a sealed offer uses.
            $query->unsealed()->where('quotations.currency', (string) $filters['currency']);
        }
        if (! empty($filters['period_id'])) {
            $query->whereHas('purchaseRequisition', static fn (Builder $pr) => $pr->where('period_id', (int) $filters['period_id']));
        }
        $prNumber = trim((string) ($filters['pr_number'] ?? ''));
        if ($prNumber !== '') {
            $query->whereHas('purchaseRequisition', static function (Builder $pr) use ($prNumber): void {
                GridQueryApplier::applyLike($pr, 'purchase_requisitions.pr_number', $prNumber, GridFilterCriterion::OP_CONTAINS);
            });
        }
        if (! empty($filters['date_from'])) {
            $query->where('quotations.submitted_at', '>=', BusinessTime::toStorage(BusinessTime::parseDate($filters['date_from'].'-01')));
        }
        if (! empty($filters['date_to'])) {
            $query->where('quotations.submitted_at', '<', BusinessTime::toStorage(BusinessTime::parseDate($filters['date_to'].'-01')->addMonth()));
        }

        return $query;
    }

    private function columnMap(): GridColumnMap
    {
        return new GridColumnMap([
            GridColumn::text(
                key: 'supplier_name',
                sortable: true,
                sortUsing: static fn (Builder $q, string $dir) => $q->orderByRaw('('.self::SUPPLIER_NAME_SQL.') '.($dir === 'desc' ? 'DESC' : 'ASC')),
                filterable: true,
                filterUsing: static fn (Builder $q, GridFilterCriterion $c) => self::applySubqueryText($q, self::SUPPLIER_NAME_SQL, $c),
                searchable: true,
                searchUsing: static function (Builder $q, string $term): void {
                    $q->whereHas('supplier', static function (Builder $sup) use ($term): void {
                        $sup->where(static function (Builder $sub) use ($term): void {
                            GridQueryApplier::applyLike($sub, 'users.name', $term, GridFilterCriterion::OP_CONTAINS, false, 'or');
                            $sub->orWhereHas('supplier', static function (Builder $profile) use ($term): void {
                                GridQueryApplier::applyLike($profile, 'suppliers.company_name', $term, GridFilterCriterion::OP_CONTAINS);
                            });
                        });
                    });
                },
            ),
            GridColumn::text(
                key: 'pr_number',
                sortable: true,
                sortUsing: static fn (Builder $q, string $dir) => $q->orderByRaw('('.self::PR_NUMBER_SQL.') '.($dir === 'desc' ? 'DESC' : 'ASC')),
                filterable: true,
                filterUsing: static fn (Builder $q, GridFilterCriterion $c) => self::applySubqueryText($q, self::PR_NUMBER_SQL, $c),
                searchable: true,
                searchUsing: static function (Builder $q, string $term): void {
                    $q->whereHas('purchaseRequisition', static function (Builder $pr) use ($term): void {
                        GridQueryApplier::applyLike($pr, 'purchase_requisitions.pr_number', $term, GridFilterCriterion::OP_CONTAINS);
                    });
                },
            ),
            GridColumn::text(
                key: 'period_name',
                sortable: true,
                sortUsing: static fn (Builder $q, string $dir) => $q->orderByRaw('('.self::PERIOD_NAME_SQL.') '.($dir === 'desc' ? 'DESC' : 'ASC')),
                filterable: true,
                filterUsing: static fn (Builder $q, GridFilterCriterion $c) => self::applySubqueryText($q, self::PERIOD_NAME_SQL, $c),
                searchable: true,
                searchUsing: static function (Builder $q, string $term): void {
                    $q->whereHas('purchaseRequisition.period', static function (Builder $period) use ($term): void {
                        GridQueryApplier::applyLike($period, 'periods.name', $term, GridFilterCriterion::OP_CONTAINS);
                    });
                },
            ),
            // Offer values sort and filter as NULL while sealed, so neither can probe them.
            // `+ 0` keeps the ENUM order (a CASE would sort its text); 2 is 'submitted'.
            GridColumn::enum(
                key: 'currency',
                dbColumn: 'quotations.currency',
                allowedValues: ExchangeRate::CURRENCIES,
                sortable: true,
                sortUsing: static fn (Builder $q, string $dir) => $q->orderByRaw(SealedOffers::maskSql('quotations.currency + 0').' '.($dir === 'desc' ? 'DESC' : 'ASC')),
                filterable: true,
                filterUsing: static fn (Builder $q, GridFilterCriterion $c) => GridEloquentFilters::applySubqueryEnum($q, SealedOffers::maskSql('quotations.currency'), $c),
            ),
            GridColumn::number(
                key: 'items_count',
                sortable: true,
                sortUsing: static fn (Builder $q, string $dir) => $q->orderByRaw(SealedOffers::maskSql(self::ITEMS_COUNT_SQL).' '.($dir === 'desc' ? 'DESC' : 'ASC')),
                filterable: true,
                filterUsing: static fn (Builder $q, GridFilterCriterion $c) => GridEloquentFilters::applySubqueryNumeric($q, SealedOffers::maskSql(self::ITEMS_COUNT_SQL), [], $c),
            ),
            GridColumn::enum(
                key: 'status',
                dbColumn: 'quotations.status',
                allowedValues: self::ALLOWED_STATUSES,
                sortable: true,
                sortUsing: static fn (Builder $q, string $dir) => $q->orderByRaw('CASE WHEN '.SealedOffers::sealedSql().' THEN 2 ELSE quotations.status + 0 END '.($dir === 'desc' ? 'DESC' : 'ASC')),
                filterable: true,
                filterUsing: static fn (Builder $q, GridFilterCriterion $c) => GridEloquentFilters::applySubqueryEnum($q, self::effectiveStatusSql(), $c),
            ),
            GridColumn::datetime(
                key: 'submitted_at',
                dbColumn: 'quotations.submitted_at',
                sortable: true,
                filterable: true,
            ),
            GridColumn::date(
                key: 'validity_period',
                dbColumn: 'quotations.validity_period',
                sortable: true,
                sortUsing: static fn (Builder $q, string $dir) => $q->orderByRaw(SealedOffers::maskSql('quotations.validity_period').' '.($dir === 'desc' ? 'DESC' : 'ASC')),
                filterable: true,
                filterUsing: static fn (Builder $q, GridFilterCriterion $c) => GridEloquentFilters::applySubqueryDate($q, SealedOffers::maskSql('quotations.validity_period'), [], $c),
            ),
        ]);
    }

    /** While sealed only "a quotation was submitted" may show, not e.g. "all unavailable". */
    private static function effectiveStatusSql(): string
    {
        return 'CASE WHEN '.SealedOffers::sealedSql()." THEN 'submitted' ELSE quotations.status END";
    }

    /**
     * @return array<string, mixed>
     */
    private function mapRow(Quotation $quotation, Request $request): array
    {
        $showUrl = PortalPath::routePath('purchasing.quotations.show', $quotation, $request);
        $supplierName = (string) ($quotation->supplier?->name ?? '—');
        $companyName = trim((string) ($quotation->supplier?->supplier?->company_name ?? ''));
        $supplierSubtitle = $companyName !== '' && $companyName !== $supplierName ? $companyName : null;

        $prNumber = (string) ($quotation->purchaseRequisition?->pr_number ?? '—');
        $period = $quotation->purchaseRequisition?->period;
        $periodLabel = (string) ($period?->display_label ?? $period?->name ?? '—');

        $validityMeta = StatusHelper::quotationValidityMeta($quotation->validity_period, (string) $quotation->status);
        $validityTone = self::mapValidityBadgeTone((string) ($validityMeta['class'] ?? ''));

        $validityCell = $quotation->validity_period
            ? GridCells::date(
                raw: $quotation->validity_period,
                formatted: $this->formatter->date($quotation->validity_period, 'human') ?? '—',
                tooltip: (string) ($validityMeta['description'] ?? ''),
                subtitle: (string) ($validityMeta['label'] ?? ''),
                subtitleTone: $validityTone,
            )
            : GridCells::status(
                raw: null,
                label: (string) ($validityMeta['label'] ?? '—'),
                tone: $validityTone,
                tooltip: (string) ($validityMeta['description'] ?? ''),
            );

        $itemsCount = (int) ($quotation->items_count ?? 0);

        $sealedCells = [];
        if ($quotation->isSealedFor($request->user())) {
            $sealed = __('purchasing.sealed.status');
            $deadline = $quotation->purchaseRequisition?->quotation_deadline_at;
            $opensAfter = $deadline === null ? null : __('purchasing.sealed.opens_after', ['deadline' => $this->formatter->zonedTimestamp($deadline)]);
            $sealedCells = [
                'currency' => GridCells::status(null, $sealed),
                'items_count' => GridCells::text(null, $sealed),
                'status' => GridCells::status('submitted', StatusHelper::quotationLabel('submitted'), StatusHelper::quotationTone('submitted'), subtitle: $sealed),
                'validity_period' => GridCells::date(null, $sealed, subtitle: $opensAfter),
            ];
        }

        return GridResponse::row(
            id: (string) $quotation->getRouteKey(),
            cells: array_replace([
                'supplier_name' => GridCells::text($supplierName, $supplierName, subtitle: $supplierSubtitle),
                'pr_number' => GridCells::link($prNumber, $showUrl, $prNumber),
                'period_name' => GridCells::text($periodLabel, $periodLabel),
                'currency' => GridCells::status((string) $quotation->currency, (string) $quotation->currency, tone: 'neutral'),
                'items_count' => GridCells::number(
                    raw: $itemsCount,
                    formatted: $this->formatter->number((string) $itemsCount, 'plain'),
                    maxDecimals: 0,
                ),
                'status' => GridCells::status(
                    raw: (string) $quotation->status,
                    label: StatusHelper::quotationLabel((string) $quotation->status),
                    tone: StatusHelper::quotationTone((string) $quotation->status),
                ),
                'submitted_at' => GridCells::datetime(
                    raw: $quotation->submitted_at,
                    formatted: $quotation->submitted_at
                        ? $this->formatter->timestamp($quotation->submitted_at, 'datetime_comma')
                        : '—',
                    tz: '',
                ),
                'validity_period' => $validityCell,
            ], $sealedCells),
            actions: [
                GridAction::make(
                    key: 'detail',
                    label: __('common.actions.details'),
                    url: $showUrl,
                    primary: true,
                    icon: 'eye',
                ),
            ],
        );
    }

    private static function mapValidityBadgeTone(string $badgeClass): string
    {
        return match (true) {
            str_contains($badgeClass, 'danger'), str_contains($badgeClass, 'error') => 'error',
            str_contains($badgeClass, 'warning') => 'warning',
            str_contains($badgeClass, 'success') => 'success',
            str_contains($badgeClass, 'info'), str_contains($badgeClass, 'primary') => 'info',
            default => 'neutral',
        };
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

    private static function safeYearMonth(mixed $value): ?string
    {
        if (! is_string($value)) {
            return null;
        }
        $trimmed = trim($value);

        return preg_match('/\A\d{4}-(0[1-9]|1[0-2])\z/', $trimmed) === 1 ? $trimmed : null;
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
}
