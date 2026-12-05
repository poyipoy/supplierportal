<?php

use Database\Seeders\SupplierAuditTemplateSeeder;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Mengisi template Supplier Audit v2 "Checklist Audit Subcont" (9 bagian, 26 kriteria, Skor 0–4 / N/A)
 * dan menjadikannya template aktif untuk penugasan baru. Audit yang sudah ditugaskan tetap memakai
 * snapshot v1. Rollback ke v1 tanpa migrasi: nonaktifkan v2 dan aktifkan v1 (is_active).
 */
return new class extends Migration
{
    private const CODE = 'ISO_14001_9001_AGC_AFC';

    public function up(): void
    {
        (new SupplierAuditTemplateSeeder)->seedVersion(2);
    }

    public function down(): void
    {
        $templateId = DB::table('supplier_audit_templates')->where('code', self::CODE)->where('version', 2)->value('id');
        if ($templateId === null) {
            return;
        }

        if (DB::table('supplier_audits')->where('supplier_audit_template_id', $templateId)->exists()) {
            throw new RuntimeException('Supplier audits already use checklist v2. Deactivate it (is_active) instead of rolling back.');
        }

        DB::transaction(function () use ($templateId) {
            // Bagian dan kriteria ikut terhapus lewat FK cascade; v2 tidak punya sub-bagian (parent_id restrict).
            DB::table('supplier_audit_templates')->where('id', $templateId)->delete();

            if (! DB::table('supplier_audit_templates')->where('code', self::CODE)->where('is_active', true)->exists()) {
                $latest = DB::table('supplier_audit_templates')->where('code', self::CODE)->orderByDesc('version')->value('id');
                if ($latest !== null) {
                    DB::table('supplier_audit_templates')->where('id', $latest)->update(['is_active' => true, 'updated_at' => now()]);
                }
            }
        });
    }
};
