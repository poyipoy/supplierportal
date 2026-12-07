<?php

namespace App\Http\Controllers;

use App\Models\LocalGoodsReceipt;
use App\Models\LocalPurchaseOrder;
use App\Services\RegionalDisplayFormatter;
use App\Support\Grid\GridAction;
use App\Support\Grid\GridCells;
use App\Support\Grid\GridColumn;
use App\Support\Grid\GridColumnMap;
use App\Support\Grid\GridQueryApplier;
use App\Support\Grid\GridRequest;
use App\Support\Grid\GridResponse;
use App\Support\Money;
use App\Support\PortalPath;
use App\Support\StatusHelper;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Yajra\DataTables\Facades\DataTables;

class LocalGoodsReceiptTableController extends Controller
{
    public function __invoke(Request $request, LocalPurchaseOrder $purchaseOrder, RegionalDisplayFormatter $formatter)
    {
        Gate::authorize('view', $purchaseOrder);
        $supplier = str_starts_with($request->route()->getName(), 'local-supplier.');
        $prefix = $supplier ? 'local-supplier.purchase-orders'
            : (str_starts_with($request->route()->getName(), 'purchasing.') ? 'purchasing.local-procurement' : 'finance.local-procurement');
        $statuses = [LocalGoodsReceipt::STATUS_AVAILABLE, LocalGoodsReceipt::STATUS_RESERVED, LocalGoodsReceipt::STATUS_INVOICED];
        if (! $supplier) {
            $statuses[] = LocalGoodsReceipt::STATUS_CANCELLED;
        }
        $request->merge(['length' => $request->input('length', 25), 'start' => $request->input('start', 0), 'draw' => $request->input('draw', 0)]);
        $request->validate(['draw' => ['required', 'integer', 'min:0'], 'start' => ['required', 'integer', 'min:0'],
            'length' => ['required', 'integer', Rule::in([10, 25, 50, 100])],
            'search.value' => ['nullable', 'string', 'max:200'], 'status' => ['nullable', Rule::in($statuses)],
            'order' => ['sometimes', 'array', 'max:3'], 'order.*.column' => ['required_with:order', 'integer', 'min:0', 'max:10'],
            'order.*.dir' => ['required_with:order', Rule::in(['asc', 'desc'])]]);
        // Column names and column-level searches are never selected by the client.
        $request->merge(['columns' => array_map(fn ($name) => ['data' => $name, 'name' => $name,
            'searchable' => false, 'orderable' => true, 'search' => ['value' => '', 'regex' => false]],
            ['DT_RowIndex', 'gr_number', 'gr_date', 'description', 'qty', 'uom', 'status_badge', 'invoice', 'document', 'source_label', 'actions'])]);
        $query = $purchaseOrder->goodsReceipts()->with(['currentInvoice', 'latestGrAttachment'])
            ->when($supplier, fn ($q) => $q->where('status', '!=', LocalGoodsReceipt::STATUS_CANCELLED));

        return DataTables::eloquent($query)
            ->filter(function ($query) use ($request) {
                if ($request->filled('search.value')) {
                    $search = '%'.addcslashes($request->input('search.value'), '%_\\').'%';
                    $query->where(fn ($q) => $q->where('gr_number', 'like', $search)->orWhere('description', 'like', $search));
                }
                if ($request->filled('status')) {
                    $query->where('status', $request->input('status'));
                }
            })
            ->order(function ($query) use ($request) {
                $sortableMap = [1 => 'gr_number', 2 => 'gr_date', 3 => 'description', 4 => 'qty', 5 => 'uom', 6 => 'status'];
                $orders = $request->input('order', []);
                $applied = false;
                foreach (array_slice(is_array($orders) ? $orders : [], 0, 3) as $entry) {
                    $col = $sortableMap[(int) ($entry['column'] ?? -1)] ?? null;
                    $dir = strtolower((string) ($entry['dir'] ?? 'desc')) === 'asc' ? 'asc' : 'desc';
                    if ($col !== null) {
                        $query->orderBy($col, $dir);
                        $applied = true;
                    }
                }
                if (! $applied) {
                    $query->orderBy('gr_date', 'desc');
                }
                $query->orderBy('id', 'desc');
            })
            ->addIndexColumn()
            ->editColumn('gr_date', fn ($gr) => $formatter->date($gr->gr_date, 'human') ?? '—')
            ->editColumn('qty', fn ($gr) => LocalGoodsReceipt::formatQuantity($gr->qty))
            ->addColumn('status_badge', fn ($gr) => view('finance.local-procurement._gr_status', ['status' => $gr->status])->render())
            ->addColumn('invoice', function ($gr) use ($supplier, $prefix) {
                $route = $supplier ? 'local-supplier.invoices.show'
                    : ($prefix === 'purchasing.local-procurement' ? 'purchasing.local-invoices.show' : 'finance.invoices.show');

                return view('finance.local-procurement._gr_invoice', ['invoice' => $gr->currentInvoice, 'invoiceRoute' => $route])->render();
            })
            ->addColumn('document', fn ($gr) => view('finance.local-procurement._gr_document', ['gr' => $gr])->render())
            ->addColumn('source_label', fn ($gr) => __('local_procurement.sources.'.strtolower($gr->source ?: 'MANUAL')))
            ->addColumn('edit_data', function ($gr) use ($supplier, $prefix) {
                if ($supplier || $gr->status !== LocalGoodsReceipt::STATUS_AVAILABLE) {
                    return null;
                }

                return ['update_url' => route($prefix.'.goods-receipts.update', $gr), 'cancel_url' => route($prefix.'.goods-receipts.cancel', $gr),
                    'gr_number' => $gr->gr_number, 'gr_date' => $gr->gr_date?->format('Y-m-d'), 'qty' => rtrim(rtrim((string) $gr->qty, '0'), '.') ?: '0',
                    'uom' => $gr->uom, 'description' => $gr->description, 'notes' => $gr->notes];
            })
            ->addColumn('actions', fn ($gr) => ! $supplier
                ? view('finance.local-procurement._gr_actions', ['gr' => $gr, 'purchaseOrder' => $purchaseOrder, 'routePrefix' => $prefix])->render() : '')
            ->only(['DT_RowIndex', 'gr_number', 'gr_date', 'description', 'qty', 'uom', 'status_badge', 'invoice', 'document', 'source_label', 'edit_data', 'actions'])
            ->escapeColumns(['gr_number', 'gr_date', 'description', 'qty', 'uom', 'source_label'])
            ->rawColumns(['status_badge', 'invoice', 'document', 'actions'])
            ->toJson()->header('Cache-Control', 'private, no-store');
    }

