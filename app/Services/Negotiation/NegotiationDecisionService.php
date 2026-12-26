<?php

namespace App\Services\Negotiation;

use App\Enums\NegotiationStatus;
use App\Enums\QuotationStatus;
use App\Exceptions\Negotiation\NegotiationDecisionRefused;
use App\Exceptions\Negotiation\OfferVersionConflictException;
use App\Http\Middleware\RequireIdempotencyKey;
use App\Jobs\RelayNegotiationEvent;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\NegotiationThread;
use App\Models\PrItem;
use App\Models\PrItemAwardEvent;
use App\Models\PurchaseRequisition;
use App\Models\Quotation;
use App\Models\User;
use App\Services\Procurement\QuotationStateEngine;
use App\Support\BusinessTime;
use App\Support\Negotiation\CanonicalOfferPayload;
use App\Support\Negotiation\OfferVersionSnapshot;
use App\Support\Procurement\SealedOffers;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

class NegotiationDecisionService
{
    public function __construct(
        private readonly OfferVersionRecorder $versions,
        private readonly NegotiationStateEngine $states,
        private readonly QuotationStateEngine $quotations,
        private readonly NegotiationAuditRecorder $audit,
        private readonly NegotiationReplayGuard $replays,
    ) {}

    public static function expectedVersion(Request $request): int
    {
        if (! $request->filled('expected_offer_version')) {
            throw new OfferVersionConflictException;
        }

        return (int) $request->validate(['expected_offer_version' => 'required|integer|min:1|max:4294967295'])['expected_offer_version'];
    }

    public function accept(Quotation $quotation, Request $request, ?string $note = null, ?Conversation $conversation = null): array
    {
        return $this->decide($quotation, $request, NegotiationStatus::AGREED, $note, $conversation);
    }

    public function reject(Quotation $quotation, Request $request, string $note, ?Conversation $conversation = null): array
    {
        return $this->decide($quotation, $request, NegotiationStatus::REJECTED, $note, $conversation);
    }

    public function requestRevision(Quotation $quotation, Request $request, string $note, ?Conversation $conversation = null, ?string $due = null): array
    {
        return $this->decide($quotation, $request, NegotiationStatus::COUNTERED, $note, $conversation, $due);
    }

