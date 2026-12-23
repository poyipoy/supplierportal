<?php

namespace Tests\Feature\Negotiation;

use App\Enums\NegotiationStatus;
use App\Exceptions\BusinessRuleArgumentException;
use App\Models\NegotiationOfferVersion;
use App\Models\NegotiationThread;
use App\Models\PrItem;
use App\Models\PrItemAward;
use App\Models\PurchaseOrder;
use App\Models\PurchaseRequisition;
use App\Models\Quotation;
use App\Services\Negotiation\NegotiationApprovalPolicyService;
use App\Services\Negotiation\OfferVersionRecorder;
use App\Services\PrItemAwardService;
use App\Services\PurchaseOrderGenerationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Procurement\ProcurementFixtures;
use Tests\TestCase;

/**
 * NEG-18: award and PO generation consult the negotiation thread after the
 * quotation lock; the PO pivot keeps the offer version of each quotation.
 * Baseline total: 2 lines × 10 pcs × 3 kg × 2.5 USD × 16,000 = 2,400,000 IDR.
 */
class NegotiationAwardGuardTest extends TestCase
{
    use OpensNegotiationThreads;
    use ProcurementFixtures;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
    }

    public function test_award_is_refused_while_a_counter_is_open_or_approval_is_pending(): void
    {
        foreach ([NegotiationStatus::COUNTERED, NegotiationStatus::PENDING_APPROVAL] as $status) {
            ['thread' => $thread, 'quotation' => $quotation] = $this->openThread();
            $this->forceStatus($thread, $status);

            $this->assertAwardRefused($quotation, $status === NegotiationStatus::COUNTERED ? 'award_counter_open' : 'award_pending_approval');
            $this->assertSame(0, PrItemAward::where('quotation_id', $quotation->id)->count(), $status->value);
        }
    }

    public function test_submitted_over_the_threshold_is_refused_only_while_approval_is_on(): void
    {
        ['thread' => $thread, 'quotation' => $quotation] = $this->openThread();
        $this->setApproval(true, '1000000');
        $this->assertAwardRefused($quotation, 'award_needs_approval');

        $this->setApproval(true, '999999999');
        $this->assertNotNull($this->awardFirstItem($quotation));

        $this->setApproval(false, '1000000');
        $this->assertNotNull($this->awardFirstItem($quotation));
        $this->assertSame(NegotiationStatus::SUBMITTED, $thread->fresh()->status);
    }

    public function test_an_agreed_thread_awards_even_when_approval_would_be_required(): void
    {
        ['thread' => $thread, 'quotation' => $quotation] = $this->openThread();
        $this->setApproval(true, '1');
        $this->forceStatus($thread, NegotiationStatus::AGREED, ['agreed_offer_version' => 1, 'agreed_at' => now()]);

        $this->assertNotNull($this->awardFirstItem($quotation));
    }

    public function test_a_legacy_quotation_without_a_thread_is_never_blocked(): void
    {
        $this->setUpProcurementActors();
        $this->setApproval(true, '1');
        $quotation = $this->createQuotation($this->createRequisition([[]]));
        $this->assertFalse(NegotiationThread::where('quotation_id', $quotation->id)->exists());

        $award = $this->awardFirstItem($quotation);
        $po = app(PurchaseOrderGenerationService::class)->generateFromAwards([$award->id], $this->purchasing)->first();

        $this->assertNull(DB::table('po_quotations')->where('po_id', $po->id)->value('negotiation_offer_version_id'));
    }

    public function test_split_pos_store_each_quotations_offer_version_and_values_stay_from_ordered_lines(): void
    {
        ['quotation' => $first] = $this->openThread();
        $firstAward = $this->awardFirstItem($first);
        ['quotation' => $second] = $this->openThread();
        $secondAward = $this->awardFirstItem($second);

        $pos = app(PurchaseOrderGenerationService::class)
            ->generateFromAwards([$firstAward->id, $secondAward->id], $this->purchasing);

        $this->assertCount(2, $pos);
        foreach ([$first, $second] as $quotation) {
            $this->assertSame($this->versionId($quotation, 1), $this->pivotVersionId($quotation));
        }
        $po = PurchaseOrder::findOrFail($pos->first()->id);
        $this->assertSame('75.0000', $po->orderedLines()->first()->amount);
    }

    public function test_a_consolidated_po_stores_the_version_of_every_quotation(): void
    {
        ['quotation' => $first] = $this->openThread();
        $firstAward = $this->awardFirstItem($first);
        $second = $this->createQuotation($this->createRequisition([[]]));
        $this->baseline($second);
        $this->forceStatus(NegotiationThread::where('quotation_id', $second->id)->firstOrFail(), NegotiationStatus::AGREED, [
            'agreed_offer_version' => 1, 'agreed_at' => now(),
        ]);
        $secondAward = $this->awardFirstItem($second);

        $pos = app(PurchaseOrderGenerationService::class)->generateFromAwards(
            [$firstAward->id, $secondAward->id], $this->purchasing, ['require_single_supplier' => true],
        );

        $this->assertCount(1, $pos);
        $this->assertSame(2, DB::table('po_quotations')->where('po_id', $pos->first()->id)->count());
        $this->assertSame($this->versionId($first, 1), $this->pivotVersionId($first));
        $this->assertSame($this->versionId($second, 1), $this->pivotVersionId($second));
    }

    public function test_po_generation_is_the_last_guard_when_a_counter_opens_after_the_award(): void
    {
        ['thread' => $thread, 'quotation' => $quotation] = $this->openThread();
        $award = $this->awardFirstItem($quotation);
        $this->forceStatus($thread, NegotiationStatus::COUNTERED);

        try {
            app(PurchaseOrderGenerationService::class)->generateFromAwards([$award->id], $this->purchasing);
            $this->fail('PO generation should be refused.');
        } catch (BusinessRuleArgumentException $refused) {
            $this->assertSame(__('negotiation_flow.errors.award_counter_open'), $refused->getMessage());
        }
        $this->assertSame(0, PurchaseOrder::count());
        $this->assertNull($award->fresh()->purchase_order_id);
    }

    public function test_award_events_carry_the_offer_version(): void
    {
        config(['procurement.ordered_quantity_write_enabled' => true]);
        ['quotation' => $quotation] = $this->openThread();
        $prItem = $quotation->items->first()->prItem;

        app(PrItemAwardService::class)->awardBatch(
            PurchaseRequisition::findOrFail($quotation->pr_id),
            [$prItem->id => $quotation->items->first()->id],
            $this->purchasing,
            [$prItem->id => ['order_qty' => 5]],
        );

        $payload = DB::table('pr_item_award_events')->where('pr_item_id', $prItem->id)->latest('id')->value('payload');
        $this->assertSame(1, json_decode($payload, true)['offer_version'] ?? null);
    }

    public function test_the_po_page_links_the_offer_version(): void
    {
        ['quotation' => $quotation, 'conversation' => $conversation] = $this->openThread();
        $award = $this->awardFirstItem($quotation);
        $po = app(PurchaseOrderGenerationService::class)->generateFromAwards([$award->id], $this->purchasing)->first();

        $this->actingAs($this->purchasing)->get(route('purchasing.purchase-orders.show', $po))
            ->assertOk()
            ->assertSee(__('negotiation_flow.po_based_on_offer', ['version' => 1]))
            ->assertSee('data-po-offer-version="1"', false)
            ->assertSee(route('purchasing.conversations.show', $conversation), false);
        $this->actingAs($this->supplier)->get(route('supplier.purchase-orders.show', $po))
            ->assertOk()->assertSee('data-po-offer-version="1"', false)
            ->assertSee(route('supplier.conversations.show', $conversation), false);
    }

    private function awardFirstItem(Quotation $quotation): PrItemAward
    {
        $quotation->loadMissing('items');
        $item = $quotation->items->sortBy('id')->first();

        return app(PrItemAwardService::class)->awardItem((int) $item->pr_item_id, (int) $item->id, $this->purchasing);
    }

    private function assertAwardRefused(Quotation $quotation, string $error): void
    {
        try {
            $this->awardFirstItem($quotation);
            $this->fail("Award should be refused with {$error}.");
        } catch (BusinessRuleArgumentException $refused) {
            $this->assertSame(__('negotiation_flow.errors.'.$error), $refused->getMessage());
        }
    }

    private function forceStatus(NegotiationThread $thread, NegotiationStatus $status, array $extra = []): void
    {
        DB::table('negotiation_threads')->where('id', $thread->id)->update([
            'status' => $status->value,
            ...($status === NegotiationStatus::COUNTERED ? ['turn' => 'SUPPLIER', 'response_due_date' => now()->addDays(3)->toDateString()] : []),
            ...($status === NegotiationStatus::PENDING_APPROVAL ? ['turn' => 'APPROVER', 'approval_requested_by' => $this->purchasing->id, 'approval_requested_at' => now()] : []),
            ...($status === NegotiationStatus::AGREED ? ['turn' => 'NONE', 'agreed_by' => $this->purchasing->id] : []),
            ...$extra,
        ]);
    }

    private function setApproval(bool $enabled, string $threshold): void
    {
        DB::table('negotiation_settings')->updateOrInsert(
            ['setting_key' => NegotiationApprovalPolicyService::SETTING_KEY],
            ['is_enabled' => $enabled, 'payload' => json_encode(['threshold_idr' => $threshold, 'approver_user_ids' => []]), 'created_at' => now(), 'updated_at' => now()],
        );
    }

    private function baseline(Quotation $quotation): NegotiationThread
    {
        return DB::transaction(function () use ($quotation): NegotiationThread {
            PurchaseRequisition::whereKey($quotation->pr_id)->lockForUpdate()->firstOrFail();
            PrItem::where('pr_id', $quotation->pr_id)->orderBy('id')->lockForUpdate()->get();
            $locked = Quotation::whereKey($quotation->id)->lockForUpdate()->firstOrFail();

            return app(OfferVersionRecorder::class)->baselineForLockedQuotation($locked);
        });
    }

    private function versionId(Quotation $quotation, int $offerVersion): int
    {
        $thread = NegotiationThread::where('quotation_id', $quotation->id)->firstOrFail();

        return (int) NegotiationOfferVersion::where('negotiation_thread_id', $thread->id)->where('offer_version', $offerVersion)->value('id');
    }

    private function pivotVersionId(Quotation $quotation): ?int
    {
        $value = DB::table('po_quotations')->where('quotation_id', $quotation->id)->value('negotiation_offer_version_id');

        return $value === null ? null : (int) $value;
    }
}
