<?php

namespace App\Models;

use App\Casts\GaClaimStatusCast;
use App\Enums\GaClaimStatus;
use App\Traits\HasHashids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\Relations\MorphOne;

class GaClaim extends Model
{
    use HasHashids;

    public const STATUS_SUBMITTED = 'SUBMITTED';

    public const STATUS_PENDING_DEPT_HEAD = 'PENDING_DEPT_HEAD';

    public const STATUS_BASIC_VERIFIED = 'BASIC_VERIFIED';

    public const STATUS_UNDER_VERIFICATION = 'UNDER_VERIFICATION';

    public const STATUS_NEED_REVISION = 'NEED_REVISION';

    public const STATUS_READY_TO_PAY = 'READY_TO_PAY';

    public const STATUS_PAID = 'PAID';

    public const STATUS_CANCELLED = 'CANCELLED';

    public const FROZEN_BANK_STATUSES = [
        self::STATUS_PENDING_DEPT_HEAD,
        self::STATUS_BASIC_VERIFIED,
        self::STATUS_UNDER_VERIFICATION,
        self::STATUS_READY_TO_PAY,
    ];

    public const ADVANCE_PERSONAL = 'PERSONAL';

    public const ADVANCE_ENTERTAINMENT = 'ENTERTAINMENT';

    public const ADVANCE_CATEGORIES = [self::ADVANCE_PERSONAL, self::ADVANCE_ENTERTAINMENT];

    public const TYPE_ENTERTAINMENT_SALES = 'Entertainment Sales';

    public const TYPE_BUSINESS_TRAVEL = 'Business Travel';

    public const TYPE_REIMBURSE_CLAIM = 'Reimburse/Claim';

    public const TYPE_UPD_EMPLOYEE = 'UPD Employee';

    public const TYPE_UPD_SALES = 'UPD Sales';

    public const TYPE_ADVANCE_PAYMENT = 'Advance Payment';

    public const CLAIM_TYPES = [
        self::TYPE_ENTERTAINMENT_SALES,
        self::TYPE_BUSINESS_TRAVEL,
        self::TYPE_REIMBURSE_CLAIM,
        self::TYPE_UPD_EMPLOYEE,
        self::TYPE_UPD_SALES,
        self::TYPE_ADVANCE_PAYMENT,
    ];

    /**
     * Pass a locale for fixed-language documents (vouchers and receipts print in English).
     */
    public static function claimTypeLabel(string $type, ?string $locale = null): string
    {
        $key = match ($type) {
            self::TYPE_ENTERTAINMENT_SALES => 'ga.types.entertainment_sales',
            self::TYPE_BUSINESS_TRAVEL => 'ga.types.business_travel',
            self::TYPE_REIMBURSE_CLAIM => 'ga.types.reimbursement',
            self::TYPE_UPD_EMPLOYEE => 'ga.types.upd_employee',
            self::TYPE_UPD_SALES => 'ga.types.upd_sales',
            self::TYPE_ADVANCE_PAYMENT => 'ga.types.advance_payment',
            default => null,
        };

        return $key === null ? $type : __($key, [], $locale);
    }

    public static function eventLabel(string $event): string
    {
        return match ($event) {
            'submitted' => __('ga.events.submitted'),
            'resubmitted' => __('ga.events.resubmitted'),
            'basic_verified' => __('ga.events.basic_verified'),
            'dept_head_approved' => __('ga.events.dept_head_approved'),
            'dept_head_rejected' => __('ga.events.dept_head_rejected'),
            'dept_head_escalated_approved' => __('ga.events.dept_head_escalated_approved'),
            'dept_head_escalated_rejected' => __('ga.events.dept_head_escalated_rejected'),
            'approved' => __('ga.events.approved'),
            'revision_requested', 'ga_revision_requested' => __('ga.events.revision_requested'),
            'paid' => __('ga.events.paid'),
            'cancelled' => __('ga.events.cancelled'),
            default => __('common.unknown'),
        };
    }

