<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('employee_bank_accounts', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('employee_id')
                ->constrained('employees')
                ->restrictOnDelete();
            $table->string('bank_name', 100);
            $table->string('account_number', 50);
            $table->string('account_holder_name', 150);
            $table->string('label', 60)->nullable();
            $table->boolean('is_primary')->default(false);
            $table->unsignedTinyInteger('primary_slot')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->unique(['employee_id', 'primary_slot'], 'eba_employee_primary_unique');
            $table->unique(['employee_id', 'bank_name', 'account_number'], 'eba_emp_bank_acc_unique');
            $table->index(['employee_id', 'is_active', 'is_primary'], 'eba_emp_active_primary_idx');
            $table->index(['bank_name', 'account_number'], 'eba_bank_acc_lookup_idx');
        });

        Schema::table('ga_claims', function (Blueprint $table): void {
            $table->foreignId('employee_bank_account_id')
                ->nullable()
                ->after('employee_id')
                ->constrained('employee_bank_accounts')
                ->restrictOnDelete();
            $table->index(['employee_bank_account_id', 'status'], 'ga_claims_bank_status_idx');
        });

        $now = now();
        DB::table('employees')
            ->select(['id', 'bank_name', 'account_number', 'account_holder_name', 'created_at', 'updated_at'])
            ->orderBy('id')
            ->chunkById(200, function ($employees) use ($now): void {
                foreach ($employees as $employee) {
                    $bankName = trim((string) $employee->bank_name);
                    $accountNumber = trim((string) $employee->account_number);
                    $holderName = trim((string) $employee->account_holder_name);

                    if ($bankName === '' || $accountNumber === '' || $holderName === '') {
                        continue;
                    }

                    $bankAccountId = DB::table('employee_bank_accounts')->insertGetId([
                        'employee_id' => $employee->id,
                        'bank_name' => $bankName,
                        'account_number' => $accountNumber,
                        'account_holder_name' => $holderName,
                        'label' => null,
                        'is_primary' => true,
                        'primary_slot' => 1,
                        'is_active' => true,
                        'created_at' => $employee->created_at ?? $now,
                        'updated_at' => $employee->updated_at ?? $now,
                    ]);

                    DB::table('ga_claims')
                        ->where('employee_id', $employee->id)
                        ->whereNull('employee_bank_account_id')
                        ->update(['employee_bank_account_id' => $bankAccountId]);
                }
            });
    }

    public function down(): void
    {
        Schema::table('ga_claims', function (Blueprint $table): void {
            $table->dropForeign(['employee_bank_account_id']);
            $table->dropIndex('ga_claims_bank_status_idx');
            $table->dropColumn('employee_bank_account_id');
        });

        Schema::dropIfExists('employee_bank_accounts');
    }
};
