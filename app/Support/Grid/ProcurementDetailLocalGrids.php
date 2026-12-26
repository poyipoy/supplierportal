<?php

namespace App\Support\Grid;

use App\Models\PrItem;
use App\Models\PurchaseOrder;
use App\Models\PurchaseRequisition;
use App\Models\Quotation;
use App\Models\Shipment;
use App\Models\ShipmentItem;
use App\Models\SupplierChangeRequest;
use App\Models\User;
use App\Services\RegionalDisplayFormatter;
use App\Support\NumberFormat;
use App\Support\PortalPath;
use App\Support\StatusHelper;
use Carbon\Carbon;
use Illuminate\Http\Request;

/**
 * Local-mode AG Grid payload builders for Purchasing & Supplier detail sub-tables (P4.1 & P4.3).
 */
final class ProcurementDetailLocalGrids
{
    /**
     * @param  iterable<array<string, mixed>>  $itemProjections
     * @return array{columns: list<array<string, mixed>>, rows: list<array<string, mixed>>, total: int, truncated: bool}
     */
    public static function poMaterialProgress(
        PurchaseOrder $po,
        iterable $itemProjections,
        RegionalDisplayFormatter $formatter,
        ?Request $request = null,
    ): array {
        $map = new GridColumnMap([
            GridColumn::number('line_no'),
            GridColumn::text('material_name'),
            GridColumn::number('ordered_qty'),
            GridColumn::number('accepted_qty'),
            GridColumn::number('in_transit_qty'),
            GridColumn::number('waiting_qc_qty'),
            GridColumn::number('ng_claim_qty'),
            GridColumn::number('supplier_controlled_qty'),
            GridColumn::text('progress'),
            GridColumn::date('original_ready_date'),
            GridColumn::date('estimated_ready_date'),
            GridColumn::datetime('last_update'),
        ]);

        $built = LocalGridRows::make($map, $itemProjections, static function (array $p, int $idx) use ($po, $formatter, $request): array {
            $materialName = (string) ($p['material_name'] ?? '-');
            $hsSubtitle = ! empty($p['hs_code']) ? __('common.fields.hs_code').': '.$p['hs_code'] : null;
            $origDate = ! empty($p['original_supplier_ready_date']) ? Carbon::parse($p['original_supplier_ready_date']) : null;
            $estDate = ! empty($p['current_estimated_ready_date']) ? Carbon::parse($p['current_estimated_ready_date']) : null;
            $lastUpdateAt = $p['last_progress_update_at'] ?? null;
            $historyUrl = PortalPath::routePath(
                'purchasing.purchase-orders.item-progress.history',
                ['po_id' => $po, 'award_id' => $p['award']],
                $request,
            );

            return GridResponse::row(
                id: 'award-'.(string) ($p['award_id'] ?? ($idx + 1)),
                cells: [
                    'line_no' => GridCells::number($idx + 1, formatted: (string) ($idx + 1), maxDecimals: 0),
                    'material_name' => GridCells::text($materialName, $materialName, subtitle: $hsSubtitle),
                    'ordered_qty' => GridCells::number((int) $p['ordered_qty'], formatted: $p['ordered_qty'].' pcs', maxDecimals: 0),
                    'accepted_qty' => GridCells::number((int) $p['accepted_qty'], formatted: $p['accepted_qty'].' pcs', maxDecimals: 0),
                    'in_transit_qty' => GridCells::number((int) $p['in_transit_qty'], formatted: $p['in_transit_qty'].' pcs', maxDecimals: 0),
                    'waiting_qc_qty' => GridCells::number((int) $p['arrived_pending_qc_qty'], formatted: $p['arrived_pending_qc_qty'].' pcs', maxDecimals: 0),
                    'ng_claim_qty' => GridCells::number((int) $p['unresolved_ng_qty'], formatted: $p['unresolved_ng_qty'].' pcs', maxDecimals: 0),
                    'supplier_controlled_qty' => GridCells::status(
                        raw: (string) $p['supplier_controlled_qty'],
                        label: $p['supplier_controlled_qty'].' pcs',
                        tone: ((int) $p['supplier_controlled_qty']) > 0 ? 'info' : 'neutral',
                    ),
                    'progress' => GridCells::status(
                        raw: (string) ($p['progress_label'] ?? ''),
                        label: (string) ($p['progress_label'] ?? '-'),
                        tone: (string) ($p['progress_tone'] ?? 'neutral'),
                    ),
                    'original_ready_date' => GridCells::date($origDate, formatted: $origDate ? $formatter->date($origDate) : '-'),
                    'estimated_ready_date' => GridCells::date($estDate, formatted: $estDate ? $formatter->date($estDate) : '-'),
                    'last_update' => $lastUpdateAt
                        ? GridCells::datetime(
                            $lastUpdateAt,
                            formatted: $formatter->timestamp($lastUpdateAt, 'datetime'),
                            subtitle: (string) ($p['last_updated_by'] ?? __('purchasing.copy.supplier')),
                        )
                        : GridCells::text(null, __('purchasing.copy.no_updates')),
                ],
                actions: array_values(array_filter([
                    GridAction::make(
                        key: 'history',
                        label: __('purchasing.copy.history'),
                        url: $historyUrl,
                        method: 'POST',
                        primary: true,
                    ),
                    ! empty($p['award'])
                        ? GridAction::make(
                            key: 'detail',
                            label: __('common.actions.details'),
                            url: PortalPath::routePath(
                                'purchasing.purchase-orders.lines.show',
                                ['po_id' => $po, 'award_id' => $p['award']],
                                $request,
                            ),
                            icon: 'eye',
                        )
                        : null,
                ])),
                extraMeta: [
                    'award_id' => (string) ($p['award_id'] ?? ''),
                    'material_name' => $materialName,
                    'history_url' => $historyUrl,
                ],
            );
        });

        return [
            'columns' => [
                ['field' => 'line_no', 'headerName' => __('purchasing.copy.no'), 'type' => 'number', 'width' => 56, 'minWidth' => 52, 'sortable' => true, 'filter' => 'number', 'pinned' => 'left', 'lockPinned' => true],
                ['field' => 'material_name', 'headerName' => __('purchasing.copy.material'), 'type' => 'text', 'minWidth' => 190, 'flex' => 1.5, 'sortable' => true, 'filter' => 'text', 'searchable' => true, 'pinned' => 'left', 'lockPinned' => true, 'nameColumn' => true],
                ['field' => 'ordered_qty', 'headerName' => __('purchasing.copy.ordered'), 'type' => 'number', 'width' => 100, 'minWidth' => 90, 'sortable' => true, 'filter' => 'number'],
                ['field' => 'accepted_qty', 'headerName' => __('purchasing.copy.accepted'), 'type' => 'number', 'width' => 100, 'minWidth' => 90, 'sortable' => true, 'filter' => 'number'],
                ['field' => 'in_transit_qty', 'headerName' => __('purchasing.copy.in_transit'), 'type' => 'number', 'width' => 100, 'minWidth' => 90, 'sortable' => true, 'filter' => 'number'],
                ['field' => 'waiting_qc_qty', 'headerName' => __('purchasing.copy.waiting_qc'), 'type' => 'number', 'width' => 105, 'minWidth' => 95, 'sortable' => true, 'filter' => 'number'],
                ['field' => 'ng_claim_qty', 'headerName' => __('purchasing.copy.ng_under_claim'), 'type' => 'number', 'width' => 115, 'minWidth' => 100, 'sortable' => true, 'filter' => 'number'],
                ['field' => 'supplier_controlled_qty', 'headerName' => __('purchasing.copy.supplier_controlled'), 'type' => 'status', 'width' => 125, 'minWidth' => 110, 'sortable' => true, 'filter' => 'text', 'searchable' => true],
                ['field' => 'progress', 'headerName' => __('purchasing.copy.supplier_progress'), 'type' => 'status', 'width' => 140, 'minWidth' => 125, 'sortable' => true, 'filter' => 'text', 'searchable' => true],
                ['field' => 'original_ready_date', 'headerName' => __('purchasing.copy.original_ready_date'), 'type' => 'date', 'width' => 135, 'minWidth' => 120, 'sortable' => true, 'filter' => 'date'],
                ['field' => 'estimated_ready_date', 'headerName' => __('purchasing.copy.current_estimated_ready'), 'type' => 'date', 'width' => 145, 'minWidth' => 125, 'sortable' => true, 'filter' => 'date'],
                ['field' => 'last_update', 'headerName' => __('purchasing.copy.last_supplier_update'), 'type' => 'datetime', 'width' => 165, 'minWidth' => 145, 'sortable' => true, 'filter' => 'date'],
                ['field' => 'actions', 'headerName' => __('purchasing.copy.history'), 'type' => 'actions', 'width' => 100, 'minWidth' => 90, 'sortable' => false, 'filter' => false, 'pinned' => 'right', 'lockPinned' => true],
            ],
            ...$built,
        ];
    }

