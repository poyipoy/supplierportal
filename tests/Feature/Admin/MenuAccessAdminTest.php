<?php

namespace Tests\Feature\Admin;

use App\Models\Menu;
use App\Models\MenuAccessAuditLog;
use App\Models\SupplierScope;
use App\Models\User;
use App\Models\UserMenuOverride;
use App\Services\MenuAccess\MenuAccessService;
use App\Support\PortalContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class MenuAccessAdminTest extends TestCase
{
    use RefreshDatabase;

    public function test_non_admin_users_cannot_access_menu_access_ui_or_api_endpoints(): void
    {
        $purchasing = User::factory()->create(['role' => 'purchasing', 'is_active' => true, 'account_status' => User::ACCOUNT_STATUS_ACTIVE]);
        $finance = User::factory()->create(['role' => 'finance', 'is_active' => true, 'account_status' => User::ACCOUNT_STATUS_ACTIVE]);
        $qc = User::factory()->create(['role' => 'qc', 'is_active' => true, 'account_status' => User::ACCOUNT_STATUS_ACTIVE]);

        foreach ([$purchasing, $finance, $qc] as $actor) {
            $this->actingAs($actor)->get(route('admin.menu-access.index'))->assertForbidden();
            $this->actingAs($actor)->getJson(route('admin.menu-access.roles.index'))->assertForbidden();
            $this->actingAs($actor)->getJson(route('admin.menu-access.users.index'))->assertForbidden();
            $this->actingAs($actor)->getJson(route('admin.menu-access.audit-logs.index'))->assertForbidden();
        }
    }

    public function test_admin_can_render_workspace_and_inspect_all_eight_profiles(): void
    {
        $admin = User::factory()->create(['role' => 'admin', 'is_active' => true, 'account_status' => User::ACCOUNT_STATUS_ACTIVE]);

        $response = $this->actingAs($admin)->get(route('admin.menu-access.index'));
        $response->assertOk();
        $response->assertSee('x-data="adminMenuAccess()"', false);
        $response->assertSee('id="menuAccessBootstrap"', false);
        $response->assertSee('admmnu0000m000', false);

        $rolesJson = $this->actingAs($admin)
            ->getJson(route('admin.menu-access.roles.index'))
            ->assertOk()
            ->assertJson(['success' => true]);

        $profileKeys = collect($rolesJson->json('roles'))->pluck('profile_key')->all();
        $this->assertSame(
            ['admin', 'purchasing', 'finance', 'ga', 'qc', 'employee', 'supplier:import', 'supplier:local'],
            $profileKeys,
        );

        $this->actingAs($admin)
            ->getJson(route('admin.menu-access.roles.show', ['profileKey' => 'purchasing']))
            ->assertOk()
            ->assertJsonPath('matrix.profile_key', 'purchasing')
            ->assertJsonPath('matrix.mode', 'role');

        $this->actingAs($admin)
            ->getJson(route('admin.menu-access.roles.show', ['profileKey' => 'nonexistent']))
            ->assertNotFound();
    }

    public function test_admin_can_update_role_permissions_and_audit_log_is_recorded(): void
    {
        $admin = User::factory()->create(['role' => 'admin', 'is_active' => true, 'account_status' => User::ACCOUNT_STATUS_ACTIVE]);
        $qc = User::factory()->create(['role' => 'qc', 'is_active' => true, 'account_status' => User::ACCOUNT_STATUS_ACTIVE]);
        $qcInspections = Menu::query()->where('slug', 'qc.inspections')->firstOrFail();

        $version = MenuAccessService::roleStateVersion('qc');

        $this->actingAs($admin)
            ->putJson(route('admin.menu-access.roles.update', ['profileKey' => 'qc']), [
                'expected_version' => $version,
                'permissions' => [
                    ['menu_id' => $qcInspections->id, 'can_access' => false],
                ],
            ])
            ->assertOk()
            ->assertJson([
                'success' => true,
                'changed_count' => 1,
            ]);

        // Immediately enforced for QC user (cache invalidated)
        $this->actingAs($qc)->get(route('qc.inspections.index'))->assertForbidden();

        // Audit log recorded and queryable via endpoint
        $this->assertDatabaseHas('menu_access_audit_logs', [
            'actor_id' => $admin->id,
            'target_type' => MenuAccessAuditLog::TARGET_ROLE,
            'target_profile_key' => 'qc',
            'action' => MenuAccessAuditLog::ACTION_ROLE_UPDATED,
            'changed_count' => 1,
        ]);

        $this->actingAs($admin)
            ->getJson(route('admin.menu-access.audit-logs.index', [
                'target_type' => 'role',
                'profile_key' => 'qc',
            ]))
            ->assertOk()
            ->assertJsonCount(1, 'logs');
    }

    public function test_admin_api_rejects_anti_lockout_violations_with_422(): void
    {
        $admin = User::factory()->create(['role' => 'admin', 'is_active' => true, 'account_status' => User::ACCOUNT_STATUS_ACTIVE]);
        $menuAccessItem = Menu::query()->where('slug', 'admin.menu-access')->firstOrFail();
        $adminDashItem = Menu::query()->where('slug', 'admin.dashboard')->firstOrFail();

        // Role-level attempt to disable admin.menu-access
        $this->actingAs($admin)
            ->putJson(route('admin.menu-access.roles.update', ['profileKey' => 'admin']), [
                'permissions' => [
                    ['menu_id' => $menuAccessItem->id, 'can_access' => false],
                ],
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('permissions.0.can_access');

        // User-level attempt to deny admin.dashboard on self
        $this->actingAs($admin)
            ->putJson(route('admin.menu-access.users.update', ['user' => $admin]), [
                'overrides' => [
                    ['menu_id' => $adminDashItem->id, 'effect' => UserMenuOverride::EFFECT_DENY],
                ],
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('overrides.0.effect');
    }

    public function test_admin_can_search_users_save_overrides_and_reset_to_role_default(): void
    {
        $admin = User::factory()->create(['role' => 'admin', 'is_active' => true, 'account_status' => User::ACCOUNT_STATUS_ACTIVE]);
        $target = User::factory()->create([
            'name' => 'Budi Procurement',
            'email' => 'budi.proc@example.test',
            'role' => 'purchasing',
            'is_active' => true,
            'account_status' => User::ACCOUNT_STATUS_ACTIVE,
        ]);
        $dualSupplier = User::factory()->create([
            'name' => 'PT Dual Scope Vendor',
            'role' => 'supplier',
            'is_active' => true,
            'account_status' => User::ACCOUNT_STATUS_ACTIVE,
        ]);
        SupplierScope::firstOrCreate(['supplier_id' => $dualSupplier->id, 'scope' => PortalContext::SCOPE_IMPORT]);
        SupplierScope::firstOrCreate(['supplier_id' => $dualSupplier->id, 'scope' => PortalContext::SCOPE_LOCAL]);

        $reportsMenu = Menu::query()->where('slug', 'purchasing.reports')->firstOrFail();

        // Search users uses hashid routes
        $listRes = $this->actingAs($admin)
            ->getJson(route('admin.menu-access.users.index', ['q' => 'Budi Procurement', 'role' => 'purchasing']))
            ->assertOk()
            ->assertJsonPath('users.0.id', $target->getRouteKey());

        $this->assertCount(1, $listRes->json('users'));

        // Show user matrix
        $matrixRes = $this->actingAs($admin)
            ->getJson(route('admin.menu-access.users.show', ['user' => $target]))
            ->assertOk()
            ->assertJsonPath('matrix.mode', 'user')
            ->assertJsonPath('matrix.user.id', $target->getRouteKey());

        $version = (int) $matrixRes->json('matrix.version');

        // Apply DENY override
        $this->actingAs($admin)
            ->putJson(route('admin.menu-access.users.update', ['user' => $target]), [
                'expected_version' => $version,
                'overrides' => [
                    ['menu_id' => $reportsMenu->id, 'effect' => UserMenuOverride::EFFECT_DENY],
                ],
            ])
            ->assertOk()
            ->assertJson([
                'success' => true,
                'changed_count' => 1,
            ])
            ->assertJsonPath('matrix.stats.override_deny', 1);

        $this->actingAs($target)->get(route('purchasing.reports.index'))->assertForbidden();

        // Filter users with overrides_only=1 finds target
        $this->actingAs($admin)
            ->getJson(route('admin.menu-access.users.index', ['overrides_only' => '1']))
            ->assertOk()
            ->assertJsonFragment(['id' => $target->getRouteKey(), 'override_deny_count' => 1]);

        // Stale expected_version triggers 409 Conflict with fresh matrix
        $this->actingAs($admin)
            ->putJson(route('admin.menu-access.users.update', ['user' => $target]), [
                'expected_version' => $version,
                'overrides' => [
                    ['menu_id' => $reportsMenu->id, 'effect' => UserMenuOverride::EFFECT_ALLOW],
                ],
            ])
            ->assertStatus(409)
            ->assertJson(['success' => false, 'conflict' => true]);

        // Stale expected_version triggers 409 Conflict on reset too
        $this->actingAs($admin)
            ->deleteJson(route('admin.menu-access.users.reset', ['user' => $target]), [
                'expected_version' => $version,
            ])
            ->assertStatus(409)
            ->assertJson(['success' => false, 'conflict' => true]);

        // Reset overrides with latest version restores access
        $freshVersion = MenuAccessService::userStateVersion($target->id);
        $this->actingAs($admin)
            ->deleteJson(route('admin.menu-access.users.reset', ['user' => $target]), [
                'expected_version' => $freshVersion,
            ])
            ->assertOk()
            ->assertJson(['success' => true, 'changed_count' => 1])
            ->assertJsonPath('matrix.stats.override_deny', 0);

        $this->actingAs($target)->get(route('purchasing.reports.index'))->assertOk();

        // Dual-scope supplier matrix returns both scope roots
        $this->actingAs($admin)
            ->getJson(route('admin.menu-access.users.show', ['user' => $dualSupplier]))
            ->assertOk()
            ->assertJsonCount(2, 'matrix.tree');
    }

    public function test_finance_filter_includes_legacy_accounting_users(): void
    {
        $admin = User::factory()->create(['role' => 'admin', 'is_active' => true, 'account_status' => User::ACCOUNT_STATUS_ACTIVE]);
        $legacyAccounting = User::factory()->create([
            'name' => 'Legacy Accounting User',
            'role' => 'accounting',
            'is_active' => true,
            'account_status' => User::ACCOUNT_STATUS_ACTIVE,
        ]);

        $this->actingAs($admin)
            ->getJson(route('admin.menu-access.users.index', ['role' => 'finance', 'q' => 'Legacy Accounting']))
            ->assertOk()
            ->assertJsonPath('users.0.id', $legacyAccounting->getRouteKey())
            ->assertJsonPath('users.0.is_legacy_accounting', true);
    }

    public function test_admin_workspace_renders_wcag_22_aa_aria_and_keyboard_contracts(): void
    {
        $admin = User::factory()->create(['role' => 'admin', 'is_active' => true, 'account_status' => User::ACCOUNT_STATUS_ACTIVE]);

        $response = $this->actingAs($admin)->get(route('admin.menu-access.index'));
        $response->assertOk();

        // Complete WAI-ARIA tablist/tab/tabpanel & keyboard handler
        $response->assertSee('role="tablist"', false);
        $response->assertSee('id="menuAccessTabRole"', false);
        $response->assertSee('aria-controls="menuAccessPanelRole"', false);
        $response->assertSee('id="menuAccessPanelRole"', false);
        $response->assertSee('role="tabpanel"', false);
        $response->assertSee('aria-labelledby="menuAccessTabRole"', false);
        $response->assertSee('handleTabKeydown($event)', false);

        // Semantic disclosure list instead of invalid nested-widget tree/treeitem or listbox/option
        $response->assertSee('role="list"', false);
        $response->assertSee('role="listitem"', false);
        $response->assertDontSee('role="treeitem"', false);
        $response->assertDontSee('role="listbox"', false);
        $response->assertDontSee('role="option"', false);

        // Roving tabindex + keyboard navigation on radiogroup, pressed filter pills, dialog focus restoration, live region
        $response->assertSee('handleRadioGroupKeydown($event, row)', false);
        $response->assertSee('data-radio-effect="inherit"', false);
        $response->assertSee('aria-pressed', false);
        $response->assertSee('x-ref="historyTrigger"', false);
        $response->assertSee('aria-live="polite"', false);
        $response->assertSee('ui-menu-tree__checkbox-hit', false);

        // Audit history native dialog uses opaque modal-dialog > modal-content surface
        $response->assertSee('class="modal-dialog modal-lg modal-dialog-scrollable"', false);
        $response->assertSee('ui-menu-audit-dialog__surface', false);
        $response->assertSee('modal-body ui-menu-audit-dialog__body', false);

        // Ensure menu-access.css remains imported in resources/css/app.css
        $appCss = file_get_contents(resource_path('css/app.css'));
        $this->assertIsString($appCss);
        $this->assertStringContainsString('@import "./menu-access.css";', $appCss);
    }
}
