<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Quotation deadline of a requisition (UTC, NULL = no deadline, as for every
 * requisition that existed before) and the append-only bidding history.
 * pr_id and actor_id are plain copies, like pr_supplier_invitation_events.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('purchase_requisitions', function (Blueprint $table): void {
            $table->dateTime('quotation_deadline_at')->nullable()->after('incoterm');
            $table->index(['status', 'quotation_deadline_at'], 'pr_status_deadline_idx');
        });

        Schema::create('pr_bidding_events', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('pr_id');
            $table->string('event', 32);
            $table->json('payload')->nullable();
            $table->string('reason', 500)->nullable();
            $table->unsignedBigInteger('actor_id')->nullable();
            $table->timestamp('created_at')->useCurrent();

            $table->index(['pr_id', 'created_at', 'id'], 'pr_bidding_events_pr_idx');
        });

        DB::statement("ALTER TABLE pr_bidding_events ADD CONSTRAINT pr_bidding_events_event_chk CHECK (event IN ('deadline_set', 'deadline_extended', 'offers_opened'))");
    }

    public function down(): void
    {
        $events = DB::table('pr_bidding_events')->count();
        $deadlines = DB::table('purchase_requisitions')->whereNotNull('quotation_deadline_at')->count();

        if ($events > 0 || $deadlines > 0) {
            throw new RuntimeException("Cannot roll back quotation deadlines: {$events} history row(s) and {$deadlines} requisition deadline(s) exist.");
        }

        Schema::dropIfExists('pr_bidding_events');
        Schema::table('purchase_requisitions', function (Blueprint $table): void {
            $table->dropIndex('pr_status_deadline_idx');
            $table->dropColumn('quotation_deadline_at');
        });
    }
};
