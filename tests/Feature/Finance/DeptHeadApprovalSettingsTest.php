<?php

namespace Tests\Feature\Finance;

use App\Models\Department;
use App\Models\Employee;
use App\Models\GaClaim;
use App\Models\LocalFinanceAuditLog;
use App\Models\User;
use App\Services\Ga\DeptHeadApprovalPolicyService;
use App\Services\Ga\GaApprovalService;
use App\Services\Ga\GaClaimService;
use App\Services\Ga\GaDeptHeadApprovalService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\Support\NativeFileFixtures;
use Tests\TestCase;

class DeptHeadApprovalSettingsTest extends TestCase
{
    use RefreshDatabase;

    private User $finance;

    private User $admin;

    private User $ga;

    private User $employeeUser;

    private User $deptHeadUser;

    private Department $salesDept;

    private Department $opsDept;

    private Employee $employee;

    private Employee $opsEmployee;

    private User $opsEmployeeUser;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('private');
        config(['ga_claims.ga_approval.enabled' => true]);
        User::resetSupplierScopeMemos();
        DeptHeadApprovalPolicyService::clearMemo();

        $this->finance = $this->makeUser('finance', 'Siti Finance');
        $this->admin = $this->makeUser('admin', 'Admin Utama');
        $this->ga = $this->makeUser('ga', 'Dina GA');
        $this->deptHeadUser = $this->makeUser('employee', 'Hendra Head');
        $this->employeeUser = $this->makeUser('employee', 'Rina Sales');
        $this->opsEmployeeUser = $this->makeUser('employee', 'Tono Ops');

        $this->salesDept = Department::create(['name' => 'Sales', 'is_active' => true]);
        $this->opsDept = Department::create(['name' => 'Operations', 'is_active' => true]);

        $headEmp = $this->makeEmployee($this->deptHeadUser, 'Hendra Head', $this->salesDept, '5270111001');
        $opsHeadUser = $this->makeUser('employee', 'Budi Ops Head');
        $opsHeadEmp = $this->makeEmployee($opsHeadUser, 'Budi Ops Head', $this->opsDept, '5270111002');

        $this->salesDept->update(['head_employee_id' => $headEmp->id]);
        $this->opsDept->update(['head_employee_id' => $opsHeadEmp->id]);

