<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/**
 * Immutable source line captured for a historical reference calculation snapshot.
 */
class ReferencePriceCalculationSource extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = [
        'calculation_snapshot_id',
        'source_type',
        'purchase_order_id',
        'quotation_item_id',
        'benchmark_line_id',
        'po_number_snapshot',
        'supplier_name_snapshot',
        'po_created_at',
        'source_currency',
        'source_price_per_kg',
        'source_kg',
        'raw_dimension',
        'rounded_dimension',
        'annual_rate_year',
        'source_rate_value',
        'source_rate_revision',
        'target_rate_value',
        'target_rate_revision',
        'converted_price_per_kg',
        'converted_total_amount',
        'is_excluded',
        'exclusion_reason',
    ];

    protected function casts(): array
    {
        return [
            'po_created_at' => 'datetime',
            'source_price_per_kg' => 'decimal:4',
            'source_kg' => 'decimal:4',
            'raw_dimension' => 'decimal:4',
            'rounded_dimension' => 'integer',
            'annual_rate_year' => 'integer',
            'source_rate_value' => 'decimal:6',
            'source_rate_revision' => 'integer',
            'target_rate_value' => 'decimal:6',
            'target_rate_revision' => 'integer',
            'converted_price_per_kg' => 'decimal:4',
            'converted_total_amount' => 'decimal:4',
            'is_excluded' => 'boolean',
            'created_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('Reference price calculation sources are immutable.'));
        static::deleting(fn () => throw new LogicException('Reference price calculation sources are immutable.'));
    }

    public function snapshot(): BelongsTo
    {
        return $this->belongsTo(ReferencePriceCalculationSnapshot::class, 'calculation_snapshot_id');
    }

    public function purchaseOrder(): BelongsTo
    {
        return $this->belongsTo(PurchaseOrder::class);
    }

    public function quotationItem(): BelongsTo
    {
        return $this->belongsTo(QuotationItem::class);
    }

    public function benchmarkLine(): BelongsTo
    {
        return $this->belongsTo(HistoricalBenchmarkLine::class);
    }
}
