<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Daftar nominatif data for one entertainment event. The value is not stored here:
 * it is the claim amount (Entertainment Sales) or the settlement realization
 * (ENTERTAINMENT advance), so there is a single source for it.
 */
class GaEntertainmentDetail extends Model
{
    protected $fillable = [
        'ga_claim_id',
        'given_on',
        'entertainment_type',
        'entertainment_type_note',
        'venue_name',
        'venue_address',
        'business_purpose',
        'internal_participants',
        'recorded_by',
    ];

    protected function casts(): array
    {
        return [
            'given_on' => 'date',
        ];
    }

    public function claim(): BelongsTo
    {
        return $this->belongsTo(GaClaim::class, 'ga_claim_id');
    }

    public function relations(): HasMany
    {
        return $this->hasMany(GaEntertainmentRelation::class)->orderBy('sort_order')->orderBy('id');
    }

    public static function typeLabel(?string $type, ?string $locale = null): string
    {
        if ($type === null || $type === '') {
            return '-';
        }

        $key = 'ga.entertainment.types.'.$type;

        return trans()->has($key, $locale) ? __($key, [], $locale) : $type;
    }

    public function typeDisplay(?string $locale = null): string
    {
        $label = self::typeLabel($this->entertainment_type, $locale);

        return filled($this->entertainment_type_note) ? $label.' ('.$this->entertainment_type_note.')' : $label;
    }
}
