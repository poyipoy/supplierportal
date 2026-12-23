<?php

namespace Tests\Feature\Ga;

use App\Exceptions\BusinessRuleException;
use App\Models\Department;
use App\Models\Employee;
use App\Models\GaClaim;
use App\Models\LocalFinanceAuditLog;
use App\Models\PaymentVoucher;
use App\Models\User;
use App\Services\Ga\GaAdvanceSettlementService;
use App\Services\Ga\GaClaimCancellationService;
use App\Services\Ga\GaClaimService;
use App\Services\Ga\GaDeptHeadApprovalService;
use App\Services\NotificationUrlResolver;
use App\Services\Payment\PaymentBatchService;
use App\Services\Payment\PaymentExecutionService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\Support\NativeFileFixtures;
use Tests\TestCase;

class GaAdvanceDeptHeadApprovalTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $finance;

    private User $financeChecker;

    private User $purchasing;

    private User $ga;

    private User $headUser;

    private User $otherHeadUser;

    private User $employeeUser;

    private User $qcUser;

    private User $accountingHeadUser;

    private Department $salesDept;

    private Department $opsDept;

    private Department $noHeadDept;

    private Employee $salesHead;

    private Employee $opsHead;

    private Employee $employee;

    private Employee $opsEmployee;

    private Employee $noHeadEmployee;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('private');
        User::resetSupplierScopeMemos();

        $this->admin = $this->makeUser('admin', 'Admin Utama');
        $this->finance = $this->makeUser('finance', 'Siti Finance');
        $this->financeChecker = $this->makeUser('finance', 'Budi Finance');
        $this->purchasing = $this->makeUser('purchasing', 'Andi Purchasing');
        $this->ga = $this->makeUser('ga', 'Dina GA');
        $this->headUser = $this->makeUser('employee', 'Hendra Dept Head Sales');
        $this->otherHeadUser = $this->makeUser('qc', 'Rudi Dept Head Ops');
        $this->employeeUser = $this->makeUser('employee', 'Rina Sales');
        $this->qcUser = $this->makeUser('qc', 'Tono Ops');
        $this->accountingHeadUser = $this->makeUser('accounting', 'Lina Accounting Head');

        $this->salesDept = Department::create(['name' => 'Sales', 'is_active' => true]);
        $this->opsDept = Department::create(['name' => 'Operations', 'is_active' => true]);
        $this->noHeadDept = Department::create(['name' => 'Warehouse', 'is_active' => true]);

        $this->salesHead = $this->makeEmployee($this->headUser, 'Hendra Dept Head Sales', $this->salesDept, '5270001001');
        $this->opsHead = $this->makeEmployee($this->otherHeadUser, 'Rudi Dept Head Ops', $this->opsDept, '5270001002');
        $this->employee = $this->makeEmployee($this->employeeUser, 'Rina Sales', $this->salesDept, '5270002001');
        $this->opsEmployee = $this->makeEmployee($this->qcUser, 'Tono Ops', $this->opsDept, '5270002002');
        $this->noHeadEmployee = $this->makeEmployee(
            $this->makeUser('employee', 'Joko Warehouse'),
            'Joko Warehouse',
            $this->noHeadDept,
            '5270002003'
        );

        $this->salesDept->update(['head_employee_id' => $this->salesHead->id]);
        $this->opsDept->update(['head_employee_id' => $this->opsHead->id]);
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

    private function makeEmployee(?User $user, string $name, Department $department, string $accountNumber): Employee
    {
        return Employee::create([
            'user_id' => $user?->id,
            'name' => $name,
            'department' => $department->name,
            'department_id' => $department->id,
            'bank_name' => 'BANK BCA',
            'account_number' => $accountNumber,
            'account_holder_name' => $name,
            'is_active' => true,
        ]);
    }

    public function test_advance_request_from_self_service_issues_pending_voucher_and_locks_drp_until_dept_head_approves(): void
    {
        $this->actingAs($this->employeeUser)
            ->postJson(route('employee.claims.store'), [
                'claim_type' => GaClaim::TYPE_ADVANCE_PAYMENT,
                'advance_category' => GaClaim::ADVANCE_PERSONAL,
                'claim_date' => '2026-12-01',
                'amount' => '2500000.00',
                'description' => 'Uang muka dinas ke Surabaya',
            ])
            ->assertOk();

        $claim = GaClaim::sole();
        $voucher = $claim->paymentVoucher;

        $this->assertSame(GaClaim::STATUS_PENDING_DEPT_HEAD, $claim->status);
        $this->assertFalse($claim->dept_head_escalated);
        $this->assertNotNull($claim->approved_bank_snapshot);
        $this->assertNotNull($claim->approved_bank_hash);
        $this->assertNotNull($voucher);
        $this->assertSame(PaymentVoucher::STATUS_PENDING_APPROVAL, $voucher->status);
        $this->assertTrue($voucher->isPendingApproval());
        $this->assertFalse($voucher->isFinal());

        // Locked out of DRP Claim candidates and batch creation.
        $this->assertFalse(GaClaim::eligibleForPaymentBatch()->whereKey($claim->id)->exists());
        try {
            app(PaymentBatchService::class)->createGaBatch($this->finance, [$claim->id]);
            $this->fail('Pending Dept Head advance must not enter DRP batch.');
        } catch (BusinessRuleException) {
            // Expected.
        }

        // Open-advance lock already applies while pending approval.
        $this->assertTrue(GaClaim::openAdvanceRequestsFor($this->employee->id)->exists());

        // Notification sent to Dept Head (NOT to Finance DRP yet).
        $headNotif = $this->headUser->notifications()->first();
        $this->assertNotNull($headNotif);
        $this->assertSame('ga_claim.dept_head_pending', $headNotif->data['event']);
        $resolvedUrl = app(NotificationUrlResolver::class)->resolve($headNotif, $this->headUser);
        $this->assertSame(route('dept-head.approvals.show', $claim, absolute: false), $resolvedUrl);
        $this->assertFalse(
            $this->finance->notifications()->get()->contains(fn ($n) => ($n->data['event'] ?? null) === 'ga_claim.drp_ready')
        );

        // Dept Head sees it in approval queue & detail page with decision actions and approves via HTTP.
        $this->actingAs($this->headUser)
            ->get(route('dept-head.approvals.index'))
            ->assertOk()
            ->assertSee($claim->claim_number)
            ->assertSee($voucher->voucher_number);

        $this->actingAs($this->headUser)
            ->get(route('dept-head.approvals.show', $claim))
            ->assertOk()
            ->assertSee(__('ga.dept_head.actions.approve'))
            ->assertSee(__('ga.dept_head.actions.reject'))
            ->assertDontSee(__('ga.dept_head.panel.no_action_needed'));

        $this->assertTrue(
            Department::with('head.user:id,name')->findOrFail($this->salesDept->id)->hasValidHead()
        );

        $this->actingAs($this->headUser)
            ->postJson(route('dept-head.approvals.approve', $claim), ['notes' => 'Disetujui sesuai agenda dinas'])
            ->assertOk();

        $claim->refresh();
        $voucher->refresh();

        $this->assertSame(GaClaim::STATUS_READY_TO_PAY, $claim->status);
        $this->assertSame(PaymentVoucher::STATUS_FINAL, $voucher->status);
        $this->assertSame($this->headUser->id, (int) $claim->dept_head_approved_by);
        $this->assertSame($this->salesHead->id, (int) $claim->dept_head_employee_id);
        $this->assertNotNull($claim->dept_head_approved_at);
        $this->assertFalse($claim->dept_head_escalated);
        $this->assertTrue(GaClaim::eligibleForPaymentBatch()->whereKey($claim->id)->exists());
        $this->assertTrue(LocalFinanceAuditLog::where('action', 'ga_claim_dept_head_approved')->where('auditable_id', $claim->id)->exists());
        $this->assertTrue(LocalFinanceAuditLog::where('action', 'ga_claim_voucher_finalized')->where('auditable_id', $voucher->id)->exists());

        // Claimant and Finance DRP notified after Dept Head approval.
        $this->assertTrue($this->employeeUser->notifications()->get()->contains(fn ($n) => ($n->data['event'] ?? null) === 'ga_claim.approved'));
        $this->assertTrue($this->finance->notifications()->get()->contains(fn ($n) => ($n->data['event'] ?? null) === 'ga_claim.drp_ready'));

        // Can now be batched & paid cleanly via DRP Claim.
        $batchService = app(PaymentBatchService::class);
        $batch = $batchService->finalizeBatch($batchService->createGaBatch($this->finance, [$claim->id]), $this->finance);
        app(PaymentExecutionService::class)->markGroupPaid($batch->groups->firstOrFail(), [
            'transfer_reference' => 'TRF-BCA-88901',
            'transfer_date' => '2026-12-01',
        ], $this->finance);

        $this->assertSame(GaClaim::STATUS_PAID, $claim->fresh()->status);
    }

    public function test_advance_request_from_payment_voucher_module_also_requires_dept_head_approval(): void
    {
        $this->actingAs($this->finance)
            ->postJson(route('finance.payment-vouchers.store'), [
                'payee_type' => PaymentVoucher::PAYEE_EMPLOYEE,
                'payee_employee_id' => $this->employee->id,
                'claim_type' => GaClaim::TYPE_ADVANCE_PAYMENT,
                'advance_category' => GaClaim::ADVANCE_ENTERTAINMENT,
                'voucher_date' => '2026-12-01',
                'dpp_amount' => '1500000.00',
                'description' => 'Uang muka jamuan klien Bekasi',
                'supporting' => [NativeFileFixtures::upload('memo-advance.pdf', 20)],
            ])
            ->assertOk();

        $claim = GaClaim::sole();
        $voucher = $claim->paymentVoucher;

        $this->assertSame(GaClaim::STATUS_PENDING_DEPT_HEAD, $claim->status);
        $this->assertSame(PaymentVoucher::STATUS_PENDING_APPROVAL, $voucher->status);
        $this->assertFalse(GaClaim::eligibleForPaymentBatch()->whereKey($claim->id)->exists());

        // Double-approval is rejected atomically.
        app(GaDeptHeadApprovalService::class)->approve($claim, $this->headUser);
        $this->expectException(BusinessRuleException::class);
        app(GaDeptHeadApprovalService::class)->approve($claim->fresh(), $this->headUser);
    }

    public function test_dept_head_reject_cancels_claim_voids_voucher_and_releases_open_advance_lock(): void
    {
        $claim = app(GaClaimService::class)->submitClaim($this->employeeUser, [
            'claim_type' => GaClaim::TYPE_ADVANCE_PAYMENT,
            'advance_category' => GaClaim::ADVANCE_PERSONAL,
            'claim_date' => '2026-12-01',
            'amount' => '1200000.00',
            'description' => 'Uang muka tidak sesuai anggaran',
        ]);
        $voucher = $claim->paymentVoucher;

        // Blank reason is rejected with 422.
        $this->actingAs($this->headUser)
            ->postJson(route('dept-head.approvals.reject', $claim), ['reason' => '   '])
            ->assertStatus(422);

        $this->actingAs($this->headUser)
            ->postJson(route('dept-head.approvals.reject', $claim), ['reason' => 'Nominal melebihi budget dinas'])
            ->assertOk();

        $claim->refresh();
        $voucher->refresh();

        $this->assertSame(GaClaim::STATUS_CANCELLED, $claim->status);
        $this->assertSame(PaymentVoucher::STATUS_CANCELLED, $voucher->status);
        $this->assertSame($this->headUser->id, (int) $claim->dept_head_rejected_by);
        $this->assertSame($this->headUser->id, (int) $voucher->voided_by);
        $this->assertSame('Nominal melebihi budget dinas', $voucher->void_reason);
        $this->assertNotNull($claim->dept_head_rejected_at);

        // Open-advance lock is released immediately so claimant can submit a fresh advance.
        $this->assertFalse(GaClaim::openAdvanceRequestsFor($this->employee->id)->exists());
        $second = app(GaClaimService::class)->submitClaim($this->employeeUser, [
            'claim_type' => GaClaim::TYPE_ADVANCE_PAYMENT,
            'advance_category' => GaClaim::ADVANCE_PERSONAL,
            'claim_date' => '2026-12-01',
            'amount' => '800000.00',
            'description' => 'Uang muka revisi sesuai budget',
        ]);
        $this->assertSame(GaClaim::STATUS_PENDING_DEPT_HEAD, $second->status);
        $this->assertNotSame($voucher->voucher_number, $second->paymentVoucher->voucher_number);
    }

    public function test_fail_closed_when_department_has_no_head_or_inactive_head(): void
    {
        $noHeadUser = $this->noHeadEmployee->user;

        // 1. Department with head_employee_id = NULL.
        $this->actingAs($noHeadUser)
            ->postJson(route('employee.claims.store'), [
                'claim_type' => GaClaim::TYPE_ADVANCE_PAYMENT,
                'advance_category' => GaClaim::ADVANCE_PERSONAL,
                'claim_date' => '2026-12-01',
                'amount' => '500000.00',
                'description' => 'Uang muka gudang',
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['claim_type']);

        $this->assertSame(0, GaClaim::count());
        $this->assertSame(0, PaymentVoucher::count());

        // 2. Department with inactive head user account.
        $this->headUser->forceFill(['is_active' => false])->save();
        User::resetSupplierScopeMemos();

        $this->actingAs($this->employeeUser)
            ->postJson(route('employee.claims.store'), [
                'claim_type' => GaClaim::TYPE_ADVANCE_PAYMENT,
                'advance_category' => GaClaim::ADVANCE_PERSONAL,
                'claim_date' => '2026-12-01',
                'amount' => '500000.00',
                'description' => 'Uang muka saat head nonaktif',
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['claim_type']);

        $this->assertSame(0, GaClaim::count());
        $this->assertSame(0, PaymentVoucher::count());
    }

    public function test_self_approval_is_forbidden_and_escalates_to_finance_or_admin_with_maker_checker(): void
    {
        // Sales Dept Head submits an Advance Payment for himself.
        $claim = app(GaClaimService::class)->submitClaim($this->headUser, [
            'claim_type' => GaClaim::TYPE_ADVANCE_PAYMENT,
            'advance_category' => GaClaim::ADVANCE_PERSONAL,
            'claim_date' => '2026-12-01',
            'amount' => '2000000.00',
            'description' => 'Uang muka kunjungan cabang Bandung',
        ]);

        $this->assertSame(GaClaim::STATUS_PENDING_DEPT_HEAD, $claim->status);
        $this->assertTrue($claim->dept_head_escalated);

        // Dept Head CANNOT approve or reject his own claim (403) and it does not appear in his pending queue.
        $this->actingAs($this->headUser)
            ->postJson(route('dept-head.approvals.approve', $claim))
            ->assertForbidden();
        $this->actingAs($this->headUser)
            ->postJson(route('dept-head.approvals.reject', $claim), ['reason' => 'Self reject'])
            ->assertForbidden();
        $this->assertFalse(
            app(GaDeptHeadApprovalService::class)->scopedQueueQuery($this->headUser, 'pending')->whereKey($claim->id)->exists()
        );

        // Finance receives escalation notification & can open and approve it.
        $finNotif = $this->finance->notifications()->first();
        $this->assertNotNull($finNotif);
        $this->assertSame('ga_claim.dept_head_pending', $finNotif->data['event']);
        $this->assertSame(
            route('dept-head.approvals.show', $claim, absolute: false),
            app(NotificationUrlResolver::class)->resolve($finNotif, $this->finance)
        );

        $this->actingAs($this->finance)
            ->postJson(route('dept-head.approvals.approve', $claim))
            ->assertOk();

        $claim->refresh();
        $this->assertSame(GaClaim::STATUS_READY_TO_PAY, $claim->status);
        $this->assertTrue($claim->dept_head_escalated);
        $this->assertSame($this->finance->id, (int) $claim->dept_head_approved_by);
        $this->assertNull($claim->dept_head_employee_id);
        $this->assertTrue($claim->paymentVoucher->isFinal());
    }

    public function test_finance_user_who_submitted_escalated_advance_can_directly_approve_without_second_finance(): void
    {
        // Finance A inputs an Advance Payment on behalf of Sales Dept Head via Payment Voucher.
        $claim = app(GaClaimService::class)->submitClaim($this->finance, [
            'employee_id' => $this->salesHead->id,
            'claim_type' => GaClaim::TYPE_ADVANCE_PAYMENT,
            'advance_category' => GaClaim::ADVANCE_PERSONAL,
            'claim_date' => '2026-12-01',
            'amount' => '1750000.00',
            'description' => 'Uang muka diajukan Finance untuk Dept Head',
        ], [], directToDrp: true);

        $this->assertTrue($claim->dept_head_escalated);

        $service = app(GaDeptHeadApprovalService::class);
        $this->assertFalse($service->isMakerCheckerBlocked($this->finance, $claim));

        // Finance A sees direct Approve/Reject actions on Payment Voucher, GA Claim, and Dept Head Approval pages.
        $this->actingAs($this->finance)
            ->get(route('finance.payment-vouchers.show', $claim->paymentVoucher))
            ->assertOk()
            ->assertSee('deptHeadApproveModal')
            ->assertSee('deptHeadRejectModal');

        $this->actingAs($this->finance)
            ->get(route('finance.ga-claims.show', $claim))
            ->assertOk()
            ->assertSee('deptHeadApproveModal')
            ->assertSee('deptHeadRejectModal');

        $this->actingAs($this->finance)
            ->get(route('dept-head.approvals.show', $claim))
            ->assertOk()
            ->assertSee('deptHeadApproveModal')
            ->assertDontSee(__('ga.dept_head.banners.maker_checker_notice'));

        // Finance A (the same user who created the Payment Voucher) directly approves without escalating to Finance B.
        $this->actingAs($this->finance)
            ->postJson(route('dept-head.approvals.approve', $claim), [
                'return_to' => 'payment_voucher',
            ])
            ->assertOk()
            ->assertJson(['redirect' => route('finance.payment-vouchers.show', $claim->paymentVoucher)]);

        $approved = $claim->fresh('paymentVoucher');
        $this->assertSame(GaClaim::STATUS_READY_TO_PAY, $approved->status);
        $this->assertSame($this->finance->id, (int) $approved->dept_head_approved_by);
        $this->assertTrue($approved->dept_head_escalated);
        $this->assertTrue($approved->paymentVoucher->isFinal());

        // Another escalated claim (GA files it for a QC Dept Head, who has no claim page) is equally approvable by any Finance user.
        $opsClaim = app(GaClaimService::class)->submitClaim($this->ga, [
            'employee_id' => $this->opsHead->id,
            'claim_type' => GaClaim::TYPE_ADVANCE_PAYMENT,
            'advance_category' => GaClaim::ADVANCE_PERSONAL,
            'claim_date' => '2026-12-01',
            'amount' => '800000.00',
            'description' => 'Escalated Ops Dept Head advance',
        ]);

        $opsApproved = $service->approve($opsClaim->fresh(), $this->financeChecker);
        $this->assertSame(GaClaim::STATUS_READY_TO_PAY, $opsApproved->status);
        $this->assertSame($this->financeChecker->id, (int) $opsApproved->dept_head_approved_by);
        $this->assertTrue($opsApproved->dept_head_escalated);
    }

    public function test_finance_dept_head_can_directly_approve_own_escalated_payment_voucher_while_non_head_finance_still_needs_head(): void
    {
        $financeDept = Department::create(['name' => 'Finance', 'is_active' => true]);
        $financeHeadEmp = $this->makeEmployee($this->finance, 'Siti Finance Head', $financeDept, '5270004001');
        $financeStaffEmp = $this->makeEmployee($this->financeChecker, 'Budi Finance Staff', $financeDept, '5270004002');
        $financeDept->update(['head_employee_id' => $financeHeadEmp->id]);
        User::resetSupplierScopeMemos();

        // Finance Dept Head submits an Advance Payment Voucher for themselves.
        $this->actingAs($this->finance)
            ->postJson(route('finance.payment-vouchers.store'), [
                'payee_type' => PaymentVoucher::PAYEE_EMPLOYEE,
                'payee_employee_id' => $financeHeadEmp->id,
                'claim_type' => GaClaim::TYPE_ADVANCE_PAYMENT,
                'advance_category' => GaClaim::ADVANCE_PERSONAL,
                'voucher_date' => '2026-12-01',
                'dpp_amount' => '1250000.00',
                'description' => 'Perjalanan dinas Dept Head Finance',
                'supporting' => [NativeFileFixtures::upload('memo-fin-head.pdf', 20)],
            ])
            ->assertOk();

        $headClaim = GaClaim::query()->where('employee_id', $financeHeadEmp->id)->firstOrFail();
        $this->assertTrue($headClaim->dept_head_escalated);
        $this->assertSame(GaClaim::STATUS_PENDING_DEPT_HEAD, $headClaim->status);

        $service = app(GaDeptHeadApprovalService::class);
        $this->assertTrue($service->canDecide($this->finance, $headClaim));
        $this->assertTrue($service->scopedQueueQuery($this->finance, 'pending')->whereKey($headClaim->id)->exists());

        // Finance Dept Head sees inline Approve button on Payment Voucher & GA Claim pages and approves directly.
        $this->actingAs($this->finance)
            ->get(route('finance.payment-vouchers.show', $headClaim->paymentVoucher))
            ->assertOk()
            ->assertSee('deptHeadApproveModal');

        $this->actingAs($this->finance)
            ->postJson(route('dept-head.approvals.approve', $headClaim), [
                'return_to' => 'finance_ga_claim',
            ])
            ->assertOk()
            ->assertJson(['redirect' => route('finance.ga-claims.show', $headClaim)]);

        $headClaim->refresh();
        $this->assertSame(GaClaim::STATUS_READY_TO_PAY, $headClaim->status);
        $this->assertTrue($headClaim->dept_head_escalated);
        $this->assertSame($this->finance->id, (int) $headClaim->dept_head_approved_by);
        $this->assertTrue($headClaim->paymentVoucher->fresh()->isFinal());

        // Non-head Finance staff submitting for themselves still cannot self-approve; Finance Dept Head approves it.
        $this->actingAs($this->financeChecker)
            ->postJson(route('finance.payment-vouchers.store'), [
                'payee_type' => PaymentVoucher::PAYEE_EMPLOYEE,
                'payee_employee_id' => $financeStaffEmp->id,
                'claim_type' => GaClaim::TYPE_ADVANCE_PAYMENT,
                'advance_category' => GaClaim::ADVANCE_PERSONAL,
                'voucher_date' => '2026-12-01',
                'dpp_amount' => '600000.00',
                'description' => 'Uang muka operasional staff Finance',
                'supporting' => [NativeFileFixtures::upload('memo-fin-staff.pdf', 20)],
            ])
            ->assertOk();

        $staffClaim = GaClaim::query()->where('employee_id', $financeStaffEmp->id)->firstOrFail();
        $this->assertFalse($staffClaim->dept_head_escalated);
        $this->assertFalse($service->canDecide($this->financeChecker, $staffClaim));
        $this->assertFalse($service->scopedQueueQuery($this->financeChecker, 'pending')->whereKey($staffClaim->id)->exists());

        $this->actingAs($this->financeChecker)
            ->postJson(route('dept-head.approvals.approve', $staffClaim))
            ->assertForbidden();

        $approvedStaffClaim = $service->approve($staffClaim->fresh(), $this->finance);
        $this->assertSame(GaClaim::STATUS_READY_TO_PAY, $approvedStaffClaim->status);
        $this->assertFalse($approvedStaffClaim->dept_head_escalated);
    }

    public function test_dynamic_head_reassignment_and_promotion_preserve_sod_and_routing(): void
    {
        $claim = app(GaClaimService::class)->submitClaim($this->employeeUser, [
            'claim_type' => GaClaim::TYPE_ADVANCE_PAYMENT,
            'advance_category' => GaClaim::ADVANCE_PERSONAL,
            'claim_date' => '2026-12-01',
            'amount' => '900000.00',
            'description' => 'Uang muka operasional',
        ]);

        // Reassign Sales head to an accounting-role employee.
        $accountingEmp = $this->makeEmployee($this->accountingHeadUser, 'Lina Accounting Head', $this->salesDept, '5270003001');
        $this->salesDept->update(['head_employee_id' => $accountingEmp->id]);
        User::resetSupplierScopeMemos();

        // Former head is immediately blocked (403); new accounting-role head can view, print, and decide.
        $this->actingAs($this->headUser)
            ->postJson(route('dept-head.approvals.approve', $claim))
            ->assertForbidden();

        $this->actingAs($this->accountingHeadUser)
            ->get(route('dept-head.approvals.show', $claim))
            ->assertOk()
            ->assertSee($claim->claim_number);

        $this->actingAs($this->accountingHeadUser)
            ->get(route('dept-head.approvals.voucher.print', $claim))
            ->assertOk()
            ->assertHeader('Content-Type', 'application/pdf');

        // Dynamic SoD: if claimant is promoted to Dept Head while pending, claimant still cannot self-approve.
        $this->salesDept->update(['head_employee_id' => $this->employee->id]);
        User::resetSupplierScopeMemos();

        try {
            app(GaDeptHeadApprovalService::class)->approve($claim->fresh(), $this->employeeUser);
            $this->fail('Promoted claimant must never self-approve.');
        } catch (AuthorizationException) {
            // Expected.
        }

        // Finance can approve the dynamically escalated claim.
        $approved = app(GaDeptHeadApprovalService::class)->approve($claim->fresh(), $this->finance);
        $this->assertSame(GaClaim::STATUS_READY_TO_PAY, $approved->status);
        $this->assertTrue($approved->dept_head_escalated);
    }

    public function test_idor_and_role_boundaries_block_cross_department_non_advance_and_non_heads(): void
    {
        $salesAdvance = app(GaClaimService::class)->submitClaim($this->employeeUser, [
            'claim_type' => GaClaim::TYPE_ADVANCE_PAYMENT,
            'advance_category' => GaClaim::ADVANCE_PERSONAL,
            'claim_date' => '2026-12-01',
            'amount' => '600000.00',
            'description' => 'Sales advance',
        ]);

        $salesTravel = app(GaClaimService::class)->submitClaim($this->employeeUser, [
            'claim_type' => GaClaim::TYPE_BUSINESS_TRAVEL,
            'claim_date' => '2026-12-01',
            'amount' => '400000.00',
            'description' => 'Sales travel',
        ], ['supporting' => [NativeFileFixtures::upload('tiket.pdf', 20)]]);

        // Cross-department head (Ops head) cannot view, print, approve, or reject Sales advance.
        $this->actingAs($this->otherHeadUser)->get(route('dept-head.approvals.show', $salesAdvance))->assertForbidden();
        $this->actingAs($this->otherHeadUser)->get(route('dept-head.approvals.voucher.print', $salesAdvance))->assertForbidden();
        $this->actingAs($this->otherHeadUser)->postJson(route('dept-head.approvals.approve', $salesAdvance))->assertForbidden();
        $this->actingAs($this->otherHeadUser)->postJson(route('dept-head.approvals.reject', $salesAdvance), ['reason' => 'No access'])->assertForbidden();

        // Sales head cannot open non-Advance claim through Dept Head approval endpoints.
        $this->actingAs($this->headUser)->get(route('dept-head.approvals.show', $salesTravel))->assertForbidden();

        // Non-head employee/purchasing/ga/supplier cannot access /dept-head/approvals.
        $supplier = $this->makeUser('supplier', 'PT Vendor');
        foreach ([$this->employeeUser, $this->qcUser, $this->purchasing, $this->ga, $supplier] as $actor) {
            $this->actingAs($actor)->get(route('dept-head.approvals.index'))->assertForbidden();
        }

        // Raw integer route key returns 404 (Hashids enforced).
        $this->actingAs($this->headUser)->get('/dept-head/approvals/'.$salesAdvance->id)->assertNotFound();

        // Finance emergency cancellation works on PENDING_DEPT_HEAD too.
        app(GaClaimCancellationService::class)->cancel($salesAdvance, $this->finance, 'Salah input oleh pemohon');
        $this->assertSame(GaClaim::STATUS_CANCELLED, $salesAdvance->fresh()->status);
        $this->assertSame(PaymentVoucher::STATUS_CANCELLED, $salesAdvance->paymentVoucher->fresh()->status);
    }

    public function test_advance_shortfall_does_not_require_dept_head_approval(): void
    {
        $advance = app(GaClaimService::class)->submitClaim($this->employeeUser, [
            'claim_type' => GaClaim::TYPE_ADVANCE_PAYMENT,
            'advance_category' => GaClaim::ADVANCE_PERSONAL,
            'claim_date' => '2026-12-01',
            'amount' => '1000000.00',
            'description' => 'Uang muka kunjungan',
        ]);
        app(GaDeptHeadApprovalService::class)->approve($advance, $this->headUser);
        $advance->forceFill(['status' => GaClaim::STATUS_PAID, 'paid_at' => now()])->save();

        $settlementService = app(GaAdvanceSettlementService::class);
        $settlementService->submit($this->employeeUser, $advance->fresh(), [
            'realization_amount' => '1300000.00',
            'shortfall_bank_account_id' => (int) $this->employee->activeBankAccounts()->value('id'),
        ], ['settlement_receipt' => [NativeFileFixtures::upload('nota.pdf', 20)]]);

        $verified = $settlementService->verify($this->finance, $advance->fresh(), true);
        $shortfall = $verified->shortfallClaim;

        $this->assertNotNull($shortfall);
        $this->assertTrue($shortfall->isAdvanceShortfall());
        $this->assertSame(GaClaim::STATUS_READY_TO_PAY, $shortfall->status);
        $this->assertTrue($shortfall->paymentVoucher->isFinal());
    }

    public function test_finance_can_reject_escalated_claim_from_payment_voucher_detail_and_invalid_return_to_is_rejected(): void
    {
        $claim = app(GaClaimService::class)->submitClaim($this->finance, [
            'employee_id' => $this->salesHead->id,
            'claim_type' => GaClaim::TYPE_ADVANCE_PAYMENT,
            'advance_category' => GaClaim::ADVANCE_PERSONAL,
            'claim_date' => '2026-12-01',
            'amount' => '950000.00',
            'description' => 'Pengajuan Dept Head untuk uji reject langsung',
        ], [], directToDrp: true);

        // Unallowlisted return_to target must fail validation rather than risking open redirect.
        $this->actingAs($this->finance)
            ->postJson(route('dept-head.approvals.approve', $claim), [
                'return_to' => 'https://evil.example.test',
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['return_to']);

        // Reject directly with return_to=payment_voucher redirects cleanly back to Payment Voucher detail.
        $this->actingAs($this->finance)
            ->postJson(route('dept-head.approvals.reject', $claim), [
                'reason' => 'Nominal perlu direvisi sesuai memo terbaru',
                'return_to' => 'payment_voucher',
            ])
            ->assertOk()
            ->assertJson(['redirect' => route('finance.payment-vouchers.show', $claim->paymentVoucher)]);

        $rejected = $claim->fresh('paymentVoucher');
        $this->assertSame(GaClaim::STATUS_CANCELLED, $rejected->status);
        $this->assertSame($this->finance->id, (int) $rejected->dept_head_rejected_by);
        $this->assertTrue($rejected->paymentVoucher->isCancelled());

        // Non-Finance Dept Head passing return_to=payment_voucher falls back to dept-head.approvals.show.
        $subordinateClaim = app(GaClaimService::class)->submitClaim($this->employeeUser, [
            'claim_type' => GaClaim::TYPE_ADVANCE_PAYMENT,
            'advance_category' => GaClaim::ADVANCE_PERSONAL,
            'claim_date' => '2026-12-01',
            'amount' => '450000.00',
            'description' => 'Uang muka operasional Sales',
        ]);

        $this->actingAs($this->headUser)
            ->postJson(route('dept-head.approvals.approve', $subordinateClaim), [
                'return_to' => 'payment_voucher',
            ])
            ->assertOk()
            ->assertJson(['redirect' => route('dept-head.approvals.show', $subordinateClaim)]);
    }
}
