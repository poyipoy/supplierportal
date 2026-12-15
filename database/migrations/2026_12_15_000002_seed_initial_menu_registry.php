<?php

use App\Services\MenuAccess\MenuRegistrySyncService;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('menus') || ! Schema::hasTable('role_menu_permissions')) {
            return;
        }

        app(MenuRegistrySyncService::class)->sync();
    }

    public function down(): void
    {
        if (Schema::hasTable('user_menu_overrides')) {
            DB::table('user_menu_overrides')->delete();
        }
        if (Schema::hasTable('role_menu_permissions')) {
            DB::table('role_menu_permissions')->delete();
        }
        if (Schema::hasTable('menus')) {
            DB::table('menus')->delete();
        }
    }
};