    /**
     * @param  iterable<PrItem>  $items
     * @return array{columns: list<array<string, mixed>>, rows: list<array<string, mixed>>, total: int, truncated: bool}
     */
    public static function prItems(
        iterable $items,
        RegionalDisplayFormatter $formatter,
        ?PurchaseRequisition $pr = null,
        ?Request $request = null,
    ): array {
        $map = new GridColumnMap([
            GridColumn::number('line_no'),
            GridColumn::text('material_name'),
            GridColumn::text('hs_code'),
            GridColumn::text('hs_status'),
            GridColumn::text('grade'),
            GridColumn::text('shape'),
            GridColumn::text('dimensions'),
            GridColumn::number('qty'),
            GridColumn::number('weight_unit'),
            GridColumn::number('total_weight'),
            GridColumn::text('remark'),
        ]);

        $built = LocalGridRows::make($map, $items, static function (PrItem $item, int $idx) use ($pr, $request): array {
            $hsStatusLabel = match (true) {
                $item->hs_code_source === 'manual' => __('purchasing.copy.manual_selection'),
                $item->hs_code_resolution_status === 'matched' => __('purchasing.copy.auto_matched'),
                $item->hs_code_source === 'legacy' => __('purchasing.copy.legacy_source'),
                $item->hs_code_resolution_status === 'no_rule' => __('purchasing.copy.no_rule'),
                $item->hs_code_resolution_status === 'ambiguous' => __('purchasing.copy.ambiguous'),
                $item->hs_code_resolution_status === 'unmapped_material' => __('purchasing.copy.unmapped_material'),
                default => __('purchasing.copy.unresolved'),
            };
            $hsStatusTone = match (true) {
                $item->hs_code_source === 'manual' => 'warning',
                $item->hs_code_resolution_status === 'matched' => 'success',
                default => 'neutral',
            };

            $actions = [];
            if ($pr !== null && $item->id !== null) {
                $actions[] = GridAction::make(
                    key: 'detail',
                    label: __('common.actions.details'),
                    url: PortalPath::routePath(
                        'purchasing.requisitions.lines.show',
                        ['requisition' => $pr, 'prItem' => $item],
                        $request,
                    ),
                    primary: true,
                );
            }

            return GridResponse::row(
                id: 'pr-item-'.(string) ($item->id ?? ($idx + 1)),
                cells: [
                    'line_no' => GridCells::number($idx + 1, formatted: (string) ($idx + 1), maxDecimals: 0),
                    'material_name' => GridCells::text($item->material_name, (string) $item->material_name),
                    'hs_code' => GridCells::text($item->hs_code, $item->hs_code ?: '-'),
                    'hs_status' => GridCells::status(raw: $hsStatusLabel, label: $hsStatusLabel, tone: $hsStatusTone),
                    'grade' => GridCells::text($item->grade_label, $item->grade_label ?: '-'),
                    'shape' => GridCells::text($item->shape, $item->shape ?: '-'),
                    'dimensions' => GridCells::text($item->dimension_label, $item->dimension_label ?: '-'),
                    'qty' => GridCells::number($item->quantity_value, formatted: number_format((float) $item->quantity_value, 0).' '.($item->unit ?: PrItem::DEFAULT_UNIT), maxDecimals: 0),
                    'weight_unit' => GridCells::number($item->weight_needed, formatted: NumberFormat::maxDecimals($item->weight_needed)),
                    'total_weight' => GridCells::number($item->total_weight, formatted: NumberFormat::maxDecimals($item->total_weight)),
                    'remark' => GridCells::text($item->remark, $item->remark ?: '-'),
                ],
                actions: $actions,
            );
        });

        return [
            'columns' => [
                ['field' => 'line_no', 'headerName' => __('purchasing.copy.no'), 'type' => 'number', 'width' => 56, 'minWidth' => 52, 'sortable' => true, 'filter' => 'number', 'pinned' => 'left', 'lockPinned' => true],
                ['field' => 'material_name', 'headerName' => __('purchasing.copy.material'), 'type' => 'text', 'minWidth' => 190, 'width' => 210, 'sortable' => true, 'filter' => 'text', 'searchable' => true, 'pinned' => 'left', 'lockPinned' => true, 'nameColumn' => true],
                ['field' => 'hs_code', 'headerName' => 'HS Code', 'type' => 'text', 'width' => 115, 'minWidth' => 100, 'sortable' => true, 'filter' => 'text', 'searchable' => true],
                ['field' => 'hs_status', 'headerName' => __('purchasing.copy.hs_status'), 'type' => 'status', 'width' => 135, 'minWidth' => 120, 'sortable' => true, 'filter' => 'text', 'searchable' => true],
                ['field' => 'grade', 'headerName' => __('purchasing.copy.grade'), 'type' => 'text', 'width' => 120, 'minWidth' => 105, 'sortable' => true, 'filter' => 'text', 'searchable' => true],
                ['field' => 'shape', 'headerName' => __('purchasing.copy.shape'), 'type' => 'text', 'width' => 95, 'minWidth' => 85, 'sortable' => true, 'filter' => 'text', 'searchable' => true],
                ['field' => 'dimensions', 'headerName' => __('purchasing.copy.dimensions_mm'), 'type' => 'text', 'minWidth' => 165, 'flex' => 1.2, 'sortable' => true, 'filter' => 'text', 'searchable' => true],
                ['field' => 'qty', 'headerName' => __('purchasing.copy.order_quantity'), 'type' => 'number', 'width' => 120, 'minWidth' => 105, 'sortable' => true, 'filter' => 'number'],
                ['field' => 'weight_unit', 'headerName' => __('purchasing.copy.weight_unit_kg_e8ab70'), 'type' => 'number', 'width' => 125, 'minWidth' => 110, 'sortable' => true, 'filter' => 'number'],
                ['field' => 'total_weight', 'headerName' => __('purchasing.copy.total_weight'), 'type' => 'number', 'width' => 125, 'minWidth' => 110, 'sortable' => true, 'filter' => 'number'],
                ['field' => 'remark', 'headerName' => __('purchasing.copy.remark'), 'type' => 'text', 'minWidth' => 150, 'flex' => 1, 'sortable' => true, 'filter' => 'text', 'searchable' => true],
            ],
            ...$built,
        ];
    }

