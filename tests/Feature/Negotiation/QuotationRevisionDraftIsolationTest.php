<?php

namespace Tests\Feature\Negotiation;

use App\Exports\QuotationDetailExport;
use App\Models\Conversation;
use App\Models\ExchangeRate;
use App\Models\PurchaseRequisition;
use App\Models\Quotation;
use App\Models\QuotationItem;
use App\Models\User;
use App\Support\BusinessTime;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Tests\Feature\Procurement\ProcurementFixtures;
use Tests\TestCase;

class QuotationRevisionDraftIsolationTest extends TestCase
{
    use ProcurementFixtures;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpProcurementActors();
    }

    public function test_only_the_supplier_sees_the_revision_draft_until_it_is_submitted(): void
    {
        $pr = $this->createRequisition();
        $quotation = $this->createQuotation($pr, status: Quotation::STATUS_REVISION_REQUESTED);
        $conversation = $this->createConversation($pr);
        $jpyRate = ExchangeRate::create([
            'currency' => 'JPY',
            'rate_to_idr' => '110.0000',
            'valid_from' => BusinessTime::today()->toDateString(),
            'created_by' => $this->purchasing->id,
        ]);
        $previousHeader = $quotation->fresh()->getAttributes();
        $previousItem = $quotation->items()->sole()->getAttributes();
        $export = new QuotationDetailExport($quotation->id);
        $previousExport = $export->collection()->all();
        $drawerUrl = route('conversations.drawer.show', $conversation);
        $previousContext = $this->actingAs($this->purchasing)->getJson($drawerUrl)->assertOk()->json('context');
        $payload = $this->draftPayload($pr);
        $payload['currency'] = 'JPY';
        $payload['items'][0]['amount'] = '999999.0000';

        $this->travel(2)->minutes();
        $store = route('supplier.quotations.store', $pr);
        $this->actingAs($this->supplier)->postJson($store, $payload)
            ->assertOk()
            ->assertJsonStructure(['redirect']);

        $this->actingAs($this->purchasing)->get(route('purchasing.quotations.show', $quotation))
            ->assertOk()
            ->assertSee('TT 30 Days')
            ->assertDontSee('Draft-only payment terms')
            ->assertDontSee('Private revision draft');
        $this->getJson(route('purchasing.quotations.grid-data'))
            ->assertOk()
            ->assertJsonPath('data.0.cells.currency.raw', 'USD')
            ->assertJsonPath('data.0.cells.items_count.raw', '1');
        $this->getJson($drawerUrl)->assertOk()->assertJsonPath('context', $previousContext);
        $this->assertSame($previousExport, $export->collection()->all());
        $this->assertSame($previousHeader, $quotation->fresh()->getAttributes());
        $this->assertSame($previousItem, $quotation->items()->sole()->getAttributes());

        $draft = DB::table('quotation_revision_drafts')->where('quotation_id', $quotation->id)->sole();
        $savedPayload = json_decode($draft->payload, true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame($this->supplier->id, $draft->saved_by);
        $this->assertArrayNotHasKey('amount', $savedPayload['items'][0]);

        $formUrl = route('supplier.quotations.create', $pr);
        $form = $this->actingAs($this->supplier)->get($formUrl)
            ->assertOk()
            ->assertSee('Draft-only payment terms')
            ->assertSee('Private revision draft')
            ->assertSee('value="41.7500"', false)
            ->assertSee(__('supplier.copy.revision_draft_saved_at', ['time' => '']));
        $formQuotation = $form->viewData('quotation');

        $otherSupplier = User::factory()->create(['role' => 'supplier']);
        $this->actingAs($otherSupplier)->get($formUrl)
            ->assertOk()
            ->assertDontSee('Draft-only payment terms')
            ->assertDontSee('Private revision draft');
        $this->getJson($drawerUrl)->assertForbidden();

        $payload['action'] = 'submitted';
        $payload['currency'] = $formQuotation->currency;
        $payload['items'][0]['price_per_kg'] = $formQuotation->items->sole()->price_per_kg;
        $this->actingAs($this->supplier)->postJson($store, $payload)->assertOk();

        $this->assertDatabaseMissing('quotation_revision_drafts', ['quotation_id' => $quotation->id]);
        $this->assertDatabaseHas('quotations', [
            'id' => $quotation->id,
            'status' => Quotation::STATUS_SUBMITTED,
            'currency' => 'JPY',
            'exchange_rate_id' => $jpyRate->id,
            'payment_terms' => 'Draft-only payment terms',
        ]);
        $this->assertNull(QuotationItem::find($previousItem['id']));
        $this->assertEquals(41.75, $quotation->items()->sole()->price_per_kg);
        $this->assertEquals(876.75, $quotation->items()->sole()->amount);
    }

    public function test_first_drafts_keep_the_existing_supplier_flow_and_are_hidden_from_purchasing(): void
    {
        $pr = $this->createRequisition();
        $conversation = $this->createConversation($pr);
        $this->actingAs($this->supplier)->postJson(route('supplier.quotations.store', $pr), $this->draftPayload($pr))->assertOk();
        $quotation = Quotation::sole();
        $this->assertSame(Quotation::STATUS_DRAFT, $quotation->status);
        $this->assertEquals(41.75, $quotation->items()->sole()->price_per_kg);

        $this->get(route('supplier.quotations.create', $pr))->assertOk()->assertSee('Draft-only payment terms');
        $this->actingAs($this->purchasing)->get(route('purchasing.quotations.show', $quotation))->assertNotFound();
        $this->getJson(route('conversations.drawer.show', $conversation))->assertOk()->assertJsonPath('context.quotation', null);
        $this->get(route('purchasing.export.quotations.detail', $quotation))->assertNotFound();
        $this->assertDatabaseCount('quotation_revision_drafts', 0);
    }

    public function test_replaced_pr_rows_are_ignored_and_the_supplier_is_notified(): void
    {
        $pr = $this->createRequisition([[], []]);
        $this->createQuotation($pr, status: Quotation::STATUS_REVISION_REQUESTED);
        $payload = $this->draftPayload($pr);
        $payload['items'][1]['notes'] = 'Draft line that no longer exists';
        $store = route('supplier.quotations.store', $pr);
        $this->actingAs($this->supplier)->postJson($store, $payload)->assertOk();

        $removed = $pr->items->last();
        $replacement = $removed->replicate();
        $replacement->material_name = 'Replacement PR material';
        $replacement->save();
        $removed->delete();

        $this->get(route('supplier.quotations.create', $pr))
            ->assertOk()
            ->assertSee(__('supplier.copy.revision_draft_items_changed'))
            ->assertSee('Replacement PR material')
            ->assertDontSee('Draft line that no longer exists');
    }

    public function test_legacy_mtc_is_rejected_on_a_revision_draft_save(): void
    {
        config(['procurement.shipment_mtc_enabled' => false]);
        $disk = Storage::fake('private');
        $pr = $this->createRequisition();
        $quotation = $this->createQuotation($pr, status: Quotation::STATUS_REVISION_REQUESTED);
        $payload = $this->draftPayload($pr);
        $payload['items'][0]['mtc_file'] = UploadedFile::fake()->image('certificate.png');

        $this->actingAs($this->supplier)->withHeader('Accept', 'application/json')
            ->post(route('supplier.quotations.store', $pr), $payload)
            ->assertUnprocessable()
            ->assertJsonValidationErrors('items.0.mtc_file');

        $this->assertSame([], $disk->allFiles());
        $this->assertEquals(2.5, $quotation->items()->sole()->price_per_kg);
        $this->assertDatabaseCount('quotation_revision_drafts', 0);
    }

    public function test_a_failed_resubmission_preserves_the_previous_offer_and_saved_draft(): void
    {
        $pr = $this->createRequisition();
        $quotation = $this->createQuotation($pr, status: Quotation::STATUS_REVISION_REQUESTED);
        $original = $quotation->items()->sole();
        $store = route('supplier.quotations.store', $pr);
        $payload = $this->draftPayload($pr);
        $this->actingAs($this->supplier)->postJson($store, $payload)->assertOk();

        Event::listen('eloquent.creating: '.QuotationItem::class, static function (): void {
            throw new RuntimeException('Test resubmission failure.');
        });
        $this->postJson($store, [...$payload, 'action' => 'submitted'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('items');

        $this->assertDatabaseHas('quotation_revision_drafts', ['quotation_id' => $quotation->id]);
        $this->assertSame(Quotation::STATUS_REVISION_REQUESTED, $quotation->fresh()->status);
        $this->assertSame($original->id, $quotation->items()->sole()->id);
        $this->assertEquals($original->price_per_kg, $quotation->items()->sole()->price_per_kg);
    }

    private function createConversation(PurchaseRequisition $pr): Conversation
    {
        return Conversation::create([
            'conversable_type' => PurchaseRequisition::class,
            'conversable_id' => $pr->id,
            'purchasing_user_id' => $this->purchasing->id,
            'supplier_user_id' => $this->supplier->id,
        ]);
    }

    private function draftPayload(PurchaseRequisition $pr): array
    {
        return [
            'action' => 'draft',
            'currency' => 'USD',
            'estimated_delivery' => BusinessTime::today()->addDays(11)->toDateString(),
            'validity_period' => BusinessTime::today()->addDays(16)->toDateString(),
            'payment_terms' => 'Draft-only payment terms',
            'general_notes' => 'Private revision draft',
            'items' => $pr->items->map(fn ($item) => [
                'pr_item_id' => $item->id,
                'is_available' => true,
                'price_per_kg' => '41.75',
                'available_qty' => 4,
                'available_length_input' => '120-150',
                'offered_weight_per_unit' => '5.25',
                'offered_weight_manual_override' => true,
            ])->values()->all(),
        ];
    }
}
