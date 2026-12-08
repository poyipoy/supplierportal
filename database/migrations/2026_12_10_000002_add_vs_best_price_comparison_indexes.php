<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasIndex('quotations', 'quot_status_deleted_submitted_idx')) {
            Schema::table('quotations', function (Blueprint $table): void {
                $table->index(['status', 'deleted_at', 'submitted_at'], 'quot_status_deleted_submitted_idx');
            });
        }

        if (! Schema::hasIndex('quotation_items', 'qi_quot_avail_pr_item_idx')) {
            Schema::table('quotation_items', function (Blueprint $table): void {
                $table->index(['quotation_id', 'is_available', 'pr_item_id'], 'qi_quot_avail_pr_item_idx');
            });
        }

        if (! Schema::hasIndex('pr_items', 'pri_material_shape_idx')) {
            Schema::table('pr_items', function (Blueprint $table): void {
                $table->index(['material_name', 'shape'], 'pri_material_shape_idx');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasIndex('pr_items', 'pri_material_shape_idx')) {
            Schema::table('pr_items', function (Blueprint $table): void {
                $table->dropIndex('pri_material_shape_idx');
            });
        }

        if (Schema::hasIndex('quotation_items', 'qi_quot_avail_pr_item_idx')) {
            // MySQL InnoDB requires at least one index with `quotation_id` as its leftmost column
            // to support the `quotation_items_quotation_id_foreign` constraint before dropping a
            // composite index that starts with `quotation_id`.
            $hasOtherQuotationIdPrefix = collect(Schema::getIndexes('quotation_items'))
                ->contains(static fn (array $idx): bool => ($idx['name'] ?? '') !== 'qi_quot_avail_pr_item_idx'
                    && (($idx['columns'][0] ?? null) === 'quotation_id'));

            if (! $hasOtherQuotationIdPrefix && ! Schema::hasIndex('quotation_items', 'quotation_items_quotation_id_foreign')) {
                Schema::table('quotation_items', function (Blueprint $table): void {
                    $table->index('quotation_id', 'quotation_items_quotation_id_foreign');
                });
            }

            Schema::table('quotation_items', function (Blueprint $table): void {
                $table->dropIndex('qi_quot_avail_pr_item_idx');
            });
        }

        if (Schema::hasIndex('quotations', 'quot_status_deleted_submitted_idx')) {
            Schema::table('quotations', function (Blueprint $table): void {
                $table->dropIndex('quot_status_deleted_submitted_idx');
            });
        }
    }
};
