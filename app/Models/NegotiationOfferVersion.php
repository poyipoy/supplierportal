<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use LogicException;

class NegotiationOfferVersion extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = [
        'negotiation_thread_id',
        'offer_version',
        'party',
        'kind',
        'basis_offer_version',
        'currency',
        'exchange_rate_id',
        'rate_to_idr',
        'payment_terms',
        'note',
        'estimated_delivery',
        'validity_period',
        'response_due_date',
        'total_amount',
        'total_amount_idr',
        'content_hash',
        'created_by',
        'created_by_name',
    ];

    protected function casts(): array
    {
        return [
            'offer_version' => 'integer',
            'basis_offer_version' => 'integer',
            'rate_to_idr' => 'decimal:4',
            'estimated_delivery' => 'immutable_date',
            'validity_period' => 'immutable_date',
            'response_due_date' => 'immutable_date',
            'total_amount' => 'decimal:4',
            'total_amount_idr' => 'decimal:4',
            'created_at' => 'immutable_datetime',
        ];
    }

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('Negotiation offer versions are append-only.'));
        static::deleting(fn () => throw new LogicException('Negotiation offer versions are append-only.'));
    }

    public function thread(): BelongsTo
    {
        return $this->belongsTo(NegotiationThread::class, 'negotiation_thread_id');
    }

    public function lines(): HasMany
    {
        return $this->hasMany(NegotiationOfferVersionLine::class);
    }

    public function auditPayload(): array
    {
        return [
            'party' => $this->party,
            'kind' => $this->kind,
            'basis_offer_version' => $this->basis_offer_version,
            'response_due_date' => $this->response_due_date?->toDateString(),
            'note' => $this->note,
            'content_hash' => $this->content_hash,
        ];
    }
}
