<?php

namespace Tests\Feature\Negotiation;

use App\Enums\NegotiationStatus;
use App\Models\NegotiationAuditEvent;
use App\Models\NegotiationOfferVersion;
use App\Models\NegotiationOfferVersionLine;
use App\Models\NegotiationThread;
use App\Providers\AppServiceProvider;
use App\Services\Negotiation\AuditContext;
use App\Services\Negotiation\NegotiationAuditRecorder;
use App\Services\Negotiation\NegotiationStateEngine;
use App\Support\Negotiation\CanonicalJson;
use App\Support\Negotiation\CanonicalOfferPayload;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use RuntimeException;
use Tests\Feature\Procurement\ProcurementFixtures;
use Tests\TestCase;

class NegotiationAuditChainTest extends TestCase
{
    use ProcurementFixtures;
    use RefreshDatabase;

    private const TEST_KEY_ID_V1 = 'test-key-v1';

    private const TEST_KEY_V1 = 'synthetic-neg-audit-key-v1-test-only-0123456789abcdef';

    private const TEST_KEY_ID_V2 = 'test-key-v2';

    private const TEST_KEY_V2 = 'synthetic-neg-audit-key-v2-test-only-fedcba9876543210';

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpProcurementActors();
        $this->configureSyntheticAuditKeys(self::TEST_KEY_ID_V1, self::TEST_KEY_V1);
    }

    public function test_records_chained_hmac_audit_events_and_verifies_content_and_chain_hashes(): void
    {
        $this->travelTo(Carbon::parse('2026-12-17 08:15:30', 'UTC'));
        [$thread, $version] = $this->createThreadWithVersion();
        $recorder = app(NegotiationAuditRecorder::class);

        $first = $recorder->record(
            thread: $thread,
            event: 'offer_submitted',
            actor: $this->supplier,
            context: AuditContext::system(),
            payload: [
                'party' => 'SUPPLIER',
                'kind' => 'offer',
                'content_hash' => $version->content_hash,
                'meta' => ['z' => 2, 'a' => 1],
            ],
            offerVersion: 1,
            idempotencyKey: '11111111-1111-4111-8111-111111111111',
            requestFingerprint: str_repeat('1', 64),
        );

        $this->travelTo(Carbon::parse('2026-12-17 08:16:00', 'UTC'));
        $second = $recorder->record(
            thread: $thread,
            event: 'counter_sent',
            actor: $this->purchasing,
            context: AuditContext::system(),
            payload: ['offer_version' => 2, 'response_due_date' => '2026-12-20'],
            offerVersion: 2,
            idempotencyKey: '22222222-2222-4222-8222-222222222222',
            requestFingerprint: str_repeat('2', 64),
        );

        $this->travelTo(Carbon::parse('2026-12-17 08:17:00', 'UTC'));
        $third = $recorder->record(
            thread: $thread,
            event: 'deal_agreed',
            actor: $this->purchasing,
            context: AuditContext::system(),
            payload: ['agreed_offer_version' => 2],
            offerVersion: 2,
        );

        $thread->refresh();

        $this->assertSame(1, $first->seq);
        $this->assertNull($first->prev_hash);
        $this->assertSame(2, $second->seq);
        $this->assertSame($first->event_hash, $second->prev_hash);
        $this->assertSame(3, $third->seq);
        $this->assertSame($second->event_hash, $third->prev_hash);
        $this->assertSame(3, $thread->audit_seq);
        $this->assertSame($third->event_hash, $thread->audit_head_hash);
        $this->assertSame(self::TEST_KEY_ID_V1, $first->hash_key_id);

        // Verify exact canonical HMAC formula on the persisted event.
        $expectedCanonical = CanonicalJson::encode([
            'thread_id' => $thread->id,
            'seq' => 1,
            'event' => 'offer_submitted',
            'offer_version' => 1,
            'actor_id' => $this->supplier->id,
            'actor_name' => $this->supplier->name,
            'actor_side' => 'SUPPLIER',
            'actor_role' => 'supplier',
            'session_ref' => null,
            'device_hash' => null,
            'ip_address' => null,
            'user_agent' => null,
            'idempotency_key' => '11111111-1111-4111-8111-111111111111',
            'request_fingerprint' => str_repeat('1', 64),
            'payload' => [
                'party' => 'SUPPLIER',
                'kind' => 'offer',
                'content_hash' => $version->content_hash,
                'meta' => ['z' => 2, 'a' => 1],
            ],
            'occurred_at' => '2026-12-17T08:15:30Z',
            'prev_hash' => null,
        ]);
        $this->assertSame(hash_hmac('sha256', $expectedCanonical, self::TEST_KEY_V1), $first->event_hash);

        $exitCode = Artisan::call('negotiations:verify-audit', [
            '--thread' => $thread->getRouteKey(),
            '--json' => true,
        ]);
        $this->assertSame(0, $exitCode);

        $report = json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame(0, $report['failed_count']);
        $this->assertSame('valid', $report['threads'][0]['status']);
        $this->assertSame(3, $report['threads'][0]['audit_seq']);
        $this->assertSame(1, $report['threads'][0]['versions_checked']);
    }

    public function test_detects_tampered_payload_via_direct_database_update(): void
    {
        [$thread] = $this->createSeededAuditChain(3);

        DB::table('negotiation_audit_events')
            ->where('negotiation_thread_id', $thread->id)
            ->where('seq', 2)
            ->update(['payload' => json_encode(['tampered' => true])]);

        $exitCode = Artisan::call('negotiations:verify-audit', ['--json' => true]);
        $this->assertSame(1, $exitCode);

        $report = json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame(1, $report['failed_count']);
        $this->assertSame(2, $report['threads'][0]['first_broken_seq']);

        $this->assertSame(1, Artisan::call('negotiations:verify-audit'));
        $this->assertStringContainsString('seq 2', Artisan::output());
    }

    public function test_detects_tampered_actor_id_via_direct_database_update(): void
    {
        [$thread] = $this->createSeededAuditChain(3);

        DB::table('negotiation_audit_events')
            ->where('negotiation_thread_id', $thread->id)
            ->where('seq', 2)
            ->update(['actor_id' => $this->supplier->id + 999]);

        $exitCode = Artisan::call('negotiations:verify-audit');
        $this->assertSame(1, $exitCode);
        $this->assertStringContainsString('seq 2', Artisan::output());
    }

    public function test_detects_swapped_sequence_order_via_direct_database_update(): void
    {
        [$thread, $events] = $this->createSeededAuditChain(3);

        // Temporarily move seq 2 aside so unique (negotiation_thread_id, seq) allows swap.
        DB::table('negotiation_audit_events')->where('id', $events[1]->id)->update(['seq' => 99]);
        DB::table('negotiation_audit_events')->where('id', $events[2]->id)->update(['seq' => 2]);
        DB::table('negotiation_audit_events')->where('id', $events[1]->id)->update(['seq' => 3]);

        $exitCode = Artisan::call('negotiations:verify-audit', ['--json' => true]);
        $this->assertSame(1, $exitCode);

        $report = json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame(2, $report['threads'][0]['first_broken_seq']);
    }

    public function test_detects_deleted_middle_audit_row(): void
    {
        [$thread, $events] = $this->createSeededAuditChain(3);

        DB::table('negotiation_audit_events')->where('id', $events[1]->id)->delete();

        $exitCode = Artisan::call('negotiations:verify-audit', ['--json' => true]);
        $this->assertSame(1, $exitCode);

        $report = json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame(2, $report['threads'][0]['first_broken_seq']);
    }

    public function test_detects_deleted_tail_audit_row_using_thread_audit_seq(): void
    {
        [$thread, $events] = $this->createSeededAuditChain(3);

        DB::table('negotiation_audit_events')->where('id', $events[2]->id)->delete();

        $exitCode = Artisan::call('negotiations:verify-audit', ['--json' => true]);
        $this->assertSame(1, $exitCode);

        $report = json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame(3, $report['threads'][0]['first_broken_seq']);
    }

    public function test_detects_tampered_offer_version_line_against_content_hash(): void
    {
        [$thread, , $version] = $this->createSeededAuditChain(1);

        DB::table('negotiation_offer_version_lines')
            ->where('negotiation_offer_version_id', $version->id)
            ->update(['price_per_kg' => '999.0000']);

        $exitCode = Artisan::call('negotiations:verify-audit', ['--json' => true]);
        $this->assertSame(1, $exitCode);

        $report = json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame(1, $report['failed_count']);
        $this->assertSame('content_hash_mismatch', $report['threads'][0]['reason']);
    }

    public function test_signed_offer_metadata_must_match_the_persisted_version(): void
    {
        [$thread, $version] = $this->createThreadWithVersion();
        app(NegotiationAuditRecorder::class)->record(
            thread: $thread,
            event: 'offer_submitted',
            actor: $this->supplier,
            context: AuditContext::system(),
            payload: ['content_hash' => $version->content_hash, 'note' => 'A different commercial note'],
            offerVersion: 1,
        );

        $this->assertSame(1, Artisan::call('negotiations:verify-audit', ['--json' => true]));
        $report = json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame(1, $report['threads'][0]['first_broken_seq']);
        $this->assertSame('audit_offer_mismatch', $report['threads'][0]['reason']);
    }

    public function test_verifies_chain_across_two_rotated_hash_key_ids(): void
    {
        [$thread] = $this->createThreadWithVersion();
        $recorder = app(NegotiationAuditRecorder::class);

        $recorder->record(
            thread: $thread,
            event: 'offer_submitted',
            actor: $this->supplier,
            context: AuditContext::system(),
            payload: ['offer_version' => 1],
            offerVersion: 1,
        );

        $this->configureSyntheticAuditKeys(
            keyId: self::TEST_KEY_ID_V2,
            key: self::TEST_KEY_V2,
            previousKeys: [self::TEST_KEY_ID_V1 => self::TEST_KEY_V1],
        );

        $second = $recorder->record(
            thread: $thread,
            event: 'counter_sent',
            actor: $this->purchasing,
            context: AuditContext::system(),
            payload: ['offer_version' => 2],
            offerVersion: 2,
        );

        $this->assertSame(self::TEST_KEY_ID_V2, $second->hash_key_id);
        $this->assertSame(0, Artisan::call('negotiations:verify-audit'));

        // Dropping the rotated v1 key must fail at seq 1.
        $this->configureSyntheticAuditKeys(self::TEST_KEY_ID_V2, self::TEST_KEY_V2, []);
        $this->assertSame(1, Artisan::call('negotiations:verify-audit', ['--json' => true]));
        $report = json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame(1, $report['threads'][0]['first_broken_seq']);
    }

    public function test_reports_zero_audit_seq_thread_as_unaudited_instead_of_broken(): void
    {
        [$thread] = $this->createThreadWithVersion();

        $exitCode = Artisan::call('negotiations:verify-audit', ['--json' => true]);
        $this->assertSame(0, $exitCode);

        $report = json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame(0, $report['failed_count']);
        $this->assertSame('unaudited', $report['threads'][0]['status']);
        $this->assertSame(1, $report['unaudited_count']);
    }

    public function test_audit_context_hashes_session_id_and_scrubs_long_user_agent(): void
    {
        [$thread] = $this->createThreadWithVersion();
        $sessionId = 'raw-secret-session-token-123456';
        $deviceToken = bin2hex(random_bytes(32));
        $deviceHash = hash('sha256', $deviceToken);
        $longUserAgent = str_repeat('Mozilla/5.0-', 30)."bad\xB1utf8";

        $request = Request::create('/negotiations/test', 'POST', [], [
            config('auth_security.known_device.cookie', 'adasi_known_device') => $deviceToken,
        ], [], [
            'REMOTE_ADDR' => '192.0.2.55',
            'HTTP_USER_AGENT' => $longUserAgent,
        ]);
        $session = app('session.store');
        $session->setId($sessionId);
        $request->setLaravelSession($session);

        $event = app(NegotiationAuditRecorder::class)->record(
            thread: $thread,
            event: 'offer_submitted',
            actor: $this->supplier,
            context: AuditContext::fromRequest($request),
            payload: ['offer_version' => 1],
            offerVersion: 1,
        );

        $this->assertNotNull($event->session_ref);
        $this->assertNotSame($sessionId, $event->session_ref);
        $this->assertSame(64, strlen($event->session_ref));
        $this->assertSame($deviceHash, $event->device_hash);
        $this->assertSame('192.0.2.55', $event->ip_address);
        $this->assertSame(255, mb_strlen((string) $event->user_agent, 'UTF-8'));
        $this->assertSame(0, Artisan::call('negotiations:verify-audit'));

        // System context clears HTTP request metadata and records SYSTEM side.
        $systemEvent = app(NegotiationAuditRecorder::class)->record(
            thread: $thread,
            event: 'baseline_created',
            actor: null,
            context: AuditContext::system(),
            payload: ['offer_version' => 1],
            offerVersion: 1,
        );
        $this->assertNull($systemEvent->actor_id);
        $this->assertSame('SYSTEM', $systemEvent->actor_side);
        $this->assertNull($systemEvent->session_ref);
        $this->assertNull($systemEvent->device_hash);
        $this->assertNull($systemEvent->ip_address);
        $this->assertNull($systemEvent->user_agent);
        $this->assertSame(0, Artisan::call('negotiations:verify-audit'));
    }

    public function test_empty_audit_key_in_production_warns_at_boot_and_fails_closed(): void
    {
        [$thread] = $this->createThreadWithVersion();
        $originalEnv = $this->app['env'];
        $originalHashidsSalt = config('hashids.connections.main.salt');

        $this->configureSyntheticAuditKeys('', '');
        config(['hashids.connections.main.salt' => 'synthetic-valid-hashids-salt-at-least-32-chars']);
        $this->app['env'] = 'production';

        try {
            Log::shouldReceive('warning')
                ->once()
                ->withArgs(fn (string $message): bool => Str::contains($message, 'NEGOTIATION_AUDIT_KEY'));

            app()->getProvider(AppServiceProvider::class)?->boot();

            $this->expectException(RuntimeException::class);
            app(NegotiationAuditRecorder::class)->record(
                thread: $thread,
                event: 'deal_agreed',
                actor: $this->purchasing,
                context: AuditContext::system(),
                payload: ['offer_version' => 1],
                offerVersion: 1,
            );
        } finally {
            $this->app['env'] = $originalEnv;
            config(['hashids.connections.main.salt' => $originalHashidsSalt]);
            $this->configureSyntheticAuditKeys(self::TEST_KEY_ID_V1, self::TEST_KEY_V1);
        }

        $this->assertSame(0, NegotiationAuditEvent::query()->where('negotiation_thread_id', $thread->id)->count());
    }

    /**
     * @param  array<string, string>  $previousKeys
     */
    private function configureSyntheticAuditKeys(string $keyId, string $key, array $previousKeys = []): void
    {
        config([
            'negotiation.audit.key_id' => $keyId,
            'negotiation.audit.key' => $key,
            'negotiation.audit.previous_keys' => $previousKeys,
        ]);
    }

    /**
     * @return array{0: NegotiationThread, 1: NegotiationOfferVersion}
     */
    private function createThreadWithVersion(): array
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
        $thread = (new NegotiationStateEngine)->transition($thread, NegotiationStatus::SUBMITTED, [
            'validity_until' => $quotation->validity_period?->toDateString(),
        ]);

        $prItem = $pr->items->first();
        $version = NegotiationOfferVersion::create([
            'negotiation_thread_id' => $thread->id,
            'offer_version' => 1,
            'party' => 'SUPPLIER',
            'kind' => 'offer',
            'currency' => 'USD',
            'exchange_rate_id' => $this->usdRate->id,
            'rate_to_idr' => '16000.0000',
            'payment_terms' => 'TT 30 Days',
            'estimated_delivery' => $quotation->estimated_delivery?->toDateString(),
            'validity_period' => $quotation->validity_period?->toDateString(),
            'total_amount' => '75.0000',
            'total_amount_idr' => '1200000.0000',
            'content_hash' => str_repeat('0', 64),
            'created_by' => $this->supplier->id,
            'created_by_name' => $this->supplier->name,
        ]);

        NegotiationOfferVersionLine::create([
            'negotiation_offer_version_id' => $version->id,
            'pr_item_id' => $prItem->id,
            'material_name' => $prItem->material_name,
            'shape' => $prItem->shape,
            'requested_qty' => 10,
            'is_available' => true,
            'qty' => 10,
            'price_per_kg' => '2.5000',
            'weight_per_unit' => '3.0000',
            'total_weight_kg' => '30.0000',
            'amount' => '75.0000',
            'dimensions' => ['thickness' => '2.0000', 'width' => '100.0000'],
        ]);

        $version->load('lines');
        $contentHash = CanonicalOfferPayload::forVersion($version);
        DB::table('negotiation_offer_versions')
            ->where('id', $version->id)
            ->update(['content_hash' => $contentHash]);
        $version->refresh();

        return [$thread->refresh(), $version];
    }

    /**
     * @return array{0: NegotiationThread, 1: list<NegotiationAuditEvent>, 2: NegotiationOfferVersion}
     */
    private function createSeededAuditChain(int $count): array
    {
        [$thread, $version] = $this->createThreadWithVersion();
        $recorder = app(NegotiationAuditRecorder::class);
        $events = [];

        for ($i = 1; $i <= $count; $i++) {
            $actor = $i === 1 ? $this->supplier : $this->purchasing;
            $events[] = $recorder->record(
                thread: $thread,
                event: $i === 1 ? 'offer_submitted' : "step_{$i}",
                actor: $actor,
                context: AuditContext::system(),
                payload: ['step' => $i, 'content_hash' => $version->content_hash],
                offerVersion: 1,
            );
        }

        return [$thread->refresh(), $events, $version];
    }
}
