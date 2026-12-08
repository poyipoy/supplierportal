<?php

namespace Tests\Feature;

use App\Enums\GaAdvanceSettlementStatus;
use App\Enums\GaClaimStatus;
use App\Models\Department;
use App\Models\Employee;
use App\Models\GaAdvanceSettlement;
use App\Models\GaClaim;
use App\Models\LocalInvoice;
use App\Models\LocalInvoicePayment;
use App\Models\LocalInvoiceVoucher;
use App\Models\PaymentBatch;
use App\Models\PaymentGroup;
use App\Models\PaymentItem;
use App\Models\PaymentVoucher;
use App\Models\Supplier;
use App\Models\SupplierBankAccount;
use App\Models\SupplierOverpaymentRefund;
use App\Models\SupplierRegistrationAccess;
use App\Models\SupplierRegistrationAttempt;
use App\Models\SupplierScope;
use App\Models\User;
use App\Support\BusinessTime;
use App\Support\Grid\TableViewRegistry;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class Wave2CPartBGridEndpointsTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $finance;

    private User $ga;

    private User $purchasing;

    private User $accounting;

    private User $employeeUserA;

    private User $employeeUserB;

    private User $qcUser;

    private User $deptHeadUser;

    private User $localSupplierA;

    private User $localSupplierB;

    private User $importSupplier;

    private Department $deptEngineering;

    private Department $deptLogistics;

    private Employee $employeeA;

    private Employee $employeeB;

    private Employee $qcEmployee;

    private Employee $deptHeadEmployee;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = User::factory()->create(['role' => 'admin', 'is_active' => true]);
        $this->finance = User::factory()->create(['role' => 'finance', 'is_active' => true]);
        $this->ga = User::factory()->create(['role' => 'ga', 'is_active' => true]);
        $this->purchasing = User::factory()->create(['role' => 'purchasing', 'is_active' => true]);
        $this->accounting = User::factory()->create(['role' => 'accounting', 'is_active' => true]);

        $this->deptEngineering = Department::create([
            'name' => 'Engineering',
            'dept_head_approval_mode' => Department::DEPT_HEAD_MODE_REQUIRED,
            'is_active' => true,
        ]);
        $this->deptLogistics = Department::create([
            'name' => 'Logistics',
            'dept_head_approval_mode' => Department::DEPT_HEAD_MODE_REQUIRED,
            'is_active' => true,
        ]);

        $this->employeeUserA = User::factory()->create(['role' => 'employee', 'is_active' => true, 'name' => 'Alice Employee']);
        $this->employeeA = Employee::create([
            'user_id' => $this->employeeUserA->id,
            'employee_code' => 'EMP-100%_A',
            'name' => 'Alice Employee 100%_Alpha',
            'department' => $this->deptEngineering->name,
            'department_id' => $this->deptEngineering->id,
            'bank_name' => 'BCA',
            'account_number' => '1111222233',
            'account_holder_name' => 'Alice Employee',
            'is_active' => true,
        ]);

        $this->employeeUserB = User::factory()->create(['role' => 'employee', 'is_active' => true, 'name' => 'Bob Employee']);
        $this->employeeB = Employee::create([
            'user_id' => $this->employeeUserB->id,
            'employee_code' => 'EMP-1000-B',
            'name' => 'Bob Employee Other',
            'department' => $this->deptLogistics->name,
            'department_id' => $this->deptLogistics->id,
            'bank_name' => 'Mandiri',
            'account_number' => '4444555566',
            'account_holder_name' => 'Bob Employee',
            'is_active' => true,
        ]);

        $this->qcUser = User::factory()->create(['role' => 'qc', 'is_active' => true, 'name' => 'Clara QC']);
        $this->qcEmployee = Employee::create([
            'user_id' => $this->qcUser->id,
            'employee_code' => 'EMP-QC-01',
            'name' => 'Clara QC Inspector',
            'department' => $this->deptEngineering->name,
            'department_id' => $this->deptEngineering->id,
            'bank_name' => 'BNI',
            'account_number' => '7777888899',
            'account_holder_name' => 'Clara QC',
            'is_active' => true,
        ]);

        $this->deptHeadUser = User::factory()->create(['role' => 'employee', 'is_active' => true, 'name' => 'Hendra DeptHead']);
        $this->deptHeadEmployee = Employee::create([
            'user_id' => $this->deptHeadUser->id,
            'employee_code' => 'EMP-HEAD-01',
            'name' => 'Hendra DeptHead',
            'department' => $this->deptEngineering->name,
            'department_id' => $this->deptEngineering->id,
            'bank_name' => 'BCA',
            'account_number' => '9999000011',
            'account_holder_name' => 'Hendra DeptHead',
            'is_active' => true,
        ]);
        $this->deptEngineering->update(['head_employee_id' => $this->deptHeadEmployee->id]);

        $this->localSupplierA = User::factory()->create(['role' => 'supplier', 'is_active' => true, 'name' => 'Local Alpha']);
        SupplierScope::where('supplier_id', $this->localSupplierA->id)->delete();
        SupplierScope::create(['supplier_id' => $this->localSupplierA->id, 'scope' => 'local']);
        Supplier::create([
            'user_id' => $this->localSupplierA->id,
            'company_name' => 'PT Lokal 100%_Alpha',
            'vendor_category' => 'Barang',
            'is_pkp' => true,
            'payment_term_days' => 45,
        ]);
        SupplierBankAccount::create([
            'supplier_id' => $this->localSupplierA->id,
            'bank_name' => 'BCA',
            'account_number' => '1234567890',
            'account_holder_name' => 'PT Lokal Alpha',
            'status' => SupplierBankAccount::STATUS_VERIFIED,
            'activated_at' => now(),
        ]);

        $this->localSupplierB = User::factory()->create(['role' => 'supplier', 'is_active' => true, 'name' => 'Local Beta']);
        SupplierScope::where('supplier_id', $this->localSupplierB->id)->delete();
        SupplierScope::create(['supplier_id' => $this->localSupplierB->id, 'scope' => 'local']);
        Supplier::create([
            'user_id' => $this->localSupplierB->id,
            'company_name' => 'CV Lokal 1000 Beta',
            'vendor_category' => 'Jasa',
            'is_pkp' => false,
            'payment_term_days' => 30,
        ]);

        $this->importSupplier = User::factory()->create(['role' => 'supplier', 'is_active' => true, 'name' => 'Import Gamma']);
        SupplierScope::where('supplier_id', $this->importSupplier->id)->delete();
        SupplierScope::create(['supplier_id' => $this->importSupplier->id, 'scope' => 'import']);
        Supplier::create(['user_id' => $this->importSupplier->id, 'company_name' => 'Import Gamma Corp']);
    }

    public function test_all_pr11b_grid_endpoints_enforce_auth_rbac_scope_and_no_store_headers(): void
    {
        $allUrls = [
            route('finance.ga-claims.grid-data'),
            route('finance.ga-claims.advances.grid-data'),
            route('dept-head.approvals.grid-data'),
            route('ga.approvals.grid-data'),
            route('employee.claims.grid-data'),
            route('qc.claims.grid-data'),
            route('ga.employees.grid-data'),
            route('finance.employees.grid-data'),
            route('finance.overpayments.grid-data'),
            route('finance.vendor-master.grid-data'),
            route('supplier-registrations.grid-data'),
        ];

        // 1. Unauthenticated -> 401
        foreach ($allUrls as $url) {
            $this->getJson($url)->assertUnauthorized();
        }

        // 2. Finance-only endpoints (finance + admin)
        $financeOnly = [
            route('finance.ga-claims.grid-data'),
            route('finance.ga-claims.advances.grid-data'),
            route('finance.employees.grid-data'),
            route('finance.overpayments.grid-data'),
            route('finance.vendor-master.grid-data'),
        ];
        foreach ($financeOnly as $url) {
            $this->actingAs($this->ga)->getJson($url)->assertForbidden();
            $this->actingAs($this->purchasing)->getJson($url)->assertForbidden();
            $this->actingAs($this->employeeUserA)->getJson($url)->assertForbidden();
            $this->actingAs($this->localSupplierA)->getJson($url)->assertForbidden();

            $this->assertNoStoreHeader($this->actingAs($this->finance)->getJson($url)->assertOk()->headers->get('Cache-Control'));
            $this->assertNoStoreHeader($this->actingAs($this->admin)->getJson($url)->assertOk()->headers->get('Cache-Control'));
        }

        // 3. GA-only endpoints (ga + admin)
        $gaOnly = [
            route('ga.approvals.grid-data'),
            route('ga.employees.grid-data'),
        ];
        foreach ($gaOnly as $url) {
            $this->actingAs($this->finance)->getJson($url)->assertForbidden();
            $this->actingAs($this->purchasing)->getJson($url)->assertForbidden();
            $this->actingAs($this->employeeUserA)->getJson($url)->assertForbidden();

            $this->assertNoStoreHeader($this->actingAs($this->ga)->getJson($url)->assertOk()->headers->get('Cache-Control'));
            $this->assertNoStoreHeader($this->actingAs($this->admin)->getJson($url)->assertOk()->headers->get('Cache-Control'));
        }

        // 4. Dept Head Approvals (only active department head or admin; non-head employee/supplier forbidden)
        $deptHeadUrl = route('dept-head.approvals.grid-data');
        $this->actingAs($this->localSupplierA)->getJson($deptHeadUrl)->assertForbidden();
        $this->actingAs($this->employeeUserA)->getJson($deptHeadUrl)->assertForbidden();
        $this->assertNoStoreHeader($this->actingAs($this->deptHeadUser)->getJson($deptHeadUrl)->assertOk()->headers->get('Cache-Control'));
        $this->assertNoStoreHeader($this->actingAs($this->admin)->getJson($deptHeadUrl)->assertOk()->headers->get('Cache-Control'));

        // 5. Self-service claims (employee vs qc strict route separation)
        $empUrl = route('employee.claims.grid-data');
        $this->actingAs($this->qcUser)->getJson($empUrl)->assertForbidden();
        $this->actingAs($this->finance)->getJson($empUrl)->assertForbidden();
        $this->actingAs($this->localSupplierA)->getJson($empUrl)->assertForbidden();
        $this->assertNoStoreHeader($this->actingAs($this->employeeUserA)->getJson($empUrl)->assertOk()->headers->get('Cache-Control'));

        $qcUrl = route('qc.claims.grid-data');
        $this->actingAs($this->employeeUserA)->getJson($qcUrl)->assertForbidden();
        $this->actingAs($this->finance)->getJson($qcUrl)->assertForbidden();
        $this->assertNoStoreHeader($this->actingAs($this->qcUser)->getJson($qcUrl)->assertOk()->headers->get('Cache-Control'));

        // 6. Supplier Registrations (admin, finance, purchasing)
        $regUrl = route('supplier-registrations.grid-data');
        $this->actingAs($this->ga)->getJson($regUrl)->assertForbidden();
        $this->actingAs($this->employeeUserA)->getJson($regUrl)->assertForbidden();
        $this->actingAs($this->localSupplierA)->getJson($regUrl)->assertForbidden();
        $this->assertNoStoreHeader($this->actingAs($this->finance)->getJson($regUrl)->assertOk()->headers->get('Cache-Control'));
        $this->assertNoStoreHeader($this->actingAs($this->purchasing)->getJson($regUrl)->assertOk()->headers->get('Cache-Control'));
        $this->assertNoStoreHeader($this->actingAs($this->admin)->getJson($regUrl)->assertOk()->headers->get('Cache-Control'));
    }

    public function test_finance_ga_claims_and_advances_grids_enforce_hashids_escape_like_multisort_and_bcmath_totals(): void
    {
        $claimA = GaClaim::create([
            'claim_number' => 'CLM-100%_ALPHA',
            'employee_id' => $this->employeeA->id,
            'department_id' => $this->deptEngineering->id,
            'claim_type' => GaClaim::TYPE_REIMBURSE_CLAIM,
            'claim_date' => '2026-10-05',
            'amount' => '1250000.25',
            'description' => 'Claim alpha reimburse',
            'status' => GaClaimStatus::SUBMITTED->value,
            'submitted_by' => $this->ga->id,
            'submitted_at' => now()->subHours(2),
        ]);
        GaClaim::create([
            'claim_number' => 'CLM-1000-BETA',
            'employee_id' => $this->employeeB->id,
            'department_id' => $this->deptLogistics->id,
            'claim_type' => GaClaim::TYPE_REIMBURSE_CLAIM,
            'claim_date' => '2026-10-06',
            'amount' => '750000.50',
            'description' => 'Claim beta reimburse',
            'status' => GaClaimStatus::SUBMITTED->value,
            'submitted_by' => $this->ga->id,
            'submitted_at' => now()->subHour(),
        ]);

        // Raw numeric department / employee_id rejected with 404
        $this->actingAs($this->finance)
            ->getJson(route('finance.ga-claims.grid-data', ['department' => (string) $this->deptEngineering->id]))
            ->assertNotFound();
        $this->actingAs($this->finance)
            ->getJson(route('finance.ga-claims.grid-data', ['employee_id' => (string) $this->employeeA->id]))
            ->assertNotFound();

        // Full dataset BCMath totals + multi-sort max:3
        $allRes = $this->actingAs($this->finance)
            ->getJson(route('finance.ga-claims.grid-data', [
                'sort' => [
                    ['col' => 'claim_date', 'dir' => 'desc'],
                    ['col' => 'amount', 'dir' => 'desc'],
                    ['col' => 'claim_number', 'dir' => 'asc'],
                    ['col' => 'status', 'dir' => 'asc'],
                ],
            ]))
            ->assertOk();
        $this->assertCount(2, $allRes->json('data'));
        $this->assertSame('2000000.75', $allRes->json('totals.amount.raw'));
        $this->assertCount(3, $allRes->json('meta.sort'));
        $this->assertZeroRawHtml($allRes->json('data'));

        // ESCAPE '!' literal % and _ matching via QBE
        $escaped = $this->actingAs($this->finance)
            ->getJson(route('finance.ga-claims.grid-data', [
                'department' => $this->deptEngineering->hash,
                'filters' => [
                    'claim_number' => ['op' => 'contains', 'val' => '100%_ALPHA'],
                ],
            ]))
            ->assertOk();
        $this->assertCount(1, $escaped->json('data'));
        $this->assertSame($claimA->getRouteKey(), $escaped->json('data.0.id'));
        $this->assertSame('1250000.25', $escaped->json('totals.amount.raw'));

        // Advance Monitoring Grid: disbursed advances with settlement BCMath totals + hashid + ESCAPE '!'
        $advA = GaClaim::create([
            'claim_number' => 'ADV-100%_ONE',
            'employee_id' => $this->employeeA->id,
            'department_id' => $this->deptEngineering->id,
            'claim_type' => GaClaim::TYPE_ADVANCE_PAYMENT,
            'advance_category' => GaClaim::ADVANCE_PERSONAL,
            'claim_date' => '2026-10-01',
            'amount' => '3000000.25',
            'description' => 'Business trip advance',
            'status' => GaClaimStatus::PAID->value,
            'submitted_by' => $this->employeeUserA->id,
            'submitted_at' => now()->subDays(5),
            'paid_at' => now()->subDays(3),
        ]);
        GaAdvanceSettlement::create([
            'advance_claim_id' => $advA->id,
            'status' => GaAdvanceSettlementStatus::SUBMITTED->value,
            'outcome' => GaAdvanceSettlement::OUTCOME_REFUND,
            'advance_amount' => '3000000.25',
            'realization_amount' => '2500000.10',
            'difference_amount' => '500000.15',
            'refund_transfer_date' => '2026-10-04',
            'submitted_by' => $this->employeeUserA->id,
            'submitted_at' => now()->subDay(),
        ]);

        $advB = GaClaim::create([
            'claim_number' => 'ADV-1000-TWO',
            'employee_id' => $this->employeeB->id,
            'department_id' => $this->deptLogistics->id,
            'claim_type' => GaClaim::TYPE_ADVANCE_PAYMENT,
            'advance_category' => GaClaim::ADVANCE_ENTERTAINMENT,
            'claim_date' => '2026-10-02',
            'amount' => '1500000.50',
            'description' => 'Operational advance',
            'status' => GaClaimStatus::PAID->value,
            'submitted_by' => $this->employeeUserB->id,
            'submitted_at' => now()->subDays(4),
            'paid_at' => now()->subDays(2),
        ]);
        PaymentVoucher::create([
            'voucher_number' => 'PV-ADV-002',
            'voucher_date' => '2026-10-03',
            'source_department' => PaymentVoucher::DEPT_FINANCE,
            'status' => PaymentVoucher::STATUS_FINAL,
            'payment_method' => PaymentVoucher::METHOD_KAS,
            'payee_type' => PaymentVoucher::PAYEE_EMPLOYEE,
            'employee_id' => $this->employeeB->id,
            'ga_claim_id' => $advB->id,
            'payee_department_id' => $this->deptLogistics->id,
            'payee_name_snapshot' => $this->employeeB->name,
            'description' => 'Kas advance disbursement',
            'dpp_amount' => '1500000.50',
            'ppn_amount' => '0.00',
            'pph_amount' => '0.00',
            'bank_fee' => '0.00',
            'net_amount' => '1500000.50',
            'terbilang_snapshot' => 'satu juta lima ratus ribu',
            'created_by' => $this->finance->id,
            'issued_at' => now()->subDays(2),
        ]);

        // Raw numeric department rejected with 404
        $this->actingAs($this->finance)
            ->getJson(route('finance.ga-claims.advances.grid-data', ['department' => (string) $this->deptEngineering->id]))
            ->assertNotFound();

        $advAll = $this->actingAs($this->finance)
            ->getJson(route('finance.ga-claims.advances.grid-data', ['queue' => 'all']))
            ->assertOk();
        $this->assertCount(2, $advAll->json('data'));
        $this->assertSame('4500000.75', $advAll->json('totals.amount.raw'));
        $this->assertSame('2500000.10', $advAll->json('totals.realization_amount.raw'));
        $this->assertZeroRawHtml($advAll->json('data'));

        // ESCAPE '!' literal % and _ on advance search
        $advEsc = $this->actingAs($this->finance)
            ->getJson(route('finance.ga-claims.advances.grid-data', ['queue' => 'all', 'q' => '100%_ONE']))
            ->assertOk();
        $this->assertCount(1, $advEsc->json('data'));
        $this->assertSame($advA->getRouteKey(), $advEsc->json('data.0.id'));
    }

    public function test_dept_head_and_ga_approvals_enforce_scope_business_time_alignment_and_escape_like(): void
    {
        // 2026-10-05 18:30:00 UTC === 2026-10-06 01:30:00 WIB (Asia/Jakarta, UTC+7)
        $lateUtc = Carbon::create(2026, 10, 5, 18, 30, 0, 'UTC');

        $engClaim = GaClaim::create([
            'claim_number' => 'DH-100%_ENG',
            'employee_id' => $this->employeeA->id,
            'department_id' => $this->deptEngineering->id,
            'claim_type' => GaClaim::TYPE_REIMBURSE_CLAIM,
            'claim_date' => '2026-10-06',
            'amount' => '850000.50',
            'description' => 'Dept head engineering claim',
            'status' => GaClaimStatus::PENDING_DEPT_HEAD->value,
            'submitted_by' => $this->employeeUserA->id,
            'submitted_at' => $lateUtc,
        ]);
        // Claim in another department must NOT leak to Engineering dept head
        GaClaim::create([
            'claim_number' => 'DH-1000-LOG',
            'employee_id' => $this->employeeB->id,
            'department_id' => $this->deptLogistics->id,
            'claim_type' => GaClaim::TYPE_REIMBURSE_CLAIM,
            'claim_date' => '2026-10-06',
            'amount' => '450000.00',
            'description' => 'Other department secret claim',
            'status' => GaClaimStatus::PENDING_DEPT_HEAD->value,
            'submitted_by' => $this->employeeUserB->id,
            'submitted_at' => $lateUtc,
        ]);

        // Raw numeric department rejected with 404 on dept-head.approvals.grid-data
        $this->actingAs($this->deptHeadUser)
            ->getJson(route('dept-head.approvals.grid-data', ['department' => (string) $this->deptEngineering->id]))
            ->assertNotFound();

        // Dept Head sees ONLY Engineering claim, aligned to BusinessTime WIB date 2026-10-06
        $dhMatch = $this->actingAs($this->deptHeadUser)
            ->getJson(route('dept-head.approvals.grid-data', [
                'tab' => 'pending',
                'department' => $this->deptEngineering->hash,
                'filters' => [
                    'activity_at' => ['op' => 'eq', 'val' => '2026-10-06'],
                    'claim_number' => ['op' => 'contains', 'val' => '100%_ENG'],
                ],
            ]))
            ->assertOk();
        $this->assertCount(1, $dhMatch->json('data'));
        $this->assertSame($engClaim->getRouteKey(), $dhMatch->json('data.0.id'));
        $this->assertSame('850000.50', $dhMatch->json('totals.amount.raw'));
        $this->assertZeroRawHtml($dhMatch->json('data'));

        // Filtering by UTC date 2026-10-05 must NOT match because WIB business date is 2026-10-06
        $dhWrongDate = $this->actingAs($this->deptHeadUser)
            ->getJson(route('dept-head.approvals.grid-data', [
                'tab' => 'pending',
                'filters' => ['activity_at' => ['op' => 'eq', 'val' => '2026-10-05']],
            ]))
            ->assertOk();
        $this->assertCount(0, $dhWrongDate->json('data'));

        // GA Approval pending queue with BusinessTime alignment + ESCAPE '!' + BCMath totals
        $gaClaim = GaClaim::create([
            'claim_number' => 'GA-100%_PEND',
            'employee_id' => $this->employeeA->id,
            'department_id' => $this->deptEngineering->id,
            'claim_type' => GaClaim::TYPE_BUSINESS_TRAVEL,
            'claim_date' => '2026-10-06',
            'amount' => '1125000.75',
            'description' => 'Pending GA review',
            'status' => GaClaimStatus::PENDING_GA->value,
            'submitted_by' => $this->employeeUserA->id,
            'submitted_at' => $lateUtc,
        ]);

        $gaRes = $this->actingAs($this->ga)
            ->getJson(route('ga.approvals.grid-data', [
                'tab' => 'pending',
                'type' => GaClaim::TYPE_BUSINESS_TRAVEL,
                'filters' => [
                    'activity_at' => ['op' => 'eq', 'val' => '2026-10-06'],
                    'claim_number' => ['op' => 'contains', 'val' => '100%_PEND'],
                ],
            ]))
            ->assertOk();
        $this->assertCount(1, $gaRes->json('data'));
        $this->assertSame($gaClaim->getRouteKey(), $gaRes->json('data.0.id'));
        $this->assertSame('1125000.75', $gaRes->json('totals.amount.raw'));
        $this->assertZeroRawHtml($gaRes->json('data'));

        $gaWrongDate = $this->actingAs($this->ga)
            ->getJson(route('ga.approvals.grid-data', [
                'tab' => 'pending',
                'filters' => ['activity_at' => ['op' => 'eq', 'val' => '2026-10-05']],
            ]))
            ->assertOk();
        $this->assertCount(0, $gaWrongDate->json('data'));
    }

    public function test_self_service_claims_enforce_strict_owner_isolation_across_employee_and_qc(): void
    {
        $claimA = GaClaim::create([
            'claim_number' => 'SELF-100%_ALICE',
            'employee_id' => $this->employeeA->id,
            'department_id' => $this->deptEngineering->id,
            'claim_type' => GaClaim::TYPE_REIMBURSE_CLAIM,
            'claim_date' => '2026-10-07',
            'amount' => '320000.25',
            'description' => 'Alice personal claim',
            'status' => GaClaimStatus::PENDING_GA->value,
            'submitted_by' => $this->employeeUserA->id,
            'submitted_at' => now(),
        ]);
        GaClaim::create([
            'claim_number' => 'SELF-SECRET-BOB',
            'employee_id' => $this->employeeB->id,
            'department_id' => $this->deptLogistics->id,
            'claim_type' => GaClaim::TYPE_REIMBURSE_CLAIM,
            'claim_date' => '2026-10-07',
            'amount' => '999999.00',
            'description' => 'Bob confidential claim',
            'status' => GaClaimStatus::PENDING_GA->value,
            'submitted_by' => $this->employeeUserB->id,
            'submitted_at' => now(),
        ]);
        $claimQc = GaClaim::create([
            'claim_number' => 'SELF-QC-CLARA',
            'employee_id' => $this->qcEmployee->id,
            'department_id' => $this->deptEngineering->id,
            'claim_type' => GaClaim::TYPE_REIMBURSE_CLAIM,
            'claim_date' => '2026-10-07',
            'amount' => '410000.50',
            'description' => 'Clara QC claim',
            'status' => GaClaimStatus::SUBMITTED->value,
            'submitted_by' => $this->qcUser->id,
            'submitted_at' => now(),
        ]);

        // Alice sees ONLY her own claim
        $aliceRes = $this->actingAs($this->employeeUserA)
            ->getJson(route('employee.claims.grid-data'))
            ->assertOk();
        $this->assertCount(1, $aliceRes->json('data'));
        $this->assertSame($claimA->getRouteKey(), $aliceRes->json('data.0.id'));
        $this->assertSame('320000.25', $aliceRes->json('totals.amount.raw'));
        $this->assertZeroRawHtml($aliceRes->json('data'));

        // Alice attempting to search Bob's claim number via QBE OR search MUST return 0 rows
        $aliceTamperQbe = $this->actingAs($this->employeeUserA)
            ->getJson(route('employee.claims.grid-data', [
                'filters' => ['claim_number' => ['op' => 'contains', 'val' => 'SELF-SECRET-BOB']],
            ]))
            ->assertOk();
        $this->assertCount(0, $aliceTamperQbe->json('data'));

        $aliceTamperSearch = $this->actingAs($this->employeeUserA)
            ->getJson(route('employee.claims.grid-data', ['q' => 'SELF-SECRET-BOB']))
            ->assertOk();
        $this->assertCount(0, $aliceTamperSearch->json('data'));

        // Clara (QC) sees ONLY her own claim via qc.claims.grid-data
        $qcRes = $this->actingAs($this->qcUser)
            ->getJson(route('qc.claims.grid-data'))
            ->assertOk();
        $this->assertCount(1, $qcRes->json('data'));
        $this->assertSame($claimQc->getRouteKey(), $qcRes->json('data.0.id'));
        $this->assertSame('410000.50', $qcRes->json('totals.amount.raw'));
        $this->assertZeroRawHtml($qcRes->json('data'));
    }

    public function test_employees_overpayments_vendors_and_supplier_registrations_enforce_invariants(): void
    {
        // 1. GA / Finance Employees: ESCAPE '!' + hashid department + zero raw integer ID in meta
        $this->actingAs($this->ga)
            ->getJson(route('ga.employees.grid-data', ['department' => (string) $this->deptEngineering->id]))
            ->assertNotFound();

        $empRes = $this->actingAs($this->ga)
            ->getJson(route('ga.employees.grid-data', [
                'department' => $this->deptEngineering->hash,
                'q' => '100%_A',
            ]))
            ->assertOk();
        $this->assertCount(1, $empRes->json('data'));
        $this->assertSame($this->employeeA->getRouteKey(), $empRes->json('data.0.id'));
        $this->assertArrayNotHasKey('employee_id', $empRes->json('data.0.meta') ?? []);
        $this->assertZeroRawHtml($empRes->json('data'));

        // Finance prefix returns /finance/employees/ URLs, never /ga/employees/
        $finEmpRes = $this->actingAs($this->finance)
            ->getJson(route('finance.employees.grid-data', ['q' => '100%_A']))
            ->assertOk();
        $this->assertCount(1, $finEmpRes->json('data'));
        $this->assertStringContainsString('/finance/employees/', (string) $finEmpRes->json('data.0.meta.edit_payload.update_url'));
        $this->assertStringContainsString('/finance/employees/', (string) $finEmpRes->json('data.0.meta.toggle_payload.toggle_url'));
        $this->assertStringNotContainsString('/ga/employees/', json_encode($finEmpRes->json('data.0')) ?: '');

        // 2. Finance Overpayments: Hashid supplier_id + BusinessTime UTC alignment + BCMath totals + ESCAPE '!'
        $lateUtc = Carbon::create(2026, 10, 5, 18, 30, 0, 'UTC'); // 2026-10-06 01:30 WIB
        $invA = LocalInvoice::create([
            'submission_number' => 'SUB-OP-01',
            'supplier_id' => $this->localSupplierA->id,
            'invoice_number' => 'INV-100%_OVER',
            'invoice_date' => '2026-10-01',
            'po_source' => 'manual',
            'po_number' => 'PO-OVER-01',
            'currency' => 'IDR',
            'invoice_amount' => '1000000.00',
            'tax_amount' => '0.00',
            'status' => LocalInvoice::STATUS_PAID,
            'submitted_at' => $lateUtc,
        ]);
        $invB = LocalInvoice::create([
            'submission_number' => 'SUB-OP-02',
            'supplier_id' => $this->localSupplierB->id,
            'invoice_number' => 'INV-1000-OVER',
            'invoice_date' => '2026-10-02',
            'po_source' => 'manual',
            'po_number' => 'PO-OVER-02',
            'currency' => 'IDR',
            'invoice_amount' => '2000000.00',
            'tax_amount' => '0.00',
            'status' => LocalInvoice::STATUS_PAID,
            'submitted_at' => $lateUtc,
        ]);
        $batch = PaymentBatch::create([
            'batch_number' => 'DRP-OVP-01',
            'batch_type' => PaymentBatch::TYPE_SUPPLIER,
            'status' => PaymentBatch::STATUS_PAID,
            'total_subtotal' => '3000000.00',
            'total_bank_fee' => '0.00',
            'total_net_amount' => '3000000.00',
            'created_by' => $this->finance->id,
        ]);
        $groupA = PaymentGroup::create([
            'payment_batch_id' => $batch->id,
            'payee_type' => 'supplier',
            'payee_id' => $this->localSupplierA->id,
            'payee_name' => 'PT Lokal 100%_Alpha',
            'bank_name' => 'BCA',
            'account_number' => '1234567890',
            'account_holder_name' => 'PT Lokal Alpha',
            'subtotal_amount' => '1000000.00',
            'bank_fee' => '0.00',
            'net_payment_amount' => '1000000.00',
            'status' => PaymentGroup::STATUS_PAID,
        ]);
        $itemA = PaymentItem::create([
            'payment_group_id' => $groupA->id,
            'payable_type' => LocalInvoice::class,
            'payable_id' => $invA->id,
            'amount' => '1000000.00',
            'status' => PaymentItem::STATUS_ACTIVE,
        ]);
        $voucherA = LocalInvoiceVoucher::create([
            'local_invoice_id' => $invA->id,
            'payment_batch_id' => $batch->id,
            'payment_group_id' => $groupA->id,
            'payment_item_id' => $itemA->id,
            'voucher_number' => 'PV-OVP-01',
            'voucher_date' => '2026-10-05',
            'payment_method' => LocalInvoiceVoucher::METHOD_BANK,
            'status' => LocalInvoiceVoucher::STATUS_FINAL,
            'supplier_name_snapshot' => 'PT Lokal 100%_Alpha',
            'bank_name_snapshot' => 'BCA',
            'bank_account_snapshot' => '1234567890',
            'bank_account_holder_snapshot' => 'PT Lokal Alpha',
            'invoice_number_snapshot' => $invA->invoice_number,
            'po_number_snapshot' => 'PO-OVER-01',
            'gr_references_snapshot' => 'GR-OVER-01',
            'dpp_snapshot' => '1000000.00',
            'ppn_snapshot' => '0.00',
            'pph_snapshot' => '0.00',
            'net_payable_snapshot' => '1000000.00',
            'amount' => '1000000.00',
            'terbilang_snapshot' => 'satu juta rupiah',
            'finalized_by' => $this->finance->id,
            'finalized_at' => $lateUtc,
        ]);
        $payA = LocalInvoicePayment::create([
            'local_invoice_id' => $invA->id,
            'local_invoice_voucher_id' => $voucherA->id,
            'payment_item_id' => $itemA->id,
            'expected_amount' => '1000000.00',
            'actual_paid_total' => '1125000.25',
            'status' => LocalInvoicePayment::STATUS_FINALIZED,
            'created_by' => $this->finance->id,
            'updated_by' => $this->finance->id,
        ]);
        $ovpA = SupplierOverpaymentRefund::create([
            'local_invoice_payment_id' => $payA->id,
            'local_invoice_id' => $invA->id,
            'supplier_id' => $this->localSupplierA->id,
            'overpayment_amount' => '125000.25',
            'status' => SupplierOverpaymentRefund::STATUS_OPEN,
            'created_by' => $this->finance->id,
            'created_at' => $lateUtc,
            'updated_at' => $lateUtc,
        ]);

        $groupB = PaymentGroup::create([
            'payment_batch_id' => $batch->id,
            'payee_type' => 'supplier',
            'payee_id' => $this->localSupplierB->id,
            'payee_name' => 'CV Lokal 1000 Beta',
            'bank_name' => 'Mandiri',
            'account_number' => '0987654321',
            'account_holder_name' => 'CV Lokal Beta',
            'subtotal_amount' => '2000000.00',
            'bank_fee' => '0.00',
            'net_payment_amount' => '2000000.00',
            'status' => PaymentGroup::STATUS_PAID,
        ]);
        $itemB = PaymentItem::create([
            'payment_group_id' => $groupB->id,
            'payable_type' => LocalInvoice::class,
            'payable_id' => $invB->id,
            'amount' => '2000000.00',
            'status' => PaymentItem::STATUS_ACTIVE,
        ]);
        $voucherB = LocalInvoiceVoucher::create([
            'local_invoice_id' => $invB->id,
            'payment_batch_id' => $batch->id,
            'payment_group_id' => $groupB->id,
            'payment_item_id' => $itemB->id,
            'voucher_number' => 'PV-OVP-02',
            'voucher_date' => '2026-10-05',
            'payment_method' => LocalInvoiceVoucher::METHOD_BANK,
            'status' => LocalInvoiceVoucher::STATUS_FINAL,
            'supplier_name_snapshot' => 'CV Lokal 1000 Beta',
            'bank_name_snapshot' => 'Mandiri',
            'bank_account_snapshot' => '0987654321',
            'bank_account_holder_snapshot' => 'CV Lokal Beta',
            'invoice_number_snapshot' => $invB->invoice_number,
            'po_number_snapshot' => 'PO-OVER-02',
            'gr_references_snapshot' => 'GR-OVER-02',
            'dpp_snapshot' => '2000000.00',
            'ppn_snapshot' => '0.00',
            'pph_snapshot' => '0.00',
            'net_payable_snapshot' => '2000000.00',
            'amount' => '2000000.00',
            'terbilang_snapshot' => 'dua juta rupiah',
            'finalized_by' => $this->finance->id,
            'finalized_at' => $lateUtc,
        ]);
        $payB = LocalInvoicePayment::create([
            'local_invoice_id' => $invB->id,
            'local_invoice_voucher_id' => $voucherB->id,
            'payment_item_id' => $itemB->id,
            'expected_amount' => '2000000.00',
            'actual_paid_total' => '2050000.50',
            'status' => LocalInvoicePayment::STATUS_FINALIZED,
            'created_by' => $this->finance->id,
            'updated_by' => $this->finance->id,
        ]);
        SupplierOverpaymentRefund::create([
            'local_invoice_payment_id' => $payB->id,
            'local_invoice_id' => $invB->id,
            'supplier_id' => $this->localSupplierB->id,
            'overpayment_amount' => '50000.50',
            'status' => SupplierOverpaymentRefund::STATUS_OPEN,
            'created_by' => $this->finance->id,
            'created_at' => $lateUtc,
            'updated_at' => $lateUtc,
        ]);

        // Raw numeric supplier_id rejected with 404
        $this->actingAs($this->finance)
            ->getJson(route('finance.overpayments.grid-data', ['supplier_id' => (string) $this->localSupplierA->id]))
            ->assertNotFound();

        // Full overpayment BCMath totals + BusinessTime date_from/date_to alignment
        $ovpAll = $this->actingAs($this->finance)
            ->getJson(route('finance.overpayments.grid-data', ['date_from' => '2026-10-06', 'date_to' => '2026-10-06']))
            ->assertOk();
        $this->assertCount(2, $ovpAll->json('data'));
        $this->assertSame('175000.75', $ovpAll->json('totals.overpayment_amount.raw'));
        $this->assertZeroRawHtml($ovpAll->json('data'));

        // Overpayment QBE on WIB date 2026-10-06 matches, 2026-10-05 does not
        $ovpMatch = $this->actingAs($this->finance)
            ->getJson(route('finance.overpayments.grid-data', [
                'supplier_id' => $this->localSupplierA->hash,
                'filters' => [
                    'recorded_at' => ['op' => 'eq', 'val' => '2026-10-06'],
                    'invoice_number' => ['op' => 'contains', 'val' => '100%_OVER'],
                ],
            ]))
            ->assertOk();
        $this->assertCount(1, $ovpMatch->json('data'));
        $this->assertSame($ovpA->getRouteKey(), $ovpMatch->json('data.0.id'));
        $this->assertSame('125000.25', $ovpMatch->json('totals.overpayment_amount.raw'));
        $this->assertNotEmpty($ovpMatch->json('data.0.meta.settle_payload.refund_url'));

        $ovpWrongDate = $this->actingAs($this->finance)
            ->getJson(route('finance.overpayments.grid-data', [
                'filters' => ['recorded_at' => ['op' => 'eq', 'val' => '2026-10-05']],
            ]))
            ->assertOk();
        $this->assertCount(0, $ovpWrongDate->json('data'));

        // 3. Finance Vendor Master: ESCAPE '!' + multi-sort max:3 + local-only
        $vendorRes = $this->actingAs($this->finance)
            ->getJson(route('finance.vendor-master.grid-data', [
                'q' => '100%_Alpha',
                'sort' => [
                    ['col' => 'company_name', 'dir' => 'asc'],
                    ['col' => 'vendor_category', 'dir' => 'asc'],
                    ['col' => 'payment_term_days', 'dir' => 'desc'],
                    ['col' => 'is_pkp', 'dir' => 'desc'],
                ],
            ]))
            ->assertOk();
        $this->assertCount(1, $vendorRes->json('data'));
        $this->assertSame($this->localSupplierA->getRouteKey(), $vendorRes->json('data.0.id'));
        $this->assertCount(3, $vendorRes->json('meta.sort'));
        $this->assertZeroRawHtml($vendorRes->json('data'));

        // 4. Supplier Registrations: BusinessTime UTC alignment + ESCAPE '!' + zero raw HTML
        SupplierRegistrationAccess::create([
            'user_id' => $this->localSupplierA->id,
            'registration_reference' => 'REG-100%_ALPHA',
            'token_hash' => hash('sha256', 'tok-alpha-1'),
            'issued_at' => $lateUtc,
            'expires_at' => now()->addDays(14),
        ]);
        $attemptA = SupplierRegistrationAttempt::create([
            'user_id' => $this->localSupplierA->id,
            'attempt_number' => 1,
            'status' => SupplierRegistrationAttempt::STATUS_PENDING,
            'submission_snapshot' => ['company_name' => 'PT Lokal 100%_Alpha'],
            'submission_checksum' => hash('sha256', 'snap-a'),
            'submitted_at' => $lateUtc,
        ]);

        $regMatch = $this->actingAs($this->purchasing)
            ->getJson(route('supplier-registrations.grid-data', [
                'status' => 'PENDING',
                'filters' => [
                    'registration_reference' => ['op' => 'contains', 'val' => '100%_ALPHA'],
                    'submitted_at' => ['op' => 'eq', 'val' => '2026-10-06'],
                ],
            ]))
            ->assertOk();
        $this->assertCount(1, $regMatch->json('data'));
        $this->assertSame($attemptA->getRouteKey(), $regMatch->json('data.0.id'));
        $this->assertZeroRawHtml($regMatch->json('data'));

        $regWrongDate = $this->actingAs($this->purchasing)
            ->getJson(route('supplier-registrations.grid-data', [
                'filters' => ['submitted_at' => ['op' => 'eq', 'val' => '2026-10-05']],
            ]))
            ->assertOk();
        $this->assertCount(0, $regWrongDate->json('data'));
    }

    public function test_table_view_registry_enforces_pr11b_access_and_personal_team_sharing_rules(): void
    {
        // Finance team-eligible tables
        foreach (['finance.ga_claims', 'finance.ga_advances', 'finance.overpayments', 'finance.vendors'] as $key) {
            $this->assertTrue(TableViewRegistry::exists($key), "Missing registry key [{$key}]");
            $this->assertTrue(TableViewRegistry::canAccess($this->finance, $key));
            $this->assertTrue(TableViewRegistry::canAccess($this->admin, $key));
            $this->assertTrue(TableViewRegistry::canShareTeam($this->finance, $key));
            $this->assertFalse(TableViewRegistry::canAccess($this->purchasing, $key));
            $this->assertFalse(TableViewRegistry::canAccess($this->localSupplierA, $key));
        }

        // GA Approvals: ga + admin, team-eligible
        $this->assertTrue(TableViewRegistry::canAccess($this->ga, 'ga.approvals'));
        $this->assertTrue(TableViewRegistry::canAccess($this->admin, 'ga.approvals'));
        $this->assertTrue(TableViewRegistry::canShareTeam($this->ga, 'ga.approvals'));
        $this->assertFalse(TableViewRegistry::canAccess($this->finance, 'ga.approvals'));

        // GA / Finance Employees: ga + finance + admin, team-eligible
        $this->assertTrue(TableViewRegistry::canAccess($this->ga, 'ga.employees'));
        $this->assertTrue(TableViewRegistry::canAccess($this->finance, 'ga.employees'));
        $this->assertTrue(TableViewRegistry::canAccess($this->admin, 'ga.employees'));
        $this->assertTrue(TableViewRegistry::canShareTeam($this->ga, 'ga.employees'));
        $this->assertFalse(TableViewRegistry::canAccess($this->purchasing, 'ga.employees'));

        // Supplier Registrations: admin + finance + purchasing, team-eligible
        foreach ([$this->admin, $this->finance, $this->purchasing] as $actor) {
            $this->assertTrue(TableViewRegistry::canAccess($actor, 'supplier_registrations.attempts'));
            $this->assertTrue(TableViewRegistry::canShareTeam($actor, 'supplier_registrations.attempts'));
        }
        $this->assertFalse(TableViewRegistry::canAccess($this->ga, 'supplier_registrations.attempts'));
        $this->assertFalse(TableViewRegistry::canAccess($this->localSupplierA, 'supplier_registrations.attempts'));

        // Personal-scope tables MUST enforce team_eligible => false
        $deptHeadDef = TableViewRegistry::definition('dept_head.approvals');
        $this->assertNotNull($deptHeadDef);
        $this->assertFalse($deptHeadDef['team_eligible']);
        $this->assertTrue(TableViewRegistry::canAccess($this->deptHeadUser, 'dept_head.approvals'));
        $this->assertFalse(TableViewRegistry::canShareTeam($this->deptHeadUser, 'dept_head.approvals'));
        $this->assertFalse(TableViewRegistry::canShareTeam($this->admin, 'dept_head.approvals'));
        $this->assertFalse(TableViewRegistry::canAccess($this->localSupplierA, 'dept_head.approvals'));

        $empDef = TableViewRegistry::definition('employee.claims');
        $this->assertNotNull($empDef);
        $this->assertFalse($empDef['team_eligible']);
        $this->assertTrue(TableViewRegistry::canAccess($this->employeeUserA, 'employee.claims'));
        $this->assertTrue(TableViewRegistry::canAccess($this->qcUser, 'employee.claims'));
        $this->assertFalse(TableViewRegistry::canShareTeam($this->employeeUserA, 'employee.claims'));
        $this->assertFalse(TableViewRegistry::canShareTeam($this->qcUser, 'employee.claims'));
        $this->assertFalse(TableViewRegistry::canAccess($this->finance, 'employee.claims'));
        $this->assertFalse(TableViewRegistry::canAccess($this->localSupplierA, 'employee.claims'));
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
