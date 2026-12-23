<?php

namespace App\Http\Controllers;

use App\Models\LocalGoodsReceipt;
use App\Models\LocalPurchaseOrder;
use App\Services\LocalInvoice\LocalProcurementMasterService;
use App\Services\RegionalDisplayFormatter;
use App\Support\Grid\GridAction;
use App\Support\Grid\GridCells;
use App\Support\Grid\GridColumn;
use App\Support\Grid\GridColumnMap;
use App\Support\Grid\GridEloquentFilters;
use App\Support\Grid\GridFilterCriterion;
use App\Support\Grid\GridInlineBatch;
use App\Support\Grid\GridInlineConflictException;
use App\Support\Grid\GridInlineVersion;
use App\Support\Grid\GridQueryApplier;
use App\Support\Grid\GridRequest;
use App\Support\Grid\GridResponse;
use App\Support\Money;
use App\Support\PortalPath;
use App\Support\PurchasingNavigation;
use App\Support\StatusHelper;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class LocalGoodsReceiptTableController extends Controller
{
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
                $purchaseOrder,
                $request,
                $formatter,
                $supplier,
                $prefix,
                $invoiceRoute,
                $canRestoreGr,
            ),
        );
    }

    public function inlineUpdate(
        Request $request,
        LocalPurchaseOrder $purchaseOrder,
        LocalProcurementMasterService $master,
        RegionalDisplayFormatter $formatter,
    ): JsonResponse {
        Gate::authorize('manage', $purchaseOrder);

        $routeName = (string) $request->route()?->getName();
        $prefix = str_starts_with($routeName, 'purchasing.')
            ? 'purchasing.local-procurement'
            : 'finance.local-procurement';
        $invoiceRoute = $prefix === 'purchasing.local-procurement'
            ? 'purchasing.local-invoices.show'
            : 'finance.invoices.show';

        $entries = GridInlineBatch::parse(
            $request,
            ['gr_number', 'gr_date', 'description', 'qty', 'uom'],
            GridInlineBatch::ID_HASHID,
        );

        return GridInlineBatch::execute($entries, function (array $entry) use (
            $request,
            $purchaseOrder,
            $master,
            $formatter,
            $prefix,
            $invoiceRoute,
        ): array {
            /** @var LocalPurchaseOrder $po */
            $po = LocalPurchaseOrder::query()->whereKey($purchaseOrder->id)->lockForUpdate()->firstOrFail();

            /** @var LocalGoodsReceipt|null $gr */
            $gr = $po->goodsReceipts()
                ->with(['currentInvoice', 'latestGrAttachment'])
                ->whereKey($entry['modelId'])
                ->lockForUpdate()
                ->first();

            if (! $gr instanceof LocalGoodsReceipt) {
                throw new ModelNotFoundException;
            }

            $canRestoreGr = $po->status === 'OPEN' && Gate::allows('restoreGoodsReceipt', $po);
            $snapshot = self::inlineSnapshot($gr);
            if (! GridInlineVersion::matches($entry['version'], $gr, $snapshot)) {
                throw new GridInlineConflictException(
                    __('table.inline.conflict_message'),
                    self::mapGrRow($gr, $po, $request, $formatter, false, $prefix, $invoiceRoute, $canRestoreGr),
                );
            }

            if ($gr->status !== LocalGoodsReceipt::STATUS_AVAILABLE) {
                throw ValidationException::withMessages([
                    'gr_number' => [__('local_procurement.validation.gr_edit_available')],
                ]);
            }

            $changes = $entry['changes'];
            $candidate = [
                'gr_number' => array_key_exists('gr_number', $changes)
                    ? trim((string) ($changes['gr_number'] ?? ''))
                    : $snapshot['gr_number'],
                'gr_date' => array_key_exists('gr_date', $changes)
                    ? trim((string) ($changes['gr_date'] ?? ''))
                    : $snapshot['gr_date'],
                'description' => array_key_exists('description', $changes)
                    ? (($desc = trim((string) ($changes['description'] ?? ''))) === '' ? null : $desc)
                    : $snapshot['description'],
                'qty' => array_key_exists('qty', $changes)
                    ? trim((string) ($changes['qty'] ?? ''))
                    : $snapshot['qty'],
                'uom' => array_key_exists('uom', $changes)
                    ? LocalGoodsReceipt::normalizeUom($changes['uom'])
                    : $snapshot['uom'],
            ];

            $validated = Validator::make($candidate, [
                'gr_number' => ['required', 'string', 'max:100'],
                'gr_date' => ['required', 'date_format:Y-m-d'],
                'qty' => ['required', 'numeric', 'gt:0', 'regex:'.LocalGoodsReceipt::QUANTITY_PATTERN],
                'uom' => ['required', Rule::in(LocalGoodsReceipt::UOMS)],
                'description' => ['nullable', 'string', 'max:2000'],
            ])->validate();

            $updated = $master->updateGoodsReceipt($request->user(), $gr, [
                ...$validated,
                'notes' => $gr->notes,
            ]);
            $updated->load(['currentInvoice', 'latestGrAttachment']);

            return self::mapGrRow($updated, $po, $request, $formatter, false, $prefix, $invoiceRoute, $canRestoreGr);
        });
    }

    /**
     * @return array<string, mixed>
     */
    private static function inlineSnapshot(LocalGoodsReceipt $gr): array
    {
        return [
            'gr_number' => (string) $gr->gr_number,
            'gr_date' => $gr->gr_date?->format('Y-m-d') ?? '',
            'description' => $gr->description,
            'qty' => $gr->qty !== null ? (rtrim(rtrim((string) $gr->qty, '0'), '.') ?: '0') : '',
            'uom' => LocalGoodsReceipt::normalizeUom($gr->uom),
        ];
    }

    /**
     * Render Infor LN-style Goods Receipt line detail child page (`tdpur2502m000` pattern).
     */
    public function show(
        Request $request,
        LocalPurchaseOrder $purchaseOrder,
        LocalGoodsReceipt $goodsReceipt,
    ): View {
        Gate::authorize('view', $purchaseOrder);
        abort_unless((int) $goodsReceipt->local_purchase_order_id === (int) $purchaseOrder->id, 404);

        $routeName = (string) $request->route()?->getName();
        $readOnly = str_starts_with($routeName, 'local-supplier.');
        if ($readOnly) {
            abort_unless((int) $purchaseOrder->supplier_id === (int) auth()->id(), 403);
            abort_if($goodsReceipt->status === LocalGoodsReceipt::STATUS_CANCELLED, 404);
        }

        $prefix = $readOnly
            ? 'local-supplier.purchase-orders'
            : (str_starts_with($routeName, 'purchasing.') ? 'purchasing.local-procurement' : 'finance.local-procurement');

        $goodsReceipt->load(['currentInvoice', 'latestGrAttachment']);

        $siblings = $purchaseOrder->goodsReceipts()
            ->when($readOnly, static fn (Builder $q) => $q->where('local_goods_receipts.status', '!=', LocalGoodsReceipt::STATUS_CANCELLED))
            ->orderByDesc('local_goods_receipts.gr_date')
            ->orderByDesc('local_goods_receipts.id')
            ->get(['id']);

        $orderedKeys = $siblings->map(static fn (LocalGoodsReceipt $row): string => (string) $row->getRouteKey())->all();
        $recordNav = PurchasingNavigation::siblingLineNavigation(
            $orderedKeys,
            (string) $goodsReceipt->getRouteKey(),
            static fn (string|int $hash): string => PortalPath::routePath(
                $prefix.'.gr.show',
                ['purchaseOrder' => $purchaseOrder, 'goodsReceipt' => $hash],
                $request,
            ),
        );

        $invoiceRoute = $readOnly
            ? 'local-supplier.invoices.show'
            : ($prefix === 'purchasing.local-procurement' ? 'purchasing.local-invoices.show' : 'finance.invoices.show');

        $invoiceUrl = null;
        if ($goodsReceipt->currentInvoice && Gate::allows('view', $goodsReceipt->currentInvoice)) {
            $invoiceUrl = PortalPath::routePath($invoiceRoute, $goodsReceipt->currentInvoice, $request);
        }

        $document = $goodsReceipt->latestGrDocument();
        $documentUrl = $document ? PortalPath::routePath('attachments.show', $document, $request) : null;

        return view('finance.local-procurement.gr-show', [
            'purchaseOrder' => $purchaseOrder,
            'goodsReceipt' => $goodsReceipt,
            'poUrl' => PortalPath::routePath($prefix.'.show', $purchaseOrder, $request),
            'invoiceUrl' => $invoiceUrl,
            'document' => $document,
            'documentUrl' => $documentUrl,
            'recordNav' => $recordNav,
            'readOnly' => $readOnly,
        ]);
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
            $rows[] = self::mapGrRow($gr, $purchaseOrder, $request, $formatter, $readOnly, $routePrefix, $invoiceRoute, $canRestoreGr);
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
        LocalPurchaseOrder $purchaseOrder,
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
                $formatter->date($gr->gr_date, 'human') ?? '-',
            ),
            'description' => GridCells::text(
                $gr->description,
                $gr->description ?: '-',
                $gr->description ?: null,
            ),
            'qty' => GridCells::number(
                $gr->qty !== null ? Money::normalize((string) $gr->qty, 4) : null,
                LocalGoodsReceipt::formatQuantity($gr->qty),
                4,
            ),
            'uom' => GridCells::text($gr->uom, $gr->uom ?: '-'),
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
                )
                : GridCells::text(null, __('local_procurement.gr_documents.empty')),
        ];

        $actions = [
            GridAction::make(
                key: 'detail',
                label: __('common.actions.details'),
                url: PortalPath::routePath($prefix.'.gr.show', ['purchaseOrder' => $purchaseOrder, 'goodsReceipt' => $gr], $request),
                icon: 'eye',
                primary: $supplier,
            ),
        ];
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

            $canManage = Gate::allows('manage', $purchaseOrder);
            $rowEditable = $canManage && $gr->status === LocalGoodsReceipt::STATUS_AVAILABLE;
            $snapshot = self::inlineSnapshot($gr);
            $extraOptions = [];
            if ($snapshot['uom'] !== '' && ! LocalGoodsReceipt::isSupportedUom($snapshot['uom'])) {
                $extraOptions['uom'] = [[
                    'value' => $snapshot['uom'],
                    'label' => $snapshot['uom'],
                ]];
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
                'inline' => [
                    'editable' => $rowEditable,
                    'version' => GridInlineVersion::token($gr, $snapshot),
                    'values' => $snapshot,
                    'disabled_fields' => [],
                    ...(! $rowEditable && $canManage ? ['read_only_reason' => __('local_procurement.validation.gr_edit_available')] : []),
                    ...($extraOptions !== [] ? ['extra_options' => $extraOptions] : []),
                ],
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
        $uomOptions = array_map(
            static fn (string $u): array => ['value' => $u, 'label' => $u],
            LocalGoodsReceipt::UOMS,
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
                ...(! $readOnly ? [
                    'inline' => [
                        'editable' => true,
                        'editor' => 'text',
                        'required' => true,
                        'maxLength' => 100,
                    ],
                ] : []),
            ],
            [
                'field' => 'gr_date',
                'headerName' => __('local_procurement.labels.gr_date'),
                'type' => 'date',
                'filter' => 'date',
                'sortable' => true,
                'width' => 135,
                'minWidth' => 115,
                ...(! $readOnly ? [
                    'inline' => [
                        'editable' => true,
                        'editor' => 'date',
                        'required' => true,
                    ],
                ] : []),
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
                ...(! $readOnly ? [
                    'inline' => [
                        'editable' => true,
                        'editor' => 'text',
                        'nullable' => true,
                        'maxLength' => 2000,
                    ],
                ] : []),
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
                ...(! $readOnly ? [
                    'inline' => [
                        'editable' => true,
                        'editor' => 'decimal',
                        'required' => true,
                        'min' => 0.001,
                        'step' => '0.001',
                        'precision' => 3,
                    ],
                ] : []),
            ],
            [
                'field' => 'uom',
                'headerName' => __('local_procurement.labels.uom'),
                'type' => 'text',
                'filter' => 'text',
                'sortable' => true,
                'width' => 96,
                'minWidth' => 84,
                ...(! $readOnly ? [
                    'inline' => [
                        'editable' => true,
                        'editor' => 'select',
                        'searchable' => true,
                        'required' => true,
                        'options' => $uomOptions,
                    ],
                ] : []),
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
                'filter' => 'text',
                'sortable' => false,
                'width' => 175,
                'minWidth' => 140,
            ],
            [
                'field' => 'document',
                'headerName' => __('local_procurement.gr_documents.column'),
                'type' => 'link',
                'filter' => 'select',
                'filterOptions' => [
                    ['value' => 'has_doc', 'label' => 'PDF'],
                    ['value' => 'missing_doc', 'label' => __('local_procurement.gr_documents.empty')],
                ],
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
            GridColumn::text(
                key: 'invoice',
                sortable: false,
                filterable: true,
                filterUsing: static function (Builder $q, GridFilterCriterion $criterion): void {
                    GridEloquentFilters::applyRelatedText($q, 'currentInvoice', 'local_invoices.invoice_number', $criterion);
                },
            ),
            GridColumn::enum(
                key: 'document',
                allowedValues: ['has_doc', 'missing_doc'],
                sortable: false,
                filterable: true,
                filterUsing: static function (Builder $q, GridFilterCriterion $criterion): void {
                    $expr = "CASE WHEN EXISTS (SELECT 1 FROM attachments AS att WHERE att.attachable_type = ? AND att.attachable_id = local_goods_receipts.id) THEN 'has_doc' ELSE 'missing_doc' END";
                    GridEloquentFilters::applySubqueryEnum($q, $expr, $criterion, [LocalGoodsReceipt::class]);
                },
            ),
        ];

        if (! $supplier) {
            $cols[] = GridColumn::enum('source', 'local_goods_receipts.source', ['MANUAL', 'IMPORT'], searchable: false, filterable: true, sortable: true);
        }

        return GridColumnMap::make($cols);
    }
}
