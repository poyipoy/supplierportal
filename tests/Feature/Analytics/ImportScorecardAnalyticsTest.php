<?php

namespace Tests\Feature\Analytics;

use App\Enums\PoSalesContractStatus;
use App\Models\MaterialMaster;
use App\Models\Period;
use App\Models\PrItem;
use App\Models\PrItemAward;
use App\Models\PurchaseOrder;
use App\Models\PurchaseRequisition;
use App\Models\QcInspection;
use App\Models\QcItem;
use App\Models\Quotation;
use App\Models\QuotationItem;
use App\Models\Shipment;
use App\Models\ShipmentItem;
use App\Models\Supplier;
use App\Models\User;
use App\Support\BusinessTime;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class ImportScorecardAnalyticsTest extends TestCase
{
    use RefreshDatabase;

    private User $purchasing;

    private User $qc;

    private Period $period;

    protected function setUp(): void
    {
        parent::setUp();
        $this->purchasing = User::factory()->create(['role' => 'purchasing']);
        $this->qc = User::factory()->create(['role' => 'qc']);
        $today = BusinessTime::today();
        $this->period = Period::create([
            'name' => (string) $today->year,
            'month' => $today->month,
            'year' => $today->year,
            'created_by' => $this->purchasing->id,
        ]);
    }

    private function createImportSupplier(string $name): User
    {
        $user = User::factory()->create(['role' => 'supplier', 'name' => $name]);
        $user->supplierScopes()->firstOrCreate(['scope' => 'import']);
        Supplier::create(['user_id' => $user->id, 'company_name' => $name, 'category' => 'Steel']);

        return $user->fresh('supplier');
    }

    private function createLocalOnlySupplier(string $name): User
    {
        $user = User::factory()->create(['role' => 'supplier', 'name' => $name]);
        $user->supplierScopes()->where('scope', 'import')->delete();
        $user->supplierScopes()->firstOrCreate(['scope' => 'local']);
        Supplier::create(['user_id' => $user->id, 'company_name' => $name, 'category' => 'Parts']);

        return $user->fresh('supplier');
    }

    private function seedEvaluatedPo(
        User $supplier,
        MaterialMaster $material,
        string $poNumber,
        int $daysAgo,
        int $leadDays,
        float $pricePerKg,
        int $ngQty = 0,
    ): PurchaseOrder {
        $qcAt = BusinessTime::today()->subDays($daysAgo)->setTime(10, 0);
        $submittedAt = $qcAt->subDays($leadDays);
        $poCreatedAt = $submittedAt->subDays(5);

        $pr = PurchaseRequisition::create([
            'pr_number' => 'PR-'.$poNumber,
            'period_id' => $this->period->id,
            'created_by' => $this->purchasing->id,
            'status' => 'open',
            'submitted_at' => BusinessTime::toStorage($poCreatedAt),
            'scope' => 'specific',
        ]);
        DB::table('purchase_requisition_suppliers')->insert([
            'pr_id' => $pr->id,
            'supplier_id' => $supplier->id,
            'invited_at' => BusinessTime::toStorage($poCreatedAt),
            'created_at' => BusinessTime::toStorage($poCreatedAt),
            'updated_at' => BusinessTime::toStorage($poCreatedAt),
        ]);

        $quotation = Quotation::create([
            'pr_id' => $pr->id,
            'supplier_id' => $supplier->id,
            'currency' => 'IDR',
            'status' => 'accepted',
            'submitted_at' => BusinessTime::toStorage($poCreatedAt->addDays(1)),
            'first_submitted_at' => BusinessTime::toStorage($poCreatedAt->addDays(1)),
        ]);

        $po = PurchaseOrder::create([
            'po_number' => $poNumber,
            'supplier_id' => $supplier->id,
            'currency' => 'IDR',
            'status' => 'completed',
            'sales_contract_status' => PoSalesContractStatus::PURCHASING_SIGNED->value,
            'created_by' => $this->purchasing->id,
        ]);
        DB::table('purchase_orders')->where('id', $po->id)->update([
            'created_at' => BusinessTime::toStorage($poCreatedAt),
            'updated_at' => BusinessTime::toStorage($poCreatedAt),
        ]);
        $po->quotations()->attach($quotation->id);

        $prItem = PrItem::create([
            'pr_id' => $pr->id,
            'material_master_id' => $material->id,
            'material_name' => $material->material_code,
            'shape' => PrItem::SHAPE_ROUND,
            'quantity' => 10,
            'weight_needed' => 10.0,
        ]);

        $qItem = QuotationItem::create([
            'quotation_id' => $quotation->id,
            'pr_item_id' => $prItem->id,
            'is_available' => true,
            'available_qty' => 10,
            'offered_weight_per_unit' => 10.0,
            'price_per_kg' => $pricePerKg,
            'amount' => 100.0 * $pricePerKg,
        ]);

        $award = PrItemAward::create([
            'pr_id' => $pr->id,
            'pr_item_id' => $prItem->id,
            'quotation_id' => $quotation->id,
            'quotation_item_id' => $qItem->id,
            'supplier_id' => $supplier->id,
            'purchase_order_id' => $po->id,
            'awarded_by' => $this->purchasing->id,
            'awarded_at' => BusinessTime::toStorage($poCreatedAt),
        ]);
        $award->forceFill([
            'ordered_qty' => 10,
            'ordered_weight_per_unit' => 10.0,
            'ordered_total_weight_kg' => 100.0,
            'ordered_price_per_kg' => $pricePerKg,
            'ordered_amount' => 100.0 * $pricePerKg,
        ])->save();

        $shipment = Shipment::create([
            'shipment_number' => 'SHP-'.$poNumber,
            'supplier_id' => $supplier->id,
            'status' => Shipment::STATUS_ARRIVED,
            'is_replacement' => false,
            'shipment_date' => $submittedAt->toDateString(),
            'estimated_arrival_date' => $qcAt->toDateString(),
            'submitted_at' => BusinessTime::toStorage($submittedAt),
            'created_by' => $supplier->id,
        ]);

        ShipmentItem::create([
            'shipment_id' => $shipment->id,
            'purchase_order_id' => $po->id,
            'quotation_item_id' => $qItem->id,
            'shipped_qty' => 10,
            'actual_weight_kg' => 100.0,
        ]);

        $inspection = QcInspection::create([
            'po_id' => $po->id,
            'shipment_id' => $shipment->id,
            'inspected_by' => $this->qc->id,
            'status' => $ngQty > 0 ? 'ng' : 'ok',
            'inspected_at' => BusinessTime::toStorage($qcAt),
        ]);

        QcItem::create([
            'inspection_id' => $inspection->id,
            'pr_item_id' => $prItem->id,
            'material_name' => $material->material_code,
            'good_qty' => max(0, 10 - $ngQty),
            'ng_qty' => $ngQty,
        ]);

        return $po;
    }

    public function test_role_and_scope_authorization_matrix_enforces_strict_isolation(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $importSupplier = $this->createImportSupplier('PT Import Alpha');
        $otherImport = $this->createImportSupplier('PT Import Rival Secret');
        $localSupplier = $this->createLocalOnlySupplier('PT Local Only');
        $finance = User::factory()->create(['role' => 'finance']);

        // Purchasing & Admin access internal overview + single supplier detail.
        $this->actingAs($this->purchasing)
            ->getJson(route('purchasing.analytics.scorecards.overview', ['period' => 12]))
            ->assertOk()
            ->assertJsonPath('schema_version', '1.0')
            ->assertJsonPath('chart_id', 'import-scorecard-overview');

        $this->actingAs($admin)
            ->getJson(route('admin.analytics.scorecards.supplier', ['vendor' => $importSupplier, 'period' => 12]))
            ->assertOk()
            ->assertJsonPath('meta.audience', 'internal');

        // Raw numeric vendor ID must 404 (Hashids enforced).
        $this->actingAs($this->purchasing)
            ->getJson('/purchasing/analytics/scorecards/'.$importSupplier->id)
            ->assertNotFound();

        // External import supplier accesses ONLY own endpoint, never competitor data or internal endpoints.
        $ownResponse = $this->actingAs($importSupplier)
            ->getJson(route('supplier.analytics.scorecard.own', ['period' => 12, 'vendor' => $otherImport->hash]))
            ->assertOk()
            ->assertJsonPath('chart_id', 'supplier-own-scorecard-detail')
            ->assertJsonPath('meta.audience', 'supplier_own')
            ->assertJsonPath('data.peer_band', null);

        $this->assertStringNotContainsString('PT Import Rival Secret', $ownResponse->getContent());
        $this->assertStringNotContainsString($otherImport->hash, $ownResponse->getContent());

        // Import supplier blocked from internal endpoints.
        $this->actingAs($importSupplier)->getJson(route('purchasing.analytics.scorecards.overview'))->assertForbidden();
        $this->actingAs($importSupplier)->getJson(route('purchasing.analytics.scorecards.supplier', $otherImport))->assertForbidden();
        $this->actingAs($importSupplier)->getJson(route('admin.analytics.scorecards.overview'))->assertForbidden();

        // Local-only supplier, Finance, and QC blocked from all import scorecard analytics.
        foreach ([$localSupplier, $finance, $this->qc] as $blocked) {
            $this->actingAs($blocked)->getJson(route('purchasing.analytics.scorecards.overview'))->assertForbidden();
            $this->actingAs($blocked)->getJson(route('supplier.analytics.scorecard.own'))->assertForbidden();
        }

        // Dual-scope (import + local) supplier accesses own import scorecard but stays blocked from internal analytics.
        $dualScope = $this->createImportSupplier('PT Dual Scope Vendor');
        $dualScope->supplierScopes()->firstOrCreate(['scope' => 'local']);
        $this->actingAs($dualScope)
            ->getJson(route('supplier.analytics.scorecard.own', ['period' => 12]))
            ->assertOk()
            ->assertJsonPath('meta.audience', 'supplier_own');
        $this->actingAs($dualScope)->getJson(route('purchasing.analytics.scorecards.overview'))->assertForbidden();
        $this->actingAs($dualScope)->getJson(route('finance.analytics.dashboard-ops'))->assertForbidden();
    }

    public function test_overview_computes_ranked_bars_delivery_averages_heatmap_and_query_budget(): void
    {
        $alloyMaterial = MaterialMaster::create([
            'material_code' => 'SKD11-TEST',
            'normalized_code' => 'skd11test',
            'hs_category' => MaterialMaster::HS_CATEGORY_ALLOY_ROUND_BAR_ROLLED,
            'density_profile' => MaterialMaster::DENSITY_STEEL,
            'is_active' => true,
        ]);

        $alpha = $this->createImportSupplier('PT Alloy Leader');
        $beta = $this->createImportSupplier('PT Alloy Fast');
        $smallN = $this->createImportSupplier('PT Alloy SmallN');

        // Alpha: 3 evaluated POs (35d each -> avg 35.0)
        for ($i = 1; $i <= 3; $i++) {
            $this->seedEvaluatedPo($alpha, $alloyMaterial, "PO-A-{$i}", 10 * $i, 35, 16000, 0);
        }
        // Beta: 3 evaluated POs (20d, 25d, 30d -> avg 25.0, min 20.0, max 30.0)
        foreach ([1 => 20, 2 => 25, 3 => 30] as $i => $leadDays) {
            $this->seedEvaluatedPo($beta, $alloyMaterial, "PO-B-{$i}", 12 * $i, $leadDays, 17500, 1);
        }
        // SmallN: only 1 evaluated PO (10d -> avg 10.0) -> marked low_sample
        $this->seedEvaluatedPo($smallN, $alloyMaterial, 'PO-S-1', 15, 10, 12000, 0);

        // Warm one-time middleware queries (menu schema & permissions) on a separate cache key
        // so the query budget measures the uncached overview analytics evaluation itself.
        $this->actingAs($this->purchasing)
            ->getJson(route('purchasing.analytics.scorecards.overview', ['period' => 6]))
            ->assertOk();

        DB::flushQueryLog();
        DB::enableQueryLog();
        $res = $this->actingAs($this->purchasing)
            ->getJson(route('purchasing.analytics.scorecards.overview', ['period' => 12]))
            ->assertOk()
            ->assertJsonMissingPath('data.scatter')
            ->assertJsonMissingPath('data.delivery_whiskers');
        $queries = DB::getQueryLog();
        DB::disableQueryLog();

        $this->assertLessThanOrEqual(25, count($queries), 'Overview analytics should stay within bounded query count.');

        $warningCodes = array_column($res->json('warnings'), 'code');
        $this->assertContains('low_sample_hatched', $warningCodes);
        $this->assertNotContains('select_single_category', $warningCodes);

        $ranked = collect($res->json('data.ranked_bars'))->keyBy('supplier_hashid');
        $this->assertTrue((bool) $ranked[$smallN->hash]['is_low_sample']);
        $this->assertFalse((bool) $ranked[$alpha->hash]['is_low_sample']);
        $this->assertNotEmpty($ranked[$alpha->hash]['heat_buckets']);

        // delivery_averages sorted fastest average first with avg/min/max and detail_url.
        $delivery = $res->json('data.delivery_averages');
        $this->assertCount(3, $delivery);
        $this->assertSame([$smallN->hash, $beta->hash, $alpha->hash], array_column($delivery, 'supplier_hashid'));
        $this->assertEquals(25.0, (float) $delivery[1]['avg_days']);
        $this->assertEquals(20.0, (float) $delivery[1]['min_days']);
        $this->assertEquals(30.0, (float) $delivery[1]['max_days']);
        $this->assertSame(3, $delivery[1]['sample_n']);
        $this->assertNotEmpty($delivery[1]['detail_url']);

        // Supplier detail emits avg_delivery_days and omits lead_time_spread.
        $detailRes = $this->actingAs($this->purchasing)
            ->getJson(route('purchasing.analytics.scorecards.supplier', ['vendor' => $beta, 'period' => 12]))
            ->assertOk()
            ->assertJsonMissingPath('data.lead_time_spread');

        $nonNullMonths = array_values(array_filter(
            $detailRes->json('data.monthly_trend'),
            static fn (array $m): bool => $m['avg_delivery_days'] !== null,
        ));
        $this->assertNotEmpty($nonNullMonths);
        $this->assertArrayNotHasKey('median_delivery_days', $nonNullMonths[0]);
    }

    public function test_scorecard_views_mount_analytical_charts_with_correct_endpoints(): void
    {
        $importSupplier = $this->createImportSupplier('PT Import View');

        $this->actingAs($this->purchasing)
            ->get(route('purchasing.supplier-scorecards.index', ['period' => 12]))
            ->assertOk()
            ->assertSee('id="scorecardAnalyticsHeading"', false)
            ->assertSee('id="scorecardHeatmapMatrix" data-adasi-chart-custom', false)
            ->assertSee('popovertargetaction="toggle"', false)
            ->assertSee('data-analytics-kind="scorecard-ranked"', false)
            ->assertSee('data-analytics-kind="scorecard-delivery"', false)
            ->assertSee('data-analytics-kind="scorecard-heatmap"', false)
            ->assertSee('data-analytics-kind="scorecard-h2h"', false)
            ->assertDontSee('data-analytics-kind="scorecard-pareto"', false)
            ->assertDontSee('data-analytics-kind="scorecard-whisker"', false)
            ->assertSee(route('purchasing.analytics.scorecards.overview', ['period' => 12]), false);

        $this->actingAs($importSupplier)
            ->get(route('supplier.scorecard.show', ['period' => 12]))
            ->assertOk()
            ->assertSee('data-analytics-kind="scorecard-detail-kpi"', false)
            ->assertSee('data-analytics-kind="scorecard-detail-trend"', false)
            ->assertSee('data-detail-trend-metric="avg_delivery_days"', false)
            ->assertDontSee('data-analytics-kind="scorecard-detail-spread"', false)
            ->assertDontSee('median_delivery_days', false)
            ->assertSee(route('supplier.analytics.scorecard.own', ['period' => 12]), false)
            ->assertDontSee('purchasing/analytics/scorecards', false);
    }
}
