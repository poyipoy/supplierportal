<?php

namespace Tests\Feature\Negotiation;

use App\Enums\NegotiationStatus;
use App\Models\ConversationParticipant;
use App\Models\Message;
use App\Models\NegotiationThread;
use App\Models\PrItemAward;
use App\Models\Quotation;
use App\Models\User;
use App\Services\Negotiation\NegotiationApprovalPolicyService;
use App\Support\BusinessTime;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Symfony\Component\Process\Process;
use Tests\Feature\Procurement\ProcurementFixtures;
use Tests\TestCase;

/**
 * NEG-28: concurrent negotiation actions over two (or more) real database connections.
 *
 * Each round is a deterministic interleaving, not a timing race: the holder worker runs its
 * action up to the COMMIT of its locking transaction and parks there (all row locks held);
 * the contender is then started and the test waits until InnoDB reports it in LOCK WAIT on
 * those rows before the holder is released. The holder role alternates between the two sides
 * (5 + 5 of the default 10 rounds), so both orders of every pair are exercised. Rounds:
 * NEGOTIATION_CONCURRENCY_ROUNDS (default 10). Serial suite only: pinned to adasi_portal_test.
 */
class NegotiationConcurrencyTest extends TestCase
{
    use DatabaseTruncation;
    use OpensNegotiationThreads;
    use ProcurementFixtures;

    /** Canonical lock order (plan §5.7). */
    private const LOCK_RANK = [
        'purchase_requisitions' => 1,
        'pr_items' => 2,
        'quotations' => 3,
        'negotiation_threads' => 4,
        'conversations' => 5,
    ];

    protected $exceptTables = ['local_po_document_capacity'];

    private User $buyerB;

    protected function beforeTruncatingDatabase(): void
    {
        $this->assertSame('adasi_portal_test', DB::connection()->getDatabaseName());
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame('adasi_portal_test', DB::connection()->getDatabaseName());
        config([
            'negotiation.workspace_enabled' => true,
            'negotiation.counter_offer_enabled' => true,
            'negotiation.realtime_signal_enabled' => false,
            'queue.default' => 'database',
            'queue.connections.database.after_commit' => false,
        ]);
    }

    protected function tearDown(): void
    {
        $this->truncateTablesForAllConnections();
        parent::tearDown();
    }

    /** (a) Buyer A accepts v3 while buyer B sends a counter on v3. */
    public function test_a_accept_and_a_parallel_counter_from_another_buyer_never_both_succeed(): void
    {
        foreach ($this->rounds() as $round) {
            ['thread' => $thread, 'quotation' => $quotation] = $this->openThreadWithSecondBuyer();
            $this->counter($thread, $quotation, '2.2500', 1)->assertOk();
            $this->respond($thread, 'accept_counter', 2)->assertOk()->assertJsonPath('negotiation.offer_version', 3);

            $accept = $this->httpAction($this->purchasing, 'negotiations.decisions.store', $thread, ['decision' => 'accept', 'expected_offer_version' => 3]);
            $counter = $this->httpAction($this->buyerB, 'negotiations.counter-offers.store', $thread, $this->counterBody($quotation, '2.1000', 3));
            $acceptHolds = $round % 2 === 0;

            $run = $this->interleave($acceptHolds ? $accept : $counter, [$acceptHolds ? $counter : $accept], "a{$round}");

            $this->assertSame(200, $run['holder']['status'], $this->dump($run));
            $this->assertSame($acceptHolds ? [422, 'invalid_transition'] : [409, 'offer_version_conflict'], [$run['contenders'][0]['status'], $run['contenders'][0]['code']], $this->dump($run));
            $thread->refresh();
            if ($acceptHolds) {
                $this->assertSame([NegotiationStatus::AGREED, 3], [$thread->status, $thread->current_offer_version]);
                $this->assertSame(Quotation::STATUS_ACCEPTED, $quotation->fresh()->status);
                $this->assertAuditTail($thread, ['counter_accepted', 'deal_agreed']);
            } else {
                $this->assertSame([NegotiationStatus::COUNTERED, 4], [$thread->status, $thread->current_offer_version]);
                $this->assertSame('BUYER', $thread->versions()->where('offer_version', 4)->value('party'));
                $this->assertAuditTail($thread, ['counter_accepted', 'counter_sent']);
            }
            $this->assertRoundInvariants($thread, $run, relays: 1, messages: 1);
        }
    }

