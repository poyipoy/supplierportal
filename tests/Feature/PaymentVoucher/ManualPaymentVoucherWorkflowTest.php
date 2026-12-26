<?php

namespace Tests\Feature\PaymentVoucher;

use App\Models\Department;
use App\Models\Employee;
use App\Models\GaClaim;
use App\Models\LocalFinanceAuditLog;
use App\Models\PaymentVoucher;
use App\Models\PaymentVoucherDocument;
use App\Models\Supplier;
use App\Models\SupplierBankAccount;
use App\Models\SupplierScope;
use App\Models\User;
use App\Services\Payment\PaymentVoucherService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\Support\NativeFileFixtures;
use Tests\TestCase;

class ManualPaymentVoucherWorkflowTest extends TestCase
{
    use RefreshDatabase;

    private User $finance;

    private User $purchasing;

    private User $ga;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('private');

        $this->finance = User::factory()->create([
            'name' => 'Finance Officer',
            'role' => 'finance',
            'is_active' => true,
            'account_status' => User::ACCOUNT_STATUS_ACTIVE,
        ]);
        $this->purchasing = User::factory()->create([
            'name' => 'Purchasing Buyer',
            'role' => 'purchasing',
            'is_active' => true,
            'account_status' => User::ACCOUNT_STATUS_ACTIVE,
        ]);
        $this->ga = User::factory()->create([
            'name' => 'GA Coordinator',
            'role' => 'ga',
            'is_active' => true,
            'account_status' => User::ACCOUNT_STATUS_ACTIVE,
        ]);
        $this->admin = User::factory()->create([
            'name' => 'Portal Admin',
            'role' => 'admin',
            'is_active' => true,
            'account_status' => User::ACCOUNT_STATUS_ACTIVE,
        ]);
    }

    private function createVerifiedSupplier(string $name = 'PT Baja Nusantara'): User
    {
        $user = User::factory()->create([
            'name' => $name,
            'role' => 'supplier',
            'is_active' => true,
            'account_status' => User::ACCOUNT_STATUS_ACTIVE,
        ]);
        SupplierScope::firstOrCreate(['supplier_id' => $user->id, 'scope' => 'local']);
        Supplier::create([
            'user_id' => $user->id,
            'company_name' => $name,
            'npwp' => '01.234.567.8-901.000',
            'vendor_category' => 'Barang',
            'is_pkp' => true,
            'payment_term_days' => 30,
        ]);
        SupplierBankAccount::create([
            'supplier_id' => $user->id,
            'bank_name' => 'BANK BCA',
            'account_number' => '8881234567',
            'account_holder_name' => $name,
            'status' => SupplierBankAccount::STATUS_VERIFIED,
            'verified_by' => $this->finance->id,
            'verified_at' => now(),
            'activated_at' => now(),
        ]);

        return $user;
    }

    private function createEmployee(bool $active = true): Employee
    {
        return Employee::create([
            'name' => 'Rina Kartika',
            'department' => 'Purchasing',
            'bank_name' => 'BANK MANDIRI',
            'account_number' => '1300099887766',
            'account_holder_name' => 'Rina Kartika',
            'is_active' => $active,
        ]);
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function manualBankPayload(array $overrides = []): array
    {
        return array_merge([
            'payee_type' => PaymentVoucher::PAYEE_MANUAL,
            'payee_name' => 'PT Ekspedisi Pelabuhan Jaya',
            'bank_name' => 'BANK BRI',
            'account_number' => '001122334455',
            'account_holder_name' => 'PT Ekspedisi Pelabuhan Jaya',
            'voucher_date' => '2026-11-11',
            'payment_method' => PaymentVoucher::METHOD_BANK,
            'description' => 'Pembayaran operasional transfer bank',
            'dpp_amount' => '500000.00',
            'supporting' => NativeFileFixtures::upload('voucher-memo.pdf', 1),
        ], $overrides);
    }

    public function test_finance_can_create_supplier_voucher_with_authoritative_bank_snapshot_and_async_upload(): void
    {
        $supplier = $this->createVerifiedSupplier('PT Baja Nusantara');

        $response = $this->actingAs($this->finance)
            ->postJson(route('finance.payment-vouchers.store'), [
                'payee_type' => PaymentVoucher::PAYEE_SUPPLIER,
                'payee_supplier_hash' => $supplier->hash,
                // Attempt client tampering on payee/bank/total
                'payee_name' => 'Hacker Corp',
                'bank_name' => 'FAKE BANK',
                'account_number' => '0000000',
                'account_holder_name' => 'Hacker',
                'net_amount' => '1.00',
                'voucher_date' => '2026-11-11',
                'payment_method' => PaymentVoucher::METHOD_BANK,
                'reference_number' => 'PO/11/2026/001',
                'description' => 'Pembayaran DP Pengadaan Material Khusus',
                'notes' => 'Transfer hari ini',
                'dpp_amount' => '10000000.00',
                'ppn_amount' => '1100000.00',
                'pph_amount' => '200000.00',
                'bank_fee' => '2500.00',
                'supporting' => NativeFileFixtures::upload('supporting-memo.pdf', 15),
            ]);

        $voucher = PaymentVoucher::with('documents')->firstOrFail();

        $response->assertOk()
            ->assertJson(['redirect' => route('finance.payment-vouchers.show', $voucher)]);

        $this->assertMatchesRegularExpression('/^VC\/\d{4}\/\d{4}$/', $voucher->voucher_number);
        $this->assertSame(PaymentVoucher::STATUS_FINAL, $voucher->status);
        $this->assertSame(PaymentVoucher::DEPT_FINANCE, $voucher->source_department);
        $this->assertSame(PaymentVoucher::METHOD_BANK, $voucher->payment_method);
        $this->assertSame($supplier->id, $voucher->payee_supplier_id);
        $this->assertSame('PT Baja Nusantara', $voucher->payee_name_snapshot);
        $this->assertSame('BANK BCA', $voucher->bank_name_snapshot);
        $this->assertSame('8881234567', $voucher->bank_account_snapshot);
        $this->assertSame('PT Baja Nusantara', $voucher->bank_account_holder_snapshot);
        $this->assertSame('01.234.567.8-901.000', $voucher->npwp_snapshot);
        // Server BCMath: 10,000,000 + 1,100,000 - 200,000 - 2,500 = 10,897,500.00
        $this->assertSame('10897500.00', $voucher->net_amount);
        $this->assertStringContainsString('Rupiah', $voucher->terbilang_snapshot);

        $doc = $voucher->documents->firstOrFail();
        Storage::disk('private')->assertExists($doc->file_path);
        $this->assertNotNull($doc->file_inspection_id);

        $this->assertTrue(
            LocalFinanceAuditLog::where('auditable_type', PaymentVoucher::class)
                ->where('auditable_id', $voucher->id)
                ->where('action', 'manual_voucher_issued')
                ->exists()
        );

        // Redirected show page immediately surfaces Generate PDF actions
        $this->actingAs($this->finance)
            ->get(route('finance.payment-vouchers.show', $voucher))
            ->assertOk()
            ->assertSee($voucher->voucher_number)
            ->assertSee(route('finance.payment-vouchers.print', $voucher));
    }

    public function test_kas_payment_method_and_missing_bank_accounts_are_strictly_rejected(): void
    {
        $importSupplier = User::factory()->create([
            'name' => 'Daido Japan Co., Ltd.',
            'role' => 'supplier',
            'is_active' => true,
            'account_status' => User::ACCOUNT_STATUS_ACTIVE,
        ]);
        SupplierScope::firstOrCreate(['supplier_id' => $importSupplier->id, 'scope' => 'import']);
        Supplier::create([
            'user_id' => $importSupplier->id,
            'company_name' => 'Daido Japan Co., Ltd.',
            'npwp' => null,
            'vendor_category' => 'Barang',
            'is_pkp' => false,
            'payment_term_days' => 30,
        ]);

        // Supplier without verified bank must fail 422
        $this->actingAs($this->purchasing)
            ->postJson(route('purchasing.payment-vouchers.store'), [
                'payee_type' => PaymentVoucher::PAYEE_SUPPLIER,
                'payee_supplier_hash' => $importSupplier->hash,
                'voucher_date' => '2026-11-11',
                'payment_method' => PaymentVoucher::METHOD_BANK,
                'description' => 'Pembayaran tanpa rekening verified',
                'dpp_amount' => '500000.00',
                'supporting' => NativeFileFixtures::upload('no-bank-memo.pdf', 1),
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('payee_supplier_hash');

        // KAS is rejected across all voucher creations
        $this->actingAs($this->purchasing)
            ->postJson(route('purchasing.payment-vouchers.store'), $this->manualBankPayload([
                'payment_method' => PaymentVoucher::METHOD_KAS,
            ]))
            ->assertStatus(422)
            ->assertJsonValidationErrors('payment_method');

        // Manual payee without bank details is rejected
        $this->actingAs($this->finance)
            ->postJson(route('finance.payment-vouchers.store'), [
                'payee_type' => PaymentVoucher::PAYEE_MANUAL,
                'payee_name' => 'Vendor Tanpa Rekening',
                'voucher_date' => '2026-11-11',
                'description' => 'Coba tanpa bank',
                'dpp_amount' => '500000.00',
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['bank_name', 'account_number', 'account_holder_name']);
    }

    public function test_employee_payee_routes_to_ga_claim_and_manual_vouchers_share_register(): void
    {
        $employee = $this->createEmployee(true);
        $inactiveEmployee = $this->createEmployee(false);

        // Inactive employee rejected
        $this->actingAs($this->purchasing)
            ->postJson(route('purchasing.payment-vouchers.store'), [
                'payee_type' => PaymentVoucher::PAYEE_EMPLOYEE,
                'payee_employee_id' => $inactiveEmployee->id,
                'claim_type' => GaClaim::TYPE_BUSINESS_TRAVEL,
                'voucher_date' => '2026-11-11',
                'description' => 'Klaim karyawan nonaktif',
                'dpp_amount' => '250000.00',
                'supporting' => NativeFileFixtures::upload('bukti.pdf', 10),
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('payee_employee_id');

        // Active employee routes directly to GaClaim READY_TO_PAY for DRP Claim with auto-issued VC voucher
        $this->actingAs($this->purchasing)
            ->postJson(route('purchasing.payment-vouchers.store'), [
                'payee_type' => PaymentVoucher::PAYEE_EMPLOYEE,
                'payee_employee_id' => $employee->id,
                'claim_type' => GaClaim::TYPE_BUSINESS_TRAVEL,
                'voucher_date' => '2026-11-11',
                'description' => 'Perjalanan dinas inspeksi pelabuhan',
                'dpp_amount' => '1250000.00',
                'supporting' => NativeFileFixtures::upload('bukti-dinas.pdf', 15),
            ])
            ->assertOk();

        $gaClaim = GaClaim::with('paymentVoucher')->firstOrFail();
        $this->assertSame(GaClaim::STATUS_READY_TO_PAY, $gaClaim->status);
        $this->assertSame($employee->id, $gaClaim->employee_id);
        $this->assertSame('1250000.00', $gaClaim->amount);
        $this->assertNotNull($gaClaim->approved_bank_hash);
        $this->assertNotNull($gaClaim->paymentVoucher);
        $this->assertStringStartsWith('VC/', $gaClaim->paymentVoucher->voucher_number);

        // Manual payee via Finance (BANK)
        $this->actingAs($this->finance)
            ->post(route('finance.payment-vouchers.store'), [
                'payee_type' => PaymentVoucher::PAYEE_MANUAL,
                'payee_name' => 'PT Ekspedisi Pelabuhan Jaya',
                'npwp' => '09.111.222.3-444.000',
                'bank_name' => 'BANK BRI',
                'account_number' => '001122334455',
                'account_holder_name' => 'PT Ekspedisi Pelabuhan Jaya',
                'voucher_date' => '2026-11-11',
                'payment_method' => PaymentVoucher::METHOD_BANK,
                'description' => 'Biaya PPJK & PIB Kontainer Impor',
                'dpp_amount' => '25000000.00',
                'supporting' => NativeFileFixtures::upload('pib-doc.pdf', 10),
            ])
            ->assertRedirect();

        $manualVoucher = PaymentVoucher::where('payee_type', PaymentVoucher::PAYEE_MANUAL)->firstOrFail();
        $doc = $manualVoucher->documents()->firstOrFail();

        // Shared register across Finance and Purchasing
        $this->actingAs($this->finance)
            ->get(route('finance.payment-vouchers.index'))
            ->assertOk()
            ->assertSee($manualVoucher->voucher_number);

        $this->actingAs($this->finance)
            ->get(route('finance.payment-vouchers.index', ['tab' => 'claims']))
            ->assertOk()
            ->assertSee($gaClaim->claim_number);

        // Purchasing cannot view or download supporting doc of Finance voucher (SEC-123)
        $this->actingAs($this->purchasing)
            ->get(route('purchasing.payment-vouchers.show', $manualVoucher))
            ->assertForbidden();

        $this->actingAs($this->purchasing)
            ->get(route('purchasing.payment-vouchers.documents.show', [$manualVoucher, $doc]))
            ->assertForbidden();

        // Finance retains full view & download access to its voucher
        $this->actingAs($this->finance)
            ->get(route('finance.payment-vouchers.show', $manualVoucher))
            ->assertOk()
            ->assertSee('PT Ekspedisi Pelabuhan Jaya');

        $this->actingAs($this->finance)
            ->get(route('finance.payment-vouchers.documents.show', [$manualVoucher, $doc]))
            ->assertOk()
            ->assertHeader('X-Content-Type-Options', 'nosniff');
    }

    public function test_shared_sequence_prevents_duplicates_with_existing_drp_sequence(): void
    {
        $period = '2611';
        DB::table('payment_voucher_sequences')->insert([
            'period' => $period,
            'last_number' => 41,
        ]);

        $numberFromService = app(PaymentVoucherService::class)->nextVoucherNumber();
        $this->assertMatchesRegularExpression('/^VC\/\d{4}\/\d{4}$/', $numberFromService);

        $this->actingAs($this->finance)
            ->post(route('finance.payment-vouchers.store'), $this->manualBankPayload([
                'payee_name' => 'PLN Cikarang',
                'description' => 'Pembayaran utilitas kantor',
                'dpp_amount' => '1500000.00',
            ]))
            ->assertRedirect();

        $voucher = PaymentVoucher::firstOrFail();
        $this->assertNotSame($numberFromService, $voucher->voucher_number);
    }

    public function test_net_amount_must_be_positive_and_validates_tax_overflow(): void
    {
        $this->actingAs($this->finance)
            ->postJson(route('finance.payment-vouchers.store'), $this->manualBankPayload([
                'payee_name' => 'Vendor Test',
                'description' => 'Test PPh melebihi DPP',
                'dpp_amount' => '100000.00',
                'ppn_amount' => '0',
                'pph_amount' => '100000.00',
                'bank_fee' => '0',
            ]))
            ->assertStatus(422)
            ->assertJsonValidationErrors('dpp_amount');
    }

    public function test_void_enforces_department_isolation_with_finance_admin_override_and_single_transition(): void
    {
        $this->actingAs($this->finance)->post(route('finance.payment-vouchers.store'), $this->manualBankPayload([
            'payee_name' => 'Finance Payee',
            'description' => 'Finance Voucher',
            'dpp_amount' => '300000.00',
        ]));
        $financeVoucher = PaymentVoucher::where('source_department', PaymentVoucher::DEPT_FINANCE)->firstOrFail();

        $this->actingAs($this->purchasing)->post(route('purchasing.payment-vouchers.store'), $this->manualBankPayload([
            'payee_name' => 'Purchasing Payee',
            'description' => 'Purchasing Voucher',
            'dpp_amount' => '450000.00',
        ]));
        $purchasingVoucher = PaymentVoucher::where('source_department', PaymentVoucher::DEPT_PURCHASING)->firstOrFail();

        $this->actingAs($this->ga)->post(route('ga.payment-vouchers.store'), $this->manualBankPayload([
            'payee_name' => 'GA Payee',
            'description' => 'GA Voucher',
            'dpp_amount' => '520000.00',
        ]));
        $gaVoucher = PaymentVoucher::where('source_department', PaymentVoucher::DEPT_GA)->firstOrFail();

        // Empty void_reason is rejected
        $this->actingAs($this->purchasing)
            ->from(route('purchasing.payment-vouchers.show', $purchasingVoucher))
            ->post(route('purchasing.payment-vouchers.void', $purchasingVoucher), [
                'void_reason' => '',
            ])
            ->assertSessionHasErrors('void_reason');

        // Purchasing cannot void Finance or GA vouchers (SEC-123)
        $this->actingAs($this->purchasing)
            ->post(route('purchasing.payment-vouchers.void', $financeVoucher), [
                'void_reason' => 'Unauthorized cross-department void',
            ])
            ->assertForbidden();
        $this->actingAs($this->purchasing)
            ->post(route('purchasing.payment-vouchers.void', $gaVoucher), [
                'void_reason' => 'Unauthorized cross-department void',
            ])
            ->assertForbidden();

        // GA cannot void Finance or Purchasing vouchers (SEC-123)
        $this->actingAs($this->ga)
            ->post(route('ga.payment-vouchers.void', $financeVoucher), [
                'void_reason' => 'Unauthorized cross-department void',
            ])
            ->assertForbidden();
        $this->actingAs($this->ga)
            ->post(route('ga.payment-vouchers.void', $purchasingVoucher), [
                'void_reason' => 'Unauthorized cross-department void',
            ])
            ->assertForbidden();

        // Purchasing can void its own department voucher
        $this->actingAs($this->purchasing)
            ->post(route('purchasing.payment-vouchers.void', $purchasingVoucher), [
                'void_reason' => 'Nominal salah ketik',
            ])
            ->assertRedirect(route('purchasing.payment-vouchers.show', $purchasingVoucher));

        $purchasingVoucher->refresh();
        $this->assertSame(PaymentVoucher::STATUS_CANCELLED, $purchasingVoucher->status);
        $this->assertSame('Nominal salah ketik', $purchasingVoucher->void_reason);
        $this->assertSame($this->purchasing->id, $purchasingVoucher->voided_by);

        // Double void attempt is forbidden for all roles
        $this->actingAs($this->finance)
            ->post(route('finance.payment-vouchers.void', $purchasingVoucher), [
                'void_reason' => 'Double void attempt',
            ])
            ->assertForbidden();

        // Finance retains oversight to void GA and Finance vouchers
        $this->actingAs($this->finance)
            ->post(route('finance.payment-vouchers.void', $gaVoucher), [
                'void_reason' => 'Transaksi dibatalkan',
            ])
            ->assertRedirect();
        $this->assertSame(PaymentVoucher::STATUS_CANCELLED, $gaVoucher->fresh()->status);

        $this->actingAs($this->finance)
            ->post(route('finance.payment-vouchers.void', $financeVoucher), [
                'void_reason' => 'Koreksi Finance',
            ])
            ->assertRedirect();
        $this->assertSame(PaymentVoucher::STATUS_CANCELLED, $financeVoucher->fresh()->status);
    }

    public function test_ga_can_issue_supplier_employee_and_manual_payment_vouchers_and_navigate_sidebar(): void
    {
        $supplier = $this->createVerifiedSupplier('PT Mitra GA');
        $employee = $this->createEmployee(true);

        $this->actingAs($this->ga)
            ->get(route('ga.dashboard'))
            ->assertOk()
            ->assertSee(route('ga.payment-vouchers.index'), false)
            ->assertSee(route('ga.payment-vouchers.create'), false)
            ->assertSee(route('exports.index'), false);

        // 1. Supplier standalone voucher -> DEPT_GA
        $this->actingAs($this->ga)
            ->postJson(route('ga.payment-vouchers.store'), [
                'payee_type' => PaymentVoucher::PAYEE_SUPPLIER,
                'payee_supplier_hash' => $supplier->hash,
                'voucher_date' => '2026-11-12',
                'payment_method' => PaymentVoucher::METHOD_BANK,
                'description' => 'Perawatan AC gedung pabrik',
                'dpp_amount' => '1500000.00',
                'supporting' => NativeFileFixtures::upload('nota-ac.pdf', 12),
            ])
            ->assertOk();

        $supplierVoucher = PaymentVoucher::where('payee_type', PaymentVoucher::PAYEE_SUPPLIER)->firstOrFail();
        $this->assertSame(PaymentVoucher::DEPT_GA, $supplierVoucher->source_department);

        // 2. Active Employee via GA Payment Voucher -> direct READY_TO_PAY + auto VC (DEPT_GA)
        $this->actingAs($this->ga)
            ->postJson(route('ga.payment-vouchers.store'), [
                'payee_type' => PaymentVoucher::PAYEE_EMPLOYEE,
                'payee_employee_id' => $employee->id,
                'claim_type' => GaClaim::TYPE_BUSINESS_TRAVEL,
                'voucher_date' => '2026-11-12',
                'description' => 'Perjalanan dinas GA ke Cikarang',
                'dpp_amount' => '750000.00',
                'supporting' => NativeFileFixtures::upload('bukti-dinas-ga.pdf', 15),
            ])
            ->assertOk();

        $claim = GaClaim::with('paymentVoucher')->firstOrFail();
        $this->assertSame(GaClaim::STATUS_READY_TO_PAY, $claim->status);
        $this->assertNotNull($claim->paymentVoucher);
        $this->assertSame(PaymentVoucher::DEPT_GA, $claim->paymentVoucher->source_department);

        // GA can view Tab 1 & Tab 2, open claim detail & claim voucher detail, and sees Nominative Export card
        $this->actingAs($this->ga)
            ->get(route('ga.payment-vouchers.index'))
            ->assertOk()
            ->assertSee($supplierVoucher->voucher_number);

        $this->actingAs($this->ga)
            ->get(route('ga.payment-vouchers.index', ['tab' => 'claims']))
            ->assertOk()
            ->assertSee($claim->claim_number)
            ->assertSee(route('ga.payment-vouchers.nominative-export'), false);

        $this->actingAs($this->ga)
            ->get(route('ga.payment-vouchers.show', $claim->paymentVoucher))
            ->assertOk()
            ->assertSee(route('ga.payment-vouchers.claims.show', $claim), false);

        $this->actingAs($this->ga)
            ->get(route('ga.payment-vouchers.claims.show', $claim))
            ->assertOk()
            ->assertSee($claim->claim_number);

        // Standalone void on claim-backed voucher remains forbidden for GA
        $this->actingAs($this->ga)
            ->post(route('ga.payment-vouchers.void', $claim->paymentVoucher), ['void_reason' => 'Not allowed'])
            ->assertForbidden();

        // GA remains forbidden from Finance-only claim verification & DRP routes
        $this->actingAs($this->ga)->get(route('finance.ga-claims.show', $claim))->assertForbidden();
        $this->actingAs($this->ga)->get(route('finance.drp.ga'))->assertForbidden();
    }

    public function test_role_and_hashid_security_boundaries_and_duplicate_prefill(): void
    {
        $this->actingAs($this->finance)->post(route('finance.payment-vouchers.store'), $this->manualBankPayload([
            'payee_name' => 'PT Duplicate Source',
            'reference_number' => 'MEMO/2026/10',
            'description' => 'Pembayaran awal yang akan diduplikasi',
            'dpp_amount' => '900000.00',
        ]));
        $voucher = PaymentVoucher::firstOrFail();

        foreach (['supplier', 'qc', 'accounting', 'employee'] as $role) {
            $actor = User::factory()->create([
                'role' => $role,
                'is_active' => true,
                'account_status' => User::ACCOUNT_STATUS_ACTIVE,
            ]);

            $this->actingAs($actor)->get(route('finance.payment-vouchers.index'))->assertForbidden();
            $this->actingAs($actor)->get(route('purchasing.payment-vouchers.index'))->assertForbidden();
            $this->actingAs($actor)->get(route('ga.payment-vouchers.index'))->assertForbidden();
            $this->actingAs($actor)->get(route('finance.payment-vouchers.show', $voucher))->assertForbidden();
            $this->actingAs($actor)->get(route('purchasing.payment-vouchers.print', $voucher))->assertForbidden();
            $this->actingAs($actor)->get(route('ga.payment-vouchers.print', $voucher))->assertForbidden();
        }

        // Role route-prefix isolation: GA cannot hit finance/purchasing prefix, and vice versa
        $this->actingAs($this->ga)->get(route('finance.payment-vouchers.index'))->assertForbidden();
        $this->actingAs($this->ga)->get(route('purchasing.payment-vouchers.index'))->assertForbidden();
        $this->actingAs($this->purchasing)->get(route('ga.payment-vouchers.index'))->assertForbidden();
        $this->actingAs($this->finance)->get(route('ga.payment-vouchers.index'))->assertForbidden();

        // Raw integer IDs rejected with 404 across all 3 prefixes
        $this->actingAs($this->finance)->get('/finance/payment-vouchers/'.$voucher->id)->assertNotFound();
        $this->actingAs($this->finance)->get('/finance/payment-vouchers/'.$voucher->id.'/print')->assertNotFound();
        $this->actingAs($this->purchasing)->get('/purchasing/payment-vouchers/'.$voucher->id)->assertNotFound();
        $this->actingAs($this->ga)->get('/ga/payment-vouchers/'.$voucher->id)->assertNotFound();

        $this->actingAs($this->admin)->get(route('finance.payment-vouchers.show', $voucher))->assertOk();
        $this->actingAs($this->admin)->get(route('ga.payment-vouchers.show', $voucher))->assertOk();

        // GA and Purchasing cannot duplicate a Finance voucher (SEC-123)
        $this->actingAs($this->purchasing)
            ->get(route('purchasing.payment-vouchers.create', ['duplicate_from' => $voucher->hash]))
            ->assertForbidden();

        $this->actingAs($this->ga)
            ->get(route('ga.payment-vouchers.create', ['duplicate_from' => $voucher->hash]))
            ->assertForbidden();

        // Finance and Admin can duplicate Finance vouchers
        $this->actingAs($this->finance)
            ->get(route('finance.payment-vouchers.create', ['duplicate_from' => $voucher->hash]))
            ->assertOk()
            ->assertSee('PT Duplicate Source')
            ->assertSee('MEMO/2026/10')
            ->assertDontSee($voucher->voucher_number);
    }

    public function test_rejected_upload_leaves_no_orphan_file_in_private_storage(): void
    {
        $invalid = UploadedFile::fake()->createWithContent('bad.pdf', 'not-a-pdf-payload');

        $this->actingAs($this->finance)
            ->postJson(route('finance.payment-vouchers.store'), $this->manualBankPayload([
                'payee_name' => 'PT Invalid File',
                'description' => 'Upload gagal inspeksi',
                'dpp_amount' => '100000.00',
                'supporting' => $invalid,
            ]))
            ->assertStatus(422)
            ->assertJsonValidationErrors('supporting');

        $this->assertSame(0, PaymentVoucher::count());
        $this->assertSame(0, PaymentVoucherDocument::count());
        $this->assertSame([], Storage::disk('private')->allFiles());
    }

    public function test_supporting_document_is_mandatory_for_non_advance_and_optional_for_advance_request(): void
    {
        $payload = $this->manualBankPayload();
        unset($payload['supporting']);

        // Manual payee without file (even with forged kept_document_ids) is rejected.
        $this->actingAs($this->finance)
            ->postJson(route('finance.payment-vouchers.store'), [
                ...$payload,
                'kept_document_ids' => ['d:999999'],
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('supporting');

        // Draft save stays allowed without files.
        $this->actingAs($this->finance)
            ->postJson(route('finance.payment-vouchers.store'), [
                ...$payload,
                'intent' => 'draft',
            ])
            ->assertOk();

        $headUser = User::factory()->create([
            'name' => 'Dept Head Purchasing',
            'role' => 'purchasing',
            'is_active' => true,
            'account_status' => User::ACCOUNT_STATUS_ACTIVE,
        ]);
        $dept = Department::create(['name' => 'Purchasing Ops', 'is_active' => true]);
        $headEmp = Employee::create([
            'user_id' => $headUser->id,
            'name' => 'Dept Head Purchasing',
            'department_id' => $dept->id,
            'department' => $dept->name,
            'bank_name' => 'BANK BCA',
            'account_number' => '7778889990',
            'account_holder_name' => 'Dept Head Purchasing',
            'is_active' => true,
        ]);
        $dept->update(['head_employee_id' => $headEmp->id]);

        $employee = Employee::create([
            'name' => 'Rina Kartika',
            'department_id' => $dept->id,
            'department' => $dept->name,
            'bank_name' => 'BANK MANDIRI',
            'account_number' => '1300099887766',
            'account_holder_name' => 'Rina Kartika',
            'is_active' => true,
        ]);

        // Non-advance employee claim still requires supporting document.
        $this->actingAs($this->finance)
            ->postJson(route('finance.payment-vouchers.store'), [
                'payee_type' => PaymentVoucher::PAYEE_EMPLOYEE,
                'payee_employee_id' => $employee->id,
                'claim_type' => GaClaim::TYPE_BUSINESS_TRAVEL,
                'voucher_date' => '2026-11-19',
                'description' => 'Perjalanan dinas tanpa lampiran',
                'dpp_amount' => '350000.00',
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('supporting');

        // Advance Payment request allows submission without supporting files.
        $this->actingAs($this->finance)
            ->postJson(route('finance.payment-vouchers.store'), [
                'payee_type' => PaymentVoucher::PAYEE_EMPLOYEE,
                'payee_employee_id' => $employee->id,
                'claim_type' => GaClaim::TYPE_ADVANCE_PAYMENT,
                'advance_category' => GaClaim::ADVANCE_PERSONAL,
                'voucher_date' => '2026-11-19',
                'description' => 'Uang muka operasional dinas luar kota',
                'dpp_amount' => '1000000.00',
            ])
            ->assertOk();

        // UPD Employee, UPD Sales, and Entertainment Sales also allow submission without supporting files,
        // and carry the open-advance warning into form options + post-submit flash across all claim types.
        $createResponse = $this->actingAs($this->finance)
            ->get(route('finance.payment-vouchers.create'))
            ->assertOk();
        $firstAdvanceNumber = GaClaim::firstOrFail()->claim_number;
        $this->assertStringContainsString($firstAdvanceNumber, $createResponse->getContent());

        $this->actingAs($this->finance)
            ->postJson(route('finance.payment-vouchers.store'), [
                'payee_type' => PaymentVoucher::PAYEE_EMPLOYEE,
                'payee_employee_id' => $employee->id,
                'claim_type' => GaClaim::TYPE_UPD_SALES,
                'voucher_date' => '2026-11-19',
                'upd_period' => '2026-11',
                'upd_items' => [[
                    'item_date' => '2026-11-19',
                    'claim_description' => 'TOL',
                    'destination' => 'Karawang',
                    'eligibility_code' => 'E',
                    'amount' => '95000.00',
                ]],
                'dpp_amount' => '95000.00',
            ])
            ->assertOk()
            ->assertSessionHas('warning');

        $this->actingAs($this->finance)
            ->postJson(route('finance.payment-vouchers.store'), [
                'payee_type' => PaymentVoucher::PAYEE_EMPLOYEE,
                'payee_employee_id' => $employee->id,
                'claim_type' => GaClaim::TYPE_ENTERTAINMENT_SALES,
                'voucher_date' => '2026-11-19',
                'entertainment_items' => [[
                    'given_on' => '2026-11-19',
                    'type' => 'dinner',
                    'venue_name' => 'RM Sederhana',
                    'venue_address' => 'Bekasi',
                    'amount' => '180000.00',
                    'total_person' => 2,
                    'relations' => [[
                        'name' => 'Budi',
                        'position' => 'Buyer',
                        'company' => 'PT Mitra',
                        'business_type' => 'Manufaktur',
                    ]],
                ]],
                'dpp_amount' => '180000.00',
            ])
            ->assertOk()
            ->assertSessionHas('warning');

        $this->assertSame(3, GaClaim::count());
        $this->assertSame(GaClaim::STATUS_PENDING_DEPT_HEAD, GaClaim::firstOrFail()->status);
    }

    public function test_relation_lookup_lists_active_local_suppliers_from_master_data(): void
    {
        $this->createVerifiedSupplier('PT Lokal Sejahtera');

        $rows = $this->actingAs($this->finance)
            ->getJson(route('finance.payment-vouchers.relations.search'))
            ->assertOk()
            ->json('data');

        $this->assertContains('PT Lokal Sejahtera', array_column($rows, 'label'));
        $row = collect($rows)->firstWhere('label', 'PT Lokal Sejahtera');
        $this->assertSame(['company' => 'PT Lokal Sejahtera'], $row['dataset']);
    }
}
