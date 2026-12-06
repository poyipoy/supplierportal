<?php

namespace Tests\Feature\Department;

use App\Models\Department;
use App\Models\Employee;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class DepartmentHeadTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private Department $deptA;

    private Department $deptB;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = User::factory()->create([
            'role' => 'admin',
            'is_active' => true,
            'account_status' => User::ACCOUNT_STATUS_ACTIVE,
        ]);

        $this->deptA = Department::create(['name' => 'Production', 'is_active' => true]);
        $this->deptB = Department::create(['name' => 'Sales', 'is_active' => true]);
    }

    private function makeEmployee(?User $user, Department $department, bool $isActive = true, string $name = 'Employee'): Employee
    {
        return Employee::create([
            'user_id' => $user?->id,
            'name' => $name,
            'department_id' => $department->id,
            'department' => $department->name,
            'bank_name' => 'BCA',
            'account_number' => (string) random_int(1000000000, 9999999999),
            'account_holder_name' => $name,
            'is_active' => $isActive,
        ]);
    }

    public function test_head_is_optional_cross_department_and_can_head_multiple_departments(): void
    {
        $user = User::factory()->create([
            'role' => 'employee',
            'is_active' => true,
            'account_status' => User::ACCOUNT_STATUS_ACTIVE,
        ]);
        $headFromDeptA = $this->makeEmployee($user, $this->deptA, true, 'Manager A');

        // Assign employee from Dept A as head of Dept B (cross-department).
        $this->actingAs($this->admin)
            ->putJson(route('admin.departments.update', $this->deptB), [
                'name' => $this->deptB->name,
                'head_employee_id' => $headFromDeptA->hash,
            ])
            ->assertOk();

        // Assign same employee as head of Dept A as well (multi-department head).
        $this->actingAs($this->admin)
            ->putJson(route('admin.departments.update', $this->deptA), [
                'name' => $this->deptA->name,
                'head_employee_id' => $headFromDeptA->hash,
            ])
            ->assertOk();

        $this->assertSame($headFromDeptA->id, $this->deptA->fresh()->head_employee_id);
        $this->assertSame($headFromDeptA->id, $this->deptB->fresh()->head_employee_id);
        $this->assertTrue($this->deptA->fresh()->hasValidHead());
        $this->assertTrue($this->deptB->fresh()->hasValidHead());

        // Head can be cleared back to null.
        $this->actingAs($this->admin)
            ->putJson(route('admin.departments.update', $this->deptB), [
                'name' => $this->deptB->name,
                'head_employee_id' => '',
            ])
            ->assertOk();

        $this->assertNull($this->deptB->fresh()->head_employee_id);
        $this->assertFalse($this->deptB->fresh()->hasInvalidHead());
    }

    public function test_ineligible_candidates_are_rejected_as_department_head(): void
    {
        // 1. Employee without user account.
        $noUser = $this->makeEmployee(null, $this->deptA, true, 'No User');

        // 2. Inactive employee with active user.
        $activeUserForInactiveEmp = User::factory()->create([
            'role' => 'employee',
            'is_active' => true,
            'account_status' => User::ACCOUNT_STATUS_ACTIVE,
        ]);
        $inactiveEmp = $this->makeEmployee($activeUserForInactiveEmp, $this->deptA, false, 'Inactive Emp');

        // 3. Active employee with inactive user.
        $inactiveUser = User::factory()->create([
            'role' => 'employee',
            'is_active' => false,
            'account_status' => User::ACCOUNT_STATUS_ACTIVE,
        ]);
        $empWithInactiveUser = $this->makeEmployee($inactiveUser, $this->deptA, true, 'Inactive User');

        // 4. Active employee with non-ACTIVE account_status.
        $pendingUser = User::factory()->create([
            'role' => 'employee',
            'is_active' => true,
            'account_status' => User::ACCOUNT_STATUS_PENDING,
        ]);
        $empWithPendingUser = $this->makeEmployee($pendingUser, $this->deptA, true, 'Pending User');

        foreach ([$noUser, $inactiveEmp, $empWithInactiveUser, $empWithPendingUser] as $ineligible) {
            $this->actingAs($this->admin)
                ->postJson(route('admin.departments.store'), [
                    'name' => 'New Dept '.$ineligible->id,
                    'head_employee_id' => $ineligible->hash,
                ])
                ->assertUnprocessable()
                ->assertJsonValidationErrors('head_employee_id');
        }

        // Raw numeric ID is also rejected.
        $this->actingAs($this->admin)
            ->postJson(route('admin.departments.store'), [
                'name' => 'Raw Id Dept',
                'head_employee_id' => (string) $noUser->id,
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('head_employee_id');
    }

    public function test_deactivating_user_via_admin_marks_department_head_as_invalid(): void
    {
        $user = User::factory()->create([
            'role' => 'employee',
            'is_active' => true,
            'account_status' => User::ACCOUNT_STATUS_ACTIVE,
        ]);
        $head = $this->makeEmployee($user, $this->deptA, true, 'Head To Deactivate');

        $this->deptA->update(['head_employee_id' => $head->id]);
        $this->assertTrue($this->deptA->fresh()->hasValidHead());
        $this->assertFalse($this->deptA->fresh()->hasInvalidHead());

        // Simulates Admin -> Users deactivating the user directly (not blocked per default 2.2 #3).
        $user->forceFill(['is_active' => false])->save();

        $fresh = $this->deptA->fresh(['head.user']);
        $this->assertFalse($fresh->hasValidHead());
        $this->assertTrue($fresh->hasInvalidHead());

        // Rendered list and detail views surface the invalid-head marker.
        $this->actingAs($this->admin)
            ->get(route('admin.departments.index'))
            ->assertOk()
            ->assertSee(__('departments.status.invalid_head'));

        $this->actingAs($this->admin)
            ->get(route('admin.departments.show', $this->deptA))
            ->assertOk()
            ->assertSee(__('departments.status.invalid_head'));
    }
}
