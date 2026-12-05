<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Revise Entertainment nominative details from 1:1 to 1:N events per claim
 * (with per-event amount and total_person) and add company_branch letterhead
 * selection on ga_claims and payment_vouchers.
 *
 * Compatible with MySQL 8.0 and MariaDB 11.4:
 * - Creates composite index (ga_claim_id, sort_order) BEFORE dropping UNIQUE(ga_claim_id)
 *   so the existing foreign key always retains a leftmost-prefix index (avoids error 1553).
 * - Uses DROP CONSTRAINT for CHECK constraints.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('ga_claims', 'company_branch')) {
            Schema::table('ga_claims', function (Blueprint $table): void {
                $table->string('company_branch', 32)->default('deltamas')->after('advance_claim_id');
            });
        }
        if (! $this->hasConstraint('ga_claims', 'ga_claims_company_branch_chk')) {
            DB::statement("ALTER TABLE ga_claims ADD CONSTRAINT ga_claims_company_branch_chk CHECK (company_branch IN ('deltamas', 'deltasilicon8', 'tangerang'))");
        }

        if (! Schema::hasColumn('payment_vouchers', 'company_branch')) {
            Schema::table('payment_vouchers', function (Blueprint $table): void {
                $table->string('company_branch', 32)->default('deltamas')->after('source_department');
            });
        }
        if (! $this->hasConstraint('payment_vouchers', 'payment_vouchers_company_branch_chk')) {
            DB::statement("ALTER TABLE payment_vouchers ADD CONSTRAINT payment_vouchers_company_branch_chk CHECK (company_branch IN ('deltamas', 'deltasilicon8', 'tangerang'))");
        }

        Schema::table('ga_entertainment_details', function (Blueprint $table): void {
            if (! Schema::hasColumn('ga_entertainment_details', 'sort_order')) {
                $table->unsignedSmallInteger('sort_order')->default(0)->after('ga_claim_id');
            }
            if (! Schema::hasColumn('ga_entertainment_details', 'amount')) {
                $table->decimal('amount', 20, 2)->nullable()->after('venue_address');
            }
            if (! Schema::hasColumn('ga_entertainment_details', 'total_person')) {
                $table->unsignedSmallInteger('total_person')->nullable()->after('amount');
            }
        });

        DB::statement('ALTER TABLE ga_entertainment_details MODIFY business_purpose VARCHAR(1000) NULL');

        // Backfill legacy 1:1 entertainment rows safely before enforcing NOT NULL + CHECK.
        DB::statement("
            UPDATE ga_entertainment_details d
            INNER JOIN ga_claims c ON c.id = d.ga_claim_id
            LEFT JOIN ga_advance_settlements s ON s.advance_claim_id = c.id
            SET d.amount = CASE
                WHEN c.claim_type = 'Advance Payment' AND s.realization_amount IS NOT NULL AND s.realization_amount > 0 THEN s.realization_amount
                WHEN c.amount > 0 THEN c.amount
                ELSE 0.01
            END
            WHERE d.amount IS NULL
        ");

        DB::statement('
            UPDATE ga_entertainment_details d
            LEFT JOIN (
                SELECT ga_entertainment_detail_id, COUNT(*) AS rel_count
                FROM ga_entertainment_relations
                GROUP BY ga_entertainment_detail_id
            ) r ON r.ga_entertainment_detail_id = d.id
            SET d.total_person = GREATEST(COALESCE(r.rel_count, 0), 1)
            WHERE d.total_person IS NULL
        ');

        DB::statement('ALTER TABLE ga_entertainment_details MODIFY amount DECIMAL(20, 2) NOT NULL');
        DB::statement('ALTER TABLE ga_entertainment_details MODIFY total_person SMALLINT UNSIGNED NOT NULL');

        if (! $this->hasConstraint('ga_entertainment_details', 'ga_ent_details_amount_person_chk')) {
            DB::statement('ALTER TABLE ga_entertainment_details ADD CONSTRAINT ga_ent_details_amount_person_chk CHECK (amount > 0 AND total_person >= 1)');
        }

        // Create replacement composite index first so the FK on ga_claim_id never loses its index.
        if (! $this->hasIndex('ga_entertainment_details', 'ga_ent_details_claim_sort_idx')) {
            Schema::table('ga_entertainment_details', function (Blueprint $table): void {
                $table->index(['ga_claim_id', 'sort_order'], 'ga_ent_details_claim_sort_idx');
            });
        }

        if ($this->hasIndex('ga_entertainment_details', 'ga_entertainment_details_ga_claim_id_unique')) {
            Schema::table('ga_entertainment_details', function (Blueprint $table): void {
                $table->dropUnique('ga_entertainment_details_ga_claim_id_unique');
            });
        }
    }

    public function down(): void
    {
        $hasMultiEventClaims = DB::table('ga_entertainment_details')
            ->select('ga_claim_id')
            ->groupBy('ga_claim_id')
            ->havingRaw('COUNT(*) > 1')
            ->exists();

        if ($hasMultiEventClaims) {
            throw new RuntimeException('Cannot roll back ga_entertainment_details while claims with multiple entertainment events exist.');
        }

        $hasNonDefaultBranch = (Schema::hasColumn('ga_claims', 'company_branch')
                && DB::table('ga_claims')->where('company_branch', '<>', 'deltamas')->exists())
            || (Schema::hasColumn('payment_vouchers', 'company_branch')
                && DB::table('payment_vouchers')->where('company_branch', '<>', 'deltamas')->exists());

        if ($hasNonDefaultBranch) {
            throw new RuntimeException('Cannot roll back company_branch columns while non-default company_branch values exist.');
        }

        // Restore UNIQUE(ga_claim_id) first so FK keeps an index when dropping composite index.
        if (! $this->hasIndex('ga_entertainment_details', 'ga_entertainment_details_ga_claim_id_unique')) {
            Schema::table('ga_entertainment_details', function (Blueprint $table): void {
                $table->unique('ga_claim_id', 'ga_entertainment_details_ga_claim_id_unique');
            });
        }

        if ($this->hasIndex('ga_entertainment_details', 'ga_ent_details_claim_sort_idx')) {
            Schema::table('ga_entertainment_details', function (Blueprint $table): void {
                $table->dropIndex('ga_ent_details_claim_sort_idx');
            });
        }

        if ($this->hasConstraint('ga_entertainment_details', 'ga_ent_details_amount_person_chk')) {
            DB::statement('ALTER TABLE ga_entertainment_details DROP CONSTRAINT ga_ent_details_amount_person_chk');
        }

        DB::table('ga_entertainment_details')->whereNull('business_purpose')->update(['business_purpose' => '']);
        DB::statement('ALTER TABLE ga_entertainment_details MODIFY business_purpose VARCHAR(1000) NOT NULL');

        Schema::table('ga_entertainment_details', function (Blueprint $table): void {
            $drop = array_values(array_filter(
                ['total_person', 'amount', 'sort_order'],
                fn (string $column): bool => Schema::hasColumn('ga_entertainment_details', $column)
            ));
            if ($drop !== []) {
                $table->dropColumn($drop);
            }
        });

        if ($this->hasConstraint('payment_vouchers', 'payment_vouchers_company_branch_chk')) {
            DB::statement('ALTER TABLE payment_vouchers DROP CONSTRAINT payment_vouchers_company_branch_chk');
        }
        if (Schema::hasColumn('payment_vouchers', 'company_branch')) {
            Schema::table('payment_vouchers', function (Blueprint $table): void {
                $table->dropColumn('company_branch');
            });
        }

        if ($this->hasConstraint('ga_claims', 'ga_claims_company_branch_chk')) {
            DB::statement('ALTER TABLE ga_claims DROP CONSTRAINT ga_claims_company_branch_chk');
        }
        if (Schema::hasColumn('ga_claims', 'company_branch')) {
            Schema::table('ga_claims', function (Blueprint $table): void {
                $table->dropColumn('company_branch');
            });
        }
    }

    private function hasConstraint(string $table, string $name): bool
    {
        return DB::table('information_schema.TABLE_CONSTRAINTS')
            ->whereRaw('TABLE_SCHEMA = DATABASE()')
            ->where('TABLE_NAME', $table)
            ->where('CONSTRAINT_NAME', $name)
            ->exists();
    }

    private function hasIndex(string $table, string $name): bool
    {
        return DB::table('information_schema.STATISTICS')
            ->whereRaw('TABLE_SCHEMA = DATABASE()')
            ->where('TABLE_NAME', $table)
            ->where('INDEX_NAME', $name)
            ->exists();
    }
};
