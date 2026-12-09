<?php

namespace App\Support\Grid;

use App\Models\PoItemProgressUpdate;
use App\Models\PurchaseOrder;
use App\Models\User;
use App\Services\Procurement\OutstandingMaterialQueryService;
use App\Services\RegionalDisplayFormatter;
use App\Services\UserPreferenceService;
use App\Support\HashidCodec;
use App\Support\PortalPath;
use App\Support\StatusHelper;
use Carbon\CarbonInterface;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;

/**
 * Shared server-side AG Grid builder for Outstanding Materials:
 * - Purchasing (`purchasing.outstanding_materials`)
 * - Import Supplier (`supplier.outstanding_materials`, STRICT supplier_id isolation & NO supplier column)
 */
final class OutstandingMaterialGridBuilder
{
    public const TABLE_KEY_PURCHASING = 'purchasing.outstanding_materials';

    public const TABLE_KEY_SUPPLIER = 'supplier.outstanding_materials';

    /** @var list<string> */
    public const ALLOWED_STATUSES = [
        OutstandingMaterialQueryService::STATUS_OVERDUE,
        OutstandingMaterialQueryService::STATUS_ON_SHIPMENT,
        OutstandingMaterialQueryService::STATUS_WAITING_QC,
        OutstandingMaterialQueryService::STATUS_CLAIM_NEEDED,
        PoItemProgressUpdate::STATUS_ORDER_CONFIRMED,
        PoItemProgressUpdate::STATUS_MATERIAL_PREPARATION,
        PoItemProgressUpdate::STATUS_ON_PRODUCTION,
        PoItemProgressUpdate::STATUS_READY_TO_SHIP,
    ];

    public function __construct(
        private readonly OutstandingMaterialQueryService $queryService,
        private readonly RegionalDisplayFormatter $formatter,
        private readonly UserPreferenceService $preferences,
    ) {}

    /**
     * @return list<array<string, mixed>>
     */
    public function columnDefinitions(bool $isSupplier): array
    {
        $statusOptions = [];
        foreach ($this->queryService->statusOptions() as $key => $label) {
            $statusOptions[] = ['value' => $key, 'label' => $label];
        }

        $columns = [
            ['field' => 'po_number', 'headerName' => __('purchasing.outstanding_materials.col_po'), 'type' => 'link', 'filter' => 'text', 'sortable' => true, 'pinned' => 'left', 'lockPinned' => true, 'lockVisible' => true, 'width' => 175, 'minWidth' => 145],
            ['field' => 'invoice_reference', 'headerName' => __('purchasing.outstanding_materials.col_invoice_reference'), 'type' => 'text', 'filter' => 'text', 'sortable' => true, 'width' => 195, 'minWidth' => 155],
        ];

        if (! $isSupplier) {
            $columns[] = ['field' => 'supplier_name', 'headerName' => __('purchasing.outstanding_materials.col_supplier'), 'type' => 'text', 'filter' => 'text', 'sortable' => true, 'width' => 200, 'minWidth' => 155];
        }

        return [
            ...$columns,
            ['field' => 'material_name', 'headerName' => __('purchasing.outstanding_materials.col_material'), 'type' => 'text', 'filter' => 'text', 'sortable' => true, 'width' => 210, 'minWidth' => 165],
            ['field' => 'dimension', 'headerName' => __('purchasing.outstanding_materials.col_dimension'), 'type' => 'text', 'filter' => 'text', 'sortable' => true, 'width' => 145, 'minWidth' => 120],
            ['field' => 'status', 'headerName' => __('purchasing.outstanding_materials.col_status'), 'type' => 'status', 'filter' => 'select', 'filterOptions' => $statusOptions, 'sortable' => true, 'width' => 175, 'minWidth' => 145],
            ['field' => 'port_of_loading', 'headerName' => __('purchasing.outstanding_materials.col_port_of_loading'), 'type' => 'text', 'filter' => 'text', 'sortable' => true, 'width' => 170, 'minWidth' => 135],
            ['field' => 'port_of_discharge', 'headerName' => __('purchasing.outstanding_materials.col_port_of_discharge'), 'type' => 'text', 'filter' => 'text', 'sortable' => true, 'width' => 175, 'minWidth' => 140],
            ['field' => 'estimated_arrival', 'headerName' => __('purchasing.outstanding_materials.col_est_arrival'), 'type' => 'date', 'filter' => 'date', 'sortable' => true, 'width' => 145, 'minWidth' => 125],
            ['field' => 'actual_arrival', 'headerName' => __('purchasing.outstanding_materials.col_actual_arrival'), 'type' => 'date', 'filter' => 'date', 'sortable' => true, 'width' => 145, 'minWidth' => 125],
            ['field' => 'actions', 'headerName' => __('common.table.action'), 'type' => 'actions', 'sortable' => false, 'filter' => false, 'pinned' => 'right', 'lockPinned' => true, 'lockVisible' => true, 'width' => 115, 'minWidth' => 95, 'align' => 'right'],
        ];
    }

