<?php

namespace App\Services\Ga;

use App\Enums\GaAdvanceSettlementStatus;
use App\Enums\GaClaimStatus;
use App\Exceptions\BusinessRuleArgumentException;
use App\Exceptions\BusinessRuleException;
use App\Models\Employee;
use App\Models\EmployeeBankAccount;
use App\Models\GaClaim;
use App\Models\PaymentVoucher;
use App\Models\User;
use App\Services\LocalInvoice\LocalFinanceAuditService;
use App\Support\BusinessTime;
use App\Support\FinanceConfigurationGuard;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * GA approval stage (decision 4 Dec 2026).
 *
 * Claim level: Entertainment Sales, Business Travel, UPD Employee and UPD Sales claims wait
 * in PENDING_GA. Approval finalizes a PENDING_APPROVAL voucher (claim READY_TO_PAY, DRP
 * eligible) or, for claims without a voucher yet, hands them to Finance (BASIC_VERIFIED).
 * Rejection cancels the claim and voids its voucher.
 *
 * Settlement level: an Entertainment advance settlement waits in PENDING_GA; the decision is
 * delegated to GaAdvanceSettlementService::gaDecide().
 *
 * Deciders: active GA users and Admin. Segregation of duties: the payee can never decide
 * their own claim or settlement. As with GA basic verification (12 Oct 2026), the GA user who
 * submitted on the employee's behalf may decide it.
 *
 * Lock order on the claim path: employees -> employee_bank_accounts -> ga_claims -> payment_vouchers.
 */
class GaApprovalService
{
    public const SUBJECT_CLAIM = 'claim';

    public const SUBJECT_SETTLEMENT = 'settlement';

    /** What a GA decision on this claim applies to, or null when nothing waits for GA. */
    public function pendingSubject(GaClaim $claim): ?string
    {
        if ($claim->isPendingGa()) {
            return self::SUBJECT_CLAIM;
        }

        if ($claim->isAdvanceRequest()) {
            $settlement = $claim->relationLoaded('advanceSettlement') ? $claim->advanceSettlement : $claim->advanceSettlement()->first();
            if ($settlement?->isPendingGa()) {
                return self::SUBJECT_SETTLEMENT;
            }
        }

        return null;
    }

    /** Active GA user or Admin: may open the GA approval queue and history. */
    public function isGaApprover(User $actor): bool
    {
        return $actor->isAuthenticationEligible() && ($actor->isGa() || $actor->isAdmin());
    }

    /** The claimant employee's own login account (including immutable payee_user_id snapshot). */
    public function isPayee(User $actor, GaClaim $claim): bool
    {
        if ($claim->payee_user_id !== null && (int) $claim->payee_user_id === (int) $actor->id) {
            return true;
        }

        $claimant = $claim->relationLoaded('employee') ? $claim->employee : $claim->employee()->first(['id', 'user_id']);

        return $claimant !== null && $claimant->user_id !== null && (int) $claimant->user_id === (int) $actor->id;
    }

    /**
     * Shared by policy, controller and service.
     *
     * @return array{allowed: bool, reason: ?string}
     */
    public function evaluateDecisionAccess(User $actor, GaClaim $claim): array
    {
        if (! $this->isGaApprover($actor)) {
            return ['allowed' => false, 'reason' => 'not_ga'];
        }
        if ($this->pendingSubject($claim) === null) {
            return ['allowed' => false, 'reason' => 'invalid_claim_state'];
        }
        if ($this->isPayee($actor, $claim)) {
            return ['allowed' => false, 'reason' => 'self_approval'];
        }

        return ['allowed' => true, 'reason' => null];
    }

    public function canDecide(User $actor, GaClaim $claim): bool
    {
        return $this->evaluateDecisionAccess($actor, $claim)['allowed'];
    }

    /** Re-check under lock; the claim (and its settlement relation, if any) must be the locked rows. */
    public function assertCanDecide(User $actor, GaClaim $claim): void
    {
        $access = $this->evaluateDecisionAccess($actor, $claim);
        if ($access['allowed']) {
            return;
        }

        match ($access['reason']) {
            'self_approval' => throw new AuthorizationException(__('ga.ga_approval.self_approval_forbidden')),
            'invalid_claim_state' => throw new BusinessRuleException(__('ga.ga_approval.invalid_status', ['status' => (string) $claim->status])),
            default => throw new AuthorizationException(__('ga.ga_approval.unauthorized')),
        };
    }

    /**
     * Approve whatever waits for GA on this claim (the claim itself or its advance settlement).
     */
    public function approve(GaClaim $claim, User $actor, ?string $notes = null): GaClaim
    {
        if (! $this->isGaApprover($actor)) {
            throw new BusinessRuleArgumentException(__('ga.ga_approval.unauthorized'));
        }

        if ($this->pendingSubject($claim) === self::SUBJECT_SETTLEMENT) {
            app(GaAdvanceSettlementService::class)->gaDecide($actor, $claim, true, $notes);

            return $claim->fresh(['paymentVoucher', 'employee.user', 'advanceSettlement']);
        }

        return $this->approveClaim($claim, $actor, $notes);
    }

