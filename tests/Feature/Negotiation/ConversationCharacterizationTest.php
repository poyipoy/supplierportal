<?php

namespace Tests\Feature\Negotiation;

use App\Models\Conversation;
use App\Models\PurchaseRequisition;
use App\Models\Quotation;
use App\Models\QuotationItem;
use App\Services\PrItemAwardService;
use App\Support\BusinessTime;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Procurement\ProcurementFixtures;
use Tests\TestCase;

class ConversationCharacterizationTest extends TestCase
{
    use ProcurementFixtures;
    use RefreshDatabase;

    private const CONVERSATION_FIELDS = [
        'id', 'context_label', 'context_type', 'partner_name', 'partner_role',
        'latest_preview', 'latest_time', 'latest_at', 'unread_count', 'status',
        'status_label', 'status_badge_class', 'sla', 'muted',
    ];

    private const MESSAGE_FIELDS = [
        'id', 'sender_name', 'sender' => ['name'], 'body', 'created_at', 'time',
        'is_me', 'is_read', 'read_at', 'read_at_display', 'attachments',
    ];

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpProcurementActors();
    }

    public static function quickActions(): array
    {
        return [
            'price revision' => ['request_price_revision', 'Please review the price.', Quotation::STATUS_REVISION_REQUESTED, Conversation::STATUS_WAITING_SUPPLIER],
            'validity extension' => ['request_validity_extension', '', Quotation::STATUS_SUBMITTED, Conversation::STATUS_WAITING_SUPPLIER],
            'delivery confirmation' => ['request_delivery_confirmation', '', Quotation::STATUS_SUBMITTED, Conversation::STATUS_WAITING_SUPPLIER],
            'accept' => ['accept_quotation', '', Quotation::STATUS_ACCEPTED, Conversation::STATUS_RESOLVED],
            'reject' => ['reject_quotation', 'The price exceeds the budget.', Quotation::STATUS_REJECTED, Conversation::STATUS_RESOLVED],
        ];
    }

    #[DataProvider('quickActions')]
    public function test_quick_action_records_a_message_and_the_expected_status(
        string $action,
        string $note,
        string $quotationStatus,
        string $conversationStatus,
    ): void {
        $pr = $this->createRequisition();
        $quotation = $this->createQuotation($pr);
        $conversation = $this->conversationFor($pr);

        $this->actingAs($this->purchasing)
            ->postJson(route('conversations.quick-action', $conversation), [...compact('action', 'note'), 'expected_offer_version' => 1])
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('conversation.status', $conversationStatus)
            ->assertJsonPath('context.quotation.status', $quotationStatus)
            ->assertJsonStructure(['message' => self::MESSAGE_FIELDS, 'quick_actions']);

        $this->assertSame($quotationStatus, $quotation->fresh()->status);
        $this->assertSame($conversationStatus, $conversation->fresh()->status);
        $message = $conversation->messages()->sole();
        $this->assertSame($this->purchasing->id, $message->sender_id);
        $this->assertNotSame('', $message->body);
        if ($note !== '') {
            $this->assertStringContainsString($note, $message->body);
        }
        $this->assertSame($conversationStatus === Conversation::STATUS_RESOLVED, $conversation->fresh()->resolved_at !== null);
    }

    public function test_existing_chat_json_fields_and_reply_turn_are_preserved(): void
    {
        $pr = $this->createRequisition();
        $this->createQuotation($pr);
        $conversation = $this->conversationFor($pr);

        $sent = $this->actingAs($this->supplier)
            ->postJson(route('conversations.messages.store', $conversation), ['body' => 'Supplier message'])
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('conversation.status', Conversation::STATUS_WAITING_PURCHASING)
            ->assertJsonStructure(['message' => self::MESSAGE_FIELDS, 'conversation' => self::CONVERSATION_FIELDS]);
        $sentId = $sent->json('message.id');

        $this->actingAs($this->purchasing)
            ->getJson(route('conversations.drawer.show', $conversation))
            ->assertOk()
            ->assertJsonPath('messages.0.id', $sentId)
            ->assertJsonStructure([
                'conversation' => self::CONVERSATION_FIELDS,
                'context' => ['type', 'title', 'subtitle', 'status', 'url', 'fields', 'quotation'],
                'quick_actions', 'templates', 'messages' => [self::MESSAGE_FIELDS], 'has_more_messages',
            ]);

        $reply = $this->postJson(route('conversations.messages.store', $conversation), ['body' => 'Buyer reply'])
            ->assertOk()
            ->assertJsonPath('conversation.status', Conversation::STATUS_WAITING_SUPPLIER);
        $replyId = $reply->json('message.id');

        $this->actingAs($this->supplier)
            ->getJson(route('conversations.messages.latest', [$conversation, 'after' => $sentId]))
            ->assertOk()
            ->assertJsonPath('messages.0.id', $replyId)
            ->assertJsonPath('read_receipts.0.id', $sentId)
            ->assertJsonStructure([
                'messages' => [self::MESSAGE_FIELDS],
                'read_receipts' => [['id', 'read_at', 'read_at_display']],
            ]);

        $this->getJson(route('conversations.messages.older', [$conversation, 'before' => $replyId]))
            ->assertOk()
            ->assertJsonPath('messages.0.id', $sentId)
            ->assertJsonPath('has_more', false)
            ->assertJsonStructure(['messages' => [self::MESSAGE_FIELDS], 'has_more']);
    }

    public function test_an_award_blocks_commercial_quick_actions(): void
    {
        $pr = $this->createRequisition();
        $quotation = $this->createQuotation($pr);
        $conversation = $this->conversationFor($pr);
        $this->assertFalse($quotation->isReferencedByAwardOrPurchaseOrder());

        app(PrItemAwardService::class)->awardItem($pr->items->sole(), $quotation->items->sole(), $this->purchasing);
        $this->assertTrue($quotation->fresh()->isReferencedByAwardOrPurchaseOrder());

        $this->actingAs($this->purchasing)
            ->postJson(route('conversations.quick-action', $conversation), ['expected_offer_version' => 1, 'action' => 'accept_quotation'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('action');
        $this->assertSame(Quotation::STATUS_SUBMITTED, $quotation->fresh()->status);
        $this->assertFalse($conversation->messages()->exists());
    }

    public function test_resubmitting_a_revision_replaces_quotation_item_ids(): void
    {
        $pr = $this->createRequisition();
        $quotation = $this->createQuotation($pr, status: Quotation::STATUS_REVISION_REQUESTED);
        $oldItemId = $quotation->items->sole()->id;

        $this->actingAs($this->supplier)
            ->post(route('supplier.quotations.store', $pr), $this->offerPayload($pr, 'submitted'))
            ->assertRedirect()
            ->assertSessionHas('success');

        $this->assertNull(QuotationItem::find($oldItemId));
        $this->assertNotSame($oldItemId, $quotation->items()->sole()->id);
        $this->assertSame(Quotation::STATUS_SUBMITTED, $quotation->fresh()->status);
    }

    public function test_polling_twice_keeps_the_first_read_time(): void
    {
        $conversation = $this->conversationFor($this->createRequisition());
        $message = $conversation->messages()->create([
            'sender_id' => $this->supplier->id,
            'body' => 'Check the first read time',
        ]);

        $this->actingAs($this->purchasing)
            ->getJson(route('conversations.messages.latest', $conversation))
            ->assertOk();
        $firstReadAt = $message->fresh()->read_at;
        $this->assertNotNull($firstReadAt);

        $this->travel(5)->minutes();
        $this->getJson(route('conversations.messages.latest', $conversation))->assertOk();

        $this->assertEquals($firstReadAt, $message->fresh()->read_at);
    }

    public function test_purchasing_chat_keeps_the_last_submitted_offer_while_a_revision_is_saved(): void
    {
        $pr = $this->createRequisition();
        $this->createQuotation($pr, status: Quotation::STATUS_REVISION_REQUESTED);
        $conversation = $this->conversationFor($pr);
        $url = route('conversations.drawer.show', $conversation);
        $publishedFields = $this->actingAs($this->purchasing)->getJson($url)->assertOk()->json('context.fields');

        $this->actingAs($this->supplier)
            ->post(route('supplier.quotations.store', $pr), $this->offerPayload($pr, 'draft'))
            ->assertRedirect()
            ->assertSessionHas('success');
        $fieldsAfterDraft = $this->actingAs($this->purchasing)->getJson($url)->assertOk()->json('context.fields');

        $this->assertSame($publishedFields, $fieldsAfterDraft);
    }

    private function conversationFor(PurchaseRequisition $pr): Conversation
    {
        return Conversation::create([
            'conversable_type' => PurchaseRequisition::class,
            'conversable_id' => $pr->id,
            'purchasing_user_id' => $this->purchasing->id,
            'supplier_user_id' => $this->supplier->id,
            'status' => Conversation::STATUS_OPEN,
        ]);
    }

    private function offerPayload(PurchaseRequisition $pr, string $action): array
    {
        return [
            'action' => $action,
            'currency' => 'USD',
            'estimated_delivery' => BusinessTime::today()->addDays(10)->toDateString(),
            'validity_period' => BusinessTime::today()->addDays(7)->toDateString(),
            'payment_terms' => 'TT 45 Days',
            'items' => [['pr_item_id' => $pr->items->sole()->id, 'price_per_kg' => '3.75']],
        ];
    }
}
