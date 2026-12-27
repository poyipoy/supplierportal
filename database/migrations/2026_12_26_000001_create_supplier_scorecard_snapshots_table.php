<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('supplier_scorecard_snapshots', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('supplier_id')->constrained('users')->cascadeOnDelete();
            $table->date('period_end_date');
            $table->unsignedTinyInteger('window_months');
            $table->string('formula_version', 32)->default('scorecard-v2.0');
            $table->string('grade', 4)->default('N/A');
            $table->decimal('total_score', 6, 2)->nullable();
            $table->decimal('price_score', 6, 2)->nullable();
            $table->decimal('quality_score', 6, 2)->nullable();
            $table->decimal('delivery_score', 6, 2)->nullable();
            $table->decimal('quantity_score', 6, 2)->nullable();
            $table->decimal('after_sales_score', 6, 2)->nullable();
            $table->decimal('legality_score', 6, 2)->nullable();
            $table->decimal('median_delivery_days', 6, 1)->nullable();
            $table->unsignedInteger('evaluated_po_count')->default(0);
            $table->boolean('is_normalized')->default(false);
            $table->json('kpi_breakdown_json')->nullable();
            $table->timestamp('captured_at');
            $table->timestamps();

            $table->unique(
                ['supplier_id', 'period_end_date', 'window_months', 'formula_version'],
                'sc_snap_unique_key',
            );
            $table->index(
                ['period_end_date', 'window_months', 'formula_version'],
                'sc_snap_period_idx',
            );
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('supplier_scorecard_snapshots');
    }
};
