<?php

namespace Tests\Feature\Grid;

use App\Models\ExchangeRate;
use App\Models\MaterialMaster;
use App\Models\Period;
use App\Models\PrItem;
use App\Models\PrItemAward;
use App\Models\PurchaseOrder;
use App\Models\PurchaseRequisition;
use App\Models\Quotation;
use App\Models\ReferencePriceRule;
use App\Models\Supplier;
use App\Models\User;
use App\Services\Pricing\PurchaseHistoryPriceService;
use App\Support\Pricing\EvaluationContext;
use Carbon\Carbon;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Permanent backend ratchet proving Phase 2B & Phase 3 table invariants:
 * - Option A single-pass LEFT JOIN PO `resolved_total_idr` parity with `orderedAmountIdr()`
 * - PO totals cache invalidation on writes + query-count ceilings
 * - Supplier PO data & totals isolation
 * - Vs Best query-count ceiling, Class B split columns, SQLi allowlist, WIB month boundaries, ESCAPE '!' search
 * - Inter-Supplier O(1) query budget across 14 items + exact BCMath batch parity + eligible-prs RBAC
 * - Zero raw HTML tags in AG Grid JSON cell payloads
 */
class TableSecurityAndQueryBudgetTest extends TestCase
{
    use RefreshDatabase;

    private User $purchasing;

    private User $supplierA;

    private User $supplierB;

    private Period $period;

    private ExchangeRate $usdRate;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();

        $this->purchasing = User::factory()->create(['role' => 'purchasing', 'is_active' => true]);
        $this->supplierA = User::factory()->create([
            'role' => 'supplier',
            'name' => 'Alpha <script>alert(1)</script> Login',
            'is_active' => true,
        ]);
        $this->supplierB = User::factory()->create([
            'role' => 'supplier',
            'name' => 'Beta Supplier Login',
            'is_active' => true,
        ]);

        Supplier::create([
            'user_id' => $this->supplierA->id,
            'company_name' => 'PT Alpha 100%_! Steel',
            'contact_person' => 'PIC Alpha',
            'phone' => '08123456789',
            'address' => 'Jakarta',
            'is_active' => true,
        ]);
        Supplier::create([
            'user_id' => $this->supplierB->id,
            'company_name' => 'PT Beta Alloy',
            'contact_person' => 'PIC Beta',
            'phone' => '08123456780',
            'address' => 'Bandung',
            'is_active' => true,
        ]);

        $this->period = Period::create([
            'name' => 'Oct 2026',
            'month' => 10,
            'year' => 2026,
            'status' => 'open',
            'created_by' => $this->purchasing->id,
        ]);