    /**
     * Reject whatever waits for GA on this claim: a claim is cancelled (voucher voided), a
     * settlement is returned to the employee for revision.
     */
    public function reject(GaClaim $claim, User $actor, string $reason): GaClaim
    {
        if (! $this->isGaApprover($actor)) {
            throw new BusinessRuleArgumentException(__('ga.ga_approval.unauthorized'));
        }

        $cleanReason = trim($reason);
        if ($cleanReason === '') {
            throw ValidationException::withMessages(['reason' => __('ga.ga_approval.reject_reason_required')]);
        }

        if ($this->pendingSubject($claim) === self::SUBJECT_SETTLEMENT) {
            app(GaAdvanceSettlementService::class)->gaDecide($actor, $claim, false, $cleanReason);

            return $claim->fresh(['paymentVoucher', 'employee.user', 'advanceSettlement']);
        }

        return $this->rejectClaim($claim, $actor, $cleanReason);
    }

    private function approveClaim(GaClaim $claim, User $actor, ?string $notes): GaClaim
    {
        $cleanNotes = filled($notes) ? trim((string) $notes) : null;

        $updated = DB::transaction(function () use ($claim, $actor, $cleanNotes): GaClaim {
            $claimant = Employee::query()->with('user')->whereKey($claim->employee_id)->lockForUpdate()->firstOrFail();
            $bankAccount = $claim->employee_bank_account_id !== null
                ? EmployeeBankAccount::query()->whereKey($claim->employee_bank_account_id)->where('employee_id', $claimant->id)->lockForUpdate()->first()
                : $claimant->primaryActiveBankAccount(lock: true);

            /** @var GaClaim $locked */
            $locked = GaClaim::query()->whereKey($claim->id)->lockForUpdate()->firstOrFail();
            $locked->setRelation('employee', $claimant);
            if (! $locked->isPendingGa()) {
                throw new BusinessRuleException(__('ga.ga_approval.invalid_status', ['status' => (string) $locked->status]));
            }
            $this->assertCanDecide($actor, $locked);

            /** @var PaymentVoucher|null $voucher */
            $voucher = PaymentVoucher::query()->where('ga_claim_id', $locked->id)->lockForUpdate()->first();
            $now = BusinessTime::now();
            $note = $cleanNotes ?? __('ga.history.ga_approved', ['actor' => $actor->name]);
            $audit = app(LocalFinanceAuditService::class);

            if ($voucher instanceof PaymentVoucher) {
                if (! $voucher->isPendingApproval()) {
                    throw new BusinessRuleException(__('ga.ga_approval.voucher_invalid_state'));
                }
                // Same guards as the Dept Head path before the claim becomes DRP eligible.
                app(GaVerificationService::class)->assertBankSnapshot($locked, $claimant, $bankAccount);
                app(FinanceConfigurationGuard::class)->amount((string) $locked->amount, 'ga_claim_max_amount', 'amount', '0.01');

                $locked = app(GaClaimStateEngine::class)->transition(
                    model: $locked,
                    target: GaClaimStatus::READY_TO_PAY,
                    actor: $actor,
                    reason: $note,
                    metadata: [
                        'event' => 'ga_approved',
                        'from_status_override' => GaClaim::STATUS_PENDING_GA,
                        'attributes' => ['ga_approved_by' => $actor->id, 'ga_approved_at' => $now, 'ready_to_pay_at' => $now],
                    ]
                );

                $beforeVoucher = $voucher->only(['status']);
                $voucher->update(['status' => PaymentVoucher::STATUS_FINAL]);
                $audit->record($voucher, 'ga_claim_voucher_finalized', $actor, $beforeVoucher, ['status' => PaymentVoucher::STATUS_FINAL], ['ga_claim_id' => $locked->id, 'stage' => 'ga_approval']);
            } else {
                // No voucher yet: Finance verifies next (financeVerify accepts BASIC_VERIFIED).
                $locked = app(GaClaimStateEngine::class)->transition(
                    model: $locked,
                    target: GaClaimStatus::BASIC_VERIFIED,
                    actor: $actor,
                    reason: $note,
                    metadata: [
                        'event' => 'ga_approved',
                        'from_status_override' => GaClaim::STATUS_PENDING_GA,
                        'attributes' => [
                            'ga_approved_by' => $actor->id,
                            'ga_approved_at' => $now,
                            'basic_verified_by' => $actor->id,
                            'basic_verified_at' => $now,
                        ],
                    ]
                );
            }

            $audit->record($locked, 'ga_claim_ga_approved', $actor, ['status' => GaClaim::STATUS_PENDING_GA], [
                'status' => (string) $locked->status,
                'ga_approved_by' => $actor->id,
                'voucher_number' => $voucher?->voucher_number,
                'notes' => $cleanNotes,
            ]);

            return $locked->fresh(['paymentVoucher', 'employee.user', 'submitter', 'gaApprover']);
        });

        $claims = app(GaClaimService::class);
        $claims->notifyClaimantGaApproved($updated);
        if ($updated->isReadyToPay()) {
            $claims->notifyFinanceDrpReady($updated);
        }

        return $updated;
    }