    /**
     * @param  iterable<Quotation>  $quotations
     * @return array{columns: list<array<string, mixed>>, rows: list<array<string, mixed>>, total: int, truncated: bool}
     */
    public static function prQuotations(
        PurchaseRequisition $pr,
        iterable $quotations,
        ?float $lowestTotalIdr,
        int $submittedQuotationCount,
        RegionalDisplayFormatter $formatter,
        ?Request $request = null,
    ): array {
        $map = new GridColumnMap([
            GridColumn::text('supplier_name'),
            GridColumn::text('currency'),
            GridColumn::number('total_amount'),
            GridColumn::number('total_idr'),
            GridColumn::date('est_delivery'),
            GridColumn::datetime('submitted_at'),
            GridColumn::text('status'),
        ]);

        $isSealed = $pr->hasSealedOffers();
        $compareUrl = $submittedQuotationCount >= 2 && ! $isSealed
            ? PortalPath::routePath('purchasing.comparison.inter-supplier', ['pr_id' => $pr], $request)
            : null;

        $built = LocalGridRows::make($map, $quotations, static function (Quotation $quotation) use ($lowestTotalIdr, $compareUrl, $formatter, $request, $isSealed): array {
            $isLowest = $lowestTotalIdr !== null
                && $quotation->total_idr !== null
                && abs((float) $quotation->total_idr - $lowestTotalIdr) < 0.01;
            $supplierName = $quotation->supplier->supplier->company_name ?? $quotation->supplier->name ?? '-';
            $detailUrl = PortalPath::routePath('purchasing.quotations.show', $quotation, $request);

            $actions = [
                GridAction::make(
                    key: 'detail',
                    label: __('common.actions.details'),
                    url: $detailUrl,
                    primary: true,
                ),
            ];
            if ($compareUrl !== null) {
                $actions[] = GridAction::make(
                    key: 'compare',
                    label: __('purchasing.copy.launch_side_by_side_comparison'),
                    url: $compareUrl,
                    icon: 'bar-chart-2',
                );
            }

            $idrFormatted = $quotation->total_idr !== null && ! $isSealed
                ? 'Rp '.$formatter->groupedDecimal($quotation->total_idr)
                : '-';

            $sealedCells = [];
            if ($isSealed) {
                // Who answered and when may show; nothing about the offer itself.
                $hidden = GridCells::text(null, __('purchasing.sealed.status'));
                $status = $quotation->status === Quotation::STATUS_DRAFT ? Quotation::STATUS_DRAFT : Quotation::STATUS_SUBMITTED;
                $sealedCells = [
                    'currency' => $hidden,
                    'total_amount' => $hidden,
                    'total_idr' => $hidden,
                    'est_delivery' => $hidden,
                    'status' => GridCells::status($status, StatusHelper::quotationLabel($status), StatusHelper::quotationTone($status)),
                ];
            }

            return GridResponse::row(
                id: (string) ($quotation->getRouteKey() ?: $quotation->id),
                cells: array_replace([
                    'supplier_name' => GridCells::link(
                        raw: $supplierName,
                        href: $detailUrl,
                        formatted: $supplierName,
                        subtitle: $isLowest ? __('purchasing.copy.lowest_estimated_total') : null,
                    ),
                    'currency' => GridCells::status(raw: (string) $quotation->currency, label: (string) $quotation->currency, tone: 'neutral'),
                    'total_amount' => GridCells::money(raw: $quotation->total_amount, currency: (string) $quotation->currency, formatted: NumberFormat::maxDecimals($quotation->total_amount)),
                    'total_idr' => $quotation->total_idr !== null
                        ? GridCells::money(raw: $quotation->total_idr, currency: 'IDR', formatted: $idrFormatted)
                        : GridCells::text(null, '-'),
                    'est_delivery' => GridCells::date(
                        $quotation->estimated_delivery,
                        formatted: $quotation->estimated_delivery ? date('d M Y', strtotime((string) $quotation->estimated_delivery)) : '-',
                    ),
                    'submitted_at' => GridCells::datetime(
                        $quotation->submitted_at,
                        formatted: $quotation->submitted_at ? $formatter->timestamp($quotation->submitted_at, 'datetime_comma') : '-',
                    ),
                    'status' => GridCells::status(
                        raw: (string) $quotation->status,
                        label: StatusHelper::quotationLabel($quotation->status),
                        tone: StatusHelper::quotationTone($quotation->status),
                    ),
                ], $sealedCells),
                actions: $actions,
            );
        });

        return [
            'columns' => [
                ['field' => 'supplier_name', 'headerName' => __('purchasing.copy.supplier'), 'type' => 'link', 'minWidth' => 190, 'flex' => 1.5, 'sortable' => true, 'filter' => 'text', 'searchable' => true, 'nameColumn' => true],
                ['field' => 'currency', 'headerName' => __('purchasing.copy.curr'), 'type' => 'status', 'width' => 85, 'minWidth' => 75, 'sortable' => true, 'filter' => 'text', 'searchable' => true],
                ['field' => 'total_amount', 'headerName' => __('purchasing.copy.total_price'), 'type' => 'money', 'width' => 140, 'minWidth' => 125, 'sortable' => true, 'filter' => 'number'],
                ['field' => 'total_idr', 'headerName' => __('purchasing.copy.estimated_idr'), 'type' => 'money', 'width' => 160, 'minWidth' => 140, 'sortable' => true, 'filter' => 'number'],
                ['field' => 'est_delivery', 'headerName' => __('common.labels_review.est_delivery'), 'type' => 'date', 'width' => 130, 'minWidth' => 115, 'sortable' => true, 'filter' => 'date'],
                ['field' => 'submitted_at', 'headerName' => __('purchasing.copy.submitted'), 'type' => 'datetime', 'width' => 165, 'minWidth' => 145, 'sortable' => true, 'filter' => 'date'],
                ['field' => 'status', 'headerName' => __('purchasing.copy.status'), 'type' => 'status', 'width' => 135, 'minWidth' => 120, 'sortable' => true, 'filter' => 'text', 'searchable' => true],
                ['field' => 'actions', 'headerName' => __('common.table.action'), 'type' => 'actions', 'width' => 120, 'minWidth' => 100, 'sortable' => false, 'filter' => false, 'pinned' => 'right', 'lockPinned' => true],
            ],
            ...$built,
        ];
    }

