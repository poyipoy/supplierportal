<?php

namespace Tests\Feature;

use App\Models\Department;
use App\Models\Employee;
use App\Models\ExchangeRate;
use App\Models\GaClaim;
use App\Models\MaterialMaster;
use App\Models\MaterialReferencePrice;
use App\Models\PaymentBatch;
use App\Models\PaymentVoucher;
use App\Models\Period;
use App\Models\PrItem;
use App\Models\PurchaseOrder;
use App\Models\PurchaseRequisition;
use App\Models\Quotation;
use App\Models\QuotationItem;
use App\Models\ReferencePriceRule;
use App\Models\Supplier;
use App\Models\SupplierAudit;
use App\Models\SupplierAuditTemplate;
use App\Models\SupplierBankAccount;
use App\Models\SupplierScope;
use App\Models\User;
use App\Support\BusinessTime;
use App\Support\Grid\TableViewRegistry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class Wave2CPartAGridEndpointsTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $purchasing;

    private User $finance;

    private User $ga;

    private User $accounting;

    private User $importSupplierA;

    private User $importSupplierB;

    private User $localSupplier;

    private ExchangeRate $usdRate;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = User::factory()->create(['role' => 'admin', 'is_active' => true]);
        $this->purchasing = User::factory()->create(['role' => 'purchasing', 'is_active' => true]);
        $this->finance = User::factory()->create(['role' => 'finance', 'is_active' => true]);
        $this->ga = User::factory()->create(['role' => 'ga', 'is_active' => true]);
        $this->accounting = User::factory()->create(['role' => 'accounting', 'is_active' => true]);

        $this->importSupplierA = User::factory()->create(['role' => 'supplier', 'is_active' => true, 'name' => 'Import Supplier Alpha']);
        SupplierScope::where('supplier_id', $this->importSupplierA->id)->delete();
        SupplierScope::create(['supplier_id' => $this->importSupplierA->id, 'scope' => 'import']);
        Supplier::create(['user_id' => $this->importSupplierA->id, 'company_name' => 'PT Import Alpha']);

        $this->importSupplierB = User::factory()->create(['role' => 'supplier', 'is_active' => true, 'name' => 'Import Supplier Beta']);
        SupplierScope::where('supplier_id', $this->importSupplierB->id)->delete();
        SupplierScope::create(['supplier_id' => $this->importSupplierB->id, 'scope' => 'import']);
        Supplier::create(['user_id' => $this->importSupplierB->id, 'company_name' => 'PT Import Beta']);

        $this->localSupplier = User::factory()->create(['role' => 'supplier', 'is_active' => true, 'name' => 'Local Vendor Gamma']);
        SupplierScope::where('supplier_id', $this->localSupplier->id)->delete();
        SupplierScope::create(['supplier_id' => $this->localSupplier->id, 'scope' => 'local']);
        Supplier::create([
            'user_id' => $this->localSupplier->id,
            'company_name' => 'CV Lokal Gamma 100%_Spec',
            'vendor_category' => 'Barang',
            'is_pkp' => true,
            'payment_term_days' => 45,
        ]);
        SupplierBankAccount::create([
            'supplier_id' => $this->localSupplier->id,
            'bank_name' => 'BCA',
            'account_number' => '1234567890',
            'account_holder_name' => 'CV Lokal Gamma',
            'status' => SupplierBankAccount::STATUS_VERIFIED,
            'activated_at' => now(),
        ]);

        $this->usdRate = ExchangeRate::create([
            'currency' => 'USD',
            'rate_to_idr' => 16000,
            'valid_from' => BusinessTime::today()->subDays(5)->toDateString(),
            'created_by' => $this->admin->id,
        ]);
    }

    public function test_all_pr11a_grid_endpoints_enforce_auth_rbac_scope_and_no_store_headers(): void
    {
        $allUrls = [
            route('purchasing.quotations.grid-data'),
            route('admin.reference-prices.grid-data'),
            route('purchasing.master-data.reference-prices.grid-data'),
            route('purchasing.outstanding-materials.grid-data'),
            route('supplier.outstanding-materials.grid-data'),
            route('finance.payment-vouchers.grid-data'),
            route('purchasing.payment-vouchers.grid-data'),
            route('ga.payment-vouchers.grid-data'),
            route('purchasing.local-vendors.grid-data'),
            route('purchasing.supplier-audits.grid-data'),
            route('purchasing.drp.supplier.grid-data'),
            route('purchasing.drp.ga.grid-data'),
            route('purchasing.drp.paid.grid-data'),
        ];

        // 1. Unauthenticated -> 401
        foreach ($allUrls as $url) {
            $this->getJson($url)->assertUnauthorized();
        }

        // 2. Purchasing-only endpoints
        $purchasingOnly = [
            route('purchasing.quotations.grid-data'),
            route('purchasing.master-data.reference-prices.grid-data'),
            route('purchasing.outstanding-materials.grid-data'),
            route('purchasing.payment-vouchers.grid-data'),
            route('purchasing.local-vendors.grid-data'),
            route('purchasing.supplier-audits.grid-data'),
            route('purchasing.drp.supplier.grid-data'),
            route('purchasing.drp.ga.grid-data'),
            route('purchasing.drp.paid.grid-data'),
        ];

        foreach ($purchasingOnly as $url) {
            $this->actingAs($this->finance)->getJson($url)->assertForbidden();
            $this->actingAs($this->importSupplierA)->getJson($url)->assertForbidden();
            $this->actingAs($this->localSupplier)->getJson($url)->assertForbidden();

            $res = $this->actingAs($this->purchasing)->getJson($url)->assertOk();
            $this->assertNoStoreHeader($res->headers->get('Cache-Control'));
        }

        // 3. Admin Reference Prices endpoint
        $adminRefUrl = route('admin.reference-prices.grid-data');
        $this->actingAs($this->purchasing)->getJson($adminRefUrl)->assertForbidden();
        $this->actingAs($this->finance)->getJson($adminRefUrl)->assertForbidden();
        $resAdminRef = $this->actingAs($this->admin)->getJson($adminRefUrl)->assertOk();
        $this->assertNoStoreHeader($resAdminRef->headers->get('Cache-Control'));

        // 4. Import Supplier Outstanding Materials (import scope ONLY)
        $supplierOutUrl = route('supplier.outstanding-materials.grid-data');
        $this->actingAs($this->purchasing)->getJson($supplierOutUrl)->assertForbidden();
        $this->actingAs($this->localSupplier)->getJson($supplierOutUrl)->assertForbidden();
        $resSupOut = $this->actingAs($this->importSupplierA)->getJson($supplierOutUrl)->assertOk();
        $this->assertNoStoreHeader($resSupOut->headers->get('Cache-Control'));

        // 5. Finance & GA Payment Vouchers endpoints
        $finPvUrl = route('finance.payment-vouchers.grid-data');
        $this->actingAs($this->purchasing)->getJson($finPvUrl)->assertForbidden();
        $this->actingAs($this->localSupplier)->getJson($finPvUrl)->assertForbidden();
        $this->assertNoStoreHeader($this->actingAs($this->finance)->getJson($finPvUrl)->assertOk()->headers->get('Cache-Control'));
        $this->assertNoStoreHeader($this->actingAs($this->admin)->getJson($finPvUrl)->assertOk()->headers->get('Cache-Control'));

        $gaPvUrl = route('ga.payment-vouchers.grid-data');
        $this->actingAs($this->purchasing)->getJson($gaPvUrl)->assertForbidden();
        $this->actingAs($this->finance)->getJson($gaPvUrl)->assertForbidden();
        $this->assertNoStoreHeader($this->actingAs($this->ga)->getJson($gaPvUrl)->assertOk()->headers->get('Cache-Control'));
        $this->assertNoStoreHeader($this->actingAs($this->admin)->getJson($gaPvUrl)->assertOk()->headers->get('Cache-Control'));
    }

    public function test_purchasing_quotations_grid_enforces_hashids_escape_like_multi_sort_and_zero_html(): void
    {
        $period = Period::create([
            'name' => 'Oct 2026',
            'month' => 10,
            'year' => 2026,
            'status' => 'open',
            'created_by' => $this->purchasing->id,
        ]);

        $prA = PurchaseRequisition::create([
            'period_id' => $period->id,
            'created_by' => $this->purchasing->id,
            'pr_number' => 'REQ/100%_LITERAL/01',
            'status' => 'submitted',
        ]);
        $prB = PurchaseRequisition::create([
            'period_id' => $period->id,
            'created_by' => $this->purchasing->id,
            'pr_number' => 'REQ/1000-OTHER/02',
            'status' => 'submitted',
        ]);

        $qA = Quotation::create([
            'pr_id' => $prA->id,
            'supplier_id' => $this->importSupplierA->id,
            'exchange_rate_id' => $this->usdRate->id,
            'currency' => 'USD',
            'status' => 'submitted',
            'submitted_at' => now()->subHours(2),
            'validity_period' => BusinessTime::today()->addDays(15)->toDateString(),
        ]);
        Quotation::create([
            'pr_id' => $prB->id,
            'supplier_id' => $this->importSupplierB->id,
            'exchange_rate_id' => $this->usdRate->id,
            'currency' => 'USD',
            'status' => 'accepted',
            'submitted_at' => now()->subHour(),
            'validity_period' => BusinessTime::today()->addDays(30)->toDateString(),
        ]);

        // Raw numeric supplier_id rejected with 404
        $this->actingAs($this->purchasing)
            ->getJson(route('purchasing.quotations.grid-data', ['supplier_id' => (string) $this->importSupplierA->id]))
            ->assertNotFound();

        // ESCAPE '!' literal % and _ matching via QBE
        $res = $this->actingAs($this->purchasing)
            ->getJson(route('purchasing.quotations.grid-data', [
                'filters' => [
                    'pr_number' => ['op' => 'contains', 'val' => '100%_LIT'],
                ],
                'sort' => [
                    ['col' => 'submitted_at', 'dir' => 'desc'],
                    ['col' => 'supplier_name', 'dir' => 'asc'],
                    ['col' => 'pr_number', 'dir' => 'asc'],
                    ['col' => 'currency', 'dir' => 'desc'],
                ],
            ]))
            ->assertOk();

        $this->assertCount(1, $res->json('data'));
        $this->assertSame($qA->getRouteKey(), $res->json('data.0.id'));
        $this->assertCount(3, $res->json('meta.sort'));
        $this->assertZeroRawHtml($res->json('data'));
    }

    public function test_supplier_outstanding_materials_enforces_strict_isolation_and_hides_supplier_column(): void
    {
        $period = Period::create([
            'name' => 'Nov 2026',
            'month' => 11,
            'year' => 2026,
            'status' => 'open',
            'created_by' => $this->purchasing->id,
        ]);

        $poA = $this->createOpenPoWithMaterial($period, $this->importSupplierA, 'PO/ALPHA/001', 'Alpha Alloy 100%_Grade');
        $poB = $this->createOpenPoWithMaterial($period, $this->importSupplierB, 'PO/BETA/002', 'Beta Secret Steel');

        // Supplier A sees ONLY its own row even if trying to tamper with supplier_id parameter
        $supRes = $this->actingAs($this->importSupplierA)
            ->getJson(route('supplier.outstanding-materials.grid-data', [
                'supplier_id' => $this->importSupplierB->hash,
                'sort' => [
                    ['col' => 'po_number', 'dir' => 'asc'],
                    ['col' => 'material_name', 'dir' => 'asc'],
                    ['col' => 'estimated_arrival', 'dir' => 'asc'],
                    ['col' => 'status', 'dir' => 'desc'],
                ],
            ]))
            ->assertOk();

        $this->assertCount(1, $supRes->json('data'));
        $this->assertSame($poA->po_number, $supRes->json('data.0.cells.po_number.raw'));
        $this->assertArrayNotHasKey('supplier_name', $supRes->json('data.0.cells'));
        $this->assertCount(3, $supRes->json('meta.sort'));
        $this->assertZeroRawHtml($supRes->json('data'));

        // Purchasing sees both and rejects raw integer supplier_id with 404
        $this->actingAs($this->purchasing)
            ->getJson(route('purchasing.outstanding-materials.grid-data', ['supplier_id' => (string) $this->importSupplierA->id]))
            ->assertNotFound();

        $purRes = $this->actingAs($this->purchasing)
            ->getJson(route('purchasing.outstanding-materials.grid-data', [
                'supplier_id' => $this->importSupplierB->hash,
            ]))
            ->assertOk();

        $this->assertCount(1, $purRes->json('data'));
        $this->assertSame($poB->po_number, $purRes->json('data.0.cells.po_number.raw'));
        $this->assertSame('PT Import Beta', $purRes->json('data.0.cells.supplier_name.raw'));
    }

    public function test_reference_prices_grid_covers_rules_benchmark_and_legacy_tabs_with_escape_like(): void
    {
        ReferencePriceRule::create([
            'category_key' => 'CAT_100%_A',
            'category_name' => 'Range 1-50',
            'dimension_min' => 1,
            'dimension_max' => 50,
            'sort_order' => 1,
            'status' => ReferencePriceRule::STATUS_ACTIVE,
            'created_by' => $this->admin->id,
            'updated_by' => $this->admin->id,
        ]);
        ReferencePriceRule::create([
            'category_key' => 'CAT_1000_B',
            'category_name' => 'Range 51-100',
            'dimension_min' => 51,
            'dimension_max' => 100,
            'sort_order' => 2,
            'status' => ReferencePriceRule::STATUS_ACTIVE,
            'created_by' => $this->admin->id,
            'updated_by' => $this->admin->id,
        ]);

        $material = MaterialMaster::create([
            'material_code' => 'MAT_100%_X',
            'normalized_code' => 'MAT_100%_X',
            'raw_category' => 'Steel',
            'is_active' => true,
        ]);
        MaterialReferencePrice::create([
            'material_master_id' => $material->id,
            'shape' => PrItem::SHAPE_FLAT,
            'dimension_field' => 'thickness',
            'dimension_min' => 1,
            'dimension_max' => 50,
            'currency' => 'USD',
            'price_per_kg' => '12.5000',
            'valid_from' => BusinessTime::today()->subDays(10)->toDateString(),
            'status' => MaterialReferencePrice::STATUS_ACTIVE,
            'version_no' => 1,
            'created_by' => $this->admin->id,
            'updated_by' => $this->admin->id,
        ]);

        // Rules tab ESCAPE '!' test
        $rulesRes = $this->actingAs($this->purchasing)
            ->getJson(route('purchasing.master-data.reference-prices.grid-data', [
                'tab' => 'rules',
                'search' => '100%_A',
            ]))
            ->assertOk();
        $this->assertCount(1, $rulesRes->json('data'));
        $this->assertSame('CAT_100%_A', $rulesRes->json('data.0.cells.category_key.raw'));
        $this->assertZeroRawHtml($rulesRes->json('data'));

        // Benchmark tab SSR wires drillAction=detail & demotes primary link; JSON returns valid envelope
        $this->actingAs($this->admin)
            ->get(route('admin.reference-prices.index', ['tab' => 'benchmark']))
            ->assertOk()
            ->assertSee('id="referencePriceBenchmarkGrid"', false)
            ->assertSee('"drillAction":"detail"', false)
            ->assertSee('"demotePrimaryLink":true', false);

        $benchRes = $this->actingAs($this->admin)
            ->getJson(route('admin.reference-prices.grid-data', ['tab' => 'benchmark']))
            ->assertOk();
        $this->assertIsArray($benchRes->json('data'));
        $this->assertZeroRawHtml($benchRes->json('data'));

        // Legacy tab ESCAPE '!' test
        $legacyRes = $this->actingAs($this->purchasing)
            ->getJson(route('purchasing.master-data.reference-prices.grid-data', [
                'tab' => 'legacy',
                'search' => '100%_X',
            ]))
            ->assertOk();
        $this->assertCount(1, $legacyRes->json('data'));
        $this->assertSame('MAT_100%_X', $legacyRes->json('data.0.cells.material_code.raw'));
        $this->assertZeroRawHtml($legacyRes->json('data'));
    }

    public function test_payment_vouchers_grid_enforces_hashids_bcmath_totals_and_escape_like_across_tabs(): void
    {
        $dept = Department::create(['name' => 'Engineering', 'is_active' => true]);
        $emp = Employee::create([
            'employee_code' => 'EMP-PV-01',
            'name' => 'Budi Santoso',
            'department' => 'Engineering',
            'department_id' => $dept->id,
            'bank_name' => 'BCA',
            'account_number' => '1112223334',
            'account_holder_name' => 'Budi Santoso',
            'is_active' => true,
        ]);

        PaymentVoucher::create([
            'voucher_number' => 'PV/100%_SPEC/01',
            'voucher_date' => BusinessTime::today()->toDateString(),
            'source_department' => PaymentVoucher::DEPT_FINANCE,
            'status' => PaymentVoucher::STATUS_FINAL,
            'payment_method' => PaymentVoucher::METHOD_BANK,
            'payee_type' => PaymentVoucher::PAYEE_MANUAL,
            'payee_department_id' => $dept->id,
            'payee_name_snapshot' => 'Vendor One',
            'description' => 'Payment voucher one',
            'dpp_amount' => '1000000.25',
            'ppn_amount' => '0.00',
            'pph_amount' => '0.00',
            'bank_fee' => '0.00',
            'net_amount' => '1000000.25',
            'terbilang_snapshot' => 'satu juta rupiah',
            'created_by' => $this->finance->id,
            'issued_at' => now(),
        ]);
        PaymentVoucher::create([
            'voucher_number' => 'PV/1000-OTHER/02',
            'voucher_date' => BusinessTime::today()->toDateString(),
            'source_department' => PaymentVoucher::DEPT_FINANCE,
            'status' => PaymentVoucher::STATUS_FINAL,
            'payment_method' => PaymentVoucher::METHOD_KAS,
            'payee_type' => PaymentVoucher::PAYEE_MANUAL,
            'payee_department_id' => $dept->id,
            'payee_name_snapshot' => 'Vendor Two',
            'description' => 'Payment voucher two',
            'dpp_amount' => '2500000.50',
            'ppn_amount' => '0.00',
            'pph_amount' => '0.00',
            'bank_fee' => '0.00',
            'net_amount' => '2500000.50',
            'terbilang_snapshot' => 'dua juta lima ratus ribu rupiah',
            'created_by' => $this->finance->id,
            'issued_at' => now(),
        ]);

        GaClaim::create([
            'claim_number' => 'CLM-100%_A',
            'employee_id' => $emp->id,
            'department_id' => $dept->id,
            'claim_type' => GaClaim::TYPE_REIMBURSE_CLAIM,
            'claim_date' => BusinessTime::today()->toDateString(),
            'amount' => '500000.75',
            'description' => 'Reimbursement claim test',
            'status' => GaClaim::STATUS_SUBMITTED,
            'submitted_by' => $this->ga->id,
            'submitted_at' => now(),
        ]);

        // Raw numeric payee_department / department rejected with 404
        $this->actingAs($this->finance)
            ->getJson(route('finance.payment-vouchers.grid-data', ['payee_department' => (string) $dept->id]))
            ->assertNotFound();
        $this->actingAs($this->finance)
            ->getJson(route('finance.payment-vouchers.grid-data', ['tab' => 'claims', 'department' => (string) $dept->id]))
            ->assertNotFound();

        // Vouchers tab: BCMath exact sum across both vouchers
        $allVouchers = $this->actingAs($this->finance)
            ->getJson(route('finance.payment-vouchers.grid-data', ['payee_department' => $dept->hash]))
            ->assertOk();
        $this->assertCount(2, $allVouchers->json('data'));
        $this->assertSame('3500000.75', $allVouchers->json('totals.net_amount.raw'));
        $this->assertZeroRawHtml($allVouchers->json('data'));

        // Vouchers tab: ESCAPE '!' literal % and _
        $escaped = $this->actingAs($this->finance)
            ->getJson(route('finance.payment-vouchers.grid-data', ['search' => '100%_SPEC']))
            ->assertOk();
        $this->assertCount(1, $escaped->json('data'));
        $this->assertSame('1000000.25', $escaped->json('totals.net_amount.raw'));

        // Claims tab: BCMath exact sum
        $claimsRes = $this->actingAs($this->ga)
            ->getJson(route('ga.payment-vouchers.grid-data', ['tab' => 'claims', 'department' => $dept->hash]))
            ->assertOk();
        $this->assertCount(1, $claimsRes->json('data'));
        $this->assertSame('500000.75', $claimsRes->json('totals.amount.raw'));
        $this->assertZeroRawHtml($claimsRes->json('data'));
    }

    public function test_local_vendors_and_supplier_audits_grids_enforce_hashids_and_escape_like(): void
    {
        // Local vendors ESCAPE '!'
        $vendorRes = $this->actingAs($this->purchasing)
            ->getJson(route('purchasing.local-vendors.grid-data', ['search' => '100%_Spec']))
            ->assertOk();
        $this->assertCount(1, $vendorRes->json('data'));
        $this->assertSame($this->localSupplier->getRouteKey(), $vendorRes->json('data.0.id'));
        $this->assertZeroRawHtml($vendorRes->json('data'));

        // Supplier audits
        $template = SupplierAuditTemplate::create([
            'code' => 'TPL-11A',
            'title' => 'Template 11A',
            'version' => 1,
            'is_active' => true,
        ]);
        $audit = SupplierAudit::create([
            'supplier_id' => $this->localSupplier->id,
            'supplier_audit_template_id' => $template->id,
            'period_label' => '2026_100%_Q4',
            'due_date' => BusinessTime::today()->addDays(7)->toDateString(),
            'status' => SupplierAudit::STATUS_SUBMITTED,
            'assigned_by' => $this->purchasing->id,
            'assigned_at' => now()->subDays(2),
            'submitted_at' => now()->subDay(),
        ]);

        // Raw integer supplier rejected with 404
        $this->actingAs($this->purchasing)
            ->getJson(route('purchasing.supplier-audits.grid-data', ['supplier' => (string) $this->localSupplier->id]))
            ->assertNotFound();

        $auditRes = $this->actingAs($this->purchasing)
            ->getJson(route('purchasing.supplier-audits.grid-data', [
                'queue' => 'review',
                'supplier' => $this->localSupplier->hash,
                'search' => '100%_Q4',
            ]))
            ->assertOk();
        $this->assertCount(1, $auditRes->json('data'));
        $this->assertSame($audit->getRouteKey(), $auditRes->json('data.0.id'));
        $this->assertZeroRawHtml($auditRes->json('data'));
    }

    public function test_purchasing_drp_grids_are_strictly_read_only_with_bcmath_totals(): void
    {
        $supBatch = PaymentBatch::create([
            'batch_number' => 'DRP-PUR-SUP-01',
            'batch_type' => PaymentBatch::TYPE_SUPPLIER,
            'status' => PaymentBatch::STATUS_FINALIZED,
            'total_subtotal' => '4000000.00',
            'total_bank_fee' => '6500.00',
            'total_net_amount' => '4006500.00',
            'created_by' => $this->finance->id,
            'finalized_at' => now(),
            'finalized_by' => $this->finance->id,
        ]);
        $gaBatch = PaymentBatch::create([
            'batch_number' => 'DRP-PUR-GA-01',
            'batch_type' => PaymentBatch::TYPE_GA,
            'status' => PaymentBatch::STATUS_PAID,
            'total_subtotal' => '1250000.00',
            'total_bank_fee' => '0.00',
            'total_net_amount' => '1250000.00',
            'created_by' => $this->finance->id,
            'finalized_at' => now()->subDay(),
            'finalized_by' => $this->finance->id,
            'paid_at' => now(),
        ]);

        // Supplier batches grid (read-only)
        $supRes = $this->actingAs($this->purchasing)
            ->getJson(route('purchasing.drp.supplier.grid-data'))
            ->assertOk();
        $this->assertCount(1, $supRes->json('data'));
        $this->assertFalse((bool) $supRes->json('data.0.meta.selectable'));
        $this->assertStringContainsString('/purchasing/drp/'.$supBatch->getRouteKey(), (string) $supRes->json('data.0.cells.batch_number.href'));
        $this->assertSame('4000000.00', $supRes->json('totals.total_subtotal.raw'));
        $this->assertSame('6500.00', $supRes->json('totals.total_bank_fee.raw'));
        $this->assertZeroRawHtml($supRes->json('data'));

        // GA batches grid (read-only)
        $gaRes = $this->actingAs($this->purchasing)
            ->getJson(route('purchasing.drp.ga.grid-data'))
            ->assertOk();
        $this->assertCount(1, $gaRes->json('data'));
        $this->assertFalse((bool) $gaRes->json('data.0.meta.selectable'));
        $this->assertStringContainsString('/purchasing/drp/'.$gaBatch->getRouteKey(), (string) $gaRes->json('data.0.cells.batch_number.href'));
        $this->assertSame('1250000.00', $gaRes->json('totals.total_subtotal.raw'));

        // Paid grid (read-only: zero mark_paid action, zero mark_paid_modal_url, zero finance URLs)
        $paidRes = $this->actingAs($this->purchasing)
            ->getJson(route('purchasing.drp.paid.grid-data', ['tab' => 'all']))
            ->assertOk();
        $this->assertCount(2, $paidRes->json('data'));
        $this->assertSame('5256500.00', $paidRes->json('totals.total_net_amount.raw'));
        foreach ($paidRes->json('data') as $row) {
            $this->assertFalse((bool) ($row['meta']['selectable'] ?? true));
            $this->assertNull($row['meta']['mark_paid_modal_url'] ?? null);
            $actionKeys = array_column($row['actions'] ?? [], 'key');
            $this->assertNotContains('mark_paid', $actionKeys);
            $this->assertStringNotContainsString('/finance/', json_encode($row) ?: '');
        }
    }

    public function test_table_view_registry_enforces_pr11a_access_and_supplier_team_sharing_rules(): void
    {
        $purchasingKeys = [
            'purchasing.quotations',
            'purchasing.reference_prices',
            'purchasing.reference_prices.benchmark',
            'purchasing.reference_prices.legacy',
            'purchasing.outstanding_materials',
            'purchasing.payment_vouchers',
            'purchasing.payment_vouchers.claims',
            'purchasing.local_vendors',
            'purchasing.supplier_audits',
            'purchasing.drp.supplier',
            'purchasing.drp.ga',
            'purchasing.drp.paid',
        ];

        foreach ($purchasingKeys as $key) {
            $this->assertTrue(TableViewRegistry::exists($key), "Missing registry key [{$key}]");
            $this->assertTrue(TableViewRegistry::canAccess($this->purchasing, $key));
            $this->assertTrue(TableViewRegistry::canShareTeam($this->purchasing, $key));
            $this->assertFalse(TableViewRegistry::canAccess($this->importSupplierA, $key));
            $this->assertFalse(TableViewRegistry::canShareTeam($this->importSupplierA, $key));
        }

        // Supplier Outstanding Materials: import scope ONLY, team_eligible MUST be false
        $supDef = TableViewRegistry::definition('supplier.outstanding_materials');
        $this->assertNotNull($supDef);
        $this->assertFalse($supDef['team_eligible']);
        $this->assertSame(['import'], $supDef['supplier_scopes']);
        $this->assertNotContains('supplier_name', $supDef['columns']);
        $this->assertTrue(TableViewRegistry::canAccess($this->importSupplierA, 'supplier.outstanding_materials'));
        $this->assertFalse(TableViewRegistry::canAccess($this->localSupplier, 'supplier.outstanding_materials'));
        $this->assertFalse(TableViewRegistry::canAccess($this->purchasing, 'supplier.outstanding_materials'));
        $this->assertFalse(TableViewRegistry::canShareTeam($this->importSupplierA, 'supplier.outstanding_materials'));

        // Finance & GA Payment Vouchers
        foreach (['finance.payment_vouchers', 'finance.payment_vouchers.claims'] as $key) {
            $this->assertTrue(TableViewRegistry::canAccess($this->finance, $key));
            $this->assertTrue(TableViewRegistry::canAccess($this->admin, $key));
            $this->assertFalse(TableViewRegistry::canAccess($this->purchasing, $key));
        }
        foreach (['ga.payment_vouchers', 'ga.payment_vouchers.claims'] as $key) {
            $this->assertTrue(TableViewRegistry::canAccess($this->ga, $key));
            $this->assertTrue(TableViewRegistry::canAccess($this->admin, $key));
            $this->assertFalse(TableViewRegistry::canAccess($this->finance, $key));
        }
    }

    private function createOpenPoWithMaterial(Period $period, User $supplier, string $poNumber, string $materialName): PurchaseOrder
    {
        $pr = PurchaseRequisition::create([
            'period_id' => $period->id,
            'created_by' => $this->purchasing->id,
            'pr_number' => 'REQ-'.$poNumber,
            'status' => 'submitted',
        ]);
        $prItem = $pr->items()->create([
            'material_name' => $materialName,
            'quantity_value' => 10,
            'quantity_unit' => 'pcs',
        ]);
        $quotation = Quotation::create([
            'pr_id' => $pr->id,
            'supplier_id' => $supplier->id,
            'exchange_rate_id' => $this->usdRate->id,
            'currency' => 'USD',
            'status' => 'accepted',
        ]);
        QuotationItem::create([
            'quotation_id' => $quotation->id,
            'pr_item_id' => $prItem->id,
            'offered_price' => 10,
            'amount' => 100,
            'is_available' => true,
        ]);
        $po = PurchaseOrder::create([
            'supplier_id' => $supplier->id,
            'currency' => 'USD',
            'exchange_rate_id' => $this->usdRate->id,
            'po_number' => $poNumber,
            'status' => 'active',
            'created_by' => $this->purchasing->id,
            'estimated_arrival' => BusinessTime::today()->addDays(10)->toDateString(),
        ]);
        $po->quotations()->attach($quotation->id);

        return $po;
    }

    private function assertNoStoreHeader(?string $cacheControl): void
    {
        $this->assertNotNull($cacheControl);
        $this->assertStringContainsString('no-store', strtolower($cacheControl));
    }

    /**
     * @param  array<mixed>  $rows
     */
    private function assertZeroRawHtml(array $rows): void
    {
        $stack = [$rows];
        while ($stack !== []) {
            $current = array_pop($stack);
            foreach ($current as $value) {
                if (is_array($value)) {
                    $stack[] = $value;
                } elseif (is_string($value)) {
                    $this->assertDoesNotMatchRegularExpression('/<[a-z\/][^>]*>/i', $value, "Unexpected raw HTML in grid payload: {$value}");
                }
            }
        }
    }
}
