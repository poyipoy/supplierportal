<?php

namespace App\Models;

use App\Casts\LocalInvoiceStatusCast;
use App\Enums\LocalInvoiceStatus;
use App\Support\BusinessTime;
use App\Traits\HasHashids;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\Relations\MorphOne;

/**
 * @property string $status enum widened by raw SQL migrations
 */
class LocalInvoice extends Model
{
    use HasHashids;

    public const STATUS_WAITING_PHYSICAL_DOCUMENT = 'WAITING_PHYSICAL_DOCUMENT';

    public const STATUS_UNDER_VERIFICATION = 'UNDER_VERIFICATION';

    public const STATUS_NEED_REVISION = 'NEED_REVISION';

    public const STATUS_READY_TO_PAY = 'READY_TO_PAY';

    public const STATUS_PAID = 'PAID';

    public const STATUS_EXPIRED = 'EXPIRED';

    public const STATUS_REJECTED = 'REJECTED';

    public const STATUS_CANCELLED = 'CANCELLED';

    public const STATUSES = [
        self::STATUS_WAITING_PHYSICAL_DOCUMENT,
        self::STATUS_UNDER_VERIFICATION,
        self::STATUS_NEED_REVISION,
        self::STATUS_READY_TO_PAY,
        self::STATUS_PAID,
        self::STATUS_EXPIRED,
        self::STATUS_REJECTED,
        self::STATUS_CANCELLED,
    ];

    /** The supplier may submit these again under the same invoice number. */
    public const RECOVERABLE_STATUSES = [
        self::STATUS_CANCELLED,
        self::STATUS_EXPIRED,
    ];

    /** Their goods receipts are free again, so they no longer use the PO value. */
    public const RELEASED_STATUSES = [
        self::STATUS_REJECTED,
        self::STATUS_CANCELLED,
        self::STATUS_EXPIRED,
    ];

    public const MAX_MISSED_DELIVERIES = 2;

    public const MATCH_EXACT = 'EXACT_MATCH';

    public const MATCH_WITHIN_TOLERANCE = 'WITHIN_TOLERANCE';

    public const MATCH_VARIANCE_DETECTED = 'VARIANCE_DETECTED';

    public const MATCH_PO_CEILING_ONLY = 'PO_CEILING_ONLY';

    protected $fillable = [
        'submission_number',
        'supplier_id',
        'local_purchase_order_id',
        'invoice_number',
        'invoice_date',
        'po_source',
        'po_number',
        'internal_po_reference',
        'manual_po_number',
        'internal_gr_reference',
        'manual_gr_reference',
        'po_value_snapshot',
        'po_invoiced_snapshot',
        'po_remaining_snapshot',
        'expected_gr_dpp_amount',
        'gr_dpp_variance_amount',
        'three_way_match_status',
        'has_po_discrepancy',
        'currency',
        'invoice_amount',
        'tax_amount',
        'tax_invoice_number',
        'ppn_scheme',
        'submitted_ppn_amount',
        'scheduled_physical_delivery_date',
        'delivery_reminder_sent_at',
        'missed_delivery_count',
        'rescheduled_at',
        'rescheduled_by',
        'payment_term_days_snapshot',
        'revision_number',
        'status',
        'submitted_at',
        'physical_verified_at',
        'cashier_received_at',
        'cashier_received_by',
        'review_started_at',
        'approved_at',
        'ready_to_pay_at',
        'due_date',
        'payment_scheduled_at',
        'scheduled_payment_date',
        'completed_at',
        'paid_at',
        'expired_at',
        'created_at',
        'updated_at',
    ];

    protected function casts(): array
    {
        return [
            'status' => LocalInvoiceStatusCast::class,
            'invoice_date' => 'date',
            'invoice_amount' => 'decimal:2',
            'tax_amount' => 'decimal:2',
            'po_value_snapshot' => 'decimal:2',
            'po_invoiced_snapshot' => 'decimal:2',
            'po_remaining_snapshot' => 'decimal:2',
            'expected_gr_dpp_amount' => 'decimal:2',
            'gr_dpp_variance_amount' => 'decimal:2',
            'has_po_discrepancy' => 'boolean',
            'submitted_ppn_amount' => 'decimal:2',
            'scheduled_physical_delivery_date' => 'date',
            'delivery_reminder_sent_at' => 'datetime',
            'missed_delivery_count' => 'integer',
            'rescheduled_at' => 'datetime',
            'cashier_received_at' => 'datetime',
            'payment_term_days_snapshot' => 'integer',
            'revision_number' => 'integer',
            'submitted_at' => 'datetime',
            'physical_verified_at' => 'datetime',
            'review_started_at' => 'datetime',
            'approved_at' => 'datetime',
            'ready_to_pay_at' => 'datetime',
            'due_date' => 'date',
            'payment_scheduled_at' => 'datetime',
            'scheduled_payment_date' => 'date',
            'paid_at' => 'datetime',
            'completed_at' => 'datetime',
            'expired_at' => 'datetime',
        ];
    }

    public function supplier(): BelongsTo
    {
        return $this->belongsTo(User::class, 'supplier_id');
    }

    public function revisions(): HasMany
    {
        return $this->hasMany(LocalInvoiceRevision::class);
    }

    public function latestRevision(): HasOne
    {
        return $this->hasOne(LocalInvoiceRevision::class)->ofMany([
            'revision_number' => 'max',
        ]);
    }

    public function documents(): HasMany
    {
        return $this->hasMany(LocalInvoiceDocument::class);
    }

