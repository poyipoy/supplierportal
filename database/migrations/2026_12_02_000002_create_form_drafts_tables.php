<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Owner-only form drafts kept outside the financial tables: ga_claims and
 * payment_vouchers stay complete documents, numbers are issued at submission.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('form_drafts', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->restrictOnDelete();
            $table->string('form_key', 40);
            // Context for settlement drafts (the advance request being settled).
            $table->foreignId('ga_claim_id')->nullable()->constrained('ga_claims')->restrictOnDelete();
            $table->json('payload');
            $table->string('summary', 200)->nullable();
            $table->unsignedInteger('version')->default(1);
            $table->timestamps();

            $table->unique(['user_id', 'form_key', 'ga_claim_id'], 'form_drafts_owner_context_unique');
            $table->index(['user_id', 'form_key', 'updated_at'], 'form_drafts_owner_recent_idx');
        });

        Schema::create('form_draft_documents', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('form_draft_id')->constrained('form_drafts')->cascadeOnDelete();
            $table->string('field', 40);
            $table->string('file_path')->unique();
            $table->string('original_filename');
            $table->string('mime_type', 150)->nullable();
            $table->unsignedBigInteger('file_size')->default(0);
            $table->foreignId('file_inspection_id')->constrained('file_inspections')->restrictOnDelete();
            $table->foreignId('uploaded_by')->constrained('users')->restrictOnDelete();
            $table->timestamps();

            $table->index(['form_draft_id', 'field']);
        });
    }

    public function down(): void
    {
        if (DB::table('form_drafts')->exists()) {
            throw new RuntimeException('Cannot drop form drafts while user drafts exist; discard them first.');
        }

        Schema::dropIfExists('form_draft_documents');
        Schema::dropIfExists('form_drafts');
    }
};