    /**
     * Structured, typed, zero-raw-HTML AG Grid endpoint for Local Purchase Order Goods Receipts.
     * Enforces Gate::authorize('view', $purchaseOrder), strict supplier ownership, and max:3 multi-sort.
     */
    public function gridData(
        Request $request,
        LocalPurchaseOrder $purchaseOrder,
        RegionalDisplayFormatter $formatter,
    ): GridResponse {
        Gate::authorize('view', $purchaseOrder);

        $routeName = (string) $request->route()?->getName();
        $supplier = str_starts_with($routeName, 'local-supplier.');
        if ($supplier) {
            abort_unless((int) $purchaseOrder->supplier_id === (int) auth()->id(), 403);
        }

        $prefix = $supplier
            ? 'local-supplier.purchase-orders'
            : (str_starts_with($routeName, 'purchasing.') ? 'purchasing.local-procurement' : 'finance.local-procurement');

        $allowedStatuses = [
            LocalGoodsReceipt::STATUS_AVAILABLE,
            LocalGoodsReceipt::STATUS_RESERVED,
            LocalGoodsReceipt::STATUS_INVOICED,
        ];
        if (! $supplier) {
            $allowedStatuses[] = LocalGoodsReceipt::STATUS_CANCELLED;
        }

        $request->validate([
            'status' => ['nullable', Rule::in($allowedStatuses)],
        ]);

        $gridRequest = GridRequest::fromHttpRequest($request);

        $query = $purchaseOrder->goodsReceipts()
            ->getQuery()
            ->with(['currentInvoice', 'latestGrAttachment'])
            ->when($supplier, static fn (Builder $q) => $q->where('local_goods_receipts.status', '!=', LocalGoodsReceipt::STATUS_CANCELLED))
            ->when($request->filled('status'), static fn (Builder $q) => $q->where('local_goods_receipts.status', $request->string('status')->toString()));

        $page = GridQueryApplier::apply(
            query: $query,
            request: $gridRequest,
            columns: $this->gridColumnMap($allowedStatuses, $supplier),
            defaultOrder: static function (Builder $q): void {
                $q->orderByDesc('local_goods_receipts.gr_date');
            },
            tieBreaker: static function (Builder $q): void {
                $q->orderByDesc('local_goods_receipts.id');
            },
        );

        $invoiceRoute = $supplier
            ? 'local-supplier.invoices.show'
            : ($prefix === 'purchasing.local-procurement' ? 'purchasing.local-invoices.show' : 'finance.invoices.show');
        $canRestoreGr = ! $supplier && $purchaseOrder->status === 'OPEN' && Gate::allows('restoreGoodsReceipt', $purchaseOrder);

        return GridResponse::fromPage(
            page: $page,
            rowMapper: static fn (LocalGoodsReceipt $gr): array => self::mapGrRow(
                $gr,
                $request,
                $formatter,
                $supplier,
                $prefix,
                $invoiceRoute,
                $canRestoreGr,
            ),
        );
    }

