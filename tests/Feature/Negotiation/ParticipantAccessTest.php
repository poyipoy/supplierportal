<?php

namespace Tests\Feature\Negotiation;

use App\Events\NegotiationSignal;
use App\Models\Conversation;
use App\Models\PurchaseRequisition;
use App\Models\User;
use App\Policies\ConversationPolicy;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use Tests\Feature\Procurement\ProcurementFixtures;
use Tests\TestCase;

class ParticipantAccessTest extends TestCase
{
    use ProcurementFixtures, RefreshDatabase;

    public function test_new_conversation_has_owners_and_revocation_blocks_access(): void
    {
        $this->setUpProcurementActors();
        $pr = $this->createRequisition();
        $chat = Conversation::create([
            'conversable_type' => PurchaseRequisition::class,
            'conversable_id' => $pr->id,
            'purchasing_user_id' => $this->purchasing->id,
            'supplier_user_id' => $this->supplier->id,
        ]);
        $this->assertDatabaseHas('conversation_participants', ['conversation_id' => $chat->id, 'user_id' => $this->supplier->id, 'side' => 'SUPPLIER']);
        $other = User::factory()->create(['role' => 'purchasing']);
        $this->actingAs($other)->getJson(route('conversations.drawer.show', $chat))->assertForbidden();
        DB::table('conversation_participants')->insert([
            'conversation_id' => $chat->id, 'user_id' => $other->id, 'side' => 'BUYER', 'role' => 'AUDITOR',
        ]);
        $this->getJson(route('conversations.drawer.show', $chat))->assertOk();
        $this->postJson(route('conversations.messages.store', $chat), ['body' => 'Forbidden'])->assertForbidden();
        $other->forceFill(['role' => 'qc'])->save();
        $this->assertFalse(app(ConversationPolicy::class)->view($other, $chat));
        $other->forceFill(['role' => 'purchasing'])->save();
        DB::table('conversation_participants')->where('conversation_id', $chat->id)->where('user_id', $other->id)->update(['removed_at' => now()]);
        $this->getJson(route('conversations.drawer.show', $chat))->assertForbidden();
    }

    public function test_supplier_starts_primary_conversation_and_another_buyer_joins_it(): void
    {
        $this->setUpProcurementActors();
        $pr = $this->createRequisition();
        $quotation = $this->createQuotation($pr);
        $url = route('supplier.conversations.start', $quotation);
        $id = $this->actingAs($this->supplier)->postJson($url)->assertOk()->json('conversation_id');
        $this->postJson($url)->assertOk()->assertJsonPath('conversation_id', $id);
        $chat = Conversation::sole();
        $buyer = User::factory()->create(['role' => 'purchasing']);
        $this->actingAs($buyer)->postJson(route('purchasing.conversations.start.pr', [$pr, $this->supplier]))
            ->assertOk()->assertJsonPath('conversation_id', $id);
        $participant = $chat->participants()->where('user_id', $buyer->id)->sole();
        $this->assertSame('COLLABORATOR', $participant->role);
        $this->assertFalse($participant->can_decide);
        $chat->messages()->create(['sender_id' => $this->supplier->id, 'body' => 'Unread for both']);
        $chat->markVisibleRead($buyer);
        $this->assertSame(0, $chat->unreadCountFor($buyer->id));
        $this->assertGreaterThan(0, $chat->unreadCountFor($this->purchasing->id));
        $this->postJson(route('conversations.quick-action', $chat), [
            'action' => 'accept_quotation', 'expected_offer_version' => 1,
        ])->assertForbidden();
        config(['negotiation.workspace_enabled' => true]);
        $thread = $quotation->negotiationThread()->sole();
        $this->withHeader('Idempotency-Key', (string) Str::uuid())
            ->postJson(route('negotiations.decisions.store', $thread), ['decision' => 'accept', 'expected_offer_version' => 1])->assertForbidden();
        $this->postJson(route('purchasing.quotations.accept', $quotation), ['expected_offer_version' => 1])->assertForbidden();
        $this->actingAs($this->purchasing)->deleteJson(route('conversations.participants.destroy', [$chat, $participant]))->assertOk();
        $this->actingAs($buyer)->getJson(route('conversations.drawer.show', $chat))->assertForbidden();
        $this->postJson(route('conversations.participants.store', $chat))->assertForbidden();
        $this->assertDatabaseCount('conversations', 1);
    }

