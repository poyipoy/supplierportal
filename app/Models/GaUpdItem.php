<?php

namespace App\Models;

use App\Support\Money;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Individual expense line item on an UPD Employee / UPD Sales claim, rendered on
 * the A4 Landscape PERJALANAN DINAS DALAM / LUAR KOTA PDF sheet.
 */
class GaUpdItem extends Model
{
    public const ELIGIBILITY_E = 'E';

    public const ELIGIBILITY_NE = 'NE';

    public const ELIGIBILITY_CODES = [
        self::ELIGIBILITY_E,
        self::ELIGIBILITY_NE,
    ];

    protected $fillable = [
        'ga_claim_id',
        'sort_order',
        'item_date',
        'claim_description',
        'destination',
        'eligibility_code',
        'km_over_60',
        'km_before',
        'km_after',
        'km_net',
        'amount',
    ];

    protected function casts(): array
    {
        return [
            'ga_claim_id' => 'integer',
            'sort_order' => 'integer',
            'item_date' => 'date',
            'km_before' => 'decimal:2',
            'km_after' => 'decimal:2',
            'km_net' => 'decimal:2',
            'amount' => 'decimal:2',
        ];
    }

    /**
     * Authoritative BCMath net kilometer difference when both odometer readings exist.
     */
    public function computedNetKm(): ?string
    {
        if ($this->km_before === null || $this->km_after === null) {
            return null;
        }

        return Money::subtract((string) $this->km_after, (string) $this->km_before, 2);
    }

    public function claim(): BelongsTo
    {
        return $this->belongsTo(GaClaim::class, 'ga_claim_id');
    }
}
