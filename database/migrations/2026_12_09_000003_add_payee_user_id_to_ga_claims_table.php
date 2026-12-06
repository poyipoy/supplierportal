<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ga_claims', function (Blueprint $table): void {
            $table->foreignId('payee_user_id')
                ->nullable()
                ->after('employee_id')
                ->constrained('users')
                ->nullOnDelete();
        });

        DB::table('ga_claims')
            ->join('employees', 'employees.id', '=', 'ga_claims.employee_id')
            ->whereNull('ga_claims.payee_user_id')
            ->whereNotNull('employees.user_id')
            ->update([
                'ga_claims.payee_user_id' => DB::raw('employees.user_id'),
            ]);
    }

    public function down(): void
    {
        Schema::table('ga_claims', function (Blueprint $table): void {
            $table->dropForeign(['payee_user_id']);
            $table->dropColumn('payee_user_id');
        });
    }
};