    public function test_add_update_and_remove_participant_return_fresh_participants_and_signal_buyers_only(): void
    {
        config([
            'queue.default' => 'sync',
            'negotiation.workspace_enabled' => true,
            'negotiation.realtime_signal_enabled' => true,
            'negotiation.audit.key' => 'synthetic-participant-test-key-0123456789',
            'negotiation.audit.key_id' => 'test-participant-v1',
        ]);
        Event::fake([NegotiationSignal::class]);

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

        $collab = User::factory()->create(['role' => 'purchasing', 'is_active' => true, 'account_status' => User::ACCOUNT_STATUS_ACTIVE]);
        $observer = User::factory()->create(['role' => 'purchasing', 'is_active' => true, 'account_status' => User::ACCOUNT_STATUS_ACTIVE]);

        // Add observer first so we can verify buyer-only update signal delivery.
        $this->actingAs($this->purchasing)
            ->postJson(route('conversations.participants.store', $chat), ['user_id' => $observer->id, 'role' => 'AUDITOR', 'can_decide' => false])
            ->assertOk()
            ->assertJsonCount(3, 'participants');

        $addResp = $this->postJson(route('conversations.participants.store', $chat), [
            'user_id' => $collab->id,
            'role' => 'COLLABORATOR',
            'can_decide' => false,
        ])->assertOk()
            ->assertJsonCount(4, 'participants');

        $collabId = $addResp->json('participant_id');
        $addedRow = collect($addResp->json('participants'))->firstWhere('id', $collabId);
        $this->assertNotNull($addedRow);
        $this->assertSame('COLLABORATOR', $addedRow['role']);
        $this->assertFalse($addedRow['can_decide']);
        $this->assertNotEmpty($addedRow['joined_at_display']);

        $supplierNotifBefore = $this->supplier->notifications()->count();
        $observerNotifBefore = $observer->notifications()->count();
        Event::fake([NegotiationSignal::class]);
        $updateResp = $this->postJson(route('conversations.participants.store', $chat), [
            'user_id' => $collab->id,
            'role' => 'COLLABORATOR',
            'can_decide' => true,
        ])->assertOk()
            ->assertJsonCount(4, 'participants');

        $updatedRow = collect($updateResp->json('participants'))->firstWhere('id', $collabId);
        $this->assertTrue($updatedRow['can_decide']);

        Event::assertDispatched(NegotiationSignal::class, fn (NegotiationSignal $s): bool => $s->recipientUserId === $observer->id && $s->lastMessageId === null);
        Event::assertDispatched(NegotiationSignal::class, fn (NegotiationSignal $s): bool => $s->recipientUserId === $collab->id && $s->lastMessageId === null);
        Event::assertNotDispatched(NegotiationSignal::class, fn (NegotiationSignal $s): bool => $s->recipientUserId === $this->supplier->id);
        $this->assertSame($supplierNotifBefore, $this->supplier->notifications()->count());
        $this->assertSame($observerNotifBefore, $observer->notifications()->count());

        $participantModel = $chat->participants()->where('user_id', $collab->id)->sole();
        $this->deleteJson(route('conversations.participants.destroy', [$chat, $participantModel]))
            ->assertOk()
            ->assertJsonCount(3, 'participants');

        $thread = $quotation->negotiationThread()->sole();
        $stateParticipants = $this->getJson(route('negotiations.state', $thread))->assertOk()->json('participants');
        $this->assertCount(3, $stateParticipants);
        $this->assertNotEmpty($stateParticipants[0]['joined_at_display']);
    }
}