    /**
     * @param  iterable<ShipmentItem>  $items
     * @return array{columns: list<array<string, mixed>>, rows: list<array<string, mixed>>, total: int, truncated: bool}
     */
    public static function purchasingShipmentItems(
        iterable $items,
        RegionalDisplayFormatter $formatter,
        ?Request $request = null,
        ?Shipment $shipment = null,
    ): array {
        $map = new GridColumnMap([
            GridColumn::text('po_number'),
            GridColumn::text('pr_number'),
            GridColumn::text('material_name'),
            GridColumn::text('shape_specs'),
            GridColumn::number('shipped_qty'),
            GridColumn::number('actual_weight'),
            GridColumn::text('notes'),
        ]);

        $built = LocalGridRows::make($map, $items, static function (ShipmentItem $item, int $idx) use ($formatter, $request, $shipment): array {
            $po = $item->purchaseOrder;
            $prItem = $item->quotationItem?->prItem;
            $pr = $prItem?->purchaseRequisition;
            $poUrl = $po ? PortalPath::routePath('purchasing.purchase-orders.show', $po, $request) : null;
            $specParts = [__('purchasing.copy.shape').': '.($prItem?->shape ?? '-')];
            if ($prItem?->thickness) {
                $specParts[] = 'T: '.$prItem->thickness.'mm';
            }
            if ($prItem?->width) {
                $specParts[] = 'W: '.$prItem->width.'mm';
            }
            if ($prItem?->d_outer) {
                $specParts[] = 'OD: '.$prItem->d_outer.'mm';
            }
            if ($prItem?->length) {
                $specParts[] = 'L: '.$prItem->length.'mm';
            }
            $specs = implode(' | ', $specParts);

            $actions = [];
            if ($shipment !== null && $item->id !== null) {
                $actions[] = GridAction::make(
                    key: 'detail',
                    label: __('common.actions.details'),
                    url: PortalPath::routePath(
                        'purchasing.shipments.lines.show',
                        ['shipment' => $shipment, 'shipmentItem' => $item],
                        $request,
                    ),
                    primary: true,
                );
            }

            return GridResponse::row(
                id: 'ship-item-'.(string) ($item->id ?? ($idx + 1)),
                cells: [
                    'po_number' => $po && $poUrl
                        ? GridCells::link($po->po_number, $poUrl)
                        : GridCells::text($po?->po_number, $po?->po_number ?? '-'),
                    'pr_number' => $pr
                        ? GridCells::status(raw: (string) $pr->pr_number, label: (string) $pr->pr_number, tone: 'neutral')
                        : GridCells::text(null, '-'),
                    'material_name' => GridCells::text($prItem?->material_name, $prItem?->material_name ?? __('shipments.copy.material_item')),
                    'shape_specs' => GridCells::text($specs, $specs),
                    'shipped_qty' => GridCells::number($item->shipped_qty, formatted: $formatter->number(number_format((float) $item->shipped_qty), 'international').' pcs', maxDecimals: 0),
                    'actual_weight' => GridCells::number($item->actual_weight_kg, formatted: $formatter->number(NumberFormat::maxDecimals($item->actual_weight_kg), 'decimal').' Kg'),
                    'notes' => GridCells::text($item->notes, $item->notes ?: '-'),
                ],
                actions: $actions,
            );
        });

        return [
            'columns' => [
                ['field' => 'po_number', 'headerName' => __('shipments.copy.po_number'), 'type' => 'link', 'width' => 155, 'minWidth' => 135, 'sortable' => true, 'filter' => 'text', 'searchable' => true],
                ['field' => 'pr_number', 'headerName' => __('shipments.copy.pr_reference'), 'type' => 'status', 'width' => 145, 'minWidth' => 125, 'sortable' => true, 'filter' => 'text', 'searchable' => true],
                ['field' => 'material_name', 'headerName' => __('shipments.copy.material_name'), 'type' => 'text', 'minWidth' => 190, 'flex' => 1.5, 'sortable' => true, 'filter' => 'text', 'searchable' => true, 'nameColumn' => true],
                ['field' => 'shape_specs', 'headerName' => __('shipments.copy.shape_specs'), 'type' => 'text', 'minWidth' => 180, 'flex' => 1.2, 'sortable' => true, 'filter' => 'text', 'searchable' => true],
                ['field' => 'shipped_qty', 'headerName' => __('shipments.copy.shipped_qty'), 'type' => 'number', 'width' => 125, 'minWidth' => 110, 'sortable' => true, 'filter' => 'number'],
                ['field' => 'actual_weight', 'headerName' => __('shipments.copy.actual_weight'), 'type' => 'number', 'width' => 130, 'minWidth' => 115, 'sortable' => true, 'filter' => 'number'],
                ['field' => 'notes', 'headerName' => __('shipments.copy.item_notes'), 'type' => 'text', 'minWidth' => 150, 'flex' => 1, 'sortable' => true, 'filter' => 'text', 'searchable' => true],
            ],
            ...$built,
        ];
    }