    protected $fillable = [
        'claim_number',
        'employee_id',
        'department_id',
        'dept_head_employee_id',
        'employee_bank_account_id',
        'claim_type',
        'advance_category',
        'advance_claim_id',
        'claim_date',
        'amount',
        'description',
        'status',
        'revision_number',
        'revision_reason',
        'submitted_by',
        'submitted_at',
        'basic_verified_by',
        'basic_verified_at',
        'dept_head_approved_by',
        'dept_head_approved_at',
        'dept_head_rejected_by',
        'dept_head_rejected_at',
        'dept_head_escalated',
        'finance_verified_by',
        'finance_verified_at',
        'ready_to_pay_at',
        'paid_at',
        'approved_bank_snapshot',
        'approved_bank_hash',
        'created_at',
        'updated_at',
    ];

    protected function casts(): array
    {
        return [
            'department_id' => 'integer',
            'dept_head_employee_id' => 'integer',
            'status' => GaClaimStatusCast::class,
            'claim_date' => 'date',
            'amount' => 'decimal:2',
            'approved_bank_snapshot' => 'array',
            'revision_number' => 'integer',
            'submitted_at' => 'datetime',
            'basic_verified_at' => 'datetime',
            'dept_head_approved_at' => 'datetime',
            'dept_head_rejected_at' => 'datetime',
            'dept_head_escalated' => 'boolean',
            'finance_verified_at' => 'datetime',
            'ready_to_pay_at' => 'datetime',
            'paid_at' => 'datetime',
        ];
    }

    public function statusEnum(): GaClaimStatus
    {
        return GaClaimStatus::tryFromWithLegacy((string) $this->status);
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }

    public function department(): BelongsTo
    {
        return $this->belongsTo(Department::class, 'department_id');
    }

    public function resolvedDepartmentName(): ?string
    {
        $department = $this->relationLoaded('department')
            ? $this->department
            : ($this->department_id !== null ? $this->department()->first() : null);

        if ($department !== null) {
            return $department->name;
        }

        $employee = $this->relationLoaded('employee') ? $this->employee : $this->employee()->first();
        $fallback = trim((string) ($employee?->department ?? ''));

        return $fallback !== '' ? $fallback : null;
    }

    public function bankAccount(): BelongsTo
    {
        return $this->belongsTo(EmployeeBankAccount::class, 'employee_bank_account_id');
    }

    /**
     * Authoritative destination bank details for display across screens, receipts, and DRP lists.
     * Precedence: Finance-approved immutable snapshot -> bound EmployeeBankAccount -> Employee primary mirror.
     *
     * @return array{bank_name: string, account_number: string, account_holder_name: string, label: ?string}
     */
    public function resolvedBankDetails(): array
    {
        $bound = $this->relationLoaded('bankAccount')
            ? $this->bankAccount
            : ($this->employee_bank_account_id ? $this->bankAccount()->first() : null);

        $snapshot = $this->approved_bank_snapshot;
        if (is_array($snapshot)) {
            $bankName = trim((string) ($snapshot['bank_name'] ?? ''));
            $accountNumber = trim((string) ($snapshot['account_number'] ?? ''));
            $holderName = trim((string) ($snapshot['account_holder_name'] ?? ''));
            if ($bankName !== '' && $accountNumber !== '' && $holderName !== '') {
                return [
                    'bank_name' => $bankName,
                    'account_number' => $accountNumber,
                    'account_holder_name' => $holderName,
                    'label' => $bound?->label,
                ];
            }
        }

        if ($bound !== null) {
            $details = $bound->bankDetails();

            return [
                'bank_name' => $details['bank_name'],
                'account_number' => $details['account_number'],
                'account_holder_name' => $details['account_holder_name'],
                'label' => $bound->label,
            ];
        }

        $employee = $this->relationLoaded('employee') ? $this->employee : $this->employee()->first();
        $details = $employee ? $employee->bankDetails() : array_fill_keys(Employee::BANK_FIELDS, '');

        return [
            'bank_name' => $details['bank_name'],
            'account_number' => $details['account_number'],
            'account_holder_name' => $details['account_holder_name'],
            'label' => null,
        ];
    }

