<?php

namespace App\Support\Grid;

use App\Http\Requests\Export\Filters\ShipmentExportFilters;
use App\Models\Shipment;
use App\Models\ShipmentDocument;
use App\Services\RegionalDisplayFormatter;
use App\Support\Money;
use App\Support\NumberFormat;
use App\Support\PortalPath;
use App\Support\Procurement\ProcurementFeatures;
use App\Support\PurchasingNavigation;
use App\Support\StatusHelper;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Server-side AG Grid builder for Supplier -> Shipments (`supplier.shipments`).
 *
 * The caller authorizes the request and passes the supplier the rows belong to.
 */
final class SupplierShipmentGridBuilder
{
    public const TABLE_KEY = 'supplier.shipments';

    public function __construct(private readonly RegionalDisplayFormatter $formatter) {}

    /**
     * @return list<array<string, mixed>>
     */
    public function columnDefinitions(): array
    {
        return [
            [
                'field' => 'shipment_number',
                'headerName' => __('shipments.copy.shipment_no'),
                'type' => 'link',
                'pinned' => 'left',
                'lockPinned' => true,
                'lockPosition' => 'left',
                'required' => true,
                'sortable' => true,
                'filter' => 'text',
                'width' => 176,
                'minWidth' => 144,
            ],
            [
                'field' => 'po_references',
                'headerName' => __('shipments.copy.po_references'),
                'type' => 'badge_list',
                'sortable' => false,
                'filter' => 'text',
                'width' => 196,
                'minWidth' => 152,
            ],
            [
                'field' => 'supplier_reference',
                'headerName' => __('shipments.copy.supplier_reference'),
                'type' => 'text',
                'sortable' => true,
                'filter' => 'text',
                'flex' => 1,
                'minWidth' => 144,
            ],
            [
                'field' => 'items_count',
                'headerName' => __('shipments.copy.items'),
                'type' => 'number',
                'align' => 'end',
                'sortable' => true,
                'filter' => 'number',
                'width' => 96,
                'minWidth' => 84,
            ],
            [
                'field' => 'total_qty',
                'headerName' => __('shipments.copy.total_qty'),
                'type' => 'number',
                'align' => 'end',
                'sortable' => true,
                'filter' => 'number',
                'width' => 124,
                'minWidth' => 104,
            ],
            [
                'field' => 'actual_weight',
                'headerName' => __('shipments.copy.actual_weight'),
                'type' => 'number',
                'align' => 'end',
                'sortable' => true,
                'filter' => 'number',
                'width' => 136,
                'minWidth' => 112,
            ],
            [
                'field' => 'shipment_date',
                'headerName' => __('shipments.copy.shipment_date'),
                'type' => 'date',
                'sortable' => true,
                'filter' => 'date',
                'width' => 140,
                'minWidth' => 124,
            ],
            [
                'field' => 'estimated_arrival',
                'headerName' => __('shipments.copy.est_arrival'),
                'type' => 'date',
                'sortable' => true,
                'filter' => 'date',
                'width' => 140,
                'minWidth' => 124,
            ],
            [
                'field' => 'missing_documents',
                'headerName' => __('shipments.copy.missing_documents'),
                'type' => 'badge_list',
                'sortable' => false,
                'filter' => 'select',
                'filterOptions' => [
                    ['value' => 'complete', 'label' => __('shipments.copy.all_documents_complete')],
                    ['value' => 'missing', 'label' => __('shipments.copy.missing_documents')],
                ],
                'flex' => 1.2,
                'minWidth' => 196,
            ],
            [
                'field' => 'status',
                'headerName' => __('shipments.copy.status'),
                'type' => 'status',
                'sortable' => true,
                'filter' => 'select',
                'width' => 152,
                'minWidth' => 132,
                'filterOptions' => [
                    ['value' => 'draft', 'label' => __('shipments.copy.draft')],
                    ['value' => 'submitted', 'label' => __('shipments.copy.in_transit')],
                    ['value' => 'arrived', 'label' => __('shipments.copy.arrived_at_plant')],
                    ['value' => 'cancelled', 'label' => __('shipments.copy.cancelled')],
                ],
            ],
            [
                'field' => 'actions',
                'headerName' => __('common.table.action'),
                'type' => 'actions',
                'pinned' => 'right',
                'lockPinned' => true,
                'required' => true,
                'sortable' => false,
                'filter' => false,
                'width' => 160,
                'minWidth' => 144,
            ],
        ];
    }

