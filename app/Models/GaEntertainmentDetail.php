<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Daftar nominatif row for one entertainment event belonging to a claim
 * (Entertainment Sales claim or ENTERTAINMENT advance settlement).
 */
class GaEntertainmentDetail extends Model
{
    protected $fillable = [
        'ga_claim_id',
        'sort_order',
        'given_on',
        'entertainment_type',
        'entertainment_type_note',
        'venue_name',
        'venue_address',
        'amount',
        'total_person',
        'business_purpose',
        'internal_participants',
        'recorded_by',
    ];

    protected function casts(): array
    {
        return [
            'sort_order' => 'integer',
            'given_on' => 'date',
            'amount' => 'decimal:2',
            'total_person' => 'integer',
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