    public function submitter(): BelongsTo
    {
        return $this->belongsTo(User::class, 'submitted_by');
    }

    public function deptHeadEmployee(): BelongsTo
    {
        return $this->belongsTo(Employee::class, 'dept_head_employee_id');
    }

    public function deptHeadApprover(): BelongsTo
    {
        return $this->belongsTo(User::class, 'dept_head_approved_by');
    }

    public function deptHeadRejector(): BelongsTo
    {
        return $this->belongsTo(User::class, 'dept_head_rejected_by');
    }

    public function receipt(): HasOne
    {
        return $this->hasOne(GaClaimReceipt::class);
    }

    public function documents(): HasMany
    {
        return $this->hasMany(GaClaimDocument::class);
    }

    public function statusHistories(): HasMany
    {
        return $this->hasMany(GaClaimStatusHistory::class);
    }

    public function paymentItem(): MorphOne
    {
        return $this->morphOne(PaymentItem::class, 'payable');
    }

    public function paymentVoucher(): HasOne
    {
        return $this->hasOne(PaymentVoucher::class, 'ga_claim_id');
    }

    public function entertainmentDetail(): HasOne
    {
        return $this->hasOne(GaEntertainmentDetail::class, 'ga_claim_id');
    }

    /** Settlement of this advance request (only for advance requests). */
    public function advanceSettlement(): HasOne
    {
        return $this->hasOne(GaAdvanceSettlement::class, 'advance_claim_id');
    }

    /** The advance request a shortfall reimbursement belongs to. */
    public function advanceClaim(): BelongsTo
    {
        return $this->belongsTo(self::class, 'advance_claim_id');
    }

    public function shortfallClaims(): HasMany
    {
        return $this->hasMany(self::class, 'advance_claim_id');
    }

    public function isEntertainmentSales(): bool
    {
        return $this->claim_type === self::TYPE_ENTERTAINMENT_SALES;
    }

    public function isAdvanceRequest(): bool
    {
        return $this->claim_type === self::TYPE_ADVANCE_PAYMENT && $this->advance_claim_id === null;
    }

    public function isAdvanceShortfall(): bool
    {
        return $this->claim_type === self::TYPE_ADVANCE_PAYMENT && $this->advance_claim_id !== null;
    }

    public static function requiresDeptHeadApproval(string $claimType, ?int $advanceClaimId = null): bool
    {
        return $claimType === self::TYPE_ADVANCE_PAYMENT && $advanceClaimId === null;
    }

    public function isPendingDeptHead(): bool
    {
        return GaClaimStatus::tryFromWithLegacyOrNull((string) $this->status) === GaClaimStatus::PENDING_DEPT_HEAD;
    }

    public function requiresDeptHeadEscalation(?Department $department = null): bool
    {
        if (! $this->isAdvanceRequest()) {
            return false;
        }

        if ((bool) $this->dept_head_escalated) {
            return true;
        }

        $dept = $department ?? ($this->relationLoaded('department')
            ? $this->department
            : ($this->department_id !== null ? $this->department()->first() : null));

        return $dept !== null
            && $dept->head_employee_id !== null
            && (int) $dept->head_employee_id === (int) $this->employee_id;
    }

    public function isScopedToDepartmentHead(User $user): bool
    {
        if (! $user->isAuthenticationEligible() || $user->isSupplier() || ! $this->isAdvanceRequest()) {
            return false;
        }

        if ((int) ($this->dept_head_approved_by ?? 0) === (int) $user->id
            || (int) ($this->dept_head_rejected_by ?? 0) === (int) $user->id) {
            return true;
        }

        if ($this->department_id === null) {
            return false;
        }

        return in_array((int) $this->department_id, $user->headedActiveDepartmentIds(), true);
    }

