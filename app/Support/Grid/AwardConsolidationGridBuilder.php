<?php

namespace App\Support\Grid;

use App\Models\ExchangeRate;
use App\Models\PrItemAward;
use App\Models\Quotation;
use App\Models\User;
use App\Services\RegionalDisplayFormatter;
use App\Services\UserPreferenceService;
use App\Support\Money;
use App\Support\NumberFormat;
use App\Support\PortalPath;
use App\Support\Procurement\LogisticsTerms;
use App\Support\Procurement\ProcurementFeatures;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;

/**
 * Shared server-side AG Grid builder for Purchasing Award Consolidation
 * (`purchasing.po.consolidate_awards`).
 *
 * Security & correctness invariants:
 * - Zero raw HTML in cells (pure-DOM `order_qty` interactive cell payload when write path enabled).
 * - Strict Hashid decoding on `supplier_id` (raw numeric IDs or invalid hashes -> 404).
 * - Parameterized LIKE queries with explicit `ESCAPE '!'`.
 * - Authoritative server-side BCMath pinned bottom totals with mixed-currency guard
 *   (`GridCells::money(null, __('table.totals.mixed_currencies'), unavailable: true)` when > 1 currency).
 */
final class AwardConsolidationGridBuilder
{
    private const PR_NUMBER_SQL = "COALESCE((SELECT pr.pr_number FROM purchase_requisitions AS pr WHERE pr.id = pr_item_awards.pr_id LIMIT 1), '')";

    private const MATERIAL_NAME_SQL = "COALESCE((SELECT pi.material_name FROM pr_items AS pi WHERE pi.id = pr_item_awards.pr_item_id LIMIT 1), '')";

    private const SUPPLIER_NAME_SQL = "COALESCE((SELECT u.name FROM users AS u WHERE u.id = pr_item_awards.supplier_id LIMIT 1), '')";

    private const QTY_SQL = 'COALESCE((SELECT qi.available_qty FROM quotation_items AS qi WHERE qi.id = pr_item_awards.quotation_item_id LIMIT 1), (SELECT pi.quantity_value FROM pr_items AS pi WHERE pi.id = pr_item_awards.pr_item_id LIMIT 1), 0)';

    private const WEIGHT_SQL = 'COALESCE((SELECT qi.offered_total_weight FROM quotation_items AS qi WHERE qi.id = pr_item_awards.quotation_item_id LIMIT 1), 0)';

    private const UNIT_PRICE_SQL = 'COALESCE((SELECT qi.price_per_kg FROM quotation_items AS qi WHERE qi.id = pr_item_awards.quotation_item_id LIMIT 1), 0)';

    private const AMOUNT_SQL = 'COALESCE((SELECT qi.amount FROM quotation_items AS qi WHERE qi.id = pr_item_awards.quotation_item_id LIMIT 1), 0)';

    private const LOGISTICS_SQL = "COALESCE((SELECT CONCAT(COALESCE(pr.port_of_discharge, ''), ' | ', COALESCE(pr.incoterm, '')) FROM purchase_requisitions AS pr WHERE pr.id = pr_item_awards.pr_id LIMIT 1), '')";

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
        abort_unless($supplier instanceof User && $supplier->role === 'supplier', 404);

        return $supplier;
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function columnDefinitions(bool $orderQtyEnabled): array
    {
        $columns = [
            ['field' => 'pr_number', 'headerName' => __('purchasing.copy.pr_no'), 'type' => 'link', 'filter' => 'text', 'sortable' => true, 'pinned' => 'left', 'lockPinned' => true, 'lockVisible' => true, 'width' => 170, 'minWidth' => 145],
            ['field' => 'material', 'headerName' => __('purchasing.copy.material'), 'type' => 'text', 'filter' => 'text', 'sortable' => true, 'lockVisible' => true, 'width' => 235, 'minWidth' => 180],
            ['field' => 'supplier', 'headerName' => __('purchasing.copy.supplier'), 'type' => 'text', 'filter' => 'text', 'sortable' => true, 'width' => 195, 'minWidth' => 155],
            ['field' => 'qty', 'headerName' => __('purchasing.copy.qty'), 'type' => 'number', 'filter' => 'number', 'sortable' => true, 'align' => 'right', 'width' => 120, 'minWidth' => 100],
        ];

        if ($orderQtyEnabled) {
            $columns[] = [
                'field' => 'order_qty',
                'headerName' => __('procurement.ordered_quantity.order_qty'),
                'type' => 'order_qty',
                'filter' => false,
                'sortable' => false,
                'autoHeight' => true,
                'width' => 210,
                'minWidth' => 185,
            ];
        }

        $columns[] = ['field' => 'weight', 'headerName' => __('purchasing.copy.weight'), 'type' => 'number', 'filter' => false, 'sortable' => true, 'align' => 'right', 'width' => 135, 'minWidth' => 115];
        $columns[] = ['field' => 'unit_price', 'headerName' => __('table.columns.price_per_kg'), 'type' => 'money', 'filter' => 'number', 'sortable' => true, 'align' => 'right', 'width' => 145, 'minWidth' => 120];
        $columns[] = ['field' => 'amount', 'headerName' => __('purchasing.copy.amount'), 'type' => 'money', 'filter' => false, 'sortable' => true, 'align' => 'right', 'width' => 165, 'minWidth' => 135];
        $columns[] = ['field' => 'logistics', 'headerName' => __('procurement.logistics.port_of_discharge').' / '.__('procurement.logistics.incoterm'), 'type' => 'text', 'filter' => 'text', 'sortable' => true, 'width' => 205, 'minWidth' => 165];

        return $columns;
    }

