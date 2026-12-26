<?php

namespace Tests\Feature\Timeline;

use App\Models\DocumentTimelineEvent;
use App\Models\LocalInvoice;
use App\Models\PrBiddingEvent;
use App\Models\PrSupplierInvitationEvent;
use App\Models\ShipmentItem;
use App\Models\User;
use App\Services\Timeline\DocumentTimelineService;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Procurement\ProcurementFixtures;
use Tests\TestCase;

class DocumentTimelineServiceTest extends TestCase
{
    use ProcurementFixtures;
    use RefreshDatabase;
    use TimelineDocuments;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpProcurementActors();
    }

    public function test_a_requisition_timeline_merges_its_histories_oldest_first(): void
    {
        $pr = $this->createRequisition();
        $quotation = $this->createQuotation($pr);
        $this->event('pr', $pr->id, ['event' => 'created', 'to_status' => 'draft'], '2026-11-01 01:00:00');
        $this->row(PrSupplierInvitationEvent::create([
            'pr_id' => $pr->id, 'supplier_id' => $this->supplier->id, 'event' => 'added', 'actor_id' => $this->purchasing->id,
        ]), '2026-11-03 01:00:00');
        $this->row(PrBiddingEvent::create([
            'pr_id' => $pr->id, 'event' => 'deadline_extended', 'reason' => 'Holiday', 'actor_id' => $this->purchasing->id,
        ]), '2026-11-04 01:00:00');
        $this->event('quotation', $quotation->id, ['event' => 'created', 'to_status' => 'submitted', 'actor_id' => $this->supplier->id], '2026-11-02 01:00:00');

        $timeline = $this->timeline('pr', $pr, $this->purchasing);

        $this->assertSame([
            __('timeline.title.created', ['document' => __('timeline.document.pr')]),
            __('timeline.title.created', ['document' => __('timeline.document.quotation')]),
            __('timeline.title.invited'),
            __('timeline.title.deadline_extended'),
        ], array_column($timeline['entries'], 'title'));
        $this->assertSame('Holiday', $timeline['entries'][3]['reason']);
        $this->assertSame($this->supplier->name, $timeline['entries'][2]['reference']);
        $this->assertSame([], $timeline['notices']);
    }

    public function test_a_history_stored_to_the_second_does_not_jump_ahead_of_its_cause(): void
    {
        $pr = $this->createRequisition();
        $this->event('pr', $pr->id, ['event' => 'created', 'to_status' => 'submitted'], '2026-11-01 01:00:00.400000');
        $this->row(PrBiddingEvent::create(['pr_id' => $pr->id, 'event' => 'deadline_set']), '2026-11-01 01:00:00');

        $this->assertSame([
            __('timeline.title.created', ['document' => __('timeline.document.pr')]),
            __('timeline.title.deadline_set'),
        ], array_column($this->timeline('pr', $pr, $this->purchasing)['entries'], 'title'));
    }

    public function test_equal_times_keep_the_order_of_source_then_id(): void
    {
        $pr = $this->createRequisition();
        $at = '2026-11-01 01:00:00';
        $this->event('pr', $pr->id, ['event' => 'created', 'to_status' => 'draft'], $at);
        $this->row(PrBiddingEvent::create(['pr_id' => $pr->id, 'event' => 'deadline_set']), $at);
        $this->row(PrSupplierInvitationEvent::create(['pr_id' => $pr->id, 'supplier_id' => $this->supplier->id, 'event' => 'added']), $at);
        $this->event('pr', $pr->id, ['from_status' => 'draft', 'to_status' => 'submitted'], $at);

        $titles = array_column($this->timeline('pr', $pr, $this->purchasing)['entries'], 'title');

        $this->assertSame($titles, array_column($this->timeline('pr', $pr, $this->purchasing)['entries'], 'title'));
        $this->assertSame([
            __('timeline.title.created', ['document' => __('timeline.document.pr')]),
            __('timeline.title.status_changed', ['document' => __('timeline.document.pr')]),
            __('timeline.title.invited'),
            __('timeline.title.deadline_set'),
        ], $titles);
    }

    public function test_only_the_latest_200_entries_are_returned_and_the_reader_is_told(): void
    {
        $pr = $this->createRequisition();
        $this->event('pr', $pr->id, ['event' => 'created', 'to_status' => 'draft'], '2026-11-01 00:00:00');
        foreach (range(1, 204) as $minute) {
            $this->event('pr', $pr->id, ['to_status' => 'submitted'], sprintf('2026-11-02 %02d:%02d:00', intdiv($minute, 60), $minute % 60));
        }

        $timeline = $this->timeline('pr', $pr, $this->purchasing);

        $this->assertCount(200, $timeline['entries']);
        $this->assertSame('2026-11-02 00:05:00', $timeline['entries'][0]['occurred_at']->format('Y-m-d H:i:s'));
        $this->assertSame('2026-11-02 03:24:00', $timeline['entries'][199]['occurred_at']->format('Y-m-d H:i:s'));
        $this->assertSame([__('timeline.notice.truncated', ['count' => 200])], $timeline['notices']);
    }

    public function test_the_number_of_queries_does_not_grow_with_the_entries(): void
    {
        $po = $this->purchaseOrder();
        $shipment = $this->shipment();
        $small = $this->queriesFor('po', $po, function () use ($po): void {
            $this->event('po', $po->id, ['event' => 'created', 'to_status' => 'active', 'actor_id' => $this->purchasing->id], '2026-11-01 00:00:00');
        });
        $large = $this->queriesFor('po', $po, function () use ($po, $shipment): void {
            foreach (range(1, 12) as $minute) {
                $actor = User::factory()->create(['role' => 'qc']);
                $this->event('po', $po->id, ['to_status' => 'waiting_qc', 'actor_id' => $actor->id], sprintf('2026-11-02 00:%02d:00', $minute));
                $this->event('shipment', $shipment->id, ['to_status' => 'arrived'], sprintf('2026-11-03 00:%02d:00', $minute));
            }
        });

        $this->assertSame($small, $large);
    }

    public function test_a_document_from_before_the_history_shows_its_creation_and_says_since_when(): void
    {
        $this->travelTo('2026-10-01 03:00:00');
        $old = $this->createRequisition();
        $this->travelTo('2026-12-01 03:00:00');
        $new = $this->createRequisition();
        $this->event('pr', $new->id, ['event' => 'created', 'to_status' => 'draft'], '2026-12-01 03:00:00');

        $timeline = $this->timeline('pr', $old->fresh(), $this->purchasing);

        $this->assertSame(__('timeline.title.created', ['document' => __('timeline.document.pr')]), $timeline['entries'][0]['title']);
        $this->assertSame('2026-10-01 03:00:00', $timeline['entries'][0]['occurred_at']->format('Y-m-d H:i:s'));
        $this->assertSame($this->purchasing->name, $timeline['entries'][0]['actor']);
        $this->assertNull($timeline['entries'][0]['status_text']);
        $this->assertCount(1, $timeline['notices']);
        $this->assertStringContainsString('2026', $timeline['notices'][0]);
        $this->assertNotSame(__('timeline.notice.not_recorded'), $timeline['notices'][0]);
    }

    public function test_without_any_record_yet_the_notice_has_no_date(): void
    {
        $pr = $this->createRequisition();

        $this->assertSame([__('timeline.notice.not_recorded')], $this->timeline('pr', $pr, $this->purchasing)['notices']);
    }

    public function test_a_deleted_user_keeps_the_role_and_a_missing_one_is_the_system(): void
    {
        $pr = $this->createRequisition();
        $gone = User::factory()->create(['role' => 'purchasing']);
        $this->event('pr', $pr->id, ['event' => 'created', 'actor_id' => $gone->id, 'context' => ['actor_role' => 'purchasing']], '2026-11-01 00:00:00');
        $this->event('pr', $pr->id, ['to_status' => 'completed'], '2026-11-02 00:00:00');
        $gone->delete();

        $entries = $this->timeline('pr', $pr, $this->purchasing)['entries'];

        $this->assertSame(__('timeline.actor.purchasing'), $entries[0]['actor']);
        $this->assertSame(__('timeline.actor.system'), $entries[1]['actor']);
    }

    public function test_a_purchase_order_collects_the_events_of_its_shipment_inspection_and_claim(): void
    {
        $po = $this->purchaseOrder(['acknowledged_at' => '2026-11-02 00:00:00', 'acknowledged_by' => $this->supplier->id, 'acknowledgement_status' => 'ACKNOWLEDGED']);
        $shipment = $this->shipment();
        $inspection = $this->inspection($po, ['shipment_id' => $shipment->id, 'status' => 'ng']);
        $claim = $this->claim($inspection);
        ShipmentItem::create([
            'shipment_id' => $shipment->id,
            'purchase_order_id' => $po->id,
            'quotation_item_id' => $po->quotations->first()->items->first()->id,
            'shipped_qty' => 1,
            'actual_weight_kg' => 1,
        ]);
        $this->event('po', $po->id, ['event' => 'created', 'to_status' => 'active'], '2026-11-01 00:00:00');
        $this->event('shipment', $shipment->id, ['from_status' => 'draft', 'to_status' => 'submitted'], '2026-11-03 00:00:00');
        $this->event('qc', $inspection->id, ['event' => 'created', 'to_status' => 'ng'], '2026-11-04 00:00:00');
        $this->event('claim', $claim->id, ['event' => 'created', 'to_status' => 'pending'], '2026-11-05 00:00:00');
        $this->event('po', $po->id + 1000, ['event' => 'created'], '2026-11-06 00:00:00');

        $entries = $this->timeline('po', $po, $this->purchasing)['entries'];

        $this->assertSame([
            __('timeline.title.created', ['document' => __('timeline.document.po')]),
            __('timeline.title.acknowledged'),
            __('timeline.title.status_changed', ['document' => __('timeline.document.shipment')]),
            __('timeline.title.created', ['document' => __('timeline.document.qc')]),
            __('timeline.title.created', ['document' => __('timeline.document.claim')]),
        ], array_column($entries, 'title'));
        $this->assertSame($shipment->shipment_number, $entries[2]['reference']);

        $shipmentTitles = array_column($this->timeline('shipment', $shipment, $this->purchasing)['entries'], 'title');
        $this->assertContains(__('timeline.title.created', ['document' => __('timeline.document.qc')]), $shipmentTitles);
        $this->assertContains(__('timeline.title.created', ['document' => __('timeline.document.claim')]), $shipmentTitles);
        $this->assertNotContains(__('timeline.title.acknowledged'), $shipmentTitles);
    }

    public function test_a_local_invoice_reads_only_its_own_history(): void
    {
        $supplier = User::factory()->create(['role' => 'supplier']);
        $invoice = LocalInvoice::create([
            'supplier_id' => $supplier->id, 'invoice_number' => 'INV-TL-1', 'submission_number' => 'SUB-TL-1',
            'invoice_date' => '2026-11-01', 'po_source' => 'MANUAL', 'po_number' => 'PO-TL-1',
            'status' => LocalInvoice::STATUS_WAITING_PHYSICAL_DOCUMENT, 'currency' => 'IDR',
            'invoice_amount' => 1000, 'tax_amount' => 0, 'submitted_at' => now(),
        ]);
        $invoice->statusHistories()->create([
            'to_status' => LocalInvoice::STATUS_WAITING_PHYSICAL_DOCUMENT, 'actor_id' => $supplier->id, 'event' => 'submitted', 'notes' => 'First note',
        ]);

        $timeline = $this->timeline('local-invoice', $invoice, $this->purchasing);

        $this->assertCount(1, $timeline['entries']);
        $this->assertSame(LocalInvoice::eventLabel('submitted'), $timeline['entries'][0]['title']);
        $this->assertSame('First note', $timeline['entries'][0]['reason']);
        $this->assertSame([], $timeline['notices']);
        $this->assertSame(0, DocumentTimelineEvent::query()->count());
    }

    public function test_malformed_bidding_event_payload_timestamps_do_not_crash_timeline(): void
    {
        $pr = $this->createRequisition([[]], 'submitted');
        PrBiddingEvent::create([
            'pr_id' => $pr->id,
            'event' => PrBiddingEvent::DEADLINE_EXTENDED,
            'actor_id' => $this->purchasing->id,
            'reason' => 'Legacy malformed date check',
            'payload' => ['deadline' => 'not-a-valid-date', 'previous' => ''],
        ]);

        $timeline = $this->timeline('pr', $pr, $this->purchasing);
        $entry = collect($timeline['entries'])->firstWhere('reason', 'Legacy malformed date check');

        $this->assertNotNull($entry);
        $this->assertNull($entry['target_at']);
        $this->assertNull($entry['previous_at']);
    }

    private function queriesFor(string $type, mixed $document, callable $seed): int
    {
        $seed();
        $fresh = $document->newQuery()->findOrFail($document->getKey());
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->timeline($type, $fresh, $this->purchasing);
        $count = count(DB::getQueryLog());
        DB::disableQueryLog();

        return $count;
    }

    /** @return array{entries: list<array<string, mixed>>, notices: list<string>} */
    private function timeline(string $type, mixed $document, User $viewer): array
    {
        $this->actingAs($viewer);

        return app(DocumentTimelineService::class)->for($type, $document, $viewer);
    }

    /** @param  array<string, mixed>  $attributes */
    private function event(string $type, int $id, array $attributes, string $at): void
    {
        DocumentTimelineEvent::create([
            'subject_type' => $type, 'subject_id' => $id, 'event' => 'status_changed', 'occurred_at' => $at, ...$attributes,
        ]);
    }

    private function row(Model $model, string $createdAt): void
    {
        DB::table($model->getTable())->where('id', $model->id)->update(['created_at' => $createdAt]);
    }
}
