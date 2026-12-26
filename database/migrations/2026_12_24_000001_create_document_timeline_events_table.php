<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Append-only status history of procurement documents, written in the same
 * transaction as the status change. subject_type is a short key, not a class
 * name. Nothing is backfilled: older changes were never recorded.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('document_timeline_events', function (Blueprint $table): void {
            $table->id();
            $table->string('subject_type', 32);
            $table->unsignedBigInteger('subject_id');
            $table->string('event', 64);
            $table->string('from_status', 32)->nullable();
            $table->string('to_status', 32)->nullable();
            $table->foreignId('actor_id')->nullable()->constrained('users')->nullOnDelete();
            $table->text('reason')->nullable();
            $table->json('context')->nullable();
            $table->dateTime('occurred_at', 6);

            $table->index(['subject_type', 'subject_id', 'occurred_at', 'id'], 'doc_timeline_subject_idx');
        });
    }

    public function down(): void
    {
        $events = DB::table('document_timeline_events')->count();

        if ($events > 0) {
            throw new RuntimeException("Cannot roll back the document timeline: {$events} history row(s) exist.");
        }

        Schema::dropIfExists('document_timeline_events');
    }
};
