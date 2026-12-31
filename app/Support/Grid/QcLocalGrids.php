<?php

namespace App\Support\Grid;

use App\Enums\QcDefectType;
use App\Models\PrItem;
use App\Models\QcInspection;
use App\Models\QcItem;
use App\Services\RegionalDisplayFormatter;
use App\Support\NumberFormat;
use App\Support\PortalPath;
use App\Support\StatusHelper;

/**
 * Local-mode AG Grid payloads for the QC screens. QC never receives prices, amounts or rates.
 */
final class QcLocalGrids
{
    /** Heading of each QcItem::measurements() field, with its unit. */
    public const MEASUREMENT_HEADINGS = [
        'thickness' => 'qc.copy.thickness_mm',
        'd_inner' => 'qc.copy.inner_dia_mm',
        'd_outer' => 'qc.copy.outer_dia_mm',
        'width' => 'qc.copy.width_mm',
        'length' => 'qc.copy.length_mm',
        'weight' => 'qc.copy.weight_unit_kg',
    ];

    /**
     * The latest inspections on the QC dashboard; each row opens its report.
     *
     * @param  iterable<QcInspection>  $inspections  with purchaseOrder.supplier and inspector loaded
     * @return array{columns: list<array<string, mixed>>, rows: list<array<string, mixed>>, total: int, truncated: bool}
     */
    public static function recentInspections(iterable $inspections, RegionalDisplayFormatter $formatter): array
    {
        $map = new GridColumnMap([
            GridColumn::text('po_number'),
            GridColumn::text('supplier_name'),
            GridColumn::datetime('inspected_at'),
            GridColumn::enum('status', allowedValues: ['ok', 'ng']),
            GridColumn::text('inspector_name'),
        ]);

        $built = LocalGridRows::make($map, $inspections, static function (QcInspection $inspection) use ($formatter): array {
            $order = $inspection->purchaseOrder;
            $reportUrl = PortalPath::routePath('qc.inspections.show', $inspection);

            return GridResponse::row(
                id: (string) $inspection->getRouteKey(),
                cells: [
                    'po_number' => GridCells::link($order?->po_number, $reportUrl, $order?->po_number ?? '-'),
                    'supplier_name' => GridCells::text($order?->supplier?->name),
                    'inspected_at' => GridCells::datetime(
                        $inspection->inspected_at,
                        $inspection->inspected_at ? $formatter->timestamp($inspection->inspected_at, 'datetime_comma') : null,
                    ),
                    'status' => GridCells::status(
                        raw: (string) $inspection->status,
                        label: StatusHelper::qcLabel((string) $inspection->status),
                        tone: $inspection->status === 'ng' ? 'error' : 'success',
                        icon: $inspection->status === 'ng' ? 'circle-x' : 'circle-check',
                    ),
                    'inspector_name' => GridCells::text($inspection->inspector?->name),
                ],
                actions: [
                    GridAction::make(key: 'detail', label: __('common.actions.details'), url: $reportUrl, primary: true, tone: 'primary', icon: 'eye'),
                ],
            );
        });

        return [
            'columns' => [
                ['field' => 'po_number', 'headerName' => __('qc.copy.po_number'), 'type' => 'link', 'width' => 190, 'minWidth' => 150, 'sortable' => true, 'filter' => false],
                ['field' => 'supplier_name', 'headerName' => __('qc.copy.supplier_name'), 'type' => 'text', 'minWidth' => 165, 'flex' => 1, 'sortable' => true, 'filter' => false],
                ['field' => 'inspected_at', 'headerName' => __('qc.copy.inspection_date'), 'type' => 'datetime', 'width' => 190, 'minWidth' => 160, 'sortable' => true, 'filter' => false],
                ['field' => 'status', 'headerName' => __('qc.copy.status'), 'type' => 'status', 'width' => 120, 'minWidth' => 100, 'sortable' => true, 'filter' => false],
                ['field' => 'inspector_name', 'headerName' => __('qc.copy.inspected_by'), 'type' => 'text', 'width' => 190, 'minWidth' => 140, 'sortable' => true, 'filter' => false],
                ['field' => 'actions', 'headerName' => __('common.table.action'), 'type' => 'actions', 'width' => 130, 'minWidth' => 110, 'sortable' => false, 'filter' => false, 'align' => 'right'],
            ],
            ...$built,
        ];
    }

