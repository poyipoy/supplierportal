<?php

namespace App\Services\Negotiation;

use App\Enums\NegotiationStatus;
use App\Exceptions\BusinessRuleException;
use App\Exceptions\InvalidStateTransitionException;
use App\Models\NegotiationThread;
use App\Models\Quotation;
use App\Support\BusinessTime;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;

class NegotiationStateEngine
{
    private const TRANSITION_ATTRIBUTES = [
        'validity_until',
        'response_due_date',
        'approval_requested_by',
        'approval_requested_at',
        'agreed_by',
        'agreed_at',
    ];

    public function initializeBaseline(NegotiationThread $thread, Quotation $quotation): NegotiationThread
    {
        $status = NegotiationStatus::forQuotation($quotation);
        $agreed = $status === NegotiationStatus::AGREED;

        $thread->forceFill([
            'status' => $status,
            'turn' => $status->turn(),
            'turn_started_at' => BusinessTime::toStorage(BusinessTime::now()),
            'validity_until' => $quotation->validity_period,
            'agreed_offer_version' => $agreed ? 1 : null,
            'agreed_by' => $agreed ? $quotation->reviewed_by : null,
            'agreed_at' => $agreed ? $quotation->reviewed_at : null,
        ])->save();

        return $thread;
    }

    /** Direct generation already holds the PR and thread locks and has just written the PO. */
    public function agreeAfterDirectOrder(NegotiationThread $thread, Quotation $quotation): void
    {
        if ($thread->effectiveStatus() !== NegotiationStatus::SUBMITTED
            || NegotiationStatus::forQuotation($quotation) !== NegotiationStatus::AGREED
            || $thread->lockReason() !== 'PO_ISSUED'
            || $thread->current_offer_version < 1) {
            throw new InvalidStateTransitionException('Negotiation', $thread->effectiveStatus()->value, NegotiationStatus::AGREED->value);
        }

        $thread->forceFill([
            'status' => NegotiationStatus::AGREED,
            'turn' => NegotiationStatus::AGREED->turn(),
            'turn_started_at' => BusinessTime::toStorage(BusinessTime::now()),
            'agreed_offer_version' => $thread->current_offer_version,
            'agreed_by' => $quotation->reviewed_by,
            'agreed_at' => $quotation->reviewed_at,
        ])->save();
    }

    /**
     * Callers hold the requisition and quotation locks before changing a thread.
     *
     * @param  array<string, mixed>  $attributes
     */
    public function transition(
        NegotiationThread $thread,
        NegotiationStatus $target,
        array $attributes = [],
    ): NegotiationThread {
        return DB::transaction(function () use ($thread, $target, $attributes): NegotiationThread {
            $locked = $thread->exists
                ? NegotiationThread::whereKey($thread->getKey())->lockForUpdate()->firstOrFail()
                : $thread;

            $effective = $locked->effectiveStatus();
            $current = match (true) {
                ! $locked->exists => NegotiationStatus::DRAFT,
                $target === NegotiationStatus::EXPIRED => $locked->status,
                default => $effective,
            };

            if (! $current->canTransitionTo($target)
                || ($target === NegotiationStatus::EXPIRED && $effective !== NegotiationStatus::EXPIRED)
                || ($target === NegotiationStatus::AGREED && $locked->current_offer_version < 1)) {
                throw new InvalidStateTransitionException('Negotiation', $current->value, $target->value);
            }

            // T14 releases eligible unordered awards before entering the state engine.
            if ($target !== NegotiationStatus::EXPIRED && $locked->lockReason() !== null) {
                throw new BusinessRuleException(__('notifications.conversation.quotation_in_use'));
            }

            $locked->fill(Arr::only($attributes, self::TRANSITION_ATTRIBUTES));
            if ($target === NegotiationStatus::SUBMITTED) {
                $locked->response_due_date = null;
            } elseif ($target === NegotiationStatus::AGREED) {
                $locked->agreed_offer_version = $locked->current_offer_version;
            }

            $turn = $target->turn($locked->turn);
            if ($target !== NegotiationStatus::EXPIRED || $turn !== $locked->turn) {
                $locked->turn_started_at = BusinessTime::toStorage(BusinessTime::now());
            }

            $locked->status = $target;
            $locked->turn = $turn;
            $locked->save();

            return $locked;
        }, 3);
    }
}
