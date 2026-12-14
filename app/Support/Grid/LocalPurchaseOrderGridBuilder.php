<?php

namespace App\Support\Grid;

use App\Models\LocalGoodsReceipt;
use App\Models\LocalPurchaseOrder;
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
use Illuminate\Validation\Rule;

/**
 * Shared server-side AG Grid builder for Local Purchase Order MMT workspaces:
 * - Finance & Purchasing Local Procurement (`local_procurement.purchase_orders`)
 * - Local Supplier Purchase Orders (`local_supplier.purchase_orders`, strict owner isolation)
 */
final class LocalPurchaseOrderGridBuilder
{
    public const PROFILE_INTERNAL = 'internal';

    public const PROFILE_LOCAL_SUPPLIER = 'local_supplier';

    private const SUPPLIER_NAME_SQL = "COALESCE(NULLIF((SELECT s.company_name FROM suppliers AS s WHERE s.user_id = local_purchase_orders.supplier_id LIMIT 1), ''), (SELECT u.name FROM users AS u WHERE u.id = local_purchase_orders.supplier_id LIMIT 1), '')";

    private const ACTIVE_GR_COUNT_SQL = 'SELECT COUNT(*) FROM local_goods_receipts AS lgr WHERE lgr.local_purchase_order_id = local_purchase_orders.id AND lgr.status != ?';

    /** @var list<string> */
    private const STATUSES = [
        LocalPurchaseOrder::STATUS_OPEN,
        LocalPurchaseOrder::STATUS_CLOSED,
        LocalPurchaseOrder::STATUS_CANCELLED,
    ];

    /** @var list<string> */
    private const SOURCES = [
        LocalPurchaseOrder::SOURCE_MANUAL,
        LocalPurchaseOrder::SOURCE_IMPORT,
    ];

    public function __construct(
        private readonly RegionalDisplayFormatter $formatter,
        private readonly UserPreferenceService $preferences,
    ) {}

