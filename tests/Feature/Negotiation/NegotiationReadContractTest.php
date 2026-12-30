<?php

namespace Tests\Feature\Negotiation;

use App\Models\Conversation;
use App\Models\PurchaseRequisition;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Procurement\ProcurementFixtures;
use Tests\TestCase;

class NegotiationReadContractTest extends TestCase
{
    use ProcurementFixtures, RefreshDatabase;

    public function test_supplier_state_and_search_exclude_internal_information(): void
    {
        config(['negotiation.workspace_enabled' => true, 'negotiation.counter_offer_enabled' => true]);
        $this->setUpProcurementActors();
        $pr = $this->createRequisition();
        $quotation = $this->createQuotation($pr);
        $chat = Conversation::create([
            'conversable_type' => PurchaseRequisition::class,
            'conversable_id' => $pr->id,
            'purchasing_user_id' => $this->purchasing->id,
            'supplier_user_id' => $this->supplier->id,
        ]);
        $this->artisan('negotiations:baseline', ['--execute' => true])->assertSuccessful();
        $thread = $quotation->negotiationThread()->sole();
        $chat->messages()->create(['sender_id' => $this->purchasing->id, 'body' => 'material external', 'visibility' => 'external']);
        $chat->messages()->create(['sender_id' => $this->purchasing->id, 'body' => 'material internal-marker', 'visibility' => 'internal']);
        $this->actingAs($this->supplier)->getJson(route('negotiations.state', $thread))->assertOk()
            ->assertJsonPath('negotiation.offer_version', 1)
            ->assertJsonMissingPath('negotiation.permissions.note_internal')
            ->assertJsonMissingPath('negotiation.permissions.approve');
        $this->getJson(route('conversations.messages.search', [$chat, 'q' => 'material']))->assertOk()
            ->assertJsonCount(1, 'messages')->assertDontSee('internal-marker');
        $this->getJson(route('negotiations.versions.index', $thread))->assertOk()->assertJsonCount(1, 'versions');
        $this->getJson(route('negotiations.versions.compare', [$thread, 'from' => 1, 'to' => 1]))->assertOk()
            ->assertJsonPath('lines.0.change', 'same');
        $this->actingAs($this->purchasing)->getJson(route('negotiations.state', $thread))->assertOk()
            ->assertJsonPath('negotiation.permissions.note_internal', true)
            ->assertJsonPath('negotiation.permissions.accept', true)
            ->assertJsonPath('negotiation.permissions.counter', true)
            ->assertJsonCount(2, 'participants');

        $message = $chat->messages()->where('visibility', 'external')->firstOrFail();
        $message->attachments()->create([
            'file_name' => 'spec-sheet.pdf',
            'file_path' => 'private/spec-sheet.pdf',
            'file_type' => 'application/pdf',
            'uploaded_by' => $this->purchasing->id,
        ]);

        $attPayload = $this->actingAs($this->purchasing)
            ->getJson(route('conversations.attachments.index', $chat))
            ->assertOk()
            ->assertJsonCount(1, 'attachments')
            ->assertJsonPath('attachments.0.name', 'spec-sheet.pdf')
            ->json('attachments.0');

        $this->assertNotEmpty($attPayload['created_at']);
        $this->assertNotEmpty($attPayload['created_at_display']);
        $this->assertNotSame($attPayload['created_at'], $attPayload['created_at_display']);
    }
}