    /**
     * @param  iterable<ShipmentItem>  $items
     * @return array{columns: list<array<string, mixed>>, rows: list<array<string, mixed>>, total: int, truncated: bool}
     */
    public static function supplierShipmentItems(
        iterable $items,
        RegionalDisplayFormatter $formatter,
        ?Request $request = null,
        ?Shipment $shipment = null,
    ): array {
        $map = new GridColumnMap([
            GridColumn::number('line_no'),
            GridColumn::text('po_number'),
            GridColumn::text('material_name'),
            GridColumn::number('shipped_qty'),
            GridColumn::number('actual_weight'),
            GridColumn::text('notes'),
        ]);

        $built = LocalGridRows::make($map, $items, static function (ShipmentItem $item, int $idx) use ($formatter, $request, $shipment): array {
            $po = $item->purchaseOrder;
            $prItem = $item->quotationItem?->prItem;
            $poUrl = $po ? PortalPath::routePath('supplier.purchase-orders.show', $po, $request) : null;

            $actions = [];
            if ($shipment !== null && $item->id !== null) {
                $actions[] = GridAction::make(
                    key: 'detail',
                    label: __('common.actions.details'),
                    url: PortalPath::routePath(
                        'supplier.shipments.lines.show',
                        ['shipment' => $shipment, 'shipmentItem' => $item],
                        $request,
                    ),
                    primary: true,
                );
            }

            return GridResponse::row(
                id: 'sup-ship-item-'.(string) ($item->id ?? ($idx + 1)),
                cells: [
                    'line_no' => GridCells::number($idx + 1, formatted: (string) ($idx + 1), maxDecimals: 0),
                    'po_number' => $po && $poUrl
                        ? GridCells::link($po->po_number, $poUrl)
                        : GridCells::text($po?->po_number, $po?->po_number ?? '-'),
                    'material_name' => GridCells::text($prItem?->material_name, $prItem?->material_name ?? __('shipments.copy.material')),
                    'shipped_qty' => GridCells::number($item->shipped_qty, formatted: $formatter->number(number_format((float) $item->shipped_qty), 'international').' pcs', maxDecimals: 0),
                    'actual_weight' => GridCells::number($item->actual_weight_kg, formatted: $formatter->number(NumberFormat::maxDecimals($item->actual_weight_kg), 'decimal').' Kg'),
                    'notes' => GridCells::text($item->notes, $item->notes ?: '-'),
                ],
                actions: $actions,
            );
        });

        return [
            'columns' => [
                ['field' => 'line_no', 'headerName' => __('shipments.copy.no'), 'type' => 'number', 'width' => 56, 'minWidth' => 52, 'sortable' => true, 'filter' => 'number'],
                ['field' => 'po_number', 'headerName' => __('shipments.copy.po_reference'), 'type' => 'link', 'width' => 160, 'minWidth' => 140, 'sortable' => true, 'filter' => 'text', 'searchable' => true],
                ['field' => 'material_name', 'headerName' => __('shipments.copy.material_name'), 'type' => 'text', 'minWidth' => 200, 'flex' => 1.6, 'sortable' => true, 'filter' => 'text', 'searchable' => true, 'nameColumn' => true],
                ['field' => 'shipped_qty', 'headerName' => __('shipments.copy.shipped_qty'), 'type' => 'number', 'width' => 130, 'minWidth' => 110, 'sortable' => true, 'filter' => 'number'],
                ['field' => 'actual_weight', 'headerName' => __('shipments.copy.actual_weight'), 'type' => 'number', 'width' => 135, 'minWidth' => 115, 'sortable' => true, 'filter' => 'number'],
                ['field' => 'notes', 'headerName' => __('shipments.copy.item_notes'), 'type' => 'text', 'minWidth' => 160, 'flex' => 1, 'sortable' => true, 'filter' => 'text', 'searchable' => true],
            ],
            ...$built,
        ];
    }

