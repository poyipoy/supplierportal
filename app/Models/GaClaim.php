<?php

namespace App\Models;

use App\Casts\GaClaimStatusCast;
use App\Enums\GaAdvanceSettlementStatus;
use App\Enums\GaClaimStatus;
use App\Services\Ga\DeptHeadApprovalPolicyService;
use App\Support\BusinessTime;
use App\Support\Pdf\FormDocument;
use App\Traits\HasHashids;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\Relations\MorphOne;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * @property string $claim_type enum widened by raw SQL migrations
 * @property string $status enum widened by raw SQL migrations
 */
class GaClaim extends Model
{
    use HasHashids;

    /** Lazily queried disbursement date when scopeWithDisbursedOn() was not used. */
    private bool $disbursedOnResolved = false;

    private ?string $disbursedOnValue = null;

    public const STATUS_SUBMITTED = 'SUBMITTED';

    public const STATUS_PENDING_DEPT_HEAD = 'PENDING_DEPT_HEAD';

    public const STATUS_PENDING_GA = 'PENDING_GA';

    public const STATUS_BASIC_VERIFIED = 'BASIC_VERIFIED';

    public const STATUS_UNDER_VERIFICATION = 'UNDER_VERIFICATION';

    public const STATUS_NEED_REVISION = 'NEED_REVISION';

    public const STATUS_READY_TO_PAY = 'READY_TO_PAY';

    public const STATUS_PAID = 'PAID';

    public const STATUS_CANCELLED = 'CANCELLED';

    public const FROZEN_BANK_STATUSES = [
        self::STATUS_PENDING_DEPT_HEAD,
        self::STATUS_PENDING_GA,
        self::STATUS_BASIC_VERIFIED,
        self::STATUS_UNDER_VERIFICATION,
        self::STATUS_READY_TO_PAY,
    ];

    public const ADVANCE_PERSONAL = 'PERSONAL';

    public const ADVANCE_ENTERTAINMENT = 'ENTERTAINMENT';

    public const ADVANCE_CATEGORIES = [self::ADVANCE_PERSONAL, self::ADVANCE_ENTERTAINMENT];

    /** Display-only Advance Payment states: advanceState() and its SQL twin scopeWhereAdvanceState(). */
    public const ADVANCE_STATE_AWAITING_DEPT_HEAD = 'awaiting_dept_head';

    public const ADVANCE_STATE_AWAITING_DISBURSEMENT = 'awaiting_disbursement';

    /** Disbursed; settlement not yet submitted or returned for revision. */
    public const ADVANCE_STATE_OPEN = 'open';

    /** Entertainment advance settlement submitted and waiting for GA approval. */
    public const ADVANCE_STATE_AWAITING_GA = 'awaiting_ga';

    public const ADVANCE_STATE_AWAITING_FINANCE = 'awaiting_finance';

    public const ADVANCE_STATE_AWAITING_SHORTFALL_PAYMENT = 'awaiting_shortfall_payment';

    public const ADVANCE_STATE_SETTLED = 'settled';

    public const ADVANCE_STATE_CANCELLED = 'cancelled';

