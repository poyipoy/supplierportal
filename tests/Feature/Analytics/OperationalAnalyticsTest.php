<?php

namespace Tests\Feature\Analytics;

use App\Enums\PoSalesContractStatus;
use App\Models\LocalInvoice;
use App\Models\LocalInvoiceVerification;
use App\Models\Period;
use App\Models\PrItem;
use App\Models\PurchaseOrder;
use App\Models\PurchaseRequisition;
use App\Models\QcInspection;
use App\Models\QcItem;
use App\Models\Supplier;
use App\Models\SupplierAudit;
use App\Models\SupplierAuditAnswer;
use App\Models\SupplierAuditCriterion;
use App\Models\SupplierAuditSection;
use App\Models\SupplierAuditTemplate;
use App\Models\User;
use App\Services\UserPreferenceService;
use App\Support\BusinessTime;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class OperationalAnalyticsTest extends TestCase
{
    use RefreshDatabase;

    private function createLocalSupplier(string $name): User
    {
        $user = User::factory()->create(['role' => 'supplier', 'name' => $name]);
        $user->supplierScopes()->where('scope', 'import')->delete();
        $user->supplierScopes()->firstOrCreate(['scope' => 'local']);
        Supplier::create(['user_id' => $user->id, 'company_name' => $name, 'category' => 'Parts']);

        return $user->fresh('supplier');
    }

    private function createImportSupplier(string $name): User
    {
        $user = User::factory()->create(['role' => 'supplier', 'name' => $name]);
        $user->supplierScopes()->firstOrCreate(['scope' => 'import']);
        Supplier::create(['user_id' => $user->id, 'company_name' => $name, 'category' => 'Steel']);

        return $user->fresh('supplier');
    }

    public function test_supplier_audit_section_achievement_hatching_and_ownership_isolation(): void
    {
        $purchasing = User::factory()->create(['role' => 'purchasing']);
        $localA = $this->createLocalSupplier('PT Local Audit A');
        $localB = $this->createLocalSupplier('PT Local Audit B');
        $importOnly = $this->createImportSupplier('PT Import Blocked');

        $template = SupplierAuditTemplate::create([
            'code' => 'TEST_SCALE_TEMPLATE',
            'version' => 2,
            'title' => 'Subcont Scale Audit',
            'scoring_scheme' => SupplierAuditTemplate::SCHEME_SCALE,
            'is_active' => true,
        ]);

        $audit = SupplierAudit::create([
            'supplier_id' => $localA->id,
            'supplier_audit_template_id' => $template->id,
            'period_label' => '2026-Q4',
            'status' => SupplierAudit::STATUS_SUBMITTED,
            'assigned_by' => $purchasing->id,
            'assigned_at' => now()->subDays(10),
            'submitted_at' => now()->subDays(1),
        ]);

        $sec1 = SupplierAuditSection::create([
            'supplier_audit_template_id' => $template->id,
            'code' => '1',
            'title' => 'Quality System',
            'level' => 1,
            'sheet_number' => 1,
            'sort_order' => 1,
        ]);
        $sec2 = SupplierAuditSection::create([
            'supplier_audit_template_id' => $template->id,
            'code' => '2',
            'title' => 'Environment',
            'level' => 1,
            'sheet_number' => 1,
            'sort_order' => 2,
        ]);

        // Section 1: 2 scored (3, 4) -> 7/8 = 88%, 0% N/A -> NOT low coverage
        foreach ([1 => 3, 2 => 4] as $num => $score) {
            $crit = SupplierAuditCriterion::create([
                'supplier_audit_section_id' => $sec1->id,
                'number' => $num,
                'sort_order' => $num,
                'text' => 'Criterion '.$num,
            ]);
            SupplierAuditAnswer::create([
                'supplier_audit_id' => $audit->id,
                'supplier_audit_criterion_id' => $crit->id,
                'section_code_snapshot' => '1',
                'section_title_snapshot' => 'Quality System',
                'sheet_number_snapshot' => 1,
                'criterion_number_snapshot' => $num,
                'sort_order_snapshot' => $num,
                'criterion_text_snapshot' => 'Criterion '.$num,
                'answer' => SupplierAuditAnswer::ANSWER_SCORED,
                'score' => $score,
            ]);
        }

        // Section 2: 1 scored (2) + 1 N/A -> 50% N/A (> 30%) -> is_low_coverage === true!
        $envCrit1 = SupplierAuditCriterion::create([
            'supplier_audit_section_id' => $sec2->id,
            'number' => 1,
            'sort_order' => 3,
            'text' => 'Env Criterion 1',
        ]);
        $envCrit2 = SupplierAuditCriterion::create([
            'supplier_audit_section_id' => $sec2->id,
            'number' => 2,
            'sort_order' => 4,
            'text' => 'Env Criterion 2',
        ]);
        SupplierAuditAnswer::create([
            'supplier_audit_id' => $audit->id,
            'supplier_audit_criterion_id' => $envCrit1->id,
            'section_code_snapshot' => '2',
            'section_title_snapshot' => 'Environment',
            'sheet_number_snapshot' => 1,
            'criterion_number_snapshot' => 1,
            'sort_order_snapshot' => 3,
            'criterion_text_snapshot' => 'Env Criterion 1',
            'answer' => SupplierAuditAnswer::ANSWER_SCORED,
            'score' => 2,
        ]);
        SupplierAuditAnswer::create([
            'supplier_audit_id' => $audit->id,
            'supplier_audit_criterion_id' => $envCrit2->id,
            'section_code_snapshot' => '2',
            'section_title_snapshot' => 'Environment',
            'sheet_number_snapshot' => 1,
            'criterion_number_snapshot' => 2,
            'sort_order_snapshot' => 4,
            'criterion_text_snapshot' => 'Env Criterion 2',
            'answer' => SupplierAuditAnswer::ANSWER_NA,
            'score' => null,
        ]);

        // Purchasing internal access succeeds with exact section scores & hatch flag.
        $res = $this->actingAs($purchasing)
            ->getJson(route('purchasing.analytics.supplier-audits.show', $audit))
            ->assertOk()
            ->assertJsonPath('meta.template_mode', 'SCALE_0_4_NA')
            ->assertJsonCount(2, 'data.sections');

        $sections = collect($res->json('data.sections'))->keyBy('code');
        $this->assertSame(88, $sections['1']['achievement_pct']);
        $this->assertFalse($sections['1']['is_low_coverage']);
        $this->assertSame(50, $sections['2']['achievement_pct']);
        $this->assertTrue($sections['2']['is_low_coverage']);

        // Owner local supplier accesses own analytics; rival local supplier & import supplier blocked!
        $this->actingAs($localA)
            ->getJson(route('local-supplier.analytics.supplier-audits.show', $audit))
            ->assertOk()
            ->assertJsonPath('meta.audience', 'supplier_own');

        $this->actingAs($localB)
            ->getJson(route('local-supplier.analytics.supplier-audits.show', $audit))
            ->assertForbidden();

        $this->actingAs($localA)
            ->getJson(route('purchasing.analytics.supplier-audits.show', $audit))
            ->assertForbidden();

        $this->actingAs($importOnly)
            ->getJson(route('local-supplier.analytics.supplier-audits.show', $audit))
            ->assertForbidden();
    }

    public function test_qc_defect_overview_computes_rate_and_top_ng_and_blocks_other_roles(): void
    {
        $qc = User::factory()->create(['role' => 'qc']);
        $purchasing = User::factory()->create(['role' => 'purchasing']);
        $supplier = $this->createImportSupplier('PT Steel Defect Corp');
        $today = BusinessTime::today();

        $period = Period::create([
            'name' => (string) $today->year,
            'month' => $today->month,
            'year' => $today->year,
            'created_by' => $purchasing->id,
        ]);
        $pr = PurchaseRequisition::create([
            'pr_number' => 'PR-QC-001',
            'period_id' => $period->id,
            'created_by' => $purchasing->id,
            'status' => 'open',
            'scope' => 'specific',
        ]);
        $prItem = PrItem::create([
            'pr_id' => $pr->id,
            'material_name' => 'SKD11',
            'shape' => PrItem::SHAPE_ROUND,
            'quantity' => 100,
            'weight_needed' => 10.0,
        ]);
        $po = PurchaseOrder::create([
            'po_number' => 'PO-QC-001',
            'supplier_id' => $supplier->id,
            'currency' => 'IDR',
            'status' => 'completed',
            'sales_contract_status' => PoSalesContractStatus::PURCHASING_SIGNED->value,
            'created_by' => $purchasing->id,
        ]);
        $insp = QcInspection::create([
            'po_id' => $po->id,
            'inspected_by' => $qc->id,
            'status' => 'ng',
            'inspected_at' => BusinessTime::toStorage($today->subDays(2)->setTime(10, 0)),
        ]);
        QcItem::create([
            'inspection_id' => $insp->id,
            'pr_item_id' => $prItem->id,
            'material_name' => 'SKD11',
            'good_qty' => 80,
            'ng_qty' => 20,
        ]);

        // Soft-deleted QC inspection must NEVER pollute defect rate or Top-10 NG suppliers.
        $deletedInsp = QcInspection::create([
            'po_id' => $po->id,
            'inspected_by' => $qc->id,
            'status' => 'ng',
            'inspected_at' => BusinessTime::toStorage($today->subDays(1)->setTime(10, 0)),
        ]);
        QcItem::create([
            'inspection_id' => $deletedInsp->id,
            'pr_item_id' => $prItem->id,
            'material_name' => 'SKD11',
            'good_qty' => 0,
            'ng_qty' => 500,
        ]);
        $deletedInsp->delete();

        // Soft-deleted PO's QC inspection must ALSO be excluded.
        $deletedPo = PurchaseOrder::create([
            'po_number' => 'PO-QC-DELETED',
            'supplier_id' => $supplier->id,
            'currency' => 'IDR',
            'status' => 'completed',
            'sales_contract_status' => PoSalesContractStatus::PURCHASING_SIGNED->value,
            'created_by' => $purchasing->id,
        ]);
        $poDeletedInsp = QcInspection::create([
            'po_id' => $deletedPo->id,
            'inspected_by' => $qc->id,
            'status' => 'ng',
            'inspected_at' => BusinessTime::toStorage($today->subDays(1)->setTime(11, 0)),
        ]);
        QcItem::create([
            'inspection_id' => $poDeletedInsp->id,
            'pr_item_id' => $prItem->id,
            'material_name' => 'SKD11',
            'good_qty' => 0,
            'ng_qty' => 300,
        ]);
        $deletedPo->delete();

        app()->setLocale('en');
        $res = $this->actingAs($qc)
            ->getJson(route('qc.analytics.defect-overview'))
            ->assertOk()
            ->assertJsonPath('title', __('charts.operations.qc_defect_title', [], 'en'))
            ->assertJsonPath('meta.scope.total_good_qty', 80)
            ->assertJsonPath('meta.scope.total_ng_qty', 20)
            ->assertJsonPath('meta.scope.overall_defect_rate_pct', 20)
            ->assertJsonPath('data.top_ng_suppliers.0.name', 'PT Steel Defect Corp')
            ->assertJsonPath('data.top_ng_suppliers.0.ng_qty', 20);

        // Switching user locale within cache TTL must return localized Indonesian title (no cross-locale cache bleed).
        app(UserPreferenceService::class)->saveLocale($qc, 'id');
        $this->actingAs($qc)
            ->getJson(route('qc.analytics.defect-overview'))
            ->assertOk()
            ->assertJsonPath('title', __('charts.operations.qc_defect_title', [], 'id'));
        app(UserPreferenceService::class)->saveLocale($qc, 'en');

        $this->assertCount(6, $res->json('data.monthly_defect'));

        foreach ([$purchasing, $supplier] as $blocked) {
            $this->actingAs($blocked)->getJson(route('qc.analytics.defect-overview'))->assertForbidden();
        }
    }

    public function test_finance_dashboard_ops_computes_dpp_ppn_and_lead_times_with_role_guard(): void
    {
        $finance = User::factory()->create(['role' => 'finance']);
        $purchasing = User::factory()->create(['role' => 'purchasing']);
        $localSupplier = $this->createLocalSupplier('PT Local Vendor Finance');
        $today = BusinessTime::today();

        // Seed 5 paid local invoices -> cashier->rtp: 1..5d (avg 3.0), rtp->paid: 2..6d (avg 4.0).
        for ($i = 1; $i <= 5; $i++) {
            $rtpAt = $today->subDays(10 + $i)->setTime(12, 0);
            $cashierAt = $rtpAt->subDays($i);
            $paidAt = $rtpAt->addDays($i + 1);

            $inv = LocalInvoice::create([
                'submission_number' => 'SUB-FIN-00'.$i,
                'supplier_id' => $localSupplier->id,
                'invoice_number' => 'INV-FIN-00'.$i,
                'invoice_date' => $cashierAt->toDateString(),
                'po_source' => 'MANUAL',
                'po_number' => 'LPO-00'.$i,
                'currency' => 'IDR',
                'invoice_amount' => 10000000,
                'tax_amount' => 1100000,
                'status' => LocalInvoice::STATUS_PAID,
                'submitted_at' => BusinessTime::toStorage($cashierAt->subDay()),
                'cashier_received_at' => BusinessTime::toStorage($cashierAt),
                'ready_to_pay_at' => BusinessTime::toStorage($rtpAt),
                'paid_at' => BusinessTime::toStorage($paidAt),
            ]);

            LocalInvoiceVerification::create([
                'local_invoice_id' => $inv->id,
                'revision_number' => 1,
                'verified_ppn' => 1100000,
                'verified_by' => $finance->id,
                'verified_at' => BusinessTime::toStorage($rtpAt),
                'section_a_verified_by' => $finance->id,
                'section_b_verified_by' => $finance->id,
            ]);
        }

        $res = $this->actingAs($finance)
            ->getJson(route('finance.analytics.dashboard-ops'))
            ->assertOk()
            ->assertJsonPath('meta.scope.invoice_count', 5);

        $totalDpp = array_sum(array_column($res->json('data.monthly_dpp_ppn'), 'dpp_amount'));
        $totalPpn = array_sum(array_column($res->json('data.monthly_dpp_ppn'), 'ppn_amount'));
        $this->assertEquals(50000000.0, $totalDpp);
        $this->assertEquals(5500000.0, $totalPpn);

        $stages = collect($res->json('data.verification_lead_time'))->keyBy('key');
        $this->assertSame(5, $stages['cashier_to_rtp']['sample_n']);
        $this->assertEquals(3.0, (float) $stages['cashier_to_rtp']['avg_days']);
        $this->assertEquals(1.0, (float) $stages['cashier_to_rtp']['min_days']);
        $this->assertEquals(5.0, (float) $stages['cashier_to_rtp']['max_days']);
        $this->assertArrayNotHasKey('p50', $stages['cashier_to_rtp']);

        $this->assertSame(5, $stages['rtp_to_paid']['sample_n']);
        $this->assertEquals(4.0, (float) $stages['rtp_to_paid']['avg_days']);
        $this->assertEquals(2.0, (float) $stages['rtp_to_paid']['min_days']);
        $this->assertEquals(6.0, (float) $stages['rtp_to_paid']['max_days']);
        $this->assertArrayNotHasKey('p50', $stages['rtp_to_paid']);

        // Switching user locale must isolate cached Finance ops payload and return Indonesian title.
        app(UserPreferenceService::class)->saveLocale($finance, 'id');
        $this->actingAs($finance)
            ->getJson(route('finance.analytics.dashboard-ops'))
            ->assertOk()
            ->assertJsonPath('title', __('charts.operations.finance_dpp_ppn_title', [], 'id'));
        app(UserPreferenceService::class)->saveLocale($finance, 'en');

        foreach ([$purchasing, $localSupplier] as $blocked) {
            $this->actingAs($blocked)->getJson(route('finance.analytics.dashboard-ops'))->assertForbidden();
        }
    }
}
