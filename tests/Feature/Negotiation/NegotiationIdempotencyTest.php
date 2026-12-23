<?php

namespace Tests\Feature\Negotiation;

use App\Enums\NegotiationStatus;
use App\Exceptions\Negotiation\IdempotencyConflictException;
use App\Http\Middleware\RequireIdempotencyKey;
use App\Models\Attachment;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\NegotiationAuditEvent;
use App\Models\NegotiationThread;
use App\Models\PurchaseRequisition;
use App\Models\User;
use App\Services\FileSecurity\FileInspectionService;
use App\Services\Negotiation\AuditContext;
use App\Services\Negotiation\ConversationMessageIdempotency;
use App\Services\Negotiation\NegotiationAuditRecorder;
use App\Services\Negotiation\NegotiationReplayGuard;
use App\Services\Negotiation\NegotiationStateEngine;
use App\Services\NotificationService;
use App\Support\NotificationCategory;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use PDOException;
use Tests\Feature\Procurement\ProcurementFixtures;
use Tests\TestCase;

class NegotiationIdempotencyTest extends TestCase
{
    use ProcurementFixtures;
    use RefreshDatabase;

    private const TEST_KEY_ID = 'test-idempotency-key-v1';

    private const TEST_KEY = 'synthetic-neg-idempotency-key-v1-test-only';

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpProcurementActors();
        config([
            'negotiation.audit.key_id' => self::TEST_KEY_ID,
            'negotiation.audit.key' => self::TEST_KEY,
            'negotiation.audit.previous_keys' => [],
        ]);