    public function gridResponse(Request $request): GridResponse
    {
        $supplier = $this->resolveSupplierFilter($request->query('supplier_id'));
        $rawCurrency = strtoupper(GridRequest::queryString($request, 'currency'));
        $currency = in_array($rawCurrency, ExchangeRate::CURRENCIES, true) ? $rawCurrency : null;
        $search = GridRequest::queryString($request, 'search');
        $orderQtyEnabled = ProcurementFeatures::orderedQuantityWriteEnabled();

        $resolved = $this->execute($request, [
            'supplier' => $supplier,
            'currency' => $currency,
            'search' => $search,
        ], $orderQtyEnabled);

        return new GridResponse(
            page: $resolved['page'],
            rows: $resolved['rows'],
            totals: $resolved['totals'],
        );
    }

    /**
     * @param  array{supplier: ?User, currency: ?string, search: string}  $filters
     * @return array<string, mixed>
     */
    public function ssrData(Request $request, array $filters): array
    {
        $user = $request->user();
        $prefs = $user ? $this->preferences->for($user) : [];
        $pageSize = (int) ($prefs['page_size'] ?? GridRequest::DEFAULT_PAGE_SIZE);
        if (! in_array($pageSize, GridRequest::ALLOWED_PAGE_SIZES, true)) {
            $pageSize = GridRequest::DEFAULT_PAGE_SIZE;
        }
        $orderQtyEnabled = ProcurementFeatures::orderedQuantityWriteEnabled();
        $tableKey = 'purchasing.po.consolidate_awards';

        $resolved = $this->execute($request, $filters, $orderQtyEnabled, $pageSize);

        /** @var GridPageResult $page */
        $page = $resolved['page'];
        $awards = new LengthAwarePaginator(
            items: $page->rows,
            total: $page->total,
            perPage: $page->request->perPage,
            currentPage: $page->request->page,
            options: ['path' => $request->url(), 'query' => $request->query()],
        );

        return [
            'awards' => $awards,
            'orderQtyEnabled' => $orderQtyEnabled,
            'gridColumns' => $this->columnDefinitions($orderQtyEnabled),
            'gridInitialRows' => $resolved['rows'],
            'gridInitialPagination' => $page->pagination(),
            'gridInitialTotals' => $resolved['totals'],
            'gridPageSize' => $pageSize,
            'tableViewPayload' => TableViewRegistry::ssrPayload($user, $tableKey, $request),
        ];
    }

