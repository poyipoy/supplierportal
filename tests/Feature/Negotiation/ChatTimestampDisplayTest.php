<?php

namespace Tests\Feature\Negotiation;

use App\Models\Conversation;
use App\Models\ConversationParticipant;
use App\Models\PurchaseRequisition;
use App\Support\Negotiation\NegotiationPresenter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Procurement\ProcurementFixtures;
use Tests\TestCase;

class ChatTimestampDisplayTest extends TestCase
{
    use ProcurementFixtures;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpProcurementActors();
    }

    public static function locales(): array
    {
        return [
            'English' => [
                'en',
                'Fri, 25 Dec 2026, 14:30 WIB',
                'Fri, 25 Dec 2026, 14:35 WIB',
                'Today, Friday, 25 Dec 2026',
                'Yesterday, Thursday, 24 Dec 2026',
                'Read Fri, 25 Dec 2026, 14:35 WIB',
            ],
            'Indonesian' => [
                'id',
                'Jum, 25 Des 2026, 14:30 WIB',
                'Jum, 25 Des 2026, 14:35 WIB',
                'Hari Ini, Jumat, 25 Des 2026',
                'Kemarin, Kamis, 24 Des 2026',
                'Dibaca Jum, 25 Des 2026, 14:35 WIB',
            ],
        ];
    }

    #[DataProvider('locales')]
    public function test_drawer_and_polling_endpoints_return_weekday_date_year_time_and_zone(
        string $locale,
        string $expectedMsgTime,
        string $expectedReadTime,
        string $expectedTodayLabel,
        string $expectedYesterdayLabel,
    ): void {
        app()->setLocale($locale);
        $this->travelTo(Carbon::parse('2026-12-25 15:00:00', 'Asia/Jakarta'));

        $conversation = $this->createConversationFixture();
        $older = $this->seedMessage($conversation, $this->supplier->id, 'Yesterday message', '2026-12-24 09:00:00');
        $latest = $this->seedMessage($conversation, $this->supplier->id, 'Today message', '2026-12-25 14:30:00', '2026-12-25 14:35:00');
        $this->setUserLocale($this->supplier, $locale);

        $index = $this->actingAs($this->supplier)
            ->getJson(route('conversations.drawer.index'))
            ->assertOk();

        $this->assertSame($expectedMsgTime, $index->json('conversations.0.latest_time_display'));
        $this->assertNotEmpty($index->json('conversations.0.latest_time_relative'));
        $this->assertStringStartsWith($expectedMsgTime.' · ', (string) $index->json('conversations.0.latest_time'));

        $show = $this->actingAs($this->supplier)
            ->getJson(route('conversations.drawer.show', $conversation))
            ->assertOk();

        $this->assertSame('2026-12-24', $show->json('messages.0.business_date'));
        $this->assertSame($expectedYesterdayLabel, $show->json('messages.0.business_date_label'));
        $this->assertSame('2026-12-25', $show->json('messages.1.business_date'));
        $this->assertSame($expectedTodayLabel, $show->json('messages.1.business_date_label'));
        $this->assertSame($expectedMsgTime, $show->json('messages.1.time'));
        $this->assertSame($expectedReadTime, $show->json('messages.1.read_at_display'));

        $latestResp = $this->actingAs($this->supplier)
            ->getJson(route('conversations.messages.latest', [$conversation, 'after' => $older->id]))
            ->assertOk();

        $this->assertSame($expectedMsgTime, $latestResp->json('messages.0.time'));
        $this->assertSame($expectedTodayLabel, $latestResp->json('messages.0.business_date_label'));
        $this->assertSame($expectedReadTime, $latestResp->json('read_receipts.0.read_at_display'));

        $olderResp = $this->actingAs($this->supplier)
            ->getJson(route('conversations.messages.older', [$conversation, 'before' => $latest->id]))
            ->assertOk();

        $this->assertSame('2026-12-24', $olderResp->json('messages.0.business_date'));
        $this->assertSame($expectedYesterdayLabel, $olderResp->json('messages.0.business_date_label'));

        $stored = $this->actingAs($this->supplier)
            ->postJson(route('conversations.messages.store', $conversation), ['body' => 'New follow up'])
            ->assertOk();

        $this->assertSame('2026-12-25', $stored->json('message.business_date'));
        $this->assertSame($expectedTodayLabel, $stored->json('message.business_date_label'));
        $this->assertStringContainsString('2026', (string) $stored->json('message.time'));
        $this->assertStringContainsString('WIB', (string) $stored->json('message.time'));
    }

    public function test_import_supplier_timezone_rolls_over_day_divider_and_timestamp_consistently(): void
    {
        $this->travelTo(Carbon::parse('2026-12-25T17:00:00Z')); // 26 Dec 00:00 WIB, 26 Dec 01:00 UTC+08:00
        $conversation = $this->createConversationFixture();
        $this->seedMessage($conversation, $this->purchasing->id, 'Midnight test', '2026-12-25T16:30:00Z', null, true);

        $this->supplier->preference()->create([
            ...config('user_preferences.defaults'),
            'locale' => 'en',
            'timezone' => 'Asia/Jakarta',
            'country_code' => 'CN',
            'import_timezone' => null,
            'date_format' => 'human',
            'time_format' => '24h',
        ]);
        $this->purchasing->preference()->create([
            ...config('user_preferences.defaults'),
            'locale' => 'en',
            'timezone' => 'Asia/Jakarta',
            'date_format' => 'human',
            'time_format' => '24h',
        ]);

        // Buyer in Asia/Jakarta sees Friday 25 Dec 2026 23:30 WIB
        $this->app->forgetScopedInstances();
        $buyerJson = $this->actingAs($this->purchasing)
            ->getJson(route('conversations.drawer.show', $conversation))
            ->assertOk();
        $this->assertSame('2026-12-25', $buyerJson->json('messages.0.business_date'));
        $this->assertSame('Yesterday, Friday, 25 Dec 2026', $buyerJson->json('messages.0.business_date_label'));
        $this->assertSame('Fri, 25 Dec 2026, 23:30 WIB', $buyerJson->json('messages.0.time'));

        // Import Supplier in Asia/Shanghai sees Saturday 26 Dec 2026 00:30 UTC+08:00
        $this->app->forgetScopedInstances();
        $supplierJson = $this->actingAs($this->supplier)
            ->withSession(['supplier_context' => 'import'])
            ->getJson(route('conversations.drawer.show', $conversation))
            ->assertOk();
        $this->assertSame('2026-12-26', $supplierJson->json('messages.0.business_date'));
        $this->assertSame('Today, Saturday, 26 Dec 2026', $supplierJson->json('messages.0.business_date_label'));
        $this->assertSame('Sat, 26 Dec 2026, 00:30 UTC+08:00', $supplierJson->json('messages.0.time'));
    }

    #[DataProvider('locales')]
    public function test_legacy_full_page_chat_renders_date_dividers_message_timestamps_and_read_tooltips(
        string $locale,
        string $expectedMsgTime,
        string $expectedReadTime,
        string $expectedTodayLabel,
        string $expectedYesterdayLabel,
        string $expectedReadTooltip,
    ): void {
        config(['negotiation.workspace_enabled' => false]);
        app()->setLocale($locale);
        $this->setUserLocale($this->purchasing, $locale);
        $this->travelTo(Carbon::parse('2026-12-25 15:00:00', 'Asia/Jakarta'));

        $conversation = $this->createConversationFixture();
        $this->seedMessage($conversation, $this->supplier->id, 'Yesterday inquiry', '2026-12-24 09:00:00');
        $this->seedMessage($conversation, $this->purchasing->id, 'Today reply', '2026-12-25 14:30:00', '2026-12-25 14:35:00');

        $html = $this->actingAs($this->purchasing)
            ->get(route('purchasing.conversations.show', $conversation))
            ->assertOk()
            ->getContent();

        $this->assertStringContainsString('data-chat-date="2026-12-24" role="group" aria-label="'.$expectedYesterdayLabel.'"', $html);
        $this->assertStringContainsString('data-chat-date="2026-12-25" role="group" aria-label="'.$expectedTodayLabel.'"', $html);
        $this->assertStringNotContainsString('class="chat-date-divider" role="separator"', $html);
        $this->assertStringContainsString('<time datetime="2026-12-24">'.$expectedYesterdayLabel.'</time>', $html);
        $this->assertStringContainsString('<time datetime="2026-12-25">'.$expectedTodayLabel.'</time>', $html);
        $this->assertStringContainsString($expectedMsgTime, $html);
        $this->assertStringContainsString('title="'.$expectedReadTooltip.'"', $html);
    }

    #[DataProvider('locales')]
    public function test_negotiation_workspace_renders_full_weekday_dividers_and_message_timestamps(
        string $locale,
        string $expectedMsgTime,
        string $expectedReadTime,
        string $expectedTodayLabel,
        string $expectedYesterdayLabel,
    ): void {
        config(['negotiation.workspace_enabled' => true]);
        app()->setLocale($locale);
        $this->setUserLocale($this->purchasing, $locale);
        $this->travelTo(Carbon::parse('2026-12-25 15:00:00', 'Asia/Jakarta'));

        [$conversation, $thread] = $this->createNegotiationFixture();
        $older = $this->seedMessage($conversation, $this->supplier->id, 'Older offer message', '2026-12-24 09:00:00');
        $today = $this->seedMessage($conversation, $this->purchasing->id, 'Today counter note', '2026-12-25 14:30:00');

        $this->actingAs($this->purchasing);
        $html = view('conversations.workspace', [
            'conversation' => $conversation->fresh(['conversable', 'participants.user', 'latestMessage']),
            'viewer' => $this->purchasing,
            'negotiationThread' => $thread,
            'negotiationState' => NegotiationPresenter::state($thread, $this->purchasing),
            'messages' => collect([$older, $today]),
            'chatContext' => [
                'type' => 'PR',
                'title' => $thread->quotation->purchaseRequisition->pr_number,
                'subtitle' => $this->supplier->name,
                'url' => null,
                'fields' => [],
            ],
            'quickActions' => [],
            'messageTemplates' => [],
            'hasMoreMessages' => false,
        ])->render();

        $this->assertStringContainsString('<time datetime="2026-12-24">'.$expectedYesterdayLabel.'</time>', $html);
        $this->assertStringContainsString('<time datetime="2026-12-25">'.$expectedTodayLabel.'</time>', $html);
        $this->assertStringContainsString($expectedMsgTime, $html);
        $this->assertStringContainsString('class="neg-msg-card__time ui-tabular-nums"', $html);
    }

    private function setUserLocale($user, string $locale): void
    {
        $user->preference()->updateOrCreate(
            ['user_id' => $user->id],
            [...config('user_preferences.defaults'), 'locale' => $locale],
        );
        $this->app->forgetScopedInstances();
    }

    private function createConversationFixture(): Conversation
    {
        $pr = $this->createRequisition();
        $this->createQuotation($pr);

        return Conversation::create([
            'conversable_type' => PurchaseRequisition::class,
            'conversable_id' => $pr->id,
            'purchasing_user_id' => $this->purchasing->id,
            'supplier_user_id' => $this->supplier->id,
            'status' => Conversation::STATUS_OPEN,
        ]);
    }

    private function createNegotiationFixture(): array
    {
        $pr = $this->createRequisition();
        $quotation = $this->createQuotation($pr);
        $conversation = Conversation::create([
            'conversable_type' => PurchaseRequisition::class,
            'conversable_id' => $pr->id,
            'purchasing_user_id' => $this->purchasing->id,
            'supplier_user_id' => $this->supplier->id,
            'status' => Conversation::STATUS_OPEN,
        ]);
        $this->artisan('negotiations:baseline', ['--execute' => true])->assertSuccessful();
        $thread = $quotation->negotiationThread()->sole();
        ConversationParticipant::firstOrCreate(
            ['conversation_id' => $conversation->id, 'user_id' => $this->purchasing->id],
            ['side' => 'BUYER', 'role' => 'OWNER', 'can_decide' => true, 'joined_at' => now()],
        );
        ConversationParticipant::firstOrCreate(
            ['conversation_id' => $conversation->id, 'user_id' => $this->supplier->id],
            ['side' => 'SUPPLIER', 'role' => 'OWNER', 'can_decide' => false, 'joined_at' => now()],
        );

        return [$conversation->fresh(), $thread->fresh(['quotation.purchaseRequisition', 'versions.lines'])];
    }

    private function seedMessage(
        Conversation $conversation,
        int $senderId,
        string $body,
        string $createdAt,
        ?string $readAt = null,
        bool $isUtc = false,
    ) {
        $message = $conversation->messages()->create([
            'sender_id' => $senderId,
            'body' => $body,
            'type' => 'text',
            'visibility' => 'external',
        ]);
        $created = $isUtc
            ? Carbon::parse($createdAt)->utc()
            : Carbon::parse($createdAt, 'Asia/Jakarta')->utc();
        $read = $readAt === null
            ? null
            : ($isUtc ? Carbon::parse($readAt)->utc() : Carbon::parse($readAt, 'Asia/Jakarta')->utc());
        $message->forceFill([
            'created_at' => $created,
            'read_at' => $read,
        ])->save();

        return $message->fresh(['sender', 'attachments']);
    }
}