    private function decide(Quotation $quotation, Request $request, NegotiationStatus $target, ?string $note, ?Conversation $conversation, ?string $due = null): array
    {
        $expected = self::expectedVersion($request);
        $actor = $request->user();
        abort_unless($actor?->isAuthenticationEligible() && $actor->role === 'purchasing', 403);
        $key = RequireIdempotencyKey::keyFrom($request);
        $fingerprint = RequireIdempotencyKey::fingerprintFrom($request);
        $fromChat = $request->routeIs('conversations.quick-action');
        $context = AuditContext::fromRequest($request);

        $operation = function (?UniqueConstraintViolationException $duplicate = null) use ($quotation, $request, $target, $note, $conversation, $due, $expected, $actor, $key, $fingerprint, $fromChat, $context): array {
            $pr = PurchaseRequisition::whereKey($quotation->pr_id)->lockForUpdate()->firstOrFail();
            PrItem::where('pr_id', $pr->id)->orderBy('id')->lockForUpdate()->get(['id']);
            $locked = Quotation::whereKey($quotation->id)->where('pr_id', $pr->id)->lockForUpdate()->firstOrFail();
            $locked->setRelation('purchaseRequisition', $pr);
            $thread = $locked->negotiationThread()->lockForUpdate()->first();

            $conversationId = $thread?->conversation_id ?? $conversation?->id;
            abort_if($conversation !== null && (int) $conversationId !== (int) $conversation->id, 403);
            $chat = $conversationId === null ? null : Conversation::whereKey($conversationId)->lockForUpdate()->firstOrFail();
            if ($chat !== null) {
                abort_unless($chat->conversable_type === $pr->getMorphClass()
                    && (int) $chat->conversable_id === (int) $pr->id
                    && (int) $chat->supplier_user_id === (int) $locked->supplier_id, 404);
                Gate::forUser($actor)->authorize('decide', $chat);
            }

            if ($key !== null && $fingerprint !== null) {
                $event = $duplicate === null
                    ? $this->replays->find($actor->id, $key, $fingerprint)
                    : $this->replays->resolveUniqueViolation($duplicate, $actor->id, $key, $fingerprint);
                if ($event !== null) {
                    abort_unless($thread !== null && (int) $event->negotiation_thread_id === (int) $thread->id, 404);

                    return ['thread' => $thread, 'message_id' => $event->payload['message_id'] ?? null, 'replayed' => true];
                }
            }

            if ($pr->isCancelled()) {
                $this->refuse('purchasing.copy.pr_cancelled_action_blocked', 'negotiation_locked');
            }
            SealedOffers::assertOpened($pr);
            if ($locked->isDraft()) {
                $this->refuse('notifications.conversation.no_quotation');
            }
            if (($thread?->current_offer_version ?? 1) !== $expected) {
                throw new OfferVersionConflictException($thread);
            }

            $thread ??= $this->versions->baselineForLockedQuotation($locked);
            if ($thread->conversation_id !== null && (int) $thread->conversation_id !== (int) $chat?->id) {
                abort_if($conversation !== null, 403);
                $chat = Conversation::whereKey($thread->conversation_id)->lockForUpdate()->firstOrFail();
                Gate::forUser($actor)->authorize('decide', $chat);
            }
            if ($thread->effectiveStatus() === NegotiationStatus::PENDING_APPROVAL) {
                // T07 belongs to the approver (negotiations.approvals.store); the buyer cannot bypass it.
                $this->refuse('negotiation_flow.errors.award_pending_approval', 'invalid_transition');
            }
            $this->assertCanDecide($locked, $thread, $target, $fromChat, $actor);
            if ($target === NegotiationStatus::AGREED) {
                $this->assertCurrentOffer($locked, $thread, $expected);
                $current = $thread->versions()->where('offer_version', $expected)->firstOrFail();
                if (app(NegotiationApprovalPolicyService::class)->requiresApproval($current)) {
                    // T05 instead of T08 (NEG-15); approval off keeps the direct accept.
                    return app(NegotiationApprovalService::class)->requestApproval($locked, $thread, $chat, $actor, $note, $context, $expected, $key, $fingerprint);
                }
            }

            $reviewedAt = BusinessTime::toStorage(BusinessTime::now());
            $this->quotations->transition($locked, match ($target) {
                NegotiationStatus::AGREED => QuotationStatus::ACCEPTED,
                NegotiationStatus::REJECTED => QuotationStatus::REJECTED,
                default => QuotationStatus::REVISION_REQUESTED,
            }, $actor, metadata: ['attributes' => ['reviewed_at' => $reviewedAt, 'reviewed_by' => $actor->id, 'reviewer_notes' => $note]]);
            $thread = $this->states->transition($thread, $target, match ($target) {
                NegotiationStatus::AGREED => ['agreed_by' => $actor->id, 'agreed_at' => $reviewedAt],
                NegotiationStatus::COUNTERED => ['response_due_date' => $due],
                default => [],
            });

            $chat ??= $thread->conversation_id === null
                ? null
                : Conversation::whereKey($thread->conversation_id)->lockForUpdate()->firstOrFail();
            if ($chat === null && $target === NegotiationStatus::COUNTERED) {
                $chat = Conversation::query()->lockForUpdate()->firstOrCreate([
                    'conversable_type' => $pr->getMorphClass(),
                    'conversable_id' => $pr->id,
                    'purchasing_user_id' => $actor->id,
                    'supplier_user_id' => $locked->supplier_id,
                ]);
                Gate::forUser($actor)->authorize('decide', $chat);
                if (NegotiationThread::where('conversation_id', $chat->id)->where('id', '!=', $thread->id)->exists()) {
                    $this->refuse('notifications.conversation.quotation_in_use', 'negotiation_locked');
                }
            }
            if ($chat !== null && $thread->conversation_id === null) {
                $thread->update(['conversation_id' => $chat->id]);
            }

            $message = $chat ? $this->writeTimeline($chat, $locked, $actor, $target, $note, $fromChat) : null;
            $auditEvent = $this->audit->record($thread, match ($target) {
                NegotiationStatus::AGREED => 'deal_agreed',
                NegotiationStatus::REJECTED => 'deal_rejected',
                default => 'revision_requested',
            }, $actor, $context, [
                'message_id' => $message?->id,
                'response_due_date' => $due,
            ], $expected, $key, $fingerprint);
            if ($request->routeIs('negotiations.*')) {
                RelayNegotiationEvent::enqueueForAudit($auditEvent, message: $message, conversation: $chat, actor: $actor);
            } else {
                $action = match ($target) {
                    NegotiationStatus::AGREED => 'accepted',
                    NegotiationStatus::REJECTED => 'rejected',
                    default => 'revision_requested',
                };
                RelayNegotiationEvent::enqueueLegacyQuotationAction($locked, $action, actor: $actor, conversation: $chat, auditEvent: $auditEvent, message: $message);
            }

            return ['thread' => $thread, 'message' => $message, 'message_id' => $message?->id, 'replayed' => false];
        };

        try {
            return DB::transaction(fn () => $operation(), 3);
        } catch (UniqueConstraintViolationException $exception) {
            if ($key === null || $fingerprint === null) {
                throw $exception;
            }

            return DB::transaction(fn () => $operation($exception), 3);
        }
    }

