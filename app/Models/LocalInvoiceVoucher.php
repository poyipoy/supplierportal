<?php

namespace App\Models;

use App\Support\Money;
use App\Traits\HasHashids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;

class LocalInvoiceVoucher extends Model
{
    use HasHashids;

    public const STATUS_DRAFT = 'DRAFT';

    public const STATUS_FINAL = 'FINAL';

    public const METHOD_BANK = 'BANK';

    public const METHOD_KAS = 'KAS';

    protected $fillable = [
        'local_invoice_id',
        'payment_batch_id',
        'payment_group_id',
        'payment_item_id',
        'voucher_number',
        'voucher_date',
        'payment_method',
        'status',
        'supplier_name_snapshot',
        'bank_name_snapshot',
        'bank_account_snapshot',
        'bank_account_holder_snapshot',
        'npwp_snapshot',
        'invoice_number_snapshot',
        'po_number_snapshot',
        'gr_references_snapshot',
        'dpp_snapshot',
        'ppn_snapshot',
        'pph_snapshot',
        'net_payable_snapshot',
        'amount',
        'terbilang_snapshot',
        'remarks_snapshot',
        'finalized_by',
        'finalized_at',
        'created_at',
        'updated_at',
    ];

    protected function casts(): array
    {
        return [
            'voucher_date' => 'date', 'dpp_snapshot' => 'decimal:2', 'ppn_snapshot' => 'decimal:2',
            'pph_snapshot' => 'decimal:2', 'net_payable_snapshot' => 'decimal:2', 'amount' => 'decimal:2',
            'finalized_at' => 'datetime',
        ];
    }

    /**
     * This voucher's part of the transfer fee. The fee is charged per payment group, which can carry several
     * vouchers; the shares add up to the group fee. It is information only: the settlement amount is not reduced.
     */
    public static function bankFeeShare(?object $group, int|string|null $paymentItemId): string
    {
        if (! $group || Money::compare($group->bank_fee, Money::ZERO) <= 0) {
            return Money::ZERO;
        }

        $weights = collect($group->activeItems ?? [])->mapWithKeys(fn ($item) => [$item->id => $item->amount])->all();

        return Money::allocate($group->bank_fee, $weights)[$paymentItemId] ?? Money::ZERO;
    }

    public function invoice(): BelongsTo
    {
        return $this->belongsTo(LocalInvoice::class, 'local_invoice_id');
    }

    public function batch(): BelongsTo
    {
        return $this->belongsTo(PaymentBatch::class, 'payment_batch_id');
    }

    public function group(): BelongsTo
    {
        return $this->belongsTo(PaymentGroup::class, 'payment_group_id');
    }

    public function item(): BelongsTo
    {
        return $this->belongsTo(PaymentItem::class, 'payment_item_id');
    }

    public function payment(): HasOne
    {
        return $this->hasOne(LocalInvoicePayment::class);
    }
}