    public function receipt(): HasOne
    {
        return $this->hasOne(LocalInvoiceReceipt::class);
    }

    public function statusHistories(): HasMany
    {
        return $this->hasMany(LocalInvoiceStatusHistory::class);
    }

    public function physicalVerifications(): HasMany
    {
        return $this->hasMany(LocalInvoicePhysicalVerification::class);
    }

    public function verifications(): HasMany
    {
        return $this->hasMany(LocalInvoiceVerification::class);
    }

    public function currentVerification(): HasOne
    {
        return $this->hasOne(LocalInvoiceVerification::class)->ofMany([
            'revision_number' => 'max',
        ]);
    }

    public function paymentItem(): MorphOne
    {
        return $this->morphOne(PaymentItem::class, 'payable');
    }

    public function localPurchaseOrder(): BelongsTo
    {
        return $this->belongsTo(LocalPurchaseOrder::class, 'local_purchase_order_id');
    }

    public function goodsReceiptHistories(): HasMany
    {
        return $this->hasMany(LocalInvoiceGoodsReceipt::class);
    }

    public function activeGoodsReceiptHistories(): HasMany
    {
        return $this->hasMany(LocalInvoiceGoodsReceipt::class)->whereIn('state', [LocalInvoiceGoodsReceipt::STATE_RESERVED, LocalInvoiceGoodsReceipt::STATE_CONSUMED]);
    }

    public function voucher(): HasOne
    {
        return $this->hasOne(LocalInvoiceVoucher::class);
    }

    public function payment(): HasOne
    {
        return $this->hasOne(LocalInvoicePayment::class);
    }

    public function overpaymentRefund(): HasOne
    {
        return $this->hasOne(SupplierOverpaymentRefund::class, 'local_invoice_id');
    }

    /** A payment advice needs a recorded transfer; invoices paid before per-invoice settlement have none. */
    public function hasPaymentAdvice(): bool
    {
        return $this->payment?->transfers->isNotEmpty() ?? false;
    }

    public function statusEnum(): LocalInvoiceStatus
    {
        return LocalInvoiceStatus::tryFromWithLegacy((string) $this->status);
    }

    public function isPaid(): bool
    {
        return LocalInvoiceStatus::tryFromWithLegacyOrNull((string) $this->status) === LocalInvoiceStatus::PAID;
    }

    public function isExpired(): bool
    {
        return LocalInvoiceStatus::tryFromWithLegacyOrNull((string) $this->status) === LocalInvoiceStatus::EXPIRED;
    }

    public function isRecoverable(): bool
    {
        return in_array($this->status, self::RECOVERABLE_STATUSES, true);
    }

    public function isReadyToPay(): bool
    {
        return LocalInvoiceStatus::tryFromWithLegacyOrNull((string) $this->status) === LocalInvoiceStatus::READY_TO_PAY;
    }

    public function hasThreeWayVariance(): bool
    {
        return $this->three_way_match_status === self::MATCH_VARIANCE_DETECTED;
    }

    public function scopeEligibleForPaymentBatch($query)
    {
        return $query->whereIn('status', [self::STATUS_READY_TO_PAY, 'APPROVED']);
    }

    public function isOverdue(): bool
    {
        return ! $this->isPaid()
            && ! $this->isExpired()
            && $this->due_date !== null
            && $this->due_date->lt(BusinessTime::today());
    }

    public function getIsOverdueAttribute(): bool
    {
        return $this->isOverdue();
    }

    public function paymentCategory(): string
    {
        if ($this->isPaid()) {
            return __('local_invoice.payment_category.completed');
        }
        if ($this->isOverdue()) {
            return __('local_invoice.payment_category.overdue');
        }
        if ($this->due_date && $this->due_date->lt(BusinessTime::today()->addDays(7))) {
            return __('local_invoice.payment_category.due_soon');
        }

        if (($this->attributes['status'] ?? null) === 'PAYMENT_SCHEDULED' || $this->status === 'PAYMENT_SCHEDULED' || $this->scheduled_payment_date) {
            return __('local_invoice.payment_category.scheduled');
        }

        return $this->isReadyToPay()
            ? __('local_invoice.payment_category.ready')
            : __('local_invoice.payment_category.unscheduled');
    }

    public static function eventLabel(string $event): string
    {
        $events = [
            'submitted', 'resubmitted', 'physical_received', 'physical_verified',
            'delivery_missed', 'rescheduled', 'expired', 'revision_requested',
            'approved', 'payment_scheduled', 'partial_payment', 'overpaid',
            'refund_settled', 'completed', 'paid', 'cancelled', 'rejected',
        ];

        return in_array($event, $events, true)
            ? __('notifications.invoice.events.'.$event.'.title')
            : __('common.unknown');
    }

    public function effectivePaymentTermDays(): ?int
    {
        return $this->payment_term_days_snapshot ?? $this->supplier?->supplier?->payment_term_days;
    }

    public function remainingDays(): ?int
    {
        return $this->due_date ? (int) BusinessTime::today()->diffInDays($this->due_date, false) : null;
    }

    public function scopeOverdue(Builder $query): Builder
    {
        return $query->whereNotIn('status', [self::STATUS_PAID, 'COMPLETED', self::STATUS_EXPIRED])
            ->whereNotNull('due_date')
            ->whereDate('due_date', '<', BusinessTime::today()->toDateString());
    }

    public function scopeIsOverdue(Builder $query): Builder
    {
        return $this->scopeOverdue($query);
    }
}