        $this->employee = $this->makeEmployee($this->employeeUser, 'Rina Sales', $this->salesDept, '5270112001');
        $this->opsEmployee = $this->makeEmployee($this->opsEmployeeUser, 'Tono Ops', $this->opsDept, '5270112002');
        User::resetSupplierScopeMemos();
    }

    private function makeUser(string $role, string $name): User
    {
        return User::factory()->create([
            'name' => $name,
            'role' => $role,
            'is_active' => true,
            'account_status' => User::ACCOUNT_STATUS_ACTIVE,
            'must_change_password' => false,
        ]);
    }

    private function makeEmployee(User $user, string $name, Department $department, string $account): Employee
    {
        return Employee::create([
            'user_id' => $user->id,
            'name' => $name,
            'department' => $department->name,
            'department_id' => $department->id,
            'bank_name' => 'BANK BCA',
            'account_number' => $account,
            'account_holder_name' => $name,
            'is_active' => true,
        ]);
    }

    public function test_authorization_allows_finance_and_admin_only(): void
    {
        $this->actingAs($this->finance)->get(route('finance.approval-settings.index'))->assertOk();
        $this->actingAs($this->admin)->get(route('finance.approval-settings.index'))->assertOk();

        foreach ([$this->ga, $this->employeeUser, $this->deptHeadUser] as $actor) {
            $this->actingAs($actor)->get(route('finance.approval-settings.index'))->assertForbidden();
            $this->actingAs($actor)->put(route('finance.approval-settings.update'), [
                'is_enabled' => '0',
                'claim_types' => [],
            ])->assertForbidden();
        }
    }

    public function test_index_renders_last_updated_line_after_a_policy_was_saved(): void
    {
        $this->actingAs($this->finance)
            ->put(route('finance.approval-settings.update'), [
                'is_enabled' => '1',
                'claim_types' => [GaClaim::TYPE_ADVANCE_PAYMENT],
            ])
            ->assertRedirect(route('finance.approval-settings.index'));

        $this->actingAs($this->finance)
            ->get(route('finance.approval-settings.index'))
            ->assertOk()
            ->assertSee(e($this->finance->name));
    }

    public function test_disabling_global_toggle_skips_dept_head_for_new_advance_payment(): void
    {
        $this->actingAs($this->finance)
            ->put(route('finance.approval-settings.update'), [
                'is_enabled' => '0',
                'claim_types' => [GaClaim::TYPE_ADVANCE_PAYMENT],
            ])
            ->assertRedirect(route('finance.approval-settings.index'));

        $config = app(DeptHeadApprovalPolicyService::class)->getConfig(fresh: true);
        $this->assertFalse($config['enabled']);
        $this->assertTrue(LocalFinanceAuditLog::where('action', 'dept_head_approval_settings_updated')->exists());

        $advance = app(GaClaimService::class)->submitClaim($this->employeeUser, [
            'claim_type' => GaClaim::TYPE_ADVANCE_PAYMENT,
            'advance_category' => GaClaim::ADVANCE_PERSONAL,
            'claim_date' => '2026-12-01',
            'amount' => '1500000.00',
            'description' => 'Uang muka langsung cair tanpa Dept Head',
        ]);

        $this->assertSame(GaClaim::STATUS_READY_TO_PAY, $advance->status);
        $this->assertTrue($advance->paymentVoucher->isFinal());
    }

    public function test_enabling_claim_types_routes_reimburse_to_finance_and_chains_upd_through_dept_head_then_ga(): void
    {
        $this->actingAs($this->finance)
            ->put(route('finance.approval-settings.update'), [
                'is_enabled' => '1',
                'claim_types' => [
                    GaClaim::TYPE_ADVANCE_PAYMENT,
                    GaClaim::TYPE_REIMBURSE_CLAIM,
                    GaClaim::TYPE_UPD_EMPLOYEE,
                ],
            ])
            ->assertRedirect(route('finance.approval-settings.index'));

        // 1. Reimburse/Claim (non-GA): Submit -> PENDING_DEPT_HEAD -> Dept Head approve -> SUBMITTED.
        $reimburse = app(GaClaimService::class)->submitClaim($this->employeeUser, [
            'claim_type' => GaClaim::TYPE_REIMBURSE_CLAIM,
            'claim_date' => '2026-12-01',
            'amount' => '250000.00',
            'description' => 'Pembelian alat tulis kantor',
        ], ['supporting' => [NativeFileFixtures::upload('struk.pdf', 20)]]);

        $this->assertSame(GaClaim::STATUS_PENDING_DEPT_HEAD, $reimburse->status);
        $this->assertNull($reimburse->paymentVoucher);

        $approvedReimburse = app(GaDeptHeadApprovalService::class)->approve($reimburse, $this->deptHeadUser);
        $this->assertSame(GaClaim::STATUS_SUBMITTED, $approvedReimburse->status);

        // 2. UPD Employee (GA + auto-voucher): Submit -> PENDING_DEPT_HEAD -> Dept Head -> PENDING_GA -> GA -> READY_TO_PAY + FINAL.
        $upd = app(GaClaimService::class)->submitClaim($this->employeeUser, [
            'claim_type' => GaClaim::TYPE_UPD_EMPLOYEE,
            'claim_date' => '2026-12-01',
            'amount' => '427010.00',
            'description' => 'UPD perjalanan dinas',
            'upd_period' => '2026-12',
            'upd_npk' => '5391',
            'upd_items' => [
                [
                    'item_date' => '2026-11-24',
                    'claim_description' => 'BENSIN',
                    'destination' => 'SPBU LIPPO',
                    'eligibility_code' => 'E',
                    'km_over_60' => '',
                    'amount' => '400010.00',
                ],
                [
                    'item_date' => '2026-11-25',
                    'claim_description' => 'TOL KARAWANG TIMUR 2',
                    'destination' => '',
                    'eligibility_code' => 'E',
                    'km_over_60' => '',
                    'amount' => '27000.00',
                ],
            ],
        ], ['supporting' => [NativeFileFixtures::upload('nota-upd.pdf', 20)]]);

        $this->assertSame(GaClaim::STATUS_PENDING_DEPT_HEAD, $upd->status);
        $this->assertNotNull($upd->paymentVoucher);
        $this->assertTrue($upd->paymentVoucher->isPendingApproval());

        $afterDeptHead = app(GaDeptHeadApprovalService::class)->approve($upd, $this->deptHeadUser, 'Disetujui atasan');
        $this->assertSame(GaClaim::STATUS_PENDING_GA, $afterDeptHead->status);
        $this->assertTrue($afterDeptHead->paymentVoucher->fresh()->isPendingApproval(), 'Voucher stays PENDING_APPROVAL until GA approves.');

        $afterGa = app(GaApprovalService::class)->approve($afterDeptHead, $this->ga, 'Sesuai policy UPD');
        $this->assertSame(GaClaim::STATUS_READY_TO_PAY, $afterGa->status);
        $this->assertTrue($afterGa->paymentVoucher->fresh()->isFinal());
    }

    public function test_per_department_overrides_required_and_exempt(): void
    {
        // Global: enabled, default only Advance Payment.
        // Sales -> exempt (skips even Advance Payment).
        // Operations -> required (requires Dept Head even for Reimburse/Claim).
        $this->actingAs($this->finance)
            ->patch(route('finance.approval-settings.departments.update', $this->salesDept), [
                'dept_head_approval_mode' => Department::DEPT_HEAD_MODE_EXEMPT,
            ])
            ->assertRedirect(route('finance.approval-settings.index'));

        $this->actingAs($this->finance)
            ->patch(route('finance.approval-settings.departments.update', $this->opsDept), [
                'dept_head_approval_mode' => Department::DEPT_HEAD_MODE_REQUIRED,
            ])
            ->assertRedirect(route('finance.approval-settings.index'));

        $policy = app(DeptHeadApprovalPolicyService::class);
        $this->assertFalse($policy->requiresFor(GaClaim::TYPE_ADVANCE_PAYMENT, $this->salesDept->fresh(), null));
        $this->assertTrue($policy->requiresFor(GaClaim::TYPE_REIMBURSE_CLAIM, $this->opsDept->fresh(), null));

        // Sales advance skips Dept Head immediately.
        $salesAdvance = app(GaClaimService::class)->submitClaim($this->employeeUser, [
            'claim_type' => GaClaim::TYPE_ADVANCE_PAYMENT,
            'advance_category' => GaClaim::ADVANCE_PERSONAL,
            'claim_date' => '2026-12-01',
            'amount' => '1000000.00',
            'description' => 'Sales exempt advance',
        ]);
        $this->assertSame(GaClaim::STATUS_READY_TO_PAY, $salesAdvance->status);

        // Ops reimburse enters PENDING_DEPT_HEAD.
        $opsReimburse = app(GaClaimService::class)->submitClaim($this->opsEmployeeUser, [
            'claim_type' => GaClaim::TYPE_REIMBURSE_CLAIM,
            'claim_date' => '2026-12-01',
            'amount' => '200000.00',
            'description' => 'Ops required dept head reimburse',
        ], ['supporting' => [NativeFileFixtures::upload('nota.pdf', 20)]]);
        $this->assertSame(GaClaim::STATUS_PENDING_DEPT_HEAD, $opsReimburse->status);
    }

    public function test_finance_can_bypass_pending_claims_with_audit_and_sod_blocks_self_bypass(): void
    {
        // Enable Dept Head for Advance + UPD.
        $this->actingAs($this->finance)->put(route('finance.approval-settings.update'), [
            'is_enabled' => '1',
            'claim_types' => [GaClaim::TYPE_ADVANCE_PAYMENT, GaClaim::TYPE_UPD_EMPLOYEE],
        ])->assertRedirect();

        $advance = app(GaClaimService::class)->submitClaim($this->employeeUser, [
            'claim_type' => GaClaim::TYPE_ADVANCE_PAYMENT,
            'advance_category' => GaClaim::ADVANCE_PERSONAL,
            'claim_date' => '2026-12-01',
            'amount' => '1000000.00',
            'description' => 'Advance pending bypass',
        ]);

        $upd = app(GaClaimService::class)->submitClaim($this->opsEmployeeUser, [
            'claim_type' => GaClaim::TYPE_UPD_EMPLOYEE,
            'claim_date' => '2026-12-01',
            'amount' => '100000.00',
            'description' => 'UPD pending bypass',
            'upd_period' => '2026-12',
            'upd_items' => [[
                'item_date' => '2026-12-01',
                'claim_description' => 'BENSIN',
                'eligibility_code' => 'E',
                'amount' => '100000.00',
            ]],
        ], ['supporting' => [NativeFileFixtures::upload('nota.pdf', 20)]]);

        // Finance own claim (for SoD test)
        $financeEmp = $this->makeEmployee($this->finance, 'Siti Finance', $this->salesDept, '5270119999');
        $ownAdvance = app(GaClaimService::class)->submitClaim($this->finance, [
            'employee_id' => $financeEmp->id,
            'claim_type' => GaClaim::TYPE_ADVANCE_PAYMENT,
            'advance_category' => GaClaim::ADVANCE_PERSONAL,
            'claim_date' => '2026-12-01',
            'amount' => '500000.00',
            'description' => 'Own finance advance',
        ]);

        // Missing reason -> 422
        $this->actingAs($this->finance)->postJson(route('finance.approval-settings.bypass-dept-head'), [
            'claim_hashes' => [$advance->hash],
            'reason' => '',
        ])->assertStatus(422);

        // Self-bypass must be refused by SoD with AuthorizationException.
        try {
            app(GaDeptHeadApprovalService::class)->bypassPendingClaims([$ownAdvance->id], $this->finance, 'Self bypass attempt');
            $this->fail('Finance must never bypass their own claim.');
        } catch (AuthorizationException) {
            $this->assertSame(GaClaim::STATUS_PENDING_DEPT_HEAD, $ownAdvance->fresh()->status);
        }

        // Bulk bypass on advance + UPD succeeds with proper target statuses!
        $this->actingAs($this->finance)
            ->post(route('finance.approval-settings.bypass-dept-head'), [
                'claim_hashes' => [$advance->hash, $upd->hash],
                'reason' => 'Kebijakan approval Dept Head dinonaktifkan untuk periode ini',
            ])
            ->assertRedirect(route('finance.approval-settings.index'));

        $advance->refresh();
        $upd->refresh();

        $this->assertSame(GaClaim::STATUS_READY_TO_PAY, $advance->status);
        $this->assertTrue($advance->paymentVoucher->fresh()->isFinal());
        $this->assertSame(GaClaim::STATUS_PENDING_GA, $upd->status);
        $this->assertTrue($upd->paymentVoucher->fresh()->isPendingApproval());

        $this->assertTrue($advance->statusHistories()->where('event', 'dept_head_bypassed')->exists());
        $this->assertTrue($upd->statusHistories()->where('event', 'dept_head_bypassed')->exists());
        $this->assertSame(2, LocalFinanceAuditLog::where('action', 'ga_claim_dept_head_bypassed')->count());
    }
}
