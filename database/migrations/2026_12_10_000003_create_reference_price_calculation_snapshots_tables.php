<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const CHECK_NAME = 'award_reference_price_snapshots_status_coherent';

    public function up(): void
    {
        if (! Schema::hasTable('reference_price_calculation_snapshots')) {
            Schema::create('reference_price_calculation_snapshots', function (Blueprint $table): void {
                $table->id();
                $table->string('calculation_key', 128)->unique();
                $table->foreignId('material_master_id')->nullable()->constrained('material_masters')->nullOnDelete();
                $table->string('shape', 30)->nullable();
                $table->string('dimension_field', 20)->nullable();
                $table->decimal('raw_dimension', 10, 4)->nullable();
                $table->unsignedInteger('rounded_dimension')->nullable();
                $table->foreignId('rule_id')->nullable()->constrained('reference_price_rules')->nullOnDelete();
                $table->string('category_key_snapshot', 120)->nullable();
                $table->string('category_name_snapshot', 150)->nullable();
                $table->unsignedInteger('dimension_min_snapshot')->nullable();
                $table->unsignedInteger('dimension_max_snapshot')->nullable();
                $table->unsignedSmallInteger('benchmark_year');
                $table->string('basis_scope', 30)->default('current_year_ytd');
                $table->timestamp('history_as_of_at');
                $table->string('target_currency', 3);
                $table->string('calculation_method', 40)->default('weighted_average_kg');
                $table->decimal('weighted_average_price_per_kg', 15, 4)->nullable();
                $table->decimal('lowest_price_per_kg', 15, 4)->nullable();
                $table->decimal('highest_price_per_kg', 15, 4)->nullable();
                $table->decimal('last_purchase_price_per_kg', 15, 4)->nullable();
                $table->timestamp('latest_po_at')->nullable();
                $table->unsignedInteger('line_count')->default(0);
                $table->unsignedInteger('po_count')->default(0);
                $table->decimal('total_kg', 15, 4)->default(0);
                $table->unsignedInteger('excluded_line_count')->default(0);
                $table->decimal('excluded_total_kg', 15, 4)->default(0);
                $table->string('status', 20);
                $table->string('reason_code', 40)->nullable();
                $table->timestamp('created_at')->useCurrent();

                $table->index(['material_master_id', 'shape', 'benchmark_year'], 'ref_calc_snap_material_year_idx');
            });
        }

        if (! Schema::hasTable('reference_price_calculation_sources')) {
            Schema::create('reference_price_calculation_sources', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('calculation_snapshot_id')
                    ->constrained('reference_price_calculation_snapshots', 'id', 'ref_calc_sources_snapshot_fk')
                    ->restrictOnDelete();
                $table->string('source_type', 20)->default('portal_po');
                $table->foreignId('purchase_order_id')->nullable()->constrained('purchase_orders')->nullOnDelete();
                $table->foreignId('quotation_item_id')->nullable()->constrained('quotation_items')->nullOnDelete();
                $table->foreignId('benchmark_line_id')->nullable()->constrained('historical_benchmark_lines')->nullOnDelete();
                $table->string('po_number_snapshot', 100)->nullable();
                $table->string('supplier_name_snapshot', 190)->nullable();
                $table->timestamp('po_created_at')->nullable();
                $table->string('source_currency', 3);
                $table->decimal('source_price_per_kg', 15, 4);
                $table->decimal('source_kg', 15, 4);
                $table->decimal('raw_dimension', 10, 4)->nullable();
                $table->unsignedInteger('rounded_dimension')->nullable();
                $table->unsignedSmallInteger('annual_rate_year');
                $table->decimal('source_rate_value', 18, 6)->nullable();
                $table->unsignedInteger('source_rate_revision')->nullable();
                $table->decimal('target_rate_value', 18, 6)->nullable();
                $table->unsignedInteger('target_rate_revision')->nullable();
                $table->decimal('converted_price_per_kg', 15, 4)->nullable();
                $table->decimal('converted_total_amount', 18, 4)->nullable();
                $table->boolean('is_excluded')->default(false);
                $table->string('exclusion_reason', 60)->nullable();
                $table->timestamp('created_at')->useCurrent();
            });
        }

        Schema::table('award_reference_price_snapshots', function (Blueprint $table): void {
            if (! Schema::hasColumn('award_reference_price_snapshots', 'snapshot_mode')) {
                $table->string('snapshot_mode', 30)->default('legacy_manual')->after('purchase_order_id');
            }
            if (! Schema::hasColumn('award_reference_price_snapshots', 'main_calculation_snapshot_id')) {
                $table->foreignId('main_calculation_snapshot_id')
                    ->nullable()
                    ->after('material_reference_price_id')
                    ->constrained('reference_price_calculation_snapshots', 'id', 'award_ref_price_snapshots_main_calc_fk')
                    ->restrictOnDelete();
            }
            if (! Schema::hasColumn('award_reference_price_snapshots', 'alternative_calculation_snapshot_id')) {
                $table->foreignId('alternative_calculation_snapshot_id')
                    ->nullable()
                    ->after('main_calculation_snapshot_id')
                    ->constrained('reference_price_calculation_snapshots', 'id', 'award_ref_price_snapshots_alt_calc_fk')
                    ->restrictOnDelete();
            }
            if (! Schema::hasColumn('award_reference_price_snapshots', 'alternative_status')) {
                $table->string('alternative_status', 20)->nullable()->after('reason_code');
            }
            if (! Schema::hasColumn('award_reference_price_snapshots', 'alternative_reason_code')) {
                $table->string('alternative_reason_code', 40)->nullable()->after('alternative_status');
            }
            if (! Schema::hasColumn('award_reference_price_snapshots', 'alternative_reference_price_per_kg')) {
                $table->decimal('alternative_reference_price_per_kg', 15, 4)->nullable()->after('converted_reference_price_per_kg');
            }
            if (! Schema::hasColumn('award_reference_price_snapshots', 'alternative_diff_amount_per_kg')) {
                $table->decimal('alternative_diff_amount_per_kg', 15, 4)->nullable()->after('diff_percent');
            }
            if (! Schema::hasColumn('award_reference_price_snapshots', 'alternative_diff_percent')) {
                $table->decimal('alternative_diff_percent', 9, 4)->nullable()->after('alternative_diff_amount_per_kg');
            }
        });

        if (in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
            if ($this->hasCheckConstraint('award_reference_price_snapshots', self::CHECK_NAME)) {
                DB::statement('ALTER TABLE award_reference_price_snapshots DROP CONSTRAINT '.self::CHECK_NAME);
            }
            DB::statement(<<<'SQL'
                ALTER TABLE award_reference_price_snapshots
                ADD CONSTRAINT award_reference_price_snapshots_status_coherent
                CHECK (
                    (CAST(status AS BINARY) = 'matched' AND (material_reference_price_id IS NOT NULL OR main_calculation_snapshot_id IS NOT NULL))
                    OR (CAST(status AS BINARY) = 'not_available' AND reason_code IS NOT NULL)
                )
                SQL);
        }
    }

    public function down(): void
    {
        $calcSnapshots = Schema::hasTable('reference_price_calculation_snapshots')
            ? DB::table('reference_price_calculation_snapshots')->count()
            : 0;
        $historicalAwards = Schema::hasTable('award_reference_price_snapshots')
            && Schema::hasColumn('award_reference_price_snapshots', 'main_calculation_snapshot_id')
            ? DB::table('award_reference_price_snapshots')->whereNotNull('main_calculation_snapshot_id')->count()
            : 0;

        if ($calcSnapshots > 0 || $historicalAwards > 0) {
            throw new RuntimeException('Cannot roll back historical reference price calculation snapshots while immutable rows exist.');
        }

        if (in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
            if ($this->hasCheckConstraint('award_reference_price_snapshots', self::CHECK_NAME)) {
                DB::statement('ALTER TABLE award_reference_price_snapshots DROP CONSTRAINT '.self::CHECK_NAME);
            }
            DB::statement(<<<'SQL'
                ALTER TABLE award_reference_price_snapshots
                ADD CONSTRAINT award_reference_price_snapshots_status_coherent
                CHECK (
                    (CAST(status AS BINARY) = 'matched' AND material_reference_price_id IS NOT NULL)
                    OR (CAST(status AS BINARY) = 'not_available' AND reason_code IS NOT NULL)
                )
                SQL);
        }

        if (Schema::hasTable('award_reference_price_snapshots')) {
            Schema::table('award_reference_price_snapshots', function (Blueprint $table): void {
                if ($this->hasForeignKey('award_reference_price_snapshots', 'award_ref_price_snapshots_main_calc_fk')) {
                    $table->dropForeign('award_ref_price_snapshots_main_calc_fk');
                }
                if ($this->hasForeignKey('award_reference_price_snapshots', 'award_ref_price_snapshots_alt_calc_fk')) {
                    $table->dropForeign('award_ref_price_snapshots_alt_calc_fk');
                }
                $cols = array_values(array_filter([
                    'snapshot_mode',
                    'main_calculation_snapshot_id',
                    'alternative_calculation_snapshot_id',
                    'alternative_status',
                    'alternative_reason_code',
                    'alternative_reference_price_per_kg',
                    'alternative_diff_amount_per_kg',
                    'alternative_diff_percent',
                ], static fn (string $col): bool => Schema::hasColumn('award_reference_price_snapshots', $col)));
                if ($cols !== []) {
                    $table->dropColumn($cols);
                }
            });
        }

        Schema::dropIfExists('reference_price_calculation_sources');
        Schema::dropIfExists('reference_price_calculation_snapshots');
    }

    private function hasCheckConstraint(string $table, string $constraint): bool
    {
        return DB::table('information_schema.TABLE_CONSTRAINTS')
            ->whereRaw('TABLE_SCHEMA = DATABASE()')
            ->where('TABLE_NAME', $table)
            ->where('CONSTRAINT_NAME', $constraint)
            ->where('CONSTRAINT_TYPE', 'CHECK')
            ->exists();
    }

    private function hasForeignKey(string $table, string $constraint): bool
    {
        return DB::table('information_schema.TABLE_CONSTRAINTS')
            ->whereRaw('TABLE_SCHEMA = DATABASE()')
            ->where('TABLE_NAME', $table)
            ->where('CONSTRAINT_NAME', $constraint)
            ->where('CONSTRAINT_TYPE', 'FOREIGN KEY')
            ->exists();
    }
};
