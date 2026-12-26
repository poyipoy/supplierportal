<?php

namespace App\Services\Negotiation;

use App\Enums\NegotiationStatus;
use App\Enums\QuotationStatus;
use App\Exceptions\Negotiation\NegotiationDecisionRefused;
use App\Exceptions\Negotiation\OfferVersionConflictException;
use App\Http\Middleware\RequireIdempotencyKey;
use App\Jobs\RelayNegotiationEvent;
use App\Models\Conversation;
use App\Models\ConversationParticipant;
use App\Models\Message;
use App\Models\NegotiationAuditEvent;
use App\Models\NegotiationThread;
use App\Models\PrItem;
use App\Models\PurchaseRequisition;
use App\Models\Quotation;
use App\Models\User;
use App\Services\Procurement\QuotationStateEngine;
use App\Support\BusinessTime;
use App\Support\Procurement\SealedOffers;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

/**
 * NEG-15 approval gate: T05 (request), T06 (return, withdraw), T07 (grant).
 *
 * The approver list is snapshotted into the approval_requested audit payload,
 * so a setting change while a request waits never changes who may decide it.
 * Maker-checker: the requester can never approve, even when listed. Every
 * approval detail (names, threshold, reasons) is written to the internal
 * channel only; the supplier sees one external decision message whose sender
 * is the requester.
 */
class NegotiationApprovalService
{
    public function __construct(
        private readonly NegotiationApprovalPolicyService $policy,
        private readonly NegotiationStateEngine $states,
        private readonly QuotationStateEngine $quotations,
        private readonly NegotiationAuditRecorder $audit,
        private readonly NegotiationReplayGuard $replays,
        private readonly NegotiationExpiryService $expiry,
    ) {}

    /**
     * T05, called by NegotiationDecisionService::accept() under its §5.7 locks
     * after the version and content checks passed.
     *
     * @return array{thread: NegotiationThread, message: ?Message, message_id: ?int, replayed: bool}
     */
    public function requestApproval(
        Quotation $quotation,
        NegotiationThread $thread,
        ?Conversation $chat,
        User $requester,
        ?string $note,
        AuditContext $context,
        int $expected,
        ?string $key,
        ?string $fingerprint,
    ): array {
        $approvers = $this->policy->eligibleApprovers($requester);
        if ($chat !== null) {
            $ineligible = $chat->participants()->where(function ($query): void {
                $query->whereNotNull('removed_at')->orWhere('role', 'AUDITOR');
            })->pluck('user_id');
            $approvers = $approvers->whereNotIn('id', $ineligible)->values();
        }
        if ($approvers->isEmpty()) {
            $this->refuse('negotiation_flow.errors.approval_no_approver', 'approval_no_approver');
        }
        if ($chat === null) {
            // The approver needs a participant row, so the request opens the chat if the quotation had none.
            $chat = Conversation::query()->lockForUpdate()->firstOrCreate([
                'conversable_type' => (new PurchaseRequisition)->getMorphClass(),
                'conversable_id' => $quotation->pr_id,
                'purchasing_user_id' => $requester->id,
                'supplier_user_id' => $quotation->supplier_id,
            ]);
            Gate::forUser($requester)->authorize('decide', $chat);
            if (NegotiationThread::where('conversation_id', $chat->id)->where('id', '!=', $thread->id)->exists()) {
                $this->refuse('notifications.conversation.quotation_in_use', 'negotiation_locked');
            }
            if ($thread->conversation_id === null) {
                $thread->update(['conversation_id' => $chat->id]);
            }
        }

        $thread = $this->states->transition($thread, NegotiationStatus::PENDING_APPROVAL, [
            'approval_requested_by' => $requester->id,
            'approval_requested_at' => BusinessTime::toStorage(BusinessTime::now()),
        ]);
        foreach ($approvers as $approver) {
            $this->addApprover($chat, $approver, $requester);
        }

        $message = $chat->messages()->create([
            'sender_id' => $requester->id,
            'body' => trim(__('negotiation_flow.approval_requested', ['version' => $expected]).' '.($note ?? '')),
            'type' => 'approval',
            'visibility' => 'internal',
            'negotiation_offer_version_id' => $thread->versions()->where('offer_version', $expected)->value('id'),
        ]);
        $settings = $this->policy->settings();
        $event = $this->audit->record($thread, 'approval_requested', $requester, $context, [
            'message_id' => $message->id,
            'approver_user_ids' => $approvers->pluck('id')->map(fn ($id) => (int) $id)->all(),
            'threshold_idr' => $settings['threshold_idr'],
            'note' => $note,
        ], $expected, $key, $fingerprint);
        // Relay hook (Gemini): one relay for T05, inside the transaction.
        RelayNegotiationEvent::enqueueForAudit($event, message: $message, conversation: $chat, actor: $requester);

        return ['thread' => $thread, 'message' => $message, 'message_id' => $message->id, 'replayed' => false];
    }

