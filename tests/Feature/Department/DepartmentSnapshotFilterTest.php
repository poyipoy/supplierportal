<?php

namespace Tests\Feature\Department;

use App\Models\Department;
use App\Models\Employee;
use App\Models\GaClaim;
use App\Models\PaymentVoucher;
use App\Models\User;
use App\Services\Employee\DepartmentService;
use App\Services\Ga\GaAdvanceSettlementService;
use App\Services\Ga\GaClaimService;
use App\Services\Ga\GaVerificationService;
use App\Services\Payment\ManualPaymentVoucherService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\Support\NativeFileFixtures;
use Tests\TestCase;

class DepartmentSnapshotFilterTest extends TestCase
{
    use RefreshDatabase;

    private User $finance;

    private User $purchasing;

    private User $ga;

    private User $employeeUser;

    private Department $deptA;

    private Department $deptB;

    private Employee $employee;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('private');

        $this->finance = User::factory()->create(['role' => 'finance', 'is_active' => true, 'account_status' => User::ACCOUNT_STATUS_ACTIVE]);
        $this->purchasing = User::factory()->create(['role' => 'purchasing', 'is_active' => true, 'account_status' => User::ACCOUNT_STATUS_ACTIVE]);
        $this->ga = User::factory()->create(['role' => 'ga', 'is_active' => true, 'account_status' => User::ACCOUNT_STATUS_ACTIVE]);
        $this->employeeUser = User::factory()->create(['role' => 'employee', 'is_active' => true, 'account_status' => User::ACCOUNT_STATUS_ACTIVE]);

        $this->deptA = Department::create(['name' => 'Production', 'is_active' => true]);
        $this->deptB = Department::create(['name' => 'Sales', 'is_active' => true]);

