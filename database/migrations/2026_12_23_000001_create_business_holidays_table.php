<?php

use Database\Seeders\BusinessHolidaySeeder;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Days on which the office is closed besides weekends. Ships with the 2027 national holidays and
 * joint leave. Rollback refuses while any row names a person in created_by or updated_by, or while
 * the master data audit holds a business_holiday row (which also covers deleted holidays and
 * authors whose account was removed). Rows changed directly in SQL leave neither and are not
 * protected.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('business_holidays', function (Blueprint $table): void {
            $table->id();
            $table->date('date')->unique();
            $table->string('name', 150);
            $table->string('type', 20);
            $table->boolean('is_closed')->default(true);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        DB::statement("ALTER TABLE business_holidays ADD CONSTRAINT business_holidays_type_chk CHECK (type IN ('national', 'joint_leave', 'company'))");

        (new BusinessHolidaySeeder)->run();
    }

    public function down(): void
    {
        $touched = DB::table('business_holidays')
            ->whereNotNull('created_by')
            ->orWhereNotNull('updated_by')
            ->count();

        if ($touched > 0) {
            throw new RuntimeException("Cannot roll back: {$touched} business holiday row(s) were added or edited by a person.");
        }

        $audited = Schema::hasTable('master_data_audit_logs')
            ? DB::table('master_data_audit_logs')->where('entity_type', 'business_holiday')->count()
            : 0;

        if ($audited > 0) {
            throw new RuntimeException("Cannot roll back: the audit holds {$audited} business holiday change(s).");
        }

        Schema::dropIfExists('business_holidays');
    }
};
