<?php

namespace Tests\Feature\MenuAccess;

use App\Models\Menu;
use App\Models\User;
use App\Models\UserMenuOverride;
use App\Services\MenuAccess\MenuAccessService;
use App\Services\QuickAccessService;
use App\Support\PageRegistry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class GlobalSidebarIntegrationTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_sidebar_displays_menu_access_link_inside_users_system_group(): void
    {
        $admin = User::factory()->create([
            'role' => 'admin',
            'is_active' => true,
            'account_status' => User::ACCOUNT_STATUS_ACTIVE,
        ]);

        $html = $this->actingAs($admin)->get(route('admin.menu-access.index'))->assertOk()->getContent();

        $this->assertStringContainsString('data-sidebar-group="admin-administration"', $html);
        $this->assertStringContainsString('data-sidebar-group="admin-users-system"', $html);
        $this->assertStringContainsString(PageRegistry::url('admin.menu-access.index'), $html);
    }

    public function test_revoked_menus_hide_from_sidebar_and_empty_parent_group_collapses_away(): void
    {
        $admin = User::factory()->create(['role' => 'admin', 'is_active' => true, 'account_status' => User::ACCOUNT_STATUS_ACTIVE]);
        $purchasing = User::factory()->create(['role' => 'purchasing', 'is_active' => true, 'account_status' => User::ACCOUNT_STATUS_ACTIVE]);

        $reports = Menu::query()->where('slug', 'purchasing.reports')->firstOrFail();
        $exports = Menu::query()->where('slug', 'purchasing.exports')->firstOrFail();

        // Initially visible
        $initialHtml = $this->actingAs($purchasing)->get(route('purchasing.dashboard'))->assertOk()->getContent();
        $this->assertStringContainsString('data-sidebar-group="purchasing-reporting"', $initialHtml);

        // Deny both children -> parent group disappears from sidebar
        app(MenuAccessService::class)->updateRolePermissions('purchasing', [
            $reports->id => false,
            $exports->id => false,
        ], $admin);

        $afterDenyHtml = $this->actingAs($purchasing)->get(route('purchasing.dashboard'))->assertOk()->getContent();
        $this->assertStringNotContainsString('data-sidebar-group="purchasing-reporting"', $afterDenyHtml);
        $this->assertStringNotContainsString(PageRegistry::url('purchasing.reports.index'), $afterDenyHtml);

        // Per-user ALLOW override restores parent group & only that child
        app(MenuAccessService::class)->updateUserOverrides($purchasing, [
            $reports->id => UserMenuOverride::EFFECT_ALLOW,
        ], $admin);

        $afterAllowHtml = $this->actingAs($purchasing)->get(route('purchasing.dashboard'))->assertOk()->getContent();
        $this->assertStringContainsString('data-sidebar-group="purchasing-reporting"', $afterAllowHtml);
        $this->assertStringContainsString(PageRegistry::url('purchasing.reports.index'), $afterAllowHtml);
        $this->assertStringNotContainsString(PageRegistry::url('exports.index'), $afterAllowHtml);
    }

    public function test_quick_access_uuid_bookmarks_and_topbar_chat_sync_with_menu_access(): void
    {
        $admin = User::factory()->create(['role' => 'admin', 'is_active' => true, 'account_status' => User::ACCOUNT_STATUS_ACTIVE]);
        $purchasing = User::factory()->create(['role' => 'purchasing', 'is_active' => true, 'account_status' => User::ACCOUNT_STATUS_ACTIVE]);

        $chatMenu = Menu::query()->where('slug', 'purchasing.conversations')->firstOrFail();
        $reportsMenu = Menu::query()->where('slug', 'purchasing.reports')->firstOrFail();

        $beforeHtml = $this->actingAs($purchasing)->get(route('purchasing.dashboard'))->assertOk()->getContent();
        $this->assertStringContainsString('id="chatDrawer"', $beforeHtml);
        $this->assertStringContainsString(route('purchasing.conversations.index'), $beforeHtml);

        // Revoke chat & reports
        app(MenuAccessService::class)->updateUserOverrides($purchasing, [
            $chatMenu->id => UserMenuOverride::EFFECT_DENY,
            $reportsMenu->id => UserMenuOverride::EFFECT_DENY,
        ], $admin);

        // Topbar chat icon & chat drawer disappear
        $afterHtml = $this->actingAs($purchasing)->get(route('purchasing.dashboard'))->assertOk()->getContent();
        $this->assertStringNotContainsString('id="chatDrawer"', $afterHtml);
        $this->assertStringNotContainsString(route('purchasing.conversations.index'), $afterHtml);

        // QuickAccessService omits denied menus
        $quickAvailable = app(QuickAccessService::class)->availableFor($purchasing);
        $this->assertArrayNotHasKey('purchasing.conversations', $quickAvailable);
        $this->assertArrayNotHasKey('purchasing.reports', $quickAvailable);
        $this->assertArrayHasKey('purchasing.dashboard', $quickAvailable);

        // Published UUID bookmark (/portal/{uuid}) cannot bypass revoked menu
        $reportsUuid = array_search('purchasing.reports.index', config('page_registry', []), true);
        $this->assertIsString($reportsUuid);
        $this->actingAs($purchasing)->get(route('portal.page', ['pageUuid' => $reportsUuid]))->assertNotFound();
    }

    public function test_dashboard_smart_landing_fallback_and_zero_menu_no_loop_403_page(): void
    {
        $admin = User::factory()->create(['role' => 'admin', 'is_active' => true, 'account_status' => User::ACCOUNT_STATUS_ACTIVE]);
        $qc = User::factory()->create(['role' => 'qc', 'is_active' => true, 'account_status' => User::ACCOUNT_STATUS_ACTIVE]);

        $qcDash = Menu::query()->where('slug', 'qc.dashboard')->firstOrFail();

        // Deny QC dashboard -> /dashboard falls back to first accessible menu (qc.inspections.index)
        app(MenuAccessService::class)->updateRolePermissions('qc', [$qcDash->id => false], $admin);

        $this->actingAs($qc)
            ->get(route('dashboard'))
            ->assertRedirect(route('qc.inspections.index', absolute: false));

        // Deny ALL QC menus -> /dashboard renders 403 no-menu-access page directly (zero redirect loop)
        $allQcMenus = Menu::query()->forProfile('qc')->where('node_type', Menu::TYPE_ITEM)->pluck('id')->all();
        app(MenuAccessService::class)->updateRolePermissions('qc', array_fill_keys($allQcMenus, false), $admin);

        $noAccessRes = $this->actingAs($qc)->get(route('dashboard'));
        $noAccessRes->assertForbidden();
        $noAccessRes->assertSee(__('menu_access.no_access_page.title'));
        $noAccessRes->assertSee(route('profile.edit'), false);
    }

    public function test_legacy_accounting_sidebar_reflects_finance_menu_access_rules(): void
    {
        $admin = User::factory()->create(['role' => 'admin', 'is_active' => true, 'account_status' => User::ACCOUNT_STATUS_ACTIVE]);
        $accounting = User::factory()->create(['role' => 'accounting', 'is_active' => true, 'account_status' => User::ACCOUNT_STATUS_ACTIVE]);

        $financeMasterInvoices = Menu::query()->where('slug', 'finance.master-invoices')->firstOrFail();

        $beforeHtml = $this->actingAs($accounting)->get(route('accounting.dashboard'))->assertOk()->getContent();
        $this->assertStringContainsString('data-sidebar-group="accounting-invoice-control"', $beforeHtml);
        $this->assertStringContainsString(PageRegistry::url('accounting.reports'), $beforeHtml);

        app(MenuAccessService::class)->updateRolePermissions('finance', [$financeMasterInvoices->id => false], $admin);

        $afterHtml = $this->actingAs($accounting)->get(route('accounting.dashboard'))->assertOk()->getContent();
        $this->assertStringNotContainsString(PageRegistry::url('accounting.reports'), $afterHtml);
        $this->actingAs($accounting)->get(route('accounting.reports'))->assertForbidden();
    }
}