    public function assertCurrentOffer(Quotation $quotation, NegotiationThread $thread, int $expected): void
    {
        if ($thread->current_offer_version !== $expected) {
            throw new OfferVersionConflictException($thread);
        }

        $version = $thread->versions()->where('offer_version', $expected)->firstOrFail();
        if ($version->party !== 'SUPPLIER'
            || ! hash_equals($version->content_hash, CanonicalOfferPayload::forVersion($version))
            || ! hash_equals($version->content_hash, OfferVersionSnapshot::fromQuotation($quotation)->attributes['content_hash'])) {
            throw new OfferVersionConflictException($thread);
        }
    }

    public function recordDirectOrder(NegotiationThread $thread, Quotation $quotation, Request $request): void
    {
        if ($thread->status === NegotiationStatus::AGREED) {
            return;
        }

        $this->states->agreeAfterDirectOrder($thread, $quotation->refresh());
        $chat = $thread->conversation()->lockForUpdate()->first();
        $message = $chat ? $this->writeTimeline($chat, $quotation, $request->user(), NegotiationStatus::AGREED, null, false) : null;
        $event = $this->audit->record($thread, 'deal_agreed', $request->user(), AuditContext::fromRequest($request), [
            'message_id' => $message?->id,
            'source' => 'direct_po',
        ], $thread->current_offer_version);
        RelayNegotiationEvent::enqueueForAudit($event, message: $message, conversation: $chat, actor: $request->user());
    }

