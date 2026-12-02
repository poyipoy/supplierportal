<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        DB::statement("ALTER TABLE users MODIFY role ENUM('admin','purchasing','supplier','qc','accounting','finance','ga','employee') NOT NULL DEFAULT 'supplier'");

        Schema::table('employees', function (Blueprint $table): void {
            $table->foreignId('user_id')
                ->nullable()
                ->after('id')
                ->constrained('users')
                ->nullOnDelete();
            $table->unique('user_id', 'employees_user_id_unique');
        });

        Schema::table('payment_vouchers', function (Blueprint $table): void {
            $table->foreignId('ga_claim_id')
                ->nullable()
                ->after('payee_employee_id')
                ->constrained('ga_claims')
                ->nullOnDelete();
            $table->unique('ga_claim_id', 'payment_vouchers_ga_claim_id_unique');
        });
    }

    public function down(): void
    {
        if (DB::table('users')->where('role', 'employee')->exists()) {
            throw new RuntimeException('Cannot rollback: Users with role "employee" exist. Reassign or remove employee users before rolling back.');
        }

        Schema::table('payment_vouchers', function (Blueprint $table): void {
            $table->dropForeign(['ga_claim_id']);
            $table->dropUnique('payment_vouchers_ga_claim_id_unique');
            $table->dropColumn('ga_claim_id');
        });

        Schema::table('employees', function (Blueprint $table): void {
            $table->dropForeign(['user_id']);
            $table->dropUnique('employees_user_id_unique');
            $table->dropColumn('user_id');
        });

        DB::statement("ALTER TABLE users MODIFY role ENUM('admin','purchasing','supplier','qc','accounting','finance','ga') NOT NULL DEFAULT 'supplier'");
    }
};
