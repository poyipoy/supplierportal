<?php

namespace Tests\Feature\Department;

use App\Models\Department;
use App\Models\Employee;
use App\Models\GaClaim;
use App\Models\MasterDataAuditLog;
use App\Models\PaymentVoucher;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class DepartmentMasterTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = User::factory()->create([
            'role' => 'admin',
            'is_active' => true,
            'account_status' => User::ACCOUNT_STATUS_ACTIVE,
        ]);
    }

    public function test_create_normalizes_whitespace_rejects_case_insensitive_duplicates_and_writes_audit(): void
    {
        $this->actingAs($this->admin)
            ->postJson(route('admin.departments.store'), ['name' => '  Production   Line  '])
            ->assertCreated();

        $department = Department::where('name', 'Production Line')->first();
        $this->assertNotNull($department);
        $this->assertTrue($department->is_active);
        $this->assertSame($this->admin->id, $department->created_by);

        $this->assertDatabaseHas('master_data_audit_logs', [
            'entity_type' => MasterDataAuditLog::ENTITY_DEPARTMENT,
            'entity_id' => $department->id,
            'action' => MasterDataAuditLog::CREATED,
            'actor_id' => $this->admin->id,
        ]);

        // Duplicate with different casing and extra spaces must be rejected.
        $this->actingAs($this->admin)
            ->postJson(route('admin.departments.store'), ['name' => '  production   line '])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('name');
    }

    public function test_rename_syncs_employee_mirror_without_mutating_voucher_snapshot_and_writes_audit(): void
    {
        $department = Department::create(['name' => 'Production', 'is_active' => true]);

        $employee = Employee::create([
            'name' => 'Siti Aminah',
            'department_id' => $department->id,
            'department' => 'Production',
            'bank_name' => 'BCA',
            'account_number' => '9876543210',
            'account_holder_name' => 'Siti Aminah',
            'is_active' => true,
        ]);

        $voucher = PaymentVoucher::create([
            'voucher_number' => 'PV-REN-001',
            'voucher_date' => '2026-12-01',
            'source_department' => PaymentVoucher::DEPT_GA,
            'status' => PaymentVoucher::STATUS_FINAL,
            'payment_method' => PaymentVoucher::METHOD_BANK,
            'payee_type' => PaymentVoucher::PAYEE_EMPLOYEE,
            'payee_employee_id' => $employee->id,
            'payee_department_id' => $department->id,
            'payee_name_snapshot' => $employee->name,
            'payee_department_snapshot' => 'Production',
            'dpp_amount' => '100000.00',
            'ppn_amount' => '0.00',
            'pph_amount' => '0.00',
            'bank_fee' => '0.00',
            'net_amount' => '100000.00',
            'terbilang_snapshot' => 'Seratus Ribu Rupiah',
            'description' => 'Historical voucher',
            'created_by' => $this->admin->id,
            'issued_at' => now(),
        ]);

        $this->actingAs($this->admin)
            ->putJson(route('admin.departments.update', $department), [
                'name' => 'Manufacturing Ops',
            ])
            ->assertOk();

        $department->refresh();
        $employee->refresh();
        $voucher->refresh();

        $this->assertSame('Manufacturing Ops', $department->name);
        $this->assertSame('Manufacturing Ops', $employee->department);
        $this->assertSame('Production', $voucher->payee_department_snapshot);
        $this->assertSame($department->id, $voucher->payee_department_id);

        $this->assertDatabaseHas('master_data_audit_logs', [
            'entity_type' => MasterDataAuditLog::ENTITY_DEPARTMENT,
            'entity_id' => $department->id,
            'action' => MasterDataAuditLog::UPDATED,
        ]);
    }

    public function test_deactivate_is_refused_with_active_members_but_allowed_when_only_inactive_members_exist(): void
    {
        $department = Department::create(['name' => 'Quality', 'is_active' => true]);

        $employee = Employee::create([
            'name' => 'Andi Wijaya',
            'department_id' => $department->id,
            'department' => 'Quality',
            'bank_name' => 'BCA',
            'account_number' => '5555555555',
            'account_holder_name' => 'Andi Wijaya',
            'is_active' => true,
        ]);

        // Refused while an active member exists.
        $this->actingAs($this->admin)
            ->patchJson(route('admin.departments.status', $department), ['is_active' => false])
            ->assertUnprocessable();

        $this->assertTrue($department->fresh()->is_active);

        // Once all members are inactive, deactivation succeeds.
        $employee->update(['is_active' => false]);

        $this->actingAs($this->admin)
            ->patchJson(route('admin.departments.status', $department), ['is_active' => false])
            ->assertOk();

        $this->assertFalse($department->fresh()->is_active);

        $this->assertDatabaseHas('master_data_audit_logs', [
            'entity_type' => MasterDataAuditLog::ENTITY_DEPARTMENT,
            'entity_id' => $department->id,
            'action' => MasterDataAuditLog::STATUS_CHANGED,
        ]);
    }

    public function test_guarded_delete_refuses_when_referenced_by_employee_claim_voucher_or_head_and_audits_refusal(): void
    {
        $otherDept = Department::create(['name' => 'Other', 'is_active' => true]);
        $deptWithEmployee = Department::create(['name' => 'Ref Employee', 'is_active' => true]);
        $deptWithClaim = Department::create(['name' => 'Ref Claim', 'is_active' => true]);
        $deptWithVoucher = Department::create(['name' => 'Ref Voucher', 'is_active' => true]);
        $deptWithHead = Department::create(['name' => 'Ref Head', 'is_active' => true]);
        $unusedDept = Department::create(['name' => 'Unused Dept', 'is_active' => true]);

        $headUser = User::factory()->create([
            'role' => 'employee',
            'is_active' => true,
            'account_status' => User::ACCOUNT_STATUS_ACTIVE,
        ]);

        $empInOther = Employee::create([
            'user_id' => $headUser->id,
            'name' => 'Head Person',
            'department_id' => $otherDept->id,
            'department' => 'Other',
            'bank_name' => 'BCA',
            'account_number' => '1112223334',
            'account_holder_name' => 'Head Person',
            'is_active' => true,
        ]);

        $deptWithHead->update(['head_employee_id' => $empInOther->id]);

        Employee::create([
            'name' => 'Member One',
            'department_id' => $deptWithEmployee->id,
            'department' => 'Ref Employee',
            'bank_name' => 'BCA',
            'account_number' => '1112223335',
            'account_holder_name' => 'Member One',
            'is_active' => false,
        ]);

        GaClaim::create([
            'claim_number' => 'CLM-DEL-001',
            'employee_id' => $empInOther->id,
            'department_id' => $deptWithClaim->id,
            'claim_type' => GaClaim::TYPE_REIMBURSE_CLAIM,
            'claim_date' => '2026-12-01',
            'amount' => '100000.00',
            'status' => GaClaim::STATUS_SUBMITTED,
            'revision_number' => 1,
            'submitted_by' => $this->admin->id,
            'submitted_at' => now(),
        ]);

        PaymentVoucher::create([
            'voucher_number' => 'PV-DEL-001',
            'voucher_date' => '2026-12-01',
            'source_department' => PaymentVoucher::DEPT_GA,
            'status' => PaymentVoucher::STATUS_FINAL,
            'payment_method' => PaymentVoucher::METHOD_BANK,
            'payee_type' => PaymentVoucher::PAYEE_EMPLOYEE,
            'payee_employee_id' => $empInOther->id,
            'payee_department_id' => $deptWithVoucher->id,
            'payee_name_snapshot' => $empInOther->name,
            'payee_department_snapshot' => 'Ref Voucher',
            'dpp_amount' => '100000.00',
            'ppn_amount' => '0.00',
            'pph_amount' => '0.00',
            'bank_fee' => '0.00',
            'net_amount' => '100000.00',
            'terbilang_snapshot' => 'Seratus Ribu Rupiah',
            'description' => 'Ref voucher',
            'created_by' => $this->admin->id,
            'issued_at' => now(),
        ]);

        foreach ([$deptWithEmployee, $deptWithClaim, $deptWithVoucher, $deptWithHead] as $referenced) {
            $this->actingAs($this->admin)
                ->deleteJson(route('admin.departments.destroy', $referenced))
                ->assertUnprocessable();

            $this->assertDatabaseHas('departments', ['id' => $referenced->id]);
            $this->assertDatabaseHas('master_data_audit_logs', [
                'entity_type' => MasterDataAuditLog::ENTITY_DEPARTMENT,
                'entity_id' => $referenced->id,
                'action' => MasterDataAuditLog::DELETE_REFUSED,
            ]);
        }

        // Unused department can be permanently deleted and writes a deleted audit log.
        $unusedId = $unusedDept->id;
        $this->actingAs($this->admin)
            ->deleteJson(route('admin.departments.destroy', $unusedDept))
            ->assertOk();

        $this->assertDatabaseMissing('departments', ['id' => $unusedId]);
        $this->assertDatabaseHas('master_data_audit_logs', [
            'entity_type' => MasterDataAuditLog::ENTITY_DEPARTMENT,
            'entity_id' => $unusedId,
            'action' => MasterDataAuditLog::DELETED,
        ]);
    }
}