    public function gridResponse(Request $request, bool $isSupplier): GridResponse
    {
        $resolved = $this->execute($request, $isSupplier);

        return new GridResponse(page: $resolved['page'], rows: $resolved['rows']);
    }

    /**
     * @return array<string, mixed>
     */
    public function ssrPayload(Request $request, bool $isSupplier): array
    {
        $pageSize = $this->resolvedPageSize($request);
        $tableKey = $isSupplier ? self::TABLE_KEY_SUPPLIER : self::TABLE_KEY_PURCHASING;
        $resolved = $this->execute($request, $isSupplier, $pageSize);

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
            'rows' => $paginator,
            'selectedSupplier' => $resolved['selectedSupplier'],
            'gridColumns' => $this->columnDefinitions($isSupplier),
            'gridInitialRows' => $resolved['rows'],
            'gridInitialPagination' => $page->pagination(),
            'gridPageSize' => $pageSize,
            'tableViewPayload' => TableViewRegistry::ssrPayload($request->user(), $tableKey, $request),
        ];
    }

    /**
     * @return array{page: GridPageResult, rows: list<array<string, mixed>>, selectedSupplier: ?User}
     */
    private function execute(Request $request, bool $isSupplier, ?int $defaultPerPage = null): array
    {
        $gridRequest = GridRequest::fromHttpRequest($request, $defaultPerPage);
        $actor = $request->user();
        $scopedSupplier = $isSupplier ? $actor : null;

        $selectedSupplier = null;
        $supplierFilterId = null;
        if (! $isSupplier) {
            $rawSupplier = $request->query('supplier_id');
            if ($rawSupplier !== null && $rawSupplier !== '') {
                abort_unless(is_string($rawSupplier) && ! ctype_digit($rawSupplier), 404);
                $supplier = (new User)->resolveRouteBinding($rawSupplier);
                abort_unless($supplier instanceof User && $supplier->role === 'supplier', 404);
                $selectedSupplier = $supplier;
                $supplierFilterId = (int) $supplier->id;
            }
        }

        $rawStatus = $request->query('status');
        $statusFilter = is_string($rawStatus) && in_array($rawStatus, self::ALLOWED_STATUSES, true) ? $rawStatus : null;

        // Global search is supported via `search` (AG Grid / filter bar) or `q`.
        $globalSearch = $gridRequest->search !== ''
            ? $gridRequest->search
            : GridRequest::queryString($request, 'q');

        $allRows = $this->queryService->collectAll($scopedSupplier, [
            'search' => $globalSearch !== '' ? $globalSearch : null,
            'status' => $statusFilter,
            'supplier_id' => $supplierFilterId,
        ]);

        // Apply allowlisted QBE filters in memory (same operators as GridQueryApplier).
        $allowedFilterKeys = $this->allowedFilterKeys($isSupplier);
        $appliedFilters = [];
        foreach ($gridRequest->filters as $key => $criterion) {
            if (! in_array($key, $allowedFilterKeys, true)) {
                continue;
            }
            $appliedFilters[$key] = $criterion;
            $allRows = $allRows->filter(fn (array $row): bool => $this->matchesCriterion($row, $key, $criterion));
        }

        // Apply allowlisted multi-sort (max 3).
        $allowedSortKeys = $this->allowedSortKeys($isSupplier);
        $appliedSort = [];
        foreach ($gridRequest->sort as $sortSpec) {
            if (in_array($sortSpec['col'], $allowedSortKeys, true)) {
                $appliedSort[] = $sortSpec;
            }
        }

        $sorted = $allRows->values();
        if ($appliedSort !== []) {
            $items = $sorted->all();
            usort($items, function (array $a, array $b) use ($appliedSort): int {
                foreach ($appliedSort as $spec) {
                    $cmp = $this->compareField($a, $b, $spec['col']);
                    if ($cmp !== 0) {
                        return $spec['dir'] === 'desc' ? -$cmp : $cmp;
                    }
                }

                return 0;
            });
            $sorted = new Collection($items);
        }

        $total = $sorted->count();
        $offset = $gridRequest->offset();
        $limit = $gridRequest->limit();
        $slice = $total > 0 && $offset < $total
            ? $sorted->slice($offset, $limit)->values()
            : new Collection;

        $page = new GridPageResult(
            rows: $slice,
            total: $total,
            request: $gridRequest,
            appliedSort: $appliedSort,
            appliedFilters: $appliedFilters,
        );

        $poShowRoute = $isSupplier ? 'supplier.purchase-orders.show' : 'purchasing.purchase-orders.show';
        $mappedRows = [];
        foreach ($slice as $index => $row) {
            $mappedRows[] = $this->mapRow($row, $isSupplier, $poShowRoute, $request, $offset + $index);
        }

        return ['page' => $page, 'rows' => $mappedRows, 'selectedSupplier' => $selectedSupplier];
    }

    /**
     * @param  array<string, mixed>  $row
     * @return array<string, mixed>
     */
    private function mapRow(
        array $row,
        bool $isSupplier,
        string $poShowRoute,
        Request $request,
        int $fallbackIndex,
    ): array {
        /** @var PurchaseOrder $po */
        $po = $row['po'];
        $poUrl = PortalPath::routePath($poShowRoute, $po, $request);
        $qItemId = (int) ($row['quotation_item_id'] ?? $fallbackIndex);
        $rowId = HashidCodec::encode((int) $po->id).':'.$qItemId;

        $invoiceRefs = is_array($row['invoice_references'] ?? null) ? $row['invoice_references'] : [];
        $invoiceNumbers = [];
        $supplierRefs = [];
        foreach ($invoiceRefs as $entry) {
            if (! empty($entry['invoice_number'])) {
                $invoiceNumbers[] = (string) $entry['invoice_number'];
            }
            if (! empty($entry['supplier_reference'])) {
                $supplierRefs[] = __('purchasing.outstanding_materials.ref_prefix').' '.(string) $entry['supplier_reference'];
            }
        }
        $invoicePrimary = $invoiceNumbers !== [] ? implode(', ', $invoiceNumbers) : ($supplierRefs !== [] ? array_shift($supplierRefs) : '—');
        $invoiceSubtitle = $supplierRefs !== [] ? implode(' · ', $supplierRefs) : null;

        $badges = [];
        if (! empty($row['is_overdue'])) {
            $badges[] = [
                'label' => StatusHelper::poLabel('overdue'),
                'tone' => 'error',
            ];
        }

        /** @var CarbonInterface|null $estArrival */
        $estArrival = $row['estimated_arrival'] ?? null;
        /** @var CarbonInterface|null $actualArrival */
        $actualArrival = $row['actual_arrival'] ?? null;

        $cells = [
            'po_number' => GridCells::link((string) $row['po_number'], $poUrl, (string) $row['po_number']),
            'invoice_reference' => GridCells::text(
                raw: $invoicePrimary !== '—' ? $invoicePrimary : null,
                formatted: $invoicePrimary,
                subtitle: $invoiceSubtitle,
            ),
        ];

        // Strictly exclude supplier_name from supplier-scoped responses.
        if (! $isSupplier) {
            $supplierName = (string) ($row['supplier_name'] ?? '—');
            $cells['supplier_name'] = GridCells::text($supplierName, $supplierName);
        }

        $cells['material_name'] = GridCells::text((string) ($row['material_name'] ?? '—'), (string) ($row['material_name'] ?? '—'));
        $cells['dimension'] = GridCells::text((string) ($row['dimension'] ?: '—'), (string) ($row['dimension'] ?: '—'));
        $cells['status'] = GridCells::status(
            raw: (string) ($row['status_key'] ?? ''),
            label: (string) ($row['status_label'] ?? '—'),
            tone: $this->safeTone((string) ($row['status_tone'] ?? 'neutral')),
            badges: $badges,
        );
        $cells['port_of_loading'] = GridCells::text((string) ($row['port_of_loading'] ?: '—'), (string) ($row['port_of_loading'] ?: '—'));
        $cells['port_of_discharge'] = GridCells::text((string) ($row['port_of_discharge'] ?: '—'), (string) ($row['port_of_discharge'] ?: '—'));
        $cells['estimated_arrival'] = GridCells::date(
            raw: $estArrival,
            formatted: $estArrival ? ($this->formatter->date($estArrival, 'human') ?? '—') : '—',
        );
        $cells['actual_arrival'] = GridCells::date(
            raw: $actualArrival,
            formatted: $actualArrival ? ($this->formatter->date($actualArrival, 'human') ?? '—') : '—',
        );

        return GridResponse::row(
            id: $rowId,
            cells: $cells,
            actions: [
                GridAction::make(
                    key: 'detail',
                    label: __('common.actions.details'),
                    url: $poUrl,
                    primary: true,
                    icon: 'eye',
                ),
            ],
        );
    }

    /**
     * @return list<string>
     */
    private function allowedFilterKeys(bool $isSupplier): array
    {
        $keys = ['po_number', 'invoice_reference', 'material_name', 'dimension', 'status', 'port_of_loading', 'port_of_discharge', 'estimated_arrival', 'actual_arrival'];
        if (! $isSupplier) {
            $keys[] = 'supplier_name';
        }

        return $keys;
    }

    /**
     * @return list<string>
     */
    private function allowedSortKeys(bool $isSupplier): array
    {
        return $this->allowedFilterKeys($isSupplier);
    }

    /**
     * @param  array<string, mixed>  $row
     */
    private function matchesCriterion(array $row, string $key, GridFilterCriterion $criterion): bool
    {
        if ($key === 'status') {
            $values = $criterion->op === GridFilterCriterion::OP_IN
                ? $criterion->values
                : ($criterion->val !== null ? [$criterion->val] : []);
            if ($values === []) {
                return true;
            }
            $matches = false;
            foreach ($values as $v) {
                if ($v === OutstandingMaterialQueryService::STATUS_OVERDUE && ! empty($row['is_overdue'])) {
                    $matches = true;
                    break;
                }
                if ((string) ($row['status_key'] ?? '') === $v) {
                    $matches = true;
                    break;
                }
            }

            return $criterion->op === GridFilterCriterion::OP_NEQ ? ! $matches : $matches;
        }

        if ($key === 'estimated_arrival' || $key === 'actual_arrival') {
            /** @var CarbonInterface|null $dt */
            $dt = $row[$key] ?? null;
            $dateStr = $dt?->format('Y-m-d');

            return $this->matchDate($dateStr, $criterion);
        }

        $haystack = $this->extractTextValue($row, $key);

        return $this->matchText($haystack, $criterion);
    }

    /**
     * @param  array<string, mixed>  $row
     */
    private function extractTextValue(array $row, string $key): string
    {
        return match ($key) {
            'invoice_reference' => trim((string) ($row['invoice_reference_search'] ?? '')),
            default => trim((string) ($row[$key] ?? '')),
        };
    }

    private function matchText(string $value, GridFilterCriterion $criterion): bool
    {
        $op = $criterion->op;
        if ($op === GridFilterCriterion::OP_EMPTY) {
            return $value === '' || $value === '-';
        }
        if ($op === GridFilterCriterion::OP_NOT_EMPTY) {
            return $value !== '' && $value !== '-';
        }
        $needle = mb_strtolower(trim((string) ($criterion->val ?? '')));
        if ($needle === '') {
            return true;
        }
        $lower = mb_strtolower($value);

        return match ($op) {
            GridFilterCriterion::OP_EQ => $lower === $needle,
            GridFilterCriterion::OP_NEQ => $lower !== $needle,
            GridFilterCriterion::OP_STARTS => str_starts_with($lower, $needle),
            GridFilterCriterion::OP_ENDS => str_ends_with($lower, $needle),
            GridFilterCriterion::OP_NOT_CONTAINS => ! str_contains($lower, $needle),
            default => str_contains($lower, $needle),
        };
    }

    private function matchDate(?string $dateStr, GridFilterCriterion $criterion): bool
    {
        $op = $criterion->op;
        if ($op === GridFilterCriterion::OP_EMPTY) {
            return $dateStr === null;
        }
        if ($op === GridFilterCriterion::OP_NOT_EMPTY) {
            return $dateStr !== null;
        }
        if ($dateStr === null) {
            return false;
        }

        return match ($op) {
            GridFilterCriterion::OP_EQ => $criterion->val !== null && $dateStr === $criterion->val,
            GridFilterCriterion::OP_NEQ => $criterion->val !== null && $dateStr !== $criterion->val,
            GridFilterCriterion::OP_LT => $criterion->val !== null && $dateStr < $criterion->val,
            GridFilterCriterion::OP_LTE => $criterion->val !== null && $dateStr <= $criterion->val,
            GridFilterCriterion::OP_GT => $criterion->val !== null && $dateStr > $criterion->val,
            GridFilterCriterion::OP_GTE => $criterion->val !== null && $dateStr >= $criterion->val,
            GridFilterCriterion::OP_BETWEEN => ($criterion->val === null || $dateStr >= $criterion->val)
                && ($criterion->valTo === null || $dateStr <= $criterion->valTo),
            default => true,
        };
    }

    /**
     * @param  array<string, mixed>  $a
     * @param  array<string, mixed>  $b
     */
    private function compareField(array $a, array $b, string $col): int
    {
        if ($col === 'estimated_arrival' || $col === 'actual_arrival') {
            $va = ($a[$col] ?? null) instanceof CarbonInterface ? $a[$col]->format('Y-m-d') : '9999-12-31';
            $vb = ($b[$col] ?? null) instanceof CarbonInterface ? $b[$col]->format('Y-m-d') : '9999-12-31';

            return strcmp($va, $vb);
        }

        if ($col === 'status') {
            return strcasecmp((string) ($a['status_label'] ?? ''), (string) ($b['status_label'] ?? ''));
        }

        return strcasecmp($this->extractTextValue($a, $col), $this->extractTextValue($b, $col));
    }

    private function safeTone(string $tone): string
    {
        return in_array($tone, GridCells::STATUS_TONES, true) ? $tone : 'neutral';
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
