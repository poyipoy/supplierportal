<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * GA approval stage (4 Dec 2026): Entertainment Sales, Business Travel, UPD Employee and
 * UPD Sales claims wait in PENDING_GA before they reach Finance or the DRP, and an
 * Entertainment Advance settlement waits in PENDING_GA before Finance verification or its
 * shortfall voucher. Adds the status value to both ENUMs plus GA decision audit columns.
 */
return new class extends Migration
{
    private const CLAIM_PREVIOUS_STATUSES = [
        'SUBMITTED',
        'PENDING_DEPT_HEAD',
        'BASIC_VERIFIED',
        'UNDER_VERIFICATION',
        'NEED_REVISION',
        'READY_TO_PAY',
        'PAID',
        'CANCELLED',
    ];

    private const CLAIM_FINAL_STATUSES = [
        'SUBMITTED',
        'PENDING_DEPT_HEAD',
        'PENDING_GA',
        'BASIC_VERIFIED',
        'UNDER_VERIFICATION',
        'NEED_REVISION',
        'READY_TO_PAY',
        'PAID',
        'CANCELLED',
    ];

    private const SETTLEMENT_PREVIOUS_STATUSES = ['SUBMITTED', 'NEED_REVISION', 'AWAITING_PAYMENT', 'COMPLETED'];

    private const SETTLEMENT_FINAL_STATUSES = ['PENDING_GA', 'SUBMITTED', 'NEED_REVISION', 'AWAITING_PAYMENT', 'COMPLETED'];

    public function up(): void
    {
        $this->requireMysql();

        // MySQL DDL commits implicitly; every step is repeatable after a partial run.
        DB::statement('ALTER TABLE ga_claims MODIFY status '.$this->enum(self::CLAIM_FINAL_STATUSES)." NOT NULL DEFAULT 'SUBMITTED'");
        DB::statement('ALTER TABLE ga_advance_settlements MODIFY status '.$this->enum(self::SETTLEMENT_FINAL_STATUSES)." NOT NULL DEFAULT 'SUBMITTED'");

        Schema::table('ga_claims', function (Blueprint $table): void {
            if (! Schema::hasColumn('ga_claims', 'ga_approved_by')) {
                $table->foreignId('ga_approved_by')->nullable()->after('dept_head_escalated')->constrained('users')->nullOnDelete();
            }
            if (! Schema::hasColumn('ga_claims', 'ga_approved_at')) {
                $table->timestamp('ga_approved_at')->nullable()->after('ga_approved_by');
            }
            if (! Schema::hasColumn('ga_claims', 'ga_rejected_by')) {
                $table->foreignId('ga_rejected_by')->nullable()->after('ga_approved_at')->constrained('users')->nullOnDelete();
            }
            if (! Schema::hasColumn('ga_claims', 'ga_rejected_at')) {
                $table->timestamp('ga_rejected_at')->nullable()->after('ga_rejected_by');
            }
        });

        Schema::table('ga_advance_settlements', function (Blueprint $table): void {
            if (! Schema::hasColumn('ga_advance_settlements', 'ga_approved_by')) {
                $table->foreignId('ga_approved_by')->nullable()->after('submitted_at')->constrained('users')->nullOnDelete();
            }
            if (! Schema::hasColumn('ga_advance_settlements', 'ga_approved_at')) {
                $table->timestamp('ga_approved_at')->nullable()->after('ga_approved_by');
            }
        });

        if (! $this->constraintExists('ga_claims', 'ga_claims_ga_decision_chk')) {
            // Timestamp columns only (no FK columns) for MySQL 8.0 + MariaDB 11.4 compatibility.
            DB::statement('ALTER TABLE ga_claims ADD CONSTRAINT ga_claims_ga_decision_chk CHECK (NOT (ga_approved_at IS NOT NULL AND ga_rejected_at IS NOT NULL))');
        }
    }

    public function down(): void
    {
        $this->requireMysql();

        $claimData = DB::table('ga_claims')
            ->where('status', 'PENDING_GA')
            ->orWhereNotNull('ga_approved_at')
            ->orWhereNotNull('ga_rejected_at')
            ->exists();
        $settlementData = DB::table('ga_advance_settlements')
            ->where('status', 'PENDING_GA')
            ->orWhereNotNull('ga_approved_at')
            ->exists();

        if ($claimData || $settlementData) {
            throw new RuntimeException('Cannot roll back the GA approval migration while PENDING_GA rows or GA decision records exist.');
        }

        if ($this->constraintExists('ga_claims', 'ga_claims_ga_decision_chk')) {
            DB::statement('ALTER TABLE ga_claims DROP CONSTRAINT ga_claims_ga_decision_chk');
        }

        Schema::table('ga_advance_settlements', function (Blueprint $table): void {
            if (Schema::hasColumn('ga_advance_settlements', 'ga_approved_at')) {
                $table->dropColumn('ga_approved_at');
            }
            if (Schema::hasColumn('ga_advance_settlements', 'ga_approved_by')) {
                $table->dropConstrainedForeignId('ga_approved_by');
            }
        });

        Schema::table('ga_claims', function (Blueprint $table): void {
            if (Schema::hasColumn('ga_claims', 'ga_rejected_at')) {
                $table->dropColumn('ga_rejected_at');
            }
            if (Schema::hasColumn('ga_claims', 'ga_rejected_by')) {
                $table->dropConstrainedForeignId('ga_rejected_by');
            }
            if (Schema::hasColumn('ga_claims', 'ga_approved_at')) {
                $table->dropColumn('ga_approved_at');
            }
            if (Schema::hasColumn('ga_claims', 'ga_approved_by')) {
                $table->dropConstrainedForeignId('ga_approved_by');
            }
        });

        DB::statement('ALTER TABLE ga_advance_settlements MODIFY status '.$this->enum(self::SETTLEMENT_PREVIOUS_STATUSES)." NOT NULL DEFAULT 'SUBMITTED'");
        DB::statement('ALTER TABLE ga_claims MODIFY status '.$this->enum(self::CLAIM_PREVIOUS_STATUSES)." NOT NULL DEFAULT 'SUBMITTED'");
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
            throw new RuntimeException('GA approval migration requires the project MySQL/MariaDB database platform.');
        }
    }
};
