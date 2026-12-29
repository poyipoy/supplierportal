<?php

namespace App\Models;

use App\Casts\QuotationStatusCast;
use App\Enums\QuotationStatus;
use App\Support\BusinessTime;
use App\Support\Procurement\SealedOffers;
use App\Support\StatusHelper;
use App\Traits\HasHashids;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;

/**
 * @property Carbon|null $submitted_at
 * @property Carbon|null $estimated_delivery
 * @property Carbon|null $validity_period
 * @property string $currency enum widened by raw SQL migrations
 * @property string $status enum widened by raw SQL migrations
 */
class Quotation extends Model
{
    use HasHashids, SoftDeletes;

    public const STATUS_DRAFT = 'draft';

    public const STATUS_SUBMITTED = 'submitted';

    public const STATUS_REVISION_REQUESTED = 'revision_requested';

    public const STATUS_ACCEPTED = 'accepted';

    public const STATUS_REJECTED = 'rejected';

    public const STATUS_ALL_UNAVAILABLE = 'all_unavailable';

    public const CHAT_STATUSES = [
        self::STATUS_SUBMITTED,
        self::STATUS_REVISION_REQUESTED,
        self::STATUS_ACCEPTED,
        self::STATUS_ALL_UNAVAILABLE,
    ];

    public const AWARD_ELIGIBLE_STATUSES = [
        self::STATUS_SUBMITTED,
        self::STATUS_ACCEPTED,
    ];

    protected static function booted(): void
    {
        static::saved(static fn () => PurchaseOrder::bumpTotalsCacheVersion());
        static::deleted(static fn () => PurchaseOrder::bumpTotalsCacheVersion());
        static::restored(static fn () => PurchaseOrder::bumpTotalsCacheVersion());
    }

    public function isAwardEligible(): bool
    {
        return in_array($this->status, self::AWARD_ELIGIBLE_STATUSES, true);
    }

    protected $fillable = [
        'pr_id',
        'supplier_id',
        'exchange_rate_id',
        'currency',
        'status',
        'submitted_at',
        'first_submitted_at',
        'reviewed_at',
        'reviewed_by',
        'reviewer_notes',
        'estimated_delivery',
        'payment_terms',
        'validity_period',
        'general_notes',
    ];

    protected function casts(): array
    {
        return [
            'status' => QuotationStatusCast::class,
            'submitted_at' => 'datetime',
            'first_submitted_at' => 'datetime',
            'reviewed_at' => 'datetime',
            'estimated_delivery' => 'date',
            'validity_period' => 'date',
        ];
    }

    public function statusEnum(): QuotationStatus
    {
        return QuotationStatus::tryFromWithLegacy($this->status ?? self::STATUS_DRAFT);
    }

    public function isExpired(): bool
    {
        return $this->validity_period !== null && $this->validity_period->lt(BusinessTime::today());
    }

    public function negotiationThread(): HasOne
    {
        return $this->hasOne(NegotiationThread::class);
    }

    public function scopeWithDisplayedOfferVersion(Builder $query): void
    {
        $query->addSelect([
            'displayed_offer_version' => NegotiationThread::select('current_offer_version')
                ->whereColumn('quotation_id', 'quotations.id'),
        ]);
    }

    public function displayedOfferVersion(): int
    {
        return (int) ($this->displayed_offer_version ?? 1);
    }

    /**
     * An item award or a Purchase Order (soft-deleted ones included) that refers
     * to this quotation freezes it: its review status may no longer change and
     * the supplier may no longer revise it. Callers that write hold the
     * requisition and quotation row locks before asking.
     */
    public function isReferencedByAwardOrPurchaseOrder(): bool
    {
        return $this->purchaseOrders()->withTrashed()->exists()
            || $this->referencingAwardsQuery()->exists();
    }

    /**
     * True when this offer's values must be hidden from $viewer: the
     * requisition is sealed and not opened, and the viewer is not the supplier
     * who owns the offer. Admin and Purchasing are not exempt.
     */
    public function isSealedFor(?User $viewer): bool
    {
        if ($viewer !== null && (int) $viewer->id === (int) $this->supplier_id) {
            return false;
        }

        $requisition = $this->relationLoaded('purchaseRequisition') && $this->purchaseRequisition !== null
            ? $this->purchaseRequisition
            : PurchaseRequisition::withTrashed()->find($this->pr_id);

        return $requisition?->hasSealedOffers() ?? false;
    }

    /** Only offers whose values may be read by someone other than their owner. */
    public function scopeUnsealed(Builder $query): void
    {
        SealedOffers::whereUnsealed($query, $query->qualifyColumn('pr_id'));
    }

    public function canRequestRevision(): bool
    {
        return in_array($this->status, [self::STATUS_SUBMITTED, self::STATUS_ALL_UNAVAILABLE], true)
            && ! $this->isReferencedByAwardOrPurchaseOrder();
    }

    /**
     * An expired quotation that only has un-PO'd item awards cannot be turned
     * into a PO until the supplier extends validity; allow Purchasing to
     * request a revision by releasing those un-PO'd awards.
     */
    public function canRequestValidityUpdateForExpiredAward(): bool
    {
        return $this->status === self::STATUS_SUBMITTED
            && $this->isExpired()
            && ! $this->purchaseOrders()->withTrashed()->exists()
            && $this->referencingAwardsQuery()->whereNull('purchase_order_id')->exists()
            && ! $this->referencingAwardsQuery()->whereNotNull('purchase_order_id')->exists();
    }

