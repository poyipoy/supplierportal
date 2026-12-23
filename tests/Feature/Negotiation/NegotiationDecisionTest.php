<?php

namespace Tests\Feature\Negotiation;

use App\Enums\NegotiationStatus;
use App\Jobs\RelayNegotiationEvent;
use App\Models\Conversation;
use App\Models\NegotiationThread;
use App\Models\PrItem;
use App\Models\PurchaseRequisition;
use App\Models\Quotation;
use App\Models\User;
use App\Services\Negotiation\NegotiationStateEngine;
use App\Support\Negotiation\OfferVersionSnapshot;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Procurement\ProcurementFixtures;
use Tests\TestCase;

class NegotiationDecisionTest extends TestCase
{
    use ProcurementFixtures;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['negotiation.workspace_enabled' => true]);
    }

    public static function bindingActions(): array
    {
        return [
            'negotiation decision' => ['negotiations.decisions.store', 'thread', ['decision' => 'accept']],
            'quotation accept' => ['purchasing.quotations.accept', 'quotation', []],
            'chat accept' => ['conversations.quick-action', 'conversation', ['action' => 'accept_quotation']],
            'direct PO' => ['purchasing.quotations.generate-po', 'quotation', [
                'port_of_discharge' => 'TANJUNG_PRIOK',
                'confirm_port_of_discharge' => '1',
            ]],
        ];
    }

    #[DataProvider('bindingActions')]
    public function test_a_stale_commercial_action_changes_neither_workflow_nor_audit(
        string $route,
        string $parameter,
        array $payload,
    ): void {
        $offer = $this->versionedOffer();
        $counts = [
            'negotiation_audit_events' => DB::table('negotiation_audit_events')->count(),
            'messages' => DB::table('messages')->count(),
            'pr_item_awards' => DB::table('pr_item_awards')->count(),
            'purchase_orders' => DB::table('purchase_orders')->count(),
        ];

        $this->actingAs($this->purchasing)
            ->withHeader('Idempotency-Key', (string) Str::uuid())
            ->postJson(route($route, $offer[$parameter]), [...$payload, 'expected_offer_version' => 1])
            ->assertConflict()
            ->assertJsonPath('code', 'offer_version_conflict')
            ->assertJsonPath('negotiation.offer_version', 2);

        $this->assertSame(Quotation::STATUS_SUBMITTED, $offer['quotation']->fresh()->status);
        $this->assertSame(NegotiationStatus::SUBMITTED, $offer['thread']->fresh()->status);
        $this->assertSame(2, $offer['thread']->fresh()->current_offer_version);
        foreach ($counts as $table => $count) {
            $this->assertDatabaseCount($table, $count);
        }
    }

    public function test_accept_commits_once_and_replay_returns_current_state(): void
    {
        ['thread' => $thread, 'quotation' => $quotation, 'conversation' => $conversation] = $this->versionedOffer();
        $url = route('negotiations.decisions.store', $thread);
        $payload = ['decision' => 'accept', 'expected_offer_version' => 2];
        $this->actingAs($this->purchasing)->withHeader('Idempotency-Key', (string) Str::uuid());

        $this->postJson($url, $payload)->assertOk()->assertJsonPath('negotiation.status', 'AGREED');
        $message = $conversation->messages()->sole();
        $audit = $thread->auditEvents()->sole();
        $this->assertSame(Quotation::STATUS_ACCEPTED, $quotation->fresh()->status);
        $this->assertSame(2, $thread->fresh()->agreed_offer_version);
        $this->assertSame('decision', $message->type);
        $this->assertSame('deal_agreed', $audit->event);

        $this->postJson($url, $payload)->assertOk()->assertHeader('Idempotency-Replayed', 'true')
            ->assertJsonPath('message_id', $message->id)
            ->assertJsonPath('negotiation.status', 'AGREED');
        $this->postJson($url, [...$payload, 'note' => 'Different intent'])->assertUnprocessable()
            ->assertJsonPath('code', 'idempotency_key_reused');
        $this->assertDatabaseCount('messages', 1);
        $this->assertDatabaseCount('negotiation_audit_events', 1);
    }

    public function test_changed_commercial_line_returns_conflict_even_with_the_right_version(): void
    {
        ['quotation' => $quotation, 'thread' => $thread] = $this->versionedOffer();
        $quotation->items()->update(['price_per_kg' => '9.2500']);

        $this->actingAs($this->purchasing)->withHeader('Idempotency-Key', (string) Str::uuid())
            ->postJson(route('negotiations.decisions.store', $thread), ['decision' => 'accept', 'expected_offer_version' => 2])
            ->assertConflict()->assertJsonPath('negotiation.offer_version', 2);
        $this->assertSame(Quotation::STATUS_SUBMITTED, $quotation->fresh()->status);
        $this->assertDatabaseCount('negotiation_audit_events', 0);
    }

    public function test_revision_route_requires_the_chat_membership_and_records_the_suppliers_turn(): void
    {
        ['thread' => $thread, 'quotation' => $quotation, 'conversation' => $conversation] = $this->versionedOffer();
        $url = route('negotiations.revision-requests.store', $thread);
        $payload = [
            'expected_offer_version' => 2,
            'note' => 'Please confirm the dimensions.',
            'response_due_date' => '2099-01-01',
        ];

        $this->actingAs($this->purchasing)->postJson($url, $payload)->assertBadRequest()
            ->assertJsonPath('code', 'idempotency_key_required');
        $otherPurchaser = User::factory()->create(['role' => 'purchasing']);
        $this->actingAs($otherPurchaser)->withHeader('Idempotency-Key', (string) Str::uuid())
            ->postJson($url, $payload)->assertForbidden();
        $this->assertDatabaseCount('negotiation_audit_events', 0);

        $this->actingAs($this->purchasing)->postJson($url, $payload)->assertOk()
            ->assertJsonPath('negotiation.turn', 'SUPPLIER')
            ->assertJsonPath('negotiation.response_due_date', '2099-01-01');
        $this->assertSame(Quotation::STATUS_REVISION_REQUESTED, $quotation->fresh()->status);
        $this->assertSame('revision_request', $conversation->messages()->sole()->type);
        $this->assertSame(Conversation::STATUS_WAITING_SUPPLIER, $conversation->fresh()->status);
    }

    public function test_missing_or_stale_version_flashes_the_reload_message_in_html(): void
    {
        ['quotation' => $quotation] = $this->versionedOffer();
        $url = route('purchasing.quotations.accept', $quotation);

        foreach ([[], ['expected_offer_version' => 1]] as $payload) {
            $this->actingAs($this->purchasing)->from(route('purchasing.quotations.show', $quotation))
                ->post($url, $payload)->assertRedirect()
                ->assertSessionHas('error', __('negotiation.errors.offer_version_conflict'));
        }
        $this->assertSame(Quotation::STATUS_SUBMITTED, $quotation->fresh()->status);
        $this->assertDatabaseCount('negotiation_audit_events', 0);
    }

    public function test_accept_enqueues_one_atomic_relay_and_replay_does_not_enqueue_again(): void
    {
        ['thread' => $thread] = $this->versionedOffer();
        config(['queue.default' => 'database', 'queue.connections.database.after_commit' => false]);
        $this->actingAs($this->purchasing)->withHeader('Idempotency-Key', (string) Str::uuid());
        $url = route('negotiations.decisions.store', $thread);
        $payload = ['decision' => 'accept', 'expected_offer_version' => 2];
        $this->postJson($url, $payload)->assertOk();
        $this->postJson($url, $payload)->assertOk()->assertHeader('Idempotency-Replayed', 'true');
        $this->assertDatabaseCount('jobs', 1);
        $this->assertSame(RelayNegotiationEvent::class, json_decode(DB::table('jobs')->value('payload'), true)['displayName']);
        $this->assertDatabaseCount('notifications', 0);
    }

    private function versionedOffer(): array
    {
        $this->setUpProcurementActors();
        $pr = $this->createRequisition();
        $quotation = $this->createQuotation($pr);
        $conversation = Conversation::create([
            'conversable_type' => PurchaseRequisition::class,
            'conversable_id' => $pr->id,
            'purchasing_user_id' => $this->purchasing->id,
            'supplier_user_id' => $this->supplier->id,
        ]);

        $thread = DB::transaction(function () use ($pr, $quotation, $conversation): NegotiationThread {
            PurchaseRequisition::whereKey($pr->id)->lockForUpdate()->firstOrFail();
            PrItem::where('pr_id', $pr->id)->orderBy('id')->lockForUpdate()->get();
            $lockedQuotation = Quotation::whereKey($quotation->id)->lockForUpdate()->firstOrFail();
            $snapshot = OfferVersionSnapshot::fromQuotation($lockedQuotation);

            $thread = app(NegotiationStateEngine::class)->transition(new NegotiationThread([
                'quotation_id' => $quotation->id,
                'pr_id' => $pr->id,
                'supplier_id' => $this->supplier->id,
                'conversation_id' => $conversation->id,
            ]), NegotiationStatus::SUBMITTED, ['validity_until' => $lockedQuotation->validity_period]);

            foreach ([1, 2] as $number) {
                $version = $thread->versions()->create([
                    ...$snapshot->attributes,
                    'party' => 'SUPPLIER',
                    'kind' => 'offer',
                    'basis_offer_version' => $number === 1 ? null : 1,
                    'offer_version' => $number,
                    'created_by' => $this->supplier->id,
                    'created_by_name' => $this->supplier->name,
                ]);
                $version->lines()->createMany($snapshot->lines);
            }
            $thread->update(['current_offer_version' => 2]);

            return $thread;
        });

        return compact('thread', 'quotation', 'conversation');
    }
}
