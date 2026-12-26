<?php

namespace App\Services\Negotiation;

use App\Enums\NegotiationStatus;
use App\Jobs\RelayNegotiationEvent;
use App\Models\Conversation;
use App\Models\NegotiationThread;
use App\Models\PrItem;
use App\Models\PurchaseRequisition;
use App\Models\Quotation;
use App\Support\BusinessTime;
use Illuminate\Support\Facades\DB;

/**
 * Persists derived expiry (T11, T12, T13). Enforcement never waits for this
 * service: NegotiationThread::effectiveStatus() already reports EXPIRED from
 * the day after the deadline (ADR-08). This only writes the status, one SYSTEM
 * audit event and one system message, once per thread.
 */
class NegotiationExpiryService
{
    private const PERSISTED_OPEN = [
        NegotiationStatus::SUBMITTED,
        NegotiationStatus::PENDING_APPROVAL,
        NegotiationStatus::COUNTERED,
    ];

    public function __construct(
        private readonly NegotiationStateEngine $states,
        private readonly NegotiationAuditRecorder $audit,
    ) {}

    /** @return int number of threads moved to EXPIRED */
    public function expireDue(): int
    {
        $today = BusinessTime::today()->toDateString();
        $ids = NegotiationThread::query()
            ->where(fn ($query) => $query
                ->whereIn('status', [NegotiationStatus::SUBMITTED->value, NegotiationStatus::PENDING_APPROVAL->value])
                ->where('validity_until', '<', $today))
            ->orWhere(fn ($query) => $query
                ->where('status', NegotiationStatus::COUNTERED->value)
                ->where('response_due_date', '<', $today))
            ->orderBy('id')
            ->pluck('id');

        $expired = 0;
        foreach ($ids as $id) {
            $expired += (int) $this->expireThread((int) $id);
        }

        return $expired;
    }

    /**
     * Re-checks under the §5.7 locks, so a supplier answer that renewed the
     * deadline first wins and a second run is a no-op.
     */
    public function expireThread(int $threadId): bool
    {
        return DB::transaction(function () use ($threadId): bool {
            $keys = NegotiationThread::query()->whereKey($threadId)->first(['id', 'pr_id', 'quotation_id']);
            if ($keys === null) {
                return false;
            }

            $pr = PurchaseRequisition::withTrashed()->whereKey($keys->pr_id)->lockForUpdate()->first();
            PrItem::where('pr_id', $keys->pr_id)->orderBy('id')->lockForUpdate()->get(['id']);
            Quotation::withTrashed()->whereKey($keys->quotation_id)->lockForUpdate()->first();
            $thread = NegotiationThread::whereKey($threadId)->lockForUpdate()->firstOrFail();

            if (! in_array($thread->status, self::PERSISTED_OPEN, true)
                || $thread->effectiveStatus() !== NegotiationStatus::EXPIRED
                || $thread->lockReason() !== null
                // The system message would post the validity date of a sealed offer.
                || $pr?->hasSealedOffers()) {
                return false;
            }

            $chat = $thread->conversation_id === null
                ? null
                : Conversation::whereKey($thread->conversation_id)->lockForUpdate()->first();
            $previous = $thread->status;
            $deadline = ($previous === NegotiationStatus::COUNTERED ? $thread->response_due_date : $thread->validity_until)?->toDateString();

            $thread = $this->states->transition($thread, NegotiationStatus::EXPIRED, $previous === NegotiationStatus::PENDING_APPROVAL
                ? ['approval_requested_by' => null, 'approval_requested_at' => null]
                : []);

            // messages.sender_id is NOT NULL: the conversation owner is the technical sender, shown as "System".
            $message = $chat?->messages()->create([
                'sender_id' => $chat->purchasing_user_id,
                'body' => __($previous === NegotiationStatus::COUNTERED ? 'negotiation_flow.counter_expired' : 'negotiation_flow.offer_expired', ['date' => $deadline]),
                'type' => 'system',
            ]);

            $event = $this->audit->record($thread, 'offer_expired', null, AuditContext::system(), [
                'previous_status' => $previous->value,
                'deadline' => $deadline,
                'message_id' => $message?->id,
            ], $thread->current_offer_version);
            RelayNegotiationEvent::enqueueForAudit($event, message: $message, conversation: $chat);

            return true;
        }, 3);
    }
}