    /** (b) Supplier accepts counter v4 while the buyer replaces it with v5. */
    public function test_a_supplier_accepting_a_counter_races_the_buyer_replacing_it(): void
    {
        foreach ($this->rounds() as $round) {
            ['thread' => $thread, 'quotation' => $quotation] = $this->openThread();
            $this->counter($thread, $quotation, '2.2500', 1)->assertOk();
            $this->respond($thread, 'hold_offer', 2)->assertOk()->assertJsonPath('negotiation.offer_version', 3);
            $this->counter($thread, $quotation, '2.2000', 3)->assertOk()->assertJsonPath('negotiation.offer_version', 4);

            $accept = $this->httpAction($this->supplier, 'negotiations.counter-responses.store', $thread, ['response' => 'accept_counter', 'expected_offer_version' => 4]);
            $replace = $this->httpAction($this->purchasing, 'negotiations.counter-offers.store', $thread, $this->counterBody($quotation, '2.1000', 4));
            $supplierHolds = $round % 2 === 0;

            $run = $this->interleave($supplierHolds ? $accept : $replace, [$supplierHolds ? $replace : $accept], "b{$round}");

            $this->assertSame(200, $run['holder']['status'], $this->dump($run));
            $this->assertSame([409, 'offer_version_conflict'], [$run['contenders'][0]['status'], $run['contenders'][0]['code']], $this->dump($run));
            $thread->refresh();
            $this->assertSame(5, $thread->current_offer_version);
            $latest = $thread->versions()->where('offer_version', 5)->sole();
            if ($supplierHolds) {
                $this->assertSame([NegotiationStatus::SUBMITTED, 'SUPPLIER', 'counter_accepted'], [$thread->status, $latest->party, $latest->kind]);
                $this->assertSame(Quotation::STATUS_SUBMITTED, $quotation->fresh()->status);
                $this->assertSame('2.2000', $quotation->items()->orderBy('pr_item_id')->value('price_per_kg'));
                $this->assertAuditTail($thread, ['offer_held', 'counter_sent', 'counter_accepted']);
            } else {
                $this->assertSame([NegotiationStatus::COUNTERED, 'BUYER', 'counter'], [$thread->status, $latest->party, $latest->kind]);
                $this->assertSame(Quotation::STATUS_REVISION_REQUESTED, $quotation->fresh()->status);
                $this->assertAuditTail($thread, ['offer_held', 'counter_sent', 'counter_replaced']);
            }
            $this->assertRoundInvariants($thread, $run, relays: 1, messages: 1);
        }
    }

    /** (c) Two accept clicks with the same Idempotency-Key: one decision, one audit, one relay. */
    public function test_two_accept_clicks_with_the_same_key_record_one_decision(): void
    {
        foreach ($this->rounds() as $round) {
            ['thread' => $thread] = $this->openThread();
            $key = (string) Str::uuid();
            $click = $this->httpAction($this->purchasing, 'negotiations.decisions.store', $thread, ['decision' => 'accept', 'expected_offer_version' => 1], $key);

            $run = $this->interleave($click, [$click], "c{$round}");

            $this->assertSame([200, false], [$run['holder']['status'], $run['holder']['replayed']], $this->dump($run));
            $this->assertSame([200, true], [$run['contenders'][0]['status'], $run['contenders'][0]['replayed']], $this->dump($run));
            $this->assertSame($run['holder']['message_id'], $run['contenders'][0]['message_id']);
            $thread->refresh();
            $this->assertSame([NegotiationStatus::AGREED, 1], [$thread->status, $thread->current_offer_version]);
            $this->assertSame(1, $thread->auditEvents()->where('idempotency_key', $key)->count());
            $this->assertAuditTail($thread, ['baseline_created', 'deal_agreed']);
            $this->assertRoundInvariants($thread, $run, relays: 1, messages: 1);
        }
    }

