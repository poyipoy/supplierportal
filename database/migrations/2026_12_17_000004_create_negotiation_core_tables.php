<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Negotiation core (plan section 5.2): one thread per quotation, append-only
 * offer versions and lines, the hash-chained audit log, and feature settings.
 *
 * Fixed-value columns are compared as BINARY in their CHECK constraints because
 * the default *_ci collation would accept 'agreed' for 'AGREED'.
 *
 * Rollback refuses once a version or audit row exists: both are evidence.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('negotiation_threads', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('quotation_id')->unique('neg_threads_quotation_unique')->constrained('quotations')->restrictOnDelete();
            $table->foreignId('pr_id')->constrained('purchase_requisitions')->restrictOnDelete();
            $table->foreignId('supplier_id')->constrained('users')->restrictOnDelete();
            $table->foreignId('conversation_id')->nullable()->unique('neg_threads_conversation_unique')->constrained('conversations')->restrictOnDelete();
            $table->string('status', 24);
            $table->string('turn', 12);
            // useCurrent() also stops a server without explicit_defaults_for_timestamp
            // from adding ON UPDATE CURRENT_TIMESTAMP to this column.
            $table->timestamp('turn_started_at')->useCurrent();
            $table->unsignedInteger('current_offer_version')->default(0);
            $table->date('validity_until')->nullable();
            $table->date('response_due_date')->nullable();
            $table->foreignId('approval_requested_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('approval_requested_at')->nullable();
            $table->unsignedInteger('agreed_offer_version')->nullable();
            $table->foreignId('agreed_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('agreed_at')->nullable();
            $table->unsignedInteger('audit_seq')->default(0);
            $table->char('audit_head_hash', 64)->nullable();
            $table->timestamps();

            $table->index(['status', 'turn', 'turn_started_at'], 'neg_threads_turn_idx');
            $table->index(['supplier_id', 'status'], 'neg_threads_supplier_idx');
            $table->index(['status', 'response_due_date'], 'neg_threads_response_due_idx');
            $table->index(['status', 'validity_until'], 'neg_threads_validity_idx');
        });

        $this->addCheck('negotiation_threads', 'neg_threads_status_chk', "CAST(status AS BINARY) IN ('SUBMITTED', 'COUNTERED', 'PENDING_APPROVAL', 'AGREED', 'REJECTED', 'EXPIRED')");
        $this->addCheck('negotiation_threads', 'neg_threads_turn_chk', "CAST(turn AS BINARY) IN ('BUYER', 'SUPPLIER', 'APPROVER', 'NONE') AND (CAST(turn AS BINARY) = 'NONE') = (CAST(status AS BINARY) IN ('AGREED', 'REJECTED'))");
        $this->addCheck('negotiation_threads', 'neg_threads_agreed_chk', "(agreed_offer_version IS NOT NULL) = (CAST(status AS BINARY) = 'AGREED')");
        $this->addCheck('negotiation_threads', 'neg_threads_approval_chk', '(approval_requested_by IS NULL) = (approval_requested_at IS NULL)');

        Schema::create('negotiation_offer_versions', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('negotiation_thread_id')->constrained('negotiation_threads')->restrictOnDelete();
            $table->unsignedInteger('offer_version');
            $table->string('party', 10);
            $table->string('kind', 20);
            $table->unsignedInteger('basis_offer_version')->nullable();
            $table->char('currency', 3);
            // Restrict, not nullOnDelete: the id is part of content_hash.
            $table->foreignId('exchange_rate_id')->nullable()->constrained('exchange_rates')->restrictOnDelete();
            $table->decimal('rate_to_idr', 15, 4)->nullable();
            $table->text('payment_terms')->nullable();
            $table->text('note')->nullable();
            $table->date('estimated_delivery')->nullable();
            $table->date('validity_period')->nullable();
            $table->date('response_due_date')->nullable();
            $table->decimal('total_amount', 20, 4);
            $table->decimal('total_amount_idr', 20, 4)->nullable();
            $table->char('content_hash', 64);
            $table->foreignId('created_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->string('created_by_name')->nullable();
            $table->timestamp('created_at')->useCurrent();

            $table->unique(['negotiation_thread_id', 'offer_version'], 'neg_versions_thread_version_unique');
        });

        $this->addCheck('negotiation_offer_versions', 'neg_versions_party_chk', "CAST(party AS BINARY) IN ('SUPPLIER', 'BUYER')");
        $this->addCheck('negotiation_offer_versions', 'neg_versions_kind_chk', "CAST(kind AS BINARY) IN ('offer', 'no_bid', 'counter', 'counter_accepted', 'offer_held', 'baseline')");
        $this->addCheck('negotiation_offer_versions', 'neg_versions_author_chk', "created_by IS NOT NULL OR CAST(kind AS BINARY) = 'baseline'");

        Schema::create('negotiation_offer_version_lines', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('negotiation_offer_version_id')->constrained('negotiation_offer_versions', 'id', 'neg_lines_version_foreign')->restrictOnDelete();
            // Plain copy, not a foreign key: the line carries its own material snapshot.
            $table->unsignedBigInteger('pr_item_id');
            $table->string('material_name');
            $table->string('shape', 50)->nullable();
            $table->unsignedInteger('requested_qty');
            $table->boolean('is_available')->default(true);
            $table->unsignedInteger('qty')->nullable();
            $table->decimal('price_per_kg', 15, 4)->nullable();
            $table->decimal('weight_per_unit', 12, 4)->nullable();
            $table->decimal('total_weight_kg', 18, 4)->nullable();
            $table->decimal('amount', 20, 4);
            $table->json('dimensions')->nullable();
            $table->text('notes')->nullable();

            $table->unique(['negotiation_offer_version_id', 'pr_item_id'], 'neg_lines_version_item_unique');
        });

        Schema::create('negotiation_audit_events', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('negotiation_thread_id')->constrained('negotiation_threads')->restrictOnDelete();
            $table->unsignedInteger('seq');
            $table->string('event', 40);
            $table->unsignedInteger('offer_version')->nullable();
            // No foreign key: clearing this on user deletion would break the row's hash.
            $table->unsignedBigInteger('actor_id')->nullable();
            $table->string('actor_name')->nullable();
            $table->string('actor_side', 10);
            $table->string('actor_role', 20)->nullable();
            $table->char('session_ref', 64)->nullable();
            $table->char('device_hash', 64)->nullable();
            $table->string('ip_address', 45)->nullable();
            $table->string('user_agent', 255)->nullable();
            $table->char('idempotency_key', 36)->nullable();
            $table->char('request_fingerprint', 64)->nullable();
            $table->json('payload')->nullable();
            $table->char('prev_hash', 64)->nullable();
            $table->char('event_hash', 64);
            $table->string('hash_key_id', 32);
            // DATETIME, so no server setting can default or rewrite a hashed value.
            $table->dateTime('occurred_at');

            $table->unique(['negotiation_thread_id', 'seq'], 'neg_audit_thread_seq_unique');
            $table->unique(['actor_id', 'idempotency_key'], 'neg_audit_actor_key_unique');
        });

        $this->addCheck('negotiation_audit_events', 'neg_audit_actor_side_chk', "CAST(actor_side AS BINARY) IN ('BUYER', 'SUPPLIER', 'SYSTEM')");

        Schema::create('negotiation_settings', function (Blueprint $table): void {
            $table->id();
            $table->string('setting_key', 64)->unique();
            $table->boolean('is_enabled')->default(false);
            $table->json('payload')->nullable();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        // Checked before the first DROP: MySQL DDL cannot be rolled back.
        $versions = Schema::hasTable('negotiation_offer_versions') ? DB::table('negotiation_offer_versions')->count() : 0;
        $events = Schema::hasTable('negotiation_audit_events') ? DB::table('negotiation_audit_events')->count() : 0;

        if ($versions > 0 || $events > 0) {
            throw new RuntimeException("Cannot roll back negotiation evidence: {$versions} offer version(s) and {$events} audit event(s) exist.");
        }

        Schema::dropIfExists('negotiation_offer_version_lines');
        Schema::dropIfExists('negotiation_offer_versions');
        Schema::dropIfExists('negotiation_audit_events');
        Schema::dropIfExists('negotiation_threads');
        Schema::dropIfExists('negotiation_settings');
    }

    private function addCheck(string $table, string $name, string $expression): void
    {
        if (in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
            DB::statement("ALTER TABLE {$table} ADD CONSTRAINT {$name} CHECK ({$expression})");
        }
    }
};
