<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * UPD Employee & UPD Sales multi-item form revision and Master Employee NPK:
 * - `employees.npk`: optional employee ID number auto-prefilled on UPD claims.
 * - `ga_claims.upd_period` (`YYYY-MM`) and `ga_claims.upd_npk` snapshot.
 * - `ga_upd_items`: line items matching the landscape PERJALANAN DINAS DALAM / LUAR KOTA sheet.
 */
return new class extends Migration
{
    public function up(): void
    {
        $this->requireMysql();

        Schema::table('employees', function (Blueprint $table): void {
            if (! Schema::hasColumn('employees', 'npk')) {
                $table->string('npk', 40)->nullable()->after('name')->index('employees_npk_index');
            }
        });

        Schema::table('ga_claims', function (Blueprint $table): void {
            if (! Schema::hasColumn('ga_claims', 'upd_period')) {
                $table->char('upd_period', 7)->nullable()->after('company_branch');
            }
            if (! Schema::hasColumn('ga_claims', 'upd_npk')) {
                $table->string('upd_npk', 40)->nullable()->after('upd_period');
            }
        });

        if (! Schema::hasTable('ga_upd_items')) {
            Schema::create('ga_upd_items', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('ga_claim_id')->constrained('ga_claims')->cascadeOnDelete();
                $table->unsignedSmallInteger('sort_order')->default(0);
                $table->date('item_date');
                $table->string('claim_description', 180);
                $table->string('destination', 180)->nullable();
                $table->string('eligibility_code', 4)->default('E');
                $table->string('km_over_60', 50)->nullable();
                $table->decimal('amount', 15, 2);
                $table->timestamps();

                $table->index(['ga_claim_id', 'sort_order'], 'ga_upd_items_claim_sort_idx');
            });
        }

        if (! $this->constraintExists('ga_upd_items', 'chk_ga_upd_items_eligibility')) {
            DB::statement("ALTER TABLE ga_upd_items ADD CONSTRAINT chk_ga_upd_items_eligibility CHECK (eligibility_code IN ('E', 'NE'))");
        }

        if (! $this->constraintExists('ga_upd_items', 'chk_ga_upd_items_amount')) {
            DB::statement('ALTER TABLE ga_upd_items ADD CONSTRAINT chk_ga_upd_items_amount CHECK (amount > 0)');
        }
    }

    public function down(): void
    {
        $this->requireMysql();

        if (Schema::hasTable('ga_upd_items')) {
            if ($this->constraintExists('ga_upd_items', 'chk_ga_upd_items_amount')) {
                DB::statement('ALTER TABLE ga_upd_items DROP CONSTRAINT chk_ga_upd_items_amount');
            }
            if ($this->constraintExists('ga_upd_items', 'chk_ga_upd_items_eligibility')) {
                DB::statement('ALTER TABLE ga_upd_items DROP CONSTRAINT chk_ga_upd_items_eligibility');
            }
            Schema::dropIfExists('ga_upd_items');
        }

        Schema::table('ga_claims', function (Blueprint $table): void {
            if (Schema::hasColumn('ga_claims', 'upd_npk')) {
                $table->dropColumn('upd_npk');
            }
            if (Schema::hasColumn('ga_claims', 'upd_period')) {
                $table->dropColumn('upd_period');
            }
        });

        Schema::table('employees', function (Blueprint $table): void {
            if (Schema::hasColumn('employees', 'npk')) {
                $table->dropIndex('employees_npk_index');
                $table->dropColumn('npk');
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
            throw new RuntimeException('UPD items migration requires MySQL/MariaDB.');
        }
    }
};

