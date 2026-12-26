<?php

namespace Tests\Feature\PaymentVoucher;

use App\Http\Middleware\LimitOperationalRequests;
use App\Models\Department;
use App\Models\Employee;
use App\Models\GaClaim;
use App\Models\PaymentVoucher;
use App\Models\User;
use App\Support\Maintenance\MaintenanceModuleRegistry;
use App\Support\Maintenance\RouteClassification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use ReflectionMethod;
use Tests\TestCase;

class ManualPaymentVoucherPdfTest extends TestCase
{
    use RefreshDatabase;

    private const FORBIDDEN_COLOURS = [
        '#1F5FA6', '#1a5290', '#C0392B', '#22c55e', '#ef4444',
        '#dcfce7', '#fee2e2', '#166534', '#991b1b', '#86efac', '#fca5a5',
    ];

    public function test_pdf_is_monochrome_pnr261178_fixed_english_and_locale_invariant(): void
    {
        $financeVoucher = new PaymentVoucher([
            'voucher_number' => 'VC/2611/0001',
            'voucher_date' => '2026-11-11',
            'source_department' => PaymentVoucher::DEPT_FINANCE,
            'status' => PaymentVoucher::STATUS_FINAL,
            'payment_method' => PaymentVoucher::METHOD_BANK,
            'payee_type' => PaymentVoucher::PAYEE_MANUAL,
            'payee_name_snapshot' => 'PT Ekspedisi Pelabuhan Nusantara Mandiri Sejahtera Abadi',
            'bank_name_snapshot' => 'BANK BCA',
            'bank_account_snapshot' => '5220310053',
            'bank_account_holder_snapshot' => 'PT Ekspedisi Pelabuhan',
            'npwp_snapshot' => '01.234.567.8-901.000',
            'reference_number' => 'PO/11/2026/001 · INV-991',
            'description' => 'Pembayaran jasa kepabeanan kontainer 40ft dan biaya handling gudang Cikarang',
            'notes' => 'Mohon lampirkan bukti transfer saat arsip',
            'dpp_amount' => '10000000.00',
            'ppn_amount' => '1100000.00',
            'pph_amount' => '200000.00',
            'bank_fee' => '2500.00',
            'net_amount' => '10897500.00',
            'terbilang_snapshot' => 'Sepuluh Juta Delapan Ratus Sembilan Puluh Tujuh Ribu Lima Ratus Rupiah',
            'issued_at' => now(),
        ]);
        $financeVoucher->setRelation('creator', new User(['name' => 'Siti Finance']));

        app()->setLocale('en');
        $english = view('pdf.manual-payment-voucher', ['voucher' => $financeVoucher])->render();
        app()->setLocale('id');
        $indonesian = view('pdf.manual-payment-voucher', ['voucher' => $financeVoucher])->render();
        app()->setLocale('en');

        $this->assertSame($english, $indonesian);

        foreach (self::FORBIDDEN_COLOURS as $colour) {
            $this->assertStringNotContainsStringIgnoringCase($colour, $english);
        }

        $this->assertStringNotContainsString('border-radius', $english);
        $this->assertStringContainsString("font-family: 'PO Noto Sans'", $english);
        $this->assertStringContainsString('size: A4 portrait', $english);
        $this->assertStringContainsString('Page   1   of   1', $english);
        $this->assertStringContainsString('class="doc-number-label">VOUCHER NO.<', $english);
        $this->assertStringContainsString('PAYMENT VOUCHER', $english);
        $this->assertStringContainsString('FINANCE &amp; ACCOUNTS PAYABLE DEPARTMENT', $english);
        $this->assertStringContainsString('Bank Transfer', $english);
        $this->assertStringNotContainsString('[ ] Cash', $english);
        $this->assertStringContainsString('10.897.500,00', $english);
        $this->assertStringContainsString('PPh / Withholding', $english);
        $this->assertStringContainsString('Bank Fee', $english);
        $this->assertStringContainsString('Sepuluh Juta Delapan Ratus', $english);
        $this->assertStringNotContainsString('Date DRP', $english);
        $this->assertStringNotContainsString('VOID / CANCELLED', $english);
        $this->assertStringNotContainsString('Claim Type', $english);

        // GA Claim Voucher renders GENERAL AFFAIRS DEPARTMENT cleanly
        $gaVoucher = new PaymentVoucher([
            'voucher_number' => 'VC/2611/0003',
            'voucher_date' => '2026-11-11',
            'source_department' => PaymentVoucher::DEPT_GA,
            'status' => PaymentVoucher::STATUS_FINAL,
            'payment_method' => PaymentVoucher::METHOD_BANK,
            'payee_type' => PaymentVoucher::PAYEE_EMPLOYEE,
            'payee_name_snapshot' => 'Sari Utami',
            'payee_department_snapshot' => 'HR & Legal',
            'bank_name_snapshot' => 'BANK BCA',
            'bank_account_snapshot' => '8765432109',
            'bank_account_holder_snapshot' => 'Sari Utami',
            'reference_number' => 'CLM-2026-00001',
            'description' => 'Business Travel: Audit vendor Karawang',
            'dpp_amount' => '825000.00',
            'ppn_amount' => '0.00',
            'pph_amount' => '0.00',
            'bank_fee' => '0.00',
            'net_amount' => '825000.00',
            'terbilang_snapshot' => 'Delapan Ratus Dua Puluh Lima Ribu Rupiah',
            'issued_at' => now(),
        ]);
        $gaVoucher->setRelation('creator', new User(['name' => 'Siti Finance']));
        $gaHtml = view('pdf.manual-payment-voucher', ['voucher' => $gaVoucher])->render();
        $this->assertStringContainsString('GENERAL AFFAIRS DEPARTMENT', $gaHtml);
        $this->assertStringContainsString('Bank Transfer', $gaHtml);

        // Purchasing cancelled voucher renders Purchasing letterhead cleanly without zero-tax noise rows
        $purchasingVoucher = new PaymentVoucher([
            'voucher_number' => 'VC/2611/0002',
            'voucher_date' => '2026-11-11',
            'source_department' => PaymentVoucher::DEPT_PURCHASING,
            'status' => PaymentVoucher::STATUS_CANCELLED,
            'payment_method' => PaymentVoucher::METHOD_BANK,
            'payee_type' => PaymentVoucher::PAYEE_MANUAL,
            'payee_name_snapshot' => 'Kurir Operasional',
            'bank_name_snapshot' => 'BANK BCA',
            'bank_account_snapshot' => '1122334455',
            'bank_account_holder_snapshot' => 'Kurir Operasional',
            'reference_number' => null,
            'description' => 'Pembelian materai operasional pengadaan',
            'dpp_amount' => '250000.00',
            'ppn_amount' => '0.00',
            'pph_amount' => '0.00',
            'bank_fee' => '0.00',
            'net_amount' => '250000.00',
            'terbilang_snapshot' => 'Dua Ratus Lima Puluh Ribu Rupiah',
            'void_reason' => 'Nominal berubah',
            'voided_at' => now(),
            'issued_at' => now(),
        ]);
        $purchasingVoucher->setRelation('creator', new User(['name' => 'Andi Purchasing']));
        $purchasingVoucher->setRelation('voider', new User(['name' => 'Andi Purchasing']));

        $purchasingHtml = view('pdf.manual-payment-voucher', ['voucher' => $purchasingVoucher])->render();
        $this->assertStringContainsString('PURCHASING PROCUREMENT DEPARTMENT', $purchasingHtml);
        $this->assertStringContainsString('VOID / CANCELLED', $purchasingHtml);
        $this->assertStringContainsString('Nominal berubah', $purchasingHtml);
        $this->assertStringNotContainsString('PPh / Withholding', $purchasingHtml);
        $this->assertStringNotContainsString('Claim Type', $purchasingHtml);
    }

