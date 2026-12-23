<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Typed copies of the staged GR values, so a confirmed import can be saved with
 * INSERT ... SELECT. Nullable: older staged imports keep using their JSON.
 */
return new class extends Migration
{
    public function up(): void
    {
        // The numbers are joined to the masters, so they must share those columns' collation.
        $grCollation = $this->collation('local_goods_receipts', 'gr_number');
        $poCollation = $this->collation('local_purchase_orders', 'po_number');
        Schema::table('local_procurement_import_records', function (Blueprint $table) use ($grCollation, $poCollation) {
            $table->string('gr_number', 100)->nullable()->collation($grCollation);
            $table->string('po_number', 100)->nullable()->collation($poCollation);
            $table->date('gr_date')->nullable();
            $table->decimal('qty', 12, 4)->nullable();
            $table->string('uom', 3)->nullable();
            $table->text('description')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('local_procurement_import_records', function (Blueprint $table) {
            $table->dropColumn(['gr_number', 'po_number', 'gr_date', 'qty', 'uom', 'description']);
        });
    }

    private function collation(string $table, string $column): string
    {
        return collect(Schema::getColumns($table))->firstWhere('name', $column)['collation'];
    }
};
