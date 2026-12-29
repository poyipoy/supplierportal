<?php

namespace App\Models;

use App\Casts\LocalInvoicePaymentStatusCast;
use App\Enums\LocalInvoicePaymentStatus;
use App\Traits\HasHashids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class LocalInvoicePayment extends Model
{
    use HasHashids;

    public const STATUS_OPEN = 'OPEN';

    public const STATUS_CORRECTION_REQUIRED = 'CORRECTION_REQUIRED';

    public const STATUS_FINALIZED = 'FINALIZED';

    protected $fillable = [
        'local_invoice_id',
        'local_invoice_voucher_id',
        'payment_item_id',
        'expected_amount',
        'actual_paid_total',
        'status',
        'finalized_by',
        'finalized_at',
        'created_by',
        'updated_by',
        'created_at',
        'updated_at',
    ];

    protected function casts(): array
    {
        return [
            'status' => LocalInvoicePaymentStatusCast::class,
            'expected_amount' => 'decimal:2',
            'actual_paid_total' => 'decimal:2',
            'finalized_at' => 'datetime',
        ];
    }

    public function statusEnum(): LocalInvoicePaymentStatus
    {
        return LocalInvoicePaymentStatus::tryFromWithLegacy($this->status ?? self::STATUS_OPEN);
    }

    public function isOpen(): bool
    {
        return $this->statusEnum() === LocalInvoicePaymentStatus::OPEN;
    }

    public function isCorrectionRequired(): bool
    {
        return $this->statusEnum() === LocalInvoicePaymentStatus::CORRECTION_REQUIRED;
    }

    public function isFinalized(): bool
    {
        return $this->statusEnum() === LocalInvoicePaymentStatus::FINALIZED;
    }

    public function invoice(): BelongsTo
    {
        return $this->belongsTo(LocalInvoice::class, 'local_invoice_id');
    }

    public function voucher(): BelongsTo
    {
        return $this->belongsTo(LocalInvoiceVoucher::class, 'local_invoice_voucher_id');
    }

    public function item(): BelongsTo
    {
        return $this->belongsTo(PaymentItem::class, 'payment_item_id');
    }

    public function transfers(): HasMany
    {
        return $this->hasMany(LocalInvoicePaymentTransfer::class);
    }

    public function overpayment(): HasOne
    {
        return $this->hasOne(SupplierOverpaymentRefund::class);
    }
}
