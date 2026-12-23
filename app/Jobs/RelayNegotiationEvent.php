<?php

namespace App\Jobs;

use App\Contracts\Queue\IdentifiesQueueEntity;
use App\Events\NegotiationSignal;
use App\Exceptions\Queue\PermanentJobFailure;
use App\Jobs\Concerns\RetriesWithBackoff;
use App\Jobs\Middleware\ClassifyJobFailure;
use App\Models\Conversation;
use App\Models\ConversationParticipant;
use App\Models\Message;
use App\Models\NegotiationAuditEvent;
use App\Models\NegotiationThread;
use App\Models\PurchaseOrder;
use App\Models\PurchaseRequisition;
use App\Models\Quotation;
use App\Models\User;
use App\Services\NotificationService;
use App\Support\Negotiation\NegotiationFeatures;
use App\Support\NotificationCategory;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

/**
 * Atomic transactional outbox job (NEG-19 / NEG-20).
 * Resolves recipients dynamically at execution time by active participation,
 * role, and channel visibility, delivers idempotent bell notifications, and
 * emits compact §5.4 signals without failing on broadcaster errors.
 */
class RelayNegotiationEvent implements IdentifiesQueueEntity, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, RetriesWithBackoff, SerializesModels;

    public int $tries = 3;

    public int $timeout = 60;

    public bool $failOnTimeout = true;

    public function __construct(
        public readonly ?int $conversationId = null,
        public readonly ?int $auditEventId = null,
        public readonly ?int $messageId = null,
        public readonly ?int $secondaryAuditEventId = null,
        public readonly ?int $actorId = null,
        public readonly string $locale = 'en',
        public readonly ?string $legacyQuotationAction = null,
        public readonly ?int $quotationId = null,
    ) {
        $this->onQueue(NegotiationFeatures::queue());
    }

    /**
     * @return list<object>
     */
    public function middleware(): array
    {
        return [new ClassifyJobFailure];
    }

    /**
     * @return array{type: string, id: int, key?: string}|null
     */
    public function queueEntity(): ?array
    {
        $key = match (true) {
            $this->auditEventId !== null => 'audit:'.$this->auditEventId,
            $this->messageId !== null => 'message:'.$this->messageId,
            $this->legacyQuotationAction !== null && $this->quotationId !== null => 'legacy:'.$this->legacyQuotationAction.':'.$this->quotationId,
            default => null,
        };

        if ($this->conversationId !== null) {
            return array_filter([
                'type' => IdentifiesQueueEntity::CONVERSATION,
                'id' => $this->conversationId,
                'key' => $key,
            ], fn ($v) => $v !== null);
        }

        if ($this->auditEventId !== null) {
            return [
                'type' => IdentifiesQueueEntity::NEGOTIATION_THREAD,
                'id' => $this->auditEventId,
                'key' => 'audit:'.$this->auditEventId,
            ];
        }

        return null;
    }

    public static function assertAtomicQueueConfiguration(?string $modelConnection = null, bool $strictDatabase = false): void
    {
        $queueName = (string) config('queue.default');
        $queueConfig = config("queue.connections.{$queueName}", []);
        $driver = is_array($queueConfig) ? ($queueConfig['driver'] ?? null) : null;

        if ($driver === 'sync' && app()->environment('testing') && ! $strictDatabase) {
            return;
        }

        if ($driver !== 'database') {
            throw new RuntimeException('Negotiation relay requires the database queue driver for transactional outbox atomicity.');
        }

        if (($queueConfig['after_commit'] ?? false) !== false) {
            throw new RuntimeException('Negotiation relay requires queue.connections.database.after_commit=false.');
        }

        $queueDbConnection = ($queueConfig['connection'] ?? null) ?: config('database.default');
        $expectedDbConnection = $modelConnection ?: config('database.default');
        if ($queueDbConnection !== $expectedDbConnection) {
            throw new RuntimeException('Negotiation relay requires the database queue connection to match the transactional model connection.');
        }
    }

    public static function enqueueForAudit(
        NegotiationAuditEvent $auditEvent,
        ?NegotiationAuditEvent $secondaryAuditEvent = null,
        ?Message $message = null,
        ?Conversation $conversation = null,
        ?User $actor = null,
        ?string $locale = null,
    ): self {
        self::assertAtomicQueueConfiguration($auditEvent->getConnectionName());
        $auditEvent->loadMissing('thread');
        $resolvedConversationId = $conversation?->id ?? $message?->conversation_id ?? $auditEvent->thread?->conversation_id;

        $job = new self(
            conversationId: $resolvedConversationId,
            auditEventId: (int) $auditEvent->getKey(),
            messageId: $message?->getKey() !== null ? (int) $message->getKey() : null,
            secondaryAuditEventId: $secondaryAuditEvent?->getKey() !== null ? (int) $secondaryAuditEvent->getKey() : null,
            actorId: $actor?->getKey() !== null ? (int) $actor->getKey() : $auditEvent->actor_id,
            locale: $locale ?: app()->getLocale(),
            quotationId: $auditEvent->thread?->quotation_id,
        );
        self::dispatchJob($job);

        return $job;
    }

    public static function enqueueForMessage(
        Message $message,
        ?NegotiationAuditEvent $auditEvent = null,
        ?User $actor = null,
        ?string $locale = null,
    ): self {
        self::assertAtomicQueueConfiguration($message->getConnectionName());

        $job = new self(
            conversationId: (int) $message->conversation_id,
            auditEventId: $auditEvent?->getKey() !== null ? (int) $auditEvent->getKey() : null,
            messageId: (int) $message->getKey(),
            actorId: $actor?->getKey() !== null ? (int) $actor->getKey() : $message->sender_id,
            locale: $locale ?: app()->getLocale(),
        );
        self::dispatchJob($job);

        return $job;
    }

    public static function enqueueLegacyQuotationAction(
        Quotation $quotation,
        string $action,
        ?User $actor = null,
        ?Conversation $conversation = null,
        ?NegotiationAuditEvent $auditEvent = null,
        ?NegotiationAuditEvent $secondaryAuditEvent = null,
        ?Message $message = null,
        ?string $locale = null,
    ): self {
        self::assertAtomicQueueConfiguration($quotation->getConnectionName());

        $job = new self(
            conversationId: $conversation?->id ?? $message?->conversation_id ?? $auditEvent?->thread?->conversation_id,
            auditEventId: $auditEvent?->getKey() !== null ? (int) $auditEvent->getKey() : null,
            messageId: $message?->getKey() !== null ? (int) $message->getKey() : null,
            secondaryAuditEventId: $secondaryAuditEvent?->getKey() !== null ? (int) $secondaryAuditEvent->getKey() : null,
            actorId: $actor?->getKey() !== null ? (int) $actor->getKey() : null,
            locale: $locale ?: app()->getLocale(),
            legacyQuotationAction: $action,
            quotationId: (int) $quotation->getKey(),
        );
        self::dispatchJob($job);

        return $job;
    }

    private static function dispatchJob(self $job): void
    {
        dispatch($job);
    }

    public function handle(NotificationService $notifications): void
    {
        $auditEvent = $this->auditEventId !== null
            ? NegotiationAuditEvent::query()->with('thread.quotation.purchaseRequisition')->find($this->auditEventId)
            : null;
        if ($this->auditEventId !== null && $auditEvent === null) {
            throw new PermanentJobFailure('Negotiation audit event missing during relay.', 'contract');
        }

        $message = $this->messageId !== null
            ? Message::query()->with(['conversation', 'sender'])->find($this->messageId)
            : null;
        if ($this->messageId !== null && $message === null) {
            throw new PermanentJobFailure('Conversation message missing during relay.', 'contract');
        }

        $conversation = $this->conversationId !== null
            ? Conversation::query()->with('conversable')->find($this->conversationId)
            : ($message?->conversation ?? $auditEvent?->thread?->conversation);
        if ($this->conversationId !== null && $conversation === null) {
            throw new PermanentJobFailure('Conversation missing during relay.', 'contract');
        }

        $quotation = $this->quotationId !== null
            ? Quotation::query()->with(['purchaseRequisition.creator', 'supplier'])->find($this->quotationId)
            : $auditEvent?->thread?->quotation;
        if ($this->quotationId !== null && $quotation === null) {
            throw new PermanentJobFailure('Quotation missing during relay.', 'contract');
        }

        $thread = $auditEvent?->thread ?? $this->resolveThread($conversation, $quotation);
        $isInternalMessage = $message !== null && $message->visibility === 'internal';
        $actorId = $this->actorId ?? ($auditEvent !== null ? $auditEvent->actor_id : $message?->sender_id);

        $recipients = $this->resolveRecipients(
            conversation: $conversation,
            quotation: $quotation,
            actorId: $actorId !== null ? (int) $actorId : null,
            auditEventName: $auditEvent?->event,
            isInternalMessage: $isInternalMessage,
        );
        if ($auditEvent?->event === 'approval_requested' && isset($auditEvent->payload['approver_user_ids'])) {
            $eligible = array_map('intval', $auditEvent->payload['approver_user_ids']);
            $recipients = $recipients->filter(fn (User $user) => in_array((int) $user->id, $eligible, true))->values();
        }

        if ($recipients->isEmpty()) {
            return;
        }

        if ($auditEvent?->event !== 'participant_updated') {
            $this->deliverNotifications(
                notifications: $notifications,
                recipients: $recipients,
                conversation: $conversation,
                thread: $thread,
                quotation: $quotation,
                auditEvent: $auditEvent,
                message: $message,
                isInternalMessage: $isInternalMessage,
            );
        }

        $this->broadcastSignals($recipients, $conversation, $thread, $auditEvent, $message);
    }

    /**
     * @return Collection<int, User>
     */
    private function resolveRecipients(
        ?Conversation $conversation,
        ?Quotation $quotation,
        ?int $actorId,
        ?string $auditEventName,
        bool $isInternalMessage,
    ): Collection {
        $buyerOnly = $isInternalMessage || in_array($auditEventName, [
            'approval_requested',
            'participant_joined',
            'participant_updated',
            'participant_removed',
            'internal_note',
        ], true);

        if ($conversation !== null) {
            $participants = $conversation->participants()
                ->whereNull('removed_at')
                ->with('user.supplierScopes')
                ->get();

            return $participants
                ->filter(function (ConversationParticipant $participant) use ($conversation, $actorId, $buyerOnly, $auditEventName): bool {
                    $user = $participant->user;
                    if (! $user instanceof User || (int) $user->id === $actorId) {
                        return false;
                    }
                    if ($conversation->activeParticipant($user) === null) {
                        return false;
                    }
                    if ($buyerOnly && ($participant->side !== 'BUYER' || $user->isSupplier())) {
                        return false;
                    }
                    if ($auditEventName === 'approval_requested' && ! in_array($participant->role, ['APPROVER', 'OWNER'], true) && ! $participant->can_decide) {
                        return false;
                    }

                    return true;
                })
                ->map(fn (ConversationParticipant $participant) => $participant->user)
                ->unique('id')
                ->values();
        }

        if ($quotation !== null && ! $buyerOnly) {
            $fallback = $actorId !== null && $quotation->supplier && (int) $quotation->supplier_id !== $actorId
                ? $quotation->supplier
                : $quotation->purchaseRequisition?->creator;

            if ($fallback instanceof User && $fallback->is_active && ($fallback->isPurchasing() || $fallback->isImportEligible())) {
                return collect([$fallback]);
            }
        }

        return collect();
    }

    /**
     * @param  Collection<int, User>  $recipients
     */
    private function deliverNotifications(
        NotificationService $notifications,
        Collection $recipients,
        ?Conversation $conversation,
        ?NegotiationThread $thread,
        ?Quotation $quotation,
        ?NegotiationAuditEvent $auditEvent,
        ?Message $message,
        bool $isInternalMessage,
    ): void {
        [$event, $title, $body, $replace, $eventKey, $icon] = $this->resolveNotificationContent(
            conversation: $conversation,
            thread: $thread,
            quotation: $quotation,
            auditEvent: $auditEvent,
            message: $message,
            isInternalMessage: $isInternalMessage,
        );

        $baseData = array_filter([
            'category' => str_starts_with($event, 'quotation.') && $event !== 'quotation.negotiation_message'
                ? NotificationCategory::QUOTATION : NotificationCategory::CHAT,
            'event' => $event,
            'conversation_id' => $conversation?->id,
            'negotiation_thread_id' => $thread?->id,
            'offer_version' => $auditEvent?->offer_version ?? $thread?->current_offer_version,
            'quotation_id' => $quotation?->id ?? $thread?->quotation_id,
            'pr_id' => $thread?->pr_id ?? $quotation?->pr_id,
            'message_id' => $message?->id,
            'visibility' => $isInternalMessage ? 'internal' : ($message?->visibility),
        ], fn ($v) => $v !== null);

        foreach ($recipients->groupBy(fn (User $u) => $u->isSupplier() ? 'supplier' : 'buyer') as $side => $group) {
            $url = $this->resolveRecipientUrl($side === 'supplier', $conversation, $quotation);
            $notifications->send(
                recipients: $group,
                event: $event,
                eventKey: $eventKey,
                title: $title,
                message: $body,
                url: $url,
                icon: $icon,
                data: $baseData,
                replace: $replace,
            );
        }
    }

    /**
     * @return array{0: string, 1: string, 2: string, 3: array<string, mixed>, 4: string, 5: string}
     */
    private function resolveNotificationContent(
        ?Conversation $conversation,
        ?NegotiationThread $thread,
        ?Quotation $quotation,
        ?NegotiationAuditEvent $auditEvent,
        ?Message $message,
        bool $isInternalMessage,
    ): array {
        $prNumber = $this->resolvePrNumber($conversation, $thread, $quotation);

        if ($this->legacyQuotationAction !== null && ! $isInternalMessage) {
            $action = $this->legacyQuotationAction;
            [$event, $title, $body] = match ($action) {
                'submitted' => ['quotation.submitted', 'supplier.copy.new_quotation_received', 'supplier.notify.submitted_body'],
                'revised' => ['quotation.revised', 'supplier.notify.revised_title', 'supplier.notify.revised_body'],
                'accepted' => ['quotation.accepted', 'purchasing.notify.accepted_title', 'purchasing.notify.accepted_body'],
                'rejected' => ['quotation.rejected', 'purchasing.notify.rejected_title', 'purchasing.notify.rejected_body'],
                'revision_requested' => ['quotation.revision_requested', 'purchasing.copy.quotation_revision_requested', 'purchasing.notify.revision_body'],
                default => ['quotation.negotiation_message', 'notifications.negotiation.message.title', 'notifications.negotiation.message.message'],
            };
            $key = $auditEvent ? 'negotiation:'.$auditEvent->id : ($message ? $event.':'.$message->id : $event.':'.$quotation?->id.':'.$quotation?->updated_at?->getTimestamp());

            return [$event, $title, $body, ['pr_number' => $prNumber, 'name' => $quotation?->supplier?->name ?? '-'], $key, 'message-circle-more'];
        }

        if ($auditEvent !== null) {
            $event = match ($auditEvent->event) {
                'counter_sent', 'revision_requested' => 'negotiation.counter',
                'approval_requested' => 'negotiation.approval',
                'offer_expired' => 'negotiation.expired',
                default => 'negotiation.response',
            };

            $copyKey = match ($auditEvent->event) {
                'counter_sent', 'revision_requested' => 'notifications.negotiation.counter_sent',
                'offer_submitted' => 'notifications.negotiation.offer_submitted',
                'approval_requested' => 'notifications.negotiation.approval_requested',
                'deal_agreed', 'approval_granted' => 'notifications.negotiation.deal_agreed',
                'deal_rejected' => 'notifications.negotiation.deal_rejected',
                'offer_expired' => 'notifications.negotiation.offer_expired',
                'award_released' => 'notifications.negotiation.award_released',
                default => 'notifications.negotiation.message',
            };

            return [
                $event,
                $copyKey.'.title',
                $copyKey.'.message',
                [
                    'pr_number' => $prNumber,
                    'version' => (string) ($auditEvent->offer_version ?? $thread?->current_offer_version ?? 1),
                ],
                'negotiation:'.$auditEvent->id,
                'message-circle-more',
            ];
        }

        if ($message !== null) {
            if ($isInternalMessage) {
                // Internal notes must NEVER copy body text into notifications or signal payloads.
                return [
                    'conversation.message_created',
                    'notifications.negotiation.internal_note.title',
                    'notifications.negotiation.internal_note.message',
                    ['pr_number' => $prNumber],
                    'conversation.message_created:'.$message->id,
                    'message-circle-more',
                ];
            }

            $senderName = $message->sender?->name ?? __('negotiation.system');
            $rawBody = trim(preg_replace('/\s+/', ' ', (string) $message->body) ?? '');
            $hasPreview = $rawBody !== '';
            $preview = $hasPreview ? Str::limit($rawBody, 50) : '';

            return [
                'conversation.message_created',
                'notifications.chat.message_title',
                $hasPreview ? 'notifications.chat.message_body' : 'notifications.chat.attachment_body',
                ['sender' => $senderName, 'preview' => $preview],
                'conversation.message_created:'.$message->id,
                'message-circle-more',
            ];
        }

        $action = (string) ($this->legacyQuotationAction ?? 'negotiation_message');
        $event = match ($action) {
            'revision_requested', 'counter_sent' => 'quotation.revision_requested',
            'accepted' => 'quotation.accepted',
            'rejected' => 'quotation.rejected',
            default => 'quotation.negotiation_message',
        };
        $copyPrefix = match ($action) {
            'revision_requested' => 'notifications.negotiation.revision',
            'accepted' => 'notifications.negotiation.accepted',
            'rejected' => 'notifications.negotiation.rejected',
            default => 'notifications.negotiation.message',
        };

        return [
            $event,
            $copyPrefix.'.title',
            $copyPrefix.'.message',
            ['pr_number' => $prNumber],
            $event.':'.($quotation?->id ?? $this->quotationId ?? 0).':'.($quotation?->updated_at?->getTimestamp() ?? 0),
            'message-circle-more',
        ];
    }

    /**
     * @param  Collection<int, User>  $recipients
     */
    private function broadcastSignals(
        Collection $recipients,
        ?Conversation $conversation,
        ?NegotiationThread $thread,
        ?NegotiationAuditEvent $auditEvent,
        ?Message $message,
    ): void {
        if (! NegotiationFeatures::realtimeSignalEnabled() || $conversation === null) {
            return;
        }

        $occurredAt = ($auditEvent?->occurred_at ?? $message?->created_at ?? Carbon::now())
            ->toImmutable()
            ->setTimezone('UTC')
            ->format('Y-m-d\TH:i:s\Z');
        $status = $thread?->effectiveStatus()->value;
        $offerVersion = $auditEvent?->offer_version ?? $thread?->current_offer_version;
        $lastMessageId = $message?->id;

        foreach ($recipients as $recipient) {
            try {
                broadcast(new NegotiationSignal(
                    recipientUserId: (int) $recipient->id,
                    conversationHash: (string) $conversation->getRouteKey(),
                    negotiationHash: $thread?->getRouteKey(),
                    lastMessageId: $lastMessageId !== null ? (int) $lastMessageId : null,
                    offerVersion: $offerVersion !== null ? (int) $offerVersion : null,
                    status: $status,
                    occurredAt: $occurredAt,
                ));
            } catch (Throwable $exception) {
                Log::warning('Negotiation realtime signal broadcast failed; polling fallback remains active.', [
                    'conversation_id' => $conversation->id,
                    'recipient_id' => $recipient->id,
                    'exception_class' => $exception::class,
                ]);
            }
        }
    }

    private function resolveThread(?Conversation $conversation, ?Quotation $quotation): ?NegotiationThread
    {
        if ($quotation !== null) {
            return NegotiationThread::query()->where('quotation_id', $quotation->id)->first();
        }
        if ($conversation !== null) {
            return NegotiationThread::query()->where('conversation_id', $conversation->id)->first();
        }

        return null;
    }

    private function resolvePrNumber(?Conversation $conversation, ?NegotiationThread $thread, ?Quotation $quotation): string
    {
        if ($quotation?->purchaseRequisition?->pr_number) {
            return (string) $quotation->purchaseRequisition->pr_number;
        }
        if ($thread !== null) {
            $thread->loadMissing('purchaseRequisition');
            if ($thread->purchaseRequisition?->pr_number) {
                return (string) $thread->purchaseRequisition->pr_number;
            }
        }
        if ($conversation?->conversable instanceof PurchaseRequisition) {
            return (string) $conversation->conversable->pr_number;
        }
        if ($conversation?->conversable instanceof PurchaseOrder) {
            return (string) $conversation->conversable->po_number;
        }

        return '-';
    }

    private function resolveRecipientUrl(bool $isSupplier, ?Conversation $conversation, ?Quotation $quotation): string
    {
        if ($conversation !== null) {
            $routeName = $isSupplier ? 'supplier.conversations.show' : 'purchasing.conversations.show';
            if (Route::has($routeName)) {
                return route($routeName, $conversation, absolute: false);
            }
        }

        if ($quotation !== null) {
            $routeName = $isSupplier ? 'supplier.quotations.show' : 'purchasing.quotations.show';
            if (Route::has($routeName)) {
                return route($routeName, $quotation, absolute: false);
            }
        }

        return '#';
    }
}
