<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class GaAdvanceSettlementHistory extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = [
        'ga_advance_settlement_id',
        'from_status',
        'to_status',
        'event',
        'actor_id',
        'notes',
        'snapshot',
        'created_at',
    ];

    protected function casts(): array
    {
        return [
            'snapshot' => 'array',
            'created_at' => 'datetime',
        ];
    }

    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'actor_id');
    }
}
