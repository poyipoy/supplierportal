<?php

namespace Tests\Feature\Purchasing;

use App\Models\ExchangeRate;
use App\Models\MaterialClaim;
use App\Models\Period;
use App\Models\PurchaseOrder;
use App\Models\PurchaseRequisition;
use App\Models\QcInspection;
use App\Models\Quotation;
use App\Models\SupplierScope;
use App\Models\User;
use App\Support\BusinessTime;
use App\Support\PurchasingNavigation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PurchaseOrderGridEndpointTest extends TestCase
{
    use RefreshDatabase;

    private User $purchasing;

    private User $qc;

    private User $supplierAlpha;

    private User $supplierBeta;

    private User $finance;

    private Period $periodNov;

    private Period $periodDec;

    private ExchangeRate $usdRate;

    protected function setUp(): void
    {
        parent::setUp();

        $this->purchasing = User::factory()->create(['role' => 'purchasing', 'is_active' => true, 'account_status' => User::ACCOUNT_STATUS_ACTIVE]);
        $this->qc = User::factory()->create(['role' => 'qc', 'is_active' => true, 'account_status' => User::ACCOUNT_STATUS_ACTIVE]);
        $this->finance = User::factory()->create(['role' => 'finance', 'is_active' => true, 'account_status' => User::ACCOUNT_STATUS_ACTIVE]);

        $this->supplierAlpha = User::factory()->create(['role' => 'supplier', 'is_active' => true, 'account_status' => User::ACCOUNT_STATUS_ACTIVE, 'name' => 'Alpha Metals Corp']);
        $this->supplierBeta = User::factory()->create(['role' => 'supplier', 'is_active' => true, 'account_status' => User::ACCOUNT_STATUS_ACTIVE, 'name' => 'Beta Steel Works']);
        SupplierScope::query()->updateOrCreate(['supplier_id' => $this->supplierAlpha->id, 'scope' => 'import']);
        SupplierScope::query()->updateOrCreate(['supplier_id' => $this->supplierBeta->id, 'scope' => 'import']);

        $this->periodNov = Period::create([
            'name' => 'November 2026',
            'month' => 11,
            'year' => 2026,
            'status' => 'open',
            'created_by' => $this->purchasing->id,
        ]);
        $this->periodDec = Period::create([
            'name' => 'December 2026',
            'month' => 12,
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

    private function createPoWithLine(array $overrides = []): PurchaseOrder
    {
        $supplier = $overrides['supplier'] ?? $this->supplierAlpha;
        $period = $overrides['period'] ?? $this->periodNov;
        $currency = $overrides['currency'] ?? 'USD';
        $rate = array_key_exists('rate', $overrides) ? $overrides['rate'] : $this->usdRate;
        $amount = $overrides['amount'] ?? '100.00';

        $pr = PurchaseRequisition::create([
            'period_id' => $period->id,
            'created_by' => $this->purchasing->id,
            'pr_number' => $overrides['pr_number'] ?? ('PR/'.uniqid()),
            'status' => 'completed',
        ]);
        $prItem = $pr->items()->create([
            'hs_code' => '7209.16.00',
            'material_name' => 'Cold Rolled Coil',
            'quantity' => 1,
            'shape' => 'Flat',
            'thickness' => 2.0,
            'width' => 1000,
            'length' => 2000,
            'weight_needed' => 100,
        ]);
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
            'price_per_kg' => 1.0,
            'amount' => $amount,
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

    public function test_auth_hashid_guards_and_navigation_data_endpoint_classification(): void
    {
        $this->getJson(route('purchasing.purchase-orders.grid-data'))->assertUnauthorized();
        $this->actingAs($this->supplierAlpha)->getJson(route('purchasing.purchase-orders.grid-data'))->assertForbidden();
        $this->actingAs($this->finance)->getJson(route('purchasing.purchase-orders.grid-data'))->assertForbidden();

        // Raw numeric supplier_id and invalid hash return 404
        $this->actingAs($this->purchasing)
            ->getJson(route('purchasing.purchase-orders.grid-data', ['supplier_id' => $this->supplierAlpha->id]))
            ->assertNotFound();
        $this->actingAs($this->purchasing)
            ->getJson(route('purchasing.purchase-orders.grid-data', ['supplier_id' => 'invalid-hash']))
            ->assertNotFound();

        $this->assertTrue(PurchasingNavigation::isDataEndpointUrl('/purchasing/purchase-orders/grid-data'));
        $this->assertFalse(PurchasingNavigation::isSafeUrl('/purchasing/purchase-orders/grid-data'));
    }

    public function test_returns_zero_raw_html_typed_cells_full_remark_authorized_actions_and_exact_bcmath_totals(): void
    {
        $longRemark = 'Urgent aerospace shipment <script>alert(1)</script> with 100% traceability requirement exceeding forty characters cleanly';

        // PO 1: 125.50 USD * 16000 = 2,008,000.00 IDR, active claim
        $poClaimed = $this->createPoWithLine([
            'supplier' => $this->supplierAlpha,
            'period' => $this->periodNov,
            'pr_number' => 'PR/11/2026/101',
            'po_number' => 'PO/11/2026/101',
            'amount' => '125.50',
            'status' => 'claim_needed',
            'notes' => $longRemark,
        ]);
        $insp1 = QcInspection::create([
            'po_id' => $poClaimed->id,
            'inspected_by' => $this->qc->id,
            'status' => 'ng',
            'inspected_at' => now(),
        ]);
        $claim1 = MaterialClaim::create([
            'inspection_id' => $insp1->id,
            'po_id' => $poClaimed->id,
            'submitted_by' => $this->purchasing->id,
            'supplier_id' => $this->supplierAlpha->id,
            'status' => 'pending',
            'description' => 'Damaged surface',
            'deadline' => BusinessTime::today()->addDays(5)->toDateString(),
        ]);

        // PO 2: 200.25 USD * 16000 = 3,204,000.00 IDR, unattached NG inspection -> create_claim action
        $poNeedsClaim = $this->createPoWithLine([
            'supplier' => $this->supplierBeta,
            'period' => $this->periodDec,
            'pr_number' => 'PR/12/2026/202',
            'po_number' => 'PO/12/2026/202',
            'amount' => '200.25',
            'status' => 'claim_needed',
        ]);
        $insp2 = QcInspection::create([
            'po_id' => $poNeedsClaim->id,
            'inspected_by' => $this->qc->id,
            'status' => 'ng',
            'inspected_at' => now(),
        ]);

        // PO 3: foreign currency with NO snapshot rate -> resolved_total_idr NULL (excluded from sum, reported via hint)
        $poNoRate = $this->createPoWithLine([
            'supplier' => $this->supplierAlpha,
            'currency' => 'USD',
            'rate' => null,
            'po_number' => 'PO/12/2026/303',
            'amount' => '500.00',
            'status' => 'active',
        ]);

        $res = $this->actingAs($this->purchasing)
            ->getJson(route('purchasing.purchase-orders.grid-data'))
            ->assertOk()
            ->assertHeader('Cache-Control', 'no-store, private')
            ->assertJsonPath('meta.version', 1)
            ->assertJsonPath('pagination.total', 3);

        // Exact BCMath total: 2,008,000.00 + 3,204,000.00 = 5,212,000.00 (PO 3 missing rate excluded with hint)
        $this->assertSame('5212000.00', $res->json('totals.total_idr.raw'));
        $this->assertStringContainsString('5.212.000', (string) $res->json('totals.total_idr.formatted'));
        $this->assertNotEmpty($res->json('totals.total_idr.tooltip'));

        $rows = collect($res->json('data'));
        $row1 = $rows->firstWhere('id', $poClaimed->getRouteKey());
        $row2 = $rows->firstWhere('id', $poNeedsClaim->getRouteKey());
        $row3 = $rows->firstWhere('id', $poNoRate->getRouteKey());

        // Full remark text preserved (no Str::limit truncation), typed cells with zero raw HTML tags injected by server
        $this->assertSame($longRemark, $row1['cells']['remark']['formatted']);
        $this->assertSame('link', $row1['cells']['po_number']['type']);
        $this->assertSame('status', $row1['cells']['status']['type']);
        $this->assertSame('money', $row1['cells']['total_idr']['type']);
        $this->assertSame('date', $row1['cells']['estimated_arrival']['type']);
        $this->assertSame('2008000.00', $row1['cells']['total_idr']['raw']);

        // Missing exchange rate cell flagged cleanly
        $this->assertTrue($row3['cells']['total_idr']['unavailable']);
        $this->assertNull($row3['cells']['total_idr']['raw']);

        // Authorized actions match claim state
        $row1ActionKeys = collect($row1['actions'])->pluck('key')->all();
        $this->assertContains('detail', $row1ActionKeys);
        $this->assertContains('view_claim', $row1ActionKeys);
        $this->assertContains('print_pdf', $row1ActionKeys);
        $this->assertStringContainsString($claim1->getRouteKey(), collect($row1['actions'])->firstWhere('key', 'view_claim')['url']);

        $row2ActionKeys = collect($row2['actions'])->pluck('key')->all();
        $this->assertContains('create_claim', $row2ActionKeys);
        $this->assertStringContainsString($insp2->getRouteKey(), collect($row2['actions'])->firstWhere('key', 'create_claim')['url']);

        // Smart Panel uses canonical entityType = import-po
        $this->assertSame(
            route('context-panel.show', ['entityType' => 'import-po', 'hash' => $poClaimed->getRouteKey()], false),
            $row1['meta']['smart_panel_url'],
        );

        // Record window updated for Prev/Next navigation on PO Show
        $window = session('purchasing.record_windows.purchasing.purchase-orders.index', []);
        $this->assertCount(3, $window);
        $this->assertContains($poClaimed->getRouteKey(), $window);
    }

    public function test_qbe_filters_all_8_columns_and_multi_sorts_supplier_and_total_idr_deterministically(): void
    {
        // PO A: Alpha Metals, Nov, 100 USD = 1,600,000 IDR, overdue (past ETA, active, no shipments)
        $poA = $this->createPoWithLine([
            'supplier' => $this->supplierAlpha,
            'period' => $this->periodNov,
            'pr_number' => 'PR/11/2026/001',
            'po_number' => 'PO/11/2026/001',
            'amount' => '100.00',
            'status' => 'active',
            'estimated_arrival' => BusinessTime::today()->subDays(5)->toDateString(),
            'notes' => '100% copper_lot special',
        ]);

        // PO B: Beta Steel, Dec, 300 USD = 4,800,000 IDR, completed
        $poB = $this->createPoWithLine([
            'supplier' => $this->supplierBeta,
            'period' => $this->periodDec,
            'pr_number' => 'PR/12/2026/002',
            'po_number' => 'PO/12/2026/002',
            'amount' => '300.00',
            'status' => 'completed',
            'estimated_arrival' => BusinessTime::today()->addDays(12)->toDateString(),
            'notes' => 'Standard steel lot',
        ]);

        // PO C: Alpha Metals, Nov, missing rate (NULL total_idr), active (on schedule)
        $poC = $this->createPoWithLine([
            'supplier' => $this->supplierAlpha,
            'period' => $this->periodNov,
            'currency' => 'USD',
            'rate' => null,
            'pr_number' => 'PR/11/2026/003',
            'po_number' => 'PO/11/2026/003',
            'amount' => '50.00',
            'status' => 'active',
            'estimated_arrival' => BusinessTime::today()->addDays(20)->toDateString(),
            'notes' => 'Pending rate confirmation',
        ]);

        // 1. QBE po_number
        $this->actingAs($this->purchasing)
            ->getJson(route('purchasing.purchase-orders.grid-data', ['filters' => ['po_number' => ['op' => 'contains', 'val' => '2026/002']]]))
            ->assertOk()
            ->assertJsonPath('pagination.total', 1)
            ->assertJsonPath('data.0.id', $poB->getRouteKey());

        // 2. QBE supplier_name
        $this->actingAs($this->purchasing)
            ->getJson(route('purchasing.purchase-orders.grid-data', ['filters' => ['supplier_name' => ['op' => 'contains', 'val' => 'Beta Steel']]]))
            ->assertOk()
            ->assertJsonPath('pagination.total', 1)
            ->assertJsonPath('data.0.id', $poB->getRouteKey());

        // 3. QBE period_name
        $this->actingAs($this->purchasing)
            ->getJson(route('purchasing.purchase-orders.grid-data', ['filters' => ['period_name' => ['op' => 'contains', 'val' => 'December']]]))
            ->assertOk()
            ->assertJsonPath('pagination.total', 1)
            ->assertJsonPath('data.0.id', $poB->getRouteKey());

        // 4. QBE pr_reference
        $this->actingAs($this->purchasing)
            ->getJson(route('purchasing.purchase-orders.grid-data', ['filters' => ['pr_reference' => ['op' => 'eq', 'val' => 'PR/11/2026/003']]]))
            ->assertOk()
            ->assertJsonPath('pagination.total', 1)
            ->assertJsonPath('data.0.id', $poC->getRouteKey());

        // 5. QBE remark with literal % and _ wildcards escaped
        $this->actingAs($this->purchasing)
            ->getJson(route('purchasing.purchase-orders.grid-data', ['filters' => ['remark' => ['op' => 'contains', 'val' => '100% copper_lot']]]))
            ->assertOk()
            ->assertJsonPath('pagination.total', 1)
            ->assertJsonPath('data.0.id', $poA->getRouteKey());

        // 6. QBE total_idr numeric comparison
        $this->actingAs($this->purchasing)
            ->getJson(route('purchasing.purchase-orders.grid-data', ['filters' => ['total_idr' => ['op' => 'gte', 'val' => '4000000']]]))
            ->assertOk()
            ->assertJsonPath('pagination.total', 1)
            ->assertJsonPath('data.0.id', $poB->getRouteKey())
            ->assertJsonPath('totals.total_idr.raw', '4800000.00');

        // 7. QBE status = overdue uses Gate 2 PUR-08 whereOverdue()
        $this->actingAs($this->purchasing)
            ->getJson(route('purchasing.purchase-orders.grid-data', ['filters' => ['status' => ['op' => 'eq', 'val' => 'overdue']]]))
            ->assertOk()
            ->assertJsonPath('pagination.total', 1)
            ->assertJsonPath('data.0.id', $poA->getRouteKey());

        // 8. QBE estimated_arrival date filter
        $this->actingAs($this->purchasing)
            ->getJson(route('purchasing.purchase-orders.grid-data', ['filters' => ['estimated_arrival' => ['op' => 'gte', 'val' => BusinessTime::today()->addDays(15)->toDateString()]]]))
            ->assertOk()
            ->assertJsonPath('pagination.total', 1)
            ->assertJsonPath('data.0.id', $poC->getRouteKey());

        // 9. Server-side sort on total_idr DESC & ASC keeps NULL-rate PO deterministically LAST
        $descIds = collect($this->actingAs($this->purchasing)
            ->getJson(route('purchasing.purchase-orders.grid-data', ['sort' => [['col' => 'total_idr', 'dir' => 'desc']]]))
            ->assertOk()
            ->json('data'))->pluck('id')->all();
        $this->assertSame([$poB->getRouteKey(), $poA->getRouteKey(), $poC->getRouteKey()], $descIds);

        $ascIds = collect($this->actingAs($this->purchasing)
            ->getJson(route('purchasing.purchase-orders.grid-data', ['sort' => [['col' => 'total_idr', 'dir' => 'asc']]]))
            ->assertOk()
            ->json('data'))->pluck('id')->all();
        $this->assertSame([$poA->getRouteKey(), $poB->getRouteKey(), $poC->getRouteKey()], $ascIds);

        // 10. Multi-sort: supplier_name ASC, po_number DESC
        $multiIds = collect($this->actingAs($this->purchasing)
            ->getJson(route('purchasing.purchase-orders.grid-data', [
                'sort' => [
                    ['col' => 'supplier_name', 'dir' => 'asc'],
                    ['col' => 'po_number', 'dir' => 'desc'],
                ],
            ]))
            ->assertOk()
            ->json('data'))->pluck('id')->all();
        $this->assertSame([$poC->getRouteKey(), $poA->getRouteKey(), $poB->getRouteKey()], $multiIds);

        // 11. Period QBE matches annual period by displayed year AND monthly period by formatted MM/YYYY label
        $annualPeriod = Period::create([
            'name' => 'Annual Plan',
            'month' => null,
            'year' => 2027,
            'status' => 'open',
            'created_by' => $this->purchasing->id,
        ]);
        $poAnnual = $this->createPoWithLine([
            'supplier' => $this->supplierAlpha,
            'period' => $annualPeriod,
            'pr_number' => 'PR/2027/001',
            'po_number' => 'PO/2027/001',
            'amount' => '150.00',
            'status' => 'active',
        ]);

        $this->actingAs($this->purchasing)
            ->getJson(route('purchasing.purchase-orders.grid-data', ['filters' => ['period_name' => ['op' => 'contains', 'val' => '2027']]]))
            ->assertOk()
            ->assertJsonPath('pagination.total', 1)
            ->assertJsonPath('data.0.id', $poAnnual->getRouteKey());

        $this->actingAs($this->purchasing)
            ->getJson(route('purchasing.purchase-orders.grid-data', ['filters' => ['period_name' => ['op' => 'contains', 'val' => '12/2026']]]))
            ->assertOk()
            ->assertJsonPath('pagination.total', 1)
            ->assertJsonPath('data.0.id', $poB->getRouteKey());

        // 12. total_idr QBE OP_IN matches exact resolved IDR totals
        $this->actingAs($this->purchasing)
            ->getJson(route('purchasing.purchase-orders.grid-data', [
                'filters' => [
                    'total_idr' => ['op' => 'in', 'values' => ['1600000', '2400000']],
                ],
            ]))
            ->assertOk()
            ->assertJsonPath('pagination.total', 2)
            ->assertJsonPath('totals.total_idr.raw', '4000000.00');
    }
}
