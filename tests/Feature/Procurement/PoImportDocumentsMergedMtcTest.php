<?php

namespace Tests\Feature\Procurement;

use App\Models\PurchaseOrder;
use App\Models\Shipment;
use App\Models\ShipmentDocument;
use App\Models\Supplier;
use App\Models\User;
use App\Services\PrItemAwardService;
use App\Services\PurchaseOrderGenerationService;
use App\Services\ShipmentService;
use App\Support\Procurement\LogisticsTerms;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\Support\AttachesShipmentMtc;
use Tests\Support\NativeFileFixtures;
use Tests\TestCase;

class PoImportDocumentsMergedMtcTest extends TestCase
{
    use AttachesShipmentMtc;
    use ProcurementFixtures;
    use RefreshDatabase;

    private User $otherSupplier;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('private');
        $this->setUpProcurementActors();

        Supplier::create([
            'user_id' => $this->supplier->id,
            'company_name' => 'Alpha Metals Co',
        ]);

        $this->otherSupplier = User::factory()->create(['role' => 'supplier', 'is_active' => true]);
        Supplier::create([
            'user_id' => $this->otherSupplier->id,
            'company_name' => 'Beta Metals Co',
        ]);
    }

    public function test_purchasing_po_show_merges_mtc_into_import_documents_without_dropzone_cards(): void
    {
        config([
            'procurement.po_document_status_read_only' => true,
            'procurement.shipment_mtc_enabled' => true,
            'procurement.require_sales_contract_before_shipment' => false,
            'procurement.require_ready_to_ship_for_shipment' => false,
            'procurement.require_commercial_invoice_for_shipment' => false,
        ]);

        [$po, $shipment] = $this->createPoWithShipment();
        $invoiceDoc = $shipment->documents()->where('doc_type', ShipmentDocument::DOC_TYPE_INVOICE)->firstOrFail();

        $this->actingAs($this->supplier)
            ->post(route('supplier.shipments.documents.upload', ['id' => $shipment, 'document_id' => $invoiceDoc->id]), [
                'file' => NativeFileFixtures::upload('commercial-invoice-merged.pdf', 120),
                'document_number' => 'INV-2026-MERGED',
            ])
            ->assertRedirect();

        $mtcAttachment = $this->attachValidatedMtc($shipment);

        $response = $this->actingAs($this->purchasing)
            ->get(route('purchasing.purchase-orders.show', $po));

        $response->assertOk()
            ->assertSee('id="po-documents"', false)
            ->assertSee('id="sec-import-docs"', false)
            ->assertSee('id="sec-mtc"', false)
            ->assertSee('data-po-mtc', false)
            ->assertSee('id="poDocsReadOnlyBanner"', false)
            ->assertSee($shipment->shipment_number)
            ->assertSee('commercial-invoice-merged.pdf')
            ->assertSee($mtcAttachment->file_name)
            ->assertSee(route('attachments.show', $mtcAttachment), false)
            ->assertDontSee('id="po-mtc"', false)
            ->assertDontSee('po-doc-card', false)
            ->assertDontSee('border-dashed', false)
            ->assertDontSee('id="docProgressBar"', false)
            ->assertDontSee('id="allDocsAlert"', false);
    }

    public function test_supplier_po_show_displays_infor_import_documents_and_shipment_mtc_with_strict_ownership(): void
    {
        config([
            'procurement.shipment_mtc_enabled' => true,
            'procurement.require_sales_contract_before_shipment' => false,
            'procurement.require_ready_to_ship_for_shipment' => false,
            'procurement.require_commercial_invoice_for_shipment' => false,
        ]);

        [$po, $shipment] = $this->createPoWithShipment();
        $mtcAttachment = $this->attachValidatedMtc($shipment);

        $ownerResponse = $this->actingAs($this->supplier)
            ->get(route('supplier.purchase-orders.show', $po));

        $ownerResponse->assertOk()
            ->assertSee('id="po-documents"', false)
            ->assertSee('id="sec-import-docs"', false)
            ->assertSee('id="sec-mtc"', false)
            ->assertSee('data-po-mtc', false)
            ->assertSee($shipment->shipment_number)
            ->assertSee($mtcAttachment->file_name)
            ->assertSee(route('supplier.shipments.show', $shipment), false)
            ->assertSee(route('attachments.show', $mtcAttachment), false)
            ->assertDontSee('po-doc-card', false)
            ->assertDontSee('border-dashed', false);

        $this->actingAs($this->otherSupplier)
            ->get(route('supplier.purchase-orders.show', $po))
            ->assertForbidden();
    }

    public function test_mtc_section_shows_empty_row_when_enabled_and_hides_only_when_disabled_with_no_files(): void
    {
        config([
            'procurement.shipment_mtc_enabled' => true,
            'procurement.require_sales_contract_before_shipment' => false,
            'procurement.require_ready_to_ship_for_shipment' => false,
            'procurement.require_commercial_invoice_for_shipment' => false,
        ]);

        [$po, $shipment] = $this->createPoWithShipment();

        $this->actingAs($this->purchasing)
            ->get(route('purchasing.purchase-orders.show', $po))
            ->assertOk()
            ->assertSee('id="sec-mtc"', false)
            ->assertSee(__('shipments.mtc.none'))
            ->assertSee(route('purchasing.shipments.show', $shipment), false);

        $this->actingAs($this->supplier)
            ->get(route('supplier.purchase-orders.show', $po))
            ->assertOk()
            ->assertSee('id="sec-mtc"', false)
            ->assertSee(__('shipments.mtc.none'))
            ->assertSee(route('supplier.shipments.show', $shipment), false);

        config(['procurement.shipment_mtc_enabled' => false]);

        $this->actingAs($this->purchasing)
            ->get(route('purchasing.purchase-orders.show', $po))
            ->assertOk()
            ->assertDontSee('id="sec-mtc"', false);

        $this->actingAs($this->supplier)
            ->get(route('supplier.purchase-orders.show', $po))
            ->assertOk()
            ->assertDontSee('id="sec-mtc"', false);

        $existingMtc = $this->attachValidatedMtc($shipment);

        $this->actingAs($this->purchasing)
            ->get(route('purchasing.purchase-orders.show', $po))
            ->assertOk()
            ->assertSee('id="sec-mtc"', false)
            ->assertSee($existingMtc->file_name);

        $this->actingAs($this->supplier)
            ->get(route('supplier.purchase-orders.show', $po))
            ->assertOk()
            ->assertSee('id="sec-mtc"', false)
            ->assertSee($existingMtc->file_name);
    }

    public function test_merged_po_show_pages_perform_no_database_writes_on_get(): void
    {
        config([
            'procurement.shipment_mtc_enabled' => true,
            'procurement.require_sales_contract_before_shipment' => false,
            'procurement.require_ready_to_ship_for_shipment' => false,
            'procurement.require_commercial_invoice_for_shipment' => false,
        ]);

        [$po, $shipment] = $this->createPoWithShipment();
        $this->attachValidatedMtc($shipment);

        DB::flushQueryLog();
        DB::enableQueryLog();

        $this->actingAs($this->purchasing)->get(route('purchasing.purchase-orders.show', $po))->assertOk();
        $this->actingAs($this->supplier)->get(route('supplier.purchase-orders.show', $po))->assertOk();

        $queries = DB::getQueryLog();
        DB::disableQueryLog();

        $writes = array_values(array_filter($queries, static function (array $entry): bool {
            return (bool) preg_match('/^\s*(insert|update|delete|replace)\b/i', $entry['query'] ?? '');
        }));

        $this->assertSame([], $writes, 'GET PO show pages must not write to the database.');
    }

    /**
     * @return array{0: PurchaseOrder, 1: Shipment}
     */
    private function createPoWithShipment(): array
    {
        $pr = $this->createRequisition([
            ['quantity' => 5, 'weight_needed' => 4],
        ]);
        $quotation = $this->createQuotation($pr, [['price_per_kg' => 3.5]], supplier: $this->supplier);
        $awards = app(PrItemAwardService::class)->awardBatch(
            $pr,
            [$pr->items[0]->id => $quotation->items[0]->id],
            $this->purchasing
        );

        /** @var PurchaseOrder $po */
        $po = app(PurchaseOrderGenerationService::class)
            ->generateFromAwards($awards->pluck('id')->all(), $this->purchasing, [
                'estimated_arrival' => now()->addDays(14)->toDateString(),
                'port_of_discharge' => array_key_first(LogisticsTerms::portOptions()),
            ])
            ->firstOrFail();

        $award = $po->awards()->firstOrFail();
        $shipmentService = app(ShipmentService::class);
        $draft = $shipmentService->createDraft($this->supplier);
        $shipmentService->syncDraftItems($draft, [[
            'purchase_order_id' => $po->id,
            'quotation_item_id' => $award->quotation_item_id,
            'shipped_qty' => 2,
            'actual_weight_kg' => 8.0,
        ]], $this->supplier);

        $submitted = $shipmentService->submitShipment($draft, ['user_id' => $this->supplier->id]);

        return [$po->fresh(['documents']), $submitted->fresh(['documents', 'mtcAttachments'])];
    }
}