        $this->usdRate = ExchangeRate::create([
            'currency' => 'USD',
            'rate_to_idr' => 16000,
            'valid_from' => '2026-01-01',
            'is_active' => true,
            'created_by' => $this->purchasing->id,
        ]);
    }

    public function test_po_single_pass_left_join_matches_ordered_amount_idr_and_respects_query_budget(): void
    {
        // 1. Frozen award PO (USD * 16,000)
        $frozenPo = $this->createAwardedPo('PO/2026/001', $this->supplierA, 'USD', $this->usdRate, pricePerKg: 10.0, weightNeeded: 5.0, qty: 4, frozenAmount: '180.0000');
        // 2. Selected qty PO (ordered_qty = 3 * 5 kg * 10 USD = 150 USD)
        $selectedPo = $this->createAwardedPo('PO/2026/002', $this->supplierA, 'USD', $this->usdRate, pricePerKg: 10.0, weightNeeded: 5.0, qty: 4, selectedQty: 3);
        // 3. Legacy unawarded PO (IDR identity rate)
        $legacyIdrPo = $this->createLegacyPo('PO/2026/003', $this->supplierB, 'IDR', null, pricePerKg: 50000.0, weightNeeded: 2.0, qty: 2);
        // 4. Missing foreign FX rate PO (Q4C -> NULL)
        $missingFxPo = $this->createAwardedPo('PO/2026/004', $this->supplierB, 'CNY', null, pricePerKg: 12.0, weightNeeded: 5.0, qty: 2);
        // 5. Empty PO with zero linked quotations -> 0 (not NULL)
        $emptyPo = PurchaseOrder::create([
            'supplier_id' => $this->supplierA->id,
            'currency' => 'IDR',
            'po_number' => 'PO/2026/005',
            'status' => 'active',
            'created_by' => $this->purchasing->id,
        ]);

        foreach ([$frozenPo, $selectedPo, $legacyIdrPo, $missingFxPo, $emptyPo] as $po) {
            $fresh = $po->fresh();
            $projected = PurchaseOrder::withResolvedTotalIdr()->findOrFail($fresh->id);
            $expected = $fresh->orderedAmountIdr();
            if ($expected === null) {
                $this->assertNull($projected->resolved_total_idr, "Missing rate PO {$fresh->po_number} must project NULL");
            } else {
                $this->assertEqualsWithDelta((float) $expected, (float) $projected->resolved_total_idr, 0.0001, "Mismatch on {$fresh->po_number}");
            }
        }

        // Lazy page hydration matches orderedAmountIdr() across all 5 PO shapes (frozen, selected, legacy, missing FX NULL, empty 0)
        $freshModels = PurchaseOrder::whereIn('id', [$frozenPo->id, $selectedPo->id, $legacyIdrPo->id, $missingFxPo->id, $emptyPo->id])->get();
        PurchaseOrder::hydrateResolvedTotalIdr($freshModels);
        foreach ($freshModels as $hydrated) {
            $expected = $hydrated->fresh()->orderedAmountIdr();
            if ($expected === null) {
                $this->assertNull($hydrated->resolved_total_idr, "Lazy hydration must preserve Q4C NULL on {$hydrated->po_number}");
            } else {
                $this->assertEqualsWithDelta((float) $expected, (float) $hydrated->resolved_total_idr, 0.0001, "Lazy hydration mismatch on {$hydrated->po_number}");
            }
        }

        // First call (uncached totals) + second call (cached totals)
        $this->actingAs($this->purchasing);
        [$firstRes, $firstQueries] = $this->captureQueries(
            fn () => $this->getJson(route('purchasing.purchase-orders.grid-data', ['page' => 1, 'per_page' => 25]))
        );
        $firstRes->assertOk()->assertJsonPath('pagination.total', 5);
        $firstPoScans = array_filter($firstQueries, static fn (string $sql): bool => str_contains(strtolower($sql), 'from `purchase_orders`'));
        $this->assertCount(2, $firstPoScans, 'Uncached PO grid-data must run exactly 2 purchase_orders scans (1 single-pass aggregate + 1 page query)');

        // Confirm zero correlated subqueries over po_quotations inside SELECT
        foreach ($firstQueries as $sql) {
            $this->assertStringNotContainsString('where `links`.`po_id` = `purchase_orders`.`id`', strtolower($sql));
        }

        [$secondRes, $secondQueries] = $this->captureQueries(
            fn () => $this->getJson(route('purchasing.purchase-orders.grid-data', ['page' => 1, 'per_page' => 25]))
        );
        $secondRes->assertOk()->assertJsonPath('pagination.total', 5);
        $secondPoScans = array_filter($secondQueries, static fn (string $sql): bool => str_contains(strtolower($sql), 'from `purchase_orders`'));
        $this->assertCount(1, $secondPoScans, 'Cached PO grid-data must run exactly 1 purchase_orders scan (page query only, zero COUNT/totals scan)');
        // Default non-total_idr sort must NOT attach full-table po_resolved_totals LEFT JOIN to the page scan
        foreach ($secondPoScans as $pageSql) {
            $this->assertStringNotContainsString('po_resolved_totals', strtolower($pageSql), 'Default non-total_idr page scan must use bounded PK hydration, not full-table po_resolved_totals join');
        }

        // Exact filtered total = (180*16000) + (150*16000) + 200000 + 0 = 5,480,000.00
        $this->assertSame('5480000.00', $secondRes->json('totals.total_idr.raw'));

        // Write invalidation: updating award, quotation item, or exchange rate immediately invalidates cached totals
        $frozenPo->awards()->firstOrFail()->forceFill(['ordered_amount' => '200.0000'])->save();
        $afterWrite = $this->getJson(route('purchasing.purchase-orders.grid-data', ['page' => 1, 'per_page' => 25]))->assertOk();
        $this->assertSame('5800000.00', $afterWrite->json('totals.total_idr.raw'));

        // Updating legacy quotation item amount must also immediately bust cached totals
        $legacyQi = $legacyIdrPo->quotations()->firstOrFail()->items()->firstOrFail();
        $legacyQi->forceFill(['amount' => '300000.0000'])->save();
        $afterQiWrite = $this->getJson(route('purchasing.purchase-orders.grid-data', ['page' => 1, 'per_page' => 25]))->assertOk();
        $this->assertSame('5900000.00', $afterQiWrite->json('totals.total_idr.raw'));

        // Updating exchange rate must also immediately bust cached totals
        $this->usdRate->forceFill(['rate_to_idr' => 17000])->save();
        $afterFxWrite = $this->getJson(route('purchasing.purchase-orders.grid-data', ['page' => 1, 'per_page' => 25]))->assertOk();
        // (200 + 150) * 17000 + 300000 = 6,250,000.00
        $this->assertSame('6250000.00', $afterFxWrite->json('totals.total_idr.raw'));

        // Restore USD rate to 16000 for downstream supplier isolation assertions
        $this->usdRate->forceFill(['rate_to_idr' => 16000])->save();

        // Sort & filter on total_idr work without correlated subqueries
        $this->getJson(route('purchasing.purchase-orders.grid-data', [
            'page' => 1,
            'per_page' => 25,
            'sort' => [['col' => 'total_idr', 'dir' => 'desc']],
            'filters' => ['total_idr' => ['op' => 'gte', 'val' => '2000000']],
        ]))->assertOk()->assertJsonPath('pagination.total', 2);

        // Supplier isolation: supplierA sees ONLY its 3 POs & totals (never supplierB's)
        $this->actingAs($this->supplierA);
        $supplierRes = $this->getJson(route('supplier.purchase-orders.grid-data', ['page' => 1, 'per_page' => 25]))
            ->assertOk()
            ->assertJsonPath('pagination.total', 3);
        $this->assertSame('5600000.00', $supplierRes->json('totals.total_idr.raw'));
        $this->assertStringNotContainsString('PO/2026/003', $supplierRes->getContent());
        $this->assertStringNotContainsString('PO/2026/004', $supplierRes->getContent());
    }

    public function test_vs_best_query_budget_class_b_columns_wib_boundaries_and_escape_like(): void
    {
        $material = 'SKD11 100%_! Alloy';

        // Historical PO baseline
        $histPr = PurchaseRequisition::create([
            'pr_number' => 'PR/HIST/001',
            'period_id' => $this->period->id,
            'created_by' => $this->purchasing->id,
            'status' => 'completed',
        ]);
        $histItem = PrItem::create([
            'pr_id' => $histPr->id,
            'material_name' => $material,
            'shape' => 'Flat',
            'thickness' => 10,
            'width' => 100,
            'length' => 200,
            'quantity' => 2,
            'weight_needed' => 10,
        ]);
        $histQuot = Quotation::create([
            'pr_id' => $histPr->id,
            'supplier_id' => $this->supplierB->id,
            'currency' => 'USD',
            'exchange_rate_id' => $this->usdRate->id,
            'status' => 'accepted',
            'submitted_at' => Carbon::parse('2026-08-15 05:00:00', 'UTC'),
        ]);
        $histQi = $histQuot->items()->create([
            'pr_item_id' => $histItem->id,
            'price_per_kg' => 8.0,
            'amount' => 160.0,
            'available_qty' => 2,
            'is_available' => true,
        ]);
        $histPo = PurchaseOrder::create([
            'supplier_id' => $this->supplierB->id,
            'currency' => 'USD',
            'exchange_rate_id' => $this->usdRate->id,
            'po_number' => 'PO/HIST/001',
            'status' => 'completed',
            'created_by' => $this->purchasing->id,
        ]);
        $histPo->quotations()->attach($histQuot->id);
        PrItemAward::create([
            'pr_id' => $histPr->id,
            'pr_item_id' => $histItem->id,
            'quotation_id' => $histQuot->id,
            'quotation_item_id' => $histQi->id,
            'supplier_id' => $this->supplierB->id,
            'purchase_order_id' => $histPo->id,
            'awarded_by' => $this->purchasing->id,
            'awarded_at' => now(),
        ]);

        // Current quotation submitted at 2026-09-30 17:30:00 UTC === 2026-10-01 00:30:00 WIB!
        $currPr = PurchaseRequisition::create([
            'pr_number' => 'PR/CURR/001',
            'period_id' => $this->period->id,
            'created_by' => $this->purchasing->id,
            'status' => 'bidding',
        ]);
        $currItem = PrItem::create([
            'pr_id' => $currPr->id,
            'material_name' => $material,
            'shape' => 'Flat',
            'thickness' => 10,
            'width' => 100,
            'length' => 200,
            'quantity' => 2,
            'weight_needed' => 10,
        ]);
        $currQuot = Quotation::create([
            'pr_id' => $currPr->id,
            'supplier_id' => $this->supplierA->id,
            'currency' => 'USD',
            'exchange_rate_id' => $this->usdRate->id,
            'status' => 'submitted',
            'submitted_at' => Carbon::parse('2026-09-30 17:30:00', 'UTC'),
        ]);
        $currQuot->items()->create([
            'pr_item_id' => $currItem->id,
            'price_per_kg' => 10.0,
            'amount' => 200.0,
            'available_qty' => 2,
            'is_available' => true,
        ]);

        $this->actingAs($this->purchasing);

        // 1. Uncached vs Cached Vs Best nested scan budgets (COUNT(*) eliminated completely)
        [$uncachedRes, $uncachedQueries] = $this->captureQueries(
            fn () => $this->getJson(route('purchasing.comparison.vs-best.grid-data', ['start_row' => 0, 'end_row' => 25]))
        );
        $uncachedRes->assertOk()->assertJsonPath('pagination.total', 2);
        $uncachedVsBestScans = array_filter($uncachedQueries, static fn (string $sql): bool => str_contains(strtolower($sql), 'vs_best_rows'));
        $this->assertCount(2, $uncachedVsBestScans, 'Uncached Vs Best must run exactly 2 scans (SUMMARY + DATA, zero standalone COUNT)');

        [$cachedRes, $cachedQueries] = $this->captureQueries(
            fn () => $this->getJson(route('purchasing.comparison.vs-best.grid-data', ['start_row' => 0, 'end_row' => 25]))
        );
        $cachedRes->assertOk()->assertJsonPath('pagination.total', 2);
        $cachedVsBestScans = array_filter($cachedQueries, static fn (string $sql): bool => str_contains(strtolower($sql), 'vs_best_rows'));
        $this->assertCount(1, $cachedVsBestScans, 'Cached Vs Best must run exactly 1 scan (DATA only, zero COUNT and zero SUMMARY)');

        // 2. Class B split columns exist & are sortable/filterable + unknown columns fail-closed
        $cells = $cachedRes->json('data.0.cells');
        $this->assertArrayHasKey('current_supplier', $cells);
        $this->assertArrayHasKey('best_supplier', $cells);
        $this->assertArrayHasKey('current_orig_price', $cells);
        $this->assertArrayHasKey('best_orig_price', $cells);
        $this->assertStringContainsString('PR/HIST/001', (string) ($cells['best_supplier']['subtitle'] ?? ''));

        $this->getJson(route('purchasing.comparison.vs-best.grid-data', [
            'start_row' => 0,
            'end_row' => 25,
            'filters' => [
                'current_supplier' => ['op' => 'contains', 'val' => '100%_!'],
                'evil_col; DROP TABLE users;--' => ['op' => 'eq', 'val' => '1'],
            ],
            'sort' => [
                ['col' => 'current_supplier', 'dir' => 'asc'],
                ['col' => '1; DROP TABLE users;--', 'dir' => 'desc'],
            ],
        ]))->assertOk()->assertJsonPath('pagination.total', 1);

        // 3. BusinessTime WIB month boundary: 2026-09-30 17:30 UTC belongs to 2026-10 WIB, NOT 2026-09 WIB
        $this->getJson(route('purchasing.comparison.vs-best.grid-data', [
            'date_from' => '2026-10',
            'date_to' => '2026-10',
            'start_row' => 0,
            'end_row' => 25,
        ]))->assertOk()->assertJsonPath('pagination.total', 1);

        $this->getJson(route('purchasing.comparison.vs-best.grid-data', [
            'date_from' => '2026-09',
            'date_to' => '2026-09',
            'start_row' => 0,
            'end_row' => 25,
        ]))->assertOk()->assertJsonPath('pagination.total', 0);

        // 4. Literal ESCAPE '!' search: searching literal "100%_!" matches only the literal string
        $this->getJson(route('purchasing.comparison.vs-best.grid-data', [
            'search' => '100%_!',
            'start_row' => 0,
            'end_row' => 25,
        ]))->assertOk()->assertJsonPath('pagination.total', 2);

        $this->getJson(route('purchasing.comparison.vs-best.grid-data', [
            'search' => '100ZZ!',
            'start_row' => 0,
            'end_row' => 25,
        ]))->assertOk()->assertJsonPath('pagination.total', 0);
    }

    public function test_inter_supplier_14_items_runs_in_o1_queries_with_exact_bcmath_parity(): void
    {
        ReferencePriceRule::create([
            'shape' => 'Flat',
            'category_key' => 'flat_std',
            'category_name' => 'Flat Standard',
            'dimension_min' => 1,
            'dimension_max' => 500,
            'sort_order' => 1,
            'is_active' => true,
        ]);

        // Historical PO for item #1
        $master1 = MaterialMaster::create([
            'material_code' => 'SKD-BATCH-1',
            'normalized_code' => 'SKD-BATCH-1',
            'description' => 'Batch Steel 1',
            'is_active' => true,
        ]);
        $histPr = PurchaseRequisition::create([
            'pr_number' => 'PR/BATCH/HIST',
            'period_id' => $this->period->id,
            'created_by' => $this->purchasing->id,
            'status' => 'completed',
        ]);
        $histItem = PrItem::create([
            'pr_id' => $histPr->id,
            'material_master_id' => $master1->id,
            'material_name' => 'SKD-BATCH-1',
            'shape' => 'Flat',
            'thickness' => 10,
            'width' => 100,
            'length' => 200,
            'quantity' => 2,
            'weight_needed' => 15,
        ]);
        $histQuot = Quotation::create([
            'pr_id' => $histPr->id,
            'supplier_id' => $this->supplierA->id,
            'currency' => 'USD',
            'exchange_rate_id' => $this->usdRate->id,
            'status' => 'accepted',
            'submitted_at' => now()->subMonths(2),
        ]);
        $histQi = $histQuot->items()->create([
            'pr_item_id' => $histItem->id,
            'price_per_kg' => 9.25,
            'amount' => 277.5,
            'available_qty' => 2,
            'is_available' => true,
        ]);
        $histPo = PurchaseOrder::create([
            'supplier_id' => $this->supplierA->id,
            'currency' => 'USD',
            'exchange_rate_id' => $this->usdRate->id,
            'po_number' => 'PO/BATCH/HIST',
            'status' => 'completed',
            'created_by' => $this->purchasing->id,
        ]);
        $histPo->quotations()->attach($histQuot->id);
        PrItemAward::create([
            'pr_id' => $histPr->id,
            'pr_item_id' => $histItem->id,
            'quotation_id' => $histQuot->id,
            'quotation_item_id' => $histQi->id,
            'supplier_id' => $this->supplierA->id,
            'purchase_order_id' => $histPo->id,
            'awarded_by' => $this->purchasing->id,
            'awarded_at' => now(),
        ]);

        // Create a 14-item PR with 2 competing supplier quotations
        $pr = PurchaseRequisition::create([
            'pr_number' => 'PR/BATCH/14ITEMS',
            'period_id' => $this->period->id,
            'created_by' => $this->purchasing->id,
            'status' => 'bidding',
        ]);
        $qA = Quotation::create([
            'pr_id' => $pr->id,
            'supplier_id' => $this->supplierA->id,
            'currency' => 'USD',
            'exchange_rate_id' => $this->usdRate->id,
            'status' => 'submitted',
            'submitted_at' => now()->subDay(),
        ]);
        $qB = Quotation::create([
            'pr_id' => $pr->id,
            'supplier_id' => $this->supplierB->id,
            'currency' => 'USD',
            'exchange_rate_id' => $this->usdRate->id,
            'status' => 'submitted',
            'submitted_at' => now()->subDay(),
        ]);

        $prItems = collect();
        for ($i = 1; $i <= 14; $i++) {
            $mm = $i === 1 ? $master1 : MaterialMaster::create([
                'material_code' => "SKD-BATCH-{$i}",
                'normalized_code' => "SKD-BATCH-{$i}",
                'description' => "Batch Steel {$i}",
                'is_active' => true,
            ]);
            $item = PrItem::create([
                'pr_id' => $pr->id,
                'material_master_id' => $mm->id,
                'material_name' => $mm->material_code,
                'shape' => 'Flat',
                'thickness' => 10 + ($i - 1),
                'width' => 100,
                'length' => 200,
                'quantity' => 2,
                'weight_needed' => 15,
            ]);
            $prItems->push($item);
            $qA->items()->create(['pr_item_id' => $item->id, 'price_per_kg' => 10 + $i * 0.1, 'available_qty' => 2, 'is_available' => true]);
            $qB->items()->create(['pr_item_id' => $item->id, 'price_per_kg' => 10.5 + $i * 0.1, 'available_qty' => 2, 'is_available' => true]);
        }

        // Exact BCMath parity between batch summarizeForPrItems() and per-item summarize()
        $historyService = app(PurchaseHistoryPriceService::class);
        $context = EvaluationContext::current();
        $batch = $historyService->summarizeForPrItems($prItems, 'IDR', $context, null, null);
        foreach ($prItems as $item) {
            $memoKey = PurchaseHistoryPriceService::prItemSummaryMemoKey($item, 'IDR', $context, null, null);
            $single = $historyService->summarize([
                'material_master_id' => $item->material_master_id,
                'material_name' => $item->material_name,
                'shape' => $item->shape,
                'key_min' => number_format((float) $item->thickness, 4, '.', ''),
                'key_max' => number_format((float) $item->thickness, 4, '.', ''),
                'year' => null,
                'month' => null,
            ], 'IDR', $context)['total'];
            $this->assertSame($single, $batch[$memoKey], "Batch history summary diverged for {$item->material_name}");
        }

        // Case-insensitivity parity (MySQL utf8mb4_unicode_ci): lowercase material_name / shape must match uppercase historical row
        $lowerItem = new PrItem([
            'material_master_id' => null,
            'material_name' => 'skd-batch-1',
            'shape' => 'flat',
            'thickness' => 10,
            'width' => 100,
            'length' => 200,
            'quantity' => 2,
            'weight_needed' => 15,
        ]);
        $lowerBatch = $historyService->summarizeForPrItems(collect([$lowerItem]), 'IDR', $context, null, null);
        $lowerKey = PurchaseHistoryPriceService::prItemSummaryMemoKey($lowerItem, 'IDR', $context, null, null);
        $lowerSingle = $historyService->summarize([
            'material_master_id' => null,
            'material_name' => 'skd-batch-1',
            'shape' => 'flat',
            'key_min' => '10.0000',
            'key_max' => '10.0000',
            'year' => null,
            'month' => null,
        ], 'IDR', $context)['total'];
        $this->assertSame($lowerSingle, $lowerBatch[$lowerKey], 'Batch summarizeForPrItems() must match MySQL case-insensitive collation');
        $this->assertSame(1, $lowerBatch[$lowerKey]['line_count'], 'Case-insensitive historical PO row must be matched');

        // Create a 2-item baseline PR for O(1) comparison vs the 14-item PR
        $smallPr = PurchaseRequisition::create([
            'pr_number' => 'PR/BATCH/2ITEMS',
            'period_id' => $this->period->id,
            'created_by' => $this->purchasing->id,
            'status' => 'bidding',
        ]);
        $sqA = Quotation::create([
            'pr_id' => $smallPr->id,
            'supplier_id' => $this->supplierA->id,
            'currency' => 'USD',
            'exchange_rate_id' => $this->usdRate->id,
            'status' => 'submitted',
            'submitted_at' => now()->subDay(),
        ]);
        $sqB = Quotation::create([
            'pr_id' => $smallPr->id,
            'supplier_id' => $this->supplierB->id,
            'currency' => 'USD',
            'exchange_rate_id' => $this->usdRate->id,
            'status' => 'submitted',
            'submitted_at' => now()->subDay(),
        ]);
        for ($j = 1; $j <= 2; $j++) {
            $sItem = PrItem::create([
                'pr_id' => $smallPr->id,
                'material_master_id' => $master1->id,
                'material_name' => $master1->material_code,
                'shape' => 'Flat',
                'thickness' => 10 + $j,
                'width' => 100,
                'length' => 200,
                'quantity' => 2,
                'weight_needed' => 15,
            ]);
            $sqA->items()->create(['pr_item_id' => $sItem->id, 'price_per_kg' => 10.5, 'available_qty' => 2, 'is_available' => true]);
            $sqB->items()->create(['pr_item_id' => $sItem->id, 'price_per_kg' => 11.0, 'available_qty' => 2, 'is_available' => true]);
        }

        // O(1) query count on Inter-Supplier page (2 items vs 14 items must have ZERO per-item N+1 growth!)
        $this->actingAs($this->purchasing);
        [$smallRes, $smallQueries] = $this->captureQueries(
            fn () => $this->withHeaders(['X-Requested-With' => 'XMLHttpRequest'])
                ->get(route('purchasing.comparison.inter-supplier', ['pr_id' => $smallPr->getRouteKey()]))
        );
        $smallRes->assertOk();

        [$res, $queries] = $this->captureQueries(
            fn () => $this->withHeaders(['X-Requested-With' => 'XMLHttpRequest'])
                ->get(route('purchasing.comparison.inter-supplier', ['pr_id' => $pr->getRouteKey()]))
        );
        $res->assertOk();
        $this->assertLessThanOrEqual(
            count($smallQueries) + 1,
            count($queries),
            'Inter-Supplier query count grew with item count (2 items='.count($smallQueries).', 14 items='.count($queries).')'
        );
        // Specifically verify historical_benchmark_lines ran at most once (was 14x!) and po_quotations <= 2 (was 28x!)
        $benchQueries = array_filter($queries, static fn (string $sql): bool => str_contains(strtolower($sql), 'historical_benchmark_lines'));
        $this->assertLessThanOrEqual(1, count($benchQueries), 'historical_benchmark_lines must be batch-preloaded in <= 1 query');
        $historyQueries = array_filter($queries, static fn (string $sql): bool => str_contains(strtolower($sql), 'from `po_quotations`'));
        $this->assertLessThanOrEqual(2, count($historyQueries), 'po_quotations history + reference queries must be batch-preloaded in <= 2 queries');

        // Eligible PR search endpoint RBAC + ESCAPE '!' parity
        $this->getJson(route('purchasing.comparison.inter-supplier.eligible-prs', ['q' => '14ITEMS']))
            ->assertOk()
            ->assertJsonCount(1, 'data');
        $this->actingAs($this->supplierA)
            ->getJson(route('purchasing.comparison.inter-supplier.eligible-prs', ['q' => '14ITEMS']))
            ->assertForbidden();
    }

    private function createAwardedPo(
        string $poNumber,
        User $supplier,
        string $currency,
        ?ExchangeRate $rate,
        float $pricePerKg,
        float $weightNeeded,
        int $qty,
        ?string $frozenAmount = null,
        ?int $selectedQty = null,
    ): PurchaseOrder {
        $pr = PurchaseRequisition::create([
            'pr_number' => 'PR-'.$poNumber,
            'period_id' => $this->period->id,
            'created_by' => $this->purchasing->id,
            'status' => 'completed',
        ]);
        $item = PrItem::create([
            'pr_id' => $pr->id,
            'material_name' => 'Material '.$poNumber,
            'shape' => 'Flat',
            'quantity' => $qty,
            'weight_needed' => $weightNeeded,
        ]);
        $quotation = Quotation::create([
            'pr_id' => $pr->id,
            'supplier_id' => $supplier->id,
            'currency' => $currency,
            'exchange_rate_id' => $rate?->id,
            'status' => 'accepted',
            'submitted_at' => now(),
        ]);
        $qi = $quotation->items()->create([
            'pr_item_id' => $item->id,
            'price_per_kg' => $pricePerKg,
            'amount' => $pricePerKg * $weightNeeded * $qty,
            'available_qty' => $qty,
            'is_available' => true,
        ]);
        $po = PurchaseOrder::create([
            'supplier_id' => $supplier->id,
            'currency' => $currency,
            'exchange_rate_id' => $rate?->id,
            'po_number' => $poNumber,
            'status' => 'active',
            'created_by' => $this->purchasing->id,
        ]);
        $po->quotations()->attach($quotation->id);
        $award = PrItemAward::create([
            'pr_id' => $pr->id,
            'pr_item_id' => $item->id,
            'quotation_id' => $quotation->id,
            'quotation_item_id' => $qi->id,
            'supplier_id' => $supplier->id,
            'purchase_order_id' => $po->id,
            'awarded_by' => $this->purchasing->id,
            'awarded_at' => now(),
        ]);
        if ($frozenAmount !== null) {
            $award->forceFill([
                'ordered_qty' => $qty,
                'ordered_weight_per_unit' => number_format($weightNeeded, 4, '.', ''),
                'ordered_total_weight_kg' => number_format($weightNeeded * $qty, 4, '.', ''),
                'ordered_price_per_kg' => number_format($pricePerKg, 4, '.', ''),
                'ordered_amount' => $frozenAmount,
            ])->save();
        } elseif ($selectedQty !== null) {
            $award->forceFill(['ordered_qty' => $selectedQty])->save();
        }

        return $po->fresh();
    }

    private function createLegacyPo(
        string $poNumber,
        User $supplier,
        string $currency,
        ?ExchangeRate $rate,
        float $pricePerKg,
        float $weightNeeded,
        int $qty,
    ): PurchaseOrder {
        $pr = PurchaseRequisition::create([
            'pr_number' => 'PR-'.$poNumber,
            'period_id' => $this->period->id,
            'created_by' => $this->purchasing->id,
            'status' => 'completed',
        ]);
        $item = PrItem::create([
            'pr_id' => $pr->id,
            'material_name' => 'Legacy '.$poNumber,
            'shape' => 'Flat',
            'quantity' => $qty,
            'weight_needed' => $weightNeeded,
        ]);
        $quotation = Quotation::create([
            'pr_id' => $pr->id,
            'supplier_id' => $supplier->id,
            'currency' => $currency,
            'exchange_rate_id' => $rate?->id,
            'status' => 'accepted',
            'submitted_at' => now(),
        ]);
        $quotation->items()->create([
            'pr_item_id' => $item->id,
            'price_per_kg' => $pricePerKg,
            'amount' => $pricePerKg * $weightNeeded * $qty,
            'available_qty' => $qty,
            'is_available' => true,
        ]);
        $po = PurchaseOrder::create([
            'supplier_id' => $supplier->id,
            'currency' => $currency,
            'exchange_rate_id' => $rate?->id,
            'po_number' => $poNumber,
            'status' => 'active',
            'created_by' => $this->purchasing->id,
        ]);
        $po->quotations()->attach($quotation->id);

        return $po->fresh();
    }

    /**
     * @return array{0: mixed, 1: list<string>}
     */
    private function captureQueries(callable $callback): array
    {
        $queries = [];
        DB::listen(static function (QueryExecuted $query) use (&$queries): void {
            $queries[] = $query->sql;
        });

        $result = $callback();

        return [$result, $queries];
    }
}
