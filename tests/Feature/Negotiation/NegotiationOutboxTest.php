<?php

namespace Tests\Feature\Negotiation;

use App\Contracts\Queue\IdentifiesQueueEntity;
use App\Enums\NegotiationStatus;
use App\Events\NegotiationSignal;
use App\Jobs\RelayNegotiationEvent;
use App\Models\Conversation;
use App\Models\ConversationParticipant;
use App\Models\Message;
use App\Models\NegotiationAuditEvent;
use App\Models\NegotiationThread;
use App\Models\PurchaseRequisition;
use App\Models\User;
use App\Services\Negotiation\AuditContext;
use App\Services\Negotiation\NegotiationAuditRecorder;
use App\Services\Negotiation\NegotiationStateEngine;
use App\Services\NotificationPreferenceService;
use App\Services\NotificationService;
use App\Support\NotificationCategory;
use App\Support\Queue\QueuePayloadMeta;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use RuntimeException;
use Tests\Feature\Procurement\ProcurementFixtures;
use Tests\TestCase;

class NegotiationOutboxTest extends TestCase
{
    use ProcurementFixtures;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpProcurementActors();
        config([
            'queue.default' => 'database',
            'queue.connections.database.after_commit' => false,
            'negotiation.queue' => 'default',
            'negotiation.audit.key' => 'synthetic-outbox-test-key-0123456789abcdef',
            'negotiation.audit.key_id' => 'test-outbox-v1',
        ]);
    }

    public function test_atomic_enqueue_rolls_back_and_commits_inside_same_database_transaction(): void
    {
        [$thread, $conversation] = $this->createThreadWithConversation();
        $recorder = app(NegotiationAuditRecorder::class);

        try {
            DB::transaction(function () use ($recorder, $thread, $conversation): void {
                $audit = $recorder->record(
                    thread: $thread,
                    event: 'counter_sent',
                    actor: $this->purchasing,
                    context: AuditContext::system(),
                    payload: ['offer_version' => 2],
                    offerVersion: 2,
                );
                RelayNegotiationEvent::enqueueForAudit($audit, conversation: $conversation, actor: $this->purchasing);
                throw new RuntimeException('Simulated mid-transaction failure');
            });
            $this->fail('Expected transaction rollback exception.');
        } catch (RuntimeException $e) {
            $this->assertSame('Simulated mid-transaction failure', $e->getMessage());
        }

        $this->assertDatabaseCount('negotiation_audit_events', 0);
        $this->assertSame(0, DB::table('jobs')->count());

        $audit = DB::transaction(function () use ($recorder, $thread, $conversation): NegotiationAuditEvent {
            $audit = $recorder->record(
                thread: $thread,
                event: 'counter_sent',
                actor: $this->purchasing,
                context: AuditContext::system(),
                payload: ['offer_version' => 2],
                offerVersion: 2,
            );
            RelayNegotiationEvent::enqueueForAudit($audit, conversation: $conversation, actor: $this->purchasing);

            return $audit;
        });

        $jobRow = DB::table('jobs')->where('queue', 'default')->sole();
        $payload = json_decode((string) $jobRow->payload, true, flags: JSON_THROW_ON_ERROR);
        $meta = QueuePayloadMeta::read($payload);

        $this->assertSame(IdentifiesQueueEntity::CONVERSATION, $meta['entity_type']);
        $this->assertSame($conversation->id, (int) $meta['entity_id']);
        $this->assertSame('audit:'.$audit->id, $meta['entity_key']);
    }

    public function test_rejects_non_atomic_queue_configurations(): void
    {
        [$thread, $conversation] = $this->createThreadWithConversation();
        $recorder = app(NegotiationAuditRecorder::class);
        $audit = $recorder->record($thread, 'counter_sent', $this->purchasing, AuditContext::system(), [], 2);

        config(['queue.default' => 'redis']);
        $this->assertThrowsRuntimeException(
            fn () => RelayNegotiationEvent::enqueueForAudit($audit, conversation: $conversation, actor: $this->purchasing)
        );

        config([
            'queue.default' => 'database',
            'queue.connections.database.after_commit' => true,
        ]);
        $this->assertThrowsRuntimeException(
            fn () => RelayNegotiationEvent::enqueueForAudit($audit, conversation: $conversation, actor: $this->purchasing)
        );

        config([
            'queue.connections.database.after_commit' => false,
            'queue.connections.database.connection' => 'separate_analytics_mysql',
        ]);
        $this->assertThrowsRuntimeException(
            fn () => RelayNegotiationEvent::enqueueForAudit($audit, conversation: $conversation, actor: $this->purchasing)
        );

        $this->assertThrowsRuntimeException(
            function () {
                config(['queue.default' => 'sync']);
                RelayNegotiationEvent::assertAtomicQueueConfiguration(strictDatabase: true);
            }
        );
    }

    public function test_t07_enqueues_single_relay_for_paired_approval_granted_and_deal_agreed(): void
    {
        config(['negotiation.queue' => 'negotiations']);
        Event::fake([NegotiationSignal::class]);

        $approver = User::factory()->create(['role' => 'purchasing', 'is_active' => true]);
        [$thread, $conversation] = $this->createThreadWithConversation();
        $this->addParticipant($conversation, $approver, 'BUYER', 'APPROVER', true);

        DB::transaction(function () use ($thread, $conversation, $approver): void {
            $recorder = app(NegotiationAuditRecorder::class);
            $approvalAudit = $recorder->record($thread, 'approval_granted', $approver, AuditContext::system(), ['agreed_offer_version' => 1], 1);
            $agreedAudit = $recorder->record($thread, 'deal_agreed', $approver, AuditContext::system(), ['agreed_offer_version' => 1], 1);
            $message = $conversation->messages()->create([
                'sender_id' => $approver->id,
                'body' => 'Offer v1 approved and agreed.',
                'type' => 'decision',
                'visibility' => 'external',
            ]);

            RelayNegotiationEvent::enqueueForAudit(
                auditEvent: $agreedAudit,
                secondaryAuditEvent: $approvalAudit,
                message: $message,
                conversation: $conversation,
                actor: $approver,
            );
        });

        $this->assertSame(1, DB::table('jobs')->where('queue', 'negotiations')->count());
        $this->workQueue('negotiations');

        $this->assertSame(0, $approver->notifications()->count(), 'Approver actor must not notify themselves.');
        $supplierNote = $this->supplier->notifications()->sole();
        $buyerNote = $this->purchasing->notifications()->sole();

        $this->assertSame('negotiation.response', $supplierNote->data['event']);
        $this->assertSame(NotificationCategory::CHAT, $supplierNote->data['category']);
        $this->assertStringNotContainsString('approved internally', strtolower((string) json_encode($supplierNote->data)));
        $this->assertSame('negotiation.response', $buyerNote->data['event']);
    }

    public function test_resolves_active_participants_dynamically_and_isolates_internal_notes(): void
    {
        Event::fake([NegotiationSignal::class]);
        [$thread, $conversation] = $this->createThreadWithConversation();

        $activeCollab = User::factory()->create(['role' => 'purchasing', 'is_active' => true]);
        $removedCollab = User::factory()->create(['role' => 'purchasing', 'is_active' => true]);
        $deactivatedCollab = User::factory()->create(['role' => 'purchasing', 'is_active' => true]);

        $this->addParticipant($conversation, $activeCollab, 'BUYER', 'COLLABORATOR', false);
        $removedRow = $this->addParticipant($conversation, $removedCollab, 'BUYER', 'COLLABORATOR', false);
        $this->addParticipant($conversation, $deactivatedCollab, 'BUYER', 'COLLABORATOR', false);

        $secretBody = 'INTERNAL BUDGET CAP 42.50 USD DO NOT SHARE';
        $internalMsg = DB::transaction(function () use ($conversation, $secretBody): Message {
            $msg = $conversation->messages()->create([
                'sender_id' => $this->purchasing->id,
                'body' => $secretBody,
                'type' => 'text',
                'visibility' => 'internal',
            ]);
            RelayNegotiationEvent::enqueueForMessage($msg, actor: $this->purchasing);

            return $msg;
        });

        // Mutate participants AFTER enqueue but BEFORE worker runs to prove execution-time resolution
        $removedRow->forceFill(['removed_at' => now()])->save();
        $deactivatedCollab->forceFill(['is_active' => false])->save();

        $this->workQueue('default');

        $this->assertSame(0, $this->supplier->notifications()->count(), 'Supplier must never receive internal note notifications.');
        $this->assertSame(0, $removedCollab->notifications()->count(), 'Removed participant must not receive late notifications.');
        $this->assertSame(0, $deactivatedCollab->notifications()->count(), 'Deactivated user must not receive notifications.');
        $this->assertSame(0, $this->purchasing->notifications()->count(), 'Sender must not notify self.');

        $collabNote = $activeCollab->notifications()->sole();
        $this->assertStringNotContainsString($secretBody, json_encode($collabNote->data), 'Internal note preview must not leak into notification payload.');

        Event::assertDispatched(NegotiationSignal::class, function (NegotiationSignal $signal) use ($activeCollab, $internalMsg) {
            return $signal->recipientUserId === $activeCollab->id
                && $signal->lastMessageId === $internalMsg->id;
        });
        Event::assertNotDispatched(NegotiationSignal::class, fn (NegotiationSignal $s) => $s->recipientUserId === $this->supplier->id);
    }

    public function test_duplicate_job_delivery_keeps_single_notification_per_recipient(): void
    {
        Event::fake([NegotiationSignal::class]);
        [$thread, $conversation] = $this->createThreadWithConversation();

        $audit = DB::transaction(function () use ($thread, $conversation): NegotiationAuditEvent {
            $audit = app(NegotiationAuditRecorder::class)->record(
                $thread,
                'counter_sent',
                $this->purchasing,
                AuditContext::system(),
                ['offer_version' => 2],
                2,
            );
            RelayNegotiationEvent::enqueueForAudit($audit, conversation: $conversation, actor: $this->purchasing);

            return $audit;
        });

        $this->workQueue('default');
        // Deliver identical job payload a second time (at-least-once replay / double worker)
        app()->call([new RelayNegotiationEvent(
            conversationId: $conversation->id,
            auditEventId: $audit->id,
            actorId: $this->purchasing->id,
            locale: 'en',
        ), 'handle']);

        $this->assertSame(1, $this->supplier->notifications()->count(), 'Deterministic UUIDv5 eventKey must deduplicate retries.');
    }

    public function test_transient_failure_retries_with_backoff_and_permanent_failure_goes_to_dlq(): void
    {
        // 1. Permanent contract failure moves directly to failed_jobs without retry
        RelayNegotiationEvent::dispatch(
            conversationId: 99999999,
            auditEventId: 99999999,
            actorId: $this->purchasing->id,
        )->onQueue('default');

        $this->workQueue('default');

        $this->assertSame(0, DB::table('jobs')->where('queue', 'default')->count());
        $failed = DB::table('failed_jobs')->sole();
        $this->assertSame('permanent', $failed->failure_kind);
        $this->assertSame(RelayNegotiationEvent::class, $failed->job_class);
        $this->assertSame(IdentifiesQueueEntity::CONVERSATION, $failed->entity_type);
        $this->assertSame(99999999, (int) $failed->entity_id);

        // 2. Transient deadlock error releases back to queue with exponential backoff, then succeeds
        config(['negotiation.queue' => 'negotiations']);
        [$thread, $conversation] = $this->createThreadWithConversation();
        $audit = app(NegotiationAuditRecorder::class)->record($thread, 'counter_sent', $this->purchasing, AuditContext::system(), [], 1);
        RelayNegotiationEvent::enqueueForAudit($audit, conversation: $conversation, actor: $this->purchasing);

        $realNotificationService = app(NotificationService::class);
        $mock = \Mockery::mock(NotificationService::class);
        $mock->shouldReceive('send')->once()->andThrow(new RuntimeException('Deadlock found when trying to get lock; try restarting transaction'));
        $this->app->instance(NotificationService::class, $mock);

        $this->workQueue('negotiations');

        $this->assertSame(1, DB::table('failed_jobs')->count(), 'Transient error must not create new failed_jobs row.');
        $released = DB::table('jobs')->where('queue', 'negotiations')->sole();
        $this->assertSame(1, (int) $released->attempts);
        $this->assertGreaterThanOrEqual(22, (int) $released->available_at - now()->getTimestamp());

        // Clear transient failure and rerun ready job
        $this->app->instance(NotificationService::class, $realNotificationService);
        DB::table('jobs')->where('id', $released->id)->update(['available_at' => now()->subSecond()->getTimestamp()]);
        $this->workQueue('negotiations');

        $this->assertSame(0, DB::table('jobs')->where('queue', 'negotiations')->count());
        $this->assertSame(1, $this->supplier->notifications()->count());
    }

    public function test_negotiation_preferences_and_conversation_mute_apply_correctly(): void
    {
        Event::fake([NegotiationSignal::class]);
        [$thread, $conversation] = $this->createThreadWithConversation();
        $prefService = app(NotificationPreferenceService::class);
        $prefService->mute($this->supplier, 'conversation', $conversation->id);

        $audit = app(NegotiationAuditRecorder::class)->record($thread, 'counter_sent', $this->purchasing, AuditContext::system(), [], 2);
        RelayNegotiationEvent::enqueueForAudit($audit, conversation: $conversation, actor: $this->purchasing);

        $this->workQueue('default');

        $stored = $this->supplier->notifications()->sole();
        $this->assertSame('negotiation.counter', $stored->data['event']);
        $this->assertTrue((bool) ($stored->data['silent'] ?? false), 'Muted conversation must silence counter popup while keeping DB row.');

        $this->assertArrayHasKey('negotiation_counter', $prefService->registry());
        $this->assertArrayHasKey('negotiation_response', $prefService->registry());
        $this->assertArrayHasKey('negotiation_approval', $prefService->registry());
        $this->assertArrayHasKey('negotiation_expired', $prefService->registry());
        $this->assertSame('negotiation_approval', $prefService->keyForSourceEvent($this->purchasing, 'negotiation.approval'));
        $this->assertNull($prefService->keyForSourceEvent($this->supplier, 'negotiation.approval'), 'Approval preference is buyer-only.');
    }

    /**
     * @return array{0: NegotiationThread, 1: Conversation}
     */
    private function createThreadWithConversation(): array
    {
        $pr = $this->createRequisition();
        $quotation = $this->createQuotation($pr);
        $conversation = Conversation::create([
            'conversable_type' => PurchaseRequisition::class,
            'conversable_id' => $pr->id,
            'purchasing_user_id' => $this->purchasing->id,
            'supplier_user_id' => $this->supplier->id,
            'status' => Conversation::STATUS_OPEN,
        ]);
        $thread = new NegotiationThread([
            'quotation_id' => $quotation->id,
            'pr_id' => $pr->id,
            'supplier_id' => $this->supplier->id,
            'conversation_id' => $conversation->id,
            'current_offer_version' => 1,
            'audit_seq' => 0,
            'audit_head_hash' => null,
        ]);
        $thread = (new NegotiationStateEngine)->transition($thread, NegotiationStatus::SUBMITTED, [
            'validity_until' => $quotation->validity_period?->toDateString(),
        ]);
        $this->addParticipant($conversation, $this->purchasing, 'BUYER', 'OWNER', true);
        $this->addParticipant($conversation, $this->supplier, 'SUPPLIER', 'OWNER', false);

        return [$thread->fresh(), $conversation->fresh()];
    }

    private function addParticipant(
        Conversation $conversation,
        User $user,
        string $side,
        string $role,
        bool $canDecide,
    ): ConversationParticipant {
        return ConversationParticipant::updateOrCreate(
            [
                'conversation_id' => $conversation->id,
                'user_id' => $user->id,
            ],
            [
                'side' => $side,
                'role' => $role,
                'can_decide' => $canDecide,
                'added_by' => $this->purchasing->id,
                'joined_at' => now(),
                'removed_at' => null,
            ],
        );
    }

    private function workQueue(string $queue): void
    {
        Artisan::call('queue:work', [
            'connection' => 'database',
            '--queue' => $queue,
            '--once' => true,
            '--no-interaction' => true,
        ]);
    }

    private function assertThrowsRuntimeException(callable $callback): void
    {
        try {
            $callback();
            $this->fail('Expected RuntimeException to be thrown.');
        } catch (RuntimeException) {
            $this->addToAssertionCount(1);
        }
    }
}