    /**
     * Types whose voucher is issued at submission even for self-service claimants
     * (business decision 30 Nov 2026); Finance controls them when building the DRP.
     */
    /**
     * Display-only Advance Payment state (not stored): awaiting_dept_head,
     * awaiting_disbursement, open, processing, settled or cancelled. Null for other claims.
     */
    public function advanceState(): ?string
    {
        if (! $this->isAdvanceRequest()) {
            return null;
        }
        if ($this->status === self::STATUS_CANCELLED) {
            return 'cancelled';
        }
        if ($this->status === self::STATUS_PENDING_DEPT_HEAD) {
            return 'awaiting_dept_head';
        }
        if ($this->status !== self::STATUS_PAID) {
            return 'awaiting_disbursement';
        }
        $settlement = $this->relationLoaded('advanceSettlement') ? $this->advanceSettlement : $this->advanceSettlement()->first();

        return match ($settlement?->status) {
            'COMPLETED' => 'settled',
            'SUBMITTED', 'AWAITING_PAYMENT' => 'processing',
            default => 'open',
        };
    }

    public static function issuesVoucherOnSubmit(string $claimType): bool
    {
        return in_array($claimType, [self::TYPE_ENTERTAINMENT_SALES, self::TYPE_ADVANCE_PAYMENT], true);
    }

    public static function advanceCategoryLabel(?string $category, ?string $locale = null): string
    {
        return match ($category) {
            self::ADVANCE_PERSONAL => __('ga.advance.categories.personal', [], $locale),
            self::ADVANCE_ENTERTAINMENT => __('ga.advance.categories.entertainment', [], $locale),
            default => '',
        };
    }

    /** "Advance Payment · Personal", "Advance Payment · Kekurangan dana", or the plain type label. */
    public function typeDisplay(?string $locale = null): string
    {
        $label = self::claimTypeLabel((string) $this->claim_type, $locale);
        if ($this->isAdvanceShortfall()) {
            return $label.' · '.__('ga.advance.shortfall_label', [], $locale);
        }
        if ($this->advance_category !== null) {
            return $label.' · '.self::advanceCategoryLabel($this->advance_category, $locale);
        }

        return $label;
    }

    /**
     * Advance requests that still block a new request for the employee: not cancelled
     * and whose settlement is not completed (including requests not yet disbursed).
     */
    public function scopeOpenAdvanceRequestsFor($query, int $employeeId)
    {
        return $query->where('employee_id', $employeeId)
            ->where('claim_type', self::TYPE_ADVANCE_PAYMENT)
            ->whereNull('advance_claim_id')
            ->where('status', '!=', self::STATUS_CANCELLED)
            ->whereDoesntHave('advanceSettlement', fn ($settlement) => $settlement->where('status', 'COMPLETED'));
    }

    public function isOwnedByUser(User $user): bool
    {
        if ((int) $this->submitted_by === (int) $user->id) {
            return true;
        }

        $employee = $this->relationLoaded('employee') ? $this->employee : $this->employee()->first();

        return $employee !== null
            && $employee->user_id !== null
            && (int) $employee->user_id === (int) $user->id;
    }

    public function isReadyToPay(): bool
    {
        return GaClaimStatus::tryFromWithLegacyOrNull((string) $this->status) === GaClaimStatus::READY_TO_PAY;
    }

    public function scopeEligibleForPaymentBatch($query)
    {
        return $query->where('status', self::STATUS_READY_TO_PAY)
            ->whereDoesntHave('paymentItem', function ($q) {
                $q->where('status', PaymentItem::STATUS_ACTIVE)
                    ->whereHas('group', fn ($g) => $g->where('status', PaymentGroup::STATUS_UNPAID)
                        ->whereHas('batch', fn ($b) => $b->whereIn('status', PaymentBatch::ACTIVE_STATUSES))
                    );
            });
    }

    public function isPaid(): bool
    {
        return GaClaimStatus::tryFromWithLegacyOrNull((string) $this->status) === GaClaimStatus::PAID;
    }
}