    public function test_print_endpoints_serve_pdf_with_same_origin_framing_and_download_options(): void
    {
        $finance = User::factory()->create(['role' => 'finance', 'is_active' => true, 'account_status' => User::ACCOUNT_STATUS_ACTIVE]);
        $purchasing = User::factory()->create(['role' => 'purchasing', 'is_active' => true, 'account_status' => User::ACCOUNT_STATUS_ACTIVE]);

        $voucher = PaymentVoucher::create([
            'voucher_number' => 'VC/2611/0099',
            'voucher_date' => '2026-11-11',
            'source_department' => PaymentVoucher::DEPT_FINANCE,
            'status' => PaymentVoucher::STATUS_FINAL,
            'payment_method' => PaymentVoucher::METHOD_BANK,
            'payee_type' => PaymentVoucher::PAYEE_MANUAL,
            'payee_name_snapshot' => 'Toko ATK Cikarang',
            'bank_name_snapshot' => 'BANK BCA',
            'bank_account_snapshot' => '9988776655',
            'bank_account_holder_snapshot' => 'Toko ATK Cikarang',
            'description' => 'Biaya ATK Administrasi',
            'dpp_amount' => '150000.00',
            'ppn_amount' => '0.00',
            'pph_amount' => '0.00',
            'bank_fee' => '0.00',
            'net_amount' => '150000.00',
            'terbilang_snapshot' => 'Seratus Lima Puluh Ribu Rupiah',
            'created_by' => $finance->id,
            'issued_at' => now(),
        ]);

        $inlineFinance = $this->actingAs($finance)->get(route('finance.payment-vouchers.print', $voucher));
        $inlineFinance->assertOk()
            ->assertHeader('Content-Type', 'application/pdf')
            ->assertHeader('X-Frame-Options', 'SAMEORIGIN')
            ->assertHeader('Content-Security-Policy', "frame-ancestors 'self'")
            ->assertHeader('X-Content-Type-Options', 'nosniff');

        // Purchasing & GA cannot print a Finance department voucher (SEC-123)
        $this->actingAs($purchasing)
            ->get(route('purchasing.payment-vouchers.print', ['paymentVoucher' => $voucher, 'download' => 1]))
            ->assertForbidden();

        $ga = User::factory()->create([
            'role' => 'ga',
            'is_active' => true,
            'account_status' => User::ACCOUNT_STATUS_ACTIVE,
        ]);
        $this->actingAs($ga)
            ->get(route('ga.payment-vouchers.print', $voucher))
            ->assertForbidden();

        // Each department can still print & download its own voucher
        $purchasingVoucher = PaymentVoucher::create([
            'voucher_number' => 'VC/2611/0100',
            'voucher_date' => '2026-11-11',
            'source_department' => PaymentVoucher::DEPT_PURCHASING,
            'status' => PaymentVoucher::STATUS_FINAL,
            'payment_method' => PaymentVoucher::METHOD_BANK,
            'payee_type' => PaymentVoucher::PAYEE_MANUAL,
            'payee_name_snapshot' => 'Kurir Pengadaan',
            'bank_name_snapshot' => 'BANK BCA',
            'bank_account_snapshot' => '1122334455',
            'bank_account_holder_snapshot' => 'Kurir Pengadaan',
            'description' => 'Biaya kirim dokumen pengadaan',
            'dpp_amount' => '150000.00',
            'ppn_amount' => '0.00',
            'pph_amount' => '0.00',
            'bank_fee' => '0.00',
            'net_amount' => '150000.00',
            'terbilang_snapshot' => 'Seratus Lima Puluh Ribu Rupiah',
            'created_by' => $purchasing->id,
            'issued_at' => now(),
        ]);
        $downloadPurchasing = $this->actingAs($purchasing)->get(route('purchasing.payment-vouchers.print', ['paymentVoucher' => $purchasingVoucher, 'download' => 1]));
        $downloadPurchasing->assertOk()
            ->assertHeader('Content-Type', 'application/pdf');
        $this->assertStringContainsString('attachment', (string) $downloadPurchasing->headers->get('Content-Disposition'));

        $gaVoucher = PaymentVoucher::create([
            'voucher_number' => 'VC/2611/0101',
            'voucher_date' => '2026-11-11',
            'source_department' => PaymentVoucher::DEPT_GA,
            'status' => PaymentVoucher::STATUS_FINAL,
            'payment_method' => PaymentVoucher::METHOD_BANK,
            'payee_type' => PaymentVoucher::PAYEE_MANUAL,
            'payee_name_snapshot' => 'Vendor Kebersihan GA',
            'bank_name_snapshot' => 'BANK BCA',
            'bank_account_snapshot' => '2233445566',
            'bank_account_holder_snapshot' => 'Vendor Kebersihan GA',
            'description' => 'Biaya operasional GA',
            'dpp_amount' => '150000.00',
            'ppn_amount' => '0.00',
            'pph_amount' => '0.00',
            'bank_fee' => '0.00',
            'net_amount' => '150000.00',
            'terbilang_snapshot' => 'Seratus Lima Puluh Ribu Rupiah',
            'created_by' => $ga->id,
            'issued_at' => now(),
        ]);
        $inlineGa = $this->actingAs($ga)->get(route('ga.payment-vouchers.print', $gaVoucher));
        $inlineGa->assertOk()
            ->assertHeader('Content-Type', 'application/pdf')
            ->assertHeader('X-Frame-Options', 'SAMEORIGIN')
            ->assertHeader('X-Content-Type-Options', 'nosniff');
    }