    /** (c, T07) Two approve clicks with the same key: approval_granted + deal_agreed once, one relay. */
    public function test_two_approve_clicks_with_the_same_key_grant_once_with_one_relay(): void
    {
        $approver = User::factory()->create(['role' => 'purchasing', 'is_active' => true]);
        DB::table('negotiation_settings')->insert([
            'setting_key' => NegotiationApprovalPolicyService::SETTING_KEY,
            'is_enabled' => true,
            'payload' => json_encode(['threshold_idr' => '1', 'approver_user_ids' => [$approver->id]]),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        foreach ($this->rounds() as $round) {
            ['thread' => $thread] = $this->openThread();
            $this->actingAs($this->purchasing)->withHeader('Idempotency-Key', (string) Str::uuid())
                ->postJson(route('negotiations.decisions.store', $thread), ['decision' => 'accept', 'expected_offer_version' => 1])
                ->assertOk()->assertJsonPath('negotiation.status', 'PENDING_APPROVAL');
            $key = (string) Str::uuid();
            $approve = $this->httpAction($approver, 'negotiations.approvals.store', $thread, ['decision' => 'approve', 'expected_offer_version' => 1], $key);

            $run = $this->interleave($approve, [$approve], "t07-{$round}");

            $this->assertSame([200, false], [$run['holder']['status'], $run['holder']['replayed']], $this->dump($run));
            $this->assertSame([200, true], [$run['contenders'][0]['status'], $run['contenders'][0]['replayed']], $this->dump($run));
            $thread->refresh();
            $this->assertSame(NegotiationStatus::AGREED, $thread->status);
            $this->assertAuditTail($thread, ['approval_requested', 'approval_granted', 'deal_agreed']);
            // T07: two audits and two messages (internal approval note + external decision), one relay.
            $this->assertRoundInvariants($thread, $run, relays: 1, messages: 2);
        }
    }

    /** (d) A revision request races an award of the same quotation. */
    public function test_a_revision_request_and_an_award_never_both_succeed(): void
    {
        foreach ($this->rounds() as $round) {
            ['thread' => $thread, 'quotation' => $quotation] = $this->openThread();
            $selections = $quotation->items()->pluck('id', 'pr_item_id')->map(fn ($id): int => (int) $id)->all();
            $revision = $this->httpAction($this->purchasing, 'negotiations.revision-requests.store', $thread, ['note' => 'Please revise.', 'expected_offer_version' => 1]);
            $award = ['type' => 'award', 'user_id' => $this->purchasing->id, 'pr_id' => $quotation->pr_id, 'selections' => $selections];
            $revisionHolds = $round % 2 === 0;

            $run = $this->interleave($revisionHolds ? $revision : $award, [$revisionHolds ? $award : $revision], "d{$round}");

            $this->assertSame(200, $run['holder']['status'], $this->dump($run));
            $this->assertSame(422, $run['contenders'][0]['status'], $this->dump($run));
            $thread->refresh();
            $awards = PrItemAward::query()->whereIn('pr_item_id', array_keys($selections))->count();
            if ($revisionHolds) {
                $this->assertSame([NegotiationStatus::COUNTERED, 0], [$thread->status, $awards]);
                $this->assertSame(Quotation::STATUS_REVISION_REQUESTED, $quotation->fresh()->status);
                $this->assertAuditTail($thread, ['baseline_created', 'revision_requested']);
            } else {
                $this->assertSame('negotiation_locked', $run['contenders'][0]['code'], $this->dump($run));
                $this->assertSame([NegotiationStatus::SUBMITTED, count($selections)], [$thread->status, $awards]);
                $this->assertAuditTail($thread, ['baseline_created']);
            }
            $this->assertRoundInvariants($thread, $run, relays: $revisionHolds ? 1 : 0, messages: $revisionHolds ? 1 : 0);
        }
    }

    /** (e) `negotiations:expire-due` races the supplier holding its offer on an overdue counter. */
    public function test_expiry_and_a_supplier_hold_always_end_submitted(): void
    {
        $later = BusinessTime::now()->addDays(3)->toIso8601String();
        foreach ($this->rounds() as $round) {
            ['thread' => $thread, 'quotation' => $quotation] = $this->openThread();
            $this->counter($thread, $quotation, '2.2500', 1, BusinessTime::today()->addDay()->toDateString())->assertOk();
            $expire = ['type' => 'expire'];
            $hold = $this->httpAction($this->supplier, 'negotiations.counter-responses.store', $thread, ['response' => 'hold_offer', 'expected_offer_version' => 2]);
            $expiryHolds = $round % 2 === 0;

            $run = $this->interleave($expiryHolds ? $expire : $hold, [$expiryHolds ? $hold : $expire], "e{$round}", now: $later);

            $this->assertSame([200, 200], [$run['holder']['status'], $run['contenders'][0]['status']], $this->dump($run));
            $thread->refresh();
            $this->assertSame([NegotiationStatus::SUBMITTED, 3], [$thread->status, $thread->current_offer_version]);
            $this->assertSame(Quotation::STATUS_SUBMITTED, $quotation->fresh()->status);
            $this->assertAuditTail($thread, $expiryHolds ? ['counter_sent', 'offer_expired', 'offer_held'] : ['counter_sent', 'offer_held']);
            $this->assertRoundInvariants($thread, $run, relays: $expiryHolds ? 2 : 1, messages: $expiryHolds ? 2 : 1);
        }
    }

    /** (f) 20 messages from four writers read through the id cursor while they are being written. */
    public function test_a_cursor_reader_receives_every_message_written_in_parallel(): void
    {
        foreach ($this->rounds() as $round) {
            ['thread' => $thread, 'conversation' => $conversation] = $this->openThreadWithSecondBuyer();
            $after = (int) ($conversation->messages()->max('id') ?? 0);
            $writer = fn (User $user, string $label): array => [
                'type' => 'batch',
                'actions' => collect(range(1, 5))->map(fn (int $n): array => [
                    'type' => 'http',
                    'user_id' => $user->id,
                    'method' => 'POST',
                    'uri' => route('conversations.messages.store', $conversation, false),
                    'body' => ['body' => "{$label} message {$n}", 'client_message_id' => (string) Str::uuid()],
                ])->all(),
            ];
            $reader = ['type' => 'poll', 'user_id' => $this->purchasing->id, 'uri' => route('conversations.messages.latest', $conversation, false), 'after_id' => $after, 'expect' => 20, 'limit' => 5, 'timeout' => 60];

            $run = $this->interleave(
                $writer($this->purchasing, "buyer-a-{$round}"),
                [$writer($this->buyerB, "buyer-b-{$round}"), $writer($this->supplier, "supplier-1-{$round}"), $writer($this->supplier, "supplier-2-{$round}")],
                "f{$round}",
                reader: $reader,
            );

            foreach ([$run['holder'], ...$run['contenders']] as $worker) {
                $this->assertSame([200, 200, 200, 200, 200], array_column($worker['results'], 'status'), $this->dump($run));
            }
            $written = $conversation->messages()->where('id', '>', $after)->orderBy('id')->pluck('id')->map(fn ($id): int => (int) $id)->all();
            $this->assertCount(20, $written);
            $this->assertSame($written, $run['reader']['ids'], 'cursor reader lost, duplicated or reordered a message: '.$this->dump($run));
            $this->assertRoundInvariants($thread->refresh(), $run, relays: 20, messages: 20);
        }
    }

    /**
     * (f) regression: a read receipt runs while a writer holds the conversation lock and is about to
     * insert. The receipt used to UPDATE messages WHERE EXISTS(conversation), which took next-key
     * locks on messages and then waited on the conversation row: the reverse of the writer order
     * (conversation, then INSERT messages), so the writer's insert deadlocked (MariaDB 11.4, round 9).
     */
    public function test_a_read_receipt_inside_a_writer_critical_section_never_deadlocks(): void
    {
        foreach ($this->rounds() as $round) {
            ['thread' => $thread, 'conversation' => $conversation] = $this->openThreadWithSecondBuyer();
            $this->actingAs($this->supplier)->postJson(route('conversations.messages.store', $conversation), [
                'body' => "unread for buyer {$round}",
                'client_message_id' => (string) Str::uuid(),
            ])->assertOk();
            $after = (int) $conversation->messages()->min('id') - 1;

            $dir = sys_get_temp_dir().DIRECTORY_SEPARATOR.'neg28-'.Str::random(12);
            mkdir($dir);
            $tag = "r{$round}";
            $before = ['relays' => $this->relayJobs(), 'messages' => Message::count()];
            $start = function (array $spec, string $name) use ($dir, $tag): Process {
                file_put_contents("{$dir}/{$name}.json", json_encode(['tag' => $tag, 'sync_dir' => $dir, ...$spec], JSON_UNESCAPED_SLASHES));
                $process = new Process([PHP_BINARY, base_path('tests/Support/negotiation-concurrency-worker.php'), "{$dir}/{$name}.json"], base_path(), ['APP_ENV' => 'testing']);
                $process->setTimeout(120);
                $process->start();

                return $process;
            };
            $processes = [];
            try {
                $writer = $processes[] = $start(['hold_before' => 'messages', 'actions' => [[
                    'type' => 'http',
                    'user_id' => $this->buyerB->id,
                    'method' => 'POST',
                    'uri' => route('conversations.messages.store', $conversation, false),
                    'body' => ['body' => "buyer-b-{$round}", 'client_message_id' => (string) Str::uuid()],
                ]]], 'writer');
                $deadline = microtime(true) + 60;
                while (! is_file("{$dir}/{$tag}.held") && $writer->isRunning() && microtime(true) < $deadline) {
                    usleep(5000);
                }
                $this->assertFileExists("{$dir}/{$tag}.held", 'writer never reached its insert: '.$writer->getOutput().$writer->getErrorOutput());

                $reader = $processes[] = $start(['actions' => [[
                    'type' => 'http',
                    'user_id' => $this->purchasing->id,
                    'method' => 'GET',
                    'uri' => route('conversations.messages.latest', $conversation, false).'?after_id='.$after,
                ]]], 'reader');
                // Release once the receipt has finished or is queued behind the writer (old order).
                $deadline = microtime(true) + 30;
                $queued = false;
                while ($reader->isRunning() && microtime(true) < $deadline) {
                    $queued = (int) DB::selectOne("SELECT COUNT(*) AS waits FROM information_schema.innodb_trx WHERE trx_state = 'LOCK WAIT'")->waits > 0;
                    if ($queued) {
                        break;
                    }
                    usleep(150000);
                }
                touch("{$dir}/{$tag}.release");
                $writer->wait();
                $reader->wait();
            } finally {
                touch("{$dir}/{$tag}.release");
                foreach ($processes as $process) {
                    if ($process->isRunning()) {
                        $process->stop(5);
                    }
                }
                foreach (glob("{$dir}/*") ?: [] as $file) {
                    @unlink($file);
                }
                @rmdir($dir);
            }

            $out = fn (Process $p): array => json_decode((string) collect(explode("\n", trim($p->getOutput())))->filter()->last(), true)
                ?? $this->fail('worker printed no result: '.$p->getOutput().$p->getErrorOutput());
            $writerOut = $out($writer);
            $readerOut = $out($reader);
            $context = json_encode(['queued' => $queued, 'writer' => $writerOut, 'reader' => $readerOut], JSON_UNESCAPED_SLASHES);
            $this->assertTrue($writerOut['held'], $context);
            $this->assertSame(200, $writerOut['results'][0]['status'], 'writer failed: '.$context);
            $this->assertSame(200, $readerOut['results'][0]['status'], 'read receipt failed: '.$context);
            $this->assertFalse($queued, 'read receipt queued behind the writer conversation lock: '.$context);
            $this->assertSame($before['messages'] + 1, Message::count());
            $this->assertSame($before['relays'] + 1, $this->relayJobs());
            $this->assertNull(
                Message::query()->where('conversation_id', $conversation->id)->where('sender_id', $this->supplier->id)->whereNull('read_at')->value('id'),
                'the receipt must still mark the supplier messages read'
            );
            $this->assertSame(0, Artisan::call('negotiations:verify-audit', ['--thread' => (string) $thread->id]), Artisan::output());
        }
    }

    // ---------------------------------------------------------------- helpers

    /** @return list<int> */
    private function rounds(): array
    {
        $rounds = max(1, (int) (getenv('NEGOTIATION_CONCURRENCY_ROUNDS') ?: 10));

        return range(0, $rounds - 1);
    }

    private function openThreadWithSecondBuyer(): array
    {
        $opened = $this->openThread();
        $this->buyerB = User::factory()->create(['role' => 'purchasing', 'is_active' => true]);
        ConversationParticipant::create([
            'conversation_id' => $opened['conversation']->id,
            'user_id' => $this->buyerB->id,
            'side' => 'BUYER',
            'role' => 'COLLABORATOR',
            'can_decide' => true,
            'added_by' => $this->purchasing->id,
            'joined_at' => now(),
        ]);

        return $opened;
    }

    private function counter(NegotiationThread $thread, Quotation $quotation, string $price, int $expected, ?string $due = null): TestResponse
    {
        return $this->actingAs($this->purchasing)->withHeader('Idempotency-Key', (string) Str::uuid())
            ->postJson(route('negotiations.counter-offers.store', $thread), $this->counterBody($quotation, $price, $expected, $due));
    }

    private function respond(NegotiationThread $thread, string $response, int $expected): TestResponse
    {
        return $this->actingAs($this->supplier)->withHeader('Idempotency-Key', (string) Str::uuid())
            ->postJson(route('negotiations.counter-responses.store', $thread), ['response' => $response, 'expected_offer_version' => $expected]);
    }

    private function counterBody(Quotation $quotation, string $price, int $expected, ?string $due = null): array
    {
        return [
            'expected_offer_version' => $expected,
            'response_due_date' => $due ?? BusinessTime::today()->addDays(2)->toDateString(),
            'note' => 'NEG-28 counter',
            'lines' => [['pr_item_id' => $quotation->items()->orderBy('pr_item_id')->value('pr_item_id'), 'price_per_kg' => $price]],
        ];
    }

    private function httpAction(User $user, string $route, NegotiationThread $thread, array $body, ?string $key = null): array
    {
        return [
            'type' => 'http',
            'user_id' => $user->id,
            'method' => 'POST',
            'uri' => route($route, $thread, false),
            'headers' => ['Idempotency-Key' => $key ?? (string) Str::uuid()],
            'body' => $body,
        ];
    }

    /**
     * Runs the holder up to its COMMIT, starts the contenders (and an optional reader), waits until
     * InnoDB shows a contender queued on the holder's row locks, then releases the holder.
     *
     * @return array{holder: array, contenders: list<array>, reader: ?array, lock_waits: int, relays_before: int, messages_before: int}
     */
    private function interleave(array $holder, array $contenders, string $tag, ?string $now = null, ?array $reader = null): array
    {
        $dir = sys_get_temp_dir().DIRECTORY_SEPARATOR.'neg28-'.Str::random(12);
        mkdir($dir);
        $before = ['relays' => $this->relayJobs(), 'messages' => Message::count()];
        $start = function (array $action, string $name, bool $hold) use ($dir, $tag, $now): Process {
            $spec = [
                'tag' => $tag,
                'sync_dir' => $dir,
                'hold' => $hold,
                'now' => $now,
                'actions' => $action['type'] === 'batch' ? $action['actions'] : [$action],
            ];
            file_put_contents("{$dir}/{$name}.json", json_encode($spec, JSON_UNESCAPED_SLASHES));
            $process = new Process([PHP_BINARY, base_path('tests/Support/negotiation-concurrency-worker.php'), "{$dir}/{$name}.json"], base_path(), ['APP_ENV' => 'testing']);
            $process->setTimeout(120);
            $process->start();

            return $process;
        };

        $processes = [];
        try {
            $readerProcess = $reader === null ? null : $processes[] = $start($reader, 'reader', false);
            $holderProcess = $processes[] = $start($holder, 'holder', true);
            $deadline = microtime(true) + 60;
            while (! is_file("{$dir}/{$tag}.held") && $holderProcess->isRunning() && microtime(true) < $deadline) {
                usleep(5000);
            }
            $this->assertFileExists("{$dir}/{$tag}.held", "holder never reached its commit:\n".$holderProcess->getOutput().$holderProcess->getErrorOutput());

            $contenderProcesses = [];
            foreach ($contenders as $index => $contender) {
                $contenderProcesses[] = $processes[] = $start($contender, "contender{$index}", false);
            }
            $lockWaits = 0;
            $deadline = microtime(true) + 30;
            while (microtime(true) < $deadline) {
                $lockWaits = max($lockWaits, (int) DB::selectOne("SELECT COUNT(*) AS waits FROM information_schema.innodb_trx WHERE trx_state = 'LOCK WAIT'")->waits);
                $settled = collect($contenderProcesses)->every(fn (Process $p): bool => ! $p->isRunning());
                if ($lockWaits >= count($contenders) || $settled) {
                    break;
                }
                // InnoDB refreshes its information_schema trx cache only when it has not been read for
                // 100 ms (CACHE_MIN_IDLE_TIME_US); polling faster freezes the snapshot forever.
                usleep(150000);
            }
            $diagnostics = $lockWaits > 0 ? null : [
                'innodb_trx' => DB::select('SELECT trx_id, trx_state, trx_mysql_thread_id, trx_query FROM information_schema.innodb_trx'),
                'processlist' => DB::select("SELECT ID, COMMAND, TIME, STATE, LEFT(INFO, 200) AS INFO FROM information_schema.processlist WHERE DB = 'adasi_portal_test'"),
                'contenders_running' => collect($contenderProcesses)->map(fn (Process $p): bool => $p->isRunning())->all(),
            ];
            touch("{$dir}/{$tag}.release");

            $parse = function (Process $process, string $name): array {
                $process->wait();
                $this->assertTrue($process->isSuccessful(), "{$name} exited {$process->getExitCode()}:\n".$process->getOutput().$process->getErrorOutput());
                $lines = array_values(array_filter(explode("\n", trim($process->getOutput()))));
                $decoded = json_decode((string) end($lines), true);
                $this->assertIsArray($decoded, "{$name} printed no result:\n".$process->getOutput().$process->getErrorOutput());

                return $decoded;
            };
            $holderOut = $parse($holderProcess, 'holder');
            $contenderOut = array_map(fn (Process $p): array => $parse($p, 'contender'), $contenderProcesses);
            $readerOut = $readerProcess === null ? null : $parse($readerProcess, 'reader');
        } finally {
            touch("{$dir}/{$tag}.release");
            foreach ($processes as $process) {
                if ($process->isRunning()) {
                    $process->stop(5);
                }
            }
            foreach (glob("{$dir}/*") ?: [] as $file) {
                @unlink($file);
            }
            @rmdir($dir);
        }

        $this->assertTrue($holderOut['held'], 'holder did not park at its commit');
        $this->assertGreaterThan(0, $lockWaits, 'no contender ever queued on the holder row locks; the interleaving was not exercised: '
            .json_encode(['diagnostics' => $diagnostics, 'holder' => $holderOut, 'contenders' => $contenderOut], JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT));
        $flatten = fn (array $worker): array => count($worker['results']) === 1 ? [...$worker['results'][0], 'locks' => $worker['locks'], 'results' => $worker['results']] : $worker;

        return [
            'holder' => $flatten($holderOut),
            'contenders' => array_map($flatten, $contenderOut),
            'reader' => $readerOut === null ? null : $readerOut['results'][0],
            'lock_waits' => $lockWaits,
            'relays_before' => $before['relays'],
            'messages_before' => $before['messages'],
        ];
    }

    private function assertRoundInvariants(NegotiationThread $thread, array $run, int $relays, int $messages): void
    {
        foreach ([$run['holder'], ...$run['contenders']] as $worker) {
            foreach ($worker['results'] as $result) {
                $this->assertLessThan(500, $result['status'], 'server error / deadlock: '.$this->dump($run));
            }
            foreach ($worker['locks'] as $transaction) {
                $ranks = [];
                foreach ($transaction as $table) {
                    if (isset(self::LOCK_RANK[$table]) && ! in_array(self::LOCK_RANK[$table], $ranks, true)) {
                        $ranks[] = self::LOCK_RANK[$table];
                    }
                }
                $sorted = $ranks;
                sort($sorted);
                $this->assertSame($sorted, $ranks, 'lock order PR → PR items → quotation → thread → conversation violated: '.implode(' → ', $transaction));
            }
        }

        $versions = $thread->versions()->orderBy('offer_version')->pluck('offer_version')->map(fn ($v): int => (int) $v)->all();
        $this->assertSame(range(1, count($versions)), $versions, 'offer versions duplicated or skipped');
        $this->assertSame(count($versions), $thread->current_offer_version);
        $seqs = $thread->auditEvents()->orderBy('seq')->pluck('seq')->map(fn ($s): int => (int) $s)->all();
        $this->assertSame(range(1, count($seqs)), $seqs, 'audit seq duplicated or skipped');
        $this->assertSame(count($seqs), (int) $thread->audit_seq);
        $this->assertSame(0, Artisan::call('negotiations:verify-audit', ['--thread' => (string) $thread->id]), Artisan::output());

        $this->assertSame($relays, $this->relayJobs() - $run['relays_before'], 'relay jobs per business action: '.$this->dump($run));
        $this->assertSame($messages, Message::count() - $run['messages_before'], 'a losing action left a message behind');
    }

    private function assertAuditTail(NegotiationThread $thread, array $tail): void
    {
        $events = $thread->auditEvents()->orderBy('seq')->pluck('event')->all();
        $this->assertSame($tail, array_slice($events, -count($tail)), implode(', ', $events));
    }

    private function relayJobs(): int
    {
        return DB::table('jobs')->where('payload', 'like', '%RelayNegotiationEvent%')->count();
    }

    private function dump(array $run): string
    {
        return (string) json_encode($run, JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);
    }
}
