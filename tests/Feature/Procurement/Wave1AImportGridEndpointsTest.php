<?php

namespace Tests\Feature\Procurement;

use App\Models\ExchangeRate;
use App\Models\MaterialMaster;
use App\Models\Period;
use App\Models\PurchaseOrder;
use App\Models\PurchaseRequisition;
use App\Models\Quotation;
use App\Models\Shipment;
use App\Models\ShipmentDocument;
use App\Models\ShipmentItem;
use App\Models\SupplierScope;
use App\Models\User;
use App\Models\UserTableView;
use App\Services\ShipmentService;
use App\Support\BusinessTime;
use App\Support\Grid\TableViewRegistry;
use App\Support\PurchasingNavigation;
use Database\Seeders\MaterialHsCodeMasterSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class Wave1AImportGridEndpointsTest extends TestCase
{
    use RefreshDatabase;

    private User $purchasing;

    private User $otherPurchasing;

    private User $finance;

    private User $supplierAlpha;

    private User $supplierBeta;

    private User $localOnlySupplier;

    private Period $periodMonthly;

    private Period $periodAnnual;

    private ExchangeRate $usdRate;

    protected function setUp(): void
    {
        parent::setUp();

        $this->purchasing = User::factory()->create([
            'role' => 'purchasing',
            'is_active' => true,
            'account_status' => User::ACCOUNT_STATUS_ACTIVE,
            'name' => 'Buyer Primary',
        ]);
        $this->otherPurchasing = User::factory()->create([
            'role' => 'purchasing',
            'is_active' => true,
            'account_status' => User::ACCOUNT_STATUS_ACTIVE,
            'name' => 'Buyer Secondary',
        ]);
        $this->finance = User::factory()->create([
            'role' => 'finance',
            'is_active' => true,
            'account_status' => User::ACCOUNT_STATUS_ACTIVE,
        ]);

        $this->supplierAlpha = User::factory()->create([
            'role' => 'supplier',
            'is_active' => true,
            'account_status' => User::ACCOUNT_STATUS_ACTIVE,
            'name' => 'Alpha Steel International',
        ]);
        $this->supplierBeta = User::factory()->create([
            'role' => 'supplier',
            'is_active' => true,
            'account_status' => User::ACCOUNT_STATUS_ACTIVE,
            'name' => 'Beta Alloys Global',
        ]);
        $this->localOnlySupplier = User::factory()->create([
            'role' => 'supplier',
            'is_active' => true,
            'account_status' => User::ACCOUNT_STATUS_ACTIVE,
            'name' => 'Local Only Vendor',
        ]);

        SupplierScope::query()->updateOrCreate(['supplier_id' => $this->supplierAlpha->id, 'scope' => 'import']);
        SupplierScope::query()->updateOrCreate(['supplier_id' => $this->supplierBeta->id, 'scope' => 'import']);
        SupplierScope::query()->where('supplier_id', $this->localOnlySupplier->id)->delete();
        SupplierScope::query()->create(['supplier_id' => $this->localOnlySupplier->id, 'scope' => 'local']);

        $this->periodMonthly = Period::create([
            'name' => 'November 2026',
            'month' => 11,
            'year' => 2026,
            'status' => 'open',
            'created_by' => $this->purchasing->id,
        ]);
        $this->periodAnnual = Period::create([
            'name' => 'Annual 2026',
            'month' => null,
            'year' => 2026,
            'status' => 'open',
            'created_by' => $this->purchasing->id,
        ]);

        $this->usdRate = ExchangeRate::create([
            'currency' => 'USD',
            'rate_to_idr' => 16000,
            'valid_from' => BusinessTime::today()->subDays(5)->toDateString(),
            'created_by' => $this->purchasing->id,
        ]);
    }

    private function createPr(array $overrides = []): PurchaseRequisition
    {
        $pr = PurchaseRequisition::create([
            'period_id' => ($overrides['period'] ?? $this->periodMonthly)->id,
            'created_by' => ($overrides['creator'] ?? $this->purchasing)->id,
            'pr_number' => array_key_exists('pr_number', $overrides) ? $overrides['pr_number'] : ('REQ/11/2026/'.random_int(100, 999)),
            'notes' => $overrides['notes'] ?? null,
            'status' => $overrides['status'] ?? 'submitted',
            'port_of_discharge' => array_key_exists('port_of_discharge', $overrides) ? $overrides['port_of_discharge'] : 'TANJUNG_PRIOK',
            'incoterm' => array_key_exists('incoterm', $overrides) ? $overrides['incoterm'] : 'CIF',
        ]);

        $items = $overrides['items'] ?? [[
            'hs_code' => '7228.30.10',
            'material_name' => 'SKD11 Tool Steel',
            'quantity' => 2,
            'shape' => 'Flat',
            'thickness' => 10,
            'width' => 100,
            'length' => 500,
            'weight_needed' => 25.5,
            'remark' => 'Standard tolerance',
        ]];

        foreach ($items as $item) {
            $pr->items()->create($item);
        }

        return $pr;
    }

    private function createPoForSupplier(User $supplier, array $overrides = []): PurchaseOrder
    {
        $period = $overrides['period'] ?? $this->periodMonthly;
        $pr = $this->createPr([
            'period' => $period,
            'pr_number' => $overrides['pr_number'] ?? ('REQ/PO/'.uniqid()),
            'status' => 'completed',
        ]);
        $prItem = $pr->items()->firstOrFail();

        $currency = $overrides['currency'] ?? 'USD';
        $rate = array_key_exists('rate', $overrides) ? $overrides['rate'] : $this->usdRate;

        $quotation = Quotation::create([
            'pr_id' => $pr->id,
            'supplier_id' => $supplier->id,
            'exchange_rate_id' => $rate?->id,
            'currency' => $currency,
            'status' => 'accepted',
            'submitted_at' => now(),
        ]);
        $quotation->items()->create([
            'pr_item_id' => $prItem->id,
            'price_per_kg' => 2.0,
            'amount' => $overrides['amount'] ?? '100.00',
        ]);

        $po = PurchaseOrder::create([
            'supplier_id' => $supplier->id,
            'currency' => $currency,
            'exchange_rate_id' => $rate?->id,
            'po_number' => $overrides['po_number'] ?? ('PO/'.uniqid()),
            'status' => $overrides['status'] ?? 'active',
            'created_by' => $this->purchasing->id,
            'estimated_arrival' => $overrides['estimated_arrival'] ?? BusinessTime::today()->addDays(10)->toDateString(),
            'notes' => $overrides['notes'] ?? null,
        ]);
        $po->quotations()->attach($quotation->id);

        return $po;
    }

    /**
     * Assert that no cell value in a GridResponse `data[]` payload contains raw HTML tags.
     *
     * @param  array<string, mixed>  $json
     */
    private function assertZeroRawHtmlInGridCells(array $json): void
    {
        foreach ($json['data'] ?? [] as $row) {
            foreach ($row['cells'] ?? [] as $colKey => $cell) {
                $serialized = json_encode($cell, JSON_THROW_ON_ERROR);
                $this->assertDoesNotMatchRegularExpression(
                    '/<(?:span|div|a|button|form|table|td|tr|ul|li|i|svg|img)\b/i',
                    $serialized,
                    "Grid cell [{$colKey}] must emit typed data, never raw HTML."
                );
            }
        }
    }

    public function test_all_wave_1a_grid_and_preview_endpoints_enforce_auth_role_scope_hashids_and_no_store(): void
    {
        $pr = $this->createPr(['pr_number' => 'REQ/11/2026/001']);

        $purchasingUrls = [
            route('purchasing.requisitions.grid-data'),
            route('purchasing.requisitions.items-preview', $pr),
            route('purchasing.shipments.grid-data'),
        ];
        $supplierUrls = [
            route('supplier.shipments.grid-data'),
            route('supplier.purchase-orders.grid-data'),
            route('supplier.quotations.period.grid-data', $this->periodMonthly),
        ];

        foreach ([...$purchasingUrls, ...$supplierUrls] as $url) {
            $this->getJson($url)->assertUnauthorized();
        }

        // Cross-role and local-only supplier rejections
        foreach ($purchasingUrls as $url) {
            $this->actingAs($this->supplierAlpha)->getJson($url)->assertForbidden();
            $this->actingAs($this->finance)->getJson($url)->assertForbidden();
        }
        foreach ($supplierUrls as $url) {
            $this->actingAs($this->purchasing)->getJson($url)->assertForbidden();
            $this->actingAs($this->finance)->getJson($url)->assertForbidden();
            $this->actingAs($this->localOnlySupplier)->getJson($url)->assertForbidden();
        }

        // Hashids & route constraints
        $this->actingAs($this->purchasing)
            ->getJson('/purchasing/requisitions/'.$pr->id.'/items-preview')
            ->assertNotFound();
        $this->actingAs($this->purchasing)
            ->getJson(route('purchasing.shipments.grid-data', ['supplier_id' => $this->supplierAlpha->id]))
            ->assertNotFound();
        $this->actingAs($this->supplierAlpha)
            ->getJson('/supplier/quotations/period/not-a-number/grid-data')
            ->assertNotFound();

        // Cache-Control: no-store, private on all 6 endpoints
        foreach ($purchasingUrls as $url) {
            $cacheControl = (string) $this->actingAs($this->purchasing)->getJson($url)->assertOk()->headers->get('Cache-Control');
            $this->assertStringContainsString('no-store', $cacheControl);
            $this->assertStringContainsString('private', $cacheControl);
        }
        foreach ($supplierUrls as $url) {
            $cacheControl = (string) $this->actingAs($this->supplierAlpha)->getJson($url)->assertOk()->headers->get('Cache-Control');
            $this->assertStringContainsString('no-store', $cacheControl);
            $this->assertStringContainsString('private', $cacheControl);
        }

        // PurchasingNavigation classifies both grid-data and items-preview as non-navigable data endpoints
        $this->assertTrue(PurchasingNavigation::isDataEndpointUrl('/purchasing/requisitions/grid-data'));
        $this->assertTrue(PurchasingNavigation::isDataEndpointUrl('/purchasing/requisitions/'.$pr->getRouteKey().'/items-preview'));
        $this->assertFalse(PurchasingNavigation::isSafeUrl('/purchasing/requisitions/'.$pr->getRouteKey().'/items-preview'));
        $this->assertTrue(PurchasingNavigation::isDataEndpointUrl('/purchasing/shipments/grid-data'));
    }

    public function test_purchasing_requisitions_grid_qbe_multisort_items_preview_and_draft_json_actions(): void
    {
        $prDraft = $this->createPr([
            'period' => $this->periodAnnual,
            'creator' => $this->purchasing,
            'pr_number' => 'REQ/2026/A-001',
            'status' => 'draft',
            'notes' => 'Urgent <script>alert(1)</script> die block',
            'items' => [
                [
                    'hs_code' => '7228.30.10',
                    'material_name' => 'SKD61 <img src=x onerror=alert(1)>',
                    'quantity' => 3,
                    'shape' => 'Round',
                    'd_outer' => 80,
                    'length' => 500,
                    'weight_needed' => 20.0,
                    'remark' => 'Ultrasonic checked',
                ],
                [
                    'hs_code' => '7228.30.90',
                    'material_name' => 'S45C Plate',
                    'quantity' => 2,
                    'shape' => 'Flat',
                    'thickness' => 15,
                    'width' => 200,
                    'length' => 400,
                    'weight_needed' => 10.0,
                    'remark' => null,
                ],
            ],
        ]);
        $prDraft->invitedSuppliers()->attach($this->supplierAlpha->id, ['invited_at' => now()]);

        $prBidding = $this->createPr([
            'period' => $this->periodMonthly,
            'creator' => $this->otherPurchasing,
            'pr_number' => 'REQ/11/2026/B-002',
            'status' => 'bidding',
            'notes' => 'Monthly production run',
            'items' => [
                [
                    'hs_code' => '7209.16.00',
                    'material_name' => 'NAK80 Block',
                    'quantity' => 1,
                    'shape' => 'Flat',
                    'thickness' => 30,
                    'width' => 300,
                    'length' => 300,
                    'weight_needed' => 200.0,
                ],
            ],
        ]);

        // 1. SSR renders AG Grid + PR Items Preview Drawer without DataTables CDN
        $ssr = $this->actingAs($this->purchasing)
            ->get(route('purchasing.requisitions.index'))
            ->assertOk()
            ->assertSee('data-adasi-ag-grid', false)
            ->assertSee('data-grid-table-key="purchasing.purchase_requisitions"', false)
            ->assertSee('data-pr-items-preview-drawer', false)
            ->assertDontSee('cdn.datatables.net/3.1.5', false);
        $this->assertStringNotContainsString('ui-col-data-name', $ssr->getContent());

        // 2. Grid endpoint returns zero raw HTML, totals, Smart Panel + Items Preview URLs, and multi-sort
        $grid = $this->actingAs($this->purchasing)
            ->getJson(route('purchasing.requisitions.grid-data', [
                'sort' => [
                    ['col' => 'total_kg', 'dir' => 'desc'],
                    ['col' => 'pr_number', 'dir' => 'asc'],
                ],
            ]))
            ->assertOk()
            ->assertJsonPath('pagination.total', 2)
            ->assertJsonPath('meta.sort.0.col', 'total_kg')
            ->assertJsonPath('meta.sort.0.dir', 'desc')
            ->assertJsonPath('data.0.cells.pr_number.raw', 'REQ/11/2026/B-002')
            ->assertJsonPath('data.1.cells.pr_number.raw', 'REQ/2026/A-001')
            ->assertJsonPath('totals.item_count.raw', '3')
            ->assertJsonPath('totals.total_kg.raw', '280.0000');

        $this->assertZeroRawHtmlInGridCells($grid->json());
        $this->assertStringContainsString('/context-panel/import-pr/'.$prDraft->getRouteKey(), (string) $grid->json('data.1.meta.smart_panel_url'));
        $this->assertStringContainsString('/purchasing/requisitions/'.$prDraft->getRouteKey().'/items-preview', (string) $grid->json('data.1.meta.items_preview_url'));
        $draftActions = collect($grid->json('data.1.actions'))->keyBy('key');
        $this->assertSame('PUT', $draftActions->get('submit_draft')['method'] ?? null);
        $this->assertSame('DELETE', $draftActions->get('delete')['method'] ?? null);
        $this->assertSame('danger', $draftActions->get('delete')['tone'] ?? null);

        // 3. QBE filters on period_name (annual & monthly display label), item_count, total_kg, creator_name, notes
        $this->actingAs($this->purchasing)
            ->getJson(route('purchasing.requisitions.grid-data', [
                'filters' => [
                    'period_name' => ['op' => 'contains', 'val' => '11/2026'],
                ],
            ]))
            ->assertOk()
            ->assertJsonPath('pagination.total', 1)
            ->assertJsonPath('data.0.cells.pr_number.raw', 'REQ/11/2026/B-002');

        $this->actingAs($this->purchasing)
            ->getJson(route('purchasing.requisitions.grid-data', [
                'filters' => [
                    'period_name' => ['op' => 'eq', 'val' => '2026'],
                    'item_count' => ['op' => 'gte', 'val' => '2'],
                    'invited_suppliers_count' => ['op' => 'eq', 'val' => '1'],
                    'notes' => ['op' => 'contains', 'val' => 'die block'],
                ],
            ]))
            ->assertOk()
            ->assertJsonPath('pagination.total', 1)
            ->assertJsonPath('data.0.cells.pr_number.raw', 'REQ/2026/A-001');

        // 4. Items preview JSON returns accurate BCMath totals and exact unescaped raw material text (rendered via textContent)
        $preview = $this->actingAs($this->purchasing)
            ->getJson(route('purchasing.requisitions.items-preview', $prDraft))
            ->assertOk()
            ->assertJsonPath('pr_number', 'REQ/2026/A-001')
            ->assertJsonPath('summary.item_count', 2)
            ->assertJsonPath('summary.total_qty', 5)
            ->assertJsonPath('summary.total_weight_kg', '80.0000')
            ->assertJsonPath('items.0.material_name', 'SKD61 <img src=x onerror=alert(1)>');
        $this->assertStringContainsString('/purchasing/requisitions/'.$prDraft->getRouteKey(), (string) $preview->json('detail_url'));

        // 5. Draft JSON actions: non-owner receives 403 JSON; owner can delete draft via DELETE JSON
        $this->actingAs($this->otherPurchasing)
            ->deleteJson(route('purchasing.requisitions.destroy', $prDraft))
            ->assertForbidden()
            ->assertJsonPath('success', false);

        $this->actingAs($this->purchasing)
            ->deleteJson(route('purchasing.requisitions.destroy', $prDraft))
            ->assertOk()
            ->assertJsonPath('success', true);
        $this->assertSoftDeleted('purchase_requisitions', ['id' => $prDraft->id]);
    }

    public function test_purchasing_and_supplier_shipments_grids_enforce_isolation_bcmath_weights_and_draft_json_actions(): void
    {
        $poAlpha = $this->createPoForSupplier($this->supplierAlpha, ['po_number' => 'PO/11/2026/ALPHA']);
        $poBeta = $this->createPoForSupplier($this->supplierBeta, ['po_number' => 'PO/11/2026/BETA']);
        $qiAlpha = $poAlpha->quotations()->first()->items()->first();
        $qiBeta = $poBeta->quotations()->first()->items()->first();

        $shipmentService = app(ShipmentService::class);
        $shpAlpha = $shipmentService->createDraft($this->supplierAlpha, [
            'supplier_reference' => 'REF-ALPHA-01',
            'notes' => 'Alpha consignment <b>safe</b>',
            'shipment_date' => '2026-11-10',
            'estimated_arrival_date' => '2026-11-25',
        ]);
        ShipmentItem::create([
            'shipment_id' => $shpAlpha->id,
            'purchase_order_id' => $poAlpha->id,
            'quotation_item_id' => $qiAlpha->id,
            'shipped_qty' => 10,
            'actual_weight_kg' => '45.2500',
        ]);

        $shpBeta = $shipmentService->createDraft($this->supplierBeta, [
            'supplier_reference' => 'REF-BETA-99',
            'notes' => 'Beta confidential shipment',
            'shipment_date' => '2026-11-12',
            'estimated_arrival_date' => '2026-11-28',
        ]);
        ShipmentItem::create([
            'shipment_id' => $shpBeta->id,
            'purchase_order_id' => $poBeta->id,
            'quotation_item_id' => $qiBeta->id,
            'shipped_qty' => 25,
            'actual_weight_kg' => '120.5000',
        ]);

        // Purchasing sees both shipments with typed cells, zero raw HTML, QBE, and multi-sort
        $purchGrid = $this->actingAs($this->purchasing)
            ->getJson(route('purchasing.shipments.grid-data', [
                'sort' => [
                    ['col' => 'actual_weight', 'dir' => 'desc'],
                    ['col' => 'shipment_number', 'dir' => 'asc'],
                ],
            ]))
            ->assertOk()
            ->assertJsonPath('pagination.total', 2)
            ->assertJsonPath('meta.sort.0.col', 'actual_weight')
            ->assertJsonPath('data.0.cells.shipment_number.raw', $shpBeta->shipment_number)
            ->assertJsonPath('data.0.cells.actual_weight.raw', '120.5000')
            ->assertJsonPath('data.1.cells.shipment_number.raw', $shpAlpha->shipment_number)
            ->assertJsonPath('data.1.cells.actual_weight.raw', '45.2500')
            ->assertJsonPath('totals.total_qty.raw', '35')
            ->assertJsonPath('totals.actual_weight.raw', '165.7500');
        $this->assertZeroRawHtmlInGridCells($purchGrid->json());
        $this->assertSame(['PO/11/2026/ALPHA'], $purchGrid->json('data.1.cells.consolidated_pos.raw'));

        // Purchasing QBE filter on consolidated_pos & supplier_name
        $this->actingAs($this->purchasing)
            ->getJson(route('purchasing.shipments.grid-data', [
                'filters' => [
                    'consolidated_pos' => ['op' => 'contains', 'val' => 'ALPHA'],
                    'supplier_name' => ['op' => 'contains', 'val' => 'Alpha Steel'],
                ],
            ]))
            ->assertOk()
            ->assertJsonPath('pagination.total', 1)
            ->assertJsonPath('data.0.cells.shipment_number.raw', $shpAlpha->shipment_number);

        // Supplier Alpha sees ONLY own shipment — spoofed supplier_id & Beta's shipment number never leak
        $supGrid = $this->actingAs($this->supplierAlpha)
            ->getJson(route('supplier.shipments.grid-data', [
                'supplier_id' => $this->supplierBeta->getRouteKey(),
            ]))
            ->assertOk()
            ->assertJsonPath('pagination.total', 1)
            ->assertJsonPath('data.0.cells.shipment_number.raw', $shpAlpha->shipment_number)
            ->assertJsonPath('totals.total_qty.raw', '10')
            ->assertJsonPath('totals.actual_weight.raw', '45.2500');
        $this->assertZeroRawHtmlInGridCells($supGrid->json());
        $this->assertStringNotContainsString($shpBeta->shipment_number, json_encode($supGrid->json()));

        // Supplier searching for Beta's reference receives 0 rows
        $this->actingAs($this->supplierAlpha)
            ->getJson(route('supplier.shipments.grid-data', ['search' => 'REF-BETA-99']))
            ->assertOk()
            ->assertJsonPath('pagination.total', 0);

        // Draft actions + invoice_missing flag + JSON submit failure (422) + JSON cancel (200) + cross-supplier cancel (403)
        $this->assertIsBool($supGrid->json('data.0.meta.invoice_missing'));
        $actions = collect($supGrid->json('data.0.actions'))->keyBy('key');
        $this->assertSame('POST', $actions->get('submit_draft')['method'] ?? null);
        $this->assertSame('danger', $actions->get('cancel_shipment')['tone'] ?? null);

        $this->actingAs($this->supplierAlpha)
            ->postJson(route('supplier.shipments.cancel', $shpBeta))
            ->assertForbidden();

        $this->actingAs($this->supplierAlpha)
            ->postJson(route('supplier.shipments.cancel', $shpAlpha))
            ->assertOk()
            ->assertJsonPath('success', true);
        $this->assertSame(Shipment::STATUS_CANCELLED, $shpAlpha->fresh()->status);
    }

    public function test_supplier_purchase_orders_grid_enforces_strict_isolation_multisort_and_bcmath_totals(): void
    {
        $poA1 = $this->createPoForSupplier($this->supplierAlpha, [
            'period' => $this->periodMonthly,
            'pr_number' => 'REQ/11/2026/101',
            'po_number' => 'PO/11/2026/A01',
            'amount' => '150.00', // 2,400,000 IDR
            'status' => 'active',
            'estimated_arrival' => BusinessTime::today()->addDays(14)->toDateString(),
            'notes' => 'Alpha priority <em>note</em>',
        ]);
        $poA2 = $this->createPoForSupplier($this->supplierAlpha, [
            'period' => $this->periodAnnual,
            'pr_number' => 'REQ/2026/002',
            'po_number' => 'PO/11/2026/A02',
            'amount' => '50.00', // 800,000 IDR
            'status' => 'active',
            'estimated_arrival' => BusinessTime::today()->subDays(3)->toDateString(), // overdue
        ]);
        $poBeta = $this->createPoForSupplier($this->supplierBeta, [
            'period' => $this->periodMonthly,
            'pr_number' => 'REQ/11/2026/999',
            'po_number' => 'PO/11/2026/B99',
            'amount' => '9999.00',
            'status' => 'active',
        ]);

        // SSR renders AG Grid with filter bar and no DataTables CDN
        $this->actingAs($this->supplierAlpha)
            ->get(route('supplier.purchase-orders.index'))
            ->assertOk()
            ->assertSee('data-adasi-ag-grid', false)
            ->assertSee('data-grid-table-key="supplier.purchase_orders"', false)
            ->assertDontSee('cdn.datatables.net/3.1.5', false);

        // Strict supplier isolation + exact BCMath totals (3,200,000 IDR, excluding Beta's 9,999 USD PO!)
        $grid = $this->actingAs($this->supplierAlpha)
            ->getJson(route('supplier.purchase-orders.grid-data', [
                'supplier_id' => $this->supplierBeta->getRouteKey(),
                'sort' => [
                    ['col' => 'total_idr', 'dir' => 'desc'],
                    ['col' => 'pr_reference', 'dir' => 'asc'],
                ],
            ]))
            ->assertOk()
            ->assertJsonPath('pagination.total', 2)
            ->assertJsonPath('meta.sort.0.col', 'total_idr')
            ->assertJsonPath('data.0.cells.po_number.raw', $poA1->po_number)
            ->assertJsonPath('data.1.cells.po_number.raw', $poA2->po_number)
            ->assertJsonPath('totals.total_idr.raw', '3200000.00');
        $this->assertZeroRawHtmlInGridCells($grid->json());
        $this->assertStringNotContainsString($poBeta->po_number, json_encode($grid->json()));
        $this->assertSame('badge_list', $grid->json('data.0.cells.outstanding_breakdown.type'));
        $this->assertStringContainsString('/context-panel/import-po/'.$poA1->getRouteKey(), (string) $grid->json('data.0.meta.smart_panel_url'));

        // Multi-sort by period_name and QBE filter for overdue status
        $this->actingAs($this->supplierAlpha)
            ->getJson(route('supplier.purchase-orders.grid-data', [
                'sort' => [
                    ['col' => 'period_name', 'dir' => 'asc'],
                    ['col' => 'po_number', 'dir' => 'asc'],
                ],
                'filters' => [
                    'status' => ['op' => 'eq', 'val' => 'overdue'],
                ],
            ]))
            ->assertOk()
            ->assertJsonPath('pagination.total', 1)
            ->assertJsonPath('data.0.cells.po_number.raw', $poA2->po_number);
    }

    public function test_supplier_quotations_period_grid_enforces_isolation_masks_cancelled_items_and_maps_status_actions(): void
    {
        // PR 1: open unresponded for Alpha
        $prOpen = $this->createPr([
            'period' => $this->periodMonthly,
            'pr_number' => 'REQ/11/2026/Q-01',
            'status' => 'submitted',
        ]);
        $prOpen->invitedSuppliers()->attach($this->supplierAlpha->id, ['invited_at' => now()]);

        // PR 2: draft quotation by Alpha
        $prDraft = $this->createPr([
            'period' => $this->periodMonthly,
            'pr_number' => 'REQ/11/2026/Q-02',
            'status' => 'bidding',
        ]);
        $prDraft->invitedSuppliers()->attach($this->supplierAlpha->id, ['invited_at' => now()]);
        Quotation::create([
            'pr_id' => $prDraft->id,
            'supplier_id' => $this->supplierAlpha->id,
            'exchange_rate_id' => $this->usdRate->id,
            'currency' => 'USD',
            'status' => 'draft',
        ]);

        // PR 3: submitted quotation by Alpha
        $prSubmitted = $this->createPr([
            'period' => $this->periodMonthly,
            'pr_number' => 'REQ/11/2026/Q-03',
            'status' => 'bidding',
        ]);
        $prSubmitted->invitedSuppliers()->attach($this->supplierAlpha->id, ['invited_at' => now()]);
        $submittedQuot = Quotation::create([
            'pr_id' => $prSubmitted->id,
            'supplier_id' => $this->supplierAlpha->id,
            'exchange_rate_id' => $this->usdRate->id,
            'currency' => 'USD',
            'status' => 'submitted',
            'submitted_at' => now(),
        ]);

        // PR 4: cancelled PR visible to Alpha — item_count MUST stay masked (NULL in SQL & '—' in JSON)
        $prCancelled = $this->createPr([
            'period' => $this->periodMonthly,
            'pr_number' => 'REQ/11/2026/Q-04',
            'status' => 'cancelled',
        ]);
        $prCancelled->invitedSuppliers()->attach($this->supplierAlpha->id, ['invited_at' => now()]);

        // PR 5: exclusively invited to Beta — MUST NEVER appear to Alpha
        $prBetaOnly = $this->createPr([
            'period' => $this->periodMonthly,
            'pr_number' => 'REQ/11/2026/BETA-SECRET',
            'status' => 'submitted',
        ]);
        $prBetaOnly->invitedSuppliers()->attach($this->supplierBeta->id, ['invited_at' => now()]);

        $grid = $this->actingAs($this->supplierAlpha)
            ->getJson(route('supplier.quotations.period.grid-data', [
                'period' => $this->periodMonthly,
                'sort' => [
                    ['col' => 'pr_number', 'dir' => 'asc'],
                ],
            ]))
            ->assertOk()
            ->assertJsonPath('pagination.total', 4);
        $this->assertZeroRawHtmlInGridCells($grid->json());
        $this->assertStringNotContainsString($prBetaOnly->pr_number, json_encode($grid->json()));

        $rowsByPr = collect($grid->json('data'))->keyBy('cells.pr_number.raw');
        $this->assertSame('create_quotation', $rowsByPr->get('REQ/11/2026/Q-01')['actions'][0]['key'] ?? null);
        $this->assertSame('detail', $rowsByPr->get('REQ/11/2026/Q-01')['actions'][1]['key'] ?? null);
        $this->assertSame('continue_quotation', $rowsByPr->get('REQ/11/2026/Q-02')['actions'][0]['key'] ?? null);
        $this->assertSame('detail', $rowsByPr->get('REQ/11/2026/Q-02')['actions'][1]['key'] ?? null);
        $this->assertSame('detail', $rowsByPr->get('REQ/11/2026/Q-03')['actions'][0]['key'] ?? null);
        $this->assertStringContainsString($submittedQuot->getRouteKey(), (string) ($rowsByPr->get('REQ/11/2026/Q-03')['actions'][0]['url'] ?? ''));
        $this->assertSame('cancelled', $rowsByPr->get('REQ/11/2026/Q-04')['cells']['status']['raw'] ?? null);
        $this->assertNull($rowsByPr->get('REQ/11/2026/Q-04')['cells']['item_count']['raw']);
        $this->assertSame('—', $rowsByPr->get('REQ/11/2026/Q-04')['cells']['item_count']['formatted']);
        $this->assertStringContainsString('/context-panel/import-pr/'.$prOpen->getRouteKey(), (string) ($rowsByPr->get('REQ/11/2026/Q-01')['meta']['smart_panel_url'] ?? ''));

        // Anti-leak: numeric QBE filter item_count > 0 must NOT reveal cancelled PR!
        $itemFiltered = $this->actingAs($this->supplierAlpha)
            ->getJson(route('supplier.quotations.period.grid-data', [
                'period' => $this->periodMonthly,
                'filters' => [
                    'item_count' => ['op' => 'gt', 'val' => '0'],
                ],
            ]))
            ->assertOk()
            ->assertJsonPath('pagination.total', 3);
        $this->assertStringNotContainsString('REQ/11/2026/Q-04', json_encode($itemFiltered->json()));

        // Search param AND QBE status filter both work
        $this->actingAs($this->supplierAlpha)
            ->getJson(route('supplier.quotations.period.grid-data', [
                'period' => $this->periodMonthly,
                'search' => 'Q-02',
            ]))
            ->assertOk()
            ->assertJsonPath('pagination.total', 1)
            ->assertJsonPath('data.0.cells.pr_number.raw', 'REQ/11/2026/Q-02');
    }

    public function test_table_view_registry_crud_anti_idor_and_supplier_team_scope_denial_for_all_wave_1a_keys(): void
    {
        $purchasingKeys = ['purchasing.purchase_requisitions', 'purchasing.shipments'];
        $supplierKeys = ['supplier.shipments', 'supplier.purchase_orders', 'supplier.quotations.period'];

        foreach ($purchasingKeys as $key) {
            $this->assertTrue(TableViewRegistry::canAccess($this->purchasing, $key));
            $this->assertTrue(TableViewRegistry::canShareTeam($this->purchasing, $key));
            $this->assertFalse(TableViewRegistry::canAccess($this->supplierAlpha, $key));

            $created = $this->actingAs($this->purchasing)
                ->postJson(route('table-views.store', ['tableKey' => $key]), [
                    'name' => 'Team Focus '.$key,
                    'scope' => 'team',
                    'is_default' => true,
                    'state' => ['page_length' => 50],
                ])
                ->assertCreated();
            $this->assertSame('team', $created->json('data.scope'));
        }

        foreach ($supplierKeys as $key) {
            $this->assertTrue(TableViewRegistry::canAccess($this->supplierAlpha, $key));
            $this->assertFalse(TableViewRegistry::canShareTeam($this->supplierAlpha, $key));
            $this->assertFalse(TableViewRegistry::canAccess($this->localOnlySupplier, $key));
            $this->assertFalse(TableViewRegistry::canAccess($this->purchasing, $key));

            // Local-only supplier denied on table-views endpoint
            $this->actingAs($this->localOnlySupplier)
                ->getJson(route('table-views.index', ['tableKey' => $key]))
                ->assertForbidden();

            // Import supplier CANNOT create scope=team views
            $this->actingAs($this->supplierAlpha)
                ->postJson(route('table-views.store', ['tableKey' => $key]), [
                    'name' => 'Illegal Team View',
                    'scope' => 'team',
                    'state' => ['page_length' => 25],
                ])
                ->assertForbidden();

            // Import supplier CAN create personal view, and Supplier Beta CANNOT view/edit/delete it (anti-IDOR)
            $personal = $this->actingAs($this->supplierAlpha)
                ->postJson(route('table-views.store', ['tableKey' => $key]), [
                    'name' => 'My Personal View',
                    'scope' => 'personal',
                    'is_default' => true,
                    'state' => ['page_length' => 50],
                ])
                ->assertCreated();
            $viewHash = (string) $personal->json('data.id');
            $viewModel = UserTableView::query()->latest('id')->firstOrFail();
            $this->assertSame($viewHash, $viewModel->getRouteKey());

            $betaList = $this->actingAs($this->supplierBeta)
                ->getJson(route('table-views.index', ['tableKey' => $key]))
                ->assertOk();
            $this->assertSame([], $betaList->json('data'));
            $this->assertFalse((bool) $betaList->json('can_share_team_views'));

            $this->actingAs($this->supplierBeta)
                ->deleteJson(route('table-views.destroy', ['tableView' => $viewModel]))
                ->assertForbidden();
        }
    }

    public function test_draft_pr_with_null_number_json_submit_and_smart_panel_work_without_hashid_leak(): void
    {
        $draftMissingTerms = $this->createPr([
            'pr_number' => null,
            'status' => 'draft',
            'port_of_discharge' => null,
            'incoterm' => null,
        ]);

        // Grid response uses human-readable Draft fallback for mmt_ref (never raw Hashid)
        $grid = $this->actingAs($this->purchasing)
            ->getJson(route('purchasing.requisitions.grid-data'))
            ->assertOk();
        $row = collect($grid->json('data'))->firstWhere('id', $draftMissingTerms->getRouteKey());
        $this->assertNotNull($row);
        $this->assertNull($row['cells']['pr_number']['raw']);
        $this->assertSame('—', $row['cells']['pr_number']['formatted']);
        $this->assertSame(__('purchasing.copy.draft'), $row['meta']['mmt_ref']);
        $this->assertNotSame($draftMissingTerms->getRouteKey(), $row['meta']['mmt_ref']);

        // Items preview & Smart Panel both succeed cleanly on a draft PR with pr_number === null
        $this->actingAs($this->purchasing)
            ->getJson(route('purchasing.requisitions.items-preview', $draftMissingTerms))
            ->assertOk()
            ->assertJsonPath('pr_number', '')
            ->assertJsonPath('summary.item_count', 1);

        $this->actingAs($this->purchasing)
            ->getJson($row['meta']['smart_panel_url'])
            ->assertOk()
            ->assertJsonPath('title', __('purchasing.copy.draft'))
            ->assertJsonPath('nodes.0.reference', __('purchasing.copy.draft'));

        // Non-owner cannot JSON-submit draft (403)
        $this->actingAs($this->otherPurchasing)
            ->putJson(route('purchasing.requisitions.submit', $draftMissingTerms))
            ->assertForbidden()
            ->assertJsonPath('success', false);

        // Missing logistics terms returns 422 JSON with validation errors
        $this->actingAs($this->purchasing)
            ->putJson(route('purchasing.requisitions.submit', $draftMissingTerms))
            ->assertUnprocessable()
            ->assertJsonPath('success', false)
            ->assertJsonStructure(['message', 'errors']);

        // Complete draft PR submits cleanly with 200 JSON
        $this->seed(MaterialHsCodeMasterSeeder::class);
        $material = MaterialMaster::query()->where('material_code', 'S45C')->firstOrFail();
        $draftReady = $this->createPr([
            'pr_number' => null,
            'status' => 'draft',
            'port_of_discharge' => 'TANJUNG_PRIOK',
            'incoterm' => 'CIF',
            'items' => [[
                'material_master_id' => $material->id,
                'hs_code' => '7209.16.00',
                'material_name' => 'S45C Steel Plate',
                'quantity' => 2,
                'shape' => 'Flat',
                'thickness' => 10,
                'width' => 100,
                'length' => 500,
                'weight_needed' => 25.5,
                'remark' => 'Ready to submit',
            ]],
        ]);
        $this->actingAs($this->purchasing)
            ->putJson(route('purchasing.requisitions.submit', $draftReady))
            ->assertOk()
            ->assertJsonPath('success', true);
        $this->assertSame('submitted', $draftReady->fresh()->status);
        $this->assertNotNull($draftReady->fresh()->pr_number);
    }

    public function test_supplier_shipment_submit_json_and_date_range_filters_on_both_shipment_grids(): void
    {
        Storage::fake('local');
        config()->set('procurement.require_commercial_invoice_for_shipment', true);
        config()->set('procurement.enforce_po_acknowledgement', false);
        config()->set('procurement.enforce_sales_contract_handshake', false);

        $shipmentService = app(ShipmentService::class);
        $poAlpha = $this->createPoForSupplier($this->supplierAlpha, ['po_number' => 'PO/11/2026/SUB-1']);
        $qItem = $poAlpha->quotations()->firstOrFail()->items()->firstOrFail();

        $draftEarly = $shipmentService->createDraft($this->supplierAlpha, [
            'shipment_date' => '2026-06-10',
            'estimated_arrival_date' => '2026-06-20',
            'items' => [[
                'purchase_order_id' => $poAlpha->id,
                'quotation_item_id' => $qItem->id,
                'shipped_qty' => 1,
                'actual_weight_kg' => '15.00',
            ]],
        ]);
        $draftLate = $shipmentService->createDraft($this->supplierAlpha, [
            'shipment_date' => '2026-09-15',
            'estimated_arrival_date' => '2026-09-25',
            'items' => [[
                'purchase_order_id' => $poAlpha->id,
                'quotation_item_id' => $qItem->id,
                'shipped_qty' => 1,
                'actual_weight_kg' => '25.00',
            ]],
        ]);

        // Date-range filtering works on both purchasing and supplier shipment grid endpoints
        $this->actingAs($this->purchasing)
            ->getJson(route('purchasing.shipments.grid-data', ['date_from' => '2026-09-01', 'date_to' => '2026-09-30']))
            ->assertOk()
            ->assertJsonPath('pagination.total', 1)
            ->assertJsonPath('data.0.cells.shipment_number.raw', $draftLate->shipment_number);

        $this->actingAs($this->supplierAlpha)
            ->getJson(route('supplier.shipments.grid-data', ['date_from' => '2026-06-01', 'date_to' => '2026-06-30']))
            ->assertOk()
            ->assertJsonPath('pagination.total', 1)
            ->assertJsonPath('data.0.cells.shipment_number.raw', $draftEarly->shipment_number);

        // Reversed date range returns 422 JSON on both endpoints
        $this->actingAs($this->purchasing)
            ->getJson(route('purchasing.shipments.grid-data', ['date_from' => '2026-09-30', 'date_to' => '2026-09-01']))
            ->assertUnprocessable();
        $this->actingAs($this->supplierAlpha)
            ->getJson(route('supplier.shipments.grid-data', ['date_from' => '2026-09-30', 'date_to' => '2026-09-01']))
            ->assertUnprocessable();

        // Cross-supplier submit attempt returns 403
        $this->actingAs($this->supplierBeta)
            ->postJson(route('supplier.shipments.submit', $draftEarly))
            ->assertForbidden();

        // Missing commercial invoice returns 422 JSON
        $this->actingAs($this->supplierAlpha)
            ->postJson(route('supplier.shipments.submit', $draftEarly))
            ->assertUnprocessable()
            ->assertJsonPath('success', false);

        // Upload commercial invoice document -> submit returns 200 JSON & transitions to submitted
        $invoiceDoc = $draftEarly->documents()->where('doc_type', ShipmentDocument::DOC_TYPE_INVOICE)->firstOrFail();
        $pdfBody = "%PDF-1.4\n1 0 obj\n<< /Type /Catalog >>\nendobj\n";
        $xrefOffset = strlen($pdfBody);
        $pdfContent = $pdfBody."xref\n0 2\n0000000000 65535 f \n0000000009 00000 n \ntrailer\n<< /Size 2 /Root 1 0 R >>\nstartxref\n{$xrefOffset}\n%%EOF\n";
        $shipmentService->uploadDocument(
            $invoiceDoc,
            UploadedFile::fake()->createWithContent('commercial-invoice.pdf', $pdfContent),
            $this->supplierAlpha,
            'INV-2026-001',
        );

        $this->actingAs($this->supplierAlpha)
            ->postJson(route('supplier.shipments.submit', $draftEarly))
            ->assertOk()
            ->assertJsonPath('success', true);
        $this->assertSame(Shipment::STATUS_SUBMITTED, $draftEarly->fresh()->status);
    }

    public function test_supplier_quotations_period_grid_handles_deinvited_draft_empty_status_qbe_and_smart_panel_isolation(): void
    {
        // De-invited supplier holding a draft quotation (only Beta is currently invited)
        $prDeinvited = $this->createPr([
            'period' => $this->periodMonthly,
            'pr_number' => 'REQ/11/2026/DEINV-01',
            'status' => 'submitted',
        ]);
        $prDeinvited->invitedSuppliers()->attach($this->supplierBeta->id, ['invited_at' => now()]);
        $draftQuotation = Quotation::create([
            'pr_id' => $prDeinvited->id,
            'supplier_id' => $this->supplierAlpha->id,
            'exchange_rate_id' => $this->usdRate->id,
            'currency' => 'USD',
            'status' => Quotation::STATUS_DRAFT,
        ]);

        // Open PR exclusively invited to Beta (Alpha must not reach it via Smart Panel either)
        $prBetaSecret = $this->createPr([
            'period' => $this->periodMonthly,
            'pr_number' => 'REQ/11/2026/BETA-SP',
            'status' => 'submitted',
        ]);
        $prBetaSecret->invitedSuppliers()->attach($this->supplierBeta->id, ['invited_at' => now()]);

        // De-invited draft MUST resolve to read-only detail (supplier.quotations.show), NOT create()
        $grid = $this->actingAs($this->supplierAlpha)
            ->getJson(route('supplier.quotations.period.grid-data', ['period' => $this->periodMonthly]))
            ->assertOk()
            ->assertJsonPath('pagination.total', 1);

        $row = $grid->json('data.0');
        $this->assertSame('detail', $row['actions'][0]['key'] ?? null);
        $this->assertStringContainsString($draftQuotation->getRouteKey(), (string) ($row['actions'][0]['url'] ?? ''));
        $this->assertStringNotContainsString('/create', (string) ($row['actions'][0]['url'] ?? ''));

        // Smart Panel drillback succeeds for accessible PR and returns 403 for competitor's PR
        $this->actingAs($this->supplierAlpha)
            ->getJson($row['meta']['smart_panel_url'])
            ->assertOk()
            ->assertJsonPath('title', $prDeinvited->pr_number);

        $this->actingAs($this->supplierAlpha)
            ->getJson(route('context-panel.show', ['entityType' => 'import-pr', 'hash' => $prBetaSecret->getRouteKey()]))
            ->assertForbidden();

        // QBE status OP_EMPTY returns 0 rows (never silently ignored); OP_NOT_EMPTY returns visible rows
        $this->actingAs($this->supplierAlpha)
            ->getJson(route('supplier.quotations.period.grid-data', [
                'period' => $this->periodMonthly,
                'filters' => ['status' => ['op' => 'empty']],
            ]))
            ->assertOk()
            ->assertJsonPath('pagination.total', 0)
            ->assertJsonCount(0, 'data');

        $this->actingAs($this->supplierAlpha)
            ->getJson(route('supplier.quotations.period.grid-data', [
                'period' => $this->periodMonthly,
                'filters' => ['status' => ['op' => 'not_empty']],
            ]))
            ->assertOk()
            ->assertJsonPath('pagination.total', 1);
    }
}
