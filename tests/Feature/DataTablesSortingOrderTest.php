<?php

namespace Tests\Feature;

use App\Models\AuthAuditLog;
use App\Models\ExchangeRate;
use App\Models\HsCodeRule;
use App\Models\MaterialClaim;
use App\Models\MaterialMaster;
use App\Models\Period;
use App\Models\PurchaseOrder;
use App\Models\PurchaseRequisition;
use App\Models\QcInspection;
use App\Models\Quotation;
use App\Models\Shipment;
use App\Models\User;
use App\Services\Pricing\VsBestPriceQueryService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;
use Yajra\DataTables\Facades\DataTables;

class DataTablesSortingOrderTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $purchasing;

    private User $qc;

    private User $supplier;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = User::factory()->create(['role' => 'admin', 'name' => 'Admin Alpha']);
        $this->purchasing = User::factory()->create(['role' => 'purchasing', 'name' => 'Buyer Bravo']);
        $this->qc = User::factory()->create(['role' => 'qc', 'name' => 'Inspector Charlie']);
        $this->supplier = User::factory()->create(['role' => 'supplier', 'name' => 'Supplier Delta']);
        $this->supplier->supplierScopes()->firstOrCreate(['scope' => 'import']);
    }

    public function test_admin_datatables_endpoints_respect_client_order_preserve_default_and_eliminate_derived_count(): void
    {
        // 1. Admin\AuthAuditLogController::data (default: created_at DESC)
        // Insert older row first so PK order ([aaa, zzz]) differs from created_at DESC ([zzz, aaa]).
        $auditOld = AuthAuditLog::query()->create([
            'user_id' => $this->admin->id,
            'event' => 'login_failed',
            'email_attempted' => 'aaa@example.test',
            'ip_address' => '127.0.0.1',
        ]);
        $auditNew = AuthAuditLog::query()->create([
            'user_id' => $this->admin->id,
            'event' => 'login_success',
            'email_attempted' => 'zzz@example.test',
            'ip_address' => '127.0.0.1',
        ]);
        DB::table('auth_audit_logs')->where('id', $auditOld->id)->update(['created_at' => '2026-08-01 10:00:00']);
        DB::table('auth_audit_logs')->where('id', $auditNew->id)->update(['created_at' => '2026-08-05 10:00:00']);

        $this->assertEndpointSortingAndFlatCount(
            actor: $this->admin,
            url: route('admin.auth-audit-logs.data'),
            sortColumn: ['data' => 'email_attempted', 'name' => 'email_attempted'],
            extractKey: fn (array $row): string => (string) $row['email_attempted'],
            expectedDefault: ['zzz@example.test', 'aaa@example.test'],
            expectedAsc: ['aaa@example.test', 'zzz@example.test'],
            expectedDesc: ['zzz@example.test', 'aaa@example.test'],
        );

        // 2. Admin\HsCodeRuleController::data (default: priority ASC, id ASC)
        HsCodeRule::query()->create([
            'rule_key' => 'sort-rule-1',
            'hs_code' => '7228.30.90',
            'material_category' => MaterialMaster::HS_CATEGORY_ALLOY_ROUND_BAR_ROLLED,
            'shape' => 'Round',
            'conditions' => [],
            'priority' => 10,
            'status' => HsCodeRule::STATUS_ACTIVE,
            'source_refs' => [],
            'created_by' => $this->admin->id,
            'updated_by' => $this->admin->id,
        ]);
        HsCodeRule::query()->create([
            'rule_key' => 'sort-rule-2',
            'hs_code' => '7209.16.00',
            'material_category' => MaterialMaster::HS_CATEGORY_ALLOY_FLAT_BAR_ROLLED,
            'shape' => 'Flat',
            'conditions' => [],
            'priority' => 20,
            'status' => HsCodeRule::STATUS_ACTIVE,
            'source_refs' => [],
            'created_by' => $this->admin->id,
            'updated_by' => $this->admin->id,
        ]);

        $this->assertEndpointSortingAndFlatCount(
            actor: $this->admin,
            url: route('admin.hs-code-rules.data'),
            sortColumn: ['data' => 'hs_code', 'name' => 'hs_code'],
            extractKey: fn (array $row): string => (string) $row['hs_code'],
            expectedDefault: ['7228.30.90', '7209.16.00'],
            expectedAsc: ['7209.16.00', '7228.30.90'],
            expectedDesc: ['7228.30.90', '7209.16.00'],
        );

        // 3. Admin\MaterialMasterController::data (default: material_code ASC)
        MaterialMaster::query()->create([
            'material_code' => 'MAT-A',
            'normalized_code' => 'MATA',
            'raw_category' => 'Zebra Category',
            'hs_category' => MaterialMaster::HS_CATEGORY_ALLOY_ROUND_BAR_ROLLED,
            'density_profile' => MaterialMaster::DENSITY_STEEL,
            'manufacturer_scope' => MaterialMaster::MANUFACTURER_DAIDO,
            'is_active' => true,
            'created_by' => $this->admin->id,
            'updated_by' => $this->admin->id,
        ]);
        MaterialMaster::query()->create([
            'material_code' => 'MAT-B',
            'normalized_code' => 'MATB',
            'raw_category' => 'Alpha Category',
            'hs_category' => MaterialMaster::HS_CATEGORY_ALLOY_ROUND_BAR_ROLLED,
            'density_profile' => MaterialMaster::DENSITY_STEEL,
            'manufacturer_scope' => MaterialMaster::MANUFACTURER_DAIDO,
            'is_active' => true,
            'created_by' => $this->admin->id,
            'updated_by' => $this->admin->id,
        ]);

        $this->assertEndpointSortingAndFlatCount(
            actor: $this->admin,
            url: route('admin.material-masters.data'),
            sortColumn: ['data' => 'raw_category', 'name' => 'raw_category'],
            extractKey: fn (array $row): string => (string) $row['material_code'],
            expectedDefault: ['MAT-A', 'MAT-B'],
            expectedAsc: ['MAT-B', 'MAT-A'],
            expectedDesc: ['MAT-A', 'MAT-B'],
        );

        // 4. Admin\UserController::index (default: created_at DESC)
        // Update created_at deterministically on our 4 users so default order != email ASC.
        DB::table('users')->where('id', $this->admin->id)->update(['email' => 'c-admin@example.test', 'created_at' => '2026-08-01 00:00:00']);
        DB::table('users')->where('id', $this->purchasing->id)->update(['email' => 'd-buyer@example.test', 'created_at' => '2026-08-04 00:00:00']);
        DB::table('users')->where('id', $this->qc->id)->update(['email' => 'b-qc@example.test', 'created_at' => '2026-08-03 00:00:00']);
        DB::table('users')->where('id', $this->supplier->id)->update(['email' => 'a-supplier@example.test', 'created_at' => '2026-08-02 00:00:00']);

        $this->assertEndpointSortingAndFlatCount(
            actor: $this->admin->fresh(),
            url: route('admin.users.index'),
            sortColumn: ['data' => 'email', 'name' => 'email'],
            extractKey: fn (array $row): string => (string) $row['email'],
            expectedDefault: ['d-buyer@example.test', 'b-qc@example.test', 'a-supplier@example.test', 'c-admin@example.test'],
            expectedAsc: ['a-supplier@example.test', 'b-qc@example.test', 'c-admin@example.test', 'd-buyer@example.test'],
            expectedDesc: ['d-buyer@example.test', 'c-admin@example.test', 'b-qc@example.test', 'a-supplier@example.test'],
        );
    }

    public function test_purchasing_qc_and_supplier_datatables_endpoints_respect_client_order_preserve_default_and_eliminate_derived_count(): void
    {
        $rate = ExchangeRate::create([
            'currency' => 'USD',
            'rate_to_idr' => 16000,
            'valid_from' => '2026-08-01',
            'created_by' => $this->purchasing->id,
        ]);

        // 5. Purchasing\PeriodController::index (default: year DESC, month IS NULL DESC, month DESC)
        $periodAnnual = Period::create([
            'name' => 'Z-Annual 2026',
            'month' => null,
            'year' => 2026,
            'status' => 'open',
            'created_by' => $this->purchasing->id,
        ]);
        $periodMay = Period::create([
            'name' => 'A-May 2026',
            'month' => 5,
            'year' => 2026,
            'status' => 'open',
            'created_by' => $this->purchasing->id,
        ]);
        $periodOld = Period::create([
            'name' => 'M-Dec 2025',
            'month' => 12,
            'year' => 2025,
            'status' => 'closed',
            'created_by' => $this->purchasing->id,
        ]);

        $this->assertEndpointSortingAndFlatCount(
            actor: $this->purchasing,
            url: route('purchasing.periods.index'),
            sortColumn: ['data' => 'name_display', 'name' => 'name'],
            extractKey: fn (array $row): string => (string) $row['name_display'],
            expectedDefault: ['Z-Annual 2026', 'A-May 2026', 'M-Dec 2025'],
            expectedAsc: ['A-May 2026', 'M-Dec 2025', 'Z-Annual 2026'],
            expectedDesc: ['Z-Annual 2026', 'M-Dec 2025', 'A-May 2026'],
        );

        // 6. Purchasing\PurchaseRequisitionController::index (default: created_at DESC)
        // 7. Supplier\QuotationController::period (default: updated_at DESC)
        $prOld = PurchaseRequisition::create([
            'period_id' => $periodMay->id,
            'created_by' => $this->purchasing->id,
            'pr_number' => 'REQ/05/2026/001',
            'status' => 'bidding',
        ]);
        $prNew = PurchaseRequisition::create([
            'period_id' => $periodMay->id,
            'created_by' => $this->purchasing->id,
            'pr_number' => 'REQ/05/2026/002',
            'status' => 'bidding',
        ]);
        DB::table('purchase_requisitions')->where('id', $prOld->id)->update([
            'created_at' => '2026-08-01 09:00:00',
            'updated_at' => '2026-08-01 09:00:00',
        ]);
        DB::table('purchase_requisitions')->where('id', $prNew->id)->update([
            'created_at' => '2026-08-10 09:00:00',
            'updated_at' => '2026-08-10 09:00:00',
        ]);

        $prItemOld = $prOld->items()->create([
            'hs_code' => '7209.16.00',
            'material_name' => 'Steel Alpha',
            'quantity' => 2,
            'shape' => 'Flat',
            'thickness' => 2.5,
            'width' => 1000,
            'length' => 2000,
            'weight_needed' => 100,
        ]);
        $prItemNew = $prNew->items()->create([
            'hs_code' => '7209.16.00',
            'material_name' => 'Steel Beta',
            'quantity' => 5,
            'shape' => 'Flat',
            'thickness' => 2.5,
            'width' => 1000,
            'length' => 2000,
            'weight_needed' => 50,
        ]);

        $this->assertEndpointSortingAndFlatCount(
            actor: $this->purchasing,
            url: route('purchasing.requisitions.index'),
            sortColumn: ['data' => 'pr_number_display', 'name' => 'pr_number'],
            extractKey: fn (array $row): string => (string) $row['pr_number_display'],
            expectedDefault: ['REQ/05/2026/002', 'REQ/05/2026/001'],
            expectedAsc: ['REQ/05/2026/001', 'REQ/05/2026/002'],
            expectedDesc: ['REQ/05/2026/002', 'REQ/05/2026/001'],
        );

        $this->assertEndpointSortingAndFlatCount(
            actor: $this->supplier,
            url: route('supplier.quotations.period', ['period_id' => $periodMay->id]),
            sortColumn: ['data' => 'pr_number_display', 'name' => 'pr_number'],
            extractKey: fn (array $row): string => (string) $row['pr_number_display'],
            expectedDefault: ['REQ/05/2026/002', 'REQ/05/2026/001'],
            expectedAsc: ['REQ/05/2026/001', 'REQ/05/2026/002'],
            expectedDesc: ['REQ/05/2026/002', 'REQ/05/2026/001'],
        );

        // 8. Purchasing\PurchaseOrderController::index (default: created_at DESC)
        // 9. Supplier\SupplierPurchaseOrderController::index (default: created_at DESC)
        // 10. Qc\QcInspectionController::dataWaiting (default: actual_arrival ASC)
        $poOld = PurchaseOrder::create([
            'supplier_id' => $this->supplier->id,
            'currency' => 'USD',
            'exchange_rate_id' => $rate->id,
            'po_number' => 'PO/08/2026/001',
            'status' => 'waiting_qc',
            'created_by' => $this->purchasing->id,
            'estimated_arrival' => '2026-08-25',
            'actual_arrival' => '2026-08-20',
        ]);
        $poNew = PurchaseOrder::create([
            'supplier_id' => $this->supplier->id,
            'currency' => 'USD',
            'exchange_rate_id' => $rate->id,
            'po_number' => 'PO/08/2026/002',
            'status' => 'waiting_qc',
            'created_by' => $this->purchasing->id,
            'estimated_arrival' => '2026-08-22',
            'actual_arrival' => '2026-08-18',
        ]);
        DB::table('purchase_orders')->where('id', $poOld->id)->update(['created_at' => '2026-08-01 09:00:00']);
        DB::table('purchase_orders')->where('id', $poNew->id)->update(['created_at' => '2026-08-10 09:00:00']);

        $this->assertEndpointSortingAndFlatCount(
            actor: $this->purchasing,
            url: route('purchasing.purchase-orders.index'),
            sortColumn: ['data' => 'po_number_display', 'name' => 'po_number'],
            extractKey: fn (array $row): string => (string) $row['po_number_display'],
            expectedDefault: ['PO/08/2026/002', 'PO/08/2026/001'],
            expectedAsc: ['PO/08/2026/001', 'PO/08/2026/002'],
            expectedDesc: ['PO/08/2026/002', 'PO/08/2026/001'],
        );

        $this->assertEndpointSortingAndFlatCount(
            actor: $this->supplier,
            url: route('supplier.purchase-orders.index'),
            sortColumn: ['data' => 'po_number_display', 'name' => 'po_number'],
            extractKey: fn (array $row): string => (string) $row['po_number_display'],
            expectedDefault: ['PO/08/2026/002', 'PO/08/2026/001'],
            expectedAsc: ['PO/08/2026/001', 'PO/08/2026/002'],
            expectedDesc: ['PO/08/2026/002', 'PO/08/2026/001'],
        );

        // QC Waiting default: actual_arrival ASC => PO 002 (Aug 18) before PO 001 (Aug 20).
        // Sorting by po_number ASC => PO 001 before PO 002!
        $this->assertEndpointSortingAndFlatCount(
            actor: $this->qc,
            url: route('qc.inspections.data-waiting'),
            sortColumn: ['data' => 'po_number_display', 'name' => 'po_number'],
            extractKey: fn (array $row): string => (string) $row['po_number_display'],
            expectedDefault: ['PO/08/2026/002', 'PO/08/2026/001'],
            expectedAsc: ['PO/08/2026/001', 'PO/08/2026/002'],
            expectedDesc: ['PO/08/2026/002', 'PO/08/2026/001'],
        );

        // 11. Qc\QcInspectionController::dataHistory (default: inspected_at DESC)
        // 12. Purchasing\MaterialClaimController::dataHistory (default: created_at DESC)
        // 13. Supplier\ClaimController::index (default: created_at DESC)
        $inspOld = QcInspection::create([
            'po_id' => $poOld->id,
            'inspected_by' => $this->qc->id,
            'status' => 'ok',
            'inspected_at' => '2026-08-18 09:00:00',
        ]);
        $inspNew = QcInspection::create([
            'po_id' => $poNew->id,
            'inspected_by' => $this->qc->id,
            'status' => 'ng',
            'inspected_at' => '2026-08-22 09:00:00',
        ]);

        // Default: inspected_at DESC => ng (Aug 22) then ok (Aug 18).
        // Sort by status ASC => ng then ok; sort by status DESC => ok then ng!
        // Sort by inspected_at ASC => ok (Aug 18) then ng (Aug 22)!
        $this->assertEndpointSortingAndFlatCount(
            actor: $this->qc,
            url: route('qc.inspections.data-history'),
            sortColumn: ['data' => 'inspected_date', 'name' => 'inspected_at'],
            extractKey: fn (array $row): string => (string) $row['po_number'],
            expectedDefault: ['PO/08/2026/002', 'PO/08/2026/001'],
            expectedAsc: ['PO/08/2026/001', 'PO/08/2026/002'],
            expectedDesc: ['PO/08/2026/002', 'PO/08/2026/001'],
        );

        $claimOld = MaterialClaim::create([
            'inspection_id' => $inspOld->id,
            'po_id' => $poOld->id,
            'submitted_by' => $this->purchasing->id,
            'supplier_id' => $this->supplier->id,
            'status' => 'pending',
            'deadline' => '2026-09-10',
        ]);
        $claimNew = MaterialClaim::create([
            'inspection_id' => $inspNew->id,
            'po_id' => $poNew->id,
            'submitted_by' => $this->purchasing->id,
            'supplier_id' => $this->supplier->id,
            'status' => 'responded',
            'deadline' => '2026-09-01',
        ]);
        DB::table('material_claims')->where('id', $claimOld->id)->update(['created_at' => '2026-08-18 10:00:00']);
        DB::table('material_claims')->where('id', $claimNew->id)->update(['created_at' => '2026-08-22 10:00:00']);

        $this->assertEndpointSortingAndFlatCount(
            actor: $this->purchasing,
            url: route('purchasing.claims.data-history'),
            sortColumn: ['data' => 'claim_id', 'name' => 'id'],
            extractKey: fn (array $row): int => (int) $row['id'],
            expectedDefault: [$claimNew->id, $claimOld->id],
            expectedAsc: [$claimOld->id, $claimNew->id],
            expectedDesc: [$claimNew->id, $claimOld->id],
        );

        $this->assertEndpointSortingAndFlatCount(
            actor: $this->supplier,
            url: route('supplier.claims.index'),
            sortColumn: ['data' => 'claim_id', 'name' => 'id'],
            extractKey: fn (array $row): int => (int) $row['id'],
            expectedDefault: [$claimNew->id, $claimOld->id],
            expectedAsc: [$claimOld->id, $claimNew->id],
            expectedDesc: [$claimNew->id, $claimOld->id],
        );

        // Requesting order on a disabled virtual column (`orderColumn('po_number', false)`) or blacklisted column
        // must safely fall back to defaultOrder() instead of failing or losing default ordering.
        $fallbackRes = $this->actingAs($this->supplier)
            ->withHeaders(['X-Requested-With' => 'XMLHttpRequest'])
            ->getJson(route('supplier.claims.index').'?'.http_build_query([
                'draw' => 1,
                'start' => 0,
                'length' => 25,
                'columns' => [
                    ['data' => 'po_number', 'name' => 'po_number', 'searchable' => 'false', 'orderable' => 'true'],
                    ['data' => 'secret', 'name' => 'password', 'searchable' => 'false', 'orderable' => 'true'],
                ],
                'order' => [
                    ['column' => 0, 'dir' => 'asc'],
                    ['column' => 1, 'dir' => 'asc'],
                ],
            ]))
            ->assertOk();
        $this->assertSame([$claimNew->id, $claimOld->id], array_map('intval', array_column($fallbackRes->json('data'), 'id')));

        // 14. Purchasing\ShipmentController::index (default: shipment_date DESC)
        // 15. Supplier\SupplierShipmentController::index (default: shipment_date DESC)
        $shpOld = Shipment::create([
            'shipment_number' => 'SHP/08/2026/001',
            'supplier_id' => $this->supplier->id,
            'created_by' => $this->supplier->id,
            'status' => Shipment::STATUS_SUBMITTED,
            'shipment_date' => '2026-08-10',
            'estimated_arrival_date' => '2026-08-25',
        ]);
        $shpNew = Shipment::create([
            'shipment_number' => 'SHP/08/2026/002',
            'supplier_id' => $this->supplier->id,
            'created_by' => $this->supplier->id,
            'status' => Shipment::STATUS_SUBMITTED,
            'shipment_date' => '2026-08-20',
            'estimated_arrival_date' => '2026-08-30',
        ]);

        // Sort by shipment_date ASC (verifies editColumn('shipment_date') did not blacklist it!).
        $this->assertEndpointSortingAndFlatCount(
            actor: $this->purchasing,
            url: route('purchasing.shipments.index'),
            sortColumn: ['data' => 'shipment_date_display', 'name' => 'shipment_date'],
            extractKey: fn (array $row): string => strip_tags((string) $row['shipment_number_display']),
            expectedDefault: [$shpNew->shipment_number, $shpOld->shipment_number],
            expectedAsc: [$shpOld->shipment_number, $shpNew->shipment_number],
            expectedDesc: [$shpNew->shipment_number, $shpOld->shipment_number],
        );

        $this->assertEndpointSortingAndFlatCount(
            actor: $this->supplier,
            url: route('supplier.shipments.index'),
            sortColumn: ['data' => 'shipment_date_display', 'name' => 'shipment_date'],
            extractKey: fn (array $row): string => strip_tags((string) $row['shipment_number_display']),
            expectedDefault: [$shpNew->shipment_number, $shpOld->shipment_number],
            expectedAsc: [$shpOld->shipment_number, $shpNew->shipment_number],
            expectedDesc: [$shpNew->shipment_number, $shpOld->shipment_number],
        );

        // 16. Purchasing\VsBestPriceComparisonController::vsBestPriceData (default: potential_difference_idr DESC, material_name ASC)
        $histQuote = Quotation::create([
            'pr_id' => $prOld->id,
            'supplier_id' => $this->supplier->id,
            'exchange_rate_id' => $rate->id,
            'currency' => 'USD',
            'status' => 'accepted',
            'submitted_at' => '2026-07-01 09:00:00',
        ]);
        $histQuote->items()->create([
            'pr_item_id' => $prItemOld->id,
            'price_per_kg' => 5,
            'amount' => 1000,
            'is_available' => true,
        ]);
        $histQuote->items()->create([
            'pr_item_id' => $prItemNew->id,
            'price_per_kg' => 5,
            'amount' => 1250,
            'is_available' => true,
        ]);
        $poOld->quotations()->attach($histQuote->id);

        // Current quotations in 2026-09: Steel Beta has HIGHER potential_difference_idr than Steel Alpha,
        // so default order is [Steel Beta, Steel Alpha], while material_name ASC is [Steel Alpha, Steel Beta].
        $currQuote = Quotation::create([
            'pr_id' => $prNew->id,
            'supplier_id' => $this->supplier->id,
            'exchange_rate_id' => $rate->id,
            'currency' => 'USD',
            'status' => 'submitted',
            'submitted_at' => '2026-09-15 09:00:00',
        ]);
        $currQuote->items()->create([
            'pr_item_id' => $prItemOld->id,
            'price_per_kg' => 6, // diff = +1 * 200kg = 200 USD
            'amount' => 1200,
            'is_available' => true,
        ]);
        $currQuote->items()->create([
            'pr_item_id' => $prItemNew->id,
            'price_per_kg' => 15, // diff = +10 * 250kg = 2500 USD
            'amount' => 3750,
            'is_available' => true,
        ]);

        // Assert VsBestPriceQueryService::buildVsBestQuery() preserves default ORDER BY for direct callers
        // and omits top-level ORDER BY when applyDefaultOrder: false.
        $vsBestService = app(VsBestPriceQueryService::class);
        $directSql = strtolower($vsBestService->buildVsBestQuery()->toSql());
        $dataTableSql = strtolower($vsBestService->buildVsBestQuery(applyDefaultOrder: false)->toSql());
        $this->assertStringContainsString('order by potential_difference_idr desc', $directSql);
        $this->assertStringNotContainsString('order by potential_difference_idr desc', $dataTableSql);

        // Assert vs-best DataTables endpoint preserves default order and honors client material_name ASC/DESC!
        $this->assertEndpointSortingAndFlatCount(
            actor: $this->purchasing,
            url: route('purchasing.comparison.vs-best.data', ['date_from' => '2026-09', 'date_to' => '2026-09']),
            sortColumn: ['data' => 'material_display', 'name' => 'current_pr_items.material_name'],
            extractKey: fn (array $row): string => (string) $row['material_name'],
            expectedDefault: ['Steel Beta', 'Steel Alpha'],
            expectedAsc: ['Steel Alpha', 'Steel Beta'],
            expectedDesc: ['Steel Beta', 'Steel Alpha'],
            assertNoDerivedCount: false, // vs-best uses setTotalRecords/setFilteredRecords and a ROW_NUMBER() window CTE
        );
    }

    public function test_shipments_index_ssr_eliminates_double_fetch_and_ajax_weight_calculation_matches_multi_item_sum(): void
    {
        $rate = ExchangeRate::create([
            'currency' => 'USD',
            'rate_to_idr' => 16000,
            'valid_from' => '2026-08-01',
            'created_by' => $this->purchasing->id,
        ]);
        $period = Period::create([
            'name' => 'Weight Period',
            'month' => 8,
            'year' => 2026,
            'status' => 'open',
            'created_by' => $this->purchasing->id,
        ]);
        $pr = PurchaseRequisition::create([
            'period_id' => $period->id,
            'created_by' => $this->purchasing->id,
            'pr_number' => 'REQ/08/2026/555',
            'status' => 'completed',
        ]);
        $prItem1 = $pr->items()->create([
            'hs_code' => '7209.16.00',
            'material_name' => 'Alloy One',
            'quantity' => 10,
            'shape' => 'Flat',
            'thickness' => 2.0,
            'width' => 1000,
            'length' => 2000,
            'weight_needed' => 10,
        ]);
        $prItem2 = $pr->items()->create([
            'hs_code' => '7209.16.00',
            'material_name' => 'Alloy Two',
            'quantity' => 10,
            'shape' => 'Flat',
            'thickness' => 3.0,
            'width' => 1000,
            'length' => 2000,
            'weight_needed' => 15,
        ]);
        $quotation = Quotation::create([
            'pr_id' => $pr->id,
            'supplier_id' => $this->supplier->id,
            'exchange_rate_id' => $rate->id,
            'currency' => 'USD',
            'status' => 'accepted',
        ]);
        $qItem1 = $quotation->items()->create(['pr_item_id' => $prItem1->id, 'price_per_kg' => 5, 'amount' => 500]);
        $qItem2 = $quotation->items()->create(['pr_item_id' => $prItem2->id, 'price_per_kg' => 6, 'amount' => 900]);
        $po = PurchaseOrder::create([
            'supplier_id' => $this->supplier->id,
            'currency' => 'USD',
            'exchange_rate_id' => $rate->id,
            'po_number' => 'PO/08/2026/555',
            'status' => 'active',
            'created_by' => $this->purchasing->id,
        ]);
        $po->quotations()->attach($quotation->id);

        $shipment = Shipment::create([
            'shipment_number' => 'SHP/08/2026/555',
            'supplier_id' => $this->supplier->id,
            'created_by' => $this->supplier->id,
            'status' => Shipment::STATUS_SUBMITTED,
            'shipment_date' => '2026-08-21',
        ]);
        $shipment->items()->create([
            'purchase_order_id' => $po->id,
            'quotation_item_id' => $qItem1->id,
            'shipped_qty' => 4,
            'actual_weight_kg' => '12.3450',
        ]);
        $shipment->items()->create([
            'purchase_order_id' => $po->id,
            'quotation_item_id' => $qItem2->id,
            'shipped_qty' => 6,
            'actual_weight_kg' => '87.6550',
        ]);

        // SSR GET on both Purchasing and Supplier shipments index must NOT query `shipments` or `shipment_items`.
        foreach ([
            [$this->purchasing, route('purchasing.shipments.index'), route('purchasing.shipments.grid-data')],
            [$this->supplier, route('supplier.shipments.index'), route('supplier.shipments.grid-data')],
        ] as [$actor, $url, $gridUrl]) {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $ssr = $this->actingAs($actor)->get($url)->assertOk();
            $queries = collect(DB::getQueryLog())->pluck('query')->map(fn (string $q) => strtolower($q));
            DB::disableQueryLog();

            $ssr->assertSee('data-adasi-ag-grid', false);
            $ssr->assertDontSee($shipment->shipment_number);
            $this->assertSame(
                0,
                $queries->filter(fn (string $q) => str_contains($q, 'from `shipments`') || str_contains($q, 'from `shipment_items`'))->count(),
                "SSR [$url] must not query shipments/shipment_items when AG Grid fetches rows asynchronously."
            );

            // Legacy AJAX response still returns accurate combined actual_weight and total_weight (12.345 + 87.655 = 100 Kg).
            $ajax = $this->actingAs($actor)
                ->getJson($url, ['X-Requested-With' => 'XMLHttpRequest'])
                ->assertOk()
                ->assertJsonPath('recordsTotal', 1);

            $row = $ajax->json('data.0');
            $this->assertSame('100 Kg', strip_tags((string) $row['actual_weight']));
            $this->assertSame('100 Kg', strip_tags((string) $row['total_weight']));

            // New AG Grid endpoint returns exact single BCMath actual_weight sum (12.3450 + 87.6550 = 100.0000 Kg).
            $grid = $this->actingAs($actor)
                ->getJson($gridUrl)
                ->assertOk()
                ->assertJsonPath('pagination.total', 1);

            $this->assertSame('100.0000', $grid->json('data.0.cells.actual_weight.raw'));
            $this->assertSame('100 Kg', $grid->json('data.0.cells.actual_weight.formatted'));
        }
    }

    /**
     * @param  array{data: string, name: string}  $sortColumn
     * @param  callable(array): mixed  $extractKey
     * @param  list<mixed>  $expectedDefault
     * @param  list<mixed>  $expectedAsc
     * @param  list<mixed>  $expectedDesc
     */
    private function assertEndpointSortingAndFlatCount(
        User $actor,
        string $url,
        array $sortColumn,
        callable $extractKey,
        array $expectedDefault,
        array $expectedAsc,
        array $expectedDesc,
        bool $assertNoDerivedCount = true,
    ): void {
        $columns = [[
            'data' => $sortColumn['data'],
            'name' => $sortColumn['name'],
            'searchable' => 'false',
            'orderable' => 'true',
            'search' => ['value' => '', 'regex' => 'false'],
        ]];

        // 1. No client order => exact defaultOrder() preserved + no derived count_row_table.
        [$defaultRes, $defaultSql] = $this->fetchDataTableWithSql($actor, $url, [
            'draw' => 1,
            'start' => 0,
            'length' => 25,
            'columns' => $columns,
            'order' => [],
        ]);
        $this->assertSame(
            $expectedDefault,
            array_map($extractKey, $defaultRes->json('data') ?? []),
            "Default order mismatch on [$url]"
        );
        if ($assertNoDerivedCount) {
            $this->assertStringNotContainsString(
                'count_row_table',
                $defaultSql,
                "Derived-table COUNT (count_row_table) still present on default request for [$url]"
            );
        }

        // 2. Client order ASC => overrides base/default order + no derived count_row_table.
        [$ascRes, $ascSql] = $this->fetchDataTableWithSql($actor, $url, [
            'draw' => 2,
            'start' => 0,
            'length' => 25,
            'columns' => $columns,
            'order' => [['column' => 0, 'dir' => 'asc']],
        ]);
        $this->assertSame(
            $expectedAsc,
            array_map($extractKey, $ascRes->json('data') ?? []),
            "Client ASC sort was shadowed on [$url]. SQL:\n$ascSql"
        );
        if ($assertNoDerivedCount) {
            $this->assertStringNotContainsString(
                'count_row_table',
                $ascSql,
                "Derived-table COUNT (count_row_table) still present on ASC sort for [$url]"
            );
        }

        // 3. Client order DESC => reverses ASC order.
        [$descRes, $descSql] = $this->fetchDataTableWithSql($actor, $url, [
            'draw' => 3,
            'start' => 0,
            'length' => 25,
            'columns' => $columns,
            'order' => [['column' => 0, 'dir' => 'desc']],
        ]);
        $this->assertSame(
            $expectedDesc,
            array_map($extractKey, $descRes->json('data') ?? []),
            "Client DESC sort failed on [$url]. SQL:\n$descSql"
        );
        if ($assertNoDerivedCount) {
            $this->assertStringNotContainsString(
                'count_row_table',
                $descSql,
                "Derived-table COUNT (count_row_table) still present on DESC sort for [$url]"
            );
        }
    }

    public function test_whitelisted_eloquent_base_table_column_search_works_while_non_whitelisted_stays_blocked(): void
    {
        $po = PurchaseOrder::create([
            'supplier_id' => $this->supplier->id,
            'currency' => 'USD',
            'po_number' => 'PO/WL/001',
            'status' => 'claim_needed',
            'created_by' => $this->purchasing->id,
        ]);
        $insp1 = QcInspection::create([
            'po_id' => $po->id,
            'inspected_by' => $this->qc->id,
            'status' => 'ng',
            'inspected_at' => '2026-08-10 09:00:00',
        ]);
        $insp2 = QcInspection::create([
            'po_id' => $po->id,
            'inspected_by' => $this->qc->id,
            'status' => 'ng',
            'inspected_at' => '2026-08-12 09:00:00',
        ]);
        $claimA = MaterialClaim::create([
            'inspection_id' => $insp1->id,
            'po_id' => $po->id,
            'submitted_by' => $this->purchasing->id,
            'supplier_id' => $this->supplier->id,
            'status' => 'pending',
            'deadline' => '2026-09-15',
        ]);
        MaterialClaim::create([
            'inspection_id' => $insp2->id,
            'po_id' => $po->id,
            'submitted_by' => $this->purchasing->id,
            'supplier_id' => $this->supplier->id,
            'status' => 'responded',
            'deadline' => '2026-09-25',
        ]);

        // Whitelisted column search (`deadline` -> `material_claims.deadline` inside Yajra columnSearch) must filter accurately.
        [$allowedRes, $allowedSql] = $this->fetchDataTableWithSql($this->supplier, route('supplier.claims.index'), [
            'draw' => 1,
            'start' => 0,
            'length' => 25,
            'columns' => [
                ['data' => 'deadline_display', 'name' => 'deadline', 'searchable' => 'true', 'orderable' => 'true', 'search' => ['value' => '2026-09-15', 'regex' => 'false']],
            ],
            'order' => [],
            'search' => ['value' => '', 'regex' => 'false'],
        ]);
        $this->assertSame(2, $allowedRes->json('recordsTotal'));
        $this->assertSame(1, $allowedRes->json('recordsFiltered'));
        $this->assertSame([$claimA->id], array_map('intval', array_column($allowedRes->json('data'), 'id')));
        $this->assertStringContainsString('`material_claims`.`deadline`', $allowedSql);

        // Non-whitelisted base-table qualified column (`material_claims.resolution_expected`) must remain blocked.
        [$blockedRes, $blockedSql] = $this->fetchDataTableWithSql($this->supplier, route('supplier.claims.index'), [
            'draw' => 2,
            'start' => 0,
            'length' => 25,
            'columns' => [
                ['data' => 'resolution_expected', 'name' => 'material_claims.resolution_expected', 'searchable' => 'true', 'orderable' => 'true', 'search' => ['value' => 'nonexistent', 'regex' => 'false']],
            ],
            'order' => [['column' => 0, 'dir' => 'asc']],
            'search' => ['value' => '', 'regex' => 'false'],
        ]);
        $this->assertSame(2, $blockedRes->json('recordsFiltered'));
        $this->assertStringNotContainsString('resolution_expected', $blockedSql);

        // Case-insensitive blacklist enforcement on BOTH SafeEloquentDataTable and SafeQueryDataTable:
        // uppercase column or table prefixes must never bypass blacklist(['...']).
        foreach (['MATERIAL_CLAIMS.deadline', 'DEADLINE', 'material_claims.DEADLINE'] as $mixedCaseColumn) {
            $craft = Request::create('/test-dt', 'GET', [
                'draw' => 1,
                'start' => 0,
                'length' => 25,
                'columns' => [
                    ['data' => 'x', 'name' => $mixedCaseColumn, 'searchable' => 'true', 'orderable' => 'true', 'search' => ['value' => '2026', 'regex' => 'false']],
                ],
                'order' => [['column' => 0, 'dir' => 'asc']],
            ]);
            app()->instance('request', $craft);
            app()->forgetInstance('datatables.request');

            DB::flushQueryLog();
            DB::enableQueryLog();
            DataTables::eloquent(MaterialClaim::query())
                ->whitelist(['deadline'])
                ->blacklist(['material_claims.deadline', 'deadline'])
                ->toJson();
            $eloquentSql = strtolower(collect(DB::getQueryLog())->pluck('query')->implode("\n"));
            DB::disableQueryLog();

            $this->assertStringNotContainsString('deadline', $eloquentSql, "Eloquent blacklist bypassed by [$mixedCaseColumn]");
        }

        AuthAuditLog::query()->create([
            'user_id' => $this->admin->id,
            'event' => 'login_success',
            'email_attempted' => 'blacklist@example.test',
            'ip_address' => '127.0.0.1',
            'created_at' => '2026-08-05 10:00:00',
        ]);

        foreach (['EMAIL_ATTEMPTED', 'auth_audit_logs.EMAIL_ATTEMPTED', 'AUTH_AUDIT_LOGS.email_attempted'] as $mixedCaseQueryColumn) {
            $craftQuery = Request::create('/test-dt', 'GET', [
                'draw' => 1,
                'start' => 0,
                'length' => 25,
                'columns' => [
                    ['data' => 'x', 'name' => $mixedCaseQueryColumn, 'searchable' => 'true', 'orderable' => 'true', 'search' => ['value' => 'blacklist', 'regex' => 'false']],
                ],
                'order' => [['column' => 0, 'dir' => 'asc']],
            ]);
            app()->instance('request', $craftQuery);
            app()->forgetInstance('datatables.request');

            DB::flushQueryLog();
            DB::enableQueryLog();
            DataTables::query(DB::table('auth_audit_logs'))
                ->blacklist(['email_attempted'])
                ->toJson();
            $querySql = strtolower(collect(DB::getQueryLog())->pluck('query')->implode("\n"));
            DB::disableQueryLog();

            $this->assertStringNotContainsString('email_attempted', $querySql, "Query blacklist bypassed by [$mixedCaseQueryColumn]");
        }
    }

    public function test_computed_joined_and_aliased_columns_sort_accurately_with_active_filters_and_without_clobbering_base_attributes(): void
    {
        config()->set('app.debug', false);

        $this->admin->forceFill(['name' => 'Alpha Admin'])->saveQuietly();
        $this->purchasing->forceFill(['name' => 'Zeta Buyer'])->saveQuietly();
        $supplierTwo = User::factory()->create(['role' => 'supplier', 'name' => 'Supplier Echo']);
        $supplierTwo->supplierScopes()->firstOrCreate(['scope' => 'import']);

        $rate = ExchangeRate::create([
            'currency' => 'USD',
            'rate_to_idr' => 16000,
            'valid_from' => '2026-08-01',
            'created_by' => $this->purchasing->id,
        ]);
        $periodZ = Period::create(['name' => 'Zeta Period', 'month' => 5, 'year' => 2026, 'status' => 'open', 'created_by' => $this->purchasing->id]);
        $periodA = Period::create(['name' => 'Alpha Period', 'month' => 6, 'year' => 2026, 'status' => 'open', 'created_by' => $this->purchasing->id]);

        // PR1: periodZ, creator=Zeta Buyer, 2 invited suppliers, 1 item, total_kg = 200
        $pr1 = PurchaseRequisition::create(['period_id' => $periodZ->id, 'created_by' => $this->purchasing->id, 'pr_number' => 'REQ/05/2026/001', 'status' => 'bidding']);
        $pr1->invitedSuppliers()->attach([$this->supplier->id, $supplierTwo->id]);
        $prItem1 = $pr1->items()->create(['hs_code' => '7209.16.00', 'material_name' => 'Steel Alpha', 'quantity' => 2, 'shape' => 'Flat', 'thickness' => 10.0, 'width' => 1000, 'length' => 2000, 'weight_needed' => 100]);

        // PR2: periodA, creator=Alpha Admin, 1 invited supplier, 2 items, total_kg = 55
        $pr2 = PurchaseRequisition::create(['period_id' => $periodA->id, 'created_by' => $this->admin->id, 'pr_number' => 'REQ/06/2026/002', 'status' => 'bidding']);
        $pr2->invitedSuppliers()->attach([$this->supplier->id]);
        $prItem2 = $pr2->items()->create(['hs_code' => '7209.16.00', 'material_name' => 'Steel Beta', 'quantity' => 5, 'shape' => 'Flat', 'thickness' => 2.0, 'width' => 1000, 'length' => 2000, 'weight_needed' => 10]);
        $pr2->items()->create(['hs_code' => '7209.16.00', 'material_name' => 'Steel Gamma', 'quantity' => 1, 'shape' => 'Round', 'd_outer' => 20, 'length' => 1000, 'weight_needed' => 5]);

        // 1. PurchaseRequisitionController: all joined/computed UI orderable columns sort accurately even with status + search filters!
        $prCases = [
            'period.name' => ['REQ/06/2026/002', 'REQ/05/2026/001'],
            'creator.name' => ['REQ/06/2026/002', 'REQ/05/2026/001'],
            'invited_suppliers_count' => ['REQ/06/2026/002', 'REQ/05/2026/001'],
            'item_count' => ['REQ/05/2026/001', 'REQ/06/2026/002'],
            'total_kg' => ['REQ/06/2026/002', 'REQ/05/2026/001'],
        ];
        foreach ($prCases as $colName => $expectedAsc) {
            [$ascRes, $ascSql] = $this->fetchDataTableWithSql($this->purchasing, route('purchasing.requisitions.index'), [
                'draw' => 1,
                'start' => 0,
                'length' => 25,
                'status' => 'bidding',
                'search' => ['value' => 'REQ', 'regex' => 'false'],
                'columns' => [['data' => $colName, 'name' => $colName, 'searchable' => 'false', 'orderable' => 'true', 'search' => ['value' => '', 'regex' => 'false']]],
                'order' => [['column' => 0, 'dir' => 'asc']],
            ]);
            [$descRes, $descSql] = $this->fetchDataTableWithSql($this->purchasing, route('purchasing.requisitions.index'), [
                'draw' => 2,
                'start' => 0,
                'length' => 25,
                'status' => 'bidding',
                'search' => ['value' => 'REQ', 'regex' => 'false'],
                'columns' => [['data' => $colName, 'name' => $colName, 'searchable' => 'false', 'orderable' => 'true', 'search' => ['value' => '', 'regex' => 'false']]],
                'order' => [['column' => 0, 'dir' => 'desc']],
            ]);

            $this->assertSame($expectedAsc, array_column($ascRes->json('data'), 'pr_number_display'), "PR ASC failed for [$colName]");
            $this->assertSame(array_reverse($expectedAsc), array_column($descRes->json('data'), 'pr_number_display'), "PR DESC failed for [$colName]");
            $this->assertStringNotContainsString('count_row_table', $ascSql);
            $this->assertStringNotContainsString('count_row_table', $descSql);
        }

        // 2. VsBestPriceComparisonController: all 6 computed/aliased UI columns sort accurately in ASC and DESC.
        $po = PurchaseOrder::create([
            'supplier_id' => $this->supplier->id,
            'currency' => 'USD',
            'exchange_rate_id' => $rate->id,
            'po_number' => 'PO/08/2026/301',
            'status' => 'active',
            'created_by' => $this->purchasing->id,
            'estimated_arrival' => '2026-08-25',
        ]);
        $histQuote = Quotation::create(['pr_id' => $pr1->id, 'supplier_id' => $this->supplier->id, 'exchange_rate_id' => $rate->id, 'currency' => 'USD', 'status' => 'accepted', 'submitted_at' => '2026-07-01 09:00:00']);
        $histQuote->items()->create(['pr_item_id' => $prItem1->id, 'price_per_kg' => 8, 'amount' => 1600, 'is_available' => true]);
        $histQuote->items()->create(['pr_item_id' => $prItem2->id, 'price_per_kg' => 4, 'amount' => 200, 'is_available' => true]);
        $po->quotations()->attach($histQuote->id);

        $currQuote = Quotation::create(['pr_id' => $pr2->id, 'supplier_id' => $this->supplier->id, 'exchange_rate_id' => $rate->id, 'currency' => 'USD', 'status' => 'submitted', 'submitted_at' => '2026-09-15 09:00:00']);
        $currQuote->items()->create(['pr_item_id' => $prItem1->id, 'price_per_kg' => 10, 'amount' => 2000, 'is_available' => true]); // diff=+2, 25%, pot=400
        $currQuote->items()->create(['pr_item_id' => $prItem2->id, 'price_per_kg' => 9, 'amount' => 450, 'is_available' => true]);   // diff=+5, 125%, pot=250

        $vsBestUrl = route('purchasing.comparison.vs-best.data', ['date_from' => '2026-09', 'date_to' => '2026-09']);
        $vsBestCases = [
            'dimensions_display' => ['Steel Beta', 'Steel Alpha'],
            'current_price_idr' => ['Steel Beta', 'Steel Alpha'],
            'best_price_idr' => ['Steel Beta', 'Steel Alpha'],
            'diff_idr_per_kg' => ['Steel Alpha', 'Steel Beta'],
            'potential_difference_idr' => ['Steel Beta', 'Steel Alpha'],
            'diff_percent' => ['Steel Alpha', 'Steel Beta'],
        ];
        foreach ($vsBestCases as $colName => $expectedAsc) {
            [$ascRes] = $this->fetchDataTableWithSql($this->purchasing, $vsBestUrl, [
                'draw' => 1, 'start' => 0, 'length' => 25,
                'columns' => [['data' => $colName, 'name' => $colName, 'searchable' => 'false', 'orderable' => 'true', 'search' => ['value' => '', 'regex' => 'false']]],
                'order' => [['column' => 0, 'dir' => 'asc']],
            ]);
            [$descRes] = $this->fetchDataTableWithSql($this->purchasing, $vsBestUrl, [
                'draw' => 2, 'start' => 0, 'length' => 25,
                'columns' => [['data' => $colName, 'name' => $colName, 'searchable' => 'false', 'orderable' => 'true', 'search' => ['value' => '', 'regex' => 'false']]],
                'order' => [['column' => 0, 'dir' => 'desc']],
            ]);

            $this->assertSame($expectedAsc, array_column($ascRes->json('data'), 'material_name'), "VsBest ASC failed for [$colName]");
            $this->assertSame(array_reverse($expectedAsc), array_column($descRes->json('data'), 'material_name'), "VsBest DESC failed for [$colName]");
        }

        // 3. AuthAuditLogController: sorting by whitelisted relation `user.name` with `date_from` active
        // must not fail with ambiguous `created_at` or overwrite `auth_audit_logs.created_at` via SELECT *.
        $auditZeta = AuthAuditLog::query()->create([
            'user_id' => $this->purchasing->id,
            'event' => 'login_success',
            'email_attempted' => 'zeta@example.test',
            'ip_address' => '127.0.0.1',
        ]);
        $auditAlpha = AuthAuditLog::query()->create([
            'user_id' => $this->admin->id,
            'event' => 'login_failed',
            'email_attempted' => 'alpha@example.test',
            'ip_address' => '127.0.0.1',
        ]);
        DB::table('auth_audit_logs')->where('id', $auditZeta->id)->update(['created_at' => '2026-08-05 10:00:00']);
        DB::table('auth_audit_logs')->where('id', $auditAlpha->id)->update(['created_at' => '2026-08-06 10:00:00']);

        [$auditRes] = $this->fetchDataTableWithSql($this->admin, route('admin.auth-audit-logs.data'), [
            'draw' => 1, 'start' => 0, 'length' => 25, 'date_from' => '2026-08-01',
            'columns' => [['data' => 'user_display', 'name' => 'user.name', 'searchable' => 'true', 'orderable' => 'true', 'search' => ['value' => '', 'regex' => 'false']]],
            'order' => [['column' => 0, 'dir' => 'asc']],
        ]);
        $this->assertSame(['alpha@example.test', 'zeta@example.test'], array_column($auditRes->json('data'), 'email_attempted'));
        $this->assertStringContainsString('06 Aug 2026', (string) $auditRes->json('data.0.created_at'));
        $this->assertStringContainsString('05 Aug 2026', (string) $auditRes->json('data.1.created_at'));

        // 4. PurchaseOrderController: sorting by eager-loaded `supplier.name` with `status` + `start_date` filters must not fail with ambiguous columns.
        $this->fetchDataTableWithSql($this->purchasing, route('purchasing.purchase-orders.index'), [
            'draw' => 1, 'start' => 0, 'length' => 25, 'status' => 'active', 'start_date' => '2026-01-01',
            'columns' => [['data' => 'supplier_name', 'name' => 'supplier.name', 'searchable' => 'false', 'orderable' => 'true', 'search' => ['value' => '', 'regex' => 'false']]],
            'order' => [['column' => 0, 'dir' => 'asc']],
        ]);

        // 5. Supplier ClaimController: ordering by accessor `claim_number` (not a DB column) must safely fall back to defaultOrder() without HTTP 500.
        $insp = QcInspection::create(['po_id' => $po->id, 'inspected_by' => $this->qc->id, 'status' => 'ng', 'inspected_at' => '2026-08-20 09:00:00']);
        $claim = MaterialClaim::create([
            'inspection_id' => $insp->id,
            'po_id' => $po->id,
            'submitted_by' => $this->purchasing->id,
            'supplier_id' => $this->supplier->id,
            'status' => 'pending',
            'deadline' => '2026-09-10',
        ]);
        [$claimRes] = $this->fetchDataTableWithSql($this->supplier, route('supplier.claims.index'), [
            'draw' => 1, 'start' => 0, 'length' => 25,
            'columns' => [['data' => 'claim_id', 'name' => 'claim_number', 'searchable' => 'true', 'orderable' => 'true', 'search' => ['value' => '', 'regex' => 'false']]],
            'order' => [['column' => 0, 'dir' => 'asc']],
        ]);
        $this->assertSame([$claim->id], array_map('intval', array_column($claimRes->json('data'), 'id')));
    }

    public function test_multi_column_ordering_and_malformed_order_payloads_fall_back_safely_without_500(): void
    {
        config()->set('app.debug', false);

        $logB = AuthAuditLog::query()->create([
            'user_id' => $this->admin->id,
            'event' => 'login_success',
            'email_attempted' => 'b@example.test',
            'ip_address' => '127.0.0.1',
        ]);
        $logA = AuthAuditLog::query()->create([
            'user_id' => $this->admin->id,
            'event' => 'login_success',
            'email_attempted' => 'a@example.test',
            'ip_address' => '127.0.0.1',
        ]);
        $logZ = AuthAuditLog::query()->create([
            'user_id' => $this->admin->id,
            'event' => 'login_failed',
            'email_attempted' => 'z@example.test',
            'ip_address' => '127.0.0.1',
        ]);
        DB::table('auth_audit_logs')->where('id', $logB->id)->update(['created_at' => '2026-08-03 10:00:00']);
        DB::table('auth_audit_logs')->where('id', $logA->id)->update(['created_at' => '2026-08-01 10:00:00']);
        DB::table('auth_audit_logs')->where('id', $logZ->id)->update(['created_at' => '2026-08-02 10:00:00']);

        // Multi-column sort: event ASC (`login_failed` then `login_success`), then email_attempted ASC (`a` before `b`).
        [$multiRes] = $this->fetchDataTableWithSql($this->admin, route('admin.auth-audit-logs.data'), [
            'draw' => 1, 'start' => 0, 'length' => 25,
            'columns' => [
                ['data' => 'event_display', 'name' => 'event', 'searchable' => 'false', 'orderable' => 'true', 'search' => ['value' => '', 'regex' => 'false']],
                ['data' => 'email_attempted', 'name' => 'email_attempted', 'searchable' => 'false', 'orderable' => 'true', 'search' => ['value' => '', 'regex' => 'false']],
            ],
            'order' => [
                ['column' => 0, 'dir' => 'asc'],
                ['column' => 1, 'dir' => 'asc'],
            ],
        ]);
        $this->assertSame(['z@example.test', 'a@example.test', 'b@example.test'], array_column($multiRes->json('data'), 'email_attempted'));

        // Malformed order / columns payloads must never throw 500 and must fall back to defaultOrder() (created_at DESC => b, z, a).
        $expectedDefault = ['b@example.test', 'z@example.test', 'a@example.test'];
        $malformedPayloads = [
            'order is string' => ['draw' => 1, 'start' => 0, 'length' => 25, 'order' => 'evil'],
            'order column non-numeric' => ['draw' => 2, 'start' => 0, 'length' => 25, 'order' => [['column' => 'abc', 'dir' => 'asc']]],
            'order column out of bounds' => [
                'draw' => 3, 'start' => 0, 'length' => 25,
                'columns' => [['data' => 'email_attempted', 'name' => 'email_attempted', 'searchable' => 'false', 'orderable' => 'true']],
                'order' => [['column' => 99, 'dir' => 'asc']],
            ],
            'order without columns' => ['draw' => 4, 'start' => 0, 'length' => 25, 'order' => [['column' => 0, 'dir' => 'asc']]],
            'invalid SQLi column identifier' => [
                'draw' => 5, 'start' => 0, 'length' => 25,
                'columns' => [['data' => 'x', 'name' => 'id;DROP TABLE users', 'searchable' => 'false', 'orderable' => 'true']],
                'order' => [['column' => 0, 'dir' => 'asc']],
            ],
            'dir is array' => [
                'draw' => 6, 'start' => 0, 'length' => 25,
                'columns' => [['data' => 'email_attempted', 'name' => 'email_attempted', 'searchable' => 'false', 'orderable' => 'true']],
                'order' => [['column' => 0, 'dir' => ['asc']]],
            ],
            'dir is invalid keyword' => [
                'draw' => 7, 'start' => 0, 'length' => 25,
                'columns' => [['data' => 'email_attempted', 'name' => 'email_attempted', 'searchable' => 'false', 'orderable' => 'true']],
                'order' => [['column' => 0, 'dir' => 'sideways']],
            ],
        ];

        foreach ($malformedPayloads as $label => $params) {
            [$res] = $this->fetchDataTableWithSql($this->admin, route('admin.auth-audit-logs.data'), $params);
            $this->assertSame(
                $expectedDefault,
                array_column($res->json('data'), 'email_attempted'),
                "Malformed payload [$label] must fall back to defaultOrder()"
            );
        }
    }

    /**
     * @return array{0: TestResponse, 1: string}
     */
    private function fetchDataTableWithSql(User $actor, string $url, array $params): array
    {
        $separator = str_contains($url, '?') ? '&' : '?';

        DB::flushQueryLog();
        DB::enableQueryLog();
        $response = $this->actingAs($actor)
            ->getJson($url.$separator.http_build_query($params), ['X-Requested-With' => 'XMLHttpRequest'])
            ->assertOk();
        $sql = strtolower(collect(DB::getQueryLog())->pluck('query')->implode("\n"));
        DB::disableQueryLog();

        return [$response, $sql];
    }
}