    public const ADVANCE_STATES = [
        self::ADVANCE_STATE_AWAITING_DEPT_HEAD,
        self::ADVANCE_STATE_AWAITING_DISBURSEMENT,
        self::ADVANCE_STATE_OPEN,
        self::ADVANCE_STATE_AWAITING_GA,
        self::ADVANCE_STATE_AWAITING_FINANCE,
        self::ADVANCE_STATE_AWAITING_SHORTFALL_PAYMENT,
        self::ADVANCE_STATE_SETTLED,
        self::ADVANCE_STATE_CANCELLED,
    ];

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
     * Claim types that wait for GA approval (PENDING_GA) before Finance or the DRP (decision
     * 4 Dec 2026). Reimburse/Claim and Advance Payment requests are not GA-gated; an
     * Entertainment advance is gated at its settlement instead (requiresGaSettlementApproval()).
     */
    public const GA_APPROVAL_CLAIM_TYPES = [
        self::TYPE_ENTERTAINMENT_SALES,
        self::TYPE_BUSINESS_TRAVEL,
        self::TYPE_UPD_EMPLOYEE,
        self::TYPE_UPD_SALES,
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
            'dept_head_bypassed' => __('ga.events.dept_head_bypassed'),
            'ga_approved' => __('ga.events.ga_approved'),
            'ga_rejected' => __('ga.events.ga_rejected'),
            'ga_edited' => __('ga.events.ga_edited'),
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
        'payee_user_id',
        'department_id',
        'dept_head_employee_id',
        'employee_bank_account_id',
        'claim_type',
        'advance_category',
        'advance_claim_id',
        'company_branch',
        'upd_period',
        'upd_npk',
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
        'ga_approved_by',
        'ga_approved_at',
        'ga_rejected_by',
        'ga_rejected_at',
        'ga_edited_by',
        'ga_edited_at',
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
            'payee_user_id' => 'integer',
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
            'ga_approved_at' => 'datetime',
            'ga_rejected_at' => 'datetime',
            'ga_edited_at' => 'datetime',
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

    public function payeeUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'payee_user_id');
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

    public function gaApprover(): BelongsTo
    {
        return $this->belongsTo(User::class, 'ga_approved_by');
    }

    public function gaRejector(): BelongsTo
    {
        return $this->belongsTo(User::class, 'ga_rejected_by');
    }