        $this->employee = Employee::create([
            'user_id' => $this->employeeUser->id,
            'name' => 'Dewi Kartika',
            'department_id' => $this->deptA->id,
            'department' => $this->deptA->name,
            'bank_name' => 'BANK BCA',
            'account_number' => '5270123456',
            'account_holder_name' => 'Dewi Kartika',
            'is_active' => true,
        ]);
    }

    public function test_claim_and_voucher_department_snapshots_are_immutable_after_employee_moves(): void
    {
        $claimService = app(GaClaimService::class);
        $verification = app(GaVerificationService::class);
        $deptService = app(DepartmentService::class);

        // Submit claim while employee belongs to Dept A (non-auto-voucher type so we also test approval after move).
        $claimA = $claimService->submitClaim(
            $this->employeeUser,
            [
                'claim_type' => GaClaim::TYPE_REIMBURSE_CLAIM,
                'claim_date' => '2026-11-20',
                'amount' => '150000.00',
                'description' => 'Transport kunjungan gudang',
            ],
            ['supporting' => [NativeFileFixtures::upload('struk-tol.pdf', 16)]]
        );

        $this->assertSame($this->deptA->id, $claimA->department_id);
        $this->assertSame('Production', $claimA->resolvedDepartmentName());

        // Move employee from Dept A to Dept B BEFORE Finance verifies claimA.
        $deptService->moveEmployee($this->employee, $this->deptB, $this->finance);
        $this->employee->refresh();
        $this->assertSame($this->deptB->id, $this->employee->department_id);
        $this->assertSame('Sales', $this->employee->department);

        // Claim A snapshot MUST remain Dept A, and approving it snapshots Dept A on the issued voucher.
        $this->assertSame($this->deptA->id, $claimA->fresh()->department_id);

        $verifiedA = $verification->financeVerify($claimA->fresh(), $this->finance, true);
        $voucherA = $verifiedA->paymentVoucher()->firstOrFail();

        $this->assertSame($this->deptA->id, $verifiedA->department_id);
        $this->assertSame($this->deptA->id, $voucherA->payee_department_id);
        $this->assertSame('Production', $voucherA->payee_department_snapshot);

        // Submitting a new claim after the move captures Dept B.
        $claimB = $claimService->submitClaim(
            $this->employeeUser,
            [
                'claim_type' => GaClaim::TYPE_REIMBURSE_CLAIM,
                'claim_date' => '2026-11-22',
                'amount' => '200000.00',
                'description' => 'Transport ke klien',
            ],
            ['supporting' => [NativeFileFixtures::upload('struk-parkir.pdf', 16)]],
            directToDrp: false
        );
        $verifiedB = $verification->financeVerify($claimB, $this->finance, true);
        $voucherB = $verifiedB->paymentVoucher()->firstOrFail();

        $this->assertSame($this->deptB->id, $verifiedB->department_id);
        $this->assertSame($this->deptB->id, $voucherB->payee_department_id);
        $this->assertSame('Sales', $voucherB->payee_department_snapshot);

        // Historical claimA & voucherA remain locked to Dept A even after claimB exists.
        $this->assertSame($this->deptA->id, $claimA->fresh()->department_id);
        $this->assertSame($this->deptA->id, $voucherA->fresh()->payee_department_id);
        $this->assertSame('Production', $voucherA->fresh()->payee_department_snapshot);

        // Finance claim detail screen shows the snapshot department (Production), not current department (Sales).
        $this->actingAs($this->finance)
            ->get(route('finance.ga-claims.show', $claimA))
            ->assertOk()
            ->assertSee('Production')
            ->assertDontSee('Dewi Kartika · Sales');
    }

    public function test_advance_shortfall_claim_captures_department_snapshot_and_manual_voucher_keeps_null(): void
    {
        $headUser = User::factory()->create(['role' => 'employee', 'is_active' => true, 'account_status' => User::ACCOUNT_STATUS_ACTIVE]);
        $headEmployee = Employee::create([
            'user_id' => $headUser->id,
            'name' => 'Kepala Produksi',
            'department_id' => $this->deptA->id,
            'department' => $this->deptA->name,
            'bank_name' => 'BANK BCA',
            'account_number' => '5270123499',
            'account_holder_name' => 'Kepala Produksi',
            'is_active' => true,
        ]);
        $this->deptA->update(['head_employee_id' => $headEmployee->id]);

        $advance = app(GaClaimService::class)->submitClaim($this->employeeUser, [
            'claim_type' => GaClaim::TYPE_ADVANCE_PAYMENT,
            'advance_category' => GaClaim::ADVANCE_PERSONAL,
            'claim_date' => '2026-11-18',
            'amount' => '1000000.00',
            'description' => 'Uang muka operasional',
        ]);
        $this->assertSame($this->deptA->id, $advance->department_id);
        $this->assertSame($this->deptA->id, $advance->paymentVoucher->payee_department_id);

        $advance->forceFill(['status' => GaClaim::STATUS_PAID, 'paid_at' => now()])->save();

        // Move employee to Dept B before shortfall settlement is created.
        app(DepartmentService::class)->moveEmployee($this->employee, $this->deptB, $this->finance);
        $bankId = (int) $this->employee->activeBankAccounts()->value('id');

        $settlementService = app(GaAdvanceSettlementService::class);
        $settlementService->submit($this->employeeUser, $advance->fresh(), [
            'realization_amount' => '1250000.00',
            'shortfall_bank_account_id' => $bankId,
        ], ['settlement_receipt' => [NativeFileFixtures::upload('nota-realisasi.pdf', 16)]]);

        $verifiedSettlement = $settlementService->verify($this->finance, $advance->fresh(), true);
        $shortfall = $verifiedSettlement->shortfallClaim;

        $this->assertSame($this->deptB->id, $shortfall->department_id);
        $this->assertSame($this->deptB->id, $shortfall->paymentVoucher->payee_department_id);
        $this->assertSame('Sales', $shortfall->paymentVoucher->payee_department_snapshot);
        // Original advance stays snapshotted at Dept A.
        $this->assertSame($this->deptA->id, $advance->fresh()->department_id);

        // Standalone manual voucher (non-employee) records payee_department_id = null.
        $manualVoucher = app(ManualPaymentVoucherService::class)->issue($this->finance, [
            'voucher_date' => '2026-11-25',
            'payment_method' => PaymentVoucher::METHOD_BANK,
            'payee_type' => PaymentVoucher::PAYEE_MANUAL,
            'payee_name' => 'CV Mitra Mandiri',
            'bank_name' => 'BCA',
            'account_number' => '8889990001',
            'account_holder_name' => 'CV Mitra Mandiri',
            'description' => 'Biaya servis printer kantor',
            'dpp_amount' => '450000.00',
        ]);

        $this->assertNull($manualVoucher->payee_department_id);
    }

    public function test_claim_and_voucher_department_filters_use_hashids_and_preserve_source_department(): void
    {
        $claimService = app(GaClaimService::class);
        $verification = app(GaVerificationService::class);

        $claimA = $claimService->submitClaim(
            $this->finance,
            [
                'employee_id' => $this->employee->id,
                'claim_type' => GaClaim::TYPE_REIMBURSE_CLAIM,
                'claim_date' => '2026-11-20',
                'amount' => '120000.00',
                'description' => 'Klaim produksi A',
            ],
            ['supporting' => [NativeFileFixtures::upload('a.pdf', 16)]]
        );
        $voucherA = $verification->financeVerify($claimA, $this->finance, true)->paymentVoucher()->firstOrFail();

        // Move employee to Dept B and issue second claim + voucher (sourced from GA).
        app(DepartmentService::class)->moveEmployee($this->employee, $this->deptB, $this->finance);
        $claimB = $claimService->submitClaim(
            $this->ga,
            [
                'employee_id' => $this->employee->id,
                'claim_type' => GaClaim::TYPE_REIMBURSE_CLAIM,
                'claim_date' => '2026-11-21',
                'amount' => '180000.00',
                'description' => 'Klaim sales B',
            ],
            ['supporting' => [NativeFileFixtures::upload('b.pdf', 16)]],
            directToDrp: true
        );
        $voucherB = $claimB->paymentVoucher()->firstOrFail();

        // finance.ga-claims.index redirects preserving hashid department query parameter.
        $this->actingAs($this->finance)
            ->get(route('finance.ga-claims.index', ['department' => $this->deptA->hash]))
            ->assertRedirect(route('finance.payment-vouchers.index', ['tab' => 'claims', 'department' => $this->deptA->hash]));

        // Claims tab filter by deptA hash returns only claimA (even though employee is now in deptB).
        $this->actingAs($this->finance)
            ->get(route('finance.payment-vouchers.index', ['tab' => 'claims', 'department' => $this->deptA->hash]))
            ->assertOk()
            ->assertSee($claimA->claim_number)
            ->assertDontSee($claimB->claim_number);

        // Raw integer department param on claims tab returns 404.
        $this->actingAs($this->finance)
            ->get(route('finance.payment-vouchers.index', ['tab' => 'claims', 'department' => (string) $this->deptA->id]))
            ->assertNotFound();

        // Vouchers tab filter by payee_department hash returns only voucherA.
        $this->actingAs($this->finance)
            ->get(route('finance.payment-vouchers.index', ['payee_department' => $this->deptA->hash]))
            ->assertOk()
            ->assertSee($voucherA->voucher_number)
            ->assertDontSee($voucherB->voucher_number);

        // Vouchers tab source_department (?department=GA) continues to work independently of payee_department.
        $this->actingAs($this->finance)
            ->get(route('finance.payment-vouchers.index', ['department' => PaymentVoucher::DEPT_GA]))
            ->assertOk()
            ->assertSee($voucherB->voucher_number)
            ->assertDontSee($voucherA->voucher_number);

        // Combining source_department=GA and payee_department=deptA returns empty (voucherB is deptB, voucherA is FINANCE).
        $this->actingAs($this->finance)
            ->get(route('finance.payment-vouchers.index', [
                'department' => PaymentVoucher::DEPT_GA,
                'payee_department' => $this->deptA->hash,
            ]))
            ->assertOk()
            ->assertDontSee($voucherA->voucher_number)
            ->assertDontSee($voucherB->voucher_number);

        // Raw integer payee_department param on vouchers tab returns 404.
        $this->actingAs($this->finance)
            ->get(route('finance.payment-vouchers.index', ['payee_department' => (string) $this->deptA->id]))
            ->assertNotFound();

        // Array department / payee_department query params return 404 instead of 500.
        $this->actingAs($this->finance)
            ->get(route('finance.payment-vouchers.index', ['tab' => 'claims', 'department' => [$this->deptA->hash]]))
            ->assertNotFound();

        $this->actingAs($this->finance)
            ->get(route('finance.payment-vouchers.index', ['payee_department' => [$this->deptA->hash]]))
            ->assertNotFound();

        // Purchasing & GA voucher lists also honor payee_department hash filter.
        $this->actingAs($this->purchasing)
            ->get(route('purchasing.payment-vouchers.index', ['payee_department' => $this->deptB->hash]))
            ->assertOk()
            ->assertSee($voucherB->voucher_number)
            ->assertDontSee($voucherA->voucher_number);
    }
}
