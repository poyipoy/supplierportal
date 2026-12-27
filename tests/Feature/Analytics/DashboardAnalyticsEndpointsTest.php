<?php

namespace Tests\Feature\Analytics;

use App\Models\LocalInvoice;
use App\Models\Period;
use App\Models\PurchaseOrder;
use App\Models\PurchaseRequisition;
use App\Models\Quotation;
use App\Models\User;
use App\Services\UserPreferenceService;
use App\Support\Analytics\AnalyticsCacheVersion;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class DashboardAnalyticsEndpointsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-10-15 03:00:00');
        AnalyticsCacheVersion::bump('purchasing');
    }

    public function test_purchasing_dashboard_ops_enforces_role_and_returns_wib_inflow_and_ranked_po_workload(): void
    {
        $purchasing = User::factory()->create(['role' => 'purchasing', 'is_active' => true, 'account_status' => 'ACTIVE']);
        $finance = User::factory()->create(['role' => 'finance', 'is_active' => true, 'account_status' => 'ACTIVE']);
        $supplier = User::factory()->create(['role' => 'supplier', 'is_active' => true, 'account_status' => 'ACTIVE']);

        $this->actingAs($finance)->getJson(route('purchasing.analytics.dashboard-ops'))->assertForbidden();
        $this->actingAs($supplier)->getJson(route('purchasing.analytics.dashboard-ops'))->assertForbidden();

        $period = Period::create([
            'name' => 'Period 2026-10',
            'month' => 10,
            'year' => 2026,
            'status' => 'open',
            'created_by' => $purchasing->id,
        ]);

        // 2026-09-30 18:00 UTC = 2026-10-01 01:00 WIB -> October bucket.
        $prOctConverted = PurchaseRequisition::create([
            'period_id' => $period->id,
            'created_by' => $purchasing->id,
            'pr_number' => 'PR/10/2026/001',
            'status' => 'completed',
        ]);
        DB::table('purchase_requisitions')->where('id', $prOctConverted->id)->update(['created_at' => '2026-09-30 18:00:00']);

        $prOctUnconverted = PurchaseRequisition::create([
            'period_id' => $period->id,
            'created_by' => $purchasing->id,
            'pr_number' => 'PR/10/2026/002',
            'status' => 'submitted',
        ]);
        DB::table('purchase_requisitions')->where('id', $prOctUnconverted->id)->update(['created_at' => '2026-10-05 03:00:00']);

        // Cancelled PR must be excluded from PR inflow and conversion denominator.
        $prOctCancelled = PurchaseRequisition::create([
            'period_id' => $period->id,
            'created_by' => $purchasing->id,
            'pr_number' => 'PR/10/2026/003',
            'status' => PurchaseRequisition::STATUS_CANCELLED,
        ]);
        DB::table('purchase_requisitions')->where('id', $prOctCancelled->id)->update(['created_at' => '2026-10-06 03:00:00']);

        $quote = Quotation::create([
            'pr_id' => $prOctConverted->id,
            'supplier_id' => $supplier->id,
            'currency' => 'USD',
            'status' => 'accepted',
        ]);

        $po1 = PurchaseOrder::create(['supplier_id' => $supplier->id, 'created_by' => $purchasing->id, 'po_number' => 'PO/10/2026/001', 'currency' => 'USD', 'status' => 'claim_needed']);
        $po2 = PurchaseOrder::create(['supplier_id' => $supplier->id, 'created_by' => $purchasing->id, 'po_number' => 'PO/10/2026/002', 'currency' => 'USD', 'status' => 'claim_needed']);
        $po3 = PurchaseOrder::create(['supplier_id' => $supplier->id, 'created_by' => $purchasing->id, 'po_number' => 'PO/10/2026/003', 'currency' => 'USD', 'status' => 'active']);
        $poDeleted = PurchaseOrder::create(['supplier_id' => $supplier->id, 'created_by' => $purchasing->id, 'po_number' => 'PO/10/2026/004', 'currency' => 'USD', 'status' => 'overdue']);
        $poDeleted->delete();

        $po1->quotations()->attach($quote->id);

        $response = $this->actingAs($purchasing)
            ->getJson(route('purchasing.analytics.dashboard-ops'))
            ->assertOk();

        $response->assertJsonPath('meta.formula_version', 'purchasing-ops-v1.0');
        $response->assertJsonPath('meta.scope.pr_total', 2);
        $response->assertJsonPath('meta.scope.converted_pr_total', 1);
        $response->assertJsonPath('meta.scope.conversion_rate_pct', 50);
        $response->assertJsonPath('meta.scope.po_total', 3);

        $inflow = collect($response->json('data.pr_inflow'));
        $this->assertCount(6, $inflow);
        $oct = $inflow->firstWhere('month', '2026-10');
        $this->assertSame(2, $oct['pr_count']);
        $this->assertSame(1, $oct['converted_po_count']);

        $workload = $response->json('data.po_workload');
        $this->assertSame('claim_needed', $workload[0]['status']);
        $this->assertSame(2, $workload[0]['count']);
        $this->assertSame('alert', $workload[0]['severity']);
        $this->assertSame('active', $workload[1]['status']);
        $this->assertSame(1, $workload[1]['count']);
        $this->assertSame('normal', $workload[1]['severity']);

        // Locale cache isolation: switching user preference to 'id' must not serve cached English labels.
        app(UserPreferenceService::class)->saveLocale($purchasing, 'id');
        $idResponse = $this->actingAs($purchasing)
            ->getJson(route('purchasing.analytics.dashboard-ops'))
            ->assertOk();
        $this->assertSame(__('charts.operations.purchasing_pr_inflow_title', [], 'id'), $idResponse->json('title'));
        $this->assertNotSame($response->json('title'), $idResponse->json('title'));
    }

    public function test_local_supplier_own_billing_strictly_isolates_tenant_and_buckets_statuses(): void
    {
        $supplierA = User::factory()->create(['role' => 'supplier', 'is_active' => true, 'account_status' => 'ACTIVE']);
        $supplierB = User::factory()->create(['role' => 'supplier', 'is_active' => true, 'account_status' => 'ACTIVE']);
        $importSupplier = User::factory()->create(['role' => 'supplier', 'is_active' => true, 'account_status' => 'ACTIVE']);
        $finance = User::factory()->create(['role' => 'finance', 'is_active' => true, 'account_status' => 'ACTIVE']);

        foreach ([$supplierA, $supplierB] as $localUser) {
            $localUser->supplierScopes()->delete();
            DB::table('supplier_scopes')->insert([
                'supplier_id' => $localUser->id,
                'scope' => 'local',
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
        $importSupplier->supplierScopes()->delete();
        DB::table('supplier_scopes')->insert([
            'supplier_id' => $importSupplier->id,
            'scope' => 'import',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        // Cross-role and wrong-scope checks.
        $this->actingAs($finance)->getJson(route('local-supplier.analytics.own-invoices'))->assertForbidden();
        $this->actingAs($importSupplier)->getJson(route('local-supplier.analytics.own-invoices'))->assertForbidden();

        // Supplier A invoices in October 2026 WIB.
        $this->createLocalInvoice($supplierA->id, [
            'status' => LocalInvoice::STATUS_PAID,
            'invoice_amount' => '1000000.00',
            'tax_amount' => '110000.00',
            'submitted_at' => '2026-10-02 03:00:00',
        ]);
        $this->createLocalInvoice($supplierA->id, [
            'status' => LocalInvoice::STATUS_READY_TO_PAY,
            'invoice_amount' => '500000.00',
            'tax_amount' => '55000.00',
            'submitted_at' => '2026-10-03 03:00:00',
        ]);
        $this->createLocalInvoice($supplierA->id, [
            'status' => LocalInvoice::STATUS_UNDER_VERIFICATION,
            'invoice_amount' => '200000.00',
            'tax_amount' => '22000.00',
            'submitted_at' => '2026-10-04 03:00:00',
        ]);
        // Cancelled invoice must be excluded.
        $this->createLocalInvoice($supplierA->id, [
            'status' => LocalInvoice::STATUS_CANCELLED,
            'invoice_amount' => '9999999.00',
            'tax_amount' => '0.00',
            'submitted_at' => '2026-10-05 03:00:00',
        ]);
        // Supplier B invoice must NEVER appear in Supplier A's response.
        $this->createLocalInvoice($supplierB->id, [
            'status' => LocalInvoice::STATUS_PAID,
            'invoice_amount' => '7777777.00',
            'tax_amount' => '0.00',
            'submitted_at' => '2026-10-06 03:00:00',
        ]);

        AnalyticsCacheVersion::bump('local_supplier_'.$supplierA->id);

        $response = $this->actingAs($supplierA)
            ->getJson(route('local-supplier.analytics.own-invoices', ['supplier_id' => $supplierB->id]))
            ->assertOk();

        $response->assertJsonPath('meta.formula_version', 'local-supplier-billing-v1.0');
        $response->assertJsonPath('meta.scope.invoice_count', 3);
        $response->assertJsonPath('meta.scope.total_idr', 1887000);

        $oct = collect($response->json('data.monthly_billing'))->firstWhere('month', '2026-10');
        $this->assertEquals(1110000, $oct['paid_amount']);
        $this->assertEquals(555000, $oct['ready_amount']);
        $this->assertEquals(222000, $oct['in_progress_amount']);
        $this->assertEquals(1887000, $oct['total_amount']);

        // Locale cache isolation for Local Supplier billing analytics.
        app(UserPreferenceService::class)->saveLocale($supplierA, 'id');
        $idResponse = $this->actingAs($supplierA)
            ->getJson(route('local-supplier.analytics.own-invoices'))
            ->assertOk();
        $this->assertSame(__('charts.operations.local_supplier_billing_title', [], 'id'), $idResponse->json('title'));
        $this->assertNotSame($response->json('title'), $idResponse->json('title'));
    }

    private function createLocalInvoice(int $supplierId, array $overrides = []): LocalInvoice
    {
        return LocalInvoice::create(array_merge([
            'supplier_id' => $supplierId,
            'submission_number' => 'SUB-'.uniqid('', true),
            'invoice_number' => 'INV-'.uniqid('', true),
            'po_number' => 'PO-'.uniqid('', true),
            'currency' => 'IDR',
            'invoice_amount' => '1000000.00',
            'tax_amount' => '110000.00',
            'status' => LocalInvoice::STATUS_UNDER_VERIFICATION,
            'invoice_date' => '2026-10-01',
            'due_date' => '2026-10-31',
            'payment_term_days_snapshot' => 30,
            'submitted_at' => '2026-10-01 03:00:00',
        ], $overrides));
    }
}
