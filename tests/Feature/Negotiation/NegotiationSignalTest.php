<?php

namespace Tests\Feature\Negotiation;

use App\Enums\NegotiationStatus;
use App\Events\NegotiationSignal;
use App\Jobs\RelayNegotiationEvent;
use App\Models\Conversation;
use App\Models\ConversationParticipant;
use App\Models\NegotiationThread;
use App\Models\PurchaseRequisition;
use App\Services\Negotiation\AuditContext;
use App\Services\Negotiation\NegotiationAuditRecorder;
use App\Services\Negotiation\NegotiationStateEngine;
use Illuminate\Broadcasting\BroadcastException;
use Illuminate\Broadcasting\BroadcastManager;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\Broadcaster;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Tests\Feature\Procurement\ProcurementFixtures;
use Tests\TestCase;

class NegotiationSignalTest extends TestCase
{
    use ProcurementFixtures;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpProcurementActors();
        config([
            'queue.default' => 'sync',
            'negotiation.realtime_signal_enabled' => true,
            'negotiation.audit.key' => 'synthetic-signal-test-key-0123456789abcdef',
            'negotiation.audit.key_id' => 'test-signal-v1',
        ]);
    }

    public function test_negotiation_signal_emits_compact_5_4_payload_on_user_private_channel_without_pii_or_prices(): void
    {
        Event::fake([NegotiationSignal::class]);
        [$thread, $conversation] = $this->createThreadWithConversation();

        $msg = $conversation->messages()->create([
            'sender_id' => $this->purchasing->id,
            'body' => 'Confidential Offer Amount 9999.00 USD from '.$this->purchasing->name,
            'type' => 'text',
            'visibility' => 'external',
        ]);
        $audit = app(NegotiationAuditRecorder::class)->record(
            $thread,
            'counter_sent',
            $this->purchasing,
            AuditContext::system(),
            ['total_amount' => '9999.0000'],
            2,
        );

        RelayNegotiationEvent::enqueueForAudit($audit, message: $msg, conversation: $conversation, actor: $this->purchasing);

        Event::assertDispatched(NegotiationSignal::class, function (NegotiationSignal $event) use ($thread, $conversation, $msg): bool {
            $channels = $event->broadcastOn();
            $this->assertCount(1, $channels);
            $this->assertInstanceOf(PrivateChannel::class, $channels[0]);
            $this->assertSame('private-App.Models.User.'.$this->supplier->id, $channels[0]->name);
            $this->assertSame('negotiation.signal', $event->broadcastAs());

            $payload = $event->broadcastWith();
            $this->assertSame(
                ['v', 'conversation', 'negotiation', 'last_message_id', 'offer_version', 'status', 'occurred_at'],
                array_keys($payload),
            );
            $this->assertSame(1, $payload['v']);
            $this->assertSame($conversation->getRouteKey(), $payload['conversation']);
            $this->assertSame($thread->getRouteKey(), $payload['negotiation']);
            $this->assertSame($msg->id, $payload['last_message_id']);
            $this->assertSame(2, $payload['offer_version']);
            $this->assertSame('SUBMITTED', $payload['status']);

            $json = json_encode($payload, JSON_THROW_ON_ERROR);
            $this->assertLessThan(1024, strlen($json));
            $this->assertStringNotContainsString('Confidential Offer Amount', $json);
            $this->assertStringNotContainsString('9999', $json);
            $this->assertStringNotContainsString($this->purchasing->name, $json);
            $this->assertStringNotContainsString($this->supplier->name, $json);

            return true;
        });
    }

    public function test_broadcaster_exception_or_misconfiguration_does_not_fail_relay_or_notifications(): void
    {
        config([
            'broadcasting.default' => 'failing_signal_pusher',
            'broadcasting.connections.failing_signal_pusher' => ['driver' => 'failing_signal_pusher'],
        ]);
        app(BroadcastManager::class)->extend('failing_signal_pusher', fn () => new class implements Broadcaster
        {
            public function auth($request)
            {
                return null;
            }

            public function validAuthenticationResponse($request, $result)
            {
                return $result;
            }

            public function broadcast(array $channels, $event, array $payload = []): void
            {
                throw new BroadcastException('Pusher invalid cluster/key');
            }
        });

        [$thread, $conversation] = $this->createThreadWithConversation();
        $audit = app(NegotiationAuditRecorder::class)->record($thread, 'counter_sent', $this->purchasing, AuditContext::system(), [], 2);

        RelayNegotiationEvent::enqueueForAudit($audit, conversation: $conversation, actor: $this->purchasing);

        $this->assertSame(1, $this->supplier->notifications()->count());
        $this->assertSame(0, DB::table('failed_jobs')->count());
    }

    public function test_signal_is_suppressed_when_realtime_signal_flag_is_off(): void
    {
        config(['negotiation.realtime_signal_enabled' => false]);
        Event::fake([NegotiationSignal::class]);
        [$thread, $conversation] = $this->createThreadWithConversation();

        $audit = app(NegotiationAuditRecorder::class)->record($thread, 'counter_sent', $this->purchasing, AuditContext::system(), [], 2);
        RelayNegotiationEvent::enqueueForAudit($audit, conversation: $conversation, actor: $this->purchasing);

        Event::assertNotDispatched(NegotiationSignal::class);
        $this->assertSame(1, $this->supplier->notifications()->count());
    }

    public function test_app_layout_renders_signal_listener_only_when_pusher_is_validly_configured(): void
    {
        // 1. Disabled broadcasting (polling fallback active)
        config(['broadcasting.default' => 'null']);
        $disabledHtml = $this->actingAs($this->supplier)->get(route('supplier.dashboard'))->assertOk()->getContent();
        $this->assertStringNotContainsString('.negotiation.signal', $disabledHtml);

        // 2. Misconfigured Pusher (driver=pusher with empty credentials) stays off without rendering broken Echo init
        config([
            'broadcasting.default' => 'pusher',
            'broadcasting.connections.pusher' => [
                'driver' => 'pusher',
                'key' => '',
                'secret' => '',
                'app_id' => '',
                'options' => ['cluster' => '', 'host' => '', 'port' => 443, 'scheme' => 'https'],
            ],
        ]);
        $misconfigHtml = $this->actingAs($this->supplier)->get(route('supplier.dashboard'))->assertOk()->getContent();
        $this->assertStringNotContainsString('new Echo(', $misconfigHtml);

        // 3. Enabled valid Pusher config renders listener + shell bridge call (synthetic test values only)
        config([
            'broadcasting.default' => 'pusher',
            'broadcasting.connections.pusher' => [
                'driver' => 'pusher',
                'key' => 'synthetic-test-app-key',
                'secret' => 'synthetic-test-app-secret',
                'app_id' => '999999',
                'options' => ['cluster' => 'ap1', 'host' => 'api-ap1.pusher.com', 'port' => 443, 'scheme' => 'https', 'useTLS' => true],
            ],
        ]);
        $enabledHtml = $this->actingAs($this->supplier)->get(route('supplier.dashboard'))->assertOk()->getContent();
        $this->assertStringContainsString("'.negotiation.signal'", $enabledHtml);
        $this->assertStringContainsString('adasi:negotiation-signal', $enabledHtml);
        $this->assertStringContainsString('broadcastNegotiationSignal', $enabledHtml);
        $this->assertStringContainsString('broadcastNegotiationSignalState', $enabledHtml);

        // 4. Placeholder CHANGE_ME_* credentials stay disabled
        config([
            'broadcasting.default' => 'pusher',
            'broadcasting.connections.pusher' => [
                'driver' => 'pusher',
                'key' => 'CHANGE_ME_PUSHER_APP_KEY',
                'secret' => 'CHANGE_ME_PUSHER_APP_SECRET',
                'app_id' => 'CHANGE_ME_PUSHER_APP_ID',
                'options' => ['cluster' => 'CHANGE_ME_PUSHER_CLUSTER', 'host' => '', 'port' => 443, 'scheme' => 'https'],
            ],
        ]);
        $placeholderHtml = $this->actingAs($this->supplier)->get(route('supplier.dashboard'))->assertOk()->getContent();
        $this->assertStringNotContainsString('new Echo(', $placeholderHtml);

        // 5. Reverb driver with valid key+host renders Echo config without leaking secret or app_id
        config([
            'broadcasting.default' => 'reverb',
            'broadcasting.connections.reverb' => [
                'driver' => 'reverb',
                'key' => 'synthetic-reverb-key',
                'secret' => 'synthetic-reverb-secret-do-not-leak',
                'app_id' => 'synthetic-reverb-app-id',
                'options' => ['host' => 'ws.portal.test', 'port' => 443, 'scheme' => 'https', 'useTLS' => true],
            ],
        ]);
        $reverbHtml = $this->actingAs($this->supplier)->get(route('supplier.dashboard'))->assertOk()->getContent();
        $this->assertStringContainsString('new Echo(', $reverbHtml);
        $this->assertStringContainsString('ws.portal.test', $reverbHtml);
        $this->assertStringContainsString('broadcastNegotiationSignalState', $reverbHtml);
        $this->assertStringNotContainsString('synthetic-reverb-secret-do-not-leak', $reverbHtml);
        $this->assertStringNotContainsString('synthetic-reverb-app-id', $reverbHtml);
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
        ConversationParticipant::firstOrCreate(
            ['conversation_id' => $conversation->id, 'user_id' => $this->purchasing->id],
            ['side' => 'BUYER', 'role' => 'OWNER', 'can_decide' => true, 'joined_at' => now()],
        );
        ConversationParticipant::firstOrCreate(
            ['conversation_id' => $conversation->id, 'user_id' => $this->supplier->id],
            ['side' => 'SUPPLIER', 'role' => 'OWNER', 'can_decide' => false, 'joined_at' => now()],
        );

        return [$thread->fresh(), $conversation->fresh()];
    }
}
