<?php

namespace Tests\Feature\Negotiation;

use App\Models\Conversation;
use App\Models\PurchaseRequisition;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\Feature\Procurement\ProcurementFixtures;
use Tests\TestCase;

class InternalNoteIsolationTest extends TestCase
{
    use ProcurementFixtures, RefreshDatabase;

    public function test_internal_notes_never_enter_supplier_chat_surfaces(): void
    {
        $this->setUpProcurementActors();
        $pr = $this->createRequisition();
        $this->createQuotation($pr);
        $chat = Conversation::create([
            'conversable_type' => PurchaseRequisition::class,
            'conversable_id' => $pr->id,
            'purchasing_user_id' => $this->purchasing->id,
            'supplier_user_id' => $this->supplier->id,
        ]);
        $this->actingAs($this->purchasing)->postJson(route('conversations.messages.store', $chat), ['body' => 'Visible offer'])->assertOk();
        $chat->refresh();
        $this->actingAs($this->purchasing)->postJson(route('conversations.messages.store', $chat), [
            'body' => 'unique-internal-note-marker',
            'visibility' => 'internal',
        ])->assertOk();
        $this->assertDatabaseHas('messages', ['body' => 'unique-internal-note-marker', 'visibility' => 'internal']);
        $this->assertSame($chat->status, $chat->fresh()->status);
        $this->actingAs($this->supplier);
        $this->getJson(route('conversations.unread-count'))->assertOk()->assertJsonPath('count', 1);
        $this->getJson(route('supplier.conversations.grid-data', ['search' => 'unique-internal-note-marker']))
            ->assertOk()->assertJsonCount(0, 'data');
        foreach ([
            route('supplier.conversations.show', $chat),
            route('conversations.drawer.show', $chat),
            route('conversations.drawer.index'),
            route('conversations.messages.latest', $chat),
            route('conversations.messages.older', [$chat, 'before' => PHP_INT_MAX]),
            route('supplier.conversations.grid-data'),
            route('notifications.summary'),
        ] as $url) {
            $this->get($url)->assertOk()->assertDontSee('unique-internal-note-marker');
        }
        $this->postJson(route('conversations.messages.store', $chat), ['body' => 'Invalid internal', 'visibility' => 'internal'])->assertForbidden();
        $this->assertDatabaseMissing('messages', ['body' => 'Invalid internal']);
    }

    public function test_message_endpoint_enqueues_relay_once_for_a_retried_client_id(): void
    {
        $this->setUpProcurementActors();
        $pr = $this->createRequisition();
        $chat = Conversation::create([
            'conversable_type' => PurchaseRequisition::class,
            'conversable_id' => $pr->id,
            'purchasing_user_id' => $this->purchasing->id,
            'supplier_user_id' => $this->supplier->id,
        ]);
        config(['queue.default' => 'database', 'queue.connections.database.after_commit' => false]);
        $payload = ['body' => 'One private note', 'visibility' => 'internal', 'client_message_id' => (string) Str::uuid()];
        $url = route('conversations.messages.store', $chat);
        $this->actingAs($this->purchasing)->postJson($url, $payload)->assertOk();
        $this->postJson($url, $payload)->assertOk();
        $this->assertDatabaseCount('messages', 1);
        $this->assertDatabaseCount('jobs', 1);
        $this->assertDatabaseCount('notifications', 0);
    }
}
