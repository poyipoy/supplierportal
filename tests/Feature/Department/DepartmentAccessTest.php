<?php

namespace Tests\Feature\Department;

use App\Models\Department;
use App\Models\Employee;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class DepartmentAccessTest extends TestCase
{
    use RefreshDatabase;

    private function makeUser(string $role, bool $isActive = true): User
    {
        return User::factory()->create([
            'role' => $role,
            'is_active' => $isActive,
            'account_status' => User::ACCOUNT_STATUS_ACTIVE,
        ]);
    }

    public function test_allowed_roles_can_manage_departments_in_their_route_prefix(): void
    {
        $department = Department::create(['name' => 'Production', 'is_active' => true]);
        $target = Department::create(['name' => 'Sales', 'is_active' => true]);
        $employee = Employee::create([
            'name' => 'Budi Santoso',
            'department_id' => $department->id,
            'department' => $department->name,
            'bank_name' => 'BCA',
            'account_number' => '1234567890',
            'account_holder_name' => 'Budi Santoso',
            'is_active' => true,
        ]);

        $matrix = [
            ['role' => 'admin', 'prefix' => 'admin.departments'],
            ['role' => 'purchasing', 'prefix' => 'purchasing.master-data.departments'],
            ['role' => 'finance', 'prefix' => 'finance.departments'],
        ];

        foreach ($matrix as $entry) {
            $actor = $this->makeUser($entry['role']);
            $prefix = $entry['prefix'];

            $this->actingAs($actor)->get(route($prefix.'.index'))->assertOk()->assertSee('data-adasi-ag-grid', false)->assertSee('departments.index', false);
            $this->actingAs($actor)->getJson(route($prefix.'.grid-data'))->assertOk()->assertSee('Production');
            $this->actingAs($actor)->get(route($prefix.'.show', $department))->assertOk()->assertSee('data-adasi-ag-grid', false)->assertSee('departments.members', false);
            $this->actingAs($actor)->getJson(route($prefix.'.members.grid-data', $department))->assertOk()->assertSee('Budi Santoso');
            $this->actingAs($actor)->getJson(route($prefix.'.index'))->assertOk();
            $this->actingAs($actor)->getJson(route($prefix.'.show', $department))->assertOk();

            $createdName = 'Dept '.ucfirst($entry['role']);
            $this->actingAs($actor)
                ->postJson(route($prefix.'.store'), ['name' => $createdName])
                ->assertCreated();

            $created = Department::where('name', $createdName)->firstOrFail();

            $this->actingAs($actor)
                ->putJson(route($prefix.'.update', $created), ['name' => $createdName.' Updated'])
                ->assertOk();

            $this->actingAs($actor)
                ->patchJson(route($prefix.'.status', $created), ['is_active' => false])
                ->assertOk();

            $this->actingAs($actor)
                ->patchJson(route($prefix.'.status', $created), ['is_active' => true])
                ->assertOk();

            $this->actingAs($actor)
                ->postJson(route($prefix.'.members.store', $target), ['employee_id' => $employee->hash])
                ->assertOk();

            // Move back so next iteration works cleanly.
            $this->actingAs($actor)
                ->postJson(route($prefix.'.members.store', $department), ['employee_id' => $employee->hash])
                ->assertOk();

            $this->actingAs($actor)
                ->deleteJson(route($prefix.'.destroy', $created))
                ->assertOk();
        }
    }

    public function test_unauthorized_roles_receive_403_across_all_department_prefixes(): void
    {
        $department = Department::create(['name' => 'Production', 'is_active' => true]);
        $employee = Employee::create([
            'name' => 'Budi Santoso',
            'department_id' => $department->id,
            'department' => $department->name,
            'bank_name' => 'BCA',
            'account_number' => '1234567890',
            'account_holder_name' => 'Budi Santoso',
            'is_active' => true,
        ]);

        $deniedRoles = ['ga', 'qc', 'accounting', 'supplier', 'employee'];
        $prefixes = ['admin.departments', 'purchasing.master-data.departments', 'finance.departments'];

        foreach ($deniedRoles as $role) {
            $actor = $this->makeUser($role);

            foreach ($prefixes as $prefix) {
                $this->actingAs($actor)->get(route($prefix.'.index'))->assertForbidden();
                $this->actingAs($actor)->get(route($prefix.'.show', $department))->assertForbidden();
                $this->actingAs($actor)->post(route($prefix.'.store'), ['name' => 'Blocked'])->assertForbidden();
                $this->actingAs($actor)->put(route($prefix.'.update', $department), ['name' => 'Blocked'])->assertForbidden();
                $this->actingAs($actor)->patch(route($prefix.'.status', $department), ['is_active' => false])->assertForbidden();
                $this->actingAs($actor)->delete(route($prefix.'.destroy', $department))->assertForbidden();
                $this->actingAs($actor)->post(route($prefix.'.members.store', $department), ['employee_id' => $employee->hash])->assertForbidden();
            }
        }
    }

    public function test_policy_allows_only_active_admin_purchasing_and_finance(): void
    {
        $department = Department::create(['name' => 'Production', 'is_active' => true]);

        foreach (['admin', 'purchasing', 'finance'] as $role) {
            $user = $this->makeUser($role, true);
            $this->assertTrue($user->can('viewAny', Department::class));
            $this->assertTrue($user->can('view', $department));
            $this->assertTrue($user->can('create', Department::class));
            $this->assertTrue($user->can('update', $department));
            $this->assertTrue($user->can('toggleStatus', $department));
            $this->assertTrue($user->can('delete', $department));
            $this->assertTrue($user->can('manageMembers', $department));

            $inactive = $this->makeUser($role, false);
            $this->assertFalse($inactive->can('viewAny', Department::class));
            $this->assertFalse($inactive->can('manageMembers', $department));
        }

        foreach (['ga', 'qc', 'accounting', 'supplier', 'employee'] as $role) {
            $user = $this->makeUser($role, true);
            $this->assertFalse($user->can('viewAny', Department::class));
            $this->assertFalse($user->can('view', $department));
            $this->assertFalse($user->can('create', Department::class));
            $this->assertFalse($user->can('update', $department));
            $this->assertFalse($user->can('toggleStatus', $department));
            $this->assertFalse($user->can('delete', $department));
            $this->assertFalse($user->can('manageMembers', $department));
        }
    }

    public function test_raw_numeric_department_id_in_url_returns_404(): void
    {
        $admin = $this->makeUser('admin');
        $department = Department::create(['name' => 'Production', 'is_active' => true]);

        $this->actingAs($admin)
            ->getJson('/admin/departments/'.$department->id)
            ->assertNotFound();

        $this->actingAs($admin)
            ->putJson('/admin/departments/'.$department->id, ['name' => 'Hacked'])
            ->assertNotFound();

        $this->actingAs($admin)
            ->getJson(route('admin.departments.show', $department))
            ->assertOk();
    }

    public function test_unauthenticated_requests_redirect_to_login(): void
    {
        $this->get(route('admin.departments.index'))->assertRedirect(route('login'));
        $this->get(route('purchasing.master-data.departments.index'))->assertRedirect(route('login'));
        $this->get(route('finance.departments.index'))->assertRedirect(route('login'));
    }

    public function test_array_parameters_do_not_cause_500_on_department_endpoints(): void
    {
        $finance = $this->makeUser('finance');
        $dept = Department::create(['name' => 'Production', 'is_active' => true]);

        $this->actingAs($finance)
            ->get(route('finance.departments.index', ['search' => ['prod'], 'status' => ['active']]))
            ->assertOk();

        $this->actingAs($finance)
            ->get(route('finance.departments.show', ['department' => $dept, 'search' => ['budi']]))
            ->assertOk();

        $this->actingAs($finance)
            ->postJson(route('finance.departments.store'), [
                'name' => 'Logistics',
                'head_employee_id' => ['not-a-scalar'],
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('head_employee_id');

        $this->actingAs($finance)
            ->putJson(route('finance.departments.update', $dept), [
                'name' => 'Production',
                'head_employee_id' => ['not-a-scalar'],
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('head_employee_id');

        $this->actingAs($finance)
            ->postJson(route('finance.departments.members.store', $dept), [
                'employee_id' => ['not-a-scalar'],
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('employee_id');
    }

    public function test_department_json_responses_expose_hashes_without_leaking_raw_ids_or_bank_details(): void
    {
        $finance = $this->makeUser('finance');
        $dept = Department::create(['name' => 'Production', 'is_active' => true]);
        $emp = Employee::create([
            'name' => 'Dewi Member',
            'department_id' => $dept->id,
            'department' => $dept->name,
            'bank_name' => 'BCA',
            'account_number' => '9988776655',
            'account_holder_name' => 'Dewi Member',
            'is_active' => true,
        ]);

        $indexPayload = $this->actingAs($finance)
            ->getJson(route('finance.departments.index'))
            ->assertOk()
            ->json();

        $this->assertSame($dept->hash, $indexPayload['data'][0]['hash'] ?? null);
        $this->assertArrayNotHasKey('id', $indexPayload['data'][0]);
        $this->assertArrayNotHasKey('head_employee_id', $indexPayload['data'][0]);

        $showPayload = $this->actingAs($finance)
            ->getJson(route('finance.departments.show', $dept))
            ->assertOk()
            ->json();

        $this->assertSame($dept->hash, $showPayload['department']['hash'] ?? null);
        $this->assertArrayNotHasKey('id', $showPayload['department']);
        $this->assertSame($emp->hash, $showPayload['members'][0]['hash'] ?? null);
        $this->assertArrayNotHasKey('id', $showPayload['members'][0]);
        $this->assertArrayNotHasKey('account_number', $showPayload['members'][0]);
    }

    public function test_department_views_satisfy_wcag_disambiguation_menu_semantics_mobile_parity_and_redirect_fallback(): void
    {
        $finance = $this->makeUser('finance');
        $deptA = Department::create(['name' => 'Production', 'is_active' => true]);
        $deptB = Department::create(['name' => 'Sales', 'is_active' => true]);
        $member = Employee::create([
            'name' => 'Raka Member',
            'department_id' => $deptA->id,
            'department' => $deptA->name,
            'bank_name' => 'BCA',
            'account_number' => '1231231234',
            'account_holder_name' => 'Raka Member',
            'is_active' => true,
        ]);

        // Index view: Tier 1 AG Grid with command bar menu roles, drill action, and search enterkeyhint.
        $indexHtml = $this->actingAs($finance)
            ->get(route('finance.departments.index'))
            ->assertOk()
            ->getContent();

        $this->assertStringContainsString('role="menu"', $indexHtml);
        $this->assertStringContainsString('role="menuitem"', $indexHtml);
        $this->assertStringContainsString('data-adasi-ag-grid', $indexHtml);
        $this->assertStringContainsString('"drillAction":"detail"', $indexHtml);
        $this->assertStringContainsString('enterkeyhint="search"', $indexHtml);

        $gridRows = $this->actingAs($finance)
            ->getJson(route('finance.departments.grid-data'))
            ->assertOk()
            ->json('data');
        $rowA = collect($gridRows)->firstWhere('id', $deptA->hash);
        $this->assertNotNull($rowA);
        $this->assertSame(['detail', 'edit_department', 'toggle_department_status', 'delete_department'], collect($rowA['actions'])->pluck('key')->all());

        // Show view: Tier 1 detail members AG Grid with search enterkeyhint and disambiguated move_member action.
        $showHtml = $this->actingAs($finance)
            ->get(route('finance.departments.show', $deptA))
            ->assertOk()
            ->getContent();

        $this->assertStringContainsString('data-adasi-ag-grid', $showHtml);
        $this->assertStringContainsString('departments.members', $showHtml);
        $this->assertStringContainsString('enterkeyhint="search"', $showHtml);

        $memberRows = $this->actingAs($finance)
            ->getJson(route('finance.departments.members.grid-data', $deptA))
            ->assertOk()
            ->assertHeader('Cache-Control', 'no-store, private')
            ->json('data');
        $memberRow = collect($memberRows)->firstWhere('id', $member->hash);
        $this->assertNotNull($memberRow);
        $this->assertSame($member->name, $memberRow['meta']['mmt_ref'] ?? null);
        $this->assertSame(['move_member'], collect($memberRow['actions'])->pluck('key')->all());

        // Status toggle without Referer or prior session URL falls back to departments index (not '/').
        $this->flushSession();
        $this->actingAs($finance)
            ->patch(route('finance.departments.status', $deptB), ['is_active' => 0])
            ->assertRedirect(route('finance.departments.index'));
    }
}