        Route::middleware([RequireIdempotencyKey::class])
            ->post('/_test/negotiations/{negotiation}/action', function (Request $request) {
                if ($request->boolean('force_validation_error')) {
                    $request->validate(['note' => 'required|string']);
                }

                return response()->json([
                    'success' => true,
                    'key' => RequireIdempotencyKey::keyFrom($request),
                    'fingerprint' => RequireIdempotencyKey::fingerprintFrom($request),
                ]);
            })
            ->name('test.negotiations.action');
    }

    public function test_middleware_requires_valid_uuid_v4_idempotency_key_with_400(): void
    {
        $this->actingAs($this->purchasing)
            ->postJson('/_test/negotiations/abc123/action', ['decision' => 'accept'])
            ->assertStatus(400)
            ->assertJson([
                'success' => false,
                'code' => 'idempotency_key_required',
            ]);

        foreach (['not-a-uuid', '11111111-1111-1111-8111-111111111111', ''] as $invalid) {
            $this->actingAs($this->purchasing)
                ->withHeader('Idempotency-Key', $invalid)
                ->postJson('/_test/negotiations/abc123/action', ['decision' => 'accept'])
                ->assertStatus(400)
                ->assertJson([
                    'success' => false,
                    'code' => 'idempotency_key_required',
                ]);
        }

        $uuidV4Upper = '11111111-1111-4111-8111-111111111111';
        $this->actingAs($this->purchasing)
            ->withHeader('Idempotency-Key', strtoupper($uuidV4Upper))
            ->postJson('/_test/negotiations/abc123/action', ['decision' => 'accept'])
            ->assertOk()
            ->assertJsonPath('key', $uuidV4Upper);
    }

    public function test_middleware_computes_deterministic_canonical_fingerprint_for_route_params_and_body(): void
    {
        $uuid = (string) Str::uuid();

        $first = $this->actingAs($this->purchasing)
            ->withHeader('Idempotency-Key', $uuid)
            ->postJson('/_test/negotiations/thread-1/action', [
                'b' => 2,
                'a' => 1,
                '_token' => 'csrf-first',
            ])
            ->assertOk()
            ->json('fingerprint');

        $second = $this->actingAs($this->purchasing)
            ->withHeader('Idempotency-Key', $uuid)
            ->postJson('/_test/negotiations/thread-1/action', [
                'a' => 1,
                '_token' => 'csrf-second',
                'b' => 2,
            ])
            ->assertOk()
            ->json('fingerprint');

        $differentParam = $this->actingAs($this->purchasing)
            ->withHeader('Idempotency-Key', $uuid)
            ->postJson('/_test/negotiations/thread-2/action', [
                'a' => 1,
                'b' => 2,
            ])
            ->assertOk()
            ->json('fingerprint');

        $differentBody = $this->actingAs($this->purchasing)
            ->withHeader('Idempotency-Key', $uuid)
            ->postJson('/_test/negotiations/thread-1/action', [
                'a' => 1,
                'b' => 3,
            ])
            ->assertOk()
            ->json('fingerprint');

        $this->assertSame(64, strlen($first));
        $this->assertSame($first, $second);
        $this->assertNotSame($first, $differentParam);
        $this->assertNotSame($first, $differentBody);
    }

    public function test_replay_guard_scopes_keys_per_actor_and_returns_event_even_after_status_changes(): void
    {
        $thread = $this->createSubmittedThread();
        $otherBuyer = User::factory()->create(['role' => 'purchasing', 'is_active' => true]);
        $guard = app(NegotiationReplayGuard::class);
        $recorder = app(NegotiationAuditRecorder::class);

        $key = (string) Str::uuid();
        $fingerprintA = hash('sha256', 'actor-a-payload');
        $fingerprintB = hash('sha256', 'actor-b-payload');

        $recordedA = $recorder->record(
            thread: $thread,
            event: 'counter_sent',
            actor: $this->purchasing,
            context: AuditContext::system(),
            payload: ['offer_version' => 2],
            offerVersion: 2,
            idempotencyKey: $key,
            requestFingerprint: $fingerprintA,
        );

        // Status moves on after the original request completed.
        $engine = new NegotiationStateEngine;
        $thread = $engine->transition($thread, NegotiationStatus::COUNTERED);
        $thread = $engine->transition($thread, NegotiationStatus::SUBMITTED);
        $thread = $engine->transition($thread, NegotiationStatus::AGREED);

        $replayed = DB::transaction(fn () => $guard->find($this->purchasing->id, $key, $fingerprintA));
        $this->assertNotNull($replayed);
        $this->assertSame($recordedA->id, $replayed->id);

        // Another actor with the same key must not see Actor A's replay event and may reuse the UUID independently.
        $otherLookup = DB::transaction(fn () => $guard->find($otherBuyer->id, $key, $fingerprintA));
        $this->assertNull($otherLookup);

        $recordedB = $recorder->record(
            thread: $thread,
            event: 'note_added',
            actor: $otherBuyer,
            context: AuditContext::system(),
            payload: ['note' => 'separate actor'],
            idempotencyKey: $key,
            requestFingerprint: $fingerprintB,
        );
        $this->assertNotSame($recordedA->id, $recordedB->id);
        $this->assertSame(2, NegotiationAuditEvent::query()->where('idempotency_key', $key)->count());
    }

    public function test_replay_guard_rejects_same_key_with_different_fingerprint_as_422(): void
    {
        $thread = $this->createSubmittedThread();
        $guard = app(NegotiationReplayGuard::class);
        $recorder = app(NegotiationAuditRecorder::class);

        $key = (string) Str::uuid();
        $recorder->record(
            thread: $thread,
            event: 'counter_sent',
            actor: $this->purchasing,
            context: AuditContext::system(),
            payload: ['offer_version' => 2],
            offerVersion: 2,
            idempotencyKey: $key,
            requestFingerprint: hash('sha256', 'first-body'),
        );

        Route::middleware([RequireIdempotencyKey::class])
            ->post('/_test/negotiations/replay-conflict', function (Request $request) use ($guard) {
                $guard->find(
                    $request->user()->id,
                    (string) RequireIdempotencyKey::keyFrom($request),
                    (string) RequireIdempotencyKey::fingerprintFrom($request),
                );

                return response()->json(['success' => true]);
            });

        $this->actingAs($this->purchasing)
            ->withHeader('Idempotency-Key', $key)
            ->postJson('/_test/negotiations/replay-conflict', ['decision' => 'reject'])
            ->assertStatus(422)
            ->assertJson([
                'success' => false,
                'code' => 'idempotency_key_reused',
            ]);
    }

    public function test_replay_guard_recovers_from_unique_constraint_violation_without_500(): void
    {
        $thread = $this->createSubmittedThread();
        $guard = app(NegotiationReplayGuard::class);
        $recorder = app(NegotiationAuditRecorder::class);

        $key = (string) Str::uuid();
        $fingerprint = hash('sha256', 'concurrent-body');
        $existing = $recorder->record(
            thread: $thread,
            event: 'deal_agreed',
            actor: $this->purchasing,
            context: AuditContext::system(),
            payload: ['offer_version' => 1],
            offerVersion: 1,
            idempotencyKey: $key,
            requestFingerprint: $fingerprint,
        );

        $pdoException = new PDOException('SQLSTATE[23000]: Integrity constraint violation: 1062 Duplicate entry for key \'neg_audit_actor_key_unique\'');
        $pdoException->errorInfo = ['23000', 1062, 'Duplicate entry for key \'neg_audit_actor_key_unique\''];
        $queryException = new QueryException('mysql', 'insert into negotiation_audit_events ...', [], $pdoException);

        $recovered = $guard->resolveUniqueViolation($queryException, $this->purchasing->id, $key, $fingerprint);
        $this->assertSame($existing->id, $recovered->id);

        $this->expectException(IdempotencyConflictException::class);
        $guard->resolveUniqueViolation($queryException, $this->purchasing->id, $key, hash('sha256', 'different-body'));
    }

    public function test_failed_validation_does_not_persist_idempotency_key_so_retry_succeeds(): void
    {
        $thread = $this->createSubmittedThread();
        $key = (string) Str::uuid();

        $this->actingAs($this->purchasing)
            ->withHeader('Idempotency-Key', $key)
            ->postJson('/_test/negotiations/'.$thread->getRouteKey().'/action', [
                'force_validation_error' => true,
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('note');

        $this->assertDatabaseMissing('negotiation_audit_events', [
            'idempotency_key' => $key,
        ]);

        $response = $this->actingAs($this->purchasing)
            ->withHeader('Idempotency-Key', $key)
            ->postJson('/_test/negotiations/'.$thread->getRouteKey().'/action', [
                'note' => 'Valid note after retry',
            ])
            ->assertOk();

        $event = app(NegotiationAuditRecorder::class)->record(
            thread: $thread,
            event: 'revision_requested',
            actor: $this->purchasing,
            context: AuditContext::system(),
            payload: ['note' => 'Valid note after retry'],
            offerVersion: 1,
            idempotencyKey: $key,
            requestFingerprint: $response->json('fingerprint'),
        );

        $this->assertSame($key, $event->idempotency_key);
    }

    public function test_message_idempotency_prevents_duplicate_messages_notifications_and_attachments(): void
    {
        $disk = Storage::fake('private');
        $pr = $this->createRequisition();
        $conversation = Conversation::create([
            'conversable_type' => PurchaseRequisition::class,
            'conversable_id' => $pr->id,
            'purchasing_user_id' => $this->purchasing->id,
            'supplier_user_id' => $this->supplier->id,
        ]);

        $idempotency = app(ConversationMessageIdempotency::class);
        $fileInspection = app(FileInspectionService::class);
        $notifications = app(NotificationService::class);
        $clientMessageId = (string) Str::uuid();

        $sendWithAttachment = function (User $sender, string $body, string $key, UploadedFile $file) use (
            $conversation,
            $idempotency,
            $fileInspection,
            $notifications,
        ): array {
            $request = Request::create('/conversations/'.$conversation->getRouteKey().'/messages', 'POST', [
                'body' => $body,
                'client_message_id' => $key,
            ], [], [
                'attachments' => [$file],
            ]);
            $request->setUserResolver(static fn () => $sender);

            return $idempotency->sendOrReplay(
                conversation: $conversation,
                sender: $sender,
                clientMessageId: $key,
                body: $body,
                writeMessage: function (Conversation $lockedConversation, Message $message, array &$writtenPaths) use ($fileInspection, $file, $sender): void {
                    $path = 'attachments/'.now()->format('Y/m').'/'.$file->hashName();
                    $stored = $fileInspection->storeUpload($file, 'chat', $path, 'attachments');
                    $writtenPaths[] = $stored['file_path'];

                    $message->attachments()->create([
                        'file_path' => $stored['file_path'],
                        'file_name' => $stored['file_name'],
                        'file_type' => $stored['file_type'],
                        'file_inspection_id' => $stored['file_inspection_id'],
                        'uploaded_by' => $sender->id,
                    ]);

                    $lockedConversation->markWaitingForPartner($sender);
                },
                afterCommitNew: function (Message $message, Conversation $lockedConversation) use ($notifications, $sender): void {
                    $partner = $lockedConversation->getPartner($sender->id);
                    if ($partner) {
                        $notifications->send(
                            $partner,
                            'conversation.message_created',
                            "conversation.message_created:{$message->id}",
                            'notifications.chat.message_title',
                            'notifications.chat.message_body',
                            '#',
                            'message-circle-more',
                            ['category' => NotificationCategory::CHAT, 'conversation_id' => $lockedConversation->id],
                            ['sender' => $sender->name, 'preview' => $message->body],
                        );
                    }
                },
            );
        };

        $first = $sendWithAttachment(
            $this->purchasing,
            'Tolong cek lampiran revisi.',
            $clientMessageId,
            UploadedFile::fake()->image('spec-1.png'),
        );

        $second = $sendWithAttachment(
            $this->purchasing,
            'Tolong cek lampiran revisi.',
            $clientMessageId,
            UploadedFile::fake()->image('spec-2.png'),
        );

        $this->assertFalse($first['replayed']);
        $this->assertTrue($second['replayed']);
        $this->assertSame($first['message']->id, $second['message']->id);
        $this->assertSame($clientMessageId, $first['message']->client_message_id);
        $this->assertSame(1, Message::query()->where('conversation_id', $conversation->id)->count());
        $this->assertSame(1, Attachment::query()->where('attachable_type', Message::class)->count());
        $this->assertCount(1, $disk->allFiles());
        $this->assertSame(1, DatabaseNotification::query()->where('notifiable_id', $this->supplier->id)->count());

        // Same client_message_id from another sender in the same conversation is allowed independently.
        $supplierSend = $sendWithAttachment(
            $this->supplier,
            'Balasan supplier dengan UUID sama.',
            $clientMessageId,
            UploadedFile::fake()->image('reply.png'),
        );
        $this->assertFalse($supplierSend['replayed']);
        $this->assertNotSame($first['message']->id, $supplierSend['message']->id);
        $this->assertSame(2, Message::query()->where('conversation_id', $conversation->id)->count());

        // Same sender + same client_message_id + different body must throw IdempotencyConflictException (422).
        $this->expectException(IdempotencyConflictException::class);
        $sendWithAttachment(
            $this->purchasing,
            'Isi pesan diubah dengan UUID lama.',
            $clientMessageId,
            UploadedFile::fake()->image('spec-3.png'),
        );
    }

    public function test_message_idempotency_rejects_invalid_client_message_id_format(): void
    {
        $this->expectException(ValidationException::class);

        ConversationMessageIdempotency::validateClientMessageId('invalid-uuid');
    }

    public function test_message_idempotency_extracts_uuid_from_input_or_idempotency_key_header(): void
    {
        $inputUuid = 'AAAAAAAA-AAAA-4AAA-8AAA-AAAAAAAAAAAA';
        $headerUuid = 'BBBBBBBB-BBBB-4BBB-8BBB-BBBBBBBBBBBB';

        $fromInput = Request::create('/conversations/1/messages', 'POST', [
            'client_message_id' => $inputUuid,
        ]);
        $this->assertSame(strtolower($inputUuid), ConversationMessageIdempotency::extractClientMessageId($fromInput));

        $fromHeader = Request::create('/conversations/1/messages', 'POST', []);
        $fromHeader->headers->set('Idempotency-Key', $headerUuid);
        $this->assertSame(strtolower($headerUuid), ConversationMessageIdempotency::extractClientMessageId($fromHeader));

        $empty = Request::create('/conversations/1/messages', 'POST', []);
        $this->assertNull(ConversationMessageIdempotency::extractClientMessageId($empty));
    }

    private function createSubmittedThread(): NegotiationThread
    {
        $pr = $this->createRequisition();
        $quotation = $this->createQuotation($pr);

        $thread = new NegotiationThread([
            'quotation_id' => $quotation->id,
            'pr_id' => $pr->id,
            'supplier_id' => $this->supplier->id,
            'current_offer_version' => 1,
            'audit_seq' => 0,
            'audit_head_hash' => null,
        ]);

        return (new NegotiationStateEngine)->transition($thread, NegotiationStatus::SUBMITTED, [
            'validity_until' => $quotation->validity_period?->toDateString(),
        ]);
    }
}