    /**
     * @return Builder<PrItemAward>
     */
    public function referencingAwardsQuery(): Builder
    {
        return PrItemAward::query()->where(function ($query): void {
            $query->where('quotation_id', $this->id)
                ->orWhereIn('quotation_item_id', $this->items()->select('id'));
        });
    }

    public function isDraft(): bool
    {
        return $this->status === self::STATUS_DRAFT;
    }

    public function isLocked(): bool
    {
        return ! in_array($this->status, [
            self::STATUS_DRAFT,
            self::STATUS_REVISION_REQUESTED,
        ], true);
    }

    public function canBeRevisedBySupplier(): bool
    {
        return in_array($this->status, [
            self::STATUS_DRAFT,
            self::STATUS_REVISION_REQUESTED,
        ], true);
    }

    public function canEditBy(User $user): bool
    {
        return $user->role === 'supplier'
            && $user->id === $this->supplier_id
            && $this->canBeRevisedBySupplier();
    }

    public function canApproveBy(User $user): bool
    {
        return $user->role === 'purchasing'
            && $this->status === self::STATUS_SUBMITTED
            && ! $this->isReferencedByAwardOrPurchaseOrder();
    }

    public function statusLabel(): string
    {
        return match ($this->status) {
            self::STATUS_DRAFT => __('purchasing.copy.draft'),
            self::STATUS_SUBMITTED => __('purchasing.copy.submitted'),
            self::STATUS_REVISION_REQUESTED => __('purchasing.copy.needs_revision'),
            self::STATUS_ACCEPTED => __('purchasing.copy.accepted'),
            self::STATUS_REJECTED => __('purchasing.copy.rejected'),
            self::STATUS_ALL_UNAVAILABLE => __('purchasing.copy.all_unavailable'),
            default => StatusHelper::quotationLabel((string) $this->status),
        };
    }

    public function statusBadgeClass(): string
    {
        return match ($this->status) {
            self::STATUS_DRAFT => 'bg-secondary',
            self::STATUS_SUBMITTED => 'bg-primary',
            self::STATUS_REVISION_REQUESTED => 'bg-warning text-dark',
            self::STATUS_ACCEPTED => 'bg-success',
            self::STATUS_REJECTED => 'bg-danger',
            self::STATUS_ALL_UNAVAILABLE => 'bg-secondary',
            default => 'bg-secondary',
        };
    }

    /**
     * Official quotation total: Offer Amounts stored on each item.  This is a
     * state-aware stored sum by design; QuotationItem::resolved_amount is a
     * display/compatibility accessor and must not turn a legacy zero into a
     * new financial total.
     */
    public function getTotalAmountAttribute(): float
    {
        $items = $this->relationLoaded('items')
            ? $this->items
            : $this->items()->get();

        return round((float) $items->sum(fn (QuotationItem $item) => $item->isAvailable()
            ? (float) ($item->amount ?? 0)
            : 0.0), 4, PHP_ROUND_HALF_UP);
    }

    public function getTotalIdrAttribute(): ?float
    {
        $rate = $this->relationLoaded('exchange_rate')
            ? $this->exchange_rate?->rate_to_idr
            : $this->exchange_rate()->value('rate_to_idr');

        if ($rate === null) {
            return null;
        }

        return round($this->total_amount * (float) $rate, 4, PHP_ROUND_HALF_UP);
    }

    // ─── Relationships ───

    public function purchaseRequisition(): BelongsTo
    {
        return $this->belongsTo(PurchaseRequisition::class, 'pr_id');
    }

    public function supplier(): BelongsTo
    {
        return $this->belongsTo(User::class, 'supplier_id');
    }

    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewed_by');
    }

    public function exchange_rate(): BelongsTo
    {
        return $this->belongsTo(ExchangeRate::class, 'exchange_rate_id');
    }

    public function exchangeRate(): BelongsTo
    {
        return $this->exchange_rate();
    }

    public function revisionDraft(): HasOne
    {
        return $this->hasOne(QuotationRevisionDraft::class);
    }

    public function items(): HasMany
    {
        return $this->hasMany(QuotationItem::class);
    }

    /**
     * Semua PO yang mencakup quotation ini (Many-to-Many).
     */
    public function purchaseOrders(): BelongsToMany
    {
        return $this->belongsToMany(PurchaseOrder::class, 'po_quotations', 'quotation_id', 'po_id')
            ->withTimestamps();
    }

    /**
     * Backward-compatible: ambil PO pertama.
     */
    public function getFirstPurchaseOrderAttribute(): ?PurchaseOrder
    {
        return $this->purchaseOrders->first();
    }

    public function attachments(): MorphMany
    {
        return $this->morphMany(Attachment::class, 'attachable');
    }

    /**
     * Determine if the quotation has at least one item marked as available.
     */
    public function hasAvailableItems(): bool
    {
        $items = $this->relationLoaded('items')
            ? $this->items
            : $this->items()->get();

        return $items->contains(fn (QuotationItem $item) => $item->isAvailable());
    }

    /**
     * Get the count of items marked as available.
     */
    public function availableItemsCount(): int
    {
        $items = $this->relationLoaded('items')
            ? $this->items
            : $this->items()->get();

        return $items->filter(fn (QuotationItem $item) => $item->isAvailable())->count();
    }
}
