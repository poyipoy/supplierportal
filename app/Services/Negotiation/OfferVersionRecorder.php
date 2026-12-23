<?php

namespace App\Services\Negotiation;

use App\Enums\NegotiationStatus;
use App\Jobs\RelayNegotiationEvent;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\NegotiationOfferVersion;
use App\Models\NegotiationThread;
use App\Models\PurchaseRequisition;
use App\Models\Quotation;
use App\Models\User;
use App\Support\BusinessTime;
use App\Support\Negotiation\OfferVersionSnapshot;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use LogicException;

class OfferVersionRecorder
{
    /** Supplier answers to a counter; each is its own message type and audit event (§5.1 T04/T15). */
    public const RESPONSE_KINDS = ['counter_accepted', 'offer_held'];

    public function __construct(
        private readonly NegotiationStateEngine $states,
        private readonly NegotiationAuditRecorder $audit,
    ) {}

    /** The caller holds the PR, PR items, and quotation locks. */
    public function recordSupplierOffer(
        Quotation $quotation,
        string $kind,
        ?int $basis,
        User $actor,
        ?AuditContext $context = null,
    ): NegotiationOfferVersion {
        return $this->recordSupplierResponse($quotation, $kind, $basis, $actor, $context)['version'];
    }

    /**
     * Records a supplier offer and returns the version with its timeline message.
     * T04/T15 answers to a counter pass kind counter_accepted or offer_held, which
     * become both the message type and the audit event, plus the idempotency key.
     *
     * @return array{version: NegotiationOfferVersion, message: ?Message}
     */
    public function recordSupplierResponse(
        Quotation $quotation,
        string $kind,
        ?int $basis,
        User $actor,
        ?AuditContext $context = null,
        ?string $note = null,
        ?string $idempotencyKey = null,
        ?string $fingerprint = null,
    ): array {
        if (! $actor->isImportEligible() || (int) $actor->id !== (int) $quotation->supplier_id) {
            throw new AuthorizationException;
        }

        $thread = $this->lockThread($quotation) ?? $this->newThread($quotation);
        if ($thread->exists && $thread->effectiveStatus() === NegotiationStatus::SUBMITTED) {
            // The legacy review path may have requested a revision before it began writing thread state.
            $thread->forceFill([
                'validity_until' => $quotation->validity_period,
                'response_due_date' => null,
                'turn_started_at' => BusinessTime::toStorage(BusinessTime::now()),
            ])->save();
        } else {
            $thread = $this->states->transition($thread, NegotiationStatus::SUBMITTED, [
                'validity_until' => $quotation->validity_period,
            ]);
        }
        $this->linkOldestConversation($thread);

        $version = $this->createVersion($thread, $quotation, $kind, $basis ?? ($thread->current_offer_version ?: null), $actor, $note);
        $message = null;
        if ($thread->conversation_id !== null) {
            $conversation = Conversation::whereKey($thread->conversation_id)->lockForUpdate()->firstOrFail();
            $message = $conversation->messages()->create([
                'sender_id' => $actor->id,
                'body' => match ($kind) {
                    'counter_accepted' => __('negotiation_flow.counter_accepted', ['basis' => $version->basis_offer_version, 'version' => $version->offer_version]),
                    'offer_held' => __('negotiation_flow.offer_held', ['version' => $version->offer_version]),
                    default => __('negotiation.offer_submitted', ['version' => $version->offer_version]),
                },
                'type' => in_array($kind, self::RESPONSE_KINDS, true) ? $kind : 'offer',
                'negotiation_offer_version_id' => $version->id,
            ]);
            $conversation->markWaitingForPartner($actor);
        }
        $event = $this->audit->record(
            $thread,
            in_array($kind, self::RESPONSE_KINDS, true) ? $kind : 'offer_submitted',
            $actor,
            $context ?? AuditContext::system(),
            payload: [...$version->auditPayload(), 'message_id' => $message?->id],
            offerVersion: $version->offer_version,
            idempotencyKey: $idempotencyKey,
            requestFingerprint: $fingerprint,
        );

        if (in_array($kind, self::RESPONSE_KINDS, true)) {
            RelayNegotiationEvent::enqueueForAudit($event, message: $message, actor: $actor);
        } else {
            RelayNegotiationEvent::enqueueLegacyQuotationAction($quotation, $version->offer_version === 1 ? 'submitted' : 'revised', actor: $actor, auditEvent: $event, message: $message);
        }

        return ['version' => $version, 'message' => $message];
    }

    /** The caller holds the PR, PR items, and quotation locks. */
    public function baselineForLockedQuotation(Quotation $quotation): ?NegotiationThread
    {
        $thread = $this->lockThread($quotation);
        if ($thread !== null || $quotation->isDraft()) {
            return $thread;
        }

        $thread = $this->states->initializeBaseline($this->newThread($quotation), $quotation);
        $this->linkOldestConversation($thread);
        $version = $this->createVersion($thread, $quotation, 'baseline', null, null);
        $this->audit->record($thread, 'baseline_created', null, AuditContext::system(), payload: $version->auditPayload(), offerVersion: $version->offer_version);

        return $thread;
    }

    private function lockThread(Quotation $quotation): ?NegotiationThread
    {
        if (DB::transactionLevel() === 0) {
            throw new LogicException('An offer version must be recorded under the quotation transaction.');
        }

        return $quotation->negotiationThread()->lockForUpdate()->first();
    }

    private function newThread(Quotation $quotation): NegotiationThread
    {
        return new NegotiationThread([
            'quotation_id' => $quotation->id,
            'pr_id' => $quotation->pr_id,
            'supplier_id' => $quotation->supplier_id,
        ]);
    }

    private function linkOldestConversation(NegotiationThread $thread): void
    {
        if ($thread->conversation_id !== null) {
            return;
        }

        $conversation = Conversation::query()
            ->where('conversable_type', (new PurchaseRequisition)->getMorphClass())
            ->where('conversable_id', $thread->pr_id)
            ->where('supplier_user_id', $thread->supplier_id)
            ->whereNotIn('id', NegotiationThread::select('conversation_id')->whereNotNull('conversation_id'))
            ->orderBy('id')
            ->lockForUpdate()
            ->first();

        if ($conversation !== null) {
            $thread->update(['conversation_id' => $conversation->id]);
        }
    }

    private function createVersion(
        NegotiationThread $thread,
        Quotation $quotation,
        string $kind,
        ?int $basis,
        ?User $actor,
        ?string $note = null,
    ): NegotiationOfferVersion {
        $snapshot = OfferVersionSnapshot::fromQuotation($quotation->load('items.prItem'));
        $version = $thread->versions()->create([
            ...$snapshot->attributes,
            'offer_version' => $thread->current_offer_version + 1,
            'party' => 'SUPPLIER',
            'kind' => $kind,
            'basis_offer_version' => $basis,
            'note' => $note ?? $quotation->general_notes,
            'created_by' => $actor?->id,
            'created_by_name' => $actor?->name,
        ]);
        $version->lines()->createMany($snapshot->lines);
        $thread->update(['current_offer_version' => $version->offer_version]);

        return $version;
    }
}
