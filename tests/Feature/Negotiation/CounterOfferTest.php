<?php

namespace Tests\Feature\Negotiation;

use App\Models\Attachment;
use App\Models\ExchangeRate;
use App\Models\NegotiationThread;
use App\Models\PrItem;
use App\Models\PrItemAward;
use App\Models\Quotation;
use App\Models\QuotationItem;
use App\Models\User;
use App\Support\BusinessTime;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Procurement\ProcurementFixtures;
use Tests\TestCase;

class CounterOfferTest extends TestCase
{
    use OpensNegotiationThreads;
    use ProcurementFixtures;
    use RefreshDatabase;
    use RegistersWave1NegotiationRoutes;

    protected function setUp(): void
    {
        parent::setUp();
        config(['negotiation.workspace_enabled' => true, 'negotiation.counter_offer_enabled' => true]);
        $this->registerWave1NegotiationRoutes();
    }

    public function test_counter_stores_a_buyer_version_without_touching_the_active_quotation(): void
    {
        ['thread' => $thread, 'quotation' => $quotation, 'conversation' => $conversation] = $this->openThread();
        $before = $quotation->items()->orderBy('id')->get(['id', 'price_per_kg', 'amount', 'available_qty'])->toArray();
        $key = (string) Str::uuid();
        $payload = $this->counterPayload($quotation, ['price_per_kg' => '2.2500', 'qty' => 8]);

        $this->counter($thread, $payload, $key)->assertOk()
            ->assertJsonPath('negotiation.status', 'COUNTERED')
            ->assertJsonPath('negotiation.turn', 'SUPPLIER')
            ->assertJsonPath('negotiation.offer_version', 2);

        $this->assertSame($before, $quotation->items()->orderBy('id')->get(['id', 'price_per_kg', 'amount', 'available_qty'])->toArray());
        $this->assertSame(Quotation::STATUS_REVISION_REQUESTED, $quotation->fresh()->status);
        $version = $thread->versions()->where('offer_version', 2)->with('lines')->sole();
        $this->assertSame(['BUYER', 'counter', 1], [$version->party, $version->kind, $version->basis_offer_version]);
        $this->assertSame((int) $this->usdRate->id, (int) $version->exchange_rate_id);
        $line = $version->lines->firstWhere('pr_item_id', $payload['lines'][0]['pr_item_id']);
        $this->assertSame(['2.2500', 8, '54.0000'], [$line->price_per_kg, $line->qty, $line->amount]);
        $message = $conversation->messages()->where('type', 'counter')->sole();
        $this->assertSame($version->id, $message->negotiation_offer_version_id);
        $this->assertSame(['baseline_created', 'counter_sent'], $thread->auditEvents()->orderBy('seq')->pluck('event')->all());

        $this->counter($thread, $payload, $key)->assertOk()->assertHeader('Idempotency-Replayed', 'true');
        $this->assertDatabaseCount('negotiation_offer_versions', 2);
        $this->assertDatabaseCount('negotiation_audit_events', 2);
    }

    public function test_an_unanswered_counter_can_be_replaced_and_is_recorded_as_such(): void
    {
        ['thread' => $thread, 'quotation' => $quotation] = $this->openThread();
        $this->counter($thread, $this->counterPayload($quotation, ['price_per_kg' => '2.2500']))->assertOk();

        $this->counter($thread, [...$this->counterPayload($quotation, ['price_per_kg' => '2.1000']), 'expected_offer_version' => 2])
            ->assertOk()->assertJsonPath('negotiation.offer_version', 3);

        $version = $thread->versions()->where('offer_version', 3)->sole();
        $this->assertSame(['BUYER', 2], [$version->party, $version->basis_offer_version]);
        $this->assertSame(['baseline_created', 'counter_sent', 'counter_replaced'], $thread->auditEvents()->orderBy('seq')->pluck('event')->all());
    }

