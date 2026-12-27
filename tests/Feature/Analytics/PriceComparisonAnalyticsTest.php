<?php

namespace Tests\Feature\Analytics;

use App\Enums\PoSalesContractStatus;
use App\Models\ExchangeRate;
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

    public function test_inter_supplier_scatter_enforces_sealed_offers_cross_pr_guard_and_pareto(): void
    {
        $supA = $this->createImportSupplier('PT Steel Cheap Full');
        $supB = $this->createImportSupplier('PT Steel Expensive Full');

        // Sealed PR must leak ZERO offers or prices.
        $sealedPr = PurchaseRequisition::create([
            'pr_number' => 'PR-SEALED-001',
            'period_id' => $this->period->id,
            'created_by' => $this->purchasing->id,
            'status' => 'open',
            'is_sealed' => true,
            'quotation_deadline_at' => now()->addDays(5),
            'offers_opened_at' => null,
            'scope' => 'specific',
        ]);
        $sealedItem = PrItem::create([
            'pr_id' => $sealedPr->id,
            'material_name' => 'SKD11',
            'shape' => PrItem::SHAPE_ROUND,
            'quantity' => 10,
            'weight_needed' => 10.0,
        ]);
        $sealedQ = Quotation::create([
            'pr_id' => $sealedPr->id,
            'supplier_id' => $supA->id,
            'currency' => 'IDR',
            'status' => 'submitted',
            'submitted_at' => now(),
        ]);
        QuotationItem::create([
            'quotation_id' => $sealedQ->id,
            'pr_item_id' => $sealedItem->id,
            'is_available' => true,
            'available_qty' => 10,
            'price_per_kg' => 15000,
            'amount' => 1500000,
        ]);

        $sealedRes = $this->actingAs($this->purchasing)
            ->getJson(route('purchasing.analytics.comparison.inter-supplier-scatter', ['pr_id' => $sealedPr->getRouteKey()]))
            ->assertOk()
            ->assertJsonPath('meta.sealed', true)
            ->assertJsonPath('data.points', []);
        $this->assertStringNotContainsString('PT Steel Cheap Full', $sealedRes->getContent());
        $this->assertStringNotContainsString('15000', $sealedRes->getContent());

        // Unsealed PR computes Pareto frontier and converts FX cleanly.
        $openPr = PurchaseRequisition::create([
            'pr_number' => 'PR-OPEN-002',
            'period_id' => $this->period->id,
            'created_by' => $this->purchasing->id,
            'status' => 'open',
            'is_sealed' => false,
            'scope' => 'specific',
        ]);
        $openItem = PrItem::create([
            'pr_id' => $openPr->id,
            'material_name' => 'SKD11',
            'shape' => PrItem::SHAPE_ROUND,
            'quantity' => 10,
            'weight_needed' => 10.0,
        ]);

        $usdRate = ExchangeRate::create([
            'currency' => 'USD',
            'rate_to_idr' => 16000,
            'valid_from' => BusinessTime::today()->subDays(10)->toDateString(),
            'created_by' => $this->purchasing->id,
        ]);

        $qA = Quotation::create([
            'pr_id' => $openPr->id,
            'supplier_id' => $supA->id,
            'currency' => 'USD',
            'exchange_rate_id' => $usdRate->id,
            'status' => 'submitted',
            'submitted_at' => now(),
        ]);
        QuotationItem::create([
            'quotation_id' => $qA->id,
            'pr_item_id' => $openItem->id,
            'is_available' => true,
            'available_qty' => 10,
            'offered_weight_per_unit' => 10.0,
            'price_per_kg' => 1.0, // 16,000 IDR/kg
            'amount' => 100.0,
        ]);

        $qB = Quotation::create([
            'pr_id' => $openPr->id,
            'supplier_id' => $supB->id,
            'currency' => 'IDR',
            'status' => 'submitted',
            'submitted_at' => now(),
        ]);
        QuotationItem::create([
            'quotation_id' => $qB->id,
            'pr_item_id' => $openItem->id,
            'is_available' => true,
            'available_qty' => 10,
            'offered_weight_per_unit' => 10.0,
            'price_per_kg' => 20000,
            'amount' => 2000000,
        ]);

        // Cross-PR pr_item_id (valid hashid from another PR) AND raw integer pr_item_id must both 404.
        $this->actingAs($this->purchasing)
            ->getJson(route('purchasing.analytics.comparison.inter-supplier-scatter', [
                'pr_id' => $openPr->getRouteKey(),
                'pr_item_id' => $sealedItem->getRouteKey(),
            ]))
            ->assertNotFound();

        $this->actingAs($this->purchasing)
            ->getJson(route('purchasing.analytics.comparison.inter-supplier-scatter', [
                'pr_id' => $openPr->getRouteKey(),
                'pr_item_id' => (string) $openItem->id,
            ]))
            ->assertNotFound();

        // Raw numeric pr_id must 404.
        $this->actingAs($this->purchasing)
            ->getJson(route('purchasing.analytics.comparison.inter-supplier-scatter', [
                'pr_id' => (string) $openPr->id,
            ]))
            ->assertNotFound();

        $openRes = $this->actingAs($this->purchasing)
            ->getJson(route('purchasing.analytics.comparison.inter-supplier-scatter', [
                'pr_id' => $openPr->getRouteKey(),
                'pr_item_id' => $openItem->getRouteKey(),
                'currency' => 'IDR',
            ]))
            ->assertOk()
            ->assertJsonPath('meta.sealed', false)
            ->assertJsonPath('meta.pr_item_id', $openItem->getRouteKey())
            ->assertJsonPath('data.items.0.id', $openItem->getRouteKey())
            ->assertJsonCount(2, 'data.points');

        $frontierNames = array_column($openRes->json('data.pareto_frontier'), 'supplier_name');
        $this->assertSame(['PT Steel Cheap Full'], $frontierNames);
    }

    public function test_historical_frontier_isolates_external_supplier_and_computes_step_best(): void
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

        // External import supplier sees strictly own POs, monotonic best step frontier, zero rival POs, null benchmark.
        $ownRes = $this->actingAs($supA)
            ->getJson(route('supplier.analytics.price-history.frontier', [
                'material_name' => 'S45C',
                'currency' => 'IDR',
                'supplier_id' => $supRival->hash,
            ]))
            ->assertOk()
            ->assertJsonPath('meta.audience', 'supplier_own')
            ->assertJsonPath('data.reference_price', null)
            ->assertJsonCount(3, 'data.points');

        $this->assertStringNotContainsString('PO-RIVAL-SECRET', $ownRes->getContent());
        $this->assertStringNotContainsString('PT Rival Secret', $ownRes->getContent());

        $frontiers = array_column($ownRes->json('data.points'), 'frontier_best_price');
        $this->assertEquals([22000.0, 19500.0, 19500.0], $frontiers);

        // Purchasing internal frontier includes all suppliers chronologically.
        $internalRes = $this->actingAs($this->purchasing)
            ->getJson(route('purchasing.analytics.comparison.historical-frontier', [
                'material_name' => 'S45C',
                'currency' => 'IDR',
            ]))
            ->assertOk()
            ->assertJsonPath('meta.audience', 'internal')
            ->assertJsonCount(4, 'data.points');
        $this->assertEquals(14000.0, (float) $internalRes->json('meta.scope.best_price'));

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

        // Access boundaries: external blocked from purchasing analytics; local supplier blocked from import frontier.
        $this->actingAs($supA)->getJson(route('purchasing.analytics.comparison.historical-frontier', ['material_name' => 'S45C']))->assertForbidden();
        $this->actingAs($localSup)->getJson(route('supplier.analytics.price-history.frontier', ['material_name' => 'S45C']))->assertForbidden();
    }
}
