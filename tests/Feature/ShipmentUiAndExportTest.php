<?php

namespace Tests\Feature;

use App\Exports\ShipmentsExport;
use App\Models\User;
use App\Services\ShipmentService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ShipmentUiAndExportTest extends TestCase
{
    use RefreshDatabase;

    private User $purchasing;

    private User $supplierA;

    private User $supplierB;

    private ShipmentService $shipmentService;

    protected function setUp(): void
    {
        parent::setUp();

        $this->purchasing = User::factory()->create(['role' => 'purchasing', 'is_active' => true]);
        $this->supplierA = User::factory()->create(['role' => 'supplier', 'is_active' => true, 'name' => 'Supplier Alpha']);
        $this->supplierB = User::factory()->create(['role' => 'supplier', 'is_active' => true, 'name' => 'Supplier Beta']);
        $this->shipmentService = app(ShipmentService::class);
    }

    public function test_purchasing_shipments_grid_returns_typed_json(): void
    {
        $shipment = $this->shipmentService->createDraft($this->supplierA, [
            'notes' => 'Test Consignment',
            'shipment_date' => now()->toDateString(),
            'estimated_arrival_date' => now()->addDays(10)->toDateString(),
        ]);

        $response = $this->actingAs($this->purchasing)
            ->getJson(route('purchasing.shipments.grid-data'));

        $response->assertOk()
            ->assertJsonStructure([
                'meta' => ['version', 'mode'],
                'pagination' => ['page', 'per_page', 'total', 'last_page'],
                'data' => [
                    '*' => [
                        'id',
                        'cells' => [
                            'shipment_number',
                            'supplier_name',
                            'consolidated_pos',
                            'items_count',
                            'actual_weight',
                            'shipment_date',
                            'estimated_arrival',
                            'actual_arrival',
                            'status',
                        ],
                        'actions',
                    ],
                ],
            ]);

        $this->assertSame($shipment->shipment_number, $response->json('data.0.cells.shipment_number.raw'));
        $this->assertSame('Supplier Alpha', $response->json('data.0.cells.supplier_name.formatted'));
    }

    public function test_supplier_shipments_grid_enforces_supplier_isolation(): void
    {
        $shipmentA = $this->shipmentService->createDraft($this->supplierA, [
            'notes' => 'Supplier A shipment',
        ]);
        $shipmentB = $this->shipmentService->createDraft($this->supplierB, [
            'notes' => 'Supplier B shipment',
        ]);

        $response = $this->actingAs($this->supplierA)
            ->getJson(route('supplier.shipments.grid-data'));

        $response->assertOk();
        $data = $response->json('data');

        $this->assertCount(1, $data);
        $this->assertSame($shipmentA->shipment_number, $data[0]['cells']['shipment_number']['raw']);
        $this->assertStringNotContainsString($shipmentB->shipment_number, json_encode($data));
    }

    public function test_supplier_shipments_index_draft_action_buttons_render_submit_and_more_dropdown(): void
    {
        $this->shipmentService->createDraft($this->supplierA, [
            'notes' => 'Draft consignment action test',
        ]);

        // SSR index renders the ADASI AG Grid shell without legacy DataTables or redundant SSR row fetching
        $ssrResponse = $this->actingAs($this->supplierA)->get(route('supplier.shipments.index'));
        $ssrResponse->assertOk()
            ->assertSee('id="supplierShipmentsGrid"', false)
            ->assertSee('data-adasi-ag-grid', false)
            ->assertSee('data-grid-table-key="supplier.shipments"', false)
            ->assertDontSee('new DataTable(', false);

        // AG Grid endpoint emits typed draft actions (submit_draft, detail, edit_draft, cancel_shipment)
        $gridResponse = $this->actingAs($this->supplierA)
            ->getJson(route('supplier.shipments.grid-data'))
            ->assertOk();
        $gridActions = collect($gridResponse->json('data.0.actions'))->keyBy('key');
        $this->assertSame('Submit', $gridActions->get('submit_draft')['label'] ?? null);
        $this->assertSame('POST', $gridActions->get('submit_draft')['method'] ?? null);
        $this->assertTrue((bool) ($gridActions->get('submit_draft')['primary'] ?? false));
        $this->assertTrue((bool) ($gridActions->get('submit_draft')['confirm'] ?? false));
        $this->assertSame(__('shipments.confirmations.submit.title'), $gridActions->get('submit_draft')['confirm_title'] ?? null);
        $this->assertSame('View details', $gridActions->get('detail')['label'] ?? null);
        $this->assertSame('Edit draft', $gridActions->get('edit_draft')['label'] ?? null);
        $this->assertSame('Cancel shipment', $gridActions->get('cancel_shipment')['label'] ?? null);
        $this->assertSame('danger', $gridActions->get('cancel_shipment')['tone'] ?? null);
        $this->assertTrue((bool) ($gridActions->get('cancel_shipment')['confirm'] ?? false));
    }

    public function test_purchasing_can_dispatch_shipments_excel_export(): void
    {
        $response = $this->actingAs($this->purchasing)
            ->postJson(route('purchasing.export.shipments', [
                'status' => 'draft',
            ]), [
                'X-Requested-With' => 'XMLHttpRequest',
            ]);

        $response->assertStatus(202)
            ->assertJsonStructure([
                'message',
                'export_job_id',
                'exports_url',
                'status_url',
                'cancel_url',
            ]);

        $this->assertDatabaseHas('export_jobs', [
            'export_class' => ShipmentsExport::class,
            'user_id' => $this->purchasing->id,
        ]);
    }

    public function test_supplier_draft_actions_localize_without_changing_submission_destinations(): void
    {
        $draft = $this->shipmentService->createDraft($this->supplierA);
        $this->supplierA->preference()->create([...config('user_preferences.defaults'), 'locale' => 'id']);

        $response = $this->actingAs($this->supplierA)
            ->getJson(route('supplier.shipments.grid-data'))
            ->assertOk();

        $actions = collect($response->json('data.0.actions'))->keyBy('key');
        $this->assertSame('Ajukan', $actions->get('submit_draft')['label'] ?? null);
        $this->assertSame('Lihat detail', $actions->get('detail')['label'] ?? null);
        $this->assertSame('Ubah draf', $actions->get('edit_draft')['label'] ?? null);
        $this->assertSame('Batalkan pengiriman', $actions->get('cancel_shipment')['label'] ?? null);
        $this->assertStringContainsString(route('supplier.shipments.submit', $draft, false), (string) ($actions->get('submit_draft')['url'] ?? ''));
        $this->assertStringContainsString(route('supplier.shipments.cancel', $draft, false), (string) ($actions->get('cancel_shipment')['url'] ?? ''));
        $this->assertSame('draft', $draft->fresh()->status);
    }

    public function test_shipments_export_produces_mapped_rows(): void
    {
        $shipment = $this->shipmentService->createDraft($this->supplierA, [
            'notes' => 'Export test consignment notes',
            'shipment_date' => now()->toDateString(),
            'estimated_arrival_date' => now()->addDays(7)->toDateString(),
        ]);

        $export = new ShipmentsExport(
            supplierId: $this->supplierA->id,
            status: 'draft',
            search: 'Export test consignment'
        );

        $collection = $export->collection();
        $this->assertCount(1, $collection);

        $row = $collection->first();
        $this->assertSame($shipment->shipment_number, $row[0]);
        $this->assertSame('Supplier Alpha', $row[1]);
        $this->assertSame('Draft', $row[9]);
        $this->assertSame('Export test consignment notes', $row[10]);
    }

    public function test_purchasing_shipments_index_filters_by_shipment_date_range(): void
    {
        $shpEarly = $this->shipmentService->createDraft($this->supplierA, [
            'notes' => 'Early Shipment',
            'shipment_date' => '2026-05-10',
            'estimated_arrival_date' => '2026-05-20',
        ]);
        $shpLate = $this->shipmentService->createDraft($this->supplierA, [
            'notes' => 'Late Shipment',
            'shipment_date' => '2026-08-15',
            'estimated_arrival_date' => '2026-08-25',
        ]);

        $response = $this->actingAs($this->purchasing)
            ->getJson(route('purchasing.shipments.grid-data', [
                'date_from' => '2026-08-01',
                'date_to' => '2026-08-31',
            ]));

        $response->assertOk();
        $data = $response->json('data');
        $this->assertCount(1, $data);
        $this->assertSame($shpLate->shipment_number, $data[0]['cells']['shipment_number']['raw']);
        $this->assertStringNotContainsString($shpEarly->shipment_number, json_encode($data));
    }

    public function test_supplier_shipments_index_filters_by_shipment_date_range(): void
    {
        $shpEarly = $this->shipmentService->createDraft($this->supplierA, [
            'notes' => 'Supplier Early Shipment',
            'shipment_date' => '2026-05-10',
            'estimated_arrival_date' => '2026-05-20',
        ]);
        $shpLate = $this->shipmentService->createDraft($this->supplierA, [
            'notes' => 'Supplier Late Shipment',
            'shipment_date' => '2026-08-15',
            'estimated_arrival_date' => '2026-08-25',
        ]);

        $response = $this->actingAs($this->supplierA)
            ->getJson(route('supplier.shipments.grid-data', [
                'date_from' => '2026-08-01',
                'date_to' => '2026-08-31',
            ]));

        $response->assertOk();
        $data = $response->json('data');
        $this->assertCount(1, $data);
        $this->assertSame($shpLate->shipment_number, $data[0]['cells']['shipment_number']['raw']);
        $this->assertStringNotContainsString($shpEarly->shipment_number, json_encode($data));
    }

    public function test_custom_calendar_components_are_rendered_in_shipment_views(): void
    {
        $createBlade = file_get_contents(resource_path('views/supplier/shipments/create.blade.php'));
        $this->assertStringContainsString('x-ui.date-picker', $createBlade);
        $this->assertStringContainsString('id="shipmentDate"', $createBlade);
        $this->assertStringContainsString('id="estimatedArrivalDate"', $createBlade);

        $shipment = $this->shipmentService->createDraft($this->supplierA, [
            'notes' => 'Test Show Consignment',
        ]);
        $shipment->update(['status' => 'submitted']);
        $showResponse = $this->actingAs($this->purchasing)->get(route('purchasing.shipments.show', $shipment));
        $showResponse->assertOk()
            ->assertSee('data-adasi-date-picker', false)
            ->assertSee('id="actual_arrival_date"', false);

        // Grid-first: Purchasing filters shipment dates in the grid's date filter cells, not a filter bar.
        $purchasingIndexResponse = $this->actingAs($this->purchasing)->get(route('purchasing.shipments.index'));
        $purchasingIndexResponse->assertOk()
            ->assertSee('data-grid-command-bar', false)
            ->assertDontSee('id="shipmentDateRange"', false);
        $this->assertMatchesRegularExpression('/"field":"shipment_date"[^}]*"filter":"date"/', $purchasingIndexResponse->getContent());

        $supplierIndexResponse = $this->actingAs($this->supplierA)->get(route('supplier.shipments.index'));
        $supplierIndexResponse->assertOk()
            ->assertSee('data-grid-command-bar', false)
            ->assertDontSee('id="supplierShipmentDateRange"', false);
        $this->assertMatchesRegularExpression('/"field":"shipment_date"[^}]*"filter":"date"/', $supplierIndexResponse->getContent());
    }

    public function test_supplier_shipment_submission_triggers_confirmation_alert_guard(): void
    {
        $createBlade = file_get_contents(resource_path('views/supplier/shipments/create.blade.php'));
        $this->assertStringContainsString('id="btnSubmitShipment"', $createBlade);
        $this->assertStringContainsString('window.AdasiAlert.confirm', $createBlade);
        $this->assertStringContainsString('shipments.confirmations.submit.title', $createBlade);
        $this->assertStringContainsString("actionInput.value = 'submit'", $createBlade);

        $showBlade = file_get_contents(resource_path('views/supplier/shipments/show.blade.php'));
        $this->assertStringContainsString('id="btnConfirmSubmit"', $showBlade);
        $this->assertStringContainsString('window.AdasiAlert.confirm', $showBlade);
        $this->assertStringContainsString('shipments.confirmations.submit.title', $showBlade);

        $indexBlade = file_get_contents(resource_path('views/supplier/shipments/index.blade.php'));
        $this->assertStringContainsString('adasi:ag-grid:action', $indexBlade);
        $this->assertStringContainsString('AdasiAlert.warning', $indexBlade);
        $this->assertStringContainsString('shipments.copy.commercial_invoice_required_before_submit', $indexBlade);

        $draft = $this->shipmentService->createDraft($this->supplierA);
        $gridResponse = $this->actingAs($this->supplierA)
            ->getJson(route('supplier.shipments.grid-data'))
            ->assertOk();
        $submitAction = collect($gridResponse->json('data.0.actions'))->firstWhere('key', 'submit_draft');
        $this->assertIsArray($submitAction);
        $this->assertTrue((bool) ($submitAction['confirm'] ?? false));
        $this->assertSame(__('shipments.confirmations.submit.title'), $submitAction['confirm_title'] ?? null);
        $this->assertSame(__('shipments.confirmations.submit.body'), $submitAction['confirm_message'] ?? null);

        $this->assertSame('Submit Shipment Delivery?', __('shipments.confirmations.submit.title', [], 'en'));
        $this->assertSame('Ajukan Pengiriman Barang?', __('shipments.confirmations.submit.title', [], 'id'));
    }
}
