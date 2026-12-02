<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Renames Entertainment to Entertainment Sales and adds UPD Employee, UPD Sales
 * and Advance Payment (business decision 30 Nov 2026, reversing the
 * 7 Oct 2026 rule that dropped Sales/GA-specific categories).
 */
return new class extends Migration
{
    private const FINAL = ['Entertainment Sales', 'Business Travel', 'Reimburse/Claim', 'UPD Employee', 'UPD Sales', 'Advance Payment'];

    private const PREVIOUS = ['Entertainment', 'Business Travel', 'Reimburse/Claim'];

    public function up(): void
    {
        $this->requireMysql();

        // Expand first; MySQL DDL commits implicitly, so each phase is safe to repeat.
        DB::statement('ALTER TABLE ga_claims MODIFY claim_type '.$this->enum([...self::PREVIOUS, ...self::FINAL]).' NOT NULL');

        DB::transaction(function (): void {
            DB::table('ga_claims')->where('claim_type', 'Entertainment')->update(['claim_type' => 'Entertainment Sales']);
        });

        if (DB::table('ga_claims')->whereNotIn('claim_type', self::FINAL)->exists()) {
            throw new RuntimeException('GA claim type migration found a value outside the final list; enum contraction stopped.');
        }

        DB::statement('ALTER TABLE ga_claims MODIFY claim_type '.$this->enum(self::FINAL).' NOT NULL');
    }

    public function down(): void
    {
        $this->requireMysql();

        if (DB::table('ga_claims')->whereIn('claim_type', ['UPD Employee', 'UPD Sales', 'Advance Payment'])->exists()) {
            throw new RuntimeException('Cannot roll back GA claim types: UPD Employee, UPD Sales or Advance Payment claims exist.');
        }

        DB::statement('ALTER TABLE ga_claims MODIFY claim_type '.$this->enum([...self::PREVIOUS, ...self::FINAL]).' NOT NULL');
        DB::transaction(function (): void {
            DB::table('ga_claims')->where('claim_type', 'Entertainment Sales')->update(['claim_type' => 'Entertainment']);
        });
        DB::statement('ALTER TABLE ga_claims MODIFY claim_type '.$this->enum(self::PREVIOUS).' NOT NULL');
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

    private function requireMysql(): void
    {
        if (! in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
            throw new RuntimeException('GA claim type migration requires the project MySQL/MariaDB database platform.');
        }
    }
};
