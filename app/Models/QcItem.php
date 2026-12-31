<?php

namespace App\Models;

use App\Enums\QcDefectType;
use App\Support\NumberFormat;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class QcItem extends Model
{
    /** A measurement further than this from the ordered value is marked for the reader. It never decides OK or NG. */
    public const DIFFERENCE_LIMIT_PERCENT = 5;

    protected $fillable = [
        'inspection_id',
        'shipment_item_id',
        'pr_item_id',
        'actual_thickness',
        'actual_d_inner',
        'actual_d_outer',
        'actual_width',
        'actual_length',
        'actual_weight',
        'status',
        'defect_code',
        'good_qty',
        'ng_qty',
        'notes',
    ];

    protected function casts(): array
    {
        return [
            'actual_thickness' => 'decimal:4',
            'actual_d_inner' => 'decimal:4',
            'actual_d_outer' => 'decimal:4',
            'actual_width' => 'decimal:4',
            'actual_length' => 'decimal:4',
            'actual_weight' => 'decimal:4',
            'good_qty' => 'integer',
            'ng_qty' => 'integer',
        ];
    }

    /** The defect type for the reader: null for an OK material, "Not recorded" for an inspection older than the types. */
    public function defectLabel(): ?string
    {
        return $this->status === 'ng'
            ? QcDefectType::labelFor($this->defect_code) ?? __('qc.record.defect_not_recorded')
            : null;
    }

    /**
     * Measured against ordered, per dimension the shape uses plus weight per unit. Ordered is the size and weight the PO
     * buys (QC-01: the offer when it differs from the request); a row without a shipment line uses the PR.
     * A dimension outside the shape only appears when an older inspection measured it anyway.
     *
     * @return array<string, array{actual: ?string, ordered: ?string, display: ?string, requested: ?string, percent: ?string, differs: bool}>
     */
    public function measurements(): array
    {
        $prItem = $this->prItem;
        $quotationItem = $this->shipmentItem?->quotationItem;
        $specification = $quotationItem === null ? [] : [...$quotationItem->orderedSpecification(), 'weight' => $quotationItem->orderedWeight()];
        $relevant = PrItem::relevantDimensionFields(PrItem::canonicalShape($prItem?->shape));
        $normalize = fn ($value): ?string => $value === null || $value === '' ? null : NumberFormat::maxDecimals($value, 4);

        $measurements = [];
        foreach ([...PrItem::DIMENSION_FIELDS, 'weight'] as $field) {
            $actual = $normalize($this->{'actual_'.$field});
            if ($field !== 'weight' && $actual === null && ! in_array($field, $relevant, true)) {
                continue;
            }

            $requested = $normalize($field === 'weight' ? $prItem?->weight_needed : $prItem?->{$field});
            $ordered = $specification[$field] ?? ['value' => $requested, 'display' => $requested, 'requested' => $requested];
            $measurements[$field] = [
                'actual' => $actual,
                'ordered' => $ordered['value'],
                'display' => $ordered['display'] === '-' ? null : $ordered['display'],
                'requested' => $ordered['requested'],
                ...self::difference($actual, $ordered['value']),
            ];
        }

        return $measurements;
    }

    /**
     * @return array{percent: ?string, differs: bool}
     */
    private static function difference(?string $actual, ?string $ordered): array
    {
        if ($actual === null || $ordered === null || bccomp($ordered, '0', 4) <= 0) {
            return ['percent' => null, 'differs' => false];
        }

        $delta = bcmul(bcsub($actual, $ordered, 4), '100', 4);
        $limit = bcmul($ordered, (string) self::DIFFERENCE_LIMIT_PERCENT, 4);

        return [
            'percent' => NumberFormat::maxDecimals(bcdiv($delta, $ordered, 6), 2),
            // Compared without dividing, so a value exactly at the limit stays inside it.
            'differs' => bccomp(ltrim($delta, '-'), $limit, 4) > 0,
        ];
    }

    // ─── Relationships ───

    public function inspection(): BelongsTo
    {
        return $this->belongsTo(QcInspection::class, 'inspection_id');
    }

    public function shipmentItem(): BelongsTo
    {
        return $this->belongsTo(ShipmentItem::class, 'shipment_item_id');
    }

    /** @return BelongsTo<PrItem, $this> */
    public function prItem(): BelongsTo
    {
        return $this->belongsTo(PrItem::class, 'pr_item_id');
    }
}
