<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * NEG-18: the offer version each quotation on a PO was based on. Additive and
 * nullable: existing PO rows stay NULL ("not captured"), no backfill. Rollback
 * refuses while any row is linked so the audit link is never dropped silently.
 */
return new class extends Migration
{
    private const FOREIGN = 'po_quotations_offer_version_foreign';

    public function up(): void
    {
        if (! Schema::hasColumn('po_quotations', 'negotiation_offer_version_id')) {
            Schema::table('po_quotations', function (Blueprint $table): void {
                $table->unsignedBigInteger('negotiation_offer_version_id')->nullable()->after('quotation_id');
            });
        }

        if (! $this->hasForeign()) {
            Schema::table('po_quotations', function (Blueprint $table): void {
                $table->foreign('negotiation_offer_version_id', self::FOREIGN)
                    ->references('id')->on('negotiation_offer_versions')->restrictOnDelete();
            });
        }
    }

    public function down(): void
    {
        if (! Schema::hasColumn('po_quotations', 'negotiation_offer_version_id')) {
            return;
        }

        $linked = DB::table('po_quotations')->whereNotNull('negotiation_offer_version_id')->count();
        if ($linked > 0) {
            throw new RuntimeException("Cannot roll back po_quotations.negotiation_offer_version_id: {$linked} PO row(s) are linked to an offer version.");
        }

        if ($this->hasForeign()) {
            Schema::table('po_quotations', function (Blueprint $table): void {
                $table->dropForeign(self::FOREIGN);
            });
        }

        Schema::table('po_quotations', function (Blueprint $table): void {
            $table->dropColumn('negotiation_offer_version_id');
        });
    }

    private function hasForeign(): bool
    {
        return collect(Schema::getForeignKeys('po_quotations'))
            ->contains(fn (array $key): bool => strcasecmp((string) $key['name'], self::FOREIGN) === 0);
    }
};
