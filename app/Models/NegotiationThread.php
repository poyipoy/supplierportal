<?php

namespace App\Models;

use App\Enums\NegotiationStatus;
use App\Enums\NegotiationTurn;
use App\Support\BusinessTime;
use App\Traits\HasHashids;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class NegotiationThread extends Model
{
    use HasHashids;

    private const DEADLINE_COLUMNS = [
        NegotiationStatus::SUBMITTED->value => 'validity_until',
        NegotiationStatus::PENDING_APPROVAL->value => 'validity_until',
        NegotiationStatus::COUNTERED->value => 'response_due_date',
    ];

    protected $attributes = [
        'status' => NegotiationStatus::DRAFT->value,
        'turn' => NegotiationTurn::SUPPLIER->value,
        'current_offer_version' => 0,
        'audit_seq' => 0,
    ];

    protected $fillable = [
        'quotation_id',
        'pr_id',
        'supplier_id',
        'conversation_id',
        'current_offer_version',
        'validity_until',
        'response_due_date',
        'approval_requested_by',
        'approval_requested_at',
        'agreed_offer_version',
        'agreed_by',
        'agreed_at',
        'audit_seq',
        'audit_head_hash',
    ];

    protected function casts(): array
    {
        return [
            'status' => NegotiationStatus::class,
            'turn' => NegotiationTurn::class,
            'turn_started_at' => 'immutable_datetime',
            'current_offer_version' => 'integer',
            'validity_until' => 'immutable_date',
            'response_due_date' => 'immutable_date',
            'approval_requested_at' => 'immutable_datetime',
            'agreed_offer_version' => 'integer',
            'agreed_at' => 'immutable_datetime',
            'audit_seq' => 'integer',
        ];
    }

    public function quotation(): BelongsTo
    {
        return $this->belongsTo(Quotation::class)->withTrashed();
    }

    public function purchaseRequisition(): BelongsTo
    {
        return $this->belongsTo(PurchaseRequisition::class, 'pr_id');
    }

    public function supplier(): BelongsTo
    {
        return $this->belongsTo(User::class, 'supplier_id');
    }

    public function conversation(): BelongsTo
    {
        return $this->belongsTo(Conversation::class);
    }

    public function versions(): HasMany
    {
        return $this->hasMany(NegotiationOfferVersion::class);
    }

    public function auditEvents(): HasMany
    {
        return $this->hasMany(NegotiationAuditEvent::class);
    }

    public function effectiveStatus(): NegotiationStatus
    {
        $column = self::DEADLINE_COLUMNS[$this->status->value] ?? null;
        $deadline = $column === null ? null : $this->{$column};

        return $deadline !== null && $deadline->toDateString() < BusinessTime::today()->toDateString()
            ? NegotiationStatus::EXPIRED
            : $this->status;
    }

    public function scopeWhereEffectiveStatus(Builder $query, NegotiationStatus $status): Builder
    {
        $statusColumn = $this->qualifyColumn('status');
        $today = BusinessTime::today()->toDateString();

        if ($status === NegotiationStatus::EXPIRED) {
            return $query->where(function (Builder $expired) use ($statusColumn, $today): void {
                $expired->where($statusColumn, NegotiationStatus::EXPIRED->value);

                foreach (self::DEADLINE_COLUMNS as $storedStatus => $deadlineColumn) {
                    $expired->orWhere(fn (Builder $branch) => $branch
                        ->where($statusColumn, $storedStatus)
                        ->where($this->qualifyColumn($deadlineColumn), '<', $today));
                }
            });
        }

        $query->where($statusColumn, $status->value);
        $column = self::DEADLINE_COLUMNS[$status->value] ?? null;

        if ($column !== null) {
            $deadline = $this->qualifyColumn($column);
            $query->where(fn (Builder $active) => $active->whereNull($deadline)->orWhere($deadline, '>=', $today));
        }

        return $query;
    }

    public function lockReason(): ?string
    {
        $requisition = $this->purchaseRequisition;

        if ($requisition === null || $requisition->isCancelled()) {
            return 'PR_CANCELLED';
        }

        $quotation = $this->quotation;
        if (! $quotation->isReferencedByAwardOrPurchaseOrder()) {
            return null;
        }

        $issued = $quotation->purchaseOrders()->withTrashed()->exists()
            || $quotation->referencingAwardsQuery()->whereNotNull('purchase_order_id')->exists();

        return $issued ? 'PO_ISSUED' : 'AWARDED';
    }
}
