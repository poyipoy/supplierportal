<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Searchable metadata for failed_jobs, the portal's dead letter queue.
 * Additive and nullable: rows written before this migration keep NULLs, and
 * the framework's own insert does not need to know these columns.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('failed_jobs', function (Blueprint $table) {
            $table->string('job_class', 255)->nullable()->after('queue');
            $table->string('failure_kind', 16)->nullable()->after('job_class');
            $table->string('failure_reason', 32)->nullable()->after('failure_kind');
            $table->string('exception_class', 255)->nullable()->after('failure_reason');
            $table->char('fingerprint', 64)->nullable()->after('exception_class');
            $table->string('entity_type', 64)->nullable()->after('fingerprint');
            $table->unsignedBigInteger('entity_id')->nullable()->after('entity_type');
            $table->timestamp('replayed_at')->nullable()->after('failed_at');
            $table->string('replayed_as', 64)->nullable()->after('replayed_at');
            $table->unsignedInteger('replay_count')->default(0)->after('replayed_as');

            $table->index('failed_at', 'failed_jobs_failed_at_index');
            $table->index('failure_kind', 'failed_jobs_failure_kind_index');
            $table->index('job_class', 'failed_jobs_job_class_index');
            $table->index('fingerprint', 'failed_jobs_fingerprint_index');
            $table->index(['entity_type', 'entity_id'], 'failed_jobs_entity_index');
        });
    }

    public function down(): void
    {
        Schema::table('failed_jobs', function (Blueprint $table) {
            $table->dropIndex('failed_jobs_failed_at_index');
            $table->dropIndex('failed_jobs_failure_kind_index');
            $table->dropIndex('failed_jobs_job_class_index');
            $table->dropIndex('failed_jobs_fingerprint_index');
            $table->dropIndex('failed_jobs_entity_index');
            $table->dropColumn([
                'job_class', 'failure_kind', 'failure_reason', 'exception_class', 'fingerprint',
                'entity_type', 'entity_id', 'replayed_at', 'replayed_as', 'replay_count',
            ]);
        });
    }
};