    /**
     * @param  array{supplier: ?User, currency: ?string, search: string}  $filters
     * @return array{page: GridPageResult, rows: list<array<string, mixed>>, totals: array<string, array<string, mixed>>}
     */
    private function execute(Request $request, array $filters, bool $orderQtyEnabled, ?int $defaultPerPage = null): array
    {
        $gridRequest = GridRequest::fromHttpRequest($request, $defaultPerPage);
        $topSearch = trim((string) ($filters['search'] ?? ''));

        $query = PrItemAward::unassignedToPo()
            ->with(['purchaseRequisition', 'prItem', 'supplier', 'quotation.exchangeRate', 'quotationItem.prItem'])
            ->whereHas('quotation', static fn (Builder $q) => $q
                ->whereIn('status', Quotation::AWARD_ELIGIBLE_STATUSES)
                ->whereDoesntHave('purchaseOrders', static fn (Builder $po) => $po->withTrashed()))
            ->whereHas('quotationItem', static fn (Builder $q) => $q->where('is_available', true))
            ->when($filters['supplier'] ?? null, static fn (Builder $q, User $supplier) => $q->where('pr_item_awards.supplier_id', $supplier->id))
            ->when($filters['currency'] ?? null, static fn (Builder $q, string $currency) => $q->whereHas('quotation', static fn (Builder $quot) => $quot->where('currency', $currency)))
            ->when($topSearch !== '', static function (Builder $q) use ($topSearch): void {
                $q->where(static function (Builder $search) use ($topSearch): void {
                    $search->whereHas('purchaseRequisition', static fn (Builder $pr) => GridQueryApplier::applyLike($pr, 'purchase_requisitions.pr_number', $topSearch, GridFilterCriterion::OP_CONTAINS))
                        ->orWhereHas('prItem', static fn (Builder $item) => GridQueryApplier::applyLike($item, 'pr_items.material_name', $topSearch, GridFilterCriterion::OP_CONTAINS));
                });
            });

        $columns = new GridColumnMap([
            GridColumn::text(
                key: 'pr_number',
                sortable: true,
                sortUsing: static fn (Builder $q, string $dir) => $q->orderByRaw('('.self::PR_NUMBER_SQL.') '.($dir === 'desc' ? 'DESC' : 'ASC')),
                filterable: true,
                filterUsing: static fn (Builder $q, GridFilterCriterion $c) => GridEloquentFilters::applyRelatedText($q, 'purchaseRequisition', 'purchase_requisitions.pr_number', $c),
                searchable: true,
                searchUsing: static fn (Builder $q, string $term) => $q->whereHas('purchaseRequisition', static fn (Builder $pr) => GridQueryApplier::applyLike($pr, 'purchase_requisitions.pr_number', $term, GridFilterCriterion::OP_CONTAINS)),
            ),
            GridColumn::text(
                key: 'material',
                sortable: true,
                sortUsing: static fn (Builder $q, string $dir) => $q->orderByRaw('('.self::MATERIAL_NAME_SQL.') '.($dir === 'desc' ? 'DESC' : 'ASC')),
                filterable: true,
                filterUsing: static fn (Builder $q, GridFilterCriterion $c) => GridEloquentFilters::applyRelatedText($q, 'prItem', 'pr_items.material_name', $c),
                searchable: true,
                searchUsing: static fn (Builder $q, string $term) => $q->whereHas('prItem', static fn (Builder $item) => GridQueryApplier::applyLike($item, 'pr_items.material_name', $term, GridFilterCriterion::OP_CONTAINS)),
            ),
            GridColumn::text(
                key: 'supplier',
                sortable: true,
                sortUsing: static fn (Builder $q, string $dir) => $q->orderByRaw('('.self::SUPPLIER_NAME_SQL.') '.($dir === 'desc' ? 'DESC' : 'ASC')),
                filterable: true,
                filterUsing: static fn (Builder $q, GridFilterCriterion $c) => GridEloquentFilters::applyRelatedText($q, 'supplier', 'users.name', $c),
                searchable: true,
                searchUsing: static fn (Builder $q, string $term) => $q->whereHas('supplier', static fn (Builder $sup) => GridQueryApplier::applyLike($sup, 'users.name', $term, GridFilterCriterion::OP_CONTAINS)),
            ),
            GridColumn::number(
                key: 'qty',
                sortable: true,
                sortUsing: static fn (Builder $q, string $dir) => $q->orderByRaw('('.self::QTY_SQL.') '.($dir === 'desc' ? 'DESC' : 'ASC')),
                filterable: true,
                filterUsing: static fn (Builder $q, GridFilterCriterion $c) => GridEloquentFilters::applySubqueryNumeric($q, self::QTY_SQL, [], $c),
            ),
            GridColumn::number(
                key: 'weight',
                sortable: true,
                sortUsing: static fn (Builder $q, string $dir) => $q->orderByRaw('('.self::WEIGHT_SQL.') '.($dir === 'desc' ? 'DESC' : 'ASC')),
            ),
            GridColumn::number(
                key: 'unit_price',
                sortable: true,
                sortUsing: static fn (Builder $q, string $dir) => $q->orderByRaw('('.self::UNIT_PRICE_SQL.') '.($dir === 'desc' ? 'DESC' : 'ASC')),
                filterable: true,
                filterUsing: static fn (Builder $q, GridFilterCriterion $c) => GridEloquentFilters::applySubqueryNumeric($q, self::UNIT_PRICE_SQL, [], $c),
            ),
            GridColumn::number(
                key: 'amount',
                sortable: true,
                sortUsing: static fn (Builder $q, string $dir) => $q->orderByRaw('('.self::AMOUNT_SQL.') '.($dir === 'desc' ? 'DESC' : 'ASC')),
            ),
            GridColumn::text(
                key: 'logistics',
                sortable: true,
                sortUsing: static fn (Builder $q, string $dir) => $q->orderByRaw('('.self::LOGISTICS_SQL.') '.($dir === 'desc' ? 'DESC' : 'ASC')),
                filterable: true,
                filterUsing: static function (Builder $q, GridFilterCriterion $c): void {
                    self::applySubqueryText($q, self::LOGISTICS_SQL, $c);
                },
            ),
        ]);

        $page = GridQueryApplier::apply(
            query: $query,
            request: $gridRequest,
            columns: $columns,
            defaultOrder: static fn (Builder $q) => $q->orderBy('pr_item_awards.supplier_id')->orderBy('pr_item_awards.pr_id')->orderBy('pr_item_awards.pr_item_id'),
            tieBreaker: static fn (Builder $q) => $q->orderBy('pr_item_awards.id'),
        );

        $totals = $this->computeTotals($query, $gridRequest, $columns);

        $rows = [];
        foreach ($page->rows as $award) {
            $rows[] = $this->mapRow($award, $request, $orderQtyEnabled);
        }

        return ['page' => $page, 'rows' => $rows, 'totals' => $totals];
    }