    private function assertCanDecide(Quotation $quotation, NegotiationThread $thread, NegotiationStatus $target, bool $chat, User $actor): void
    {
        $revision = $target === NegotiationStatus::COUNTERED;
        $accept = $target === NegotiationStatus::AGREED;
        if ($revision && $quotation->purchaseRequisition->status === 'completed') {
            $this->refuse($chat ? 'notifications.conversation.completed_pr' : 'purchasing.copy.the_pr_is_completed_a_quotation_revision_cannot_be_requested');
        }
        if ($quotation->isReferencedByAwardOrPurchaseOrder()) {
            if (! $revision || ! $quotation->canRequestValidityUpdateForExpiredAward()) {
                $this->refuse('notifications.conversation.quotation_in_use', 'negotiation_locked');
            }
            $this->releaseExpiredAwards($quotation, $actor);
        }

        if ($revision && ! $quotation->canRequestRevision()) {
            $this->refuse($chat ? 'notifications.conversation.revision_ineligible' : 'purchasing.copy.a_revision_can_only_be_requested_for_submitted_or_unavailable_quotations_that_have_not_been_used_to');
        }
        if (! $revision && ! $quotation->canApproveBy($actor)
            && ($accept || $quotation->status !== Quotation::STATUS_REVISION_REQUESTED)) {
            $this->refuse($accept
                ? ($chat ? 'notifications.conversation.cannot_accept' : 'purchasing.copy.this_quotation_cannot_be_accepted')
                : ($chat ? 'notifications.conversation.cannot_reject' : 'purchasing.copy.this_quotation_cannot_be_rejected'));
        }
        if (! $revision && ! $quotation->hasAvailableItems()) {
            $this->refuse($accept
                ? ($chat ? 'notifications.conversation.all_unavailable' : 'purchasing.copy.this_quotation_cannot_be_accepted_because_all_items_are_marked_as_not_available_by_the_supplier')
                : ($chat ? 'notifications.conversation.no_available_items' : 'purchasing.copy.cannot_reject_a_quotation_that_has_no_available_items'));
        }
        if ($accept && ($quotation->isExpired() || $thread->effectiveStatus() === NegotiationStatus::EXPIRED)) {
            $this->refuse($chat ? 'notifications.conversation.expired' : 'purchasing.copy.this_quotation_has_expired_ask_the_supplier_to_submit_a_revision_before_accepting_it');
        }
        if (! $thread->effectiveStatus()->canTransitionTo($target)) {
            $this->refuse('negotiation.errors.invalid_transition');
        }
    }

    /** T14: shared with NegotiationOfferService::counter(). The caller holds the quotation lock. */
    public function releaseExpiredAwards(Quotation $quotation, User $actor): void
    {
        foreach ($quotation->referencingAwardsQuery()->whereNull('purchase_order_id')->orderBy('id')->lockForUpdate()->get() as $award) {
            PrItemAwardEvent::create([
                'pr_item_award_id' => $award->id,
                'pr_id' => $award->pr_id,
                'pr_item_id' => $award->pr_item_id,
                'quotation_item_id' => $award->quotation_item_id,
                'purchase_order_id' => null,
                'event' => 'award_released_for_revision',
                'payload' => ['quotation_id' => $quotation->id, 'reason' => 'expired_quotation_revision_requested'],
                'actor_id' => $actor->id,
            ]);
            $award->delete();
        }
    }

    private function writeTimeline(Conversation $chat, Quotation $quotation, User $actor, NegotiationStatus $target, ?string $note, bool $fromChat): Message
    {
        $params = ['pr_number' => $quotation->purchaseRequisition->pr_number ?? '#'.$quotation->pr_id, 'note' => $note];
        $body = match ($target) {
            NegotiationStatus::AGREED => __('notifications.negotiation.accepted.message', $params),
            NegotiationStatus::REJECTED => __('notifications.conversation.rejected_with_note', $params),
            default => $fromChat
                ? __('notifications.conversation.revise_price', $params)
                : __('notifications.conversation.with_revision_note', [
                    'message' => __($quotation->hasAvailableItems() ? 'notifications.conversation.revise_expired' : 'notifications.conversation.revise_unavailable', $params),
                    'note' => $note,
                ]),
        };
        $message = $chat->messages()->create([
            'sender_id' => $actor->id,
            'body' => $body,
            'type' => $target === NegotiationStatus::COUNTERED ? 'revision_request' : 'decision',
        ]);

        if ($target === NegotiationStatus::COUNTERED) {
            $chat->forceFill(['status' => Conversation::STATUS_WAITING_SUPPLIER, 'resolved_at' => null])->save();
        } else {
            $chat->markResolved();
        }

        return $message;
    }

    private function refuse(string $message, string $code = 'invalid_transition'): never
    {
        throw new NegotiationDecisionRefused(__($message), $code);
    }
}
