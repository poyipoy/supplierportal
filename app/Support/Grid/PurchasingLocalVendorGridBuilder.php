<?php

namespace App\Support\Grid;

use App\Models\User;
use App\Services\UserPreferenceService;
use App\Support\PortalPath;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;

/**
 * Server-side AG Grid builder for Purchasing -> Local Vendors (`purchasing.local_vendors`).
 */
final class PurchasingLocalVendorGridBuilder
{
    public const TABLE_KEY = 'purchasing.local_vendors';

    /** @var list<string> */
    public const VENDOR_CATEGORIES = ['Barang', 'Jasa', 'Lainnya'];

    private const COMPANY_NAME_SQL = "COALESCE(NULLIF((SELECT s.company_name FROM suppliers AS s WHERE s.user_id = users.id LIMIT 1), ''), users.name, '')";

    private const VENDOR_CATEGORY_SQL = "COALESCE((SELECT s.vendor_category FROM suppliers AS s WHERE s.user_id = users.id LIMIT 1), 'Barang')";

    private const IS_PKP_SQL = "CASE WHEN COALESCE((SELECT s.is_pkp FROM suppliers AS s WHERE s.user_id = users.id LIMIT 1), 0) = 1 THEN '1' ELSE '0' END";

    private const PAYMENT_TERM_SQL = 'COALESCE((SELECT s.payment_term_days FROM suppliers AS s WHERE s.user_id = users.id LIMIT 1), 30)';

    public function __construct(
        private readonly UserPreferenceService $preferences,
    ) {}

    /**
     * @return list<array<string, mixed>>
     */
    public function columnDefinitions(): array
    {
        $categoryOptions = [
            ['value' => 'Barang', 'label' => __('local_procurement.vendor_ui.goods')],
            ['value' => 'Jasa', 'label' => __('local_procurement.vendor_ui.services')],
            ['value' => 'Lainnya', 'label' => __('local_procurement.vendor_ui.other')],
        ];
        $pkpOptions = [
            ['value' => '1', 'label' => 'PKP'],
            ['value' => '0', 'label' => 'Non-PKP'],
        ];

        return [
            ['field' => 'company_name', 'headerName' => __('local_procurement.vendor_ui.company_vendor'), 'type' => 'link', 'filter' => 'text', 'sortable' => true, 'pinned' => 'left', 'lockPinned' => true, 'lockVisible' => true, 'width' => 255, 'minWidth' => 200],
            ['field' => 'vendor_category', 'headerName' => __('common.fields.category'), 'type' => 'status', 'filter' => 'select', 'filterOptions' => $categoryOptions, 'sortable' => true, 'width' => 140, 'minWidth' => 115],
            ['field' => 'is_pkp', 'headerName' => __('finance.copy_review.pkp_status'), 'type' => 'status', 'filter' => 'select', 'filterOptions' => $pkpOptions, 'sortable' => true, 'width' => 130, 'minWidth' => 110],
            ['field' => 'bank_account', 'headerName' => __('finance.copy_review.active_account'), 'type' => 'text', 'filter' => false, 'sortable' => false, 'width' => 280, 'minWidth' => 210],
            ['field' => 'payment_term_days', 'headerName' => __('local_procurement.change_details.payment_term'), 'type' => 'number', 'filter' => 'number', 'sortable' => true, 'align' => 'right', 'width' => 150, 'minWidth' => 125],
            ['field' => 'actions', 'headerName' => __('common.table.action'), 'type' => 'actions', 'sortable' => false, 'filter' => false, 'pinned' => 'right', 'lockPinned' => true, 'lockVisible' => true, 'width' => 120, 'minWidth' => 100, 'align' => 'right'],
        ];
    }

    public function gridResponse(Request $request): GridResponse
    {
        $resolved = $this->execute($request);

        return new GridResponse(page: $resolved['page'], rows: $resolved['rows']);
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

        $rawCategory = $request->query('vendor_category');
        $rawPkp = $request->query('is_pkp');

        $initialFilters = [];
        if (is_string($rawCategory) && in_array($rawCategory, self::VENDOR_CATEGORIES, true)) {
            $initialFilters['vendor_category'] = [
                'op' => GridFilterCriterion::OP_EQ,
                'val' => $rawCategory,
            ];
        }
        if ($rawPkp === '1' || $rawPkp === '0') {
            $initialFilters['is_pkp'] = [
                'op' => GridFilterCriterion::OP_EQ,
                'val' => $rawPkp,
            ];
        }

        return [
            'vendors' => $paginator,
            'gridColumns' => $this->columnDefinitions(),
            'gridInitialRows' => $resolved['rows'],
            'gridInitialPagination' => $page->pagination(),
            'gridPageSize' => $pageSize,
            'tableViewPayload' => TableViewRegistry::ssrPayload($request->user(), self::TABLE_KEY, $request),
            'initialSearch' => GridRequest::queryString($request, 'q'),
            'initialFilters' => $initialFilters,
        ];
    }

