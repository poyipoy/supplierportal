<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Adds structured odometer kilometer readings (km_before, km_after, km_net)
 * to `ga_upd_items` while preserving the legacy `km_over_60` text column.
 */
return new class extends Migration
{
    public function up(): void
    {
        $this->requireMysql();

        Schema::table('ga_upd_items', function (Blueprint $table): void {
            if (! Schema::hasColumn('ga_upd_items', 'km_before')) {
                $table->decimal('km_before', 10, 2)->nullable()->after('km_over_60');
            }
            if (! Schema::hasColumn('ga_upd_items', 'km_after')) {
                $table->decimal('km_after', 10, 2)->nullable()->after('km_before');
            }
            if (! Schema::hasColumn('ga_upd_items', 'km_net')) {
                $table->decimal('km_net', 10, 2)->nullable()->after('km_after');
            }
        });

        if (! $this->constraintExists('ga_upd_items', 'chk_ga_upd_items_km_before')) {
            DB::statement('ALTER TABLE ga_upd_items ADD CONSTRAINT chk_ga_upd_items_km_before CHECK (km_before IS NULL OR km_before >= 0)');
        }
        if (! $this->constraintExists('ga_upd_items', 'chk_ga_upd_items_km_after')) {
            DB::statement('ALTER TABLE ga_upd_items ADD CONSTRAINT chk_ga_upd_items_km_after CHECK (km_after IS NULL OR km_after >= 0)');
        }
        if (! $this->constraintExists('ga_upd_items', 'chk_ga_upd_items_km_net')) {
            DB::statement('ALTER TABLE ga_upd_items ADD CONSTRAINT chk_ga_upd_items_km_net CHECK (km_net IS NULL OR km_net >= 0)');
        }
        if (! $this->constraintExists('ga_upd_items', 'chk_ga_upd_items_km_order')) {
            DB::statement('ALTER TABLE ga_upd_items ADD CONSTRAINT chk_ga_upd_items_km_order CHECK (km_before IS NULL OR km_after IS NULL OR km_after >= km_before)');
        }
    }

    public function down(): void
    {
        $this->requireMysql();

        if (! Schema::hasTable('ga_upd_items')) {
            return;
        }

        foreach ([
            'chk_ga_upd_items_km_order',
            'chk_ga_upd_items_km_net',
            'chk_ga_upd_items_km_after',
            'chk_ga_upd_items_km_before',
        ] as $constraint) {
            if ($this->constraintExists('ga_upd_items', $constraint)) {
                DB::statement("ALTER TABLE ga_upd_items DROP CONSTRAINT {$constraint}");
            }
        }

        Schema::table('ga_upd_items', function (Blueprint $table): void {
            $drop = array_values(array_filter(
                ['km_before', 'km_after', 'km_net'],
                fn (string $column): bool => Schema::hasColumn('ga_upd_items', $column)
            ));
            if ($drop !== []) {
                $table->dropColumn($drop);
            }
        });
    }

    private function constraintExists(string $table, string $constraintName): bool
    {
        return DB::table('information_schema.table_constraints')
            ->whereRaw('table_schema = DATABASE()')
            ->where('table_name', $table)
            ->where('constraint_name', $constraintName)
            ->exists();
    }

    private function requireMysql(): void
    {
        if (! in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
            throw new RuntimeException('UPD kilometer readings migration requires MySQL/MariaDB.');
        }
    }
};