    /**
     * One row per inspected material: the result, its defect and what differs first, then every measurement with
     * the ordered value under it. Columns no material in this inspection uses are left out: the dimensions of
     * other shapes, and the defect type when nothing is NG.
     *
     * @param  iterable<QcItem>  $items  with prItem and shipmentItem.quotationItem.prItem loaded
     * @return array{columns: list<array<string, mixed>>, rows: list<array<string, mixed>>, total: int, truncated: bool}
     */
    public static function inspectionItems(iterable $items, RegionalDisplayFormatter $formatter): array
    {
        $fields = [...PrItem::DIMENSION_FIELDS, 'weight'];
        $map = new GridColumnMap([
            GridColumn::number('line_no'),
            GridColumn::text('material_name'),
            GridColumn::enum('result', allowedValues: ['ok', 'ng']),
            GridColumn::text('defect'),
            GridColumn::enum('difference', allowedValues: ['over', 'within']),
            GridColumn::text('shape'),
            GridColumn::number('quantity'),
            GridColumn::number('good_qty'),
            GridColumn::number('ng_qty'),
            ...array_map(static fn (string $field): GridColumn => GridColumn::number($field), $fields),
            GridColumn::number('consignment_weight'),
            GridColumn::text('notes'),
        ]);

        $measured = [];
        $defects = [];
        $built = LocalGridRows::make($map, $items, static function (QcItem $item, int $index) use ($fields, $formatter, &$measured, &$defects): array {
            $measurements = $item->measurements();
            $measured += $measurements;
            if ($item->status === 'ng') {
                $defects[(string) $item->defect_code] = true;
            }
            $prItem = $item->prItem;
            $quantity = $item->shipmentItem?->shipped_qty ?? $prItem?->quantity_value;
            $consignmentWeight = $item->shipmentItem?->actual_weight_kg;

            $cells = [
                'line_no' => GridCells::number($index + 1, (string) ($index + 1), 0),
                'material_name' => GridCells::text($prItem?->material_name),
                'result' => GridCells::status(
                    raw: (string) $item->status,
                    label: StatusHelper::qcLabel((string) $item->status),
                    tone: $item->status === 'ng' ? 'error' : 'success',
                    icon: $item->status === 'ng' ? 'circle-x' : 'circle-check',
                ),
                'defect' => GridCells::text($item->status === 'ng' ? $item->defect_code : null, $item->defectLabel()),
                'difference' => self::differenceCell($measurements),
                'shape' => GridCells::text($prItem?->shape, self::shapeLabel($prItem?->shape)),
                'quantity' => $quantity === null
                    ? GridCells::number(null)
                    : GridCells::number((int) $quantity, $formatter->number(number_format((int) $quantity), 'international').' pcs', 0),
                'good_qty' => $item->good_qty === null
                    ? GridCells::number(null)
                    : GridCells::number((int) $item->good_qty, $formatter->number(number_format((int) $item->good_qty), 'international').' pcs', 0),
                'ng_qty' => $item->ng_qty === null
                    ? GridCells::number(null)
                    : GridCells::number((int) $item->ng_qty, $formatter->number(number_format((int) $item->ng_qty), 'international').' pcs', 0),
                'consignment_weight' => $consignmentWeight === null
                    ? GridCells::number(null)
                    : GridCells::number($consignmentWeight, self::decimal($consignmentWeight, $formatter).' Kg', 4),
                'notes' => GridCells::text($item->notes),
            ];
            foreach ($fields as $field) {
                $cells[$field] = self::measurementCell($measurements[$field] ?? null, $formatter);
            }

            return GridResponse::row(
                id: 'qc-item-'.($item->id ?? $index + 1),
                cells: $cells,
                // Names the open arrow and the record tab it opens.
                mmtRef: $prItem?->material_name,
            );
        });

        $resultOptions = array_map(static fn (string $status): array => ['value' => $status, 'label' => StatusHelper::qcLabel($status)], ['ok', 'ng']);
        $defectOptions = [];
        foreach (QcDefectType::cases() as $type) {
            if (isset($defects[$type->value])) {
                $defectOptions[] = ['value' => $type->value, 'label' => $type->label()];
            }
        }
        $limit = ['percent' => QcItem::DIFFERENCE_LIMIT_PERCENT];

        return [
            'columns' => [
                // No filter input here: it would force the column to 140px for a two-digit number.
                ['field' => 'line_no', 'headerName' => __('qc.entry.line_no'), 'type' => 'number', 'width' => 60, 'minWidth' => 56, 'sortable' => true, 'filter' => false, 'pinned' => 'left', 'lockPinned' => true],
                ['field' => 'material_name', 'headerName' => __('qc.copy.material'), 'type' => 'text', 'width' => 200, 'minWidth' => 160, 'sortable' => true, 'filter' => 'text', 'searchable' => true, 'pinned' => 'left', 'nameColumn' => true],
                ['field' => 'result', 'headerName' => __('qc.record.result'), 'type' => 'status', 'width' => 110, 'minWidth' => 96, 'sortable' => true, 'filter' => 'select', 'filterOptions' => $resultOptions],
                ...($defects === [] ? [] : [
                    ['field' => 'defect', 'headerName' => __('qc.record.defect'), 'type' => 'text', 'width' => 195, 'minWidth' => 150, 'sortable' => true, 'filter' => $defectOptions === [] ? false : 'select', 'filterOptions' => $defectOptions],
                ]),
                ['field' => 'difference', 'headerName' => __('qc.record.difference'), 'type' => 'status', 'width' => 235, 'minWidth' => 170, 'sortable' => true, 'filter' => 'select', 'filterOptions' => [
                    ['value' => 'over', 'label' => __('qc.record.difference_over_option', $limit)],
                    ['value' => 'within', 'label' => __('qc.record.difference_within', $limit)],
                ]],
                ...self::measurementColumns($measured),
                ['field' => 'shape', 'headerName' => __('qc.copy.shape'), 'type' => 'text', 'width' => 110, 'minWidth' => 96, 'sortable' => true, 'filter' => 'text', 'searchable' => true],
                ['field' => 'quantity', 'headerName' => __('qc.copy.consignment_qty'), 'type' => 'number', 'width' => 135, 'minWidth' => 115, 'sortable' => true, 'filter' => 'number'],
                ['field' => 'good_qty', 'headerName' => __('qc.entry.good_qty'), 'type' => 'number', 'width' => 115, 'minWidth' => 96, 'sortable' => true, 'filter' => 'number'],
                ['field' => 'ng_qty', 'headerName' => __('qc.entry.ng_qty'), 'type' => 'number', 'width' => 110, 'minWidth' => 92, 'sortable' => true, 'filter' => 'number'],
                ['field' => 'consignment_weight', 'headerName' => __('qc.copy.shipment_actual_weight'), 'type' => 'number', 'width' => 165, 'minWidth' => 140, 'sortable' => true, 'filter' => 'number'],
                ['field' => 'notes', 'headerName' => __('qc.record.notes'), 'type' => 'text', 'minWidth' => 200, 'flex' => 1, 'sortable' => true, 'filter' => 'text', 'searchable' => true],
            ],
            ...$built,
        ];
    }

