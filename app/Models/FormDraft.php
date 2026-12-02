<?php

namespace App\Models;

use App\Traits\HasHashids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Owner-only draft of a claim, settlement or payment voucher form. Drafts never
 * appear in Finance, DRP or report queries: they live outside the financial tables.
 */
class FormDraft extends Model
{
    use HasHashids;

    public const FORM_GA_CLAIM = 'ga_claim';

    public const FORM_GA_SETTLEMENT = 'ga_advance_settlement';

    public const FORM_PAYMENT_VOUCHER = 'payment_voucher';

    public const FORMS = [
        self::FORM_GA_CLAIM,
        self::FORM_GA_SETTLEMENT,
        self::FORM_PAYMENT_VOUCHER,
    ];

    protected $fillable = [
        'user_id',
        'form_key',
        'ga_claim_id',
        'payload',
        'summary',
        'version',
    ];

    protected function casts(): array
    {
        return [
            'payload' => 'array',
            'version' => 'integer',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function gaClaim(): BelongsTo
    {
        return $this->belongsTo(GaClaim::class);
    }

    public function documents(): HasMany
    {
        return $this->hasMany(FormDraftDocument::class)->orderBy('id');
    }

    public function isOwnedBy(User $user): bool
    {
        return (int) $this->user_id === (int) $user->id;
    }

    public function value(string $key, mixed $default = null): mixed
    {
        return data_get($this->payload ?? [], $key, $default);
    }
}
