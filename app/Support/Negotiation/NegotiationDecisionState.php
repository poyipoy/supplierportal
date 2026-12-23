<?php

namespace App\Support\Negotiation;

use App\Enums\NegotiationStatus;
use App\Models\NegotiationThread;
use App\Models\Quotation;

final class NegotiationDecisionState
{
    /** Used by authorized buyer-side decision responses. */
    public static function make(NegotiationThread $thread): array
    {
        $version = $thread->versions()->where('offer_version', $thread->current_offer_version)->first();
        $quotation = $thread->quotation;
        $status = $thread->effectiveStatus();
        $lockReason = $thread->lockReason();
        $hasItems = $quotation->hasAvailableItems();
        $canRevise = ($lockReason === null || ($lockReason === 'AWARDED' && $quotation->canRequestValidityUpdateForExpiredAward()))
            && $thread->purchaseRequisition?->status !== 'completed'
            && $status->canTransitionTo(NegotiationStatus::COUNTERED)
            && in_array($quotation->status, [Quotation::STATUS_SUBMITTED, Quotation::STATUS_ALL_UNAVAILABLE], true);

        return [
            'id' => $thread->getRouteKey(),
            'status' => $status->value,
            'turn' => $status->turn($thread->turn)->value,
            'offer_version' => $thread->current_offer_version,
            'agreed_offer_version' => $thread->agreed_offer_version,
            'response_due_date' => $thread->response_due_date?->toDateString(),
            'validity_until' => $thread->validity_until?->toDateString(),
            'lock_reason' => $lockReason,
            'current' => $version ? [
                ...$version->only(['party', 'kind', 'currency', 'total_amount', 'total_amount_idr', 'payment_terms']),
                'estimated_delivery' => $version->estimated_delivery?->toDateString(),
                'validity_period' => $version->validity_period?->toDateString(),
            ] : null,
            'permissions' => [
                'counter' => false,
                'request_revision' => $canRevise,
                'respond' => false,
                'accept' => $lockReason === null && $hasItems && $status === NegotiationStatus::SUBMITTED
                    && $quotation->status === Quotation::STATUS_SUBMITTED && ! $quotation->isExpired(),
                'reject' => $lockReason === null && $hasItems && $status->canTransitionTo(NegotiationStatus::REJECTED)
                    && in_array($quotation->status, [Quotation::STATUS_SUBMITTED, Quotation::STATUS_REVISION_REQUESTED], true),
                'approve' => false,
                'note_internal' => false,
            ],
        ];
    }
}
