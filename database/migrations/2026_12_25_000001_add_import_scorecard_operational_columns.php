<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Import Supplier Performance Scorecard v2 (24 Dec 2026):
 * - qc_items.good_qty / ng_qty for actual QC physical & defect counts (backfilled for legacy OK rows only)
 * - shipments.is_replacement / replacement_claim_id to exclude NG replacement shipments from Quantity/Delivery/Docs
 * - purchase_orders.short_closed_* for Purchasing short-close audit trail
 * - quotations.first_submitted_at (immutable on revisions) and purchase_requisitions.submitted_at for Quotation Response KPI
 * - composite indexes on qc_inspections and purchase_orders for rolling 3/6/12-month window queries
 */
return new class extends Migration
{
    public function up(): void
    {
        $this->requireMysql();

        Schema::table('qc_items', function (Blueprint $table): void {
            if (! Schema::hasColumn('qc_items', 'good_qty')) {
                $table->unsignedInteger('good_qty')->nullable()->after('status');
            }
            if (! Schema::hasColumn('qc_items', 'ng_qty')) {
                $table->unsignedInteger('ng_qty')->nullable()->after('good_qty');
            }
        });

        // Backfill legacy OK rows only: NG legacy rows stay NULL so Quality/Quantity exclude them per Legacy NULL rule.
        DB::statement("
            UPDATE qc_items qi
            LEFT JOIN shipment_items si ON si.id = qi.shipment_item_id
            LEFT JOIN pr_items pi ON pi.id = qi.pr_item_id
            SET qi.good_qty = COALESCE(si.shipped_qty, GREATEST(COALESCE(pi.quantity, 1), 1)),
                qi.ng_qty = 0
            WHERE qi.status = 'ok'
              AND qi.good_qty IS NULL
              AND qi.ng_qty IS NULL
        ");

        if (! $this->constraintExists('qc_items', 'qc_items_qty_pair_chk')) {
            DB::statement('ALTER TABLE qc_items ADD CONSTRAINT qc_items_qty_pair_chk CHECK ((good_qty IS NULL AND ng_qty IS NULL) OR (good_qty IS NOT NULL AND ng_qty IS NOT NULL))');
        }

        Schema::table('shipments', function (Blueprint $table): void {
            if (! Schema::hasColumn('shipments', 'is_replacement')) {
                $table->boolean('is_replacement')->default(false)->after('status');
            }
            if (! Schema::hasColumn('shipments', 'replacement_claim_id')) {
                $table->foreignId('replacement_claim_id')->nullable()->after('is_replacement')->constrained('material_claims')->nullOnDelete();
            }
        });

        if (! $this->indexExists('shipments', 'shipments_supplier_repl_idx')) {
            Schema::table('shipments', function (Blueprint $table): void {
                $table->index(['supplier_id', 'is_replacement', 'status'], 'shipments_supplier_repl_idx');
            });
        }

        Schema::table('purchase_orders', function (Blueprint $table): void {
            if (! Schema::hasColumn('purchase_orders', 'short_closed_at')) {
                $table->timestamp('short_closed_at')->nullable()->after('actual_arrival');
            }
            if (! Schema::hasColumn('purchase_orders', 'short_closed_by')) {
                $table->foreignId('short_closed_by')->nullable()->after('short_closed_at')->constrained('users')->nullOnDelete();
            }
            if (! Schema::hasColumn('purchase_orders', 'short_close_reason')) {
                $table->text('short_close_reason')->nullable()->after('short_closed_by');
            }
        });

        if (! $this->constraintExists('purchase_orders', 'po_short_close_audit_chk')) {
            // Non-FK columns only for MySQL 8.0 + MariaDB 11.4 compatibility.
            DB::statement('ALTER TABLE purchase_orders ADD CONSTRAINT po_short_close_audit_chk CHECK ((short_closed_at IS NULL AND short_close_reason IS NULL) OR (short_closed_at IS NOT NULL AND short_close_reason IS NOT NULL))');
        }

        if (! $this->indexExists('purchase_orders', 'po_supplier_status_created_idx')) {
            Schema::table('purchase_orders', function (Blueprint $table): void {
                $table->index(['supplier_id', 'deleted_at', 'status', 'created_at'], 'po_supplier_status_created_idx');
            });
        }

        Schema::table('quotations', function (Blueprint $table): void {
            if (! Schema::hasColumn('quotations', 'first_submitted_at')) {
                $table->timestamp('first_submitted_at')->nullable()->after('submitted_at');
            }
        });

        if (Schema::hasTable('negotiation_offer_versions') && Schema::hasTable('negotiation_threads')) {
            DB::statement("
                UPDATE quotations q
                LEFT JOIN (
                    SELECT nt.quotation_id, MIN(nov.created_at) AS earliest_offer_at
                    FROM negotiation_offer_versions nov
                    INNER JOIN negotiation_threads nt ON nt.id = nov.negotiation_thread_id
                    WHERE nov.party = 'SUPPLIER'
                      AND nov.kind IN ('offer', 'no_bid')
                      AND nt.quotation_id IS NOT NULL
                    GROUP BY nt.quotation_id
                ) earliest ON earliest.quotation_id = q.id
                SET q.first_submitted_at = COALESCE(earliest.earliest_offer_at, q.submitted_at)
                WHERE q.first_submitted_at IS NULL
                  AND q.status <> 'draft'
                  AND (earliest.earliest_offer_at IS NOT NULL OR q.submitted_at IS NOT NULL)
            ");
        } else {
            DB::statement("
                UPDATE quotations
                SET first_submitted_at = submitted_at
                WHERE first_submitted_at IS NULL
                  AND status <> 'draft'
                  AND submitted_at IS NOT NULL
            ");
        }

        Schema::table('purchase_requisitions', function (Blueprint $table): void {
            if (! Schema::hasColumn('purchase_requisitions', 'submitted_at')) {
                $table->timestamp('submitted_at')->nullable()->after('status');
            }
        });

        DB::statement("
            UPDATE purchase_requisitions
            SET submitted_at = created_at
            WHERE submitted_at IS NULL
              AND status <> 'draft'
              AND created_at IS NOT NULL
        ");

        if (! $this->indexExists('qc_inspections', 'qc_inspections_po_inspected_idx')) {
            Schema::table('qc_inspections', function (Blueprint $table): void {
                $table->index(['po_id', 'deleted_at', 'inspected_at'], 'qc_inspections_po_inspected_idx');
            });
        }

        if (! $this->indexExists('qc_inspections', 'qc_inspections_window_idx')) {
            Schema::table('qc_inspections', function (Blueprint $table): void {
                $table->index(['deleted_at', 'inspected_at'], 'qc_inspections_window_idx');
            });
        }
    }

    public function down(): void
    {
        $this->requireMysql();

        if ($this->indexExists('qc_inspections', 'qc_inspections_window_idx')) {
            Schema::table('qc_inspections', function (Blueprint $table): void {
                $table->dropIndex('qc_inspections_window_idx');
            });
        }

        if ($this->indexExists('qc_inspections', 'qc_inspections_po_inspected_idx')) {
            if (! $this->hasOtherLeadingIndex('qc_inspections', 'po_id', 'qc_inspections_po_inspected_idx')) {
                Schema::table('qc_inspections', function (Blueprint $table): void {
                    $table->index('po_id', 'qc_inspections_po_id_foreign');
                });
            }
            Schema::table('qc_inspections', function (Blueprint $table): void {
                $table->dropIndex('qc_inspections_po_inspected_idx');
            });
        }

        Schema::table('purchase_requisitions', function (Blueprint $table): void {
            if (Schema::hasColumn('purchase_requisitions', 'submitted_at')) {
                $table->dropColumn('submitted_at');
            }
        });

        Schema::table('quotations', function (Blueprint $table): void {
            if (Schema::hasColumn('quotations', 'first_submitted_at')) {
                $table->dropColumn('first_submitted_at');
            }
        });

        if ($this->indexExists('purchase_orders', 'po_supplier_status_created_idx')) {
            if (! $this->hasOtherLeadingIndex('purchase_orders', 'supplier_id', 'po_supplier_status_created_idx')) {
                Schema::table('purchase_orders', function (Blueprint $table): void {
                    $table->index('supplier_id', 'purchase_orders_supplier_id_foreign');
                });
            }
            Schema::table('purchase_orders', function (Blueprint $table): void {
                $table->dropIndex('po_supplier_status_created_idx');
            });
        }

        if ($this->constraintExists('purchase_orders', 'po_short_close_audit_chk')) {
            DB::statement('ALTER TABLE purchase_orders DROP CONSTRAINT po_short_close_audit_chk');
        }

        Schema::table('purchase_orders', function (Blueprint $table): void {
            if (Schema::hasColumn('purchase_orders', 'short_close_reason')) {
                $table->dropColumn('short_close_reason');
            }
            if (Schema::hasColumn('purchase_orders', 'short_closed_by')) {
                $table->dropConstrainedForeignId('short_closed_by');
            }
            if (Schema::hasColumn('purchase_orders', 'short_closed_at')) {
                $table->dropColumn('short_closed_at');
            }
        });

        if ($this->indexExists('shipments', 'shipments_supplier_repl_idx')) {
            if (! $this->hasOtherLeadingIndex('shipments', 'supplier_id', 'shipments_supplier_repl_idx')) {
                Schema::table('shipments', function (Blueprint $table): void {
                    $table->index('supplier_id', 'shipments_supplier_id_foreign');
                });
            }
            Schema::table('shipments', function (Blueprint $table): void {
                $table->dropIndex('shipments_supplier_repl_idx');
            });
        }

        Schema::table('shipments', function (Blueprint $table): void {
            if (Schema::hasColumn('shipments', 'replacement_claim_id')) {
                $table->dropConstrainedForeignId('replacement_claim_id');
            }
            if (Schema::hasColumn('shipments', 'is_replacement')) {
                $table->dropColumn('is_replacement');
            }
        });

        if ($this->constraintExists('qc_items', 'qc_items_qty_pair_chk')) {
            DB::statement('ALTER TABLE qc_items DROP CONSTRAINT qc_items_qty_pair_chk');
        }

        Schema::table('qc_items', function (Blueprint $table): void {
            $drop = array_values(array_filter(['ng_qty', 'good_qty'], static fn (string $c): bool => Schema::hasColumn('qc_items', $c)));
            if ($drop !== []) {
                $table->dropColumn($drop);
            }
        });
    }

    private function constraintExists(string $table, string $constraintName): bool
    {
        return DB::table('information_schema.table_constraints')
            ->whereRaw('table_schema = DATABASE()')
            ->where('table_name', $table)
            ->where('constraint_name', $constraintName)
            ->exists();
    }

    private function indexExists(string $table, string $indexName): bool
    {
        return DB::table('information_schema.statistics')
            ->whereRaw('table_schema = DATABASE()')
            ->where('table_name', $table)
            ->where('index_name', $indexName)
            ->exists();
    }

    private function hasOtherLeadingIndex(string $table, string $column, string $excludingIndexName): bool
    {
        return DB::table('information_schema.statistics')
            ->whereRaw('table_schema = DATABASE()')
            ->where('table_name', $table)
            ->where('column_name', $column)
            ->where('seq_in_index', 1)
            ->where('index_name', '!=', $excludingIndexName)
            ->exists();
    }

    private function requireMysql(): void
    {
        if (! in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
            throw new RuntimeException('Import scorecard migration requires the project MySQL/MariaDB database platform.');
        }
    }
};
