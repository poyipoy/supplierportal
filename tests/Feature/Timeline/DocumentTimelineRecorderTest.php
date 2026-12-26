<?php

namespace Tests\Feature\Timeline;

use App\Enums\MaterialClaimStatus;
use App\Enums\PurchaseOrderStatus;
use App\Enums\PurchaseRequisitionStatus;
use App\Enums\QcInspectionStatus;
use App\Enums\QuotationStatus;
use App\Enums\ShipmentStatus;
use App\Models\DocumentTimelineEvent;
use App\Models\MaterialClaim;
use App\Models\MaterialMaster;
use App\Models\PurchaseRequisition;
use App\Models\Quotation;
use App\Models\User;
use App\Services\PrItemAwardService;
use App\Services\Procurement\MaterialClaimStateEngine;
use App\Services\Procurement\PurchaseOrderStateEngine;
use App\Services\Procurement\PurchaseRequisitionStateEngine;
use App\Services\Procurement\QcInspectionStateEngine;
use App\Services\Procurement\QuotationStateEngine;
use App\Services\Procurement\ShipmentStateEngine;
use App\Services\PurchaseOrderGenerationService;
use App\Services\ShipmentService;
use Database\Seeders\MaterialHsCodeMasterSeeder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\Feature\Procurement\ProcurementFixtures;
use Tests\Feature\Procurement\QuotationDeadlineFixtures;
use Tests\TestCase;

