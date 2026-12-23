<?php

namespace Tests\Feature\Negotiation;

use App\Support\BusinessTime;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Monolog\Formatter\JsonFormatter;
use Tests\Feature\Procurement\ProcurementFixtures;
use Tests\TestCase;

/**
 * NEG-31: every 409 and every relay run leave one JSON line without message content.
 */
class NegotiationOpsLogTest extends TestCase
{
    use OpensNegotiationThreads;
    use ProcurementFixtures;
    use RefreshDatabase;

    private string $logPath;

    protected function setUp(): void
    {
        parent::setUp();
        $this->logPath = storage_path('logs/neg31-ops-'.Str::random(8).'.log');
        config([
            'negotiation.workspace_enabled' => true,
            'negotiation.counter_offer_enabled' => true,
            'logging.channels.queue' => ['driver' => 'single', 'path' => $this->logPath, 'level' => 'debug', 'formatter' => JsonFormatter::class],
        ]);
        Log::forgetChannel('queue');
    }

    protected function tearDown(): void
    {
        Log::forgetChannel('queue');
        @unlink($this->logPath);
        parent::tearDown();
    }

    public function test_a_409_logs_route_thread_versions_and_actor_without_the_note(): void
    {
        ['thread' => $thread, 'quotation' => $quotation] = $this->openThread();

        $this->actingAs($this->purchasing)->withHeader('Idempotency-Key', (string) Str::uuid())
            ->postJson(route('negotiations.counter-offers.store', $thread), [
                'expected_offer_version' => 99,
                'response_due_date' => BusinessTime::today()->addDays(2)->toDateString(),
                'note' => 'SECRET-NOTE-409',
                'lines' => [['pr_item_id' => $quotation->items()->orderBy('pr_item_id')->value('pr_item_id'), 'price_per_kg' => '12.34']],
            ])
            ->assertStatus(409);

        $line = $this->line('negotiation.offer_version_conflict');
        $this->assertSame([
            'route' => 'negotiations.counter-offers.store',
            'thread_id' => $thread->id,
            'expected_offer_version' => 99,
            'current_offer_version' => 1,
            'actor_id' => $this->purchasing->id,
            'actor_role' => 'purchasing',
            'status' => 409,
        ], $line['context']);
        $this->assertStringNotContainsString('SECRET-NOTE-409', (string) file_get_contents($this->logPath));
        $this->assertStringNotContainsString('12.34', (string) file_get_contents($this->logPath));
    }

    public function test_a_relay_run_logs_its_duration_without_the_message_body(): void
    {
        ['conversation' => $conversation] = $this->openThread();

        $this->actingAs($this->purchasing)->postJson(route('conversations.messages.store', $conversation), [
            'body' => 'SECRET-BODY-RELAY',
            'client_message_id' => (string) Str::uuid(),
        ])->assertOk();

        $line = $this->line('negotiation.relay_finished');
        $this->assertSame('processed', $line['context']['outcome']);
        $this->assertIsInt($line['context']['duration_ms']);
        $this->assertGreaterThanOrEqual(0, $line['context']['duration_ms']);
        $this->assertIsInt($line['context']['wait_seconds']);
        $this->assertSame(1, $line['context']['attempt']);
        $this->assertNotEmpty($line['context']['uuid']);
        $this->assertStringNotContainsString('SECRET-BODY-RELAY', (string) file_get_contents($this->logPath));
    }

    /** @return array<string, mixed> */
    private function line(string $event): array
    {
        $this->assertFileExists($this->logPath, "no {$event} line was written");
        foreach (array_filter(explode("\n", (string) file_get_contents($this->logPath))) as $raw) {
            $decoded = json_decode($raw, true);
            if (is_array($decoded) && ($decoded['message'] ?? null) === $event) {
                return $decoded;
            }
        }
        $this->fail("no {$event} line in:\n".file_get_contents($this->logPath));
    }
}
