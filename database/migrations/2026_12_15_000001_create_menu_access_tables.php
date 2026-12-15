<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('menus', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('parent_id')->nullable()->constrained('menus')->cascadeOnDelete();
            $table->string('profile_key', 32);
            $table->string('slug', 120)->unique();
            $table->string('session_code', 32)->nullable();
            $table->string('node_type', 16)->default('item');
            $table->string('label_key', 160);
            $table->string('short_label_key', 160)->nullable();
            $table->string('icon', 64)->nullable();
            $table->string('route_name', 120)->nullable();
            $table->json('route_patterns')->nullable();
            $table->json('active_patterns')->nullable();
            $table->json('meta')->nullable();
            $table->unsignedSmallInteger('sort_order')->default(0);
            $table->boolean('is_active')->default(true);
            $table->boolean('is_locked_for_admin')->default(false);
            $table->timestamps();

            $table->index(['profile_key', 'parent_id', 'sort_order'], 'idx_menus_profile_parent_sort');
            $table->index(['profile_key', 'is_active'], 'idx_menus_profile_active');
            $table->index('route_name', 'idx_menus_route_name');
        });

        Schema::create('role_menu_permissions', function (Blueprint $table): void {
            $table->id();
            $table->string('profile_key', 32);
            $table->foreignId('menu_id')->constrained('menus')->cascadeOnDelete();
            $table->boolean('can_access')->default(true);
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['profile_key', 'menu_id'], 'uq_role_menu_permissions_profile_menu');
            $table->index(['profile_key', 'can_access'], 'idx_role_menu_permissions_profile_access');
        });

        Schema::create('user_menu_overrides', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('menu_id')->constrained('menus')->cascadeOnDelete();
            $table->string('effect', 16);
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['user_id', 'menu_id'], 'uq_user_menu_overrides_user_menu');
            $table->index(['user_id', 'effect'], 'idx_user_menu_overrides_user_effect');
        });

        Schema::create('menu_access_audit_logs', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('actor_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('actor_name_snapshot', 160);
            $table->string('target_type', 16);
            $table->string('target_profile_key', 32)->nullable();
            $table->foreignId('target_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('target_label_snapshot', 160);
            $table->string('action', 32);
            $table->json('changes_summary');
            $table->unsignedSmallInteger('changed_count')->default(0);
            $table->string('ip_address', 45)->nullable();
            $table->string('user_agent', 255)->nullable();
            $table->timestamp('created_at')->useCurrent();

            $table->index(['target_type', 'target_profile_key', 'created_at'], 'idx_menu_audit_target_profile_time');
            $table->index(['target_user_id', 'created_at'], 'idx_menu_audit_target_user_time');
            $table->index(['actor_id', 'created_at'], 'idx_menu_audit_actor_time');
            $table->index('created_at', 'idx_menu_audit_created_at');
        });

        if (in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
            DB::statement("ALTER TABLE menus ADD CONSTRAINT chk_menus_node_type CHECK (node_type IN ('group', 'item'))");
            DB::statement("ALTER TABLE user_menu_overrides ADD CONSTRAINT chk_user_menu_overrides_effect CHECK (effect IN ('allow', 'deny'))");
            DB::statement("ALTER TABLE menu_access_audit_logs ADD CONSTRAINT chk_menu_access_audit_target_type CHECK (target_type IN ('role', 'user'))");
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('menu_access_audit_logs');
        Schema::dropIfExists('user_menu_overrides');
        Schema::dropIfExists('role_menu_permissions');
        Schema::dropIfExists('menus');
    }
};
