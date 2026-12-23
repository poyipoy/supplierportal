<?php

namespace App\Services\Negotiation;

use App\Enums\NegotiationStatus;
use App\Exceptions\BusinessRuleArgumentException;
use App\Models\NegotiationOfferVersion;
use App\Models\NegotiationThread;
use App\Models\Quotation;

/**
 * NEG-18: the negotiation gate on award and PO generation. Callers hold the
 * quotation row lock (§5.7: PR → pr_items → quotation → thread); this class
 * locks the thread and decides on the fresh row, never on a cached one.
 *
 * - No thread (legacy quotation without a baseline): allowed, unchanged.
 * - COUNTERED or PENDING_APPROVAL (persisted or effective): refused.
 * - Not AGREED while approval is on and the current offer needs it: refused.
 * - Otherwise allowed. With approval off, a submitted quotation awards as today.
 */
class NegotiationAwardGuard
{
    public function __construct(private readonly NegotiationApprovalPolicyService $approvalPolicy) {}

    /**
     * @return NegotiationOfferVersion|null the version the award/PO is based on
     *
     * @throws BusinessRuleArgumentException
     */
    public function assertAwardable(Quotation $quotation): ?NegotiationOfferVersion
    {
        $thread = NegotiationThread::query()
            ->where('quotation_id', $quotation->id)
            ->lockForUpdate()
            ->first();

        if ($thread === null) {
            return null;
        }

        $statuses = [$thread->status, $thread->effectiveStatus()];
        if (in_array(NegotiationStatus::COUNTERED, $statuses, true)) {
            throw new BusinessRuleArgumentException(__('negotiation_flow.errors.award_counter_open'));
        }
        if (in_array(NegotiationStatus::PENDING_APPROVAL, $statuses, true)) {
            throw new BusinessRuleArgumentException(__('negotiation_flow.errors.award_pending_approval'));
        }

        $version = $this->basisVersion($thread);

        if ($thread->status !== NegotiationStatus::AGREED
            && $version !== null
            && $this->approvalPolicy->requiresApproval($version)) {
            throw new BusinessRuleArgumentException(__('negotiation_flow.errors.award_needs_approval'));
        }

        return $version;
    }

    /**
     * The basis offer_version for award audit payloads; null for a legacy
     * quotation without a thread. Callers already hold the thread lock.
     */
    public function offerVersionNumberFor(int $quotationId): ?int
    {
        $thread = NegotiationThread::query()->where('quotation_id', $quotationId)->first();

        return $thread === null ? null : $this->basisVersion($thread)?->offer_version;
    }

    /** AGREED uses the agreed version; otherwise the current one. */
    public function basisVersion(NegotiationThread $thread): ?NegotiationOfferVersion
    {
        $number = $thread->status === NegotiationStatus::AGREED && $thread->agreed_offer_version
            ? $thread->agreed_offer_version
            : $thread->current_offer_version;

        if (! $number) {
            return null;
        }

        return $thread->versions()->where('offer_version', $number)->first();
    }
}
