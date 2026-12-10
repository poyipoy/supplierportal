<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use LogicException;

/**
 * Immutable historical benchmark computation captured before PO generation.
 */
class ReferencePriceCalculationSnapshot extends Model
{
    public const UPDATED_AT = null;

    public const STATUS_MATCHED = 'matched';

    public const STATUS_NOT_AVAILABLE = 'not_available';

    public const BASIS_CURRENT_YEAR_YTD = 'current_year_ytd';

    public const BASIS_HISTORICAL_YEAR = 'historical_year';

    protected $fillable = [
        'calculation_key',
        'material_master_id',
        'shape',
        'dimension_field',
        'raw_dimension',
        'rounded_dimension',
        'rule_id',
        'category_key_snapshot',
        'category_name_snapshot',
        'dimension_min_snapshot',
        'dimension_max_snapshot',
        'benchmark_year',
        'basis_scope',
        'history_as_of_at',
        'target_currency',
        'calculation_method',
        'weighted_average_price_per_kg',
        'lowest_price_per_kg',
        'highest_price_per_kg',
        'last_purchase_price_per_kg',
        'latest_po_at',
        'line_count',
        'po_count',
        'total_kg',
        'excluded_line_count',
        'excluded_total_kg',
        'status',
        'reason_code',
    ];

    protected function casts(): array
    {
        return [
            'raw_dimension' => 'decimal:4',
            'rounded_dimension' => 'integer',
            'dimension_min_snapshot' => 'integer',
            'dimension_max_snapshot' => 'integer',
            'benchmark_year' => 'integer',
            'history_as_of_at' => 'datetime',
            'latest_po_at' => 'datetime',
            'weighted_average_price_per_kg' => 'decimal:4',
            'lowest_price_per_kg' => 'decimal:4',
            'highest_price_per_kg' => 'decimal:4',
            'last_purchase_price_per_kg' => 'decimal:4',
            'line_count' => 'integer',
            'po_count' => 'integer',
            'total_kg' => 'decimal:4',
            'excluded_line_count' => 'integer',
            'excluded_total_kg' => 'decimal:4',
            'created_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('Reference price calculation snapshots are immutable.'));
        static::deleting(fn () => throw new LogicException('Reference price calculation snapshots are immutable.'));
    }

    public function materialMaster(): BelongsTo
    {
        return $this->belongsTo(MaterialMaster::class);
    }

    public function rule(): BelongsTo
    {
        return $this->belongsTo(ReferencePriceRule::class, 'rule_id');
    }

    public function sources(): HasMany
    {
        return $this->hasMany(ReferencePriceCalculationSource::class, 'calculation_snapshot_id');
    }
}
