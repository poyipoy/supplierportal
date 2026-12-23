<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

class NegotiationAuditEvent extends Model
{
    public $timestamps = false;

    protected $fillable = [
        'negotiation_thread_id',
        'seq',
        'event',
        'offer_version',
        'actor_id',
        'actor_name',
        'actor_side',
        'actor_role',
        'session_ref',
        'device_hash',
        'ip_address',
        'user_agent',
        'idempotency_key',
        'request_fingerprint',
        'payload',
        'prev_hash',
        'event_hash',
        'hash_key_id',
        'occurred_at',
    ];

    protected function casts(): array
    {
        return [
            'seq' => 'integer',
            'offer_version' => 'integer',
            'actor_id' => 'integer',
            'payload' => 'array',
            'occurred_at' => 'immutable_datetime',
        ];
    }

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('Negotiation audit events are append-only.'));
        static::deleting(fn () => throw new LogicException('Negotiation audit events are append-only.'));
    }

    public function thread(): BelongsTo
    {
        return $this->belongsTo(NegotiationThread::class, 'negotiation_thread_id');
    }
}
