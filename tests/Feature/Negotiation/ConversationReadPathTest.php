<?php

namespace Tests\Feature\Negotiation;

use App\Models\Conversation;
use App\Models\NotificationMute;
use App\Models\PurchaseRequisition;
use App\Models\Quotation;
use App\Services\NotificationPreferenceService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Procurement\ProcurementFixtures;
use Tests\TestCase;

class ConversationReadPathTest extends TestCase
{
    use ProcurementFixtures;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpProcurementActors();
    }

    public function test_latest_pages_130_messages_by_id_and_marks_only_the_returned_page(): void
    {
        $conversation = $this->createConversation();
        $ids = [];
        for ($index = 0; $index < 130; $index++) {
            $ids[] = $conversation->messages()->create([
                'sender_id' => $this->supplier->id,
                'body' => "Message {$index}",
                'created_at' => now()->subSeconds($index),
            ])->id;
        }

        $this->actingAs($this->purchasing);
        $receivedIds = [];
        $cursor = 0;
        foreach ([50, 50, 30] as $index => $pageSize) {
            $page = $this->getJson(route('conversations.messages.latest', [$conversation, 'after' => $cursor]))
                ->assertOk()
                ->assertJsonCount($pageSize, 'messages')
                ->assertJsonPath('has_more', $index < 2);

            $pageIds = array_column($page->json('messages'), 'id');
            $receivedIds = array_merge($receivedIds, $pageIds);
            $cursor = end($receivedIds);
            $this->assertSame(130 - count($receivedIds), $conversation->unreadCountFor($this->purchasing->id));
        }
        $this->assertSame($ids, $receivedIds);

        $this->getJson(route('conversations.messages.latest', [$conversation, 'after_id' => $ids[0], 'limit' => 0]))
            ->assertOk()
            ->assertJsonCount(1, 'messages')
            ->assertJsonPath('messages.0.id', $ids[1]);
        $this->getJson(route('conversations.messages.latest', [$conversation, 'limit' => 101]))
            ->assertOk()
            ->assertJsonCount(100, 'messages')
            ->assertJsonPath('has_more', true);
    }

    public function test_read_receipts_use_the_viewers_regional_time_format(): void
    {
        $conversation = $this->createConversation();
        $this->purchasing->preference()->create([
            'theme' => 'light',
            'density' => 'comfortable',
            'sidebar_state' => 'expanded',
            'page_size' => 25,
            'quick_access' => [],
            'timezone' => 'Asia/Jakarta',
            'time_format' => '12h',
        ]);
        $message = $conversation->messages()->create([
            'sender_id' => $this->purchasing->id,
            'body' => 'Read receipt',
        ]);
        $message->forceFill(['read_at' => '2026-11-06 07:35:00'])->save();

        $this->actingAs($this->purchasing)
            ->getJson(route('conversations.messages.latest', $conversation))
            ->assertOk()
            ->assertJsonPath('messages.0.read_at_display', 'Fri, 06 Nov 2026, 2:35 PM WIB')
            ->assertJsonPath('read_receipts.0.read_at_display', 'Fri, 06 Nov 2026, 2:35 PM WIB');
    }

    public function test_drawer_query_count_is_constant_and_mutes_are_read_once(): void
    {
        $muted = $this->createConversation();
        $this->createConversation();
        NotificationMute::create([
            'user_id' => $this->purchasing->id,
            'subject_type' => NotificationMute::TYPE_CONVERSATION,
            'subject_id' => $muted->id,
        ]);
        $this->actingAs($this->purchasing);

        $this->getJson(route('conversations.drawer.index'))->assertOk();
        $smallCount = $this->drawerQueryCount($muted, 2);
        for ($index = 0; $index < 18; $index++) {
            $this->createConversation();
        }
        $this->assertSame($smallCount, $this->drawerQueryCount($muted, 20));
    }

    public function test_purchasing_can_start_chat_from_an_all_unavailable_quotation(): void
    {
        $pr = $this->createRequisition();
        $quotation = $this->createQuotation($pr, status: Quotation::STATUS_ALL_UNAVAILABLE);
        $quotation->items()->update(['is_available' => false]);

        $response = $this->actingAs($this->purchasing)
            ->postJson(route('purchasing.conversations.start.pr', [$pr, $this->supplier]))
            ->assertOk()
            ->assertJsonPath('success', true);

        $this->assertSame(Conversation::sole()->getRouteKey(), $response->json('conversation_id'));
    }

    public function test_message_writers_lock_the_conversation_before_inserting_a_message(): void
    {
        $pr = $this->createRequisition();
        $quotation = $this->createQuotation($pr);
        $conversation = $this->createConversation($pr);
        $this->actingAs($this->purchasing);

        $writes = [
            fn () => $this->postJson(route('conversations.messages.store', $conversation), ['body' => 'Hello'])->assertOk(),
            fn () => $this->postJson(route('conversations.quick-action', $conversation), ['expected_offer_version' => 1, 'action' => 'request_validity_extension'])->assertOk(),
            fn () => $this->post(route('purchasing.quotations.request-revision', $quotation), ['expected_offer_version' => 1, 'revision_note' => 'Please revise.'])->assertSessionHas('success'),
        ];

        foreach ($writes as $write) {
            DB::enableQueryLog();
            try {
                $write();
                $queries = array_column(DB::getQueryLog(), 'query');
            } finally {
                DB::disableQueryLog();
                DB::flushQueryLog();
            }

            $lockIndex = collect($queries)->search(fn (string $query) => str_contains($query, 'from `conversations`') && str_contains($query, 'for update'));
            $insertIndex = collect($queries)->search(fn (string $query) => str_starts_with($query, 'insert into `messages`'));
            $this->assertIsInt($lockIndex);
            $this->assertIsInt($insertIndex);
            $this->assertLessThan($insertIndex, $lockIndex);
        }
    }

    public function test_latest_respects_mark_read_zero_and_explicit_read_endpoint_with_through(): void
    {
        $conversation = $this->createConversation();
        $first = $conversation->messages()->create([
            'sender_id' => $this->supplier->id,
            'body' => 'First message',
        ]);
        $second = $conversation->messages()->create([
            'sender_id' => $this->supplier->id,
            'body' => 'Second message',
        ]);

        $this->actingAs($this->purchasing)
            ->getJson(route('conversations.messages.latest', [$conversation, 'mark_read' => 0]))
            ->assertOk()
            ->assertJsonCount(2, 'messages');

        $this->assertNull($first->fresh()->read_at);
        $this->assertNull($second->fresh()->read_at);
        $this->assertNull(
            $conversation->participants()->where('user_id', $this->purchasing->id)->value('last_read_message_id'),
        );

        // Explicit read endpoint marks only up to `through`.
        $this->postJson(route('conversations.read', $conversation), ['through' => $first->id])
            ->assertOk()
            ->assertJsonPath('success', true);

        $this->assertNotNull($first->fresh()->read_at);
        $this->assertNull($second->fresh()->read_at);
        $this->assertSame(
            $first->id,
            (int) $conversation->participants()->where('user_id', $this->purchasing->id)->value('last_read_message_id'),
        );

        // Omitting mark_read preserves backward-compatible read acknowledgement.
        $this->getJson(route('conversations.messages.latest', [$conversation, 'after_id' => $first->id]))
            ->assertOk()
            ->assertJsonCount(1, 'messages');

        $this->assertNotNull($second->fresh()->read_at);
    }

    public function test_latest_supports_include_read_receipts_false_and_read_after_delta_cursor(): void
    {
        $conversation = $this->createConversation();
        $m1 = $conversation->messages()->create(['sender_id' => $this->purchasing->id, 'body' => 'M1']);
        $m2 = $conversation->messages()->create(['sender_id' => $this->purchasing->id, 'body' => 'M2']);
        $m3 = $conversation->messages()->create(['sender_id' => $this->purchasing->id, 'body' => 'M3']);

        $sameSecond = '2026-12-22 05:00:00';
        $m1->forceFill(['read_at' => $sameSecond])->save();
        $m2->forceFill(['read_at' => $sameSecond])->save();
        $m3->forceFill(['read_at' => '2026-12-22 05:00:05'])->save();

        $this->actingAs($this->purchasing);

        // Warm one-time middleware/preference caches before comparing per-poll query counts.
        $this->getJson(route('conversations.messages.latest', [
            $conversation,
            'after_id' => $m3->id,
            'include_read_receipts' => 0,
        ]))->assertOk();

        // include_read_receipts=0 skips the read receipts query and returns empty array + null cursor.
        DB::enableQueryLog();
        try {
            $withoutReceipts = $this->getJson(route('conversations.messages.latest', [
                $conversation,
                'after_id' => $m3->id,
                'include_read_receipts' => 0,
            ]))->assertOk()
                ->assertJsonPath('read_receipts', [])
                ->assertJsonPath('read_receipts_cursor', null);
            $queriesWithout = count(DB::getQueryLog());
        } finally {
            DB::disableQueryLog();
            DB::flushQueryLog();
        }
        $withoutReceipts->assertOk();

        DB::enableQueryLog();
        try {
            $withReceipts = $this->getJson(route('conversations.messages.latest', [
                $conversation,
                'after_id' => $m3->id,
            ]))->assertOk()
                ->assertJsonCount(3, 'read_receipts')
                ->assertJsonPath('read_receipts_cursor.id', $m3->id);
            $queriesWith = count(DB::getQueryLog());
        } finally {
            DB::disableQueryLog();
            DB::flushQueryLog();
        }
        $this->assertLessThan($queriesWith, $queriesWithout);
        $this->assertNotNull($withReceipts->json('read_receipts_cursor.read_at'));

        // Composite cursor tie-breaks same-second read_at by id > read_after_id.
        $delta = $this->getJson(route('conversations.messages.latest', [
            $conversation,
            'after_id' => $m3->id,
            'read_after' => '2026-12-22T05:00:00Z',
            'read_after_id' => $m1->id,
        ]))->assertOk();

        $this->assertEqualsCanonicalizing([$m2->id, $m3->id], array_column($delta->json('read_receipts'), 'id'));
        $this->assertSame($m3->id, $delta->json('read_receipts_cursor.id'));

        // Malformed read_after safely ignored without 500.
        $this->getJson(route('conversations.messages.latest', [
            $conversation,
            'after_id' => $m3->id,
            'read_after' => 'not-a-timestamp',
        ]))->assertOk()->assertJsonCount(3, 'read_receipts');
    }

    public function test_latest_endpoint_is_rate_limited_with_dedicated_poll_limiter(): void
    {
        $route = app('router')->getRoutes()->getByName('conversations.messages.latest');
        $this->assertNotNull($route);
        $this->assertContains('throttle:conversations.poll', $route->gatherMiddleware());
    }

    public function test_drawer_show_does_not_repeat_participant_policy_queries(): void
    {
        $pr = $this->createRequisition();
        $this->createQuotation($pr);
        $conversation = $this->createConversation($pr);
        $conversation->messages()->create([
            'sender_id' => $this->supplier->id,
            'body' => 'Check participant query count',
        ]);

        $this->actingAs($this->purchasing);
        $this->getJson(route('conversations.drawer.show', $conversation))->assertOk();

        DB::enableQueryLog();
        try {
            $response = $this->getJson(route('conversations.drawer.show', $conversation))->assertOk();
            $queries = array_column(DB::getQueryLog(), 'query');
        } finally {
            DB::disableQueryLog();
            DB::flushQueryLog();
        }

        $response->assertJsonPath('can_message', true);
        $participantSelects = array_filter(
            $queries,
            static fn (string $sql): bool => str_starts_with($sql, 'select * from `conversation_participants`') && ! str_contains($sql, 'for update'),
        );
        $this->assertLessThanOrEqual(1, count($participantSelects), 'Drawer show should reuse eager-loaded participants across policy checks.');
    }

    private function drawerQueryCount(Conversation $muted, int $count): int
    {
        app(NotificationPreferenceService::class)->forget($this->purchasing);
        DB::enableQueryLog();
        try {
            $response = $this->getJson(route('conversations.drawer.index'))->assertOk();
            $queries = array_column(DB::getQueryLog(), 'query');
        } finally {
            DB::disableQueryLog();
            DB::flushQueryLog();
        }

        $response->assertJsonCount($count, 'conversations');
        $mutedRows = collect($response->json('conversations'))->where('muted', true);
        $this->assertSame([$muted->getRouteKey()], $mutedRows->pluck('id')->all());
        $this->assertCount(1, array_filter($queries, fn (string $query) => str_contains($query, 'from `notification_mutes`')));

        return count($queries);
    }

    private function createConversation(?PurchaseRequisition $pr = null): Conversation
    {
        return Conversation::create([
            'conversable_type' => PurchaseRequisition::class,
            'conversable_id' => ($pr ?? $this->createRequisition())->id,
            'purchasing_user_id' => $this->purchasing->id,
            'supplier_user_id' => $this->supplier->id,
        ]);
    }
}
