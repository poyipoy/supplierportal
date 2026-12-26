<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/**
 * Append-only bidding history of a purchase requisition. Rows are inserted,
 * never updated or deleted through the application.
 */
class PrBiddingEvent extends Model
{
    public const UPDATED_AT = null;

    public const DEADLINE_SET = 'deadline_set';

    public const DEADLINE_EXTENDED = 'deadline_extended';

    public const OFFERS_OPENED = 'offers_opened';

    protected $fillable = ['pr_id', 'event', 'payload', 'reason', 'actor_id'];

    protected function casts(): array
    {
        return ['payload' => 'array', 'created_at' => 'datetime'];
    }

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('Bidding events are append-only.'));
        static::deleting(fn () => throw new LogicException('Bidding events are append-only.'));
    }

    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'actor_id');
    }
}
