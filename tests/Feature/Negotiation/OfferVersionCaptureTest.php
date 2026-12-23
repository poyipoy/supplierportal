<?php

namespace Tests\Feature\Negotiation;

use App\Enums\NegotiationStatus;
use App\Models\Conversation;
use App\Models\NegotiationOfferVersion;
use App\Models\NegotiationThread;
use App\Models\PurchaseRequisition;
use App\Models\Quotation;
use App\Models\User;
use App\Support\BusinessTime;
use App\Support\Money;
use App\Support\Negotiation\CanonicalOfferPayload;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use RuntimeException;
use Tests\Feature\Procurement\ProcurementFixtures;
use Tests\TestCase;

class OfferVersionCaptureTest extends TestCase
{
    use ProcurementFixtures;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpProcurementActors();
    }

    public function test_supplier_submissions_keep_each_offer_and_link_the_oldest_conversation(): void
    {
        $pr = $this->createRequisition();
        $conversation = $this->conversation($pr);
        $this->conversation($pr, User::factory()->create(['role' => 'purchasing']));
        $url = route('supplier.quotations.store', $pr);
        $this->actingAs($this->supplier)->postJson($url, $this->payload($pr, '2.1250'))->assertOk();
        $quotation = Quotation::sole();
        $thread = NegotiationThread::sole();
        $first = $thread->versions()->sole();
        $this->assertSame($conversation->id, $thread->conversation_id);
        $this->assertSame(1, $thread->current_offer_version);
        $this->assertDatabaseHas('messages', [
            'conversation_id' => $conversation->id,
            'type' => 'offer',
            'negotiation_offer_version_id' => $first->id,
        ]);
        $this->assertSame('2.1250', $first->lines()->sole()->price_per_kg);
        $this->assertSame(Money::normalize($quotation->items()->sole()->resolved_amount, 4), $first->total_amount);

        $this->actingAs($this->purchasing)->post(route('purchasing.quotations.request-revision', $quotation), [
            'expected_offer_version' => 1,
            'revision_note' => 'Please review the unit price.',
        ])->assertRedirect()->assertSessionHas('success');
        $this->actingAs($this->supplier)->postJson($url, $this->payload($pr, '3.1250'))->assertOk();
        $second = $thread->versions()->where('offer_version', 2)->sole();
        $this->assertSame('2.1250', $first->lines()->sole()->price_per_kg);
        $this->assertSame('3.1250', $second->lines()->sole()->price_per_kg);
        $this->assertSame(1, $second->basis_offer_version);
        $this->assertSame(2, $thread->fresh()->current_offer_version);
        $this->assertNotSame($first->content_hash, $second->content_hash);
        $this->assertSame($second->content_hash, CanonicalOfferPayload::forVersion($second));
        $this->assertDatabaseHas('messages', [
            'conversation_id' => $conversation->id,
            'type' => 'offer',
            'negotiation_offer_version_id' => $second->id,
        ]);
        $this->assertSame([1, 2], $thread->auditEvents()->where('event', 'offer_submitted')->orderBy('seq')->pluck('offer_version')->all());
    }

    public function test_baseline_is_dry_by_default_and_preserves_legacy_review_metadata(): void
    {
        $pr = $this->createRequisition();
        $conversation = $this->conversation($pr);
        $accepted = $this->createQuotation($pr, status: Quotation::STATUS_ACCEPTED);
        $accepted->update(['reviewed_by' => $this->purchasing->id, 'reviewed_at' => now()->startOfSecond()]);
        $this->createQuotation($this->createRequisition(), status: Quotation::STATUS_DRAFT);

        $this->artisan('negotiations:baseline')->assertSuccessful();
        $this->assertDatabaseCount('negotiation_threads', 0);
        $this->artisan('negotiations:baseline', ['--execute' => true])->assertSuccessful();
        $this->artisan('negotiations:baseline', ['--execute' => true])->assertSuccessful();

        $thread = NegotiationThread::sole();
        $version = $thread->versions()->sole();
        $this->assertSame($accepted->id, $thread->quotation_id);
        $this->assertSame($conversation->id, $thread->conversation_id);
        $this->assertSame(NegotiationStatus::AGREED, $thread->status);
        $this->assertSame(1, $thread->agreed_offer_version);
        $this->assertSame($accepted->reviewed_by, $thread->agreed_by);
        $this->assertSame($accepted->reviewed_at->toIso8601String(), $thread->agreed_at->toIso8601String());
        $this->assertSame('baseline', $version->kind);
        $this->assertNull($version->created_by);
        $this->assertSame('baseline_created', $thread->auditEvents()->sole()->event);
        $this->assertSame('SYSTEM', $thread->auditEvents()->sole()->actor_side);
    }

    public function test_failure_to_record_a_version_rolls_back_supplier_changes(): void
    {
        $pr = $this->createRequisition();
        $quotation = $this->createQuotation($pr, status: Quotation::STATUS_REVISION_REQUESTED);
        $previousLine = $quotation->items()->sole()->getAttributes();
        Event::listen('eloquent.creating: '.NegotiationOfferVersion::class, static function (NegotiationOfferVersion $version): void {
            if ($version->kind === 'offer') {
                throw new RuntimeException('Test version insert failure.');
            }
        });

        $this->actingAs($this->supplier)->postJson(
            route('supplier.quotations.store', $pr), $this->payload($pr, '3.1250')
        )->assertUnprocessable();

        $this->assertSame(Quotation::STATUS_REVISION_REQUESTED, $quotation->fresh()->status);
        $this->assertSame($previousLine, $quotation->items()->sole()->getAttributes());
        $this->assertDatabaseCount('negotiation_threads', 0);
        $this->assertDatabaseCount('negotiation_offer_versions', 0);
        $this->assertDatabaseCount('negotiation_audit_events', 0);
    }

    public function test_baseline_does_not_link_a_conversation_to_two_legacy_quotations(): void
    {
        $pr = $this->createRequisition();
        $chat = $this->conversation($pr);
        $first = $this->createQuotation($pr);
        $second = $this->createQuotation($pr);

        $this->artisan('negotiations:baseline', ['--execute' => true])->assertSuccessful();
        $this->assertSame($chat->id, $first->negotiationThread()->sole()->conversation_id);
        $this->assertNull($second->negotiationThread()->sole()->conversation_id);
        $this->assertDatabaseCount('negotiation_offer_versions', 2);
    }

    private function conversation(PurchaseRequisition $pr, ?User $buyer = null): Conversation
    {
        return Conversation::create([
            'conversable_type' => $pr->getMorphClass(),
            'conversable_id' => $pr->id,
            'purchasing_user_id' => ($buyer ?? $this->purchasing)->id,
            'supplier_user_id' => $this->supplier->id,
        ]);
    }

    private function payload(PurchaseRequisition $pr, string $price): array
    {
        return [
            'action' => 'submitted',
            'currency' => 'USD',
            'estimated_delivery' => BusinessTime::today()->addDays(11)->toDateString(),
            'validity_period' => BusinessTime::today()->addDays(16)->toDateString(),
            'payment_terms' => 'TT 30 Days',
            'items' => [[
                'pr_item_id' => $pr->items->sole()->id,
                'is_available' => true,
                'price_per_kg' => $price,
                'available_qty' => 4,
                'available_length_input' => '120-150',
                'offered_weight_per_unit' => '5.25',
                'offered_weight_manual_override' => true,
            ]],
        ];
    }
}