class DocumentTimelineRecorderTest extends TestCase
{
    use ProcurementFixtures;
    use QuotationDeadlineFixtures;
    use RefreshDatabase;
    use TimelineDocuments;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpProcurementActors();
    }

    /** @return array<string, array{string}> */
    public static function documentTypes(): array
    {
        return [
            'pr' => ['pr'],
            'quotation' => ['quotation'],
            'po' => ['po'],
            'shipment' => ['shipment'],
            'qc' => ['qc'],
            'claim' => ['claim'],
        ];
    }

    #[DataProvider('documentTypes')]
    public function test_a_transition_writes_one_row(string $type): void
    {
        [$document, $run, $from, $to] = $this->transitionCase($type);

        $run($this->purchasing);

        $event = DocumentTimelineEvent::query()->where('subject_type', $type)->sole();
        $this->assertSame((int) $document->getKey(), (int) $event->subject_id);
        $this->assertSame(DocumentTimelineEvent::STATUS_CHANGED, $event->event);
        $this->assertSame([$from, $to], [$event->from_status, $event->to_status]);
        $this->assertSame($this->purchasing->id, $event->actor_id);
        $this->assertSame(['actor_role' => 'purchasing'], $event->context);
    }

    #[DataProvider('documentTypes')]
    public function test_a_rolled_back_transition_leaves_no_row(string $type): void
    {
        [$document, $run, $from] = $this->transitionCase($type);

        try {
            DB::transaction(function () use ($run): void {
                $run(null);
                throw new RuntimeException('later step failed');
            });
        } catch (RuntimeException) {
        }

        $this->assertSame(0, DocumentTimelineEvent::query()->count());
        $this->assertSame($from, $document->newQuery()->findOrFail($document->getKey())->statusEnum()->value);
    }

    #[DataProvider('documentTypes')]
    public function test_a_failed_record_stops_the_transition(string $type): void
    {
        [$document, $run, $from] = $this->transitionCase($type);
        DocumentTimelineEvent::creating(fn () => throw new RuntimeException('timeline down'));

        try {
            $run(null);
            $this->fail('The transition went through without its record.');
        } catch (RuntimeException $exception) {
            $this->assertSame('timeline down', $exception->getMessage());
        }

        $this->assertSame($from, $document->newQuery()->findOrFail($document->getKey())->statusEnum()->value);
    }

    public function test_an_engine_without_an_actor_outside_a_request_records_the_system(): void
    {
        $pr = $this->createRequisition();
        $this->actingAs($this->purchasing);

        app(PurchaseRequisitionStateEngine::class)->transition($pr, PurchaseRequisitionStatus::COMPLETED);

        $event = DocumentTimelineEvent::query()->sole();
        $this->assertNull($event->actor_id);
        $this->assertNull($event->context);
    }

    public function test_the_supplier_readable_reason_is_marked_and_other_reasons_are_not(): void
    {
        $quotation = $this->createQuotation($this->createRequisition());
        app(QuotationStateEngine::class)->transition($quotation, QuotationStatus::REVISION_REQUESTED, $this->purchasing, null, [
            'attributes' => ['reviewer_notes' => 'Please quote per kg'],
        ]);

        $pr = $this->createRequisition(status: 'submitted');
        app(PurchaseRequisitionStateEngine::class)->transition($pr, PurchaseRequisitionStatus::CANCELLED, $this->purchasing, 'Budget withdrawn');

        $revision = DocumentTimelineEvent::query()->where('subject_type', 'quotation')->sole();
        $this->assertSame('Please quote per kg', $revision->reason);
        $this->assertTrue($revision->context['reason_for_supplier']);

        $cancelled = DocumentTimelineEvent::query()->where('subject_type', 'pr')->sole();
        $this->assertSame('Budget withdrawn', $cancelled->reason);
        $this->assertArrayNotHasKey('reason_for_supplier', $cancelled->context);
    }

    public function test_records_keep_microseconds_and_cannot_change(): void
    {
        $this->travelTo(now()->setMicrosecond(123456));
        app(PurchaseRequisitionStateEngine::class)->transition($this->createRequisition(), PurchaseRequisitionStatus::COMPLETED);
        $event = DocumentTimelineEvent::query()->sole();

        $this->assertSame('123456', $event->occurred_at->format('u'));

        try {
            $event->update(['to_status' => 'draft']);
            $this->fail('A record was changed.');
        } catch (LogicException) {
        }

        $this->expectException(LogicException::class);
        $event->delete();
    }

    public function test_a_requisition_records_its_creation(): void
    {
        $this->seed(MaterialHsCodeMasterSeeder::class);
        $this->assertNotNull(MaterialMaster::query()->where('material_code', 'S45C')->first());

        $this->actingAs($this->purchasing)
            ->post(route('purchasing.requisitions.store'), $this->prPayload('submitted'))
            ->assertSessionHasNoErrors();

        $pr = PurchaseRequisition::query()->sole();
        $this->assertCreated('pr', $pr->id, 'submitted', $this->purchasing);
    }

    public function test_a_quotation_records_its_creation(): void
    {
        $pr = $this->createRequisition(status: 'submitted');

        $this->actingAs($this->supplier)
            ->postJson(route('supplier.quotations.store', $pr), $this->offerPayload($pr, 'submitted'))
            ->assertOk();

        $this->assertCreated('quotation', Quotation::query()->sole()->id, 'submitted', $this->supplier);
    }

    public function test_a_purchase_order_and_a_shipment_record_their_creation(): void
    {
        Storage::fake('private');
        $pr = $this->createRequisition();
        $quotation = $this->createQuotation($pr);
        $award = app(PrItemAwardService::class)->awardItem($pr->items->first(), $quotation->items->first(), $this->purchasing);
        $this->actingAs($this->purchasing);

        $po = app(PurchaseOrderGenerationService::class)->generateFromAwards(collect([$award]), $this->purchasing)->first();
        $shipment = app(ShipmentService::class)->createDraft($this->supplier, []);

        $this->assertCreated('po', $po->id, 'active', $this->purchasing);
        $this->assertCreated('shipment', $shipment->id, 'draft', $this->supplier);
    }

    public function test_an_inspection_and_its_claim_record_their_creation(): void
    {
        $qc = User::factory()->create(['role' => 'qc']);
        $po = $this->purchaseOrder(['status' => 'waiting_qc', 'actual_arrival' => now()->toDateString()]);
        $prItem = $po->quotations->first()->items->first()->prItem;

        $this->actingAs($qc)->post(route('qc.inspections.store', $po), [
            'items' => [[
                'pr_item_id' => $prItem->id,
                'status' => 'ok',
                'actual_thickness' => 2,
                'actual_width' => 100,
                'actual_length' => 200,
                'actual_weight' => 3,
            ]],
        ])->assertSessionHasNoErrors()->assertSessionMissing('error');
        $inspection = $po->qcInspections()->sole();
        $this->assertCreated('qc', $inspection->id, 'ok', $qc);

        $rejected = $this->inspection($this->purchaseOrder(['status' => 'waiting_qc']), ['status' => 'ng']);
        $this->actingAs($this->purchasing)->post(route('purchasing.claims.store'), [
            'inspection_id' => $rejected->id,
            'description' => 'Scratched surface',
            'resolution_expected' => 'Replace',
            'deadline' => now()->addWeek()->toDateString(),
        ])->assertSessionHasNoErrors();

        $this->assertCreated('claim', MaterialClaim::query()->sole()->id, 'pending', $this->purchasing);
    }

    private function assertCreated(string $type, int $id, string $status, User $actor): void
    {
        $event = DocumentTimelineEvent::query()
            ->where('subject_type', $type)->where('subject_id', $id)
            ->where('event', DocumentTimelineEvent::CREATED)->sole();

        $this->assertNull($event->from_status);
        $this->assertSame($status, $event->to_status);
        $this->assertSame($actor->id, $event->actor_id);
    }

    /** @return array{0: Model, 1: \Closure, 2: string, 3: string} */
    private function transitionCase(string $type): array
    {
        switch ($type) {
            case 'pr':
                $pr = $this->createRequisition();

                return [$pr, fn (?User $actor) => app(PurchaseRequisitionStateEngine::class)->transition($pr, PurchaseRequisitionStatus::COMPLETED, $actor), 'bidding', 'completed'];
            case 'quotation':
                $quotation = $this->createQuotation($this->createRequisition());

                return [$quotation, fn (?User $actor) => app(QuotationStateEngine::class)->transition($quotation, QuotationStatus::ACCEPTED, $actor), 'submitted', 'accepted'];
            case 'po':
                $po = $this->purchaseOrder();

                return [$po, fn (?User $actor) => app(PurchaseOrderStateEngine::class)->transition($po, PurchaseOrderStatus::CANCELLED, $actor), 'active', 'cancelled'];
            case 'shipment':
                $shipment = $this->shipment();

                return [$shipment, fn (?User $actor) => app(ShipmentStateEngine::class)->transition($shipment, ShipmentStatus::CANCELLED, $actor), 'draft', 'cancelled'];
            case 'qc':
                $inspection = $this->inspection($this->purchaseOrder(), ['status' => 'ng']);

                return [$inspection, fn (?User $actor) => app(QcInspectionStateEngine::class)->transition($inspection, QcInspectionStatus::OK, $actor), 'ng', 'ok'];
            default:
                $claim = $this->claim($this->inspection($this->purchaseOrder(), ['status' => 'ng']));

                return [$claim, fn (?User $actor) => app(MaterialClaimStateEngine::class)->transition($claim, MaterialClaimStatus::RESPONDED, $actor), 'pending', 'responded'];
        }
    }
}