    /**
     * @return array{page: GridPageResult, rows: list<array<string, mixed>>}
     */
    private function execute(Request $request, ?int $defaultPerPage = null): array
    {
        $gridRequest = GridRequest::fromHttpRequest($request, $defaultPerPage);
        $query = User::localEligible()
            ->with(['supplier.bankAccounts', 'supplier.activeBankAccount']);

        $rawCategory = $request->query('vendor_category');
        if (! array_key_exists('vendor_category', $gridRequest->filters) && is_string($rawCategory) && in_array($rawCategory, self::VENDOR_CATEGORIES, true)) {
            $query->whereRaw('('.self::VENDOR_CATEGORY_SQL.') = ?', [$rawCategory]);
        }

        $rawPkp = $request->query('is_pkp');
        if (! array_key_exists('is_pkp', $gridRequest->filters) && ($rawPkp === '1' || $rawPkp === '0')) {
            $query->whereRaw('('.self::IS_PKP_SQL.') = ?', [$rawPkp]);
        }

        $topQ = GridRequest::queryString($request, 'q');
        if ($topQ !== '' && $gridRequest->search === '') {
            $this->applyVendorSearch($query, $topQ);
        }

        $columns = new GridColumnMap([
            GridColumn::text(
                key: 'company_name',
                sortable: true,
                sortUsing: static fn (Builder $q, string $dir) => $q->orderByRaw('('.self::COMPANY_NAME_SQL.') '.($dir === 'desc' ? 'DESC' : 'ASC')),
                filterable: true,
                filterUsing: static fn (Builder $q, GridFilterCriterion $c) => self::applySubqueryText($q, self::COMPANY_NAME_SQL, $c),
                searchable: true,
                searchUsing: fn (Builder $q, string $term) => $this->applyVendorSearch($q, $term),
            ),
            GridColumn::enum(
                key: 'vendor_category',
                allowedValues: self::VENDOR_CATEGORIES,
                sortable: true,
                sortUsing: static fn (Builder $q, string $dir) => $q->orderByRaw('('.self::VENDOR_CATEGORY_SQL.') '.($dir === 'desc' ? 'DESC' : 'ASC')),
                filterable: true,
                filterUsing: static fn (Builder $q, GridFilterCriterion $c) => self::applySubqueryEnum($q, self::VENDOR_CATEGORY_SQL, $c),
            ),
            GridColumn::enum(
                key: 'is_pkp',
                allowedValues: ['1', '0'],
                sortable: true,
                sortUsing: static fn (Builder $q, string $dir) => $q->orderByRaw('('.self::IS_PKP_SQL.') '.($dir === 'desc' ? 'DESC' : 'ASC')),
                filterable: true,
                filterUsing: static fn (Builder $q, GridFilterCriterion $c) => self::applySubqueryEnum($q, self::IS_PKP_SQL, $c),
            ),
            GridColumn::number(
                key: 'payment_term_days',
                sortable: true,
                sortUsing: static fn (Builder $q, string $dir) => $q->orderByRaw('('.self::PAYMENT_TERM_SQL.') '.($dir === 'desc' ? 'DESC' : 'ASC')),
                filterable: true,
                filterUsing: static fn (Builder $q, GridFilterCriterion $c) => GridEloquentFilters::applySubqueryNumeric($q, self::PAYMENT_TERM_SQL, [], $c),
            ),
        ]);

        $page = GridQueryApplier::apply(
            query: $query,
            request: $gridRequest,
            columns: $columns,
            defaultOrder: static fn (Builder $q) => $q->orderByDesc('users.id'),
            tieBreaker: static fn (Builder $q) => $q->orderByDesc('users.id'),
        );

        $rows = [];
        /** @var User $vendorUser */
        foreach ($page->rows as $vendorUser) {
            $sup = $vendorUser->supplier;
            $activeBank = $sup?->activeBankAccount;
            $companyName = (string) ($sup?->company_name ?: $vendorUser->name);
            $category = (string) ($sup?->vendor_category ?? 'Barang');
            $categoryLabel = match ($category) {
                'Barang' => __('local_procurement.vendor_ui.goods'),
                'Jasa' => __('local_procurement.vendor_ui.services'),
                'Lainnya' => __('local_procurement.vendor_ui.other'),
                default => $category,
            };
            $isPkp = (bool) ($sup?->is_pkp ?? false);
            $termDays = (int) ($sup?->payment_term_days ?? 30);
            $showUrl = PortalPath::routePath('purchasing.local-vendors.show', $vendorUser, $request);

            $bankCell = $activeBank
                ? GridCells::text(
                    raw: (string) $activeBank->account_number,
                    formatted: __('finance.drp_ui.bank_details', [
                        'bank' => $activeBank->bank_name,
                        'account' => $activeBank->account_number,
                        'holder' => $activeBank->account_holder_name,
                    ]),
                )
                : GridCells::status(
                    raw: 'unverified',
                    label: __('local_invoice.empty.not_verified'),
                    tone: 'error',
                );

            $rows[] = GridResponse::row(
                id: (string) $vendorUser->getRouteKey(),
                cells: [
                    'company_name' => GridCells::link(
                        raw: $companyName,
                        href: $showUrl,
                        formatted: $companyName,
                        subtitle: (string) $vendorUser->email,
                    ),
                    'vendor_category' => GridCells::status(
                        raw: $category,
                        label: $categoryLabel,
                        tone: $category === 'Barang' ? 'primary' : 'info',
                    ),
                    'is_pkp' => GridCells::status(
                        raw: $isPkp ? '1' : '0',
                        label: $isPkp ? 'PKP' : 'Non-PKP',
                        tone: $isPkp ? 'success' : 'neutral',
                    ),
                    'bank_account' => $bankCell,
                    'payment_term_days' => GridCells::number(
                        raw: $termDays,
                        formatted: trans_choice('local_invoice.table.term_days', $termDays),
                        maxDecimals: 0,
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
                ],
            );
        }

        return ['page' => $page, 'rows' => $rows];
    }

    private function applyVendorSearch(Builder $query, string $term): void
    {
        $query->where(static function (Builder $sub) use ($term): void {
            GridQueryApplier::applyLike($sub, 'users.name', $term, GridFilterCriterion::OP_CONTAINS, false, 'or');
            GridQueryApplier::applyLike($sub, 'users.email', $term, GridFilterCriterion::OP_CONTAINS, false, 'or');
            $sub->orWhereHas('supplier', static function (Builder $sup) use ($term): void {
                $sup->where(static function (Builder $sSub) use ($term): void {
                    GridQueryApplier::applyLike($sSub, 'suppliers.company_name', $term, GridFilterCriterion::OP_CONTAINS, false, 'or');
                    $sSub->orWhereHas('activeBankAccount', static function (Builder $bank) use ($term): void {
                        $bank->where(static function (Builder $bSub) use ($term): void {
                            GridQueryApplier::applyLike($bSub, 'supplier_bank_accounts.bank_name', $term, GridFilterCriterion::OP_CONTAINS, false, 'or');
                            GridQueryApplier::applyLike($bSub, 'supplier_bank_accounts.account_number', $term, GridFilterCriterion::OP_CONTAINS, false, 'or');
                            GridQueryApplier::applyLike($bSub, 'supplier_bank_accounts.account_holder_name', $term, GridFilterCriterion::OP_CONTAINS, false, 'or');
                        });
                    });
                });
            });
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

    private static function applySubqueryEnum(Builder $query, string $subSql, GridFilterCriterion $criterion): void
    {
        $values = $criterion->op === GridFilterCriterion::OP_IN
            ? $criterion->values
            : ($criterion->val !== null ? [$criterion->val] : []);
        if ($values === []) {
            return;
        }
        $placeholders = implode(', ', array_fill(0, count($values), '?'));
        $op = $criterion->op === GridFilterCriterion::OP_NEQ ? 'NOT IN' : 'IN';
        $query->whereRaw("({$subSql}) {$op} ({$placeholders})", $values);
    }
}
