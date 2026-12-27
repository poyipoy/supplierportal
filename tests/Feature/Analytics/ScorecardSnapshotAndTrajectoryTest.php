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
use App\Models\SupplierScorecardSnapshot;
use App\Models\User;
use App\Support\BusinessTime;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class ScorecardSnapshotAndTrajectoryTest extends TestCase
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

    private function seedEvaluatedPo(User $supplier, MaterialMaster $material, string $poNumber, int $daysAgo, int $leadDays, float $price, int $ngQty = 0): void
    {
        $qcAt = BusinessTime::today()->subDays($daysAgo)->setTime(10, 0);
        $submittedAt = $qcAt->subDays($leadDays);
        $poCreatedAt = $submittedAt->subDays(4);

        $pr = PurchaseRequisition::create([
            'pr_number' => 'PR-'.$poNumber,
            'period_id' => $this->period->id,
            'created_by' => $this->purchasing->id,
            'status' => 'open',
            'submitted_at' => BusinessTime::toStorage($poCreatedAt),
            'scope' => 'specific',
        ]);
        $prItem = PrItem::create([
            'pr_id' => $pr->id,
            'material_master_id' => $material->id,
            'material_name' => $material->material_code,
            'shape' => PrItem::SHAPE_ROUND,
            'quantity' => 10,
            'weight_needed' => 10.0,
        ]);
        $q = Quotation::create([
            'pr_id' => $pr->id,
            'supplier_id' => $supplier->id,
            'currency' => 'IDR',
            'status' => 'accepted',
            'submitted_at' => BusinessTime::toStorage($poCreatedAt->addDay()),
            'first_submitted_at' => BusinessTime::toStorage($poCreatedAt->addDay()),
        ]);
        $qi = QuotationItem::create([
            'quotation_id' => $q->id,
            'pr_item_id' => $prItem->id,
            'is_available' => true,
            'available_qty' => 10,
            'offered_weight_per_unit' => 10.0,
            'price_per_kg' => $price,
            'amount' => 100 * $price,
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
        $po->quotations()->attach($q->id);
        $award = PrItemAward::create([
            'pr_id' => $pr->id,
            'pr_item_id' => $prItem->id,
            'quotation_id' => $q->id,
            'quotation_item_id' => $qi->id,
            'supplier_id' => $supplier->id,
            'purchase_order_id' => $po->id,
            'awarded_by' => $this->purchasing->id,
            'awarded_at' => BusinessTime::toStorage($poCreatedAt),
        ]);
        $award->forceFill([
            'ordered_qty' => 10,
            'ordered_weight_per_unit' => 10.0,
            'ordered_total_weight_kg' => 100.0,
            'ordered_price_per_kg' => $price,
            'ordered_amount' => 100 * $price,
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
            'quotation_item_id' => $qi->id,
            'shipped_qty' => 10,
            'actual_weight_kg' => 100.0,
        ]);
        $insp = QcInspection::create([
            'po_id' => $po->id,
            'shipment_id' => $shipment->id,
            'inspected_by' => $this->qc->id,
            'status' => $ngQty > 0 ? 'ng' : 'ok',
            'inspected_at' => BusinessTime::toStorage($qcAt),
        ]);
        QcItem::create([
            'inspection_id' => $insp->id,
            'pr_item_id' => $prItem->id,
            'material_name' => $material->material_code,
            'good_qty' => max(0, 10 - $ngQty),
            'ng_qty' => $ngQty,
        ]);
    }

    public function test_snapshot_command_is_idempotent_immutable_and_powers_trajectory_vectors(): void
    {
        $this->assertTrue(Schema::hasTable('supplier_scorecard_snapshots'));

        $mat = MaterialMaster::create([
            'material_code' => 'SKD61-SNAP',
            'normalized_code' => 'skd61snap',
            'hs_category' => MaterialMaster::HS_CATEGORY_ALLOY_ROUND_BAR_ROLLED,
            'density_profile' => MaterialMaster::DENSITY_STEEL,
            'is_active' => true,
        ]);
        $supA = $this->createImportSupplier('PT Snap Alpha');
        $this->seedEvaluatedPo($supA, $mat, 'PO-SNAP-1', 45, 30, 16000, 0);

        $pastDate = BusinessTime::today()->subDays(30)->toDateString();

        // First capture creates frozen snapshot.
        $this->assertSame(0, Artisan::call('scorecards:snapshot-monthly', [
            '--date' => $pastDate,
            '--months' => '12',
        ]));
        $snap = SupplierScorecardSnapshot::query()
            ->where('supplier_id', $supA->id)
            ->whereDate('period_end_date', $pastDate)
            ->where('window_months', 12)
            ->firstOrFail();
        $originalScore = $snap->total_score;
        $originalCapturedAt = $snap->captured_at->toIso8601String();

        // Add a new NG PO after the snapshot date and re-run command for the SAME past date:
        // snapshot row MUST remain immutable (idempotent, never overwritten!).
        $this->seedEvaluatedPo($supA, $mat, 'PO-SNAP-2', 5, 85, 19000, 4);
        $this->assertSame(0, Artisan::call('scorecards:snapshot-monthly', [
            '--date' => $pastDate,
            '--months' => '12',
        ]));

        $this->assertSame(1, SupplierScorecardSnapshot::query()->where('supplier_id', $supA->id)->whereDate('period_end_date', $pastDate)->count());
        $snap->refresh();
        $this->assertSame($originalScore, $snap->total_score);
        $this->assertSame($originalCapturedAt, $snap->captured_at->toIso8601String());

        // Overview with include_trajectory=1 emits trajectory arrow from past snapshot to current score.
        $res = $this->actingAs($this->purchasing)
            ->getJson(route('purchasing.analytics.scorecards.overview', [
                'period' => 12,
                'include_trajectory' => 1,
                'x_metric' => 'delivery_median_days',
            ]))
            ->assertOk()
            ->assertJsonPath('meta.scope.previous_snapshot_date', $pastDate);

        $vectors = $res->json('data.scatter.trajectory');
        $this->assertNotEmpty($vectors);
        $this->assertSame($supA->hash, $vectors[0]['supplier_hashid']);
        $this->assertEquals(30.0, (float) $vectors[0]['from_x']);
    }

    public function test_head_to_head_enforces_vendor_bounds_deltas_and_role_isolation(): void
    {
        $mat = MaterialMaster::create([
            'material_code' => 'SCM440-H2H',
            'normalized_code' => 'scm440h2h',
            'hs_category' => MaterialMaster::HS_CATEGORY_ALLOY_ROUND_BAR_ROLLED,
            'density_profile' => MaterialMaster::DENSITY_STEEL,
            'is_active' => true,
        ]);
        $supA = $this->createImportSupplier('PT H2H Strong');
        $supB = $this->createImportSupplier('PT H2H Weak');
        $supC = $this->createImportSupplier('PT H2H Third');
        $supD = $this->createImportSupplier('PT H2H Fourth');

        $this->seedEvaluatedPo($supA, $mat, 'PO-H2H-A1', 15, 20, 15000, 0);
        $this->seedEvaluatedPo($supB, $mat, 'PO-H2H-B1', 15, 130, 20000, 3);
        $this->seedEvaluatedPo($supC, $mat, 'PO-H2H-C1', 15, 45, 17000, 1);

        // 1 supplier -> 422; 4 suppliers -> 422; raw int -> 404; external supplier -> 403.
        $this->actingAs($this->purchasing)
            ->getJson(route('purchasing.analytics.scorecards.head-to-head', ['vendors' => [$supA->hash]]))
            ->assertStatus(422);

        $this->actingAs($this->purchasing)
            ->getJson(route('purchasing.analytics.scorecards.head-to-head', ['vendors' => [$supA->hash, $supB->hash, $supC->hash, $supD->hash]]))
            ->assertStatus(422);

        $this->actingAs($this->purchasing)
            ->getJson(route('purchasing.analytics.scorecards.head-to-head', ['vendors' => [(string) $supA->id, $supB->hash]]))
            ->assertNotFound();

        $this->actingAs($supA)
            ->getJson(route('purchasing.analytics.scorecards.head-to-head', ['vendors' => [$supA->hash, $supB->hash]]))
            ->assertForbidden();

        // Valid 2-supplier comparison returns diverging deltas (A > B on Quality & Delivery -> positive delta).
        $res = $this->actingAs($this->purchasing)
            ->getJson(route('purchasing.analytics.scorecards.head-to-head', ['vendors' => [$supA->hash, $supB->hash], 'period' => 12]))
            ->assertOk()
            ->assertJsonPath('meta.scope.radar_allowed', true)
            ->assertJsonCount(2, 'data.suppliers')
            ->assertJsonCount(6, 'data.diverging_deltas');

        $deltas = collect($res->json('data.diverging_deltas'))->keyBy('key');
        $this->assertGreaterThan(0, $deltas['quality']['delta']);
        $this->assertGreaterThan(0, $deltas['delivery']['delta']);
    }
}
