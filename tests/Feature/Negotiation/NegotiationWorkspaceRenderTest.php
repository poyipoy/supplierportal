<?php

namespace Tests\Feature\Negotiation;

use App\Enums\NegotiationStatus;
use App\Models\Conversation;
use App\Models\ConversationParticipant;
use App\Models\NegotiationThread;
use App\Models\PurchaseOrder;
use App\Models\PurchaseRequisition;
use App\Models\Quotation;
use App\Support\Negotiation\NegotiationPresenter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Procurement\ProcurementFixtures;
use Tests\TestCase;

class NegotiationWorkspaceRenderTest extends TestCase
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
            'English' => ['en'],
            'Indonesian' => ['id'],
        ];
    }

    public function test_flag_off_preserves_legacy_conversation_show_view(): void
    {
        config(['negotiation.workspace_enabled' => false]);
        [$conversation] = $this->createNegotiationFixture();

        $buyerHtml = $this->actingAs($this->purchasing)
            ->get(route('purchasing.conversations.show', $conversation))
            ->assertOk()
            ->getContent();

        $this->assertStringContainsString('chat-fullpage-shell', $buyerHtml);
        $this->assertStringNotContainsString('data-negotiation-workspace', $buyerHtml);

        $supplierHtml = $this->actingAs($this->supplier)
            ->withSession(['supplier_context' => 'import'])
            ->get(route('supplier.conversations.show', $conversation))
            ->assertOk()
            ->getContent();

        $this->assertStringContainsString('chat-fullpage-shell', $supplierHtml);
        $this->assertStringNotContainsString('data-negotiation-workspace', $supplierHtml);
    }

    #[DataProvider('locales')]
    public function test_buyer_workspace_renders_header_tabs_business_date_groups_states_and_mounts(string $locale): void
    {
        app()->setLocale($locale);
        config(['negotiation.workspace_enabled' => true]);
        [$conversation, $thread, $quotation] = $this->createNegotiationFixture();

        $this->travelTo(Carbon::parse('2026-12-18 10:00:00', 'Asia/Jakarta'));

        // Older day group + today group (also includes internal buyer note)
        $olderExternal = $conversation->messages()->create([
            'sender_id' => $this->supplier->id,
            'body' => 'Submitted initial offer yesterday.',
            'type' => 'text',
            'visibility' => 'external',
        ]);
        $olderExternal->forceFill([
            'created_at' => Carbon::parse('2026-12-17 09:00:00', 'Asia/Jakarta')->utc(),
        ])->save();
        $todayInternal = $conversation->messages()->create([
            'sender_id' => $this->purchasing->id,
            'body' => 'INTERNAL-BUYER-MARGIN-NOTE',
            'type' => 'text',
            'visibility' => 'internal',
            'created_at' => Carbon::parse('2026-12-18 08:30:00', 'Asia/Jakarta')->utc(),
        ]);
        $todayExternal = $conversation->messages()->create([
            'sender_id' => $this->supplier->id,
            'body' => 'Confirming today delivery lead time.',
            'type' => 'text',
            'visibility' => 'external',
            'created_at' => Carbon::parse('2026-12-18 09:15:00', 'Asia/Jakarta')->utc(),
        ]);

        $this->actingAs($this->purchasing);
        $state = NegotiationPresenter::state($thread, $this->purchasing);

        $html = view('conversations.workspace', [
            'conversation' => $conversation->fresh(['conversable', 'participants.user', 'latestMessage']),
            'viewer' => $this->purchasing,
            'negotiationThread' => $thread,
            'negotiationState' => $state,
            'messages' => collect([$olderExternal, $todayInternal, $todayExternal]),
            'chatContext' => [
                'type' => 'PR',
                'title' => $quotation->purchaseRequisition->pr_number,
                'subtitle' => $this->supplier->name,
                'url' => null,
                'fields' => [],
            ],
            'quickActions' => [],
            'messageTemplates' => [],
            'hasMoreMessages' => false,
        ])->render();

        $this->assertSame(1, preg_match_all('/<h1\b/i', $html), 'Workspace must contain exactly one H1.');
        $this->assertStringContainsString('data-record-workspace', $html);
        $this->assertStringContainsString('data-negotiation-workspace', $html);
        $this->assertStringContainsString('role="log"', $html);
        $this->assertStringContainsString('<ol', $html);
        $this->assertStringContainsString('data-negotiation-scroll-anchor', $html);
        $this->assertStringContainsString('data-negotiation-new-indicator', $html);
        $this->assertStringContainsString('data-negotiation-actions-mount', $html);
        $this->assertStringContainsString('data-negotiation-comparison-mount', $html);
        $this->assertStringContainsString('data-negotiation-composer-mount', $html);
        $this->assertStringContainsString('data-negotiation-search-mount', $html);
        $this->assertStringContainsString('data-negotiation-attachments-mount', $html);
        $this->assertStringContainsString('data-negotiation-participants-mount', $html);
        $this->assertStringContainsString('data-negotiation-drawer-mount', $html);
        $this->assertStringContainsString('data-business-date="2026-12-17"', $html);
        $this->assertStringContainsString('data-business-date="2026-12-18"', $html);
        $this->assertSame(1, substr_count($html, 'neg-timeline-group--deferred'), 'Only older off-screen day groups defer content-visibility; latest day group stays eager.');
        $this->assertStringContainsString('data-negotiation-channel-switch', $html);
        $this->assertStringContainsString('INTERNAL-BUYER-MARGIN-NOTE', $html);
        $this->assertStringContainsString('data-negotiation-empty-state', $html);
        $this->assertStringContainsString('data-negotiation-loading', $html);
        $this->assertStringContainsString('data-negotiation-error-state', $html);
    }

    #[DataProvider('locales')]
    public function test_supplier_workspace_excludes_participants_internal_composer_and_internal_notes(string $locale): void
    {
        app()->setLocale($locale);
        config(['negotiation.workspace_enabled' => true]);
        [$conversation, $thread, $quotation] = $this->createNegotiationFixture();

        // Simulate pending approval: supplier sees neutral waiting label & zero internal approver/note HTML
        $thread->forceFill([
            'status' => NegotiationStatus::PENDING_APPROVAL->value,
            'turn' => 'APPROVER',
            'approval_requested_by' => $this->purchasing->id,
            'approval_requested_at' => now(),
        ])->save();

        $internalSecret = $conversation->messages()->create([
            'sender_id' => $this->purchasing->id,
            'body' => 'TOP-SECRET-INTERNAL-THRESHOLD-99',
            'type' => 'text',
            'visibility' => 'internal',
        ]);
        $externalMsg = $conversation->messages()->create([
            'sender_id' => $this->purchasing->id,
            'body' => 'Supplier visible message.',
            'type' => 'text',
            'visibility' => 'external',
        ]);

        $this->actingAs($this->supplier);
        $state = NegotiationPresenter::state($thread, $this->supplier);

        $html = view('conversations.workspace', [
            'conversation' => $conversation->fresh(['conversable', 'participants.user', 'latestMessage']),
            'viewer' => $this->supplier,
            'negotiationThread' => $thread,
            'negotiationState' => $state,
            'messages' => collect([$internalSecret, $externalMsg]),
            'chatContext' => [
                'type' => 'PR',
                'title' => $quotation->purchaseRequisition->pr_number,
                'subtitle' => 'Purchasing',
                'url' => null,
                'fields' => [],
            ],
            'quickActions' => [],
            'messageTemplates' => [],
            'hasMoreMessages' => false,
        ])->render();

        $this->assertSame(1, preg_match_all('/<h1\b/i', $html));
        $this->assertStringContainsString(__('negotiation.buyer_reviewing'), $html);
        $this->assertStringContainsString('Supplier visible message.', $html);
        $this->assertStringNotContainsString('TOP-SECRET-INTERNAL-THRESHOLD-99', $html);
        $this->assertStringNotContainsString('neg-participants', $html);
        $this->assertStringNotContainsString('data-negotiation-participants-mount', $html);
        $this->assertStringNotContainsString('data-negotiation-channel-switch', $html);
        $this->assertStringNotContainsString('"note_internal"', $html);
    }

    public function test_po_conversation_without_thread_omits_comparison_and_renders_terminal_or_locked_states(): void
    {
        config(['negotiation.workspace_enabled' => true]);
        $po = PurchaseOrder::create([
            'supplier_id' => $this->supplier->id,
            'currency' => 'USD',
            'po_number' => 'PO/12/2026/001',
            'status' => 'active',
            'created_by' => $this->purchasing->id,
        ]);
        $poConversation = Conversation::create([
            'conversable_type' => PurchaseOrder::class,
            'conversable_id' => $po->id,
            'purchasing_user_id' => $this->purchasing->id,
            'supplier_user_id' => $this->supplier->id,
            'status' => Conversation::STATUS_RESOLVED,
        ]);

        $this->actingAs($this->purchasing);
        $poHtml = view('conversations.workspace', [
            'conversation' => $poConversation,
            'viewer' => $this->purchasing,
            'negotiationThread' => null,
            'negotiationState' => null,
            'messages' => collect(),
            'chatContext' => [
                'type' => 'PO',
                'title' => $po->po_number,
                'subtitle' => $this->supplier->name,
                'url' => null,
                'fields' => [],
            ],
            'quickActions' => [],
            'messageTemplates' => [],
            'hasMoreMessages' => false,
        ])->render();

        $this->assertStringNotContainsString('neg-comparison', $poHtml);
        $this->assertStringNotContainsString('data-negotiation-comparison-mount', $poHtml);
        $this->assertStringContainsString('data-negotiation-empty-state', $poHtml);
        $this->assertStringContainsString('data-negotiation-locked-banner', $poHtml);

        // Completed/agreed negotiation renders terminal banner
        [$negConv, $thread, $quotation] = $this->createNegotiationFixture();
        $thread->forceFill([
            'status' => NegotiationStatus::AGREED->value,
            'turn' => 'NONE',
            'agreed_offer_version' => 1,
            'agreed_by' => $this->purchasing->id,
            'agreed_at' => now(),
        ])->save();

        $agreedHtml = view('conversations.workspace', [
            'conversation' => $negConv,
            'viewer' => $this->purchasing,
            'negotiationThread' => $thread,
            'negotiationState' => NegotiationPresenter::state($thread, $this->purchasing),
            'messages' => collect(),
            'chatContext' => [
                'type' => 'PR',
                'title' => $quotation->purchaseRequisition->pr_number,
                'subtitle' => $this->supplier->name,
                'url' => null,
                'fields' => [],
            ],
            'quickActions' => [],
            'messageTemplates' => [],
            'hasMoreMessages' => false,
        ])->render();

        $this->assertStringContainsString('data-negotiation-completed-banner', $agreedHtml);
    }

    /**
     * @return array{0: Conversation, 1: NegotiationThread, 2: Quotation}
     */
    public function test_flag_on_routes_render_the_workspace_with_visible_data(): void
    {
        config(['negotiation.workspace_enabled' => true]);
        [$conversation] = $this->createNegotiationFixture();
        $conversation->messages()->create([
            'sender_id' => $this->purchasing->id, 'visibility' => 'internal', 'body' => 'PRIVATE-ROUTE-FIXTURE',
        ]);
        $this->actingAs($this->purchasing)->get(route('purchasing.conversations.show', $conversation))
            ->assertOk()->assertViewIs('conversations.workspace')->assertSee('PRIVATE-ROUTE-FIXTURE');
        $this->actingAs($this->supplier)->withSession(['supplier_context' => 'import'])
            ->get(route('supplier.conversations.show', $conversation))
            ->assertOk()->assertViewIs('conversations.workspace')->assertDontSee('PRIVATE-ROUTE-FIXTURE')
            ->assertSee('data-negotiation-current-field', false);
    }

    public function test_wave2_offer_cards_native_dialogs_and_strict_supplier_isolation_render(): void
    {
        config(['negotiation.workspace_enabled' => true, 'negotiation.counter_offer_enabled' => true]);
        [$conversation, $thread] = $this->createNegotiationFixture();
        $baselineVersion = $thread->versions()->where('offer_version', 1)->firstOrFail();

        $v2 = $thread->versions()->create([
            'offer_version' => 2,
            'party' => 'BUYER',
            'kind' => 'counter',
            'basis_offer_version' => 1,
            'currency' => $baselineVersion->currency,
            'payment_terms' => 'TT 45 days',
            'response_due_date' => now()->addDays(3)->toDateString(),
            'total_amount' => '9500.0000',
            'total_amount_idr' => '152000000.0000',
            'content_hash' => hash('sha256', 'wave2-counter-fixture'),
            'created_by' => $this->purchasing->id,
            'created_by_name' => $this->purchasing->name,
        ]);
        $thread->forceFill(['current_offer_version' => 2])->save();

        $conversation->messages()->create([
            'sender_id' => $this->purchasing->id,
            'body' => 'Counter v2 sent',
            'type' => 'counter',
            'visibility' => 'external',
            'negotiation_offer_version_id' => $v2->id,
        ]);
        $conversation->messages()->create([
            'sender_id' => $this->purchasing->id,
            'body' => 'INTERNAL-SEARCH-SECRET-777',
            'type' => 'text',
            'visibility' => 'internal',
        ]);

        // Buyer sees offer card compare button, native buyer dialogs with date-picker, and channel radio.
        $buyerHtml = $this->actingAs($this->purchasing)
            ->get(route('purchasing.conversations.show', $conversation))
            ->assertOk()
            ->getContent();

        $this->assertStringContainsString('data-negotiation-offer-card="2"', $buyerHtml);
        $this->assertStringContainsString('data-negotiation-compare-jump', $buyerHtml);
        $this->assertStringContainsString('data-neg-dialog="counter"', $buyerHtml);
        $this->assertStringContainsString('data-neg-dialog="accept"', $buyerHtml);
        $this->assertStringContainsString('data-neg-dialog="approval"', $buyerHtml);
        $this->assertStringContainsString('data-adasi-date-picker', $buyerHtml);
        $this->assertStringContainsString('data-channel-option="internal"', $buyerHtml);
        $this->assertDoesNotMatchRegularExpression('/<dialog\b[^>]*data-neg-dialog[^>]*\b(?:role="dialog"|aria-modal=)/i', $buyerHtml);

        // Supplier sees offer card & supplier respond dialog, but ZERO buyer dialogs, internal radio, or internal search matches.
        $supplierHtml = $this->actingAs($this->supplier)
            ->withSession(['supplier_context' => 'import'])
            ->get(route('supplier.conversations.show', $conversation))
            ->assertOk()
            ->getContent();

        $this->assertStringContainsString('data-negotiation-offer-card="2"', $supplierHtml);
        $this->assertStringContainsString('data-neg-dialog="respond"', $supplierHtml);
        $this->assertDoesNotMatchRegularExpression('/<dialog\b[^>]*data-neg-dialog[^>]*\b(?:role="dialog"|aria-modal=)/i', $supplierHtml);
        $this->assertStringNotContainsString('data-neg-dialog="counter"', $supplierHtml);
        $this->assertStringNotContainsString('data-neg-dialog="accept"', $supplierHtml);
        $this->assertStringNotContainsString('data-neg-dialog="approval"', $supplierHtml);
        $this->assertStringNotContainsString('data-channel-option="internal"', $supplierHtml);
        $this->assertStringNotContainsString('INTERNAL-SEARCH-SECRET-777', $supplierHtml);
        $this->assertStringNotContainsString('"counterOffersUrl"', $supplierHtml);
        $this->assertStringNotContainsString('"participantsUrl"', $supplierHtml);

        // NEG-26 supplier search isolation: total excludes internal notes.
        $this->actingAs($this->supplier)
            ->withSession(['supplier_context' => 'import'])
            ->getJson(route('conversations.messages.search', [$conversation, 'q' => 'INTERNAL-SEARCH-SECRET']))
            ->assertOk()
            ->assertJsonPath('total', 0)
            ->assertJsonCount(0, 'messages');
    }

    public function test_ssr_sync_pill_reflects_actual_broadcast_readiness_and_renders_refresh_and_live_region(): void
    {
        config([
            'negotiation.workspace_enabled' => true,
            'negotiation.realtime_signal_enabled' => true,
            'broadcasting.default' => 'null',
        ]);
        [$conversation] = $this->createNegotiationFixture();

        $pollHtml = $this->actingAs($this->purchasing)
            ->get(route('purchasing.conversations.show', $conversation))
            ->assertOk()
            ->getContent();

        $this->assertStringContainsString('data-sync-state="poll"', $pollHtml);
        $this->assertStringContainsString('data-negotiation-sync-now', $pollHtml);
        $this->assertStringContainsString('data-negotiation-sync-announce', $pollHtml);
        $this->assertStringContainsString('role="status"', $pollHtml);
        $this->assertStringContainsString(__('negotiation_workspace.states.sync_poll'), $pollHtml);

        config([
            'broadcasting.default' => 'pusher',
            'broadcasting.connections.pusher' => [
                'driver' => 'pusher',
                'key' => 'synthetic-valid-key',
                'secret' => 'synthetic-valid-secret',
                'app_id' => '12345',
                'options' => ['cluster' => 'ap1', 'host' => 'api-ap1.pusher.com', 'port' => 443, 'scheme' => 'https', 'useTLS' => true],
            ],
        ]);

        $connectingHtml = $this->actingAs($this->purchasing)
            ->get(route('purchasing.conversations.show', $conversation))
            ->assertOk()
            ->getContent();

        $this->assertStringContainsString('data-sync-state="connecting"', $connectingHtml);
        $this->assertStringNotContainsString('synthetic-valid-secret', $connectingHtml);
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

        return [$conversation->fresh(), $thread->fresh(['quotation.purchaseRequisition', 'versions.lines']), $quotation->fresh(['purchaseRequisition'])];
    }
}
