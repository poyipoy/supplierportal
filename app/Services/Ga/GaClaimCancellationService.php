<?php

namespace App\Services\Ga;

use App\Enums\GaClaimStatus;
use App\Exceptions\BusinessRuleArgumentException;
use App\Exceptions\BusinessRuleException;
use App\Models\GaClaim;
use App\Models\PaymentBatch;
use App\Models\PaymentGroup;
use App\Models\PaymentItem;
use App\Models\PaymentVoucher;
use App\Models\User;
use App\Services\LocalInvoice\LocalFinanceAuditService;
use App\Support\BusinessTime;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/**
 * Finance control for claims whose voucher was issued at submission time:
 * a READY_TO_PAY claim that is not reserved in an active DRP batch, or one still
 * waiting for Dept Head or GA approval, can be cancelled, which voids its GA
 * voucher in the same transaction.
 */
class GaClaimCancellationService
{
    public function cancel(GaClaim $claim, User $actor, string $reason): GaClaim
    {
        if (! $actor->is_active || (! $actor->isFinance() && ! $actor->isAdmin())) {
            throw new BusinessRuleArgumentException(__('ga.validation.finance_role'));
        }

        $cleanReason = trim($reason);
        if ($cleanReason === '') {
            throw ValidationException::withMessages(['reason' => __('ga.cancel.reason_required')]);
        }

        $cancelled = DB::transaction(function () use ($claim, $actor, $cleanReason): GaClaim {
            $cancelled = $this->cancelLocked($claim->id, $actor, $cleanReason);
            if ($cancelled->isAdvanceShortfall()) {
                app(GaAdvanceSettlementService::class)->shortfallCancelledLocked($cancelled, $actor, $cleanReason);
            }

            return $cancelled;
        });

        app(GaClaimService::class)->notifyClaimantCancelled($cancelled, $cleanReason);

        return $cancelled;
    }

    /**
     * Must run inside an active transaction. Locks the claim row (ga_claims before
     * payment_vouchers, matching every other GA payment path).
     */
    public function cancelLocked(int $claimId, User $actor, string $reason): GaClaim
    {
        /** @var GaClaim $locked */
        $locked = GaClaim::whereKey($claimId)->lockForUpdate()->firstOrFail();
        Gate::forUser($actor)->authorize('cancelReadyToPay', $locked);

        $currentStatus = GaClaimStatus::tryFromWithLegacyOrNull((string) $locked->status);
        if (! in_array($currentStatus, [GaClaimStatus::READY_TO_PAY, GaClaimStatus::PENDING_DEPT_HEAD, GaClaimStatus::PENDING_GA], true)) {
            throw new BusinessRuleException(__('ga.cancel.status', ['status' => $locked->status]));
        }

        if ($currentStatus === GaClaimStatus::READY_TO_PAY && $this->isReservedInActiveBatch($locked)) {
            throw new BusinessRuleException(__('ga.cancel.reserved'));
        }

        $voucher = PaymentVoucher::where('ga_claim_id', $locked->id)->lockForUpdate()->first();
        $fromStatus = (string) $locked->status;

        $cancelled = app(GaClaimStateEngine::class)->transition(
            model: $locked,
            target: GaClaimStatus::CANCELLED,
            actor: $actor,
            reason: $reason,
            metadata: ['event' => 'cancelled'],
        );

        $audit = app(LocalFinanceAuditService::class);
        if ($voucher instanceof PaymentVoucher && ($voucher->isFinal() || $voucher->isPendingApproval())) {
            $before = $voucher->only(['status', 'voided_by', 'voided_at', 'void_reason']);
            $voucher->update([
                'status' => PaymentVoucher::STATUS_CANCELLED,
                'voided_by' => $actor->id,
                'voided_at' => BusinessTime::now(),
                'void_reason' => $reason,
            ]);
            $audit->record($voucher, 'ga_claim_voucher_voided', $actor, $before, $voucher->only(array_keys($before)));
        }
        $audit->record($cancelled, 'ga_claim_cancelled', $actor, ['status' => $fromStatus], ['status' => GaClaim::STATUS_CANCELLED, 'reason' => $reason]);

        return $cancelled->fresh(['paymentVoucher', 'employee.user', 'submitter']);
    }

    public function isReservedInActiveBatch(GaClaim $claim): bool
    {
        return PaymentItem::where('payable_type', GaClaim::class)
            ->where('payable_id', $claim->id)
            ->where('status', PaymentItem::STATUS_ACTIVE)
            ->whereHas('group', fn ($group) => $group->where('status', PaymentGroup::STATUS_UNPAID)
                ->whereHas('batch', fn ($batch) => $batch->whereIn('status', PaymentBatch::ACTIVE_STATUSES)))
            ->exists();
    }
}
