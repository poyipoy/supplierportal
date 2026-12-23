<?php

namespace Tests\Feature\Negotiation;

use App\Models\Conversation;
use App\Models\PrItemAward;
use App\Services\Negotiation\OfferVersionRecorder;
use App\Support\BusinessTime;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Procurement\ProcurementFixtures;
use Tests\TestCase;

class ConversationGridTest extends TestCase
{
    use OpensNegotiationThreads, ProcurementFixtures, RefreshDatabase;

    public function test_grid_query_count_is_constant_as_rows_grow(): void
    {
        config(['negotiation.workspace_enabled' => true]);
        $this->setUpProcurementActors();
        $this->actingAs($this->purchasing);
        $counts = [];
        for ($i = 1; $i <= 50; $i++) {
            $pr = $this->createRequisition();
            $quotation = $this->createQuotation($pr);
            $chat = Conversation::create([
                'conversable_type' => $pr->getMorphClass(), 'conversable_id' => $pr->id,
                'purchasing_user_id' => $this->purchasing->id, 'supplier_user_id' => $this->supplier->id,
            ]);
            $thread = app(OfferVersionRecorder::class)->baselineForLockedQuotation($quotation);
            $thread->forceFill(['turn_started_at' => now()->subDays(3)])->save();
            if (! in_array($i, [5, 50], true)) {
                continue;
            }
            $url = route('purchasing.conversations.grid-data', ['per_page' => 50]);
            $this->getJson($url)->assertOk();
            $db = DB::connection();
            $db->flushQueryLog();
            $db->enableQueryLog();
            $this->getJson($url)->assertOk()->assertJsonCount($i, 'data');
            $counts[] = count($db->getQueryLog());
            $db->disableQueryLog();
        }
        $this->assertSame($counts[0], $counts[1]);
    }

    public function test_grid_reports_the_effective_status_and_current_offer_to_both_parties(): void
    {
        config(['negotiation.workspace_enabled' => true]);
        ['thread' => $thread] = $this->openThread();
        $thread->update(['validity_until' => BusinessTime::today()->subDay()]);
        foreach ([$this->purchasing, $this->supplier] as $actor) {
            $this->actingAs($actor)->getJson(route($actor->role.'.conversations.grid-data'))
                ->assertOk()->assertJsonPath('data.0.cells.negotiation_status.raw', 'EXPIRED')
                ->assertJsonPath('data.0.cells.turn.raw', 'BUYER')
                ->assertJsonPath('data.0.cells.offer_version.raw', '1')
                ->assertJsonPath('data.0.cells.total_amount.raw', '150.0000')
                ->assertJsonMissingPath('data.0.cells.approver');
        }
    }

    public function test_expired_approval_turn_matches_workspace_and_supplier_never_sees_approver(): void
    {
        config(['negotiation.workspace_enabled' => true]);
        ['thread' => $thread] = $this->openThread();
        $thread->forceFill(['status' => 'PENDING_APPROVAL', 'turn' => 'APPROVER', 'validity_until' => BusinessTime::today()->addDay()])->save();
        $this->actingAs($this->purchasing)->getJson(route('purchasing.conversations.grid-data'))
            ->assertOk()->assertJsonPath('data.0.cells.turn.raw', 'APPROVER');
        $this->actingAs($this->supplier)->getJson(route('supplier.conversations.grid-data'))
            ->assertOk()->assertJsonPath('data.0.cells.turn.raw', 'BUYER');
        $thread->update(['validity_until' => BusinessTime::today()->subDay()]);
        $this->actingAs($this->purchasing)->getJson(route('purchasing.conversations.grid-data'))
            ->assertOk()->assertJsonPath('data.0.cells.negotiation_status.raw', 'EXPIRED')->assertJsonPath('data.0.cells.turn.raw', 'BUYER');
    }

    public function test_awarded_quotation_drops_out_of_my_turn_priority_and_threads_without_a_chat_are_ignored(): void
    {
        config(['negotiation.workspace_enabled' => true]);
        ['thread' => $open, 'conversation' => $openChat] = $this->openThread();
        $open->update(['validity_until' => BusinessTime::today()->addDays(9)]);
        $pr = $this->createRequisition();
        $quotation = $this->createQuotation($pr);
        $awardedChat = Conversation::create([
            'conversable_type' => $pr->getMorphClass(), 'conversable_id' => $pr->id,
            'purchasing_user_id' => $this->purchasing->id, 'supplier_user_id' => $this->supplier->id,
        ]);
        app(OfferVersionRecorder::class)->baselineForLockedQuotation($quotation)
            ->update(['validity_until' => BusinessTime::today()->addDays(2)]);
        $orphan = app(OfferVersionRecorder::class)->baselineForLockedQuotation($this->createQuotation($this->createRequisition()));
        $this->assertNull($orphan->conversation_id);

        $url = route('purchasing.conversations.grid-data');
        $this->actingAs($this->purchasing)->getJson($url)->assertOk()->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.id', $awardedChat->getRouteKey());

        $item = $quotation->items()->first();
        PrItemAward::create([
            'pr_id' => $pr->id, 'pr_item_id' => $item->pr_item_id, 'quotation_id' => $quotation->id,
            'quotation_item_id' => $item->id, 'supplier_id' => $this->supplier->id,
            'awarded_by' => $this->purchasing->id, 'awarded_at' => now(),
        ]);
        $this->getJson($url)->assertOk()->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.id', $openChat->getRouteKey())
            ->assertJsonPath('data.1.id', $awardedChat->getRouteKey());
    }

    public function test_grid_filters_effective_status_and_turn_and_preserves_legacy_columns(): void
    {
        config(['negotiation.workspace_enabled' => true]);
        ['thread' => $thread, 'conversation' => $chat] = $this->openThread();
        $thread->update(['validity_until' => BusinessTime::today()->subDay()]);
        $pr = $this->createRequisition();
        $quotation = $this->createQuotation($pr);
        $other = Conversation::create([
            'conversable_type' => $pr->getMorphClass(), 'conversable_id' => $pr->id,
            'purchasing_user_id' => $this->purchasing->id, 'supplier_user_id' => $this->supplier->id,
        ]);
        app(OfferVersionRecorder::class)->baselineForLockedQuotation($quotation)->update([
            'validity_until' => BusinessTime::today()->addDays(3),
        ]);
        $this->actingAs($this->purchasing)->getJson(route('purchasing.conversations.grid-data', [
            'filters' => ['negotiation_status' => ['op' => 'eq', 'val' => 'EXPIRED'], 'turn' => ['op' => 'eq', 'val' => 'BUYER']],
        ]))->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $chat->getRouteKey());
        $this->getJson(route('purchasing.conversations.grid-data', [
            'sort' => [['col' => 'response_due_date', 'dir' => 'desc']],
        ]))->assertOk()->assertJsonPath('data.0.id', $other->getRouteKey());
        config(['negotiation.workspace_enabled' => false]);
        $this->getJson(route('purchasing.conversations.grid-data'))->assertOk()->assertJsonMissingPath('data.0.cells.negotiation_status');
    }
}
