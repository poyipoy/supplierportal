<?php

namespace Tests\Unit\Services;

use App\Exceptions\BusinessRuleViolation;
use App\Models\Menu;
use App\Models\MenuAccessAuditLog;
use App\Models\RoleMenuPermission;
use App\Models\SupplierScope;
use App\Models\User;
use App\Models\UserMenuOverride;
use App\Services\MenuAccess\MenuAccessService;
use App\Support\PortalContext;
use Illuminate\Cache\Events\RetrievingKey;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Tests\TestCase;

class MenuAccessServiceTest extends TestCase
{
    use RefreshDatabase;

    private MenuAccessService $service;

    protected function setUp(): void
    {
        parent::setUp();
        $this->service = app(MenuAccessService::class);
    }

    public function test_precedence_user_override_beats_role_permission_and_default_deny(): void
    {
        $admin = User::factory()->create(['role' => 'admin', 'is_active' => true, 'account_status' => User::ACCOUNT_STATUS_ACTIVE]);
        $user = User::factory()->create(['role' => 'purchasing', 'is_active' => true, 'account_status' => User::ACCOUNT_STATUS_ACTIVE]);

        $reqMenu = Menu::query()->where('slug', 'purchasing.requisitions')->firstOrFail();
        $poMenu = Menu::query()->where('slug', 'purchasing.purchase-orders')->firstOrFail();

        // Baseline allows both
        $this->assertTrue($this->service->canAccessRoute($user, 'purchasing.requisitions.index'));
        $this->assertTrue($this->service->canAccessRoute($user, 'purchasing.purchase-orders.index'));

        // Revoke requisitions at Role level -> denied
        $this->service->updateRolePermissions('purchasing', [$reqMenu->id => false], $admin);
        $this->assertFalse($this->service->canAccessRoute($user, 'purchasing.requisitions.index'));

        // User ALLOW override beats Role DENY
        $this->service->updateUserOverrides($user, [$reqMenu->id => UserMenuOverride::EFFECT_ALLOW], $admin);
        $this->assertTrue($this->service->canAccessRoute($user, 'purchasing.requisitions.index'));

        // User DENY override beats Role ALLOW
        $this->service->updateUserOverrides($user, [$poMenu->id => UserMenuOverride::EFFECT_DENY], $admin);
        $this->assertFalse($this->service->canAccessRoute($user, 'purchasing.purchase-orders.index'));

        // Inherit (delete override) falls back to Role
        $this->service->updateUserOverrides($user, [
            $reqMenu->id => UserMenuOverride::EFFECT_INHERIT,
            $poMenu->id => UserMenuOverride::EFFECT_INHERIT,
        ], $admin);
        $this->assertFalse($this->service->canAccessRoute($user, 'purchasing.requisitions.index'));
        $this->assertTrue($this->service->canAccessRoute($user, 'purchasing.purchase-orders.index'));
        $this->assertSame(0, UserMenuOverride::query()->where('user_id', $user->id)->count());

        // Missing role permission row -> Default Deny
        RoleMenuPermission::query()->where('profile_key', 'purchasing')->where('menu_id', $poMenu->id)->delete();
        MenuAccessService::bumpRoleCacheVersion('purchasing');
        $this->assertFalse($this->service->canAccessRoute($user, 'purchasing.purchase-orders.index'));
    }

    public function test_anti_lockout_prevents_disabling_admin_dashboard_and_menu_access(): void
    {
        $admin = User::factory()->create(['role' => 'admin', 'is_active' => true, 'account_status' => User::ACCOUNT_STATUS_ACTIVE]);
        $menuAccessItem = Menu::query()->where('slug', 'admin.menu-access')->firstOrFail();
        $adminDashItem = Menu::query()->where('slug', 'admin.dashboard')->firstOrFail();

        // Role-level lockout rejected
        try {
            $this->service->updateRolePermissions('admin', [$menuAccessItem->id => false], $admin);
            $this->fail('Expected BusinessRuleViolation when disabling admin.menu-access on admin role.');
        } catch (BusinessRuleViolation) {
            $this->assertTrue(true);
        }

        // User-level deny override on admin rejected
        try {
            $this->service->updateUserOverrides($admin, [$adminDashItem->id => UserMenuOverride::EFFECT_DENY], $admin);
            $this->fail('Expected BusinessRuleViolation when denying admin.dashboard for admin user.');
        } catch (BusinessRuleViolation) {
            $this->assertTrue(true);
        }

        // Even if DB row were manually tampered, runtime resolver still enforces anti-lockout floor
        RoleMenuPermission::query()
            ->where('profile_key', 'admin')
            ->where('menu_id', $menuAccessItem->id)
            ->update(['can_access' => false]);
        UserMenuOverride::query()->create([
            'user_id' => $admin->id,
            'menu_id' => $adminDashItem->id,
            'effect' => UserMenuOverride::EFFECT_DENY,
        ]);
        MenuAccessService::bumpGlobalCacheVersion();

        $this->assertTrue($this->service->canAccessRoute($admin, 'admin.menu-access.index'));
        $this->assertTrue($this->service->canAccessRoute($admin, 'admin.dashboard'));
    }