    public function gridResponse(
        Request $request,
        string $profile,
        string $routePrefix,
        ?int $owner = null,
        bool $rememberWindow = false,
    ): GridResponse {
        $resolved = $this->execute(
            request: $request,
            profile: $profile,
            routePrefix: $routePrefix,
            owner: $owner,
            rememberWindow: $rememberWindow,
        );

        return new GridResponse(
            page: $resolved['page'],
            rows: $resolved['rows'],
            totals: $resolved['totals'],
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function ssrData(
        Request $request,
        string $profile,
        string $routePrefix,
        string $dataUrl,
        string $gridId,
        ?int $owner = null,
        bool $rememberWindow = false,
    ): array {
        $user = $request->user();
        $userPrefs = $user ? $this->preferences->for($user) : [];
        $pageSize = (int) ($userPrefs['page_size'] ?? GridRequest::DEFAULT_PAGE_SIZE);
        if (! in_array($pageSize, GridRequest::ALLOWED_PAGE_SIZES, true)) {
            $pageSize = GridRequest::DEFAULT_PAGE_SIZE;
        }

        $tableKey = $profile === self::PROFILE_LOCAL_SUPPLIER
            ? 'local_supplier.purchase_orders'
            : 'local_procurement.purchase_orders';
        $tableViewPayload = TableViewRegistry::ssrPayload($user, $tableKey, $request);

        $resolved = $this->execute(
            request: $request,
            profile: $profile,
            routePrefix: $routePrefix,
            owner: $owner,
            rememberWindow: $rememberWindow,
            defaultPerPage: $pageSize,
        );

        /** @var GridPageResult $page */
        $page = $resolved['page'];
        $purchaseOrders = new LengthAwarePaginator(
            items: $page->rows,
            total: $page->total,
            perPage: $page->request->perPage,
            currentPage: $page->request->page,
            options: [
                'path' => $request->url(),
                'query' => $request->query(),
            ],
        );

        $initialFilters = [];
        if ($request->filled('status')) {
            $initialFilters['status'] = [
                'op' => GridFilterCriterion::OP_EQ,
                'val' => $request->string('status')->toString(),
            ];
        }
        if ($request->filled('date_from') || $request->filled('date_to')) {
            $dateFrom = $request->string('date_from')->toString();
            $dateTo = $request->string('date_to')->toString();
            $initialFilters['po_date'] = match (true) {
                $dateFrom !== '' && $dateTo !== '' => ['op' => GridFilterCriterion::OP_BETWEEN, 'val' => $dateFrom, 'val_to' => $dateTo],
                $dateFrom !== '' => ['op' => GridFilterCriterion::OP_GTE, 'val' => $dateFrom],
                default => ['op' => GridFilterCriterion::OP_LTE, 'val' => $dateTo],
            };
        }

        $scopeChips = [];
        $selectedSupplier = $resolved['selectedSupplier'] ?? null;
        if ($profile !== self::PROFILE_LOCAL_SUPPLIER && $selectedSupplier instanceof User) {
            $scopeChips[] = [
                'name' => 'supplier_id',
                'value' => (string) $selectedSupplier->hash,
                'label' => __('local_invoice.labels.supplier'),
                'valueLabel' => (string) ($selectedSupplier->supplier?->company_name ?: $selectedSupplier->name),
            ];
        }

        return [
            'purchaseOrders' => $purchaseOrders,
            'gridId' => $gridId,
            'gridTableKey' => $tableKey,
            'gridDataUrl' => $dataUrl,
            'gridColumns' => $this->columnDefinitions($profile),
            'gridInitialRows' => $resolved['rows'],
            'gridInitialPagination' => $page->pagination(),
            'gridInitialTotals' => $resolved['totals'],
            'gridPageSize' => $pageSize,
            'tableViewPayload' => $tableViewPayload,
            'initialSearch' => GridRequest::queryString($request, 'q'),
            'initialFilters' => $initialFilters,
            'scopeChips' => $scopeChips,
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function columnDefinitions(string $profile): array
    {
        $statusOptions = array_map(
            static fn (string $st): array => [
                'value' => $st,
                'label' => StatusHelper::localFinanceLabel($st),
            ],
            self::STATUSES,
        );

        $isSupplier = $profile === self::PROFILE_LOCAL_SUPPLIER;

        $columns = [
            [
                'field' => 'po_number',
                'headerName' => __('local_invoice.receipt.po_number'),
                'type' => 'link',
                'filter' => 'text',
                'sortable' => true,
                'pinned' => 'left',
                'lockPinned' => true,
                'lockVisible' => true,
                'width' => $isSupplier ? 185 : 210,
                'minWidth' => 155,
            ],
            [
                'field' => 'pr_number',
                'headerName' => __('local_procurement.pr.label'),
                'type' => 'text',
                'filter' => 'text',
                'sortable' => true,
                'width' => 170,
                'minWidth' => 135,
            ],
        ];

        if (! $isSupplier) {
            $columns[] = [
                'field' => 'supplier_name',
                'headerName' => __('local_invoice.labels.supplier'),
                'type' => 'text',
                'filter' => 'text',
                'sortable' => true,
                'width' => 220,
                'minWidth' => 165,
            ];
        }

        $columns[] = [
            'field' => 'po_date',
            'headerName' => __('local_procurement.labels.po_date'),
            'type' => 'date',
            'filter' => 'date',
            'sortable' => true,
            'width' => 135,
            'minWidth' => 115,
        ];
        $columns[] = [
            'field' => 'total_amount',
            'headerName' => $isSupplier ? __('local_procurement.review.ceiling') : __('local_procurement.register.po_value'),
            'type' => 'money',
            'filter' => 'number',
            'sortable' => true,
            'align' => 'right',
            'width' => 175,
            'minWidth' => 145,
        ];
        $columns[] = [
            'field' => 'active_gr_count',
            'headerName' => $isSupplier ? __('local_procurement.review.gr_actual') : __('local_procurement.register.gr_actual'),
            'type' => 'number',
            'filter' => 'number',
            'sortable' => true,
            'align' => 'right',
            'width' => 135,
            'minWidth' => 115,
        ];
        $columns[] = [
            'field' => 'status',
            'headerName' => __('local_invoice.labels.status'),
            'type' => 'status',
            'filter' => 'select',
            'filterOptions' => $statusOptions,
            'sortable' => true,
            'width' => 135,
            'minWidth' => 115,
        ];

        if ($isSupplier) {
            $columns[] = [
                'field' => 'po_document',
                'headerName' => __('local_procurement.labels.po_document'),
                'type' => 'link',
                'filter' => 'select',
                'filterOptions' => [
                    ['value' => 'has_doc', 'label' => 'PDF'],
                    ['value' => 'missing_doc', 'label' => __('local_procurement.gr_documents.empty')],
                ],
                'sortable' => false,
                'width' => 135,
                'minWidth' => 115,
            ];
        } else {
            $columns[] = [
                'field' => 'source',
                'headerName' => __('local_invoice.labels.source'),
                'type' => 'status',
                'filter' => 'select',
                'filterOptions' => [
                    ['value' => LocalPurchaseOrder::SOURCE_MANUAL, 'label' => __('local_procurement.sources.manual')],
                    ['value' => LocalPurchaseOrder::SOURCE_IMPORT, 'label' => __('local_procurement.sources.import')],
                ],
                'sortable' => true,
                'width' => 130,
                'minWidth' => 110,
            ];
        }

        $columns[] = [
            'field' => 'actions',
            'headerName' => __('common.table.action'),
            'type' => 'actions',
            'sortable' => false,
            'filter' => false,
            'pinned' => 'right',
            'lockPinned' => true,
            'lockVisible' => true,
            'width' => 145,
            'minWidth' => 120,
            'align' => 'right',
        ];

        return $columns;
    }

    /**
     * @return array{page: GridPageResult, rows: list<array<string, mixed>>, totals: array<string, array<string, mixed>>, selectedSupplier: ?User}
     */
    private function execute(
        Request $request,
        string $profile,
        string $routePrefix,
        ?int $owner,
        bool $rememberWindow,
        ?int $defaultPerPage = null,
    ): array {
        $isSupplier = $profile === self::PROFILE_LOCAL_SUPPLIER;

        $request->validate([
            'q' => ['nullable', 'string', 'max:200'],
            'status' => ['nullable', 'string', Rule::in(self::STATUSES)],
            'date_from' => ['nullable', 'date_format:Y-m-d'],
            'date_to' => ['nullable', 'date_format:Y-m-d'],
        ]);

        $supplierFilter = null;
        if ($isSupplier) {
            $effectiveOwner = $owner ?? ($request->user() ? (int) $request->user()->id : null);
            abort_unless($effectiveOwner !== null && $effectiveOwner > 0, 403);
        } else {
            $effectiveOwner = null;
            $supplierFilter = $this->resolveSupplierFilter($request->query('supplier_id'));
            $supplierFilter?->loadMissing('supplier');
        }

        $gridRequest = GridRequest::fromHttpRequest($request, $defaultPerPage);

        $baseQuery = LocalPurchaseOrder::query()
            ->when($isSupplier, static fn (Builder $q) => $q->where('local_purchase_orders.supplier_id', $effectiveOwner))
            ->when(! $isSupplier && $supplierFilter !== null, static fn (Builder $q) => $q->where('local_purchase_orders.supplier_id', $supplierFilter->id));

        if ($request->filled('status')) {
            $baseQuery->where('local_purchase_orders.status', $request->string('status')->toString());
        }
        if ($request->filled('date_from')) {
            $baseQuery->where('local_purchase_orders.po_date', '>=', $request->string('date_from')->toString());
        }
        if ($request->filled('date_to')) {
            $baseQuery->where('local_purchase_orders.po_date', '<=', $request->string('date_to')->toString());
        }

        $topQ = GridRequest::queryString($request, 'q');
        $gridSearch = trim($gridRequest->search);
        if ($topQ !== '') {
            self::applyPoSearchGroup($baseQuery, $topQ);
        }
        if ($gridSearch !== '' && $gridSearch !== $topQ) {
            self::applyPoSearchGroup($baseQuery, $gridSearch);
        }

        $pageQuery = (clone $baseQuery)
            ->with($isSupplier ? ['latestPoAttachment'] : ['supplier.supplier', 'latestPoAttachment'])
            ->withCount([
                'goodsReceipts as active_gr_count' => static fn (Builder $q) => $q->where('status', '!=', LocalGoodsReceipt::STATUS_CANCELLED),
            ]);

        $columnMap = $this->columnMap($isSupplier);

        $page = GridQueryApplier::apply(
            query: $pageQuery,
            request: $gridRequest,
            columns: $columnMap,
            defaultOrder: static function (Builder $q): void {
                $q->orderByDesc('local_purchase_orders.po_date')
                    ->orderByDesc('local_purchase_orders.id');
            },
            tieBreaker: static function (Builder $q): void {
                $q->orderByDesc('local_purchase_orders.id');
            },
        );

        $totals = $page->total > 0
            ? $this->computeFilteredTotals($baseQuery, $gridRequest, $columnMap)
            : [];

        $rows = $page->rows
            ->map(fn (LocalPurchaseOrder $po): array => $this->mapRow($po, $request, $routePrefix, $isSupplier))
            ->values()
            ->all();

        if ($rememberWindow) {
            PurchasingNavigation::rememberRecordWindow(
                $routePrefix.'.index',
                array_map(static fn (array $row): string => $row['id'], $rows),
            );
        }

        return [
            'page' => $page,
            'rows' => $rows,
            'totals' => $totals,
            'selectedSupplier' => $supplierFilter,
        ];
    }

    private function resolveSupplierFilter(mixed $value): ?User
    {
        if ($value === null || $value === '') {
            return null;
        }
        abort_unless(is_string($value) && ! ctype_digit(trim($value)), 404);
        $supplier = (new User)->resolveRouteBinding(trim($value));
        abort_unless($supplier instanceof User && $supplier->isLocalEligible(), 404);

        return $supplier;
    }

    private static function applyPoSearchGroup(Builder $query, string $term): void
    {
        $query->where(static function (Builder $group) use ($term): void {
            GridQueryApplier::applyLike($group, 'local_purchase_orders.po_number', $term, GridFilterCriterion::OP_CONTAINS, false, 'and');
            GridQueryApplier::applyLike($group, 'local_purchase_orders.pr_number', $term, GridFilterCriterion::OP_CONTAINS, false, 'or');
        });
    }

    private function columnMap(bool $isSupplier): GridColumnMap
    {
        $cols = [
            GridColumn::text('po_number', 'local_purchase_orders.po_number', sortable: true, filterable: true),
            GridColumn::text('pr_number', 'local_purchase_orders.pr_number', sortable: true, filterable: true),
            GridColumn::date('po_date', 'local_purchase_orders.po_date', sortable: true, filterable: true),
            GridColumn::number('total_amount', 'local_purchase_orders.total_amount', sortable: true, filterable: true),
            GridColumn::number(
                key: 'active_gr_count',
                sortable: true,
                sortUsing: static function (Builder $q, string $dir): void {
                    $direction = strtolower($dir) === 'asc' ? 'asc' : 'desc';
                    $q->orderBy('active_gr_count', $direction);
                },
                filterable: true,
                filterUsing: static function (Builder $q, GridFilterCriterion $criterion): void {
                    GridEloquentFilters::applySubqueryNumeric(
                        $q,
                        self::ACTIVE_GR_COUNT_SQL,
                        [LocalGoodsReceipt::STATUS_CANCELLED],
                        $criterion,
                    );
                },
            ),
            GridColumn::enum('status', 'local_purchase_orders.status', self::STATUSES, sortable: true, filterable: true),
        ];

        if ($isSupplier) {
            $cols[] = GridColumn::enum(
                key: 'po_document',
                allowedValues: ['has_doc', 'missing_doc'],
                sortable: false,
                filterable: true,
                filterUsing: static function (Builder $q, GridFilterCriterion $criterion): void {
                    $expr = "CASE WHEN EXISTS (SELECT 1 FROM attachments AS att WHERE att.attachable_type = ? AND att.attachable_id = local_purchase_orders.id) THEN 'has_doc' ELSE 'missing_doc' END";
                    GridEloquentFilters::applySubqueryEnum($q, $expr, $criterion, [LocalPurchaseOrder::class]);
                },
            );
        } else {
            $cols[] = GridColumn::text(
                key: 'supplier_name',
                sortable: true,
                sortUsing: static function (Builder $q, string $dir): void {
                    $direction = strtolower($dir) === 'asc' ? 'ASC' : 'DESC';
                    $q->orderByRaw('('.self::SUPPLIER_NAME_SQL.") {$direction}");
                },
                filterable: true,
                filterUsing: static function (Builder $q, GridFilterCriterion $criterion): void {
                    LocalInvoiceGridBuilder::applyExpressionTextFilter($q, self::SUPPLIER_NAME_SQL, $criterion);
                },
            );
            $cols[] = GridColumn::enum('source', 'local_purchase_orders.source', self::SOURCES, sortable: true, filterable: true);
        }

        return GridColumnMap::make($cols);
    }

    /**
     * @return array<string, mixed>
     */
    private function mapRow(
        LocalPurchaseOrder $po,
        Request $request,
        string $routePrefix,
        bool $isSupplier,
    ): array {
        $detailUrl = PortalPath::routePath($routePrefix.'.show', $po, $request);
        $latestDoc = $po->latestPoAttachment;
        $docUrl = $latestDoc ? PortalPath::routePath('attachments.show', $latestDoc, $request) : null;

        $normalizedAmount = Money::normalize($po->total_amount ?? '0', 2);
        $grCount = (int) ($po->active_gr_count ?? 0);

        $poBadges = [];
        if (! $isSupplier && $latestDoc !== null) {
            $poBadges[] = [
                'label' => 'PDF',
                'tone' => 'info',
                'icon' => 'file-text',
            ];
        }

        $cells = [
            'po_number' => GridCells::link(
                raw: (string) $po->po_number,
                href: $detailUrl,
                formatted: (string) $po->po_number,
                badges: $poBadges,
            ),
            'pr_number' => GridCells::text(
                raw: filled($po->pr_number) ? (string) $po->pr_number : null,
                formatted: filled($po->pr_number) ? (string) $po->pr_number : __('local_procurement.pr.empty'),
            ),
        ];

        if (! $isSupplier) {
            $supplierName = $po->supplier?->supplier?->company_name ?: ($po->supplier?->name ?? '—');
            $vendorCategory = StatusHelper::vendorCategoryLabel(
                $po->supplier?->supplier?->vendor_category
                    ?: $po->supplier?->supplier?->category
                    ?: __('local_invoice.labels.supplier')
            );
            $cells['supplier_name'] = GridCells::text(
                raw: $supplierName,
                formatted: $supplierName,
                subtitle: $vendorCategory,
            );
        }

        $cells['po_date'] = GridCells::date(
            raw: $po->po_date?->toDateString(),
            formatted: $this->formatter->date($po->po_date, 'human') ?? '—',
        );
        $cells['total_amount'] = GridCells::money(
            raw: $normalizedAmount,
            formatted: 'Rp '.$this->formatter->money($normalizedAmount, 2, 'indonesian'),
            currency: 'IDR',
            scale: 2,
        );
        $cells['active_gr_count'] = GridCells::number(
            raw: $grCount,
            formatted: $grCount.' GR',
            maxDecimals: 0,
            subtitle: $isSupplier
                ? __('local_procurement.review.gr_count', ['count' => $grCount])
                : __('local_procurement.register.gr_files', ['count' => $grCount]),
        );
        $cells['status'] = GridCells::status(
            raw: (string) $po->status,
            label: StatusHelper::localFinanceLabel((string) $po->status),
            tone: StatusHelper::localFinanceTone((string) $po->status),
        );

        if ($isSupplier) {
            $cells['po_document'] = $latestDoc !== null && $docUrl !== null
                ? GridCells::link(
                    raw: $latestDoc->file_name,
                    href: $docUrl,
                    formatted: 'PDF',
                    tooltip: __('local_procurement.actions.view_po').' — '.$po->po_number,
                    target: '_blank',
                )
                : GridCells::text(null, __('local_invoice.empty.not_uploaded'));
        } else {
            $sourceCode = strtoupper((string) ($po->source ?: LocalPurchaseOrder::SOURCE_MANUAL));
            $cells['source'] = GridCells::status(
                raw: $sourceCode,
                label: __('local_procurement.sources.'.strtolower($sourceCode)),
                tone: $sourceCode === LocalPurchaseOrder::SOURCE_IMPORT ? 'info' : 'neutral',
            );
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

        if (! $isSupplier && $latestDoc !== null && $docUrl !== null) {
            $actions[] = GridAction::make(
                key: 'view_po_pdf',
                label: __('local_procurement.actions.view_po'),
                url: $docUrl,
                icon: 'file-text',
                target: '_blank',
            );
        }

        return GridResponse::row(
            id: (string) $po->getRouteKey(),
            cells: $cells,
            actions: $actions,
            mmtUrl: PortalPath::routePath($routePrefix.'.satellite', $po, $request),
            mmtRef: (string) $po->po_number,
            smartPanelUrl: PortalPath::routePath('context-panel.show', [
                'entityType' => 'local-po',
                'hash' => $po->getRouteKey(),
            ], $request),
        );
    }

    /**
     * Compute exact BCMath IDR total across the filtered purchase orders.
     *
     * @return array<string, array<string, mixed>>
     */
    private function computeFilteredTotals(
        Builder $baseQuery,
        GridRequest $gridRequest,
        GridColumnMap $columnMap,
    ): array {
        $filtered = GridQueryApplier::applySearchAndFilters(
            (clone $baseQuery)->setEagerLoads([]),
            $gridRequest,
            $columnMap,
        )['query'];

        $totalAmount = Money::ZERO;
        $filtered
            ->reorder()
            ->select(['local_purchase_orders.id', 'local_purchase_orders.total_amount'])
            ->chunkById(1000, static function ($rows) use (&$totalAmount): void {
                foreach ($rows as $row) {
                    $totalAmount = Money::add($totalAmount, $row->total_amount ?? '0', 2);
                }
            }, 'local_purchase_orders.id', 'id');

        return [
            'po_number' => GridCells::text(
                __('table.totals.filtered_total'),
                __('table.totals.filtered_total'),
            ),
            'total_amount' => GridCells::money(
                raw: $totalAmount,
                formatted: 'Rp '.$this->formatter->money($totalAmount, 2, 'indonesian'),
                currency: 'IDR',
                scale: 2,
            ),
        ];
    }
}
