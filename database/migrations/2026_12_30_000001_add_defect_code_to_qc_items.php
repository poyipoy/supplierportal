<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The defect type QC chooses for an NG material (App\Enums\QcDefectType). Inspections saved before this column
 * stay null: their type is not known, and it is not guessed from the notes.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('qc_items', 'defect_code')) {
            Schema::table('qc_items', function (Blueprint $table): void {
                $table->string('defect_code', 32)->nullable()->after('status');
            });
        }

        if (! $this->constraintExists()) {
            DB::statement("ALTER TABLE qc_items ADD CONSTRAINT qc_items_defect_ng_chk CHECK (defect_code IS NULL OR status = 'ng')");
        }
    }

    public function down(): void
    {
        if (! Schema::hasColumn('qc_items', 'defect_code')) {
            return;
        }

        if (DB::table('qc_items')->whereNotNull('defect_code')->exists()) {
            throw new RuntimeException('Cannot roll back: qc_items contains defect types recorded by QC.');
        }

        if ($this->constraintExists()) {
            DB::statement('ALTER TABLE qc_items DROP CONSTRAINT qc_items_defect_ng_chk');
        }

        Schema::table('qc_items', function (Blueprint $table): void {
            $table->dropColumn('defect_code');
        });
    }

    private function constraintExists(): bool
    {
        return DB::table('information_schema.table_constraints')
            ->whereRaw('table_schema = DATABASE()')
            ->where('table_name', 'qc_items')
            ->where('constraint_name', 'qc_items_defect_ng_chk')
            ->exists();
    }
};
