<?php

namespace Tests\Feature\Finance;

use App\Models\LocalInvoice;
use App\Models\LocalInvoiceVerification;
use App\Models\Supplier;
use App\Models\SupplierScope;
use App\Models\User;
use App\Support\BusinessTime;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class FinanceInvoiceWorkbench360Test extends TestCase
{
    use RefreshDatabase;

    private User $finance;

    private User $supplierA;

    private User $supplierB;

    protected function setUp(): void
    {
        parent::setUp();
        $this->finance = User::factory()->create(['role' => 'finance', 'is_active' => true]);
        $this->supplierA = $this->makeLocalSupplier('PT Alpha Steel');
        $this->supplierB = $this->makeLocalSupplier('PT Beta Logistics');
    }

    private function makeLocalSupplier(string $company): User
    {
        $user = User::factory()->create(['role' => 'supplier', 'is_active' => true]);
        SupplierScope::create(['supplier_id' => $user->id, 'scope' => 'local']);
        Supplier::create([
            'user_id' => $user->id,
            'company_name' => $company,
            'category' => 'Barang',
            'vendor_category' => 'Barang',
            'is_pkp' => true,
            'payment_term_days' => 30,
        ]);

        return $user;
    }

    private function seedSampleInvoices(): array
    {
        $yesterday = BusinessTime::today()->subDay()->toDateString();
        $nextWeek = BusinessTime::today()->addDays(7)->toDateString();

        // 1. Overdue Ready-to-Pay invoice with active verification (DPP 1,000,000 + PPN 110,000 - PPh23 20,000 = Net 1,090,000)
        $invReady = LocalInvoice::create([
            'submission_number' => 'SUB-360-001',
            'supplier_id' => $this->supplierA->id,
            'invoice_number' => 'INV-360-001',
            'invoice_date' => $yesterday,
            'po_number' => 'PO-LOC-001',
            'currency' => 'IDR',
            'invoice_amount' => '1000000.00',
            'tax_amount' => '110000.00',
            'submitted_ppn_amount' => '110000.00',
            'revision_number' => 1,
            'status' => LocalInvoice::STATUS_READY_TO_PAY,
            'due_date' => $yesterday,
            'submitted_at' => now(),
        ]);
        LocalInvoiceVerification::create([
            'local_invoice_id' => $invReady->id,
            'revision_number' => 1,
            'verified_ppn' => '110000.00',
            'pph_23_applicable' => true,
            'pph_23_amount' => '20000.00',
            'pph_4_2_applicable' => false,
            'pph_21_applicable' => false,
            'is_section_a_passed' => true,
            'is_section_b_passed' => true,
        ]);

        // 2. Under Verification invoice with 3-way variance (DPP 500,000 + submitted PPN 55,000 - PPh 0 = Net 555,000)
        $invVerify = LocalInvoice::create([
            'submission_number' => 'SUB-360-002',
            'supplier_id' => $this->supplierB->id,
            'invoice_number' => 'INV-360-002',
            'invoice_date' => $yesterday,
            'po_number' => 'PO-LOC-002',
            'currency' => 'IDR',
            'invoice_amount' => '500000.00',
            'tax_amount' => '55000.00',
            'submitted_ppn_amount' => '55000.00',
            'three_way_match_status' => LocalInvoice::MATCH_VARIANCE_DETECTED,
            'has_po_discrepancy' => true,
            'revision_number' => 1,
            'status' => LocalInvoice::STATUS_UNDER_VERIFICATION,
            'due_date' => $nextWeek,
            'submitted_at' => now(),
        ]);

        // 3. Paid invoice (DPP 200,000 + PPN 22,000 = Net 222,000)
        $invPaid = LocalInvoice::create([
            'submission_number' => 'SUB-360-003',
            'supplier_id' => $this->supplierA->id,
            'invoice_number' => 'INV-360-003',
            'invoice_date' => $yesterday,
            'po_number' => 'PO-LOC-003',
            'currency' => 'IDR',
            'invoice_amount' => '200000.00',
            'tax_amount' => '22000.00',
            'submitted_ppn_amount' => '22000.00',
            'revision_number' => 1,
            'status' => LocalInvoice::STATUS_PAID,
            'due_date' => $yesterday,
            'submitted_at' => now(),
        ]);

        return [$invReady, $invVerify, $invPaid];
    }

    public function test_finance_invoice_register_renders_infor_360_two_section_workbench_in_flush_mode(): void
    {
        $this->seedSampleInvoices();

        $response = $this->actingAs($this->finance)
            ->get(route('finance.invoices.index'))
            ->assertOk();

        $html = $response->getContent();
        $this->assertStringContainsString('data-workbench-360', $html);
        $this->assertStringContainsString('PT ASTRA DAIDO STEEL INDONESIA', $html);
        $this->assertStringNotContainsString('0520', $html);
        $this->assertStringNotContainsString('ui-chart__table', $html);
        $this->assertStringContainsString('data-lookup-entity="suppliers"', $html);
        $this->assertStringContainsString('data-lookup-entity="source_documents"', $html);
        $this->assertStringContainsString('data-workbench-splitter', $html);
        $this->assertStringContainsString('id="financeStatusDonutChart"', $html);
        $this->assertStringContainsString('id="financeExceptionDonutChart"', $html);
        $this->assertStringContainsString('data-workbench-tab="all"', $html);
        $this->assertStringContainsString('data-workbench-tab="verification"', $html);
        $this->assertStringContainsString('data-workbench-tab="ready_to_pay"', $html);
        $this->assertStringContainsString('data-workbench-tab="paid"', $html);
        $this->assertStringContainsString('data-workbench-kpi="net"', $html);
        $this->assertStringContainsString('financeInvoicesGrid', $html);
    }

    public function test_summary_endpoint_computes_exact_bcmath_kpis_tab_counts_and_respects_query_budget(): void
    {
        $this->seedSampleInvoices();

        DB::flushQueryLog();
        DB::enableQueryLog();

        $response = $this->actingAs($this->finance)
            ->getJson(route('finance.invoices.summary'))
            ->assertOk();

        $queries = DB::getQueryLog();
        DB::disableQueryLog();

        // Exact BCMath math:
        // DPP: 1,000,000 + 500,000 + 200,000 = 1,700,000.00
        // Verified/Submitted PPN: 110,000 + 55,000 + 22,000 = 187,000.00
        // Withholding PPh: 20,000.00
        // Net Payable: 1,700,000 + 187,000 - 20,000 = 1,867,000.00
        $response->assertJsonPath('kpis.dpp_total', '1700000.00')
            ->assertJsonPath('kpis.verified_ppn_total', '187000.00')
            ->assertJsonPath('kpis.withholding_pph_total', '20000.00')
            ->assertJsonPath('kpis.net_payable_total', '1867000.00')
            ->assertJsonPath('kpis.overdue_count', 1)
            ->assertJsonPath('kpis.overdue_amount', '1000000.00')
            ->assertJsonPath('tab_counts.all', 3)
            ->assertJsonPath('tab_counts.verification', 1)
            ->assertJsonPath('tab_counts.ready_to_pay', 1)
            ->assertJsonPath('tab_counts.paid', 1)
            ->assertJsonPath('exception_donut.total_count', 2);

        // Bounded aggregate query count (3 summary SQL queries + user auth/preferences lookups)
        $this->assertLessThanOrEqual(8, count($queries), 'Workbench summary endpoint must execute bounded aggregate queries only.');
    }

    public function test_queue_tab_and_exception_bucket_filter_grid_data_accurately(): void
    {
        $this->seedSampleInvoices();

        $readyResp = $this->actingAs($this->finance)
            ->getJson(route('finance.invoices.grid-data', ['queue_tab' => 'ready_to_pay']))
            ->assertOk();
        $this->assertSame(1, $readyResp->json('pagination.total'));

        $varianceResp = $this->actingAs($this->finance)
            ->getJson(route('finance.invoices.grid-data', ['exception_bucket' => 'variance']))
            ->assertOk();
        $this->assertSame(1, $varianceResp->json('pagination.total'));

        $supplierFilterSummary = $this->actingAs($this->finance)
            ->getJson(route('finance.invoices.summary', ['supplier' => $this->supplierB->hash]))
            ->assertOk();
        $supplierFilterSummary->assertJsonPath('kpis.dpp_total', '500000.00')
            ->assertJsonPath('tab_counts.all', 1);
    }

    public function test_multi_supplier_and_multi_source_document_filters_update_workbench_grid_and_summary(): void
    {
        $this->seedSampleInvoices();

        $indexHtml = $this->actingAs($this->finance)
            ->get(route('finance.invoices.index', ['supplier' => [$this->supplierA->hash, $this->supplierB->hash]]))
            ->assertOk()
            ->getContent();
        $this->assertStringContainsString('data-lookup-entity="suppliers"', $indexHtml);
        $this->assertStringContainsString('data-lookup-mode="multi"', $indexHtml);
        $this->assertStringContainsString('data-ui-browse-multi-name="supplier[]"', $indexHtml);
        $this->assertStringContainsString('data-lookup-multi-pick="true"', $indexHtml);

        $multiSupplierGrid = $this->actingAs($this->finance)
            ->getJson(route('finance.invoices.grid-data', ['supplier' => [$this->supplierA->hash, $this->supplierB->hash]]))
            ->assertOk();
        $this->assertSame(3, $multiSupplierGrid->json('pagination.total'));

        $multiSupplierSummary = $this->actingAs($this->finance)
            ->getJson(route('finance.invoices.summary', ['supplier' => [$this->supplierA->hash, $this->supplierB->hash]]))
            ->assertOk();
        $multiSupplierSummary->assertJsonPath('kpis.dpp_total', '1700000.00');

        $this->actingAs($this->finance)
            ->getJson(route('finance.invoices.grid-data', ['supplier' => [$this->supplierA->hash, (string) $this->supplierB->id]]))
            ->assertNotFound();

        $multiDocGrid = $this->actingAs($this->finance)
            ->getJson(route('finance.invoices.grid-data', ['q' => 'INV-360-001, INV-360-003']))
            ->assertOk();
        $this->assertSame(2, $multiDocGrid->json('pagination.total'));

        $multiDocSummary = $this->actingAs($this->finance)
            ->getJson(route('finance.invoices.summary', ['q' => 'INV-360-001, INV-360-003']))
            ->assertOk();
        $multiDocSummary->assertJsonPath('kpis.dpp_total', '1200000.00');
    }

    public function test_summary_endpoint_blocks_unauthorized_roles(): void
    {
        $purchasing = User::factory()->create(['role' => 'purchasing', 'is_active' => true]);

        $this->actingAs($this->supplierA)
            ->getJson(route('finance.invoices.summary'))
            ->assertForbidden();

        $this->actingAs($purchasing)
            ->getJson(route('finance.invoices.summary'))
            ->assertForbidden();
    }
}