    /**
     * @param  int  $supplierId  Owner (`users.id`) every row and total is limited to.
     */
    public function gridResponse(Request $request, int $supplierId): GridResponse
    {
        $filters = ShipmentExportFilters::validated($request, supplier: true);
        $gridRequest = GridRequest::fromHttpRequest($request);
        $columnMap = $this->columnMap();

        $baseQuery = Shipment::query()
            ->where('shipments.supplier_id', $supplierId)
            ->with(['items.purchaseOrder', 'documents.latestAttachment'])
            ->withCount('mtcAttachments');
        ShipmentExportFilters::apply($baseQuery, $filters);

        $page = GridQueryApplier::apply(
            query: $baseQuery,
            request: $gridRequest,
            columns: $columnMap,
            defaultOrder: static function (Builder $q): void {
                $q->orderBy('shipments.shipment_date', 'desc');
            },
            tieBreaker: static function (Builder $q): void {
                $q->orderBy('shipments.id', 'desc');
            },
        );

        $totalsBaseQuery = Shipment::query()
            ->select(['shipments.id'])
            ->where('shipments.supplier_id', $supplierId);
        ShipmentExportFilters::apply($totalsBaseQuery, $filters);

        $filteredTotalsQuery = GridQueryApplier::applySearchAndFilters(
            $totalsBaseQuery,
            $gridRequest,
            $columnMap,
        )['query'];

        $totals = $this->computeFilteredTotals($filteredTotalsQuery, $page->total);

        $requireInvoice = ProcurementFeatures::requireCommercialInvoiceForShipment();
        $rows = $page->rows->map(fn (Shipment $shp): array => $this->mapRow($shp, $request, $supplierId, $requireInvoice))->values()->all();

        PurchasingNavigation::rememberRowWindow('supplier.shipments.index', $rows);

        return new GridResponse(
            page: $page,
            rows: $rows,
            totals: $totals,
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function mapRow(Shipment $shp, Request $request, int $supplierId, bool $requireInvoice): array
    {
        $viewUrl = PortalPath::routePath('supplier.shipments.show', $shp, $request);
        $editUrl = PortalPath::routePath('supplier.shipments.edit', $shp, $request);
        $poNumbers = $shp->purchaseOrders()
            ->pluck('po_number')
            ->filter(static fn (mixed $no): bool => is_string($no) && trim($no) !== '')
            ->values()
            ->all();

        $itemsCount = $shp->items->count();
        $totalQty = (int) $shp->items->sum('shipped_qty');
        // Single authoritative weight sum per shipment row (BCMath).
        $actualWeightKg = Money::sum($shp->items->pluck('actual_weight_kg')->map(static fn ($w) => $w ?? '0'), 4);
        $actualWeightFormatted = $this->formatter->number(NumberFormat::maxDecimals((float) $actualWeightKg), 'decimal').' Kg';

        $isOwner = (int) $shp->supplier_id === $supplierId;
        $invoiceMissing = false;
        $actions = [];

        if ($isOwner && (string) $shp->status === Shipment::STATUS_DRAFT) {
            $invoiceDoc = $shp->documents->firstWhere('doc_type', ShipmentDocument::DOC_TYPE_INVOICE);
            $invoiceMissing = $requireInvoice && ($invoiceDoc === null || $invoiceDoc->latestAttachment === null);

            $actions[] = GridAction::make(
                key: 'submit_draft',
                label: __('shipments.copy.submit'),
                url: PortalPath::routePath('supplier.shipments.submit', $shp, $request),
                method: 'POST',
                primary: true,
                tone: 'primary',
                confirm: true,
                confirmMessage: __('shipments.confirmations.submit.body'),
                icon: 'send',
                confirmTitle: __('shipments.confirmations.submit.title'),
            );
            $actions[] = GridAction::make(
                key: 'detail',
                label: __('shipments.copy.view_details'),
                url: $viewUrl,
                icon: 'eye',
            );
            $actions[] = GridAction::make(
                key: 'edit_draft',
                label: __('shipments.copy.edit_draft'),
                url: $editUrl,
                icon: 'pencil',
            );
            $actions[] = GridAction::make(
                key: 'cancel_shipment',
                label: __('shipments.copy.cancel_shipment'),
                url: PortalPath::routePath('supplier.shipments.cancel', $shp, $request),
                method: 'POST',
                tone: 'danger',
                confirm: true,
                confirmMessage: __('shipments.copy.are_you_sure_you_want_to_cancel_this_consignment_any_reserved_quantities_will_be_returned_to_the_pur'),
                icon: 'ban',
                confirmTitle: __('shipments.copy.cancel_this_shipment'),
            );
        } else {
            $actions[] = GridAction::make(
                key: 'detail',
                label: __('common.actions.details'),
                url: $viewUrl,
                primary: true,
                icon: 'eye',
            );
        }

        $supplierRef = trim((string) ($shp->supplier_reference ?? ''));

        return GridResponse::row(
            id: $shp->getRouteKey(),
            cells: [
                'shipment_number' => GridCells::link($shp->shipment_number, $viewUrl),
                'po_references' => GridCells::badgeList($poNumbers),
                'supplier_reference' => GridCells::text($supplierRef !== '' ? $supplierRef : null, $supplierRef !== '' ? $supplierRef : '—'),
                'items_count' => GridCells::number(
                    raw: $itemsCount,
                    formatted: $this->formatter->number((string) $itemsCount, 'plain'),
                    maxDecimals: 0,
                ),
                'total_qty' => GridCells::number(
                    raw: $totalQty,
                    formatted: $this->formatter->number(number_format($totalQty), 'international').' pcs',
                    maxDecimals: 0,
                    unit: 'pcs',
                ),
                'actual_weight' => GridCells::number(
                    raw: $actualWeightKg,
                    formatted: $actualWeightFormatted,
                    maxDecimals: 4,
                    unit: 'Kg',
                ),
                'shipment_date' => GridCells::date(
                    raw: $shp->shipment_date,
                    formatted: $shp->shipment_date ? $this->formatter->date($shp->shipment_date, 'human') : '—',
                ),
                'estimated_arrival' => GridCells::date(
                    raw: $shp->estimated_arrival_date,
                    formatted: $shp->estimated_arrival_date ? $this->formatter->date($shp->estimated_arrival_date, 'human') : '—',
                ),
                'missing_documents' => GridEloquentFilters::shipmentMissingDocumentsCell($shp),
                'status' => GridCells::status(
                    raw: (string) $shp->status,
                    label: StatusHelper::shipmentLabel($shp->status),
                    tone: StatusHelper::shipmentTone($shp->status),
                ),
            ],
            actions: $actions,
            mmtRef: (string) ($shp->shipment_number ?? $shp->getRouteKey()),
            extraMeta: [
                'invoice_missing' => $invoiceMissing,
            ],
        );
    }

    private function columnMap(): GridColumnMap
    {
        $itemsCountSub = 'SELECT COUNT(*) FROM shipment_items AS si_cnt WHERE si_cnt.shipment_id = shipments.id';
        $totalQtySub = 'SELECT COALESCE(SUM(si_qty.shipped_qty), 0) FROM shipment_items AS si_qty WHERE si_qty.shipment_id = shipments.id';
        $actualWeightSub = 'SELECT COALESCE(SUM(COALESCE(si_wt.actual_weight_kg, 0)), 0) FROM shipment_items AS si_wt WHERE si_wt.shipment_id = shipments.id';

        return GridColumnMap::make([
            GridColumn::text(
                key: 'shipment_number',
                dbColumn: 'shipments.shipment_number',
                sortable: true,
                filterable: true,
            ),
            GridColumn::text(
                key: 'po_references',
                sortable: false,
                filterable: true,
                filterUsing: static function (Builder $q, GridFilterCriterion $criterion): void {
                    GridEloquentFilters::applyRelatedText($q, 'items.purchaseOrder', 'purchase_orders.po_number', $criterion);
                },
            ),
            GridColumn::text(
                key: 'supplier_reference',
                dbColumn: 'shipments.supplier_reference',
                sortable: true,
                filterable: true,
            ),
            GridColumn::number(
                key: 'items_count',
                sortable: true,
                sortUsing: static function (Builder $q, string $dir) use ($itemsCountSub): void {
                    $direction = strtolower($dir) === 'asc' ? 'ASC' : 'DESC';
                    $q->orderByRaw("({$itemsCountSub}) {$direction}");
                },
                filterable: true,
                filterUsing: static function (Builder $q, GridFilterCriterion $criterion) use ($itemsCountSub): void {
                    GridEloquentFilters::applySubqueryNumeric($q, $itemsCountSub, [], $criterion);
                },
            ),
            GridColumn::number(
                key: 'total_qty',
                sortable: true,
                sortUsing: static function (Builder $q, string $dir) use ($totalQtySub): void {
                    $direction = strtolower($dir) === 'asc' ? 'ASC' : 'DESC';
                    $q->orderByRaw("({$totalQtySub}) {$direction}");
                },
                filterable: true,
                filterUsing: static function (Builder $q, GridFilterCriterion $criterion) use ($totalQtySub): void {
                    GridEloquentFilters::applySubqueryNumeric($q, $totalQtySub, [], $criterion);
                },
            ),
            GridColumn::number(
                key: 'actual_weight',
                sortable: true,
                sortUsing: static function (Builder $q, string $dir) use ($actualWeightSub): void {
                    $direction = strtolower($dir) === 'asc' ? 'ASC' : 'DESC';
                    $q->orderByRaw("({$actualWeightSub}) {$direction}");
                },
                filterable: true,
                filterUsing: static function (Builder $q, GridFilterCriterion $criterion) use ($actualWeightSub): void {
                    GridEloquentFilters::applySubqueryNumeric($q, $actualWeightSub, [], $criterion);
                },
            ),
            GridColumn::date(
                key: 'shipment_date',
                dbColumn: 'shipments.shipment_date',
                sortable: true,
                filterable: true,
            ),
            GridColumn::date(
                key: 'estimated_arrival',
                dbColumn: 'shipments.estimated_arrival_date',
                sortable: true,
                filterable: true,
            ),
            GridColumn::enum(
                key: 'missing_documents',
                allowedValues: ['complete', 'missing'],
                sortable: false,
                filterable: true,
                filterUsing: static function (Builder $q, GridFilterCriterion $criterion): void {
                    GridEloquentFilters::applyShipmentMissingDocuments($q, $criterion);
                },
            ),
            GridColumn::enum(
                key: 'status',
                dbColumn: 'shipments.status',
                allowedValues: ['draft', 'submitted', 'arrived', 'cancelled'],
                sortable: true,
                filterable: true,
            ),
            GridColumn::datetime(
                key: 'created_at',
                dbColumn: 'shipments.created_at',
                sortable: true,
                filterable: false,
            ),
        ]);
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    private function computeFilteredTotals(Builder $filteredQuery, int $totalRows): array
    {
        if ($totalRows <= 0) {
            return [];
        }

        $totalQty = 0;
        $totalWeight = Money::zero(4);

        (clone $filteredQuery)
            ->reorder()
            ->select(['shipments.id'])
            ->selectSub(
                DB::table('shipment_items')->selectRaw('COALESCE(SUM(shipped_qty), 0)')->whereColumn('shipment_items.shipment_id', 'shipments.id'),
                'sum_qty',
            )
            ->selectSub(
                DB::table('shipment_items')->selectRaw('COALESCE(SUM(COALESCE(actual_weight_kg, 0)), 0)')->whereColumn('shipment_items.shipment_id', 'shipments.id'),
                'sum_weight_kg',
            )
            ->toBase()
            ->chunkById(1000, static function ($rows) use (&$totalQty, &$totalWeight): void {
                foreach ($rows as $row) {
                    $totalQty += (int) ($row->sum_qty ?? 0);
                    $totalWeight = Money::add($totalWeight, Money::normalize((string) ($row->sum_weight_kg ?? '0'), 4), 4);
                }
            }, 'shipments.id', 'id');

        return [
            'shipment_number' => GridCells::text(__('table.totals.filtered_total')),
            'total_qty' => GridCells::number(
                raw: $totalQty,
                formatted: $this->formatter->number(number_format($totalQty), 'international').' pcs',
                maxDecimals: 0,
                unit: 'pcs',
            ),
            'actual_weight' => GridCells::number(
                raw: $totalWeight,
                formatted: $this->formatter->number(NumberFormat::maxDecimals((float) $totalWeight), 'decimal').' Kg',
                maxDecimals: 4,
                unit: 'Kg',
            ),
        ];
    }
}