    /**
     * @return array<string, mixed>
     */
    private function mapRow(PrItemAward $award, Request $request, bool $orderQtyEnabled): array
    {
        $pr = $award->purchaseRequisition;
        $prItem = $award->prItem;
        $quotation = $award->quotation;
        $qItem = $award->quotationItem;

        $currency = strtoupper((string) ($quotation?->currency ?? 'USD'));
        $quotationUrl = $quotation ? PortalPath::routePath('purchasing.quotations.show', $quotation, $request) : null;

        $requestedQty = (int) ($prItem?->quantity_value ?? 0);
        $offeredQty = (int) ($qItem?->fulfillment_quantity ?? $requestedQty);
        $weightExact = Money::normalize($qItem?->offered_total_weight ?? '0', 4);
        $unitPriceExact = Money::normalize($qItem?->price_per_kg ?? '0', 4);
        $amountExact = Money::normalize($qItem?->resolved_amount ?? '0', 2);

        $portCode = (string) ($pr?->port_of_discharge ?? '');
        $incotermCode = (string) ($pr?->incoterm ?? '');
        $portLabel = $portCode !== '' ? LogisticsTerms::portLabel($portCode) : '—';
        $incotermLabel = $incotermCode !== '' ? LogisticsTerms::incotermLabel($incotermCode) : '—';

        $specDifferent = ($qItem?->availability_comparison['specification']['code'] ?? null) === 'different';
        $specAccepted = $specDifferent && $qItem
            ? $award->isSpecAcceptanceCurrent($qItem->specificationSnapshot())
            : false;
        $orderQtyDefault = $award->ordered_qty !== null
            ? (int) $award->ordered_qty
            : min($requestedQty > 0 ? $requestedQty : $offeredQty, max(1, $offeredQty));

        $cells = [
            'pr_number' => GridCells::link(
                raw: (string) ($pr?->pr_number ?? '—'),
                href: $quotationUrl,
                formatted: (string) ($pr?->pr_number ?? '—'),
                subtitle: $quotationUrl ? __('purchasing.copy.view_quotation') : null,
            ),
            'material' => GridCells::text(
                raw: (string) ($prItem?->material_name ?? '—'),
                formatted: (string) ($prItem?->material_name ?? '—'),
                subtitle: $prItem?->dimension_label,
            ),
            'supplier' => GridCells::text(
                raw: (string) ($award->supplier?->name ?? '—'),
                formatted: (string) ($award->supplier?->name ?? '—'),
                subtitle: $currency,
            ),
            'qty' => GridCells::number(
                raw: $offeredQty,
                formatted: NumberFormat::grouped($offeredQty, 0),
                maxDecimals: 0,
            ),
            'weight' => GridCells::number(
                raw: $weightExact,
                formatted: NumberFormat::maxDecimals($weightExact).' kg',
                maxDecimals: 4,
                unit: 'kg',
            ),
            'unit_price' => GridCells::money(
                raw: $unitPriceExact,
                formatted: $currency.' '.$this->formatter->groupedDecimal($unitPriceExact),
                currency: $currency,
                scale: 4,
            ),
            'amount' => GridCells::money(
                raw: $amountExact,
                formatted: $currency.' '.$this->formatter->groupedDecimal($amountExact),
                currency: $currency,
                scale: 2,
            ),
            'logistics' => GridCells::text(
                raw: "{$portCode}|{$incotermCode}",
                formatted: $portLabel,
                subtitle: $incotermLabel,
            ),
        ];

        if ($orderQtyEnabled) {
            $materialName = (string) ($prItem?->material_name ?? '');
            $cells['order_qty'] = [
                'type' => 'order_qty',
                'raw' => (string) $orderQtyDefault,
                'formatted' => (string) $orderQtyDefault,
                'pr_item_id' => (int) $award->pr_item_id,
                'material' => $materialName,
                'requested' => $requestedQty,
                'offered' => max(1, $offeredQty),
                'value' => $orderQtyDefault,
                'aria_label' => __('procurement.ordered_quantity.order_qty_for', ['material' => $materialName]),
                'hint_template' => __('procurement.ordered_quantity.order_qty_hint', [
                    'requested' => $requestedQty,
                    'offered' => max(1, $offeredQty),
                    'delta' => '__DELTA__',
                ]),
                'spec_different' => $specDifferent,
                'spec_accepted' => $specAccepted,
                'accept_spec_label' => __('procurement.ordered_quantity.accept_spec'),
                'accept_spec_detail' => $specDifferent
                    ? __('procurement.ordered_quantity.accept_spec_detail', [
                        'requested' => $prItem?->dimension_label ?? '—',
                        'offered' => $qItem?->available_dimension_label ?? '—',
                    ])
                    : null,
            ];
        }

        return GridResponse::row(
            id: (string) $award->getRouteKey(),
            cells: $cells,
            actions: $quotationUrl !== null
                ? [
                    GridAction::make(
                        key: 'detail',
                        label: __('purchasing.copy.view_quotation'),
                        url: $quotationUrl,
                        primary: true,
                        icon: 'eye',
                    ),
                ]
                : [],
            selectable: true,
            extraMeta: [
                'pr_item_id' => (int) $award->pr_item_id,
                'logistics' => "{$portCode}|{$incotermCode}",
                'weight_raw' => $weightExact,
                'amount_raw' => $amountExact,
                'currency' => $currency,
                'order_qty_default' => $orderQtyDefault,
                'spec_different' => $specDifferent,
                'spec_accepted_default' => $specAccepted,
            ],
        );
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    private function computeTotals(Builder $baseQuery, GridRequest $gridRequest, GridColumnMap $columns): array
    {
        $filtered = GridQueryApplier::applySearchAndFilters($baseQuery, $gridRequest, $columns)['query'];
        $sumWeight = Money::zero(4);
        $sumAmount = Money::zero(2);
        $currencies = [];
        $hasRows = false;

        $filtered->setEagerLoads([])
            ->with(['quotation', 'quotationItem.prItem'])
            ->select(['pr_item_awards.id', 'pr_item_awards.quotation_id', 'pr_item_awards.quotation_item_id', 'pr_item_awards.pr_item_id'])
            ->reorder()
            ->chunkById(500, static function ($chunk) use (&$sumWeight, &$sumAmount, &$currencies, &$hasRows): void {
                foreach ($chunk as $award) {
                    $hasRows = true;
                    $curr = strtoupper((string) ($award->quotation?->currency ?? ''));
                    if ($curr !== '') {
                        $currencies[$curr] = true;
                    }
                    $sumWeight = Money::add($sumWeight, Money::normalize($award->quotationItem?->offered_total_weight ?? '0', 4), 4);
                    $sumAmount = Money::add($sumAmount, Money::normalize($award->quotationItem?->resolved_amount ?? '0', 2), 2);
                }
            }, 'pr_item_awards.id', 'id');

        if (! $hasRows) {
            return [];
        }

        $currencyList = array_keys($currencies);
        if (count($currencyList) === 1) {
            $onlyCurrency = $currencyList[0];
            $amountTotalCell = GridCells::money(
                raw: $sumAmount,
                formatted: $onlyCurrency.' '.$this->formatter->groupedDecimal($sumAmount),
                currency: $onlyCurrency,
                scale: 2,
            );
        } else {
            $amountTotalCell = GridCells::money(
                raw: null,
                formatted: __('table.totals.mixed_currencies'),
                unavailable: true,
            );
        }

        return [
            'pr_number' => GridCells::text(__('table.totals.label'), __('table.totals.label')),
            'weight' => GridCells::number($sumWeight, NumberFormat::maxDecimals($sumWeight).' kg', 4, 'kg'),
            'amount' => $amountTotalCell,
        ];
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