    public function test_invalid_counters_are_rejected_before_anything_is_written(): void
    {
        ['thread' => $thread, 'quotation' => $quotation] = $this->openThread();
        $tomorrow = BusinessTime::today()->addDay()->toDateString();

        $cases = [
            'unchanged' => $this->counterPayload($quotation, ['price_per_kg' => '2.5000']),
            'qty above PR' => $this->counterPayload($quotation, ['qty' => 11]),
            'qty zero' => $this->counterPayload($quotation, ['qty' => 0]),
            'unknown item' => [...$this->counterPayload($quotation, []), 'lines' => [['pr_item_id' => 999999, 'price_per_kg' => '1']]],
            'other currency' => [...$this->counterPayload($quotation, ['price_per_kg' => '2']), 'currency' => 'JPY'],
            'due today' => [...$this->counterPayload($quotation, ['price_per_kg' => '2']), 'response_due_date' => BusinessTime::today()->toDateString()],
            'validity before due' => [...$this->counterPayload($quotation, ['price_per_kg' => '2']), 'response_due_date' => BusinessTime::today()->addDays(5)->toDateString(), 'terms' => ['validity_period' => $tomorrow]],
        ];

        foreach ($cases as $name => $payload) {
            $this->assertSame(422, $this->counter($thread, $payload)->status(), $name);
        }
        $this->assertDatabaseCount('negotiation_offer_versions', 1);
        $this->assertDatabaseCount('negotiation_audit_events', 1);
        $this->assertSame(Quotation::STATUS_SUBMITTED, $quotation->fresh()->status);
    }

    public function test_an_item_the_supplier_marked_unavailable_cannot_be_countered(): void
    {
        ['thread' => $thread, 'quotation' => $quotation] = $this->openThread(beforeBaseline: function (Quotation $quotation): void {
            $quotation->items()->orderByDesc('pr_item_id')->limit(1)->update(['is_available' => false, 'amount' => 0]);
        });
        $unavailable = $quotation->items()->where('is_available', false)->value('pr_item_id');

        $this->counter($thread, [...$this->counterPayload($quotation, []), 'lines' => [['pr_item_id' => $unavailable, 'price_per_kg' => '1']]])
            ->assertUnprocessable()->assertJsonPath('code', 'invalid_counter');
        $this->assertDatabaseCount('negotiation_offer_versions', 1);
    }

    public function test_counter_uses_the_default_response_window_and_requires_the_decide_permission(): void
    {
        ['thread' => $thread, 'quotation' => $quotation] = $this->openThread();
        $payload = $this->counterPayload($quotation, ['price_per_kg' => '2']);
        unset($payload['response_due_date']);

        $outsider = User::factory()->create(['role' => 'purchasing', 'is_active' => true]);
        $this->actingAs($outsider)->withHeader('Idempotency-Key', (string) Str::uuid())
            ->postJson(route('negotiations.counter-offers.store', $thread), $payload)->assertForbidden();

        $this->counter($thread, $payload)->assertOk()
            ->assertJsonPath('negotiation.response_due_date', BusinessTime::today()->addDays(3)->toDateString());
    }

    public function test_accepting_the_counter_rewrites_the_quotation_to_the_exact_counter_numbers(): void
    {
        ['thread' => $thread, 'quotation' => $quotation, 'conversation' => $conversation] = $this->openThread();
        $first = $quotation->items()->orderBy('id')->first();
        $mtc = Attachment::create([
            'attachable_type' => QuotationItem::class,
            'attachable_id' => $first->id,
            'file_path' => 'attachments/2026/01/historical-mtc.pdf',
            'file_name' => 'mtc.pdf',
            'file_type' => 'application/pdf',
            'uploaded_by' => $this->supplier->id,
        ]);
        $this->counter($thread, $this->counterPayload($quotation, ['price_per_kg' => '2.2500', 'qty' => 8]))->assertOk();
        $newRate = ExchangeRate::create(['currency' => 'USD', 'rate_to_idr' => 16100, 'valid_from' => now()->toDateString(), 'created_by' => $this->purchasing->id]);
        $counter = $thread->versions()->where('offer_version', 2)->with('lines')->sole();

        $this->respond($thread, ['response' => 'accept_counter', 'expected_offer_version' => 2])->assertOk()
            ->assertJsonPath('negotiation.status', 'SUBMITTED')
            ->assertJsonPath('negotiation.turn', 'BUYER')
            ->assertJsonPath('negotiation.offer_version', 3);

        $quotation->refresh();
        $this->assertSame(Quotation::STATUS_SUBMITTED, $quotation->status);
        $this->assertSame((int) $newRate->id, (int) $quotation->exchange_rate_id);
        $items = $quotation->items()->orderBy('pr_item_id')->get();
        $this->assertNotContains($first->id, $items->pluck('id')->all());
        foreach ($counter->lines as $line) {
            $item = $items->firstWhere('pr_item_id', $line->pr_item_id);
            $this->assertSame([$line->price_per_kg, $line->qty, $line->amount], [
                number_format((float) $item->price_per_kg, 4, '.', ''), $item->available_qty, number_format((float) $item->amount, 4, '.', ''),
            ]);
        }
        $this->assertSame($items->firstWhere('pr_item_id', $first->pr_item_id)->id, (int) $mtc->fresh()->attachable_id);
        $accepted = $thread->versions()->where('offer_version', 3)->sole();
        $this->assertSame(['SUPPLIER', 'counter_accepted', 2], [$accepted->party, $accepted->kind, $accepted->basis_offer_version]);
        $this->assertSame('counter_accepted', $thread->auditEvents()->orderByDesc('seq')->value('event'));
        $this->assertSame('counter_accepted', $conversation->messages()->orderByDesc('id')->value('type'));
        $this->assertDatabaseCount('quotation_revision_drafts', 0);
    }