    public function test_legacy_accounting_user_inherits_finance_profile_permissions_and_overrides(): void
    {
        $admin = User::factory()->create(['role' => 'admin', 'is_active' => true, 'account_status' => User::ACCOUNT_STATUS_ACTIVE]);
        $accountingUser = User::factory()->create(['role' => 'accounting', 'is_active' => true, 'account_status' => User::ACCOUNT_STATUS_ACTIVE]);

        $this->assertSame(['finance'], $this->service->profileKeysForUser($accountingUser));

        $financeInvoices = Menu::query()->where('slug', 'finance.invoices')->firstOrFail();
        $this->service->updateRolePermissions('finance', [$financeInvoices->id => false], $admin);

        // Legacy accounting invoice & schedule routes are denied when finance.invoices is revoked
        $this->assertFalse($this->service->canAccessRoute($accountingUser, 'accounting.invoices.index'));
        $this->assertFalse($this->service->canAccessRoute($accountingUser, 'accounting.physical-verification'));
        $this->assertFalse($this->service->canAccessRoute($accountingUser, 'accounting.payment-schedule'));

        // Per-user allow override on the legacy accounting user re-enables them
        $this->service->updateUserOverrides($accountingUser, [$financeInvoices->id => UserMenuOverride::EFFECT_ALLOW], $admin);
        $this->assertTrue($this->service->canAccessRoute($accountingUser, 'accounting.invoices.index'));
    }

    public function test_dual_scope_supplier_resolves_separate_profiles_per_route_namespace(): void
    {
        $admin = User::factory()->create(['role' => 'admin', 'is_active' => true, 'account_status' => User::ACCOUNT_STATUS_ACTIVE]);
        $supplier = User::factory()->create(['role' => 'supplier', 'is_active' => true, 'account_status' => User::ACCOUNT_STATUS_ACTIVE]);
        SupplierScope::firstOrCreate(['supplier_id' => $supplier->id, 'scope' => PortalContext::SCOPE_IMPORT]);
        SupplierScope::firstOrCreate(['supplier_id' => $supplier->id, 'scope' => PortalContext::SCOPE_LOCAL]);

        $this->assertSame(['supplier:import', 'supplier:local'], $this->service->profileKeysForUser($supplier));

        $localInvoices = Menu::query()->where('slug', 'supplier-local.invoices')->firstOrFail();
        $importQuotations = Menu::query()->where('slug', 'supplier-import.quotations')->firstOrFail();

        $this->service->updateUserOverrides($supplier, [
            $localInvoices->id => UserMenuOverride::EFFECT_DENY,
        ], $admin);

        // Route namespace targets supplier:local even if passed scope is import
        $this->assertFalse($this->service->canAccessRoute($supplier, 'local-supplier.invoices.index', PortalContext::SCOPE_IMPORT));
        $this->assertTrue($this->service->canAccessRoute($supplier, 'supplier.quotations.index', PortalContext::SCOPE_LOCAL));

        // Dual-scope user matrix includes both scope roots
        $matrix = $this->service->userMatrix($supplier);
        $this->assertCount(2, $matrix['tree']);
        $this->assertTrue($matrix['tree'][0]['is_scope_root']);
        $this->assertTrue($matrix['tree'][1]['is_scope_root']);
        $this->assertSame(1, $matrix['stats']['override_deny']);

        // Reset restores everything
        $reset = $this->service->resetUserOverrides($supplier, $admin);
        $this->assertSame(1, $reset['changed_count']);
        $this->assertTrue($this->service->canAccessRoute($supplier, 'local-supplier.invoices.index', PortalContext::SCOPE_LOCAL));
        $this->assertTrue($this->service->canAccessRoute($supplier, 'supplier.quotations.index', PortalContext::SCOPE_IMPORT));
        $this->assertNotNull(MenuAccessAuditLog::query()->where('action', MenuAccessAuditLog::ACTION_USER_RESET)->first());
    }

