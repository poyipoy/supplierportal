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
            $table->foreignId('department_id')
                ->nullable()
                ->after('employee_id')
                ->constrained('departments')
                ->restrictOnDelete();

            $table->index(['department_id', 'status'], 'ga_claims_department_status_idx');
        });

        Schema::table('payment_vouchers', function (Blueprint $table): void {
            $table->foreignId('payee_department_id')
                ->nullable()
                ->after('payee_employee_id')
                ->constrained('departments')
                ->restrictOnDelete();

            $table->index(['payee_department_id', 'status'], 'payment_vouchers_payee_dept_status_idx');
        });

        DB::transaction(function (): void {
            DB::statement(
                'UPDATE ga_claims c
                 INNER JOIN employees e ON e.id = c.employee_id
                 SET c.department_id = e.department_id
                 WHERE c.department_id IS NULL AND e.department_id IS NOT NULL'
            );

            $departmentMap = [];
            foreach (DB::table('departments')->select(['id', 'name'])->orderBy('id')->get() as $department) {
                $collapsed = trim((string) preg_replace('/\s+/u', ' ', (string) $department->name));
                if ($collapsed !== '') {
                    $departmentMap[mb_strtolower($collapsed, 'UTF-8')] = (int) $department->id;
                }
            }

            DB::table('payment_vouchers')
                ->select(['id', 'payee_type', 'payee_employee_id', 'payee_department_snapshot'])
                ->whereNull('payee_department_id')
                ->where(function ($query): void {
                    $query->whereNotNull('payee_department_snapshot')
                        ->orWhere('payee_type', 'EMPLOYEE');
                })
                ->orderBy('id')
                ->chunkById(500, function ($vouchers) use ($departmentMap): void {
                    $employeeIds = [];
                    foreach ($vouchers as $voucher) {
                        if ($voucher->payee_type === 'EMPLOYEE' && $voucher->payee_employee_id !== null) {
                            $employeeIds[] = (int) $voucher->payee_employee_id;
                        }
                    }

                    $employeeDeptMap = $employeeIds === []
                        ? []
                        : DB::table('employees')
                            ->whereIn('id', array_values(array_unique($employeeIds)))
                            ->whereNotNull('department_id')
                            ->pluck('department_id', 'id')
                            ->map(static fn ($id): int => (int) $id)
                            ->all();

                    /** @var array<int, list<int>> $updatesByDept */
                    $updatesByDept = [];

                    foreach ($vouchers as $voucher) {
                        $resolvedDeptId = null;

                        $snapshot = trim((string) preg_replace('/\s+/u', ' ', (string) ($voucher->payee_department_snapshot ?? '')));
                        if ($snapshot !== '') {
                            $key = mb_strtolower($snapshot, 'UTF-8');
                            if (isset($departmentMap[$key])) {
                                $resolvedDeptId = $departmentMap[$key];
                            }
                        }

                        if ($resolvedDeptId === null
                            && $voucher->payee_type === 'EMPLOYEE'
                            && $voucher->payee_employee_id !== null) {
                            $resolvedDeptId = $employeeDeptMap[(int) $voucher->payee_employee_id] ?? null;
                        }

                        if ($resolvedDeptId !== null) {
                            $updatesByDept[$resolvedDeptId][] = (int) $voucher->id;
                        }
                    }

                    foreach ($updatesByDept as $departmentId => $voucherIds) {
                        DB::table('payment_vouchers')
                            ->whereIn('id', $voucherIds)
                            ->update(['payee_department_id' => $departmentId]);
                    }
                });
        });
    }

    public function down(): void
    {
        if (Schema::hasColumn('ga_claims', 'department_id') && Schema::hasColumn('employees', 'department_id')) {
            $diverged = DB::table('ga_claims')
                ->leftJoin('employees', 'employees.id', '=', 'ga_claims.employee_id')
                ->whereNotNull('ga_claims.department_id')
                ->where(function ($query): void {
                    $query->whereNull('employees.department_id')
                        ->orWhereColumn('ga_claims.department_id', '!=', 'employees.department_id');
                })
                ->exists();

            if ($diverged) {
                throw new RuntimeException('Cannot roll back department snapshots: ga_claims has historical department_id values that differ from current employees.department_id.');
            }
        }

        if (Schema::hasColumn('payment_vouchers', 'payee_department_id') && Schema::hasColumn('employees', 'department_id')) {
            $voucherDiverged = DB::table('payment_vouchers')
                ->leftJoin('employees', 'employees.id', '=', 'payment_vouchers.payee_employee_id')
                ->whereNotNull('payment_vouchers.payee_department_id')
                ->where(function ($query): void {
                    $query->whereNull('payment_vouchers.payee_department_snapshot')
                        ->orWhere('payment_vouchers.payee_department_snapshot', '');
                })
                ->where(function ($query): void {
                    $query->whereNull('employees.department_id')
                        ->orWhereColumn('payment_vouchers.payee_department_id', '!=', 'employees.department_id');
                })
                ->exists();

            if ($voucherDiverged) {
                throw new RuntimeException('Cannot roll back department snapshots: payment_vouchers has historical payee_department_id values without text snapshot that differ from current employees.department_id.');
            }
        }

        if (Schema::hasColumn('payment_vouchers', 'payee_department_id')) {
            Schema::table('payment_vouchers', function (Blueprint $table): void {
                $table->dropForeign(['payee_department_id']);
                $table->dropIndex('payment_vouchers_payee_dept_status_idx');
                $table->dropColumn('payee_department_id');
            });
        }

        if (Schema::hasColumn('ga_claims', 'department_id')) {
            Schema::table('ga_claims', function (Blueprint $table): void {
                $table->dropForeign(['department_id']);
                $table->dropIndex('ga_claims_department_status_idx');
                $table->dropColumn('department_id');
            });
        }
    }
};
