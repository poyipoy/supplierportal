<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Tracks direct GA edits performed during PENDING_GA approval on claims and
 * advance settlements so PDF vouchers display the italic "edited by GA" marker
 * whenever GA actually modified submitted data.
 */
return new class extends Migration
{
    public function up(): void
    {
        $this->requireMysql();

        Schema::table('ga_claims', function (Blueprint $table): void {
            if (! Schema::hasColumn('ga_claims', 'ga_edited_by')) {
                $table->foreignId('ga_edited_by')->nullable()->after('ga_rejected_at')->constrained('users')->nullOnDelete();
            }
            if (! Schema::hasColumn('ga_claims', 'ga_edited_at')) {
                $table->timestamp('ga_edited_at')->nullable()->after('ga_edited_by');
            }
        });

        Schema::table('ga_advance_settlements', function (Blueprint $table): void {
            if (! Schema::hasColumn('ga_advance_settlements', 'ga_edited_by')) {
                $table->foreignId('ga_edited_by')->nullable()->after('ga_approved_at')->constrained('users')->nullOnDelete();
            }
            if (! Schema::hasColumn('ga_advance_settlements', 'ga_edited_at')) {
                $table->timestamp('ga_edited_at')->nullable()->after('ga_edited_by');
            }
        });
    }

    public function down(): void
    {
        $this->requireMysql();

        Schema::table('ga_advance_settlements', function (Blueprint $table): void {
            if (Schema::hasColumn('ga_advance_settlements', 'ga_edited_at')) {
                $table->dropColumn('ga_edited_at');
            }
            if (Schema::hasColumn('ga_advance_settlements', 'ga_edited_by')) {
                $table->dropConstrainedForeignId('ga_edited_by');
            }
        });

        Schema::table('ga_claims', function (Blueprint $table): void {
            if (Schema::hasColumn('ga_claims', 'ga_edited_at')) {
                $table->dropColumn('ga_edited_at');
            }
            if (Schema::hasColumn('ga_claims', 'ga_edited_by')) {
                $table->dropConstrainedForeignId('ga_edited_by');
            }
        });
    }

    private function requireMysql(): void
    {
        if (! in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
            throw new RuntimeException('GA edit tracking migration requires MySQL/MariaDB.');
        }
    }
};