    /**
     * @param  iterable<SupplierChangeRequest>  $requests
     * @return array{columns: list<array<string, mixed>>, rows: list<array<string, mixed>>, total: int, truncated: bool}
     */
    public static function supplierContactHistory(
        iterable $requests,
        RegionalDisplayFormatter $formatter,
        ?User $vendor = null,
        ?Request $request = null,
    ): array {
        $map = new GridColumnMap([
            GridColumn::datetime('submitted_at'),
            GridColumn::text('proposed'),
            GridColumn::text('status'),
            GridColumn::datetime('reviewed_at'),
            GridColumn::text('notes'),
        ]);

        $built = LocalGridRows::make($map, $requests, static function (SupplierChangeRequest $item, int $idx) use ($formatter, $vendor, $request): array {
            $proposed = $item->proposed_data ?? [];
            $primary = (string) ($proposed['pic_name'] ?? '-');
            $details = [];
            if (filled($proposed['pic_email'] ?? null)) {
                $details[] = (string) $proposed['pic_email'];
            }
            if (filled($proposed['pic_phone'] ?? null)) {
                $details[] = (string) $proposed['pic_phone'];
            }
            foreach (SupplierChangeRequest::COMPANY_FIELDS as $companyField) {
                if (filled($proposed[$companyField] ?? null)) {
                    $details[] = __('supplier_contact.profile.'.$companyField).': '.$proposed[$companyField];
                }
            }
            $submittedAt = $item->requested_at ?? $item->created_at;

            $actions = [];
            if ($vendor !== null && $item->id !== null) {
                $actions[] = GridAction::make(
                    key: 'detail',
                    label: __('common.actions.details'),
                    url: PortalPath::routePath(
                        'purchasing.import-suppliers.history.show',
                        ['vendor' => $vendor, 'changeRequest' => $item],
                        $request,
                    ),
                    primary: true,
                );
            }

            return GridResponse::row(
                id: 'contact-req-'.(string) ($item->id ?? ($idx + 1)),
                cells: [
                    'submitted_at' => GridCells::datetime($submittedAt, formatted: $formatter->timestamp($submittedAt, 'datetime')),
                    'proposed' => GridCells::text(
                        raw: trim($primary.' '.implode(' ', $details)),
                        formatted: $primary,
                        subtitle: $details !== [] ? implode(' · ', $details) : null,
                    ),
                    'status' => GridCells::status(
                        raw: (string) $item->status,
                        label: StatusHelper::contactRequestLabel($item->status),
                        tone: StatusHelper::contactRequestTone($item->status),
                    ),
                    'reviewed_at' => $item->reviewed_at && $item->reviewer
                        ? GridCells::datetime(
                            $item->reviewed_at,
                            formatted: $formatter->timestamp($item->reviewed_at, 'datetime'),
                            subtitle: __('supplier_contact.common.by', ['name' => $item->reviewer->name]),
                        )
                        : GridCells::text(null, '-'),
                    'notes' => GridCells::text($item->review_notes, $item->review_notes ?: '-'),
                ],
                actions: $actions,
            );
        });

        return [
            'columns' => [
                ['field' => 'submitted_at', 'headerName' => __('supplier_contact.common.submitted_at'), 'type' => 'datetime', 'width' => 165, 'minWidth' => 145, 'sortable' => true, 'filter' => 'date'],
                ['field' => 'proposed', 'headerName' => __('supplier_contact.common.proposed'), 'type' => 'text', 'minWidth' => 230, 'flex' => 1.8, 'sortable' => true, 'filter' => 'text', 'searchable' => true, 'nameColumn' => true],
                ['field' => 'status', 'headerName' => __('supplier_contact.common.status'), 'type' => 'status', 'width' => 140, 'minWidth' => 120, 'sortable' => true, 'filter' => 'text', 'searchable' => true],
                ['field' => 'reviewed_at', 'headerName' => __('supplier_contact.common.reviewed'), 'type' => 'datetime', 'width' => 180, 'minWidth' => 155, 'sortable' => true, 'filter' => 'date'],
                ['field' => 'notes', 'headerName' => __('supplier_contact.common.notes'), 'type' => 'text', 'minWidth' => 170, 'flex' => 1.2, 'sortable' => true, 'filter' => 'text', 'searchable' => true],
            ],
            ...$built,
        ];
    }
}
