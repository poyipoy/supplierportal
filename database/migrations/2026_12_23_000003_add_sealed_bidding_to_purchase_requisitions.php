<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Sealed quotations: a requisition chosen as sealed hides its offers until one
 * Purchasing user opens them after the deadline. offers_opened_by is a plain
 * copy of the user id (a CHECK may not name a column an FK action changes on
 * MySQL), like pr_bidding_events.actor_id.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('purchase_requisitions', function (Blueprint $table): void {
            $table->boolean('is_sealed')->default(false)->after('quotation_deadline_at');
            $table->dateTime('offers_opened_at')->nullable()->after('is_sealed');
            $table->unsignedBigInteger('offers_opened_by')->nullable()->after('offers_opened_at');
        });

        // Once collecting offers, a sealed requisition always has a deadline to open against.
        DB::statement("ALTER TABLE purchase_requisitions ADD CONSTRAINT pr_sealed_deadline_chk CHECK (is_sealed = 0 OR status IN ('draft', 'rejected') OR quotation_deadline_at IS NOT NULL)");
        DB::statement('ALTER TABLE purchase_requisitions ADD CONSTRAINT pr_offers_opened_chk CHECK (offers_opened_at IS NULL OR (is_sealed = 1 AND offers_opened_by IS NOT NULL))');
    }

    public function down(): void
    {
        $sealed = DB::table('purchase_requisitions')->where('is_sealed', true)->count();

        if ($sealed > 0) {
            throw new RuntimeException("Cannot roll back sealed quotations: {$sealed} sealed requisition(s) exist.");
        }

        DB::statement('ALTER TABLE purchase_requisitions DROP CONSTRAINT pr_offers_opened_chk');
        DB::statement('ALTER TABLE purchase_requisitions DROP CONSTRAINT pr_sealed_deadline_chk');
        Schema::table('purchase_requisitions', function (Blueprint $table): void {
            $table->dropColumn(['is_sealed', 'offers_opened_at', 'offers_opened_by']);
        });
    }
};