    /**
     * T06/T07 through negotiations.approvals.store.
     *
     * @param  array{decision: string, reason?: ?string}  $data
     * @return array{thread: NegotiationThread, message_id: ?int, replayed: bool}
     */
    public function decide(NegotiationThread $negotiation, Request $request, array $data): array
    {
        $expected = NegotiationDecisionService::expectedVersion($request);
        $actor = $request->user();
        abort_unless($actor?->isAuthenticationEligible() && $actor->role === 'purchasing', 403);
        $decision = $data['decision'];
        $reason = trim((string) ($data['reason'] ?? ''));
        if ($decision !== 'approve' && $reason === '') {
            $this->refuse('negotiation_flow.errors.approval_reason_required', 'approval_reason_required');
        }
        $key = RequireIdempotencyKey::keyFrom($request);
        $fingerprint = RequireIdempotencyKey::fingerprintFrom($request);
        $context = AuditContext::fromRequest($request);

        $operation = function (?UniqueConstraintViolationException $duplicate) use ($negotiation, $expected, $actor, $decision, $reason, $key, $fingerprint, $context): array {
            $pr = PurchaseRequisition::whereKey($negotiation->pr_id)->lockForUpdate()->firstOrFail();
            PrItem::where('pr_id', $pr->id)->orderBy('id')->lockForUpdate()->get(['id']);
            $quotation = Quotation::whereKey($negotiation->quotation_id)->where('pr_id', $pr->id)->lockForUpdate()->firstOrFail();
            $quotation->setRelation('purchaseRequisition', $pr);
            $thread = NegotiationThread::whereKey($negotiation->id)->lockForUpdate()->firstOrFail();
            $chat = $thread->conversation_id === null ? null : Conversation::whereKey($thread->conversation_id)->lockForUpdate()->firstOrFail();
            $thread->setRelation('conversation', $chat);
            Gate::forUser($actor)->authorize('view', $thread);

            if ($key !== null && $fingerprint !== null) {
                $event = $duplicate === null
                    ? $this->replays->find($actor->id, $key, $fingerprint)
                    : $this->replays->resolveUniqueViolation($duplicate, $actor->id, $key, $fingerprint);
                if ($event !== null) {
                    abort_unless((int) $event->negotiation_thread_id === (int) $thread->id, 404);

                    return ['thread' => $thread, 'message_id' => $event->payload['message_id'] ?? null, 'replayed' => true];
                }
            }

            SealedOffers::assertOpened($pr);
            $this->authorize($thread, $actor, $decision);
            if ($thread->status !== NegotiationStatus::PENDING_APPROVAL || $chat === null) {
                $this->refuse('negotiation.errors.invalid_transition');
            }
            if ($thread->current_offer_version !== $expected) {
                throw new OfferVersionConflictException($thread);
            }
            if ($thread->lockReason() !== null) {
                $this->refuse('notifications.conversation.quotation_in_use', 'negotiation_locked');
            }
            if ($decision === 'approve' && $thread->effectiveStatus() === NegotiationStatus::EXPIRED) {
                // Persist T12 in this transaction, then refuse after commit (below).
                $this->expiry->expireThread($thread->id);

                return ['expired' => true];
            }

            return $decision === 'approve'
                ? $this->grant($quotation, $thread, $chat, $actor, $expected, $key, $fingerprint, $context)
                : $this->sendBack($thread, $chat, $actor, $decision, $reason, $expected, $key, $fingerprint, $context);
        };

        try {
            $result = DB::transaction(fn () => $operation(null), 3);
        } catch (UniqueConstraintViolationException $exception) {
            if ($key === null) {
                throw $exception;
            }
            $result = DB::transaction(fn () => $operation($exception), 3);
        }
        if (($result['expired'] ?? false) === true) {
            $this->refuse('negotiation_flow.errors.approval_expired', 'approval_expired');
        }

        return $result;
    }

    private function authorize(NegotiationThread $thread, User $actor, string $decision): void
    {
        $requesterId = (int) $thread->approval_requested_by;
        if ($decision === 'withdraw') {
            abort_unless((int) $actor->id === $requesterId && $actor->isAuthenticationEligible(), 403);

            return;
        }

        // Snapshot from T05, not the live setting; Gate also requires an active APPROVER row.
        $snapshot = NegotiationAuditEvent::query()->where('negotiation_thread_id', $thread->id)
            ->where('event', 'approval_requested')->orderByDesc('seq')->value('payload')['approver_user_ids'] ?? [];
        abort_unless((int) $actor->id !== $requesterId
            && in_array((int) $actor->id, array_map('intval', (array) $snapshot), true)
            && Gate::forUser($actor)->allows('approve', $thread), 403);
    }