    public function gaEditor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'ga_edited_by');
    }

    public function isEditedByGa(): bool
    {
        return $this->ga_edited_at !== null;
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
        return $this->hasOne(GaEntertainmentDetail::class, 'ga_claim_id')
            ->orderBy('sort_order')
            ->orderBy('id');
    }

    public function entertainmentDetails(): HasMany
    {
        return $this->hasMany(GaEntertainmentDetail::class, 'ga_claim_id')
            ->orderBy('sort_order')
            ->orderBy('id');
    }

    public function updItems(): HasMany
    {
        return $this->hasMany(GaUpdItem::class, 'ga_claim_id')
            ->orderBy('sort_order')
            ->orderBy('id');
    }

    public function isUpd(): bool
    {
        return in_array($this->claim_type, [self::TYPE_UPD_EMPLOYEE, self::TYPE_UPD_SALES], true);
    }

    public function usesUpdVoucher(): bool
    {
        return $this->isUpd();
    }

    /**
     * Entertainment nominative events belonging to this claim (or to its parent advance request for shortfall claims).
     *
     * @return Collection<int, GaEntertainmentDetail>
     */
    public function resolvedEntertainmentDetails(): Collection
    {
        $source = $this->isAdvanceShortfall()
            ? ($this->relationLoaded('advanceClaim') ? $this->advanceClaim : $this->advanceClaim()->first())
            : $this;

        if (! $source instanceof self) {
            return collect();
        }

        if ($source->relationLoaded('entertainmentDetails')) {
            return $source->entertainmentDetails;
        }

        return $source->entertainmentDetails()->with('relations')->get();
    }

    public function resolvedCompanyBranch(): string
    {
        return FormDocument::normalizeBranch($this->company_branch);
    }

    public function usesEntertainmentNominativeVoucher(): bool
    {
        if ($this->isEntertainmentSales()) {
            return true;
        }

        return $this->isAdvanceShortfall()
            && $this->advance_category === self::ADVANCE_ENTERTAINMENT;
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

    public static function requiresDeptHeadApproval(string $claimType, ?int $advanceClaimId = null, ?Department $department = null): bool
    {
        return app(DeptHeadApprovalPolicyService::class)->requiresFor(
            claimType: $claimType,
            department: $department,
            advanceClaimId: $advanceClaimId,
        );
    }

    public function isPendingDeptHead(): bool
    {
        return GaClaimStatus::tryFromWithLegacyOrNull((string) $this->status) === GaClaimStatus::PENDING_DEPT_HEAD;
    }

    /** Rollback switch for new submissions; claims already PENDING_GA stay decidable when it is off. */
    public static function gaApprovalEnabled(): bool
    {
        return (bool) config('ga_claims.ga_approval.enabled', true);
    }

    /** Whether a newly submitted or resubmitted claim of this type must wait in PENDING_GA. */
    public static function requiresGaApproval(string $claimType, ?int $advanceClaimId = null): bool
    {
        return self::gaApprovalEnabled()
            && $advanceClaimId === null
            && in_array($claimType, self::GA_APPROVAL_CLAIM_TYPES, true);
    }

    /** Whether a settlement submitted now for this advance must wait in PENDING_GA. */
    public function requiresGaSettlementApproval(): bool
    {
        return self::gaApprovalEnabled()
            && $this->isAdvanceRequest()
            && $this->advance_category === self::ADVANCE_ENTERTAINMENT;
    }

    public function isPendingGa(): bool
    {
        return GaClaimStatus::tryFromWithLegacyOrNull((string) $this->status) === GaClaimStatus::PENDING_GA;
    }

    public function requiresDeptHeadEscalation(?Department $department = null): bool
    {
        if ($this->isAdvanceShortfall()) {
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
        if (! $user->isAuthenticationEligible() || $user->isSupplier() || $this->isAdvanceShortfall()) {
            return false;
        }

        if ((int) ($this->dept_head_approved_by ?? 0) === (int) $user->id
            || (int) ($this->dept_head_rejected_by ?? 0) === (int) $user->id) {
            return true;
        }

        if (! $this->isPendingDeptHead() && $this->dept_head_approved_at === null && $this->dept_head_rejected_at === null) {
            return false;
        }

        if ($this->department_id === null) {
            return false;
        }

        return in_array((int) $this->department_id, $user->headedActiveDepartmentIds(), true);
    }

    /**
     * Display-only Advance Payment state (one of ADVANCE_STATES, not stored); null for other
     * claims. scopeWhereAdvanceState() is its SQL twin: change both together.
     */
    public function advanceState(): ?string
    {
        if (! $this->isAdvanceRequest()) {
            return null;
        }
        if ($this->status === self::STATUS_CANCELLED) {
            return self::ADVANCE_STATE_CANCELLED;
        }
        if ($this->status === self::STATUS_PENDING_DEPT_HEAD) {
            return self::ADVANCE_STATE_AWAITING_DEPT_HEAD;
        }
        if ($this->status !== self::STATUS_PAID) {
            return self::ADVANCE_STATE_AWAITING_DISBURSEMENT;
        }
        $settlement = $this->relationLoaded('advanceSettlement') ? $this->advanceSettlement : $this->advanceSettlement()->first();

        return match ($settlement?->status) {
            GaAdvanceSettlementStatus::COMPLETED->value => self::ADVANCE_STATE_SETTLED,
            GaAdvanceSettlementStatus::PENDING_GA->value => self::ADVANCE_STATE_AWAITING_GA,
            GaAdvanceSettlementStatus::SUBMITTED->value => self::ADVANCE_STATE_AWAITING_FINANCE,
            GaAdvanceSettlementStatus::AWAITING_PAYMENT->value => self::ADVANCE_STATE_AWAITING_SHORTFALL_PAYMENT,
            default => self::ADVANCE_STATE_OPEN,
        };
    }

    /** Days after disbursement an open advance is flagged as late (display and one reminder; never blocks). */
    public static function advanceSettlementAlertDays(): int
    {
        return max(1, (int) config('ga_claims.advance_settlement_alert_days', 14));
    }

    /**
     * Business calendar date the advance was disbursed: the DRP transfer date, else the business
     * date of paid_at. Read from scopeWithDisbursedOn() when selected, otherwise queried once.
     */
    public function disbursedOn(): ?CarbonImmutable
    {
        if (array_key_exists('disbursed_on', $this->attributes)) {
            $raw = $this->attributes['disbursed_on'];
        } else {
            if (! $this->disbursedOnResolved) {
                [$sql, $bindings] = self::disbursedOnSql();
                $this->disbursedOnValue = $this->exists
                    ? static::query()->whereKey($this->getKey())->selectRaw($sql.' as disbursed_on', $bindings)->toBase()->first()?->disbursed_on
                    : null;
                $this->disbursedOnResolved = true;
            }
            $raw = $this->disbursedOnValue;
        }

        return $raw === null ? null : BusinessTime::parseDate(substr((string) $raw, 0, 10));
    }

    /** Calendar days from disbursement to today in the business timezone; null when not disbursed. */
    public function daysSinceDisbursement(): ?int
    {
        $disbursedOn = $this->disbursedOn();

        return $disbursedOn === null ? null : max(0, (int) $disbursedOn->diff(BusinessTime::today())->format('%r%a'));
    }

    /** Open advance (settlement still owed by the employee) past the alert threshold. */
    public function isAdvanceSettlementOverdue(): bool
    {
        if ($this->advanceState() !== self::ADVANCE_STATE_OPEN) {
            return false;
        }
        $days = $this->daysSinceDisbursement();

        return $days !== null && $days > self::advanceSettlementAlertDays();
    }

    /** Advance Payment requests only; shortfall reimbursements belong to their advance. */
    public function scopeAdvanceRequests(Builder $query): Builder
    {
        return $query->where($query->qualifyColumn('claim_type'), self::TYPE_ADVANCE_PAYMENT)
            ->whereNull($query->qualifyColumn('advance_claim_id'));
    }

    /** SQL twin of advanceState(): change both together. */
    public function scopeWhereAdvanceState(Builder $query, string $state): Builder
    {
        $status = $query->qualifyColumn('status');
        $settlementIn = static fn (array $statuses): Closure => static fn (Builder $settlement) => $settlement->whereIn('status', $statuses);
        $pendingGa = GaAdvanceSettlementStatus::PENDING_GA->value;
        $submitted = GaAdvanceSettlementStatus::SUBMITTED->value;
        $awaitingPayment = GaAdvanceSettlementStatus::AWAITING_PAYMENT->value;
        $completed = GaAdvanceSettlementStatus::COMPLETED->value;
        $query->advanceRequests();

        return match ($state) {
            self::ADVANCE_STATE_CANCELLED => $query->where($status, self::STATUS_CANCELLED),
            self::ADVANCE_STATE_AWAITING_DEPT_HEAD => $query->where($status, self::STATUS_PENDING_DEPT_HEAD),
            self::ADVANCE_STATE_AWAITING_DISBURSEMENT => $query->whereNotIn($status, [self::STATUS_PAID, self::STATUS_CANCELLED, self::STATUS_PENDING_DEPT_HEAD]),
            self::ADVANCE_STATE_OPEN => $query->where($status, self::STATUS_PAID)
                ->whereDoesntHave('advanceSettlement', $settlementIn([$pendingGa, $submitted, $awaitingPayment, $completed])),
            self::ADVANCE_STATE_AWAITING_GA => $query->where($status, self::STATUS_PAID)->whereHas('advanceSettlement', $settlementIn([$pendingGa])),
            self::ADVANCE_STATE_AWAITING_FINANCE => $query->where($status, self::STATUS_PAID)->whereHas('advanceSettlement', $settlementIn([$submitted])),
            self::ADVANCE_STATE_AWAITING_SHORTFALL_PAYMENT => $query->where($status, self::STATUS_PAID)->whereHas('advanceSettlement', $settlementIn([$awaitingPayment])),
            self::ADVANCE_STATE_SETTLED => $query->where($status, self::STATUS_PAID)->whereHas('advanceSettlement', $settlementIn([$completed])),
            default => throw new InvalidArgumentException("Unknown Advance Payment state [{$state}]."),
        };
    }

    /** Adds the derived `disbursed_on` column (see disbursedOn()). */
    public function scopeWithDisbursedOn(Builder $query): Builder
    {
        [$sql, $bindings] = self::disbursedOnSql();
        if ($query->getQuery()->columns === null) {
            $query->select($query->qualifyColumn('*'));
        }

        return $query->selectRaw($sql.' as disbursed_on', $bindings);
    }

    /** Compares the disbursement date with a 'Y-m-d' business date. */
    public function scopeWhereDisbursedOn(Builder $query, string $operator, string $date): Builder
    {
        if (! in_array($operator, ['<', '<=', '=', '>=', '>'], true)) {
            throw new InvalidArgumentException("Unsupported operator [{$operator}].");
        }
        [$sql, $bindings] = self::disbursedOnSql();

        return $query->whereRaw('('.$sql.') '.$operator.' ?', [...$bindings, $date]);
    }

    /** SQL twin of isAdvanceSettlementOverdue(). */
    public function scopeWhereAdvanceSettlementOverdue(Builder $query): Builder
    {
        $cutoff = BusinessTime::today()->subDays(self::advanceSettlementAlertDays())->toDateString();

        return $query->whereAdvanceState(self::ADVANCE_STATE_OPEN)->whereDisbursedOn('<', $cutoff);
    }

    /**
     * Disbursement date expression correlated to `ga_claims`: transfer date of the PAID DRP group
     * holding an active item for the claim, else the business date of paid_at.
     *
     * @return array{0: string, 1: list<mixed>}
     */
    public static function disbursedOnSql(): array
    {
        $transferDate = DB::table('payment_groups')
            ->select('payment_groups.transfer_date')
            ->join('payment_items', 'payment_items.payment_group_id', '=', 'payment_groups.id')
            ->where('payment_items.payable_type', self::class)
            ->where('payment_items.status', PaymentItem::STATUS_ACTIVE)
            ->whereColumn('payment_items.payable_id', 'ga_claims.id')
            ->where('payment_groups.status', PaymentGroup::STATUS_PAID)
            ->whereNotNull('payment_groups.transfer_date')
            ->orderByDesc('payment_groups.transfer_date')
            ->limit(1);

        return [
            'COALESCE(('.$transferDate->toSql()."), DATE(CONVERT_TZ(ga_claims.paid_at, '+00:00', ?)))",
            [...$transferDate->getBindings(), BusinessTime::now()->format('P')],
        ];
    }

    /**
     * Types whose voucher is issued at submission even for self-service claimants
     * (business decision 30 Nov 2026); Finance controls them when building the DRP.
     */
    public static function issuesVoucherOnSubmit(string $claimType): bool
    {
        return in_array($claimType, [
            self::TYPE_ENTERTAINMENT_SALES,
            self::TYPE_ADVANCE_PAYMENT,
            self::TYPE_UPD_EMPLOYEE,
            self::TYPE_UPD_SALES,
        ], true);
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
     * Advance requests that remain open / awaiting settlement: not cancelled and
     * whose settlement is not completed (including requests awaiting disbursement).
     */
    public function scopeOpenAdvanceRequests($query)
    {
        return $query->where('claim_type', self::TYPE_ADVANCE_PAYMENT)
            ->whereNull('advance_claim_id')
            ->where('status', '!=', self::STATUS_CANCELLED)
            ->whereDoesntHave('advanceSettlement', fn ($settlement) => $settlement->where('status', 'COMPLETED'));
    }

    public function scopeOpenAdvanceRequestsFor($query, int $employeeId)
    {
        return $query->openAdvanceRequests()->where('employee_id', $employeeId);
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