    public function test_routes_use_expected_rate_limit_and_maintenance_classification(): void
    {
        $policy = new ReflectionMethod(LimitOperationalRequests::class, 'policy');
        $policy->setAccessible(true);
        $middleware = new LimitOperationalRequests;

        foreach (['finance.payment-vouchers.print', 'purchasing.payment-vouchers.print', 'ga.payment-vouchers.print'] as $name) {
            $route = Route::getRoutes()->getByName($name);
            $this->assertNotNull($route, $name);
            $request = Request::create('/'.$route->uri(), 'GET');
            $request->setRouteResolver(fn () => $route);
            $this->assertSame('pdf', $policy->invoke($middleware, $request), $name);
        }

        foreach (['finance.payment-vouchers.store', 'purchasing.payment-vouchers.store', 'ga.payment-vouchers.store'] as $name) {
            $route = Route::getRoutes()->getByName($name);
            $this->assertNotNull($route, $name);
            $request = Request::create('/'.$route->uri(), 'POST');
            $request->setRouteResolver(fn () => $route);
            $this->assertSame('uploads', $policy->invoke($middleware, $request), $name);
        }

        foreach (['finance.ga-claims.nominative-export', 'purchasing.payment-vouchers.nominative-export', 'ga.payment-vouchers.nominative-export'] as $name) {
            $route = Route::getRoutes()->getByName($name);
            $this->assertNotNull($route, $name);
            $request = Request::create('/'.$route->uri(), 'POST');
            $request->setRouteResolver(fn () => $route);
            $this->assertSame('exports', $policy->invoke($middleware, $request), $name);
        }

        $registry = app(MaintenanceModuleRegistry::class);
        foreach ([
            'finance.payment-vouchers.index',
            'finance.payment-vouchers.store',
            'finance.payment-vouchers.print',
            'purchasing.payment-vouchers.index',
            'purchasing.payment-vouchers.store',
            'purchasing.payment-vouchers.print',
            'ga.payment-vouchers.index',
            'ga.payment-vouchers.store',
            'ga.payment-vouchers.print',
        ] as $name) {
            $route = Route::getRoutes()->getByName($name);
            $this->assertNotNull($route, $name);
            $classification = $registry->classifyRoute($route);
            $this->assertSame(RouteClassification::MODULE, $classification->kind, $name);
            $this->assertSame(['staff.payment_vouchers'], $classification->modules, $name);
        }
        $route = Route::getRoutes()->getByName('dept-head.approvals.voucher.print');
        $this->assertNotNull($route);
        $request = Request::create('/'.$route->uri(), 'GET');
        $request->setRouteResolver(fn () => $route);
        $this->assertSame('pdf', $policy->invoke($middleware, $request), 'dept-head.approvals.voucher.print');
        $classification = $registry->classifyRoute($route);
        $this->assertSame(RouteClassification::MODULE, $classification->kind);
        $this->assertSame(['staff.ga_claims'], $classification->modules);
    }