    public function test_hold_offer_keeps_the_numbers_and_works_after_the_counter_expired(): void
    {
        ['thread' => $thread, 'quotation' => $quotation] = $this->openThread();
        $prices = $quotation->items()->orderBy('pr_item_id')->pluck('price_per_kg')->all();
        $this->counter($thread, $this->counterPayload($quotation, ['price_per_kg' => '2.0000']))->assertOk();

        // The persisted status stays COUNTERED: expiry is computed on read (ADR-08).
        NegotiationThread::whereKey($thread->id)->update(['response_due_date' => BusinessTime::today()->subDay()->toDateString()]);
        $this->respond($thread, ['response' => 'accept_counter', 'expected_offer_version' => 2])->assertUnprocessable()
            ->assertJsonPath('code', 'counter_due_passed');
        $this->respond($thread, ['response' => 'hold_offer', 'expected_offer_version' => 2, 'note' => 'Price is final'])->assertOk()
            ->assertJsonPath('negotiation.status', 'SUBMITTED');

        $this->assertSame($prices, $quotation->items()->orderBy('pr_item_id')->pluck('price_per_kg')->all());
        $this->assertSame('offer_held', $thread->versions()->where('offer_version', 3)->value('kind'));
        $this->assertSame('offer_held', $thread->auditEvents()->orderByDesc('seq')->value('event'));
    }

    public function test_response_is_refused_when_the_resulting_offer_would_already_be_expired(): void
    {
        ['thread' => $thread, 'quotation' => $quotation] = $this->openThread();
        $this->counter($thread, $this->counterPayload($quotation, ['price_per_kg' => '2.0000']))->assertOk();
        Quotation::whereKey($quotation->id)->update(['validity_period' => BusinessTime::today()->subDay()->toDateString()]);

        $this->respond($thread, ['response' => 'hold_offer', 'expected_offer_version' => 2])->assertUnprocessable();
        $this->assertSame(Quotation::STATUS_REVISION_REQUESTED, $quotation->fresh()->status);
    }

    public function test_only_the_owning_supplier_can_respond_and_a_missing_rate_is_refused(): void
    {
        ['thread' => $thread, 'quotation' => $quotation] = $this->openThread();
        $this->counter($thread, $this->counterPayload($quotation, ['price_per_kg' => '2.0000']))->assertOk();

        $other = User::factory()->create(['role' => 'supplier', 'is_active' => true]);
        $this->actingAs($other)->withHeader('Idempotency-Key', (string) Str::uuid())
            ->postJson(route('negotiations.counter-responses.store', $thread), ['response' => 'accept_counter', 'expected_offer_version' => 2])
            ->assertForbidden();

        ExchangeRate::query()->update(['valid_from' => BusinessTime::today()->addYear()->toDateString()]);
        Cache::flush();
        $this->respond($thread, ['response' => 'accept_counter', 'expected_offer_version' => 2])->assertUnprocessable();
        $this->assertSame(Quotation::STATUS_REVISION_REQUESTED, $quotation->fresh()->status);
        $this->assertDatabaseCount('negotiation_offer_versions', 2);
    }