    public function test_most_specific_route_matching_and_drp_any_of_shared_detail_rules(): void
    {
        $admin = User::factory()->create(['role' => 'admin', 'is_active' => true, 'account_status' => User::ACCOUNT_STATUS_ACTIVE]);
        $finance = User::factory()->create(['role' => 'finance', 'is_active' => true, 'account_status' => User::ACCOUNT_STATUS_ACTIVE]);

        $paymentVouchers = Menu::query()->where('slug', 'finance.payment-vouchers')->firstOrFail();
        $advanceMonitoring = Menu::query()->where('slug', 'finance.advance-monitoring')->firstOrFail();

        // Deny payment-vouchers while keeping advance-monitoring allowed -> advances routes must still work!
        $this->service->updateRolePermissions('finance', [$paymentVouchers->id => false], $admin);
        $this->assertFalse($this->service->canAccessRoute($finance, 'finance.payment-vouchers.index'));
        $this->assertFalse($this->service->canAccessRoute($finance, 'finance.ga-claims.index'));
        $this->assertTrue($this->service->canAccessRoute($finance, 'finance.ga-claims.advances.index'));

        // Re-allow payment-vouchers and deny advance-monitoring -> advances blocked while claims allowed
        $this->service->updateRolePermissions('finance', [
            $paymentVouchers->id => true,
            $advanceMonitoring->id => false,
        ], $admin);
        $this->assertTrue($this->service->canAccessRoute($finance, 'finance.ga-claims.index'));
        $this->assertFalse($this->service->canAccessRoute($finance, 'finance.ga-claims.advances.index'));

        // DRP shared detail (finance.drp.show): allowed if ANY of drp-supplier / drp-ga / drp-paid is allowed
        $drpSup = Menu::query()->where('slug', 'finance.drp-supplier')->firstOrFail();
        $drpGa = Menu::query()->where('slug', 'finance.drp-ga')->firstOrFail();
        $drpPaid = Menu::query()->where('slug', 'finance.drp-paid')->firstOrFail();

        $this->service->updateRolePermissions('finance', [$drpSup->id => false, $drpGa->id => false], $admin);
        $this->assertTrue($this->service->canAccessRoute($finance, 'finance.drp.show'));

        $this->service->updateRolePermissions('finance', [$drpPaid->id => false], $admin);
        $this->assertFalse($this->service->canAccessRoute($finance, 'finance.drp.show'));
    }

    public function test_empty_parent_groups_are_pruned_from_sidebar_tree_and_reappear_on_user_allow(): void
    {
        $admin = User::factory()->create(['role' => 'admin', 'is_active' => true, 'account_status' => User::ACCOUNT_STATUS_ACTIVE]);
        $purchasing = User::factory()->create(['role' => 'purchasing', 'is_active' => true, 'account_status' => User::ACCOUNT_STATUS_ACTIVE]);

        $reports = Menu::query()->where('slug', 'purchasing.reports')->firstOrFail();
        $exports = Menu::query()->where('slug', 'purchasing.exports')->firstOrFail();

        $this->service->updateRolePermissions('purchasing', [
            $reports->id => false,
            $exports->id => false,
        ], $admin);

        $treeSlugs = collect($this->service->sidebarTreeFor($purchasing))->pluck('slug')->all();
        $this->assertNotContains('purchasing-reporting', $treeSlugs);

        // User allow override on 1 child brings parent group back with only that child
        $this->service->updateUserOverrides($purchasing, [$reports->id => UserMenuOverride::EFFECT_ALLOW], $admin);
        $reportingGroup = collect($this->service->sidebarTreeFor($purchasing))->firstWhere('slug', 'purchasing-reporting');
        $this->assertNotNull($reportingGroup);
        $this->assertCount(1, $reportingGroup['children']);
        $this->assertSame('purchasing.reports', $reportingGroup['children'][0]['slug']);
    }