    public function test_pending_and_dept_head_approved_advance_voucher_pdf_is_monochrome_and_fixed_english(): void
    {
        $pendingClaim = new GaClaim([
            'claim_number' => 'CLM-2026-00088',
            'claim_type' => GaClaim::TYPE_ADVANCE_PAYMENT,
            'advance_category' => GaClaim::ADVANCE_PERSONAL,
            'status' => GaClaim::STATUS_PENDING_DEPT_HEAD,
            'dept_head_escalated' => false,
        ]);

        $pendingVoucher = new PaymentVoucher([
            'voucher_number' => 'VC/2612/0088',
            'voucher_date' => '2026-12-01',
            'source_department' => PaymentVoucher::DEPT_GA,
            'status' => PaymentVoucher::STATUS_PENDING_APPROVAL,
            'payment_method' => PaymentVoucher::METHOD_BANK,
            'payee_type' => PaymentVoucher::PAYEE_EMPLOYEE,
            'payee_name_snapshot' => 'Rina Wulandari',
            'payee_department_snapshot' => 'Sales',
            'bank_name_snapshot' => 'BANK BCA',
            'bank_account_snapshot' => '5270884410',
            'bank_account_holder_snapshot' => 'Rina Wulandari',
            'reference_number' => 'CLM-2026-00088',
            'description' => 'Advance Payment - Uang muka perjalanan dinas',
            'dpp_amount' => '2000000.00',
            'ppn_amount' => '0.00',
            'pph_amount' => '0.00',
            'bank_fee' => '0.00',
            'net_amount' => '2000000.00',
            'terbilang_snapshot' => 'Dua Juta Rupiah',
            'issued_at' => now(),
        ]);
        $pendingVoucher->setRelation('creator', new User(['name' => 'Rina Wulandari']));
        $pendingVoucher->setRelation('gaClaim', $pendingClaim);

        app()->setLocale('en');
        $pendingEn = view('pdf.manual-payment-voucher', ['voucher' => $pendingVoucher])->render();
        app()->setLocale('id');
        $pendingId = view('pdf.manual-payment-voucher', ['voucher' => $pendingVoucher])->render();
        app()->setLocale('en');

        $this->assertSame($pendingEn, $pendingId);
        foreach (self::FORBIDDEN_COLOURS as $colour) {
            $this->assertStringNotContainsStringIgnoringCase($colour, $pendingEn);
        }
        $this->assertStringNotContainsString('border-radius', $pendingEn);
        $this->assertStringNotContainsString('PENDING DEPT HEAD APPROVAL', $pendingEn);
        $this->assertStringNotContainsString('PENDING DEPARTMENT HEAD APPROVAL', $pendingEn);
        $this->assertStringNotContainsString('not valid for disbursement', $pendingEn);
        $this->assertStringContainsString('VC/2612/0088', $pendingEn);
        $this->assertStringContainsString('Rina Wulandari', $pendingEn);
        $this->assertStringContainsString('Claim Type', $pendingEn);
        $this->assertStringContainsString('Advance Payment · Personal', $pendingEn);

        // After approval -> FINAL without pending stamp, includes Dept Head Approved metadata row, signature boxes untouched.
        $approvedClaim = new GaClaim([
            'claim_number' => 'CLM-2026-00088',
            'claim_type' => GaClaim::TYPE_ADVANCE_PAYMENT,
            'advance_category' => GaClaim::ADVANCE_PERSONAL,
            'status' => GaClaim::STATUS_READY_TO_PAY,
            'dept_head_approved_at' => now(),
            'dept_head_escalated' => false,
        ]);
        $approvedClaim->setRelation('deptHeadApprover', new User(['name' => 'Hendra Dept Head']));

        $finalVoucher = clone $pendingVoucher;
        $finalVoucher->status = PaymentVoucher::STATUS_FINAL;
        $finalVoucher->setRelation('gaClaim', $approvedClaim);

        app()->setLocale('en');
        $finalEn = view('pdf.manual-payment-voucher', ['voucher' => $finalVoucher])->render();
        app()->setLocale('id');
        $finalId = view('pdf.manual-payment-voucher', ['voucher' => $finalVoucher])->render();
        app()->setLocale('en');

        $this->assertSame($finalEn, $finalId);
        $this->assertStringNotContainsString('PENDING DEPT HEAD APPROVAL', $finalEn);
        $this->assertStringContainsString('Dept Head Approved', $finalEn);
        $this->assertStringContainsString('Hendra Dept Head', $finalEn);
        $this->assertStringContainsString('<tr><td></td><td></td><td></td><td></td></tr>', $finalEn);
    }