    private function rejectClaim(GaClaim $claim, User $actor, string $reason): GaClaim
    {
        $rejected = DB::transaction(function () use ($claim, $actor, $reason): GaClaim {
            $claimant = Employee::query()->with('user')->whereKey($claim->employee_id)->lockForUpdate()->firstOrFail();
            /** @var GaClaim $locked */
            $locked = GaClaim::query()->whereKey($claim->id)->lockForUpdate()->firstOrFail();
            $locked->setRelation('employee', $claimant);
            if (! $locked->isPendingGa()) {
                throw new BusinessRuleException(__('ga.ga_approval.invalid_status', ['status' => (string) $locked->status]));
            }
            $this->assertCanDecide($actor, $locked);

            /** @var PaymentVoucher|null $voucher */
            $voucher = PaymentVoucher::query()->where('ga_claim_id', $locked->id)->lockForUpdate()->first();
            $now = BusinessTime::now();

            $locked = app(GaClaimStateEngine::class)->transition(
                model: $locked,
                target: GaClaimStatus::CANCELLED,
                actor: $actor,
                reason: $reason,
                metadata: [
                    'event' => 'ga_rejected',
                    'from_status_override' => GaClaim::STATUS_PENDING_GA,
                    'attributes' => ['ga_rejected_by' => $actor->id, 'ga_rejected_at' => $now],
                ]
            );

            $audit = app(LocalFinanceAuditService::class);
            if ($voucher instanceof PaymentVoucher && ($voucher->isPendingApproval() || $voucher->isFinal())) {
                $beforeVoucher = $voucher->only(['status', 'voided_by', 'voided_at', 'void_reason']);
                $voucher->update([
                    'status' => PaymentVoucher::STATUS_CANCELLED,
                    'voided_by' => $actor->id,
                    'voided_at' => $now,
                    'void_reason' => $reason,
                ]);
                $audit->record($voucher, 'ga_claim_voucher_voided', $actor, $beforeVoucher, $voucher->only(array_keys($beforeVoucher)));
            }
            $audit->record($locked, 'ga_claim_ga_rejected', $actor, ['status' => GaClaim::STATUS_PENDING_GA], [
                'status' => GaClaim::STATUS_CANCELLED,
                'ga_rejected_by' => $actor->id,
                'reason' => $reason,
            ]);

            return $locked->fresh(['paymentVoucher', 'employee.user', 'submitter', 'gaRejector']);
        });

        app(GaClaimService::class)->notifyClaimantGaRejected($rejected, $reason);

        return $rejected;
    }

    /**
     * Queue for the GA approval screen: claims in PENDING_GA plus advances whose settlement is
     * PENDING_GA ('pending'), or everything GA has decided ('history'). The pending tab never
     * lists the actor's own claims (segregation of duties).
     */
    public function scopedQueueQuery(User $actor, string $tab = 'pending'): Builder
    {
        $query = GaClaim::query();

        if ($tab === 'history') {
            return $query->where(function (Builder $decided): void {
                $decided->whereNotNull('ga_approved_at')
                    ->orWhereNotNull('ga_rejected_at')
                    ->orWhereHas('advanceSettlement', fn (Builder $settlement) => $settlement->whereNotNull('ga_approved_at'))
                    ->orWhereHas('advanceSettlement.histories', fn (Builder $history) => $history->where('event', 'ga_rejected'));
            });
        }

        $query->where(function (Builder $pending): void {
            $pending->where('status', GaClaim::STATUS_PENDING_GA)
                ->orWhere(fn (Builder $advance) => $advance->advanceRequests()
                    ->whereHas('advanceSettlement', fn (Builder $settlement) => $settlement->where('status', GaAdvanceSettlementStatus::PENDING_GA->value)));
        });
        $query->where(function (Builder $notPayee) use ($actor): void {
            $notPayee->whereNull('payee_user_id')
                ->orWhere('payee_user_id', '!=', $actor->id);
        });
        $query->whereDoesntHave('employee', fn (Builder $employee) => $employee->where('user_id', $actor->id));

        return $query;
    }

    public function pendingCountFor(User $actor): int
    {
        if (! $this->isGaApprover($actor)) {
            return 0;
        }

        return $this->scopedQueueQuery($actor, 'pending')->count();
    }
}
