<?php

namespace App\Models;

use App\Casts\SupplierBankAccountStatusCast;
use App\Enums\SupplierBankAccountStatus;
use App\Support\BankTransferMapping;
use App\Traits\HasHashids;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class SupplierBankAccount extends Model
{
    use HasHashids;

    public const STATUS_PENDING = 'PENDING';

    public const STATUS_VERIFIED = 'VERIFIED';

    public const STATUS_REJECTED = 'REJECTED';

    public const STATUS_INACTIVE = 'INACTIVE';

    protected $fillable = [
        'supplier_id',
        'bank_name',
        'account_number',
        'account_holder_name',
        'status',
        'verified_by',
        'verified_at',
        'activated_at',
        'deactivated_at',
    ];

    protected function casts(): array
    {
        return [
            'status' => SupplierBankAccountStatusCast::class,
            'verified_at' => 'datetime',
            'activated_at' => 'datetime',
            'deactivated_at' => 'datetime',
        ];
    }

    public function statusEnum(): SupplierBankAccountStatus
    {
        return SupplierBankAccountStatus::tryFromWithLegacy($this->status ?? self::STATUS_PENDING);
    }

    // ─── Relationships ───

    public function supplier(): BelongsTo
    {
        return $this->belongsTo(User::class, 'supplier_id');
    }

    public function verifier(): BelongsTo
    {
        return $this->belongsTo(User::class, 'verified_by');
    }

    // ─── Scopes ───

    public function scopeVerified(Builder $query): Builder
    {
        return $query->where('status', self::STATUS_VERIFIED);
    }

    public function scopePending(Builder $query): Builder
    {
        return $query->where('status', self::STATUS_PENDING);
    }

    // ─── Helpers ───

    public function isVerified(): bool
    {
        return $this->status === self::STATUS_VERIFIED;
    }

    public function isBca(): bool
    {
        return BankTransferMapping::isBca((string) $this->bank_name);
    }

    public function getAccountHolderAttribute(): ?string
    {
        return $this->account_holder_name;
    }
}
