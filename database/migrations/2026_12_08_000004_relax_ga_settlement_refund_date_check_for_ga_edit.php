<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Allows GA inline edits that shift a pending settlement into REFUND (before the
 * employee has transferred funds back) to persist while status is PENDING_GA or
 * NEED_REVISION, while still enforcing refund_transfer_date NOT NULL for every
 * SUBMITTED / AWAITING_PAYMENT / COMPLETED refund settlement.
 *
 * Uses DROP CONSTRAINT for MySQL 8.0 + MariaDB 11.4 compatibility.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('ga_advance_settlements')) {
            return;
        }

        if ($this->constraintExists('ga_advance_settlements', 'ga_settlements_outcome_chk')) {
            DB::statement('ALTER TABLE ga_advance_settlements DROP CONSTRAINT ga_settlements_outcome_chk');
        }

        DB::statement(
            'ALTER TABLE ga_advance_settlements ADD CONSTRAINT ga_settlements_outcome_chk CHECK ('
            ."(outcome = 'REFUND' AND realization_amount < advance_amount AND difference_amount = advance_amount - realization_amount AND (refund_transfer_date IS NOT NULL OR status IN ('PENDING_GA', 'NEED_REVISION')))"
            ." OR (outcome = 'SHORTFALL' AND realization_amount > advance_amount AND difference_amount = realization_amount - advance_amount)"
            ." OR (outcome = 'BALANCED' AND realization_amount = advance_amount AND difference_amount = 0))"
        );
    }

    public function down(): void
    {
        if (! Schema::hasTable('ga_advance_settlements')) {
            return;
        }

        if ($this->constraintExists('ga_advance_settlements', 'ga_settlements_outcome_chk')) {
            DB::statement('ALTER TABLE ga_advance_settlements DROP CONSTRAINT ga_settlements_outcome_chk');
        }

        DB::statement(
            'ALTER TABLE ga_advance_settlements ADD CONSTRAINT ga_settlements_outcome_chk CHECK ('
            ."(outcome = 'REFUND' AND realization_amount < advance_amount AND difference_amount = advance_amount - realization_amount AND refund_transfer_date IS NOT NULL)"
            ." OR (outcome = 'SHORTFALL' AND realization_amount > advance_amount AND difference_amount = realization_amount - advance_amount)"
            ." OR (outcome = 'BALANCED' AND realization_amount = advance_amount AND difference_amount = 0))"
        );
    }

    private function constraintExists(string $table, string $constraint): bool
    {
        $row = DB::selectOne(
            'SELECT 1 FROM information_schema.TABLE_CONSTRAINTS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND CONSTRAINT_NAME = ? LIMIT 1',
            [$table, $constraint]
        );

        return $row !== null;
    }
};