    /**
     * Build SSR initial rows and pagination payload for the PO detail `_gr_table` AG Grid
     * without duplicating query or formatting logic.
     *
     * @return array{rows: list<array<string, mixed>>, pagination: array<string, mixed>}
     */
    public static function ssrInitialGrid(
        Request $request,
        LocalPurchaseOrder $purchaseOrder,
        bool $readOnly,
        string $routePrefix,
        int $perPage,
        RegionalDisplayFormatter $formatter,
    ): array {
        $resolvedPerPage = in_array($perPage, GridRequest::ALLOWED_PAGE_SIZES, true)
            ? $perPage
            : GridRequest::DEFAULT_PAGE_SIZE;

        $total = (int) ($readOnly
            ? ($purchaseOrder->active_gr_count ?? $purchaseOrder->goodsReceipts()->where('status', '!=', LocalGoodsReceipt::STATUS_CANCELLED)->count())
            : ($purchaseOrder->goods_receipts_count ?? $purchaseOrder->goodsReceipts()->count()));

        $items = $purchaseOrder->goodsReceipts()
            ->with(['currentInvoice', 'latestGrAttachment'])
            ->when($readOnly, static fn (Builder $q) => $q->where('local_goods_receipts.status', '!=', LocalGoodsReceipt::STATUS_CANCELLED))
            ->orderByDesc('local_goods_receipts.gr_date')
            ->orderByDesc('local_goods_receipts.id')
            ->limit($resolvedPerPage)
            ->get();

        $invoiceRoute = $readOnly
            ? 'local-supplier.invoices.show'
            : ($routePrefix === 'purchasing.local-procurement' ? 'purchasing.local-invoices.show' : 'finance.invoices.show');
        $canRestoreGr = ! $readOnly && $purchaseOrder->status === 'OPEN' && Gate::allows('restoreGoodsReceipt', $purchaseOrder);

        $rows = [];
        foreach ($items as $gr) {
            $rows[] = self::mapGrRow($gr, $request, $formatter, $readOnly, $routePrefix, $invoiceRoute, $canRestoreGr);
        }

        $count = count($rows);

        return [
            'rows' => $rows,
            'pagination' => [
                'page' => 1,
                'per_page' => $resolvedPerPage,
                'total' => $total,
                'last_page' => max(1, (int) ceil($total / $resolvedPerPage)),
                'from' => $count > 0 ? 1 : 0,
                'to' => $count,
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private static function mapGrRow(
        LocalGoodsReceipt $gr,
        Request $request,
        RegionalDisplayFormatter $formatter,
        bool $supplier,
        string $prefix,
        string $invoiceRoute,
        bool $canRestoreGr,
    ): array {
        $document = $gr->latestGrDocument();
        $cells = [
            'gr_number' => GridCells::text($gr->gr_number, $gr->gr_number),
            'gr_date' => GridCells::date(
                $gr->gr_date?->toDateString(),
                $formatter->date($gr->gr_date, 'human') ?? '—',
            ),
            'description' => GridCells::text(
                $gr->description,
                $gr->description ?: '—',
                $gr->description ?: null,
            ),
            'qty' => GridCells::number(
                $gr->qty !== null ? Money::normalize((string) $gr->qty, 4) : null,
                LocalGoodsReceipt::formatQuantity($gr->qty),
                4,
            ),
            'uom' => GridCells::text($gr->uom, $gr->uom ?: '—'),
            'status' => GridCells::status(
                (string) $gr->status,
                StatusHelper::localFinanceLabel($gr->status),
                StatusHelper::localFinanceTone($gr->status),
            ),
            'invoice' => $gr->currentInvoice
                ? GridCells::link(
                    $gr->currentInvoice->invoice_number,
                    PortalPath::routePath($invoiceRoute, $gr->currentInvoice, $request),
                    $gr->currentInvoice->invoice_number,
                    __('local_procurement.gr_table.view_invoice'),
                )
                : GridCells::text(null, __('local_procurement.labels.not_invoiced')),
            'document' => $document
                ? GridCells::link(
                    $document->file_name,
                    PortalPath::routePath('attachments.show', $document, $request),
                    __('local_procurement.gr_documents.view', ['number' => $gr->gr_number]),
                    $document->file_name,
                    '_blank',
                )
                : GridCells::text(null, __('local_procurement.gr_documents.empty')),
        ];

        $actions = [];
        $extraMeta = [];

        if (! $supplier) {
            $sourceCode = strtoupper((string) ($gr->source ?: 'MANUAL'));
            $cells['source'] = GridCells::text(
                $sourceCode,
                __('local_procurement.sources.'.strtolower($sourceCode)),
            );

            $documentUrl = PortalPath::routePath($prefix.'.goods-receipts.document', $gr, $request);
            $updateUrl = PortalPath::routePath($prefix.'.goods-receipts.update', $gr, $request);
            $cancelUrl = PortalPath::routePath($prefix.'.goods-receipts.cancel', $gr, $request);
            $restoreUrl = PortalPath::routePath($prefix.'.goods-receipts.restore', $gr, $request);

            if ($gr->status !== LocalGoodsReceipt::STATUS_CANCELLED) {
                if ($gr->status === LocalGoodsReceipt::STATUS_AVAILABLE) {
                    $actions[] = GridAction::make(
                        key: 'edit_gr',
                        label: __('common.final_copy.edit'),
                        url: $updateUrl,
                        method: 'PUT',
                        primary: true,
                        tone: 'primary',
                        icon: 'pencil',
                    );
                    $actions[] = GridAction::make(
                        key: 'upload_document',
                        label: __('local_procurement.gr_documents.row_action'),
                        url: $documentUrl,
                        method: 'POST',
                        icon: 'file-up',
                    );
                    $actions[] = GridAction::make(
                        key: 'cancel_gr',
                        label: __('local_invoice.actions.cancel'),
                        url: $cancelUrl,
                        method: 'POST',
                        tone: 'danger',
                        icon: 'x',
                    );
                } else {
                    $actions[] = GridAction::make(
                        key: 'upload_document',
                        label: __('local_procurement.gr_documents.row_action'),
                        url: $documentUrl,
                        method: 'POST',
                        primary: true,
                        tone: 'primary',
                        icon: 'file-up',
                    );
                }
            } elseif ($canRestoreGr) {
                $actions[] = GridAction::make(
                    key: 'restore_gr',
                    label: __('local_procurement.recovery.restore_gr'),
                    url: $restoreUrl,
                    method: 'POST',
                    primary: true,
                    tone: 'primary',
                    icon: 'rotate-ccw',
                );
            }

            $extraMeta = [
                'gr_number' => $gr->gr_number,
                'gr_hash' => (string) $gr->getRouteKey(),
                'document_url' => $gr->status !== LocalGoodsReceipt::STATUS_CANCELLED ? $documentUrl : null,
                'restore_url' => ($gr->status === LocalGoodsReceipt::STATUS_CANCELLED && $canRestoreGr) ? $restoreUrl : null,
                'edit_data' => $gr->status === LocalGoodsReceipt::STATUS_AVAILABLE
                    ? [
                        'update_url' => $updateUrl,
                        'cancel_url' => $cancelUrl,
                        'gr_number' => $gr->gr_number,
                        'gr_date' => $gr->gr_date?->format('Y-m-d'),
                        'qty' => rtrim(rtrim((string) $gr->qty, '0'), '.') ?: '0',
                        'uom' => $gr->uom,
                        'description' => $gr->description,
                        'notes' => $gr->notes,
                    ]
                    : null,
            ];
        }

        return GridResponse::row(
            id: (string) $gr->getRouteKey(),
            cells: $cells,
            actions: $actions,
            extraMeta: $extraMeta,
        );
    }

    /**
     * @return list<array<string, mixed>>
     */
    public static function gridColumnDefinitions(bool $readOnly): array
    {
        $statusValues = [
            LocalGoodsReceipt::STATUS_AVAILABLE,
            LocalGoodsReceipt::STATUS_RESERVED,
            LocalGoodsReceipt::STATUS_INVOICED,
        ];
        if (! $readOnly) {
            $statusValues[] = LocalGoodsReceipt::STATUS_CANCELLED;
        }
        $statusOptions = array_map(
            static fn (string $st): array => ['value' => $st, 'label' => StatusHelper::localFinanceLabel($st)],
            $statusValues,
        );

        $columns = [
            [
                'field' => 'gr_number',
                'headerName' => __('local_procurement.surface.gr_number'),
                'type' => 'text',
                'filter' => 'text',
                'sortable' => true,
                'pinned' => 'left',
                'lockPinned' => true,
                'lockVisible' => true,
                'width' => 170,
                'minWidth' => 140,
            ],
            [
                'field' => 'gr_date',
                'headerName' => __('local_procurement.labels.gr_date'),
                'type' => 'date',
                'filter' => 'date',
                'sortable' => true,
                'width' => 135,
                'minWidth' => 115,
            ],
            [
                'field' => 'description',
                'headerName' => __('local_procurement.labels.goods_description'),
                'type' => 'text',
                'filter' => 'text',
                'sortable' => true,
                'nameColumn' => true,
                'width' => 235,
                'minWidth' => 170,
            ],
            [
                'field' => 'qty',
                'headerName' => __('common.fields.qty'),
                'type' => 'number',
                'filter' => 'number',
                'sortable' => true,
                'align' => 'right',
                'width' => 110,
                'minWidth' => 96,
            ],
            [
                'field' => 'uom',
                'headerName' => __('local_procurement.labels.uom'),
                'type' => 'text',
                'filter' => 'text',
                'sortable' => true,
                'width' => 96,
                'minWidth' => 84,
            ],
            [
                'field' => 'status',
                'headerName' => __('local_invoice.labels.status'),
                'type' => 'status',
                'filter' => 'select',
                'filterOptions' => $statusOptions,
                'sortable' => true,
                'width' => 145,
                'minWidth' => 120,
            ],
            [
                'field' => 'invoice',
                'headerName' => __('local_procurement.labels.gr_invoice'),
                'type' => 'link',
                'filter' => false,
                'sortable' => false,
                'width' => 175,
                'minWidth' => 140,
            ],
            [
                'field' => 'document',
                'headerName' => __('local_procurement.gr_documents.column'),
                'type' => 'link',
                'filter' => false,
                'sortable' => false,
                'width' => 140,
                'minWidth' => 115,
            ],
        ];

        if (! $readOnly) {
            $columns[] = [
                'field' => 'source',
                'headerName' => __('local_invoice.labels.source'),
                'type' => 'text',
                'filter' => 'select',
                'filterOptions' => [
                    ['value' => 'MANUAL', 'label' => __('local_procurement.sources.manual')],
                    ['value' => 'IMPORT', 'label' => __('local_procurement.sources.import')],
                ],
                'sortable' => true,
                'width' => 130,
                'minWidth' => 110,
            ];
            $columns[] = [
                'field' => 'actions',
                'headerName' => __('local_invoice.labels.actions'),
                'type' => 'actions',
                'sortable' => false,
                'filter' => false,
                'pinned' => 'right',
                'lockPinned' => true,
                'lockVisible' => true,
                'width' => 155,
                'minWidth' => 135,
                'align' => 'right',
            ];
        }

        return $columns;
    }

    /**
     * @param  list<string>  $allowedStatuses
     */
    private function gridColumnMap(array $allowedStatuses, bool $supplier): GridColumnMap
    {
        $cols = [
            GridColumn::text('gr_number', 'local_goods_receipts.gr_number', searchable: true, filterable: true, sortable: true),
            GridColumn::date('gr_date', 'local_goods_receipts.gr_date', filterable: true, sortable: true),
            GridColumn::text('description', 'local_goods_receipts.description', searchable: true, filterable: true, sortable: true),
            GridColumn::number('qty', 'local_goods_receipts.qty', searchable: false, filterable: true, sortable: true),
            GridColumn::text('uom', 'local_goods_receipts.uom', searchable: false, filterable: true, sortable: true),
            GridColumn::enum('status', 'local_goods_receipts.status', $allowedStatuses, searchable: false, filterable: true, sortable: true),
        ];

        if (! $supplier) {
            $cols[] = GridColumn::enum('source', 'local_goods_receipts.source', ['MANUAL', 'IMPORT'], searchable: false, filterable: true, sortable: true);
        }

        return GridColumnMap::make($cols);
    }
}
