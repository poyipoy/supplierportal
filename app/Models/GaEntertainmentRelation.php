<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class GaEntertainmentRelation extends Model
{
    protected $fillable = [
        'ga_entertainment_detail_id',
        'relation_name',
        'position',
        'company_name',
        'business_type',
        'sort_order',
    ];

    public function detail(): BelongsTo
    {
        return $this->belongsTo(GaEntertainmentDetail::class, 'ga_entertainment_detail_id');
    }
}
