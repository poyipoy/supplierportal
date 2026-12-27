<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class SupplierScorecardSnapshot extends Model
{
    protected $fillable = [
        'supplier_id',
        'period_end_date',
        'window_months',
        'formula_version',
        'grade',
        'total_score',
        'price_score',
        'quality_score',
        'delivery_score',
        'quantity_score',
        'after_sales_score',
        'legality_score',
        'median_delivery_days',
        'evaluated_po_count',
        'is_normalized',
        'kpi_breakdown_json',
        'captured_at',
    ];

    protected function casts(): array
    {
        return [
            'period_end_date' => 'date',
            'window_months' => 'integer',
            'total_score' => 'decimal:2',
            'price_score' => 'decimal:2',
            'quality_score' => 'decimal:2',
            'delivery_score' => 'decimal:2',
            'quantity_score' => 'decimal:2',
            'after_sales_score' => 'decimal:2',
            'legality_score' => 'decimal:2',
            'median_delivery_days' => 'decimal:1',
            'evaluated_po_count' => 'integer',
            'is_normalized' => 'boolean',
            'kpi_breakdown_json' => 'array',
            'captured_at' => 'datetime',
        ];
    }

    public function supplier(): BelongsTo
    {
        return $this->belongsTo(User::class, 'supplier_id');
    }
}
