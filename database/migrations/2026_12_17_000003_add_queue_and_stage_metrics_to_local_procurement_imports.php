<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * When an import entered the imports queue (queue position and the portal-wide
 * waiting limit) and what each worker stage cost (admin health panel). Both nullable:
 * imports staged before this migration simply show no position or measurements.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('local_procurement_imports', function (Blueprint $table) {
            $table->timestamp('queued_at')->nullable();
            $table->json('stage_metrics')->nullable();
            $table->index(['status', 'queued_at'], 'local_import_queue_position');
            $table->index(['kind', 'checksum', 'status'], 'local_import_checksum');
        });
    }

    public function down(): void
    {
        Schema::table('local_procurement_imports', function (Blueprint $table) {
            $table->dropIndex('local_import_queue_position');
            $table->dropIndex('local_import_checksum');
            $table->dropColumn(['queued_at', 'stage_metrics']);
        });
    }
};
