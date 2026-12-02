<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Advance Payment (request + settlement) and the Entertainment Sales nominative
 * list. FK columns stay out of CHECK constraints (MySQL 8.0 / MariaDB 11.4).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ga_claims', function (Blueprint $table): void {
            $table->enum('advance_category', ['PERSONAL', 'ENTERTAINMENT'])->nullable()->after('claim_type');
            // Set only on shortfall reimbursement claims; points at the advance request.
            $table->foreignId('advance_claim_id')->nullable()->after('advance_category')
                ->constrained('ga_claims')->restrictOnDelete();
        });
        DB::statement("ALTER TABLE ga_claims ADD CONSTRAINT ga_claims_advance_category_chk CHECK ((claim_type = 'Advance Payment' AND advance_category IS NOT NULL) OR (claim_type <> 'Advance Payment' AND advance_category IS NULL))");

        Schema::create('ga_entertainment_details', function (Blueprint $table): void {
            $table->id();
            // The Entertainment Sales claim, or the ENTERTAINMENT advance request (filled at settlement).
            $table->foreignId('ga_claim_id')->unique()->constrained('ga_claims')->restrictOnDelete();
            $table->date('given_on');
            $table->string('entertainment_type', 40);
            $table->string('entertainment_type_note', 150)->nullable();
            $table->string('venue_name', 200);
            $table->string('venue_address', 500);
            $table->string('business_purpose', 1000);
            $table->string('internal_participants', 500)->nullable();
            $table->foreignId('recorded_by')->constrained('users')->restrictOnDelete();
            $table->timestamps();

            $table->index('recorded_by');
        });

        Schema::create('ga_entertainment_relations', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('ga_entertainment_detail_id')->constrained('ga_entertainment_details')->cascadeOnDelete();
            $table->string('relation_name', 150);
            $table->string('position', 150);
            $table->string('company_name', 200);
            $table->string('business_type', 150);
            $table->unsignedSmallInteger('sort_order')->default(0);
            $table->timestamps();

            $table->index(['ga_entertainment_detail_id', 'sort_order'], 'ga_ent_relations_detail_order_idx');
        });

        Schema::create('ga_advance_settlements', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('advance_claim_id')->unique()->constrained('ga_claims')->restrictOnDelete();
            $table->enum('status', ['SUBMITTED', 'NEED_REVISION', 'AWAITING_PAYMENT', 'COMPLETED'])->default('SUBMITTED');
            $table->enum('outcome', ['REFUND', 'SHORTFALL', 'BALANCED']);
            $table->decimal('advance_amount', 20, 2);
            $table->decimal('realization_amount', 20, 2);
            $table->decimal('difference_amount', 20, 2);
            $table->date('refund_transfer_date')->nullable();
            $table->foreignId('shortfall_bank_account_id')->nullable()->constrained('employee_bank_accounts')->restrictOnDelete();
            $table->string('shortfall_note', 1000)->nullable();
            $table->foreignId('shortfall_claim_id')->nullable()->unique()->constrained('ga_claims')->restrictOnDelete();
            $table->string('remarks', 1000)->nullable();
            $table->unsignedInteger('revision_number')->default(1);
            $table->string('revision_reason', 1000)->nullable();
            $table->foreignId('submitted_by')->constrained('users')->restrictOnDelete();
            $table->timestamp('submitted_at');
            $table->foreignId('verified_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('verified_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->timestamps();

            $table->index('status');
        });
        DB::statement('ALTER TABLE ga_advance_settlements ADD CONSTRAINT ga_settlements_amounts_chk CHECK (advance_amount > 0 AND realization_amount >= 0 AND difference_amount >= 0)');
        DB::statement('ALTER TABLE ga_advance_settlements ADD CONSTRAINT ga_settlements_outcome_chk CHECK ('
            ."(outcome = 'REFUND' AND realization_amount < advance_amount AND difference_amount = advance_amount - realization_amount AND refund_transfer_date IS NOT NULL)"
            ." OR (outcome = 'SHORTFALL' AND realization_amount > advance_amount AND difference_amount = realization_amount - advance_amount)"
            ." OR (outcome = 'BALANCED' AND realization_amount = advance_amount AND difference_amount = 0))");

        Schema::create('ga_advance_settlement_histories', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('ga_advance_settlement_id')->constrained('ga_advance_settlements')->restrictOnDelete();
            $table->string('from_status', 30)->nullable();
            $table->string('to_status', 30);
            $table->string('event', 60);
            $table->foreignId('actor_id')->constrained('users')->restrictOnDelete();
            $table->text('notes')->nullable();
            $table->json('snapshot')->nullable();
            $table->timestamp('created_at')->nullable();

            $table->index(['ga_advance_settlement_id', 'id'], 'ga_settlement_histories_order_idx');
        });

        Schema::table('ga_claim_documents', function (Blueprint $table): void {
            // Settlement documents keep ga_claim_id = advance request so the existing policy applies.
            $table->foreignId('ga_advance_settlement_id')->nullable()->after('ga_claim_id')
                ->constrained('ga_advance_settlements')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        if (DB::table('ga_advance_settlements')->exists()
            || DB::table('ga_entertainment_details')->exists()
            || DB::table('ga_claims')->whereNotNull('advance_category')->exists()) {
            throw new RuntimeException('Cannot roll back advance/entertainment tables while advance or nominative data exists.');
        }

        Schema::table('ga_claim_documents', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('ga_advance_settlement_id');
        });
        Schema::dropIfExists('ga_advance_settlement_histories');
        Schema::dropIfExists('ga_advance_settlements');
        Schema::dropIfExists('ga_entertainment_relations');
        Schema::dropIfExists('ga_entertainment_details');

        DB::statement('ALTER TABLE ga_claims DROP CONSTRAINT ga_claims_advance_category_chk');
        Schema::table('ga_claims', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('advance_claim_id');
            $table->dropColumn('advance_category');
        });
    }
};
