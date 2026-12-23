<?php

namespace Tests\Feature\MenuAccess;

use App\Models\Menu;
use App\Models\RoleMenuPermission;
use App\Models\User;
use App\Models\UserMenuOverride;
use App\Services\MenuAccess\MenuAccessService;
use App\Services\MenuAccess\MenuRegistrySyncService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class MenuRegistrySyncTest extends TestCase
{
    use RefreshDatabase;

    public function test_initial_migration_seeds_all_eight_profiles_with_baseline_permissions(): void
    {
        $profiles = array_keys(config('menu_access.profiles', []));
        $this->assertCount(8, $profiles);

        foreach ($profiles as $profileKey) {
            $leafCount = Menu::query()
                ->forProfile($profileKey)
                ->active()
                ->where('node_type', Menu::TYPE_ITEM)
                ->count();

            $permCount = RoleMenuPermission::query()
                ->where('profile_key', $profileKey)
                ->where('can_access', true)
                ->count();

            $this->assertGreaterThan(0, $leafCount, "Expected active leaf menus for profile [{$profileKey}].");
            $this->assertSame($leafCount, $permCount, "Expected baseline allow permissions for every leaf in [{$profileKey}].");
        }
    }

    public function test_menu_sync_command_is_idempotent_and_preserves_admin_customizations(): void
    {
        $admin = User::factory()->create(['role' => 'admin', 'is_active' => true, 'account_status' => User::ACCOUNT_STATUS_ACTIVE]);
        $qcUser = User::factory()->create(['role' => 'qc', 'is_active' => true, 'account_status' => User::ACCOUNT_STATUS_ACTIVE]);
        $qcInspections = Menu::query()->where('slug', 'qc.inspections')->firstOrFail();

        $service = app(MenuAccessService::class);
        $service->updateRolePermissions('qc', [$qcInspections->id => false], $admin);
        $service->updateUserOverrides($qcUser, [$qcInspections->id => UserMenuOverride::EFFECT_ALLOW], $admin);

        $beforeCount = Menu::query()->count();

        $this->artisan('menu:sync')->assertExitCode(0);
        $this->artisan('menu:sync')->assertExitCode(0);

        $this->assertSame($beforeCount, Menu::query()->count());
        $this->assertFalse(
            (bool) RoleMenuPermission::query()
                ->where('profile_key', 'qc')
                ->where('menu_id', $qcInspections->id)
                ->value('can_access')
        );
        $this->assertSame(
            UserMenuOverride::EFFECT_ALLOW,
            UserMenuOverride::query()
                ->where('user_id', $qcUser->id)
                ->where('menu_id', $qcInspections->id)
                ->value('effect')
        );
    }

    public function test_sync_deactivates_removed_menus_and_self_heals_locked_admin_menus(): void
    {
        $orphan = Menu::query()->create([
            'profile_key' => 'qc',
            'slug' => 'qc.obsolete-legacy-menu',
            'node_type' => Menu::TYPE_ITEM,
            'label_key' => 'navigation.dashboard',
            'sort_order' => 999,
            'is_active' => true,
        ]);

        $lockedAdminMenu = Menu::query()->where('slug', 'admin.menu-access')->firstOrFail();
        RoleMenuPermission::query()
            ->where('profile_key', 'admin')
            ->where('menu_id', $lockedAdminMenu->id)
            ->update(['can_access' => false]);

        $stats = app(MenuRegistrySyncService::class)->sync();

        $this->assertSame(1, $stats['deactivated']);
        $this->assertFalse((bool) $orphan->fresh()->is_active);
        $this->assertTrue(
            (bool) RoleMenuPermission::query()
                ->where('profile_key', 'admin')
                ->where('menu_id', $lockedAdminMenu->id)
                ->value('can_access')
        );
    }
}