    public function test_smart_landing_fallback_skips_denied_dashboard_and_returns_null_when_zero_menus(): void
    {
        $admin = User::factory()->create(['role' => 'admin', 'is_active' => true, 'account_status' => User::ACCOUNT_STATUS_ACTIVE]);
        $qc = User::factory()->create(['role' => 'qc', 'is_active' => true, 'account_status' => User::ACCOUNT_STATUS_ACTIVE]);

        $qcDash = Menu::query()->where('slug', 'qc.dashboard')->firstOrFail();
        $this->service->updateRolePermissions('qc', [$qcDash->id => false], $admin);

        $landing = $this->service->resolveLandingUrl($qc);
        $this->assertSame(route('qc.inspections.index', absolute: false), $landing);

        // Deny all remaining QC menus
        $qcLeaves = Menu::query()->forProfile('qc')->where('node_type', Menu::TYPE_ITEM)->pluck('id')->all();
        $denyAll = array_fill_keys($qcLeaves, false);
        $this->service->updateRolePermissions('qc', $denyAll, $admin);

        $this->assertNull($this->service->resolveLandingUrl($qc));
    }

    public function test_optimistic_version_conflict_rejects_stale_concurrent_save(): void
    {
        $admin = User::factory()->create(['role' => 'admin', 'is_active' => true, 'account_status' => User::ACCOUNT_STATUS_ACTIVE]);
        $qcInspections = Menu::query()->where('slug', 'qc.inspections')->firstOrFail();

        $initialVersion = MenuAccessService::roleStateVersion('qc');
        $this->service->updateRolePermissions('qc', [$qcInspections->id => false], $admin, expectedVersion: $initialVersion);

        $this->expectException(ConflictHttpException::class);
        $this->service->updateRolePermissions('qc', [$qcInspections->id => true], $admin, expectedVersion: $initialVersion);
    }

    public function test_cache_versions_are_read_once_and_again_after_a_change(): void
    {
        $admin = User::factory()->create(['role' => 'admin', 'is_active' => true, 'account_status' => User::ACCOUNT_STATUS_ACTIVE]);
        $user = User::factory()->create(['role' => 'purchasing', 'is_active' => true, 'account_status' => User::ACCOUNT_STATUS_ACTIVE]);
        $orders = Menu::query()->where('slug', 'purchasing.purchase-orders')->firstOrFail();
        $reads = [];
        Event::listen(RetrievingKey::class, static function (RetrievingKey $event) use (&$reads): void {
            if (str_starts_with($event->key, 'menu_access:v:')) {
                $reads[] = $event->key;
            }
        });

        foreach (['purchase-orders', 'requisitions', 'shipments', 'purchase-orders'] as $resource) {
            $this->assertTrue($this->service->canAccessRoute($user, "purchasing.{$resource}.index"));
        }
        $this->assertSame(array_values(array_unique($reads)), $reads, 'One request must not read the same version twice.');
        $this->assertNotEmpty($reads);

        $this->service->updateUserOverrides($user, [$orders->id => UserMenuOverride::EFFECT_DENY], $admin);
        $this->assertFalse($this->service->canAccessRoute($user, 'purchasing.purchase-orders.index'));
    }

    public function test_rejects_cross_role_menu_ids_on_role_and_user_updates(): void
    {
        $admin = User::factory()->create(['role' => 'admin', 'is_active' => true, 'account_status' => User::ACCOUNT_STATUS_ACTIVE]);
        $qc = User::factory()->create(['role' => 'qc', 'is_active' => true, 'account_status' => User::ACCOUNT_STATUS_ACTIVE]);
        $adminUsersMenu = Menu::query()->where('slug', 'admin.users')->firstOrFail();

        try {
            $this->service->updateRolePermissions('qc', [$adminUsersMenu->id => true], $admin);
            $this->fail('Expected cross-role menu ID to be rejected on role update.');
        } catch (BusinessRuleViolation) {
            $this->assertTrue(true);
        }

        $this->expectException(BusinessRuleViolation::class);
        $this->service->updateUserOverrides($qc, [$adminUsersMenu->id => UserMenuOverride::EFFECT_ALLOW], $admin);
    }

    public function test_storage_readiness_is_cached_across_service_instances_without_repeated_schema_queries(): void
    {
        $this->assertTrue($this->service->isStorageReady());

        DB::flushQueryLog();
        DB::enableQueryLog();
        try {
            app()->forgetInstance(MenuAccessService::class);
            $fresh = app(MenuAccessService::class);
            $this->assertTrue($fresh->isStorageReady());
            $queries = DB::getQueryLog();
        } finally {
            DB::disableQueryLog();
        }

        $schemaQueries = array_filter(
            $queries,
            static fn (array $entry): bool => str_contains(strtolower((string) ($entry['query'] ?? '')), 'information_schema'),
        );
        $this->assertSame([], $schemaQueries, 'Cached storage readiness must not query information_schema on repeat requests.');
    }
}
