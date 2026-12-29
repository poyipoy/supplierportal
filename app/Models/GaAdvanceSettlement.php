<?php

namespace App\Models;

use App\Enums\GaAdvanceSettlementStatus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Pertanggungjawaban (LPJ) of a disbursed Advance Payment request. The outcome is
 * derived from the realization amount, never chosen by the user.
 *
 * @property string $status enum widened by raw SQL migrations
 */
class GaAdvanceSettlement extends Model
{
    public const OUTCOME_REFUND = 'REFUND';

    public const OUTCOME_SHORTFALL = 'SHORTFALL';

    public const OUTCOME_BALANCED = 'BALANCED';

    public const OUTCOMES = [self::OUTCOME_REFUND, self::OUTCOME_SHORTFALL, self::OUTCOME_BALANCED];

    protected $fillable = [
        'advance_claim_id',
        'status',
        'outcome',
        'advance_amount',
        'realization_amount',
        'difference_amount',
        'refund_transfer_date',
        'shortfall_bank_account_id',
        'shortfall_note',
        'shortfall_claim_id',
        'remarks',
        'revision_number',
        'revision_reason',
        'submitted_by',
        'submitted_at',
        'ga_approved_by',
        'ga_approved_at',
        'ga_edited_by',
        'ga_edited_at',
        'verified_by',
        'verified_at',
        'completed_at',
    ];

    protected function casts(): array
    {
        return [
            'advance_amount' => 'decimal:2',
            'realization_amount' => 'decimal:2',
            'difference_amount' => 'decimal:2',
            'refund_transfer_date' => 'date',
            'revision_number' => 'integer',
            'submitted_at' => 'datetime',
            'ga_approved_at' => 'datetime',
            'ga_edited_at' => 'datetime',
            'verified_at' => 'datetime',
            'completed_at' => 'datetime',
        ];
    }

    public function statusEnum(): GaAdvanceSettlementStatus
    {
        return GaAdvanceSettlementStatus::from((string) $this->status);
    }

    public static function outcomeLabel(?string $outcome): string
    {
        return $outcome === null ? '-' : __('ga.settlement.outcomes.'.strtolower($outcome));
    }

    public function advanceClaim(): BelongsTo
    {
        return $this->belongsTo(GaClaim::class, 'advance_claim_id');
    }

    public function shortfallClaim(): BelongsTo
    {
        return $this->belongsTo(GaClaim::class, 'shortfall_claim_id');
    }

    public function shortfallBankAccount(): BelongsTo
    {
        return $this->belongsTo(EmployeeBankAccount::class, 'shortfall_bank_account_id');
    }

    public function submitter(): BelongsTo
    {
        return $this->belongsTo(User::class, 'submitted_by');
    }

    public function gaApprover(): BelongsTo
    {
        return $this->belongsTo(User::class, 'ga_approved_by');
    }

    public function gaEditor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'ga_edited_by');
    }

    public function isEditedByGa(): bool
    {
        return $this->ga_edited_at !== null;
    }

    public function isPendingGa(): bool
    {
        return $this->status === GaAdvanceSettlementStatus::PENDING_GA->value;
    }

    public function verifier(): BelongsTo
    {
        return $this->belongsTo(User::class, 'verified_by');
    }

    public function histories(): HasMany
    {
        return $this->hasMany(GaAdvanceSettlementHistory::class)->orderBy('id');
    }

    public function documents(): HasMany
    {
        return $this->hasMany(GaClaimDocument::class, 'ga_advance_settlement_id')->orderBy('id');
    }

    public function isEditableBySubmitter(): bool
    {
        return $this->status === GaAdvanceSettlementStatus::NEED_REVISION->value;
    }
}