    /**
     * @param  array<string, array{differs: bool, percent: ?string}>  $measurements
     * @return array<string, mixed>
     */
    private static function differenceCell(array $measurements): array
    {
        $over = array_keys(array_filter($measurements, static fn (array $line): bool => $line['differs']));
        if ($over !== []) {
            return GridCells::status(
                raw: 'over',
                label: __('qc.record.difference_over', [
                    'percent' => QcItem::DIFFERENCE_LIMIT_PERCENT,
                    'measurements' => implode(', ', array_map(self::measurementLabel(...), $over)),
                ]),
                tone: 'warning',
                icon: 'triangle-alert',
            );
        }

        $compared = array_filter($measurements, static fn (array $line): bool => $line['percent'] !== null);

        // Plain text, so the chips left in this column are the ones that need a look.
        return $compared === []
            ? GridCells::text(null, __('qc.record.difference_none'))
            : GridCells::text('within', __('qc.record.difference_within', ['percent' => QcItem::DIFFERENCE_LIMIT_PERCENT]));
    }

    /**
     * @param  array{actual: ?string, ordered: ?string, display: ?string, requested: ?string, percent: ?string, differs: bool}|null  $line
     * @return array<string, mixed>
     */
    private static function measurementCell(?array $line, RegionalDisplayFormatter $formatter): array
    {
        if ($line === null) {
            return GridCells::number(null);
        }

        $notes = [];
        if ($line['display'] !== null) {
            $ordered = self::decimal($line['display'], $formatter);
            $notes[] = $line['differs']
                ? __('qc.record.ordered_difference', ['value' => $ordered, 'percent' => self::signed((string) $line['percent'], $formatter)])
                : __('qc.record.ordered', ['value' => $ordered]);
            if ($line['requested'] !== null && $line['requested'] !== $line['display']) {
                $notes[] = __('qc.copy.requested_value', ['value' => self::decimal($line['requested'], $formatter)]);
            }
        }

        return GridCells::number(
            raw: $line['actual'],
            formatted: $line['actual'] === null ? null : self::decimal($line['actual'], $formatter),
            maxDecimals: 4,
            subtitle: $notes === [] ? null : implode(' · ', $notes),
            subtitleTone: $line['differs'] ? 'warning' : null,
        );
    }

    /**
     * @param  array<string, mixed>  $measured  measurement keys used by at least one material
     * @return list<array<string, mixed>>
     */
    private static function measurementColumns(array $measured): array
    {
        $columns = [];
        foreach (self::MEASUREMENT_HEADINGS as $field => $heading) {
            if ($field === 'weight' || array_key_exists($field, $measured)) {
                $columns[] = ['field' => $field, 'headerName' => __($heading), 'type' => 'number', 'width' => 170, 'minWidth' => 130, 'sortable' => true, 'filter' => 'number', 'align' => 'right', 'stacked' => true];
            }
        }

        return $columns;
    }

    private static function measurementLabel(string $field): string
    {
        return $field === 'weight' ? __('qc.copy.weight_unit') : PrItem::dimensionLabel($field);
    }

    private static function shapeLabel(?string $shape): ?string
    {
        $canonical = PrItem::canonicalShape($shape);

        return $canonical === null ? $shape : PrItem::shapeLabel($canonical);
    }

    public static function decimal(string|float|int $value, RegionalDisplayFormatter $formatter): string
    {
        // An ordered length range arrives as text; the formatter leaves anything that is not a number alone.
        return $formatter->number(is_numeric($value) ? NumberFormat::maxDecimals($value, 4) : (string) $value, 'decimal');
    }

    public static function signed(string $percent, RegionalDisplayFormatter $formatter): string
    {
        return (str_starts_with($percent, '-') ? '' : '+').$formatter->number($percent, 'decimal');
    }
}
