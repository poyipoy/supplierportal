<?php

namespace Tests\Feature\Department;

use App\Exceptions\BusinessRuleException;
use App\Models\Department;
use App\Models\Employee;
use App\Models\LocalFinanceAuditLog;
use App\Models\User;
use App\Services\Ga\EmployeeAccountService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class DepartmentMembershipTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $purchasing;

    private User $finance;

    private User $ga;

    private Department $deptA;

    private Department $deptB;

    private Department $inactiveDept;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = User::factory()->create(['role' => 'admin', 'is_active' => true, 'account_status' => User::ACCOUNT_STATUS_ACTIVE]);
        $this->purchasing = User::factory()->create(['role' => 'purchasing', 'is_active' => true, 'account_status' => User::ACCOUNT_STATUS_ACTIVE]);
        $this->finance = User::factory()->create(['role' => 'finance', 'is_active' => true, 'account_status' => User::ACCOUNT_STATUS_ACTIVE]);
        $this->ga = User::factory()->create(['role' => 'ga', 'is_active' => true, 'account_status' => User::ACCOUNT_STATUS_ACTIVE]);

        $this->deptA = Department::create(['name' => 'Production', 'is_active' => true]);
        $this->deptB = Department::create(['name' => 'Sales', 'is_active' => true]);
        $this->inactiveDept = Department::create(['name' => 'Legacy Archived', 'is_active' => false]);
    }

    public function test_ga_must_pick_active_department_on_create_and_cannot_change_department_on_update(): void
    {
        // Reject inactive department on create.
        $this->actingAs($this->ga)
            ->postJson(route('ga.employees.store'), [
                'name' => 'Inactive Dept Emp',
                'department_id' => $this->inactiveDept->hash,
                'bank_name' => 'BCA',
                'account_number' => '1112223331',
                'account_holder_name' => 'Inactive Dept Emp',
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('department_id');

        // Reject raw integer department_id on create.
        $this->actingAs($this->ga)
            ->postJson(route('ga.employees.store'), [
                'name' => 'Raw Id Emp',
                'department_id' => (string) $this->deptA->id,
                'bank_name' => 'BCA',
                'account_number' => '1112223332',
                'account_holder_name' => 'Raw Id Emp',
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('department_id');

        // Active department succeeds and populates mirror.
        $this->actingAs($this->ga)
            ->post(route('ga.employees.store'), [
                'name' => 'Rudi Hartono',
                'department_id' => $this->deptA->hash,
                'bank_name' => 'BCA',
                'account_number' => '1112223333',
                'account_holder_name' => 'Rudi Hartono',
            ])
            ->assertRedirect(route('ga.employees.index'));

        $employee = Employee::where('name', 'Rudi Hartono')->firstOrFail();
        $this->assertSame($this->deptA->id, $employee->department_id);
        $this->assertSame('Production', $employee->department);

        // GA trying to change department via PUT receives 422.
        $this->actingAs($this->ga)
            ->putJson(route('ga.employees.update', $employee), [
                'name' => 'Rudi Hartono',
                'department_id' => $this->deptB->hash,
                'is_active' => 1,
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('department_id');

        $this->assertSame($this->deptA->id, $employee->fresh()->department_id);

        // GA editing name while omitting disabled department_id succeeds and keeps department.
        $this->actingAs($this->ga)
            ->put(route('ga.employees.update', $employee), [
                'name' => 'Rudi Hartono Sr',
                'is_active' => 1,
            ])
            ->assertRedirect(route('ga.employees.index'));

        $this->assertSame('Rudi Hartono Sr', $employee->fresh()->name);
        $this->assertSame($this->deptA->id, $employee->fresh()->department_id);
    }

    public function test_finance_can_move_employee_via_employee_form_and_purchasing_finance_admin_via_department_detail(): void
    {
        $employee = Employee::create([
            'name' => 'Dewi Lestari',
            'department_id' => $this->deptA->id,
            'department' => $this->deptA->name,
            'bank_name' => 'BCA',
            'account_number' => '4445556661',
            'account_holder_name' => 'Dewi Lestari',
            'is_active' => true,
        ]);

        // Finance moves employee via Employee Master edit form.
        $this->actingAs($this->finance)
            ->put(route('finance.employees.update', $employee), [
                'name' => 'Dewi Lestari',
                'department_id' => $this->deptB->hash,
                'is_active' => 1,
            ])
            ->assertRedirect(route('finance.employees.index'));

        $employee->refresh();
        $this->assertSame($this->deptB->id, $employee->department_id);
        $this->assertSame('Sales', $employee->department);

        $this->assertTrue(
            LocalFinanceAuditLog::where('auditable_type', Employee::class)
                ->where('auditable_id', $employee->id)
                ->where('action', 'employee_department_changed')
                ->where('actor_id', $this->finance->id)
                ->exists()
        );

        // Purchasing moves employee back via Department detail page.
        $this->actingAs($this->purchasing)
            ->postJson(route('purchasing.master-data.departments.members.store', $this->deptA), [
                'employee_id' => $employee->hash,
            ])
            ->assertOk();

        $employee->refresh();
        $this->assertSame($this->deptA->id, $employee->department_id);
        $this->assertSame('Production', $employee->department);

        $this->assertTrue(
            LocalFinanceAuditLog::where('auditable_type', Employee::class)
                ->where('auditable_id', $employee->id)
                ->where('action', 'employee_department_changed')
                ->where('actor_id', $this->purchasing->id)
                ->exists()
        );

        // Moving into an inactive department is refused.
        $this->actingAs($this->admin)
            ->postJson(route('admin.departments.members.store', $this->inactiveDept), [
                'employee_id' => $employee->hash,
            ])
            ->assertUnprocessable();

        $this->assertSame($this->deptA->id, $employee->fresh()->department_id);
    }

    public function test_activating_employee_in_inactive_department_is_refused(): void
    {
        $employee = Employee::create([
            'name' => 'Archived Member',
            'department_id' => $this->inactiveDept->id,
            'department' => $this->inactiveDept->name,
            'bank_name' => 'BCA',
            'account_number' => '7778889991',
            'account_holder_name' => 'Archived Member',
            'is_active' => false,
        ]);

        // Via toggle-status.
        $this->actingAs($this->finance)
            ->postJson(route('finance.employees.toggle-status', $employee), ['target_active' => 1])
            ->assertUnprocessable();

        $this->assertFalse($employee->fresh()->is_active);

        // Via update keeping the same inactive department.
        $this->actingAs($this->finance)
            ->putJson(route('finance.employees.update', $employee), [
                'name' => 'Archived Member',
                'department_id' => $this->inactiveDept->hash,
                'is_active' => 1,
            ])
            ->assertUnprocessable();

        $this->assertFalse($employee->fresh()->is_active);
    }

    public function test_deactivating_or_unlinking_account_of_department_head_is_refused(): void
    {
        $headUser = User::factory()->create([
            'role' => 'employee',
            'is_active' => true,
            'account_status' => User::ACCOUNT_STATUS_ACTIVE,
        ]);
        $headEmployee = Employee::create([
            'user_id' => $headUser->id,
            'name' => 'Kepala Bagian',
            'department_id' => $this->deptA->id,
            'department' => $this->deptA->name,
            'bank_name' => 'BCA',
            'account_number' => '2223334441',
            'account_holder_name' => 'Kepala Bagian',
            'is_active' => true,
        ]);
        $this->deptB->update(['head_employee_id' => $headEmployee->id]);

        // 1. Deactivate via toggle-status -> refused.
        $this->actingAs($this->finance)
            ->postJson(route('finance.employees.toggle-status', $headEmployee), ['target_active' => 0])
            ->assertUnprocessable();
        $this->assertTrue($headEmployee->fresh()->is_active);

        // 2. Deactivate via update -> refused.
        $this->actingAs($this->finance)
            ->putJson(route('finance.employees.update', $headEmployee), [
                'name' => 'Kepala Bagian',
                'department_id' => $this->deptA->hash,
                'is_active' => 0,
            ])
            ->assertUnprocessable();
        $this->assertTrue($headEmployee->fresh()->is_active);

        // 3. Unlink via update (account_mode=unlink) -> refused.
        $this->actingAs($this->finance)
            ->putJson(route('finance.employees.update', $headEmployee), [
                'name' => 'Kepala Bagian',
                'department_id' => $this->deptA->hash,
                'is_active' => 1,
                'account_mode' => EmployeeAccountService::MODE_UNLINK,
            ])
            ->assertUnprocessable();
        $this->assertSame($headUser->id, $headEmployee->fresh()->user_id);

        // 4. Unlink via update (account_mode=none) -> refused for head.
        $this->actingAs($this->finance)
            ->putJson(route('finance.employees.update', $headEmployee), [
                'name' => 'Kepala Bagian',
                'department_id' => $this->deptA->hash,
                'is_active' => 1,
                'account_mode' => EmployeeAccountService::MODE_NONE,
            ])
            ->assertUnprocessable();
        $this->assertSame($headUser->id, $headEmployee->fresh()->user_id);

        // 5. Direct service call EmployeeAccountService unlink -> refused.
        $this->expectException(BusinessRuleException::class);
        app(EmployeeAccountService::class)->applyAccountConfiguration(
            $headEmployee,
            ['account_mode' => EmployeeAccountService::MODE_UNLINK],
            $this->finance,
        );
    }

    public function test_employee_index_filters_by_department_hashid_and_rejects_raw_integer(): void
    {
        Employee::create([
            'name' => 'Alice Prod',
            'department_id' => $this->deptA->id,
            'department' => $this->deptA->name,
            'bank_name' => 'BCA',
            'account_number' => '1000000001',
            'account_holder_name' => 'Alice Prod',
            'is_active' => true,
        ]);
        Employee::create([
            'name' => 'Bob Sales',
            'department_id' => $this->deptB->id,
            'department' => $this->deptB->name,
            'bank_name' => 'BCA',
            'account_number' => '1000000002',
            'account_holder_name' => 'Bob Sales',
            'is_active' => true,
        ]);

        $this->actingAs($this->finance)
            ->get(route('finance.employees.index', ['department' => $this->deptA->hash]))
            ->assertOk()
            ->assertSee('Alice Prod')
            ->assertDontSee('Bob Sales');

        $this->actingAs($this->ga)
            ->get(route('ga.employees.index', ['department' => $this->deptB->hash]))
            ->assertOk()
            ->assertSee('Bob Sales')
            ->assertDontSee('Alice Prod');

        // Raw integer filter returns 404.
        $this->actingAs($this->finance)
            ->get(route('finance.employees.index', ['department' => (string) $this->deptA->id]))
            ->assertNotFound();

        // Array query & body params never trigger 500 Array-to-string conversion.
        $this->actingAs($this->finance)
            ->get(route('finance.employees.index', ['department' => [$this->deptA->hash]]))
            ->assertNotFound();

        $this->actingAs($this->finance)
            ->get(route('finance.employees.index', ['search' => ['Alice'], 'status' => ['active']]))
            ->assertOk();

        $this->actingAs($this->finance)
            ->postJson(route('finance.employees.store'), [
                'name' => 'Array Dept Emp',
                'department_id' => [$this->deptA->hash],
                'bank_name' => 'BCA',
                'account_number' => '1000000099',
                'account_holder_name' => 'Array Dept Emp',
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('department_id');
    }
}