    public function test_legacy_lines_without_offer_weight_use_the_requested_amount(): void
    {
        ['thread' => $thread, 'quotation' => $quotation] = $this->openThread([['offered_weight_per_unit' => null, 'available_qty' => null]]);
        $payload = $this->counterPayload($quotation, ['price_per_kg' => '2.0000']);

        $this->counter($thread, $payload)->assertOk();
        $prItem = PrItem::findOrFail($payload['lines'][0]['pr_item_id']);
        $line = $thread->versions()->where('offer_version', 2)->sole()->lines()->where('pr_item_id', $prItem->id)->sole();
        $this->assertSame(number_format(QuotationItem::calculateRequestedAmount($prItem, '2.0000'), 4, '.', ''), $line->amount);

        $this->counter($thread, [...$this->counterPayload($quotation, ['qty' => 5]), 'expected_offer_version' => 2])->assertUnprocessable();
    }

    public function test_a_quotation_used_by_a_purchase_order_cannot_be_countered(): void
    {
        ['thread' => $thread, 'quotation' => $quotation] = $this->openThread();
        $item = $quotation->items()->first();
        DB::table('purchase_orders')->insertGetId([
            'supplier_id' => $this->supplier->id, 'currency' => 'USD', 'po_number' => 'PO/T/1', 'status' => 'active',
            'created_by' => $this->purchasing->id, 'created_at' => now(), 'updated_at' => now(),
        ]);
        PrItemAward::create([
            'pr_id' => $quotation->pr_id, 'pr_item_id' => $item->pr_item_id, 'quotation_id' => $quotation->id,
            'quotation_item_id' => $item->id, 'supplier_id' => $this->supplier->id, 'awarded_by' => $this->purchasing->id, 'awarded_at' => now(),
            'purchase_order_id' => DB::table('purchase_orders')->value('id'),
        ]);

        $this->counter($thread, $this->counterPayload($quotation, ['price_per_kg' => '2']))
            ->assertUnprocessable()->assertJsonPath('code', 'negotiation_locked');
    }

    public function test_routes_answer_404_when_the_counter_flag_is_off_and_the_quick_action_still_sends_text(): void
    {
        ['thread' => $thread, 'quotation' => $quotation, 'conversation' => $conversation] = $this->openThread();
        config(['negotiation.counter_offer_enabled' => false]);

        $this->counter($thread, $this->counterPayload($quotation, ['price_per_kg' => '2']))->assertNotFound();
        $this->respond($thread, ['response' => 'hold_offer', 'expected_offer_version' => 1])->assertNotFound();

        $this->actingAs($this->purchasing)
            ->postJson(route('conversations.quick-action', $conversation), ['action' => 'request_validity_extension'])
            ->assertOk();
        $this->assertDatabaseCount('negotiation_offer_versions', 1);
        $this->assertSame('text', $conversation->messages()->sole()->type);
    }

    private function counter(NegotiationThread $thread, array $payload, ?string $key = null): TestResponse
    {
        return $this->actingAs($this->purchasing)->withHeader('Idempotency-Key', $key ?? (string) Str::uuid())
            ->postJson(route('negotiations.counter-offers.store', $thread), $payload);
    }

    private function respond(NegotiationThread $thread, array $payload): TestResponse
    {
        return $this->actingAs($this->supplier)->withHeader('Idempotency-Key', (string) Str::uuid())
            ->postJson(route('negotiations.counter-responses.store', $thread), $payload);
    }

    private function counterPayload(Quotation $quotation, array $line): array
    {
        $prItemId = $quotation->items()->orderBy('pr_item_id')->value('pr_item_id');

        return [
            'expected_offer_version' => 1,
            'response_due_date' => BusinessTime::today()->addDays(2)->toDateString(),
            'note' => 'Counter from purchasing',
            'lines' => $line === [] ? [] : [['pr_item_id' => $prItemId, ...$line]],
        ];
    }
}