    public function test_pdf_renders_claim_type_in_fixed_english_only_for_ga_claim_vouchers(): void
    {
        $finance = User::factory()->create([
            'role' => 'finance',
            'is_active' => true,
            'account_status' => User::ACCOUNT_STATUS_ACTIVE,
        ]);
        $claim = new GaClaim([
            'claim_number' => 'CLM-2026-00105',
            'claim_type' => GaClaim::TYPE_BUSINESS_TRAVEL,
            'status' => GaClaim::STATUS_READY_TO_PAY,
        ]);

        $claimVoucher = new PaymentVoucher([
            'voucher_number' => 'VC/2612/0105',
            'voucher_date' => '2026-12-05',
            'source_department' => PaymentVoucher::DEPT_GA,
            'status' => PaymentVoucher::STATUS_FINAL,
            'payment_method' => PaymentVoucher::METHOD_BANK,
            'payee_type' => PaymentVoucher::PAYEE_EMPLOYEE,
            'payee_name_snapshot' => 'Budi Santoso',
            'payee_department_snapshot' => 'Sales',
            'bank_name_snapshot' => 'BANK BCA',
            'bank_account_snapshot' => '1122334455',
            'bank_account_holder_snapshot' => 'Budi Santoso',
            'reference_number' => 'CLM-2026-00105',
            'description' => 'Business Travel: Kunjungan supplier Karawang',
            'dpp_amount' => '750000.00',
            'ppn_amount' => '0.00',
            'pph_amount' => '0.00',
            'bank_fee' => '0.00',
            'net_amount' => '750000.00',
            'terbilang_snapshot' => 'Tujuh Ratus Lima Puluh Ribu Rupiah',
            'created_by' => $finance->id,
            'issued_at' => now(),
        ]);
        $claimVoucher->setRelation('creator', $finance);
        $claimVoucher->setRelation('gaClaim', $claim);

        app()->setLocale('en');
        $english = view('pdf.manual-payment-voucher', ['voucher' => $claimVoucher])->render();
        app()->setLocale('id');
        $indonesian = view('pdf.manual-payment-voucher', ['voucher' => $claimVoucher])->render();
        app()->setLocale('en');

        $this->assertSame($english, $indonesian);
        $this->assertStringContainsString('Claim Type', $english);
        $this->assertStringContainsString('Business Travel', $english);

        $dept = Department::create(['name' => 'Sales', 'is_active' => true]);
        $emp = Employee::create([
            'employee_code' => 'EMP-PDF-01',
            'name' => 'Budi Santoso',
            'department_id' => $dept->id,
            'department' => $dept->name,
            'bank_name' => 'BANK BCA',
            'account_number' => '1122334455',
            'account_holder_name' => 'Budi Santoso',
            'is_active' => true,
        ]);

        $persistedClaim = GaClaim::create([
            'claim_number' => 'CLM-2026-00106',
            'employee_id' => $emp->id,
            'department_id' => $dept->id,
            'claim_type' => GaClaim::TYPE_BUSINESS_TRAVEL,
            'claim_date' => '2026-12-05',
            'amount' => '750000.00',
            'description' => 'Business Travel',
            'status' => GaClaim::STATUS_READY_TO_PAY,
            'submitted_by' => $finance->id,
            'submitted_at' => now(),
        ]);
        $persistedVoucher = PaymentVoucher::create([
            'voucher_number' => 'VC/2612/0106',
            'voucher_date' => '2026-12-05',
            'source_department' => PaymentVoucher::DEPT_GA,
            'status' => PaymentVoucher::STATUS_FINAL,
            'payment_method' => PaymentVoucher::METHOD_BANK,
            'payee_type' => PaymentVoucher::PAYEE_EMPLOYEE,
            'payee_employee_id' => $emp->id,
            'ga_claim_id' => $persistedClaim->id,
            'payee_name_snapshot' => 'Budi Santoso',
            'payee_department_snapshot' => 'Sales',
            'bank_name_snapshot' => 'BANK BCA',
            'bank_account_snapshot' => '1122334455',
            'bank_account_holder_snapshot' => 'Budi Santoso',
            'reference_number' => 'CLM-2026-00106',
            'description' => 'Business Travel: Kunjungan supplier Karawang',
            'dpp_amount' => '750000.00',
            'ppn_amount' => '0.00',
            'pph_amount' => '0.00',
            'bank_fee' => '0.00',
            'net_amount' => '750000.00',
            'terbilang_snapshot' => 'Tujuh Ratus Lima Puluh Ribu Rupiah',
            'created_by' => $finance->id,
            'issued_at' => now(),
        ]);

        $this->actingAs($finance)
            ->get(route('finance.payment-vouchers.print', $persistedVoucher))
            ->assertOk()
            ->assertHeader('Content-Type', 'application/pdf');
    }
}
