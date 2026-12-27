<?php

namespace Tests\Feature\Ga;

use App\Models\Department;
use App\Models\Employee;
use App\Models\LocalFinanceAuditLog;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class EmployeeAccountProvisioningTest extends TestCase
{
    use RefreshDatabase;

    private User $ga;

    private User $finance;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->ga = User::factory()->create([
            'name' => 'GA Staff',
            'role' => 'ga',
            'is_active' => true,
            'account_status' => User::ACCOUNT_STATUS_ACTIVE,
        ]);

        $this->finance = User::factory()->create([
            'name' => 'Finance Staff',
            'role' => 'finance',
            'is_active' => true,
            'account_status' => User::ACCOUNT_STATUS_ACTIVE,
        ]);

        $this->admin = User::factory()->create([
            'name' => 'Admin Staff',
            'role' => 'admin',
            'is_active' => true,
            'account_status' => User::ACCOUNT_STATUS_ACTIVE,
        ]);
    }

    public function test_ga_can_create_employee_with_new_personal_employee_account(): void
    {
        $engineering = Department::create(['name' => 'Engineering', 'is_active' => true]);

        $response = $this->actingAs($this->ga)->post(route('ga.employees.store'), [
            'name' => 'Dedi Kurniawan',
            'department_id' => $engineering->hash,
            'bank_name' => 'BANK BCA',
            'account_number' => '5220011223',
            'account_holder_name' => 'Dedi Kurniawan',
            'account_mode' => 'create_new',
            'account_email' => 'dedi.kurniawan@astradaido.co.id',
            'account_password' => 'StrongPass#2026!',
            'account_password_confirmation' => 'StrongPass#2026!',
        ]);

        $response->assertRedirect(route('ga.employees.index'));

        $employee = Employee::where('name', 'Dedi Kurniawan')->firstOrFail();
        $this->assertNotNull($employee->user_id);

        $user = User::findOrFail($employee->user_id);
        $this->assertSame('employee', $user->role);
        $this->assertSame('dedi.kurniawan@astradaido.co.id', $user->email);
        $this->assertTrue($user->is_active);
        $this->assertSame(User::ACCOUNT_STATUS_ACTIVE, $user->account_status);
        $this->assertTrue((bool) $user->must_change_password);
        $this->assertTrue(Hash::check('StrongPass#2026!', $user->password));

        $this->assertTrue(
            LocalFinanceAuditLog::where('auditable_type', Employee::class)
                ->where('auditable_id', $employee->id)
                ->where('action', 'employee_account_provisioned')
                ->exists()
        );
    }

    public function test_finance_can_manage_employee_master_and_link_existing_internal_staff_account(): void
    {
        $qcDept = Department::create(['name' => 'Quality Control', 'is_active' => true]);

        $qcUser = User::factory()->create([
            'name' => 'Hendra QC',
            'email' => 'hendra.qc@astradaido.co.id',
            'role' => 'qc',
            'is_active' => true,
            'account_status' => User::ACCOUNT_STATUS_ACTIVE,
        ]);

        $this->actingAs($this->finance)
            ->get(route('finance.employees.index'))
            ->assertOk()
            ->assertSee('data-lookup-entity="users"', false);

        $this->actingAs($this->finance)
            ->getJson(route('ui.lookups.index', [
                'entity' => 'users',
                'context' => 'unlinked',
                'search' => 'hendra.qc',
            ]))
            ->assertOk()
            ->assertSee('hendra.qc@astradaido.co.id');

        $response = $this->actingAs($this->finance)->post(route('finance.employees.store'), [
            'name' => 'Hendra QC',
            'department_id' => $qcDept->hash,
            'bank_name' => 'BANK MANDIRI',
            'account_number' => '1560009988776',
            'account_holder_name' => 'Hendra QC',
            'account_mode' => 'link_existing',
            'linked_user_id' => $qcUser->id,
        ]);

        $response->assertRedirect(route('finance.employees.index'));

        $employee = Employee::where('user_id', $qcUser->id)->firstOrFail();
        $this->assertSame('Quality Control', $employee->department);
        $this->assertSame($qcDept->id, $employee->department_id);
        $this->assertSame('qc', $qcUser->fresh()->role);

        // Finance can also update employee bank details when not frozen by active claims
        $this->actingAs($this->finance)->put(route('finance.employees.update', $employee), [
            'name' => 'Hendra QC',
            'department_id' => $qcDept->hash,
            'bank_name' => 'BANK BCA',
            'account_number' => '7778889990',
            'account_holder_name' => 'Hendra QC',
            'is_active' => 1,
            'account_mode' => 'keep',
        ])->assertRedirect(route('finance.employees.index'));

        $this->assertSame('BANK BCA', $employee->fresh()->bank_name);
    }

    public function test_one_to_one_constraint_rejects_linking_already_linked_user_or_supplier_user(): void
    {
        $gaDept = Department::create(['name' => 'GA', 'is_active' => true]);

        $purchasingUser = User::factory()->create([
            'name' => 'Rina Purchasing',
            'role' => 'purchasing',
            'is_active' => true,
            'account_status' => User::ACCOUNT_STATUS_ACTIVE,
        ]);

        $supplierUser = User::factory()->create([
            'name' => 'External Supplier',
            'role' => 'supplier',
            'is_active' => true,
            'account_status' => User::ACCOUNT_STATUS_ACTIVE,
        ]);

        Employee::create([
            'user_id' => $purchasingUser->id,
            'name' => 'Rina Purchasing',
            'department' => 'Purchasing',
            'bank_name' => 'BANK BCA',
            'account_number' => '1234567890',
            'account_holder_name' => 'Rina Purchasing',
            'is_active' => true,
        ]);

        // Duplicate link to another employee must fail validation
        $this->actingAs($this->ga)
            ->from(route('ga.employees.index'))
            ->post(route('ga.employees.store'), [
                'name' => 'Other Staff',
                'department_id' => $gaDept->hash,
                'bank_name' => 'BANK BCA',
                'account_number' => '0987654321',
                'account_holder_name' => 'Other Staff',
                'account_mode' => 'link_existing',
                'linked_user_id' => $purchasingUser->id,
            ])
            ->assertSessionHasErrors('linked_user_id');

        // Linking a supplier account must fail validation
        $this->actingAs($this->ga)
            ->from(route('ga.employees.index'))
            ->post(route('ga.employees.store'), [
                'name' => 'Supplier Fake Employee',
                'department_id' => $gaDept->hash,
                'bank_name' => 'BANK BCA',
                'account_number' => '0987654321',
                'account_holder_name' => 'Supplier Fake',
                'account_mode' => 'link_existing',
                'linked_user_id' => $supplierUser->id,
            ])
            ->assertSessionHasErrors('linked_user_id');
    }

    public function test_deactivating_employee_disables_dedicated_employee_login_but_preserves_operational_staff_login(): void
    {
        $production = Department::create(['name' => 'Production', 'is_active' => true]);
        $qcDept = Department::create(['name' => 'QC', 'is_active' => true]);

        $dedicatedUser = User::factory()->create([
            'role' => 'employee',
            'is_active' => true,
            'account_status' => User::ACCOUNT_STATUS_ACTIVE,
            'auth_session_version' => 1,
        ]);
        $dedicatedEmp = Employee::create([
            'user_id' => $dedicatedUser->id,
            'name' => 'Dedicated Staff',
            'department_id' => $production->id,
            'department' => 'Production',
            'bank_name' => 'BANK BCA',
            'account_number' => '1111222233',
            'account_holder_name' => 'Dedicated Staff',
            'is_active' => true,
        ]);

        $qcUser = User::factory()->create([
            'role' => 'qc',
            'is_active' => true,
            'account_status' => User::ACCOUNT_STATUS_ACTIVE,
        ]);
        $qcEmp = Employee::create([
            'user_id' => $qcUser->id,
            'name' => 'QC Staff',
            'department_id' => $qcDept->id,
            'department' => 'QC',
            'bank_name' => 'BANK BCA',
            'account_number' => '4444555566',
            'account_holder_name' => 'QC Staff',
            'is_active' => true,
        ]);

        // Toggle dedicated employee off -> dedicated user is deactivated and session version bumped
        $this->actingAs($this->ga)->post(route('ga.employees.toggle-status', $dedicatedEmp))->assertRedirect();
        $this->assertFalse($dedicatedEmp->fresh()->is_active);
        $this->assertFalse((bool) $dedicatedUser->fresh()->is_active);
        $this->assertGreaterThan(1, (int) $dedicatedUser->fresh()->auth_session_version);

        // Toggle dedicated employee back on -> dedicated user is reactivated
        $this->actingAs($this->ga)->post(route('ga.employees.toggle-status', $dedicatedEmp))->assertRedirect();
        $this->assertTrue($dedicatedEmp->fresh()->is_active);
        $this->assertTrue((bool) $dedicatedUser->fresh()->is_active);

        // Toggle QC employee off -> employee is inactive for claims, but QC login remains active
        $this->actingAs($this->ga)->post(route('ga.employees.toggle-status', $qcEmp))->assertRedirect();
        $this->assertFalse($qcEmp->fresh()->is_active);
        $this->assertTrue((bool) $qcUser->fresh()->is_active);
    }

    public function test_employee_index_renders_accessible_toggle_form_and_confirmation_attributes(): void
    {
        $employee = Employee::create([
            'name' => 'Toggle UI Employee',
            'department' => 'Operations',
            'bank_name' => 'BANK BCA',
            'account_number' => '1234509876',
            'account_holder_name' => 'Toggle UI Employee',
            'is_active' => true,
        ]);

        $gaResponse = $this->actingAs($this->ga)->get(route('ga.employees.index'));
        $gaResponse->assertOk();
        $gaResponse->assertSee('name="target_active" value="0"', false);
        $gaResponse->assertSee('data-employee-toggle-confirm', false);
        $gaResponse->assertSee('data-track-unsaved="false"', false);
        $gaResponse->assertDontSee('onsubmit="event.preventDefault();', false);

        $financeResponse = $this->actingAs($this->finance)->get(route('finance.employees.index'));
        $financeResponse->assertOk();
        $financeResponse->assertSee(route('finance.employees.toggle-status', $employee), false);
        $financeResponse->assertSee('data-employee-toggle-confirm', false);
    }

    public function test_employee_create_and_edit_modals_use_scrollable_dialogs_and_accessible_headings(): void
    {
        $employee = Employee::create([
            'name' => 'Scroll Modal Employee',
            'department' => 'Logistics',
            'bank_name' => 'BCA',
            'account_number' => '5220804200',
            'account_holder_name' => 'Scroll Modal Employee',
            'is_active' => true,
        ]);

        $response = $this->actingAs($this->ga)->get(route('ga.employees.index'));
        $response->assertOk();
        $html = $response->getContent();

        $this->assertMatchesRegularExpression(
            '/<dialog[^>]*id="editEmployeeModalDynamic"[^>]*>\s*<div class="modal-dialog modal-dialog-centered modal-dialog-scrollable">/s',
            $html
        );
        $this->assertMatchesRegularExpression(
            '/<dialog[^>]*id="addEmployeeModal"[^>]*>\s*<div class="modal-dialog modal-dialog-centered modal-dialog-scrollable">/s',
            $html
        );
        $this->assertMatchesRegularExpression(
            '/<h2 id="editEmployeeModalDynamicTitle" class="modal-title\b/',
            $html
        );
        $this->assertMatchesRegularExpression(
            '/<h2 id="addEmployeeModalTitle" class="modal-title\b/',
            $html
        );
        $this->assertDoesNotMatchRegularExpression('/<h5[^>]*id="(?:editEmployeeModalTitle|addEmployeeModalTitle)/', $html);
        $this->assertStringNotContainsString('data-employee-hash=', $html);
        $this->assertStringContainsString($employee->hash, $html);
    }

    public function test_failed_dynamic_edit_restores_only_the_target_dialog_even_outside_the_current_grid_window(): void
    {
        $department = Department::create(['name' => 'Operations Recovery', 'is_active' => true]);
        $employee = Employee::create([
            'name' => 'Filtered Employee',
            'department_id' => $department->id,
            'bank_name' => 'BCA',
            'account_number' => '1234567890',
            'account_holder_name' => 'Filtered Employee',
            'is_active' => true,
        ]);
        $list = route('ga.employees.index', ['search' => 'Absent from this window']);

        $this->actingAs($this->ga)
            ->from($list)
            ->put(route('ga.employees.update', $employee), [
                'name' => '',
                'npk' => 'RETRY-123',
                'is_active' => '1',
                '_employee_modal' => 'edit_'.$employee->hash,
            ])
            ->assertRedirect($list)
            ->assertSessionHasErrors('name');

        $response = $this->get($list)->assertOk();
        $response->assertSee('data-reopen-employee-modal="#editEmployeeModal-'.$employee->id.'"', false);
        $response->assertSee('value="RETRY-123"', false);
        $this->assertSame(1, substr_count($response->getContent(), 'data-employee-hash='));
        $this->assertSame('Filtered Employee', $employee->fresh()->name);
    }

    public function test_toggle_status_honors_explicit_target_active_and_refuses_stale_mismatch(): void
    {
        $warehouse = Department::create(['name' => 'Warehouse', 'is_active' => true]);

        $dedicatedUser = User::factory()->create([
            'role' => 'employee',
            'is_active' => true,
            'account_status' => User::ACCOUNT_STATUS_ACTIVE,
            'auth_session_version' => 1,
        ]);
        $employee = Employee::create([
            'user_id' => $dedicatedUser->id,
            'name' => 'Budi Santoso',
            'department_id' => $warehouse->id,
            'department' => 'Warehouse',
            'bank_name' => 'BANK BCA',
            'account_number' => '7777888899',
            'account_holder_name' => 'Budi Santoso',
            'is_active' => true,
        ]);

        // Initial deactivation without HTTP Referer redirects to index fallback and renders role="status" banner
        $deactivateResponse = $this->actingAs($this->ga)
            ->post(route('ga.employees.toggle-status', $employee), ['target_active' => '0']);
        $deactivateResponse->assertRedirect(route('ga.employees.index'));
        $deactivateResponse->assertSessionHas('success');

        $this->actingAs($this->ga)
            ->get(route('ga.employees.index'))
            ->assertOk()
            ->assertSee('role="status"', false);

        $this->assertFalse((bool) $employee->fresh()->is_active);
        $this->assertFalse((bool) $dedicatedUser->fresh()->is_active);
        $this->assertDatabaseHas('local_finance_audit_logs', [
            'auditable_type' => Employee::class,
            'auditable_id' => $employee->id,
            'action' => 'employee_deactivated',
        ]);

        $auditCountBeforeStale = LocalFinanceAuditLog::where('auditable_type', Employee::class)
            ->where('auditable_id', $employee->id)
            ->count();

        // Stale tab repeating target_active=0 must NOT re-activate employee or linked user
        $staleResponse = $this->actingAs($this->ga)
            ->from(route('ga.employees.index'))
            ->post(route('ga.employees.toggle-status', $employee), ['target_active' => '0']);
        $staleResponse->assertRedirect(route('ga.employees.index'));
        $staleResponse->assertSessionHas('error');

        $this->actingAs($this->ga)
            ->get(route('ga.employees.index'))
            ->assertOk()
            ->assertSee('role="alert"', false);

        $this->assertFalse((bool) $employee->fresh()->is_active);
        $this->assertFalse((bool) $dedicatedUser->fresh()->is_active);
        $this->assertSame(
            $auditCountBeforeStale,
            LocalFinanceAuditLog::where('auditable_type', Employee::class)
                ->where('auditable_id', $employee->id)
                ->count()
        );

        // JSON request with stale target_active=0 returns HTTP 422 cleanly
        $this->actingAs($this->ga)
            ->postJson(route('ga.employees.toggle-status', $employee), ['target_active' => '0'])
            ->assertStatus(422)
            ->assertJson(['success' => false]);

        // Invalid boolean value is rejected cleanly
        $this->actingAs($this->ga)
            ->from(route('ga.employees.index'))
            ->post(route('ga.employees.toggle-status', $employee), ['target_active' => 'invalid'])
            ->assertSessionHasErrors('target_active');

        // Finance reactivation with target_active=1 succeeds and audits actor
        $this->actingAs($this->finance)
            ->from(route('finance.employees.index'))
            ->post(route('finance.employees.toggle-status', $employee), ['target_active' => '1'])
            ->assertRedirect(route('finance.employees.index'))
            ->assertSessionHas('success');

        $this->assertTrue((bool) $employee->fresh()->is_active);
        $this->assertTrue((bool) $dedicatedUser->fresh()->is_active);
        $this->assertDatabaseHas('local_finance_audit_logs', [
            'auditable_type' => Employee::class,
            'auditable_id' => $employee->id,
            'action' => 'employee_activated',
            'actor_id' => $this->finance->id,
        ]);
    }

    public function test_toggle_status_falls_back_to_matching_prefix_index_without_referer(): void
    {
        $employee = Employee::create([
            'name' => 'Fallback Prefix Employee',
            'department' => 'Finance',
            'bank_name' => 'BANK BCA',
            'account_number' => '8888777766',
            'account_holder_name' => 'Fallback Prefix Employee',
            'is_active' => true,
        ]);

        $this->actingAs($this->finance)
            ->post(route('finance.employees.toggle-status', $employee), ['target_active' => '0'])
            ->assertRedirect(route('finance.employees.index'))
            ->assertSessionHas('success');
    }

    public function test_unauthorized_roles_cannot_toggle_employee_status(): void
    {
        $employee = Employee::create([
            'name' => 'Protected Employee',
            'department' => 'Logistics',
            'bank_name' => 'BANK BCA',
            'account_number' => '9999000011',
            'account_holder_name' => 'Protected Employee',
            'is_active' => true,
        ]);

        foreach (['employee', 'purchasing', 'qc', 'supplier'] as $role) {
            $unauthorized = User::factory()->create([
                'role' => $role,
                'is_active' => true,
                'account_status' => User::ACCOUNT_STATUS_ACTIVE,
            ]);

            $this->actingAs($unauthorized)
                ->post(route('ga.employees.toggle-status', $employee), ['target_active' => '0'])
                ->assertForbidden();

            $this->actingAs($unauthorized)
                ->post(route('finance.employees.toggle-status', $employee), ['target_active' => '0'])
                ->assertForbidden();
        }

        $this->assertTrue((bool) $employee->fresh()->is_active);
    }

    public function test_updating_employee_with_keep_or_unlink_ignores_stale_account_fields(): void
    {
        $qcDept = Department::create(['name' => 'Quality Control', 'is_active' => true]);

        $existingUser = User::factory()->create([
            'role' => 'qc',
            'is_active' => true,
            'account_status' => User::ACCOUNT_STATUS_ACTIVE,
        ]);

        $employee = Employee::create([
            'user_id' => $existingUser->id,
            'name' => 'Staff Aktif',
            'department_id' => $qcDept->id,
            'department' => 'Quality Control',
            'bank_name' => 'BANK BCA',
            'account_number' => '6667778889',
            'account_holder_name' => 'Staff Aktif',
            'is_active' => true,
        ]);

        // Deactivate the linked user out-of-band, then edit employee name with account_mode=keep
        // while still carrying the pre-selected linked_user_id and a duplicate account_email in payload.
        $existingUser->forceFill(['is_active' => false])->save();

        $this->actingAs($this->ga)
            ->put(route('ga.employees.update', $employee), [
                'name' => 'Staff Aktif Updated',
                'bank_name' => 'BANK BCA',
                'account_number' => '6667778889',
                'account_holder_name' => 'Staff Aktif',
                'is_active' => 1,
                'account_mode' => 'keep',
                'linked_user_id' => $existingUser->id,
                'account_email' => $existingUser->email,
                'account_password' => 'short',
            ])
            ->assertRedirect(route('ga.employees.index'))
            ->assertSessionHasNoErrors();

        $this->assertSame('Staff Aktif Updated', $employee->fresh()->name);
        $this->assertSame('Quality Control', $employee->fresh()->department);
        $this->assertSame($existingUser->id, $employee->fresh()->user_id);

        // Unlinking also ignores stale linked_user_id cleanly
        $this->actingAs($this->ga)
            ->put(route('ga.employees.update', $employee), [
                'name' => 'Staff Aktif Updated',
                'bank_name' => 'BANK BCA',
                'account_number' => '6667778889',
                'account_holder_name' => 'Staff Aktif',
                'is_active' => 1,
                'account_mode' => 'unlink',
                'linked_user_id' => $existingUser->id,
            ])
            ->assertRedirect(route('ga.employees.index'))
            ->assertSessionHasNoErrors();

        $this->assertNull($employee->fresh()->user_id);
    }
}
