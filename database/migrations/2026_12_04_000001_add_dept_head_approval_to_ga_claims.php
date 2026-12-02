<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Adds Department Head approval workflow state and audit snapshot columns to ga_claims
 * for Advance Payment requests. Payment vouchers already store status as VARCHAR(20),
 * so PENDING_APPROVAL requires no DDL alteration on payment_vouchers.
 */
return new class extends Migration
{
    private const PREVIOUS_STATUSES = [
        'SUBMITTED',
        'BASIC_VERIFIED',
        'UNDER_VERIFICATION',
        'NEED_REVISION',
        'READY_TO_PAY',
        'PAID',
        'CANCELLED',
    ];

    private const FINAL_STATUSES = [
        'SUBMITTED',
        'PENDING_DEPT_HEAD',
        'BASIC_VERIFIED',
        'UNDER_VERIFICATION',
        'NEED_REVISION',
        'READY_TO_PAY',
        'PAID',
        'CANCELLED',
    ];

    public function up(): void
    {
        $this->requireMysql();

        // Expand ENUM safely (MySQL DDL commits implicitly; repeatable after partial runs).
        DB::statement(
            'ALTER TABLE ga_claims MODIFY status '.$this->enum(self::FINAL_STATUSES)." NOT NULL DEFAULT 'SUBMITTED'"
        );

        Schema::table('ga_claims', function (Blueprint $table): void {
            if (! Schema::hasColumn('ga_claims', 'dept_head_employee_id')) {
                $table->foreignId('dept_head_employee_id')
                    ->nullable()
                    ->after('department_id')
                    ->constrained('employees')
                    ->nullOnDelete();
            }

            if (! Schema::hasColumn('ga_claims', 'dept_head_approved_by')) {
                $table->foreignId('dept_head_approved_by')
                    ->nullable()
                    ->after('basic_verified_at')
                    ->constrained('users')
                    ->nullOnDelete();
            }

            if (! Schema::hasColumn('ga_claims', 'dept_head_approved_at')) {
                $table->timestamp('dept_head_approved_at')
                    ->nullable()
                    ->after('dept_head_approved_by');
            }

            if (! Schema::hasColumn('ga_claims', 'dept_head_rejected_by')) {
                $table->foreignId('dept_head_rejected_by')
                    ->nullable()
                    ->after('dept_head_approved_at')
                    ->constrained('users')
                    ->nullOnDelete();
            }

            if (! Schema::hasColumn('ga_claims', 'dept_head_rejected_at')) {
                $table->timestamp('dept_head_rejected_at')
                    ->nullable()
                    ->after('dept_head_rejected_by');
            }

            if (! Schema::hasColumn('ga_claims', 'dept_head_escalated')) {
                $table->boolean('dept_head_escalated')
                    ->default(false)
                    ->after('dept_head_rejected_at');
            }
        });

        $this->ensureIndex('ga_claims', 'ga_claims_dept_status_idx', ['department_id', 'status']);
        $this->ensureIndex('ga_claims', 'ga_claims_status_escalated_idx', ['status', 'dept_head_escalated']);
        $this->ensureDecisionCheckConstraint();
    }

    public function down(): void
    {
        $this->requireMysql();

        $hasDeptHeadData = DB::table('ga_claims')
            ->where('status', 'PENDING_DEPT_HEAD')
            ->orWhereNotNull('dept_head_approved_at')
            ->orWhereNotNull('dept_head_rejected_at')
            ->exists();

        $hasPendingVouchers = DB::table('payment_vouchers')
            ->where('status', 'PENDING_APPROVAL')
            ->exists();

        if ($hasDeptHeadData || $hasPendingVouchers) {
            throw new RuntimeException(
                'Cannot roll back Dept Head approval migration while PENDING_DEPT_HEAD claims, pending vouchers, or Dept Head decision records exist.'
            );
        }

        if ($this->constraintExists('ga_claims', 'ga_claims_dept_head_decision_chk')) {
            DB::statement('ALTER TABLE ga_claims DROP CONSTRAINT ga_claims_dept_head_decision_chk');
        }

        Schema::table('ga_claims', function (Blueprint $table): void {
            if ($this->indexExists('ga_claims', 'ga_claims_dept_status_idx')) {
                $table->dropIndex('ga_claims_dept_status_idx');
            }
            if ($this->indexExists('ga_claims', 'ga_claims_status_escalated_idx')) {
                $table->dropIndex('ga_claims_status_escalated_idx');
            }
            if (Schema::hasColumn('ga_claims', 'dept_head_escalated')) {
                $table->dropColumn('dept_head_escalated');
            }
            if (Schema::hasColumn('ga_claims', 'dept_head_rejected_at')) {
                $table->dropColumn('dept_head_rejected_at');
            }
            if (Schema::hasColumn('ga_claims', 'dept_head_rejected_by')) {
                $table->dropConstrainedForeignId('dept_head_rejected_by');
            }
            if (Schema::hasColumn('ga_claims', 'dept_head_approved_at')) {
                $table->dropColumn('dept_head_approved_at');
            }
            if (Schema::hasColumn('ga_claims', 'dept_head_approved_by')) {
                $table->dropConstrainedForeignId('dept_head_approved_by');
            }
            if (Schema::hasColumn('ga_claims', 'dept_head_employee_id')) {
                $table->dropConstrainedForeignId('dept_head_employee_id');
            }
        });

        DB::statement(
            'ALTER TABLE ga_claims MODIFY status '.$this->enum(self::PREVIOUS_STATUSES)." NOT NULL DEFAULT 'SUBMITTED'"
        );
    }

    /**
     * @param  list<string>  $values
     */
    private function enum(array $values): string
    {
        return 'ENUM('.implode(',', array_map(
            static fn (string $value): string => "'".str_replace("'", "''", $value)."'",
            array_values(array_unique($values))
        )).')';
    }

    /**
     * @param  list<string>  $columns
     */
    private function ensureIndex(string $table, string $indexName, array $columns): void
    {
        if ($this->indexExists($table, $indexName)) {
            return;
        }

        Schema::table($table, function (Blueprint $blueprint) use ($columns, $indexName): void {
            $blueprint->index($columns, $indexName);
        });
    }

    private function ensureDecisionCheckConstraint(): void
    {
        if ($this->constraintExists('ga_claims', 'ga_claims_dept_head_decision_chk')) {
            return;
        }

        // References only timestamp columns (no FK columns) for MySQL 8.0 + MariaDB 11.4 compatibility.
        DB::statement(
            'ALTER TABLE ga_claims ADD CONSTRAINT ga_claims_dept_head_decision_chk CHECK (NOT (dept_head_approved_at IS NOT NULL AND dept_head_rejected_at IS NOT NULL))'
        );
    }

    private function indexExists(string $table, string $indexName): bool
    {
        return DB::table('information_schema.statistics')
            ->whereRaw('table_schema = DATABASE()')
            ->where('table_name', $table)
            ->where('index_name', $indexName)
            ->exists();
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
            throw new RuntimeException('Dept Head approval migration requires the project MySQL/MariaDB database platform.');
        }
    }
};
