<?php

namespace Tests\Feature\Analytics;

use App\Enums\PoSalesContractStatus;
use App\Models\Period;
use App\Models\PrItem;
use App\Models\PrItemAward;
use App\Models\PurchaseOrder;
use App\Models\PurchaseRequisition;
use App\Models\Quotation;
use App\Models\QuotationItem;
use App\Models\Supplier;
use App\Models\User;
use App\Support\BusinessTime;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

class PriceComparisonAnalyticsTest extends TestCase
{
    use RefreshDatabase;

    private User $purchasing;

    private Period $period;

    protected function setUp(): void
    {
        parent::setUp();
        $this->purchasing = User::factory()->create(['role' => 'purchasing']);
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

    public function test_removed_scatter_and_supplier_frontier_routes_and_views_are_retired(): void
    {
        $this->assertFalse(Route::has('purchasing.analytics.comparison.inter-supplier-scatter'));
        $this->assertFalse(Route::has('supplier.analytics.price-history.frontier'));

        $supA = $this->createImportSupplier('PT Steel Supplier');
        $pr = PurchaseRequisition::create([
            'pr_number' => 'PR-NO-SCATTER',
            'period_id' => $this->period->id,
            'created_by' => $this->purchasing->id,
            'status' => 'open',
            'is_sealed' => false,
            'scope' => 'specific',
        ]);
        $prItem = PrItem::create([
            'pr_id' => $pr->id,
            'material_name' => 'SKD11',
            'shape' => PrItem::SHAPE_ROUND,
            'quantity' => 10,
            'weight_needed' => 10.0,
        ]);
        $q = Quotation::create([
            'pr_id' => $pr->id,
            'supplier_id' => $supA->id,
            'currency' => 'IDR',
            'status' => 'submitted',
            'submitted_at' => now(),
        ]);
        QuotationItem::create([
            'quotation_id' => $q->id,
            'pr_item_id' => $prItem->id,
            'is_available' => true,
            'available_qty' => 10,
            'price_per_kg' => 15000,
            'amount' => 1500000,
        ]);

        $this->actingAs($this->purchasing)
            ->get(route('purchasing.comparison.inter-supplier', ['pr_id' => $pr->getRouteKey()]))
            ->assertOk()
            ->assertDontSee('comparisonParetoScatterChart', false)
            ->assertDontSee('pricing-inter-scatter', false);

        $this->actingAs($supA)
            ->get(route('supplier.price-history.historical', ['material_name' => 'SKD11', 'currency' => 'IDR']))
            ->assertOk()
            ->assertDontSee('supplierBestFrontierChart', false)
            ->assertDontSee('pricing-frontier', false);
    }

    public function test_historical_frontier_serves_purchasing_enforces_hashids_and_blocks_suppliers(): void
    {
        $supA = $this->createImportSupplier('PT Own Supplier');
        $supRival = $this->createImportSupplier('PT Rival Secret');
        $localSup = $this->createLocalOnlySupplier('PT Local Only');

        $seedPo = function (User $sup, string $poNum, int $daysAgo, float $price): void {
            $at = BusinessTime::today()->subDays($daysAgo)->setTime(9, 0);
            $pr = PurchaseRequisition::create([
                'pr_number' => 'PR-'.$poNum,
                'period_id' => $this->period->id,
                'created_by' => $this->purchasing->id,
                'status' => 'open',
                'scope' => 'specific',
            ]);
            $prItem = PrItem::create([
                'pr_id' => $pr->id,
                'material_name' => 'S45C',
                'shape' => PrItem::SHAPE_ROUND,
                'quantity' => 5,
                'weight_needed' => 10.0,
            ]);
            $q = Quotation::create([
                'pr_id' => $pr->id,
                'supplier_id' => $sup->id,
                'currency' => 'IDR',
                'status' => 'accepted',
                'submitted_at' => BusinessTime::toStorage($at),
            ]);
            $qi = QuotationItem::create([
                'quotation_id' => $q->id,
                'pr_item_id' => $prItem->id,
                'is_available' => true,
                'available_qty' => 5,
                'price_per_kg' => $price,
                'amount' => 50 * $price,
            ]);
            $po = PurchaseOrder::create([
                'po_number' => $poNum,
                'supplier_id' => $sup->id,
                'currency' => 'IDR',
                'status' => 'completed',
                'sales_contract_status' => PoSalesContractStatus::PURCHASING_SIGNED->value,
                'created_by' => $this->purchasing->id,
            ]);
            DB::table('purchase_orders')->where('id', $po->id)->update([
                'created_at' => BusinessTime::toStorage($at),
                'updated_at' => BusinessTime::toStorage($at),
            ]);
            $award = PrItemAward::create([
                'pr_id' => $pr->id,
                'pr_item_id' => $prItem->id,
                'quotation_id' => $q->id,
                'quotation_item_id' => $qi->id,
                'supplier_id' => $sup->id,
                'purchase_order_id' => $po->id,
                'awarded_by' => $this->purchasing->id,
                'awarded_at' => BusinessTime::toStorage($at),
            ]);
            $award->forceFill([
                'ordered_qty' => 5,
                'ordered_weight_per_unit' => 10.0,
                'ordered_total_weight_kg' => 50.0,
                'ordered_price_per_kg' => $price,
                'ordered_amount' => 50 * $price,
            ])->save();
        };

        $seedPo($supA, 'PO-OWN-1', 60, 22000);
        $seedPo($supA, 'PO-OWN-2', 30, 19500);
        $seedPo($supA, 'PO-OWN-3', 10, 21000);
        $seedPo($supRival, 'PO-RIVAL-SECRET', 20, 14000);

        // Purchasing internal frontier includes all suppliers chronologically with monotonic step best.
        $internalRes = $this->actingAs($this->purchasing)
            ->getJson(route('purchasing.analytics.comparison.historical-frontier', [
                'material_name' => 'S45C',
                'currency' => 'IDR',
            ]))
            ->assertOk()
            ->assertJsonPath('meta.audience', 'internal')
            ->assertJsonCount(4, 'data.points');
        $this->assertEquals(14000.0, (float) $internalRes->json('meta.scope.best_price'));
        $this->assertEquals([22000.0, 19500.0, 14000.0, 14000.0], array_column($internalRes->json('data.points'), 'frontier_best_price'));

        // Filtering by a single supplier hash returns only that supplier's POs.
        $filteredRes = $this->actingAs($this->purchasing)
            ->getJson(route('purchasing.analytics.comparison.historical-frontier', [
                'material_name' => 'S45C',
                'currency' => 'IDR',
                'supplier_id' => $supA->hash,
            ]))
            ->assertOk()
            ->assertJsonCount(3, 'data.points');
        $this->assertEquals([22000.0, 19500.0, 19500.0], array_column($filteredRes->json('data.points'), 'frontier_best_price'));

        // Raw integer supplier_id must 404; external-only benchmark token returns empty points (never widens to all suppliers).
        $this->actingAs($this->purchasing)
            ->getJson(route('purchasing.analytics.comparison.historical-frontier', [
                'material_name' => 'S45C',
                'supplier_id' => (string) $supA->id,
            ]))
            ->assertNotFound();

        $this->actingAs($this->purchasing)
            ->getJson(route('purchasing.analytics.comparison.historical-frontier', [
                'material_name' => 'S45C',
                'supplier_id' => 'ext_0123456789abcdef0123',
            ]))
            ->assertOk()
            ->assertJsonCount(0, 'data.points');

        // Access boundaries: suppliers remain blocked from internal purchasing analytics.
        $this->actingAs($supA)->getJson(route('purchasing.analytics.comparison.historical-frontier', ['material_name' => 'S45C']))->assertForbidden();
        $this->actingAs($localSup)->getJson(route('purchasing.analytics.comparison.historical-frontier', ['material_name' => 'S45C']))->assertForbidden();
    }
}