    private function grant(Quotation $quotation, NegotiationThread $thread, Conversation $chat, User $approver, int $expected, ?string $key, ?string $fingerprint, AuditContext $context): array
    {
        app(NegotiationDecisionService::class)->assertCurrentOffer($quotation, $thread, $expected);
        if ($quotation->status !== Quotation::STATUS_SUBMITTED || ! $quotation->hasAvailableItems() || $quotation->isExpired()) {
            $this->refuse('purchasing.copy.this_quotation_cannot_be_accepted');
        }

        $requester = User::find($thread->approval_requested_by);
        $agreedAt = BusinessTime::toStorage(BusinessTime::now());
        $this->quotations->transition($quotation, QuotationStatus::ACCEPTED, $approver, metadata: ['attributes' => [
            'reviewed_at' => $agreedAt, 'reviewed_by' => $approver->id, 'reviewer_notes' => null,
        ]]);
        $thread = $this->states->transition($thread, NegotiationStatus::AGREED, ['agreed_by' => $approver->id, 'agreed_at' => $agreedAt]);

        $internal = $chat->messages()->create([
            'sender_id' => $approver->id,
            'body' => __('negotiation_flow.approval_granted', ['version' => $expected]),
            'type' => 'approval',
            'visibility' => 'internal',
        ]);
        // The supplier-facing decision carries the requester as sender: no approver name leaves the buyer side.
        $external = $chat->messages()->create([
            'sender_id' => $requester?->id ?? $chat->purchasing_user_id,
            'body' => __('notifications.negotiation.accepted.message', ['pr_number' => $quotation->purchaseRequisition->pr_number ?? '#'.$quotation->pr_id]),
            'type' => 'decision',
        ]);
        $chat->markResolved();

        // T07 writes two audit events and is still one business action (one relay).
        $granted = $this->audit->record($thread, 'approval_granted', $approver, $context, ['message_id' => $internal->id], $expected, $key, $fingerprint);
        $deal = $this->audit->record($thread, 'deal_agreed', $approver, $context, ['message_id' => $external->id, 'source' => 'approval'], $expected);
        // Relay hook (Gemini): enqueue exactly one relay for T07 here.
        RelayNegotiationEvent::enqueueForAudit($deal, secondaryAuditEvent: $granted, message: $external, conversation: $chat, actor: $approver);

        return ['thread' => $thread, 'message_id' => $internal->id, 'replayed' => false];
    }

    private function sendBack(NegotiationThread $thread, Conversation $chat, User $actor, string $decision, string $reason, int $expected, ?string $key, ?string $fingerprint, AuditContext $context): array
    {
        $thread = $this->states->transition($thread, NegotiationStatus::SUBMITTED, [
            'approval_requested_by' => null,
            'approval_requested_at' => null,
        ]);
        $message = $chat->messages()->create([
            'sender_id' => $actor->id,
            'body' => __($decision === 'return' ? 'negotiation_flow.approval_returned' : 'negotiation_flow.approval_withdrawn', ['reason' => $reason]),
            'type' => 'approval',
            'visibility' => 'internal',
        ]);
        $event = $this->audit->record($thread, $decision === 'return' ? 'approval_returned' : 'approval_withdrawn', $actor, $context, [
            'message_id' => $message->id,
            'reason' => $reason,
        ], $expected, $key, $fingerprint);
        // Relay hook (Gemini): one relay for T12/T13, inside the transaction.
        RelayNegotiationEvent::enqueueForAudit($event, message: $message, conversation: $chat, actor: $actor);

        return ['thread' => $thread, 'message_id' => $message->id, 'replayed' => false];
    }

    /** Adds or upgrades a buyer participant to APPROVER; OWNER and AUDITOR rows are never downgraded. */
    private function addApprover(Conversation $chat, User $approver, User $requester): void
    {
        $participant = ConversationParticipant::query()->where('conversation_id', $chat->id)
            ->where('user_id', $approver->id)->lockForUpdate()->first();
        if ($participant === null) {
            ConversationParticipant::create([
                'conversation_id' => $chat->id,
                'user_id' => $approver->id,
                'side' => 'BUYER',
                'role' => 'APPROVER',
                'can_decide' => false,
                'added_by' => $requester->id,
                'joined_at' => now(),
            ]);

            return;
        }
        if (in_array($participant->role, ['OWNER', 'AUDITOR'], true) && $participant->removed_at === null) {
            return;
        }
        $participant->forceFill(['side' => 'BUYER', 'role' => 'APPROVER', 'can_decide' => false, 'removed_at' => null, 'added_by' => $requester->id])->save();
    }

    private function refuse(string $message, string $code = 'invalid_transition'): never
    {
        throw new NegotiationDecisionRefused(__($message), $code);
    }
}
