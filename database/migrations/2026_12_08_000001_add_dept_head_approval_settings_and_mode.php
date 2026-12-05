<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Finance-configurable Department Head approval policy:
 * - Global ON/OFF toggle and per-claim-type allowlist in `finance_approval_settings`.
 * - Per-department override (`default`, `required`, `exempt`) on `departments`.
 *
 * Defaults preserve existing production behavior (`enabled = true`, only `Advance Payment`,
 * every department on `default`) until Finance explicitly changes them.
 */
return new class extends Migration
{
    public function up(): void
    {
        $this->requireMysql();

        if (! Schema::hasTable('finance_approval_settings')) {
            Schema::create('finance_approval_settings', function (Blueprint $table): void {
                $table->id();
                $table->string('setting_key', 64)->unique();
                $table->boolean('is_enabled')->default(true);
                $table->json('payload')->nullable();
                $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamps();
            });
        }

        if (! Schema::hasColumn('departments', 'dept_head_approval_mode')) {
            Schema::table('departments', function (Blueprint $table): void {
                $table->string('dept_head_approval_mode', 20)
                    ->default('default')
                    ->after('head_employee_id');
            });
        }

        if (! $this->constraintExists('departments', 'chk_departments_dept_head_approval_mode')) {
            DB::statement("ALTER TABLE departments ADD CONSTRAINT chk_departments_dept_head_approval_mode CHECK (dept_head_approval_mode IN ('default', 'required', 'exempt'))");
        }

        $now = now();
        DB::table('finance_approval_settings')->updateOrInsert(
            ['setting_key' => 'dept_head_approval'],
            [
                'is_enabled' => true,
                'payload' => json_encode(['claim_types' => ['Advance Payment']], JSON_THROW_ON_ERROR),
                'created_at' => $now,
                'updated_at' => $now,
            ]
        );
    }

    public function down(): void
    {
        $this->requireMysql();

        if ($this->constraintExists('departments', 'chk_departments_dept_head_approval_mode')) {
            DB::statement('ALTER TABLE departments DROP CONSTRAINT chk_departments_dept_head_approval_mode');
        }

        if (Schema::hasColumn('departments', 'dept_head_approval_mode')) {
            Schema::table('departments', function (Blueprint $table): void {
                $table->dropColumn('dept_head_approval_mode');
            });
        }

        Schema::dropIfExists('finance_approval_settings');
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
            throw new RuntimeException('Department Head approval settings migration requires MySQL/MariaDB.');
        }
    }
};

