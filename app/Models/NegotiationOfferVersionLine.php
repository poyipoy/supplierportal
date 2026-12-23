<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

class NegotiationOfferVersionLine extends Model
{
    public $timestamps = false;

    protected $fillable = [
        'negotiation_offer_version_id',
        'pr_item_id',
        'material_name',
        'shape',
        'requested_qty',
        'is_available',
        'qty',
        'price_per_kg',
        'weight_per_unit',
        'total_weight_kg',
        'amount',
        'dimensions',
        'notes',
    ];

    protected function casts(): array
    {
        return [
            'requested_qty' => 'integer',
            'is_available' => 'boolean',
            'qty' => 'integer',
            'price_per_kg' => 'decimal:4',
            'weight_per_unit' => 'decimal:4',
            'total_weight_kg' => 'decimal:4',
            'amount' => 'decimal:4',
            'dimensions' => 'array',
        ];
    }

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('Negotiation offer lines are append-only.'));
        static::deleting(fn () => throw new LogicException('Negotiation offer lines are append-only.'));
    }

    public function version(): BelongsTo
    {
        return $this->belongsTo(NegotiationOfferVersion::class, 'negotiation_offer_version_id');
    }
}
