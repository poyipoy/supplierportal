<?php

namespace Tests\Feature\Timeline;

use App\Models\DocumentTimelineEvent;
use App\Models\PoItemProgressUpdate;
use App\Models\PrBiddingEvent;
use App\Models\PrItemAward;
use App\Models\PrItemAwardEvent;
use App\Models\PrSupplierInvitationEvent;
use App\Models\PurchaseRequisition;
use App\Models\User;
use App\Services\Timeline\DocumentTimelineService;
use App\Support\StatusHelper;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Procurement\ProcurementFixtures;
use Tests\TestCase;

class DocumentTimelineVisibilityTest extends TestCase
{
    use ProcurementFixtures;
    use RefreshDatabase;
    use TimelineDocuments;

    private User $rival;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpProcurementActors();
        $this->purchasing->update(['name' => 'Ratna Purchasing Staff']);
        $this->rival = User::factory()->create(['role' => 'supplier', 'name' => 'Rival Metals Ltd']);
    }

    public function test_another_supplier_gets_nothing_from_a_document_that_is_not_theirs(): void
    {
        $po = $this->purchaseOrder();
        $shipment = $this->shipment();
        $claim = $this->claim($this->inspection($po, ['status' => 'ng']));
        foreach (['po' => $po, 'shipment' => $shipment, 'claim' => $claim] as $type => $document) {
            $this->event($type, $document->id, ['event' => 'created']);

            $this->assertSame([], $this->timeline($type, $document, $this->rival)['entries'], $type);
            $this->assertSame([], $this->timeline($type, $document, $this->rival)['notices'], $type);
            $this->assertNotSame([], $this->timeline($type, $document, $this->supplier)['entries'], $type);
        }
    }

    public function test_a_supplier_reads_roles_not_names_and_no_internal_reason(): void
    {
        $po = $this->purchaseOrder();
        $claim = $this->claim($this->inspection($po, ['status' => 'ng']));
        $this->event('po', $po->id, ['event' => 'created', 'to_status' => 'active', 'actor_id' => $this->purchasing->id]);
        $this->event('po', $po->id, ['to_status' => 'cancelled', 'actor_id' => $this->purchasing->id, 'reason' => 'INTERNAL budget cut']);
        $this->event('claim', $claim->id, [
            'to_status' => 'responded', 'actor_id' => $this->supplier->id, 'reason' => 'We will replace it',
            'context' => ['actor_role' => 'supplier', 'reason_for_supplier' => true],
        ]);
        $this->event('claim', $claim->id, ['to_status' => 'escalated', 'actor_id' => $this->purchasing->id, 'reason' => 'INTERNAL escalation']);

        $entries = $this->timeline('po', $po, $this->supplier)['entries'];

        $this->assertSame(
            [__('timeline.actor.purchasing'), __('timeline.actor.purchasing'), $this->supplier->name, __('timeline.actor.purchasing')],
            array_column($entries, 'actor'),
        );
        $this->assertSame([null, null, 'We will replace it', null], array_column($entries, 'reason'));
        $this->assertStringNotContainsString('Ratna', json_encode($entries));
        $this->assertStringNotContainsString('INTERNAL', json_encode($entries));

        $staff = $this->timeline('po', $po, $this->purchasing)['entries'];
        $this->assertSame('Ratna Purchasing Staff', $staff[0]['actor']);
        $this->assertSame('INTERNAL budget cut', $staff[1]['reason']);
    }

    public function test_a_supplier_sees_only_their_own_part_of_a_requisition(): void
    {
        $pr = $this->createRequisition();
        $own = $this->createQuotation($pr);
        $other = $this->createQuotation($pr, supplier: $this->rival);
        foreach ([[$own, $this->supplier], [$other, $this->rival]] as [$quotation, $supplier]) {
            $this->event('quotation', $quotation->id, ['event' => 'created', 'to_status' => 'submitted', 'actor_id' => $supplier->id]);
            PrSupplierInvitationEvent::create([
                'pr_id' => $pr->id, 'supplier_id' => $supplier->id, 'event' => 'added', 'reason' => 'INTERNAL why invited', 'actor_id' => $this->purchasing->id,
            ]);
        }
        $this->event('pr', $pr->id, ['event' => 'created', 'to_status' => 'draft', 'actor_id' => $this->purchasing->id]);
        $this->event('pr', $pr->id, ['from_status' => 'draft', 'to_status' => 'submitted', 'actor_id' => $this->purchasing->id]);
        $this->event('pr', $pr->id, ['from_status' => 'submitted', 'to_status' => 'bidding', 'actor_id' => $this->rival->id]);
        PrBiddingEvent::create(['pr_id' => $pr->id, 'event' => 'deadline_extended', 'reason' => 'INTERNAL why extended', 'actor_id' => $this->purchasing->id]);
        PrBiddingEvent::create(['pr_id' => $pr->id, 'event' => 'offers_opened', 'actor_id' => $this->purchasing->id]);

        $entries = $this->timeline('pr', $pr, $this->supplier)['entries'];
        $text = json_encode($entries);

        $this->assertEqualsCanonicalizing([
            __('timeline.title.created', ['document' => __('timeline.document.quotation')]),
            __('timeline.title.invited'),
            __('timeline.title.status_changed', ['document' => __('timeline.document.pr')]),
            __('timeline.title.deadline_extended'),
        ], array_column($entries, 'title'));
        foreach (['Rival', 'Ratna', 'INTERNAL'] as $hidden) {
            $this->assertStringNotContainsString($hidden, $text);
        }
    }

    public function test_a_supplier_is_not_told_the_previous_status_of_a_requisition(): void
    {
        $pr = $this->createRequisition();
        $this->event('pr', $pr->id, ['from_status' => 'bidding', 'to_status' => 'completed', 'actor_id' => $this->purchasing->id]);

        $this->assertSame(
            [__('timeline.status.is', ['status' => StatusHelper::prLabel('completed')])],
            array_column($this->timeline('pr', $pr, $this->supplier)['entries'], 'status_text'),
        );
    }

    public function test_a_sealed_requisition_tells_purchasing_only_who_answered_until_it_is_opened(): void
    {
        $pr = $this->sealed();
        $quotation = $this->createQuotation($pr, supplier: $this->rival);
        $this->event('quotation', $quotation->id, ['event' => 'created', 'to_status' => 'draft', 'actor_id' => $this->rival->id]);
        $this->event('quotation', $quotation->id, ['from_status' => 'draft', 'to_status' => 'submitted', 'actor_id' => $this->rival->id]);
        $this->event('quotation', $quotation->id, ['from_status' => 'submitted', 'to_status' => 'all_unavailable', 'actor_id' => $this->rival->id]);
        $this->event('quotation', $quotation->id, ['from_status' => 'submitted', 'to_status' => 'revision_requested', 'reason' => 'SEALEDNOTE']);

        $sealed = $this->quotationEntries($pr, $this->purchasing);

        $this->assertCount(1, $sealed);
        $this->assertSame('Rival Metals Ltd', $sealed[0]['actor']);
        // The same words as an offer sent without a draft first.
        $this->assertSame(__('timeline.title.created', ['document' => __('timeline.document.quotation')]), $sealed[0]['title']);
        $this->assertSame(__('timeline.status.is', ['status' => StatusHelper::quotationLabel('submitted')]), $sealed[0]['status_text']);
        $this->assertNull($sealed[0]['reason']);
        $this->assertSame([], $this->quotationEntries($pr, $this->supplier));

        $pr->forceFill(['offers_opened_at' => now(), 'offers_opened_by' => $this->purchasing->id])->save();

        $opened = $this->quotationEntries($pr->fresh(), $this->purchasing);
        $this->assertCount(3, $opened);
        $this->assertSame('SEALEDNOTE', $opened[2]['reason']);
        $this->assertSame([], $this->quotationEntries($pr->fresh(), $this->supplier));
    }

    public function test_a_supplier_reads_the_history_of_their_own_offer_before_and_after_opening(): void
    {
        $pr = $this->sealed();
        $quotation = $this->createQuotation($pr);
        $this->event('quotation', $quotation->id, ['event' => 'created', 'to_status' => 'submitted', 'actor_id' => $this->supplier->id]);

        $this->assertCount(1, $this->quotationEntries($pr, $this->supplier));
        $pr->forceFill(['offers_opened_at' => now(), 'offers_opened_by' => $this->purchasing->id])->save();
        $this->assertCount(1, $this->quotationEntries($pr->fresh(), $this->supplier));
    }

    public function test_claim_and_shipment_timelines_hide_internal_reasons_from_the_supplier(): void
    {
        $po = $this->purchaseOrder();
        $shipment = $this->shipment();
        $claim = $this->claim($this->inspection($po, ['status' => 'ng']));
        foreach (['claim' => $claim, 'shipment' => $shipment] as $type => $document) {
            $this->event($type, $document->id, ['to_status' => 'arrived', 'actor_id' => $this->purchasing->id, 'reason' => 'INTERNAL note']);

            $supplier = json_encode($this->timeline($type, $document, $this->supplier)['entries']);
            $this->assertStringNotContainsString('INTERNAL', $supplier, $type);
            $this->assertStringNotContainsString('Ratna', $supplier, $type);
            $this->assertStringContainsString('INTERNAL', json_encode($this->timeline($type, $document, $this->purchasing)['entries']), $type);
        }
    }

    public function test_award_and_progress_rows_show_a_supplier_only_their_own_part(): void
    {
        $po = $this->purchaseOrder();
        $item = $po->quotations->first()->items->first();
        $award = PrItemAward::create([
            'pr_id' => $po->quotations->first()->pr_id, 'pr_item_id' => $item->pr_item_id,
            'quotation_id' => $item->quotation_id, 'quotation_item_id' => $item->id,
            'supplier_id' => $this->supplier->id, 'awarded_by' => $this->purchasing->id, 'awarded_at' => now(),
        ]);
        $award->forceFill(['purchase_order_id' => $po->id])->save();
        foreach (['spec_accepted', 'ordered_values_frozen'] as $name) {
            PrItemAwardEvent::create([
                'pr_item_award_id' => $award->id, 'pr_id' => $award->pr_id, 'pr_item_id' => $award->pr_item_id,
                'purchase_order_id' => $po->id, 'event' => $name, 'actor_id' => $this->purchasing->id,
            ]);
        }
        // The same award line was worked on by another supplier before it moved here.
        foreach ([[$this->rival, 'INTERNAL rival remark'], [$this->supplier, 'Coil is being cut']] as [$author, $note]) {
            PoItemProgressUpdate::create([
                'pr_item_award_id' => $award->id, 'status' => 'on_production', 'note' => $note,
                'supplier_controlled_qty_snapshot' => 1, 'updated_by' => $author->id,
            ]);
        }

        $supplier = $this->timeline('po', $po, $this->supplier)['entries'];
        $titles = array_column($supplier, 'title');
        $this->assertContains(__('timeline.award.ordered_values_frozen'), $titles);
        $this->assertNotContains(__('timeline.award.spec_accepted'), $titles);
        $this->assertContains('Coil is being cut', array_column($supplier, 'reason'));
        $this->assertStringNotContainsString('rival', strtolower(json_encode($supplier)));

        $staff = array_column($this->timeline('po', $po, $this->purchasing)['entries'], 'title');
        $this->assertContains(__('timeline.award.spec_accepted'), $staff);
    }

    public function test_an_answered_date_proposal_is_not_put_in_the_suppliers_mouth(): void
    {
        // Purchasing rejected the proposal: the notes column now holds their answer.
        $po = $this->purchaseOrder([
            'acknowledged_at' => now(), 'acknowledged_by' => $this->supplier->id,
            'acknowledgement_status' => 'PENDING', 'acknowledgement_notes' => 'No, keep the date',
        ]);

        $entry = collect($this->timeline('po', $po, $this->supplier)['entries'])->firstWhere('title', __('timeline.title.acknowledged'));

        $this->assertNull($entry['reason']);
        $this->assertNull($entry['status_text']);
    }

    private function sealed(): PurchaseRequisition
    {
        $pr = $this->createRequisition(status: 'submitted');
        $pr->forceFill(['is_sealed' => true, 'quotation_deadline_at' => now()->addDays(3)])->save();

        return $pr->fresh(['items']);
    }

    /** @return list<array<string, mixed>> */
    private function quotationEntries(PurchaseRequisition $pr, User $viewer): array
    {
        return array_values(array_filter(
            $this->timeline('pr', $pr, $viewer)['entries'],
            fn (array $entry): bool => $entry['subject'] === 'quotation',
        ));
    }

    /** @return array{entries: list<array<string, mixed>>, notices: list<string>} */
    private function timeline(string $type, mixed $document, User $viewer): array
    {
        $this->actingAs($viewer);

        return app(DocumentTimelineService::class)->for($type, $document, $viewer);
    }

    /** @param  array<string, mixed>  $attributes */
    private function event(string $type, int $id, array $attributes): void
    {
        $this->travel(1)->minutes();
        DocumentTimelineEvent::create([
            'subject_type' => $type, 'subject_id' => $id, 'event' => 'status_changed', 'occurred_at' => now(), ...$attributes,
        ]);
    }
}
