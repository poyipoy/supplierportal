<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Supplier Audit skala 0–4 / N/A (Checklist Audit Subcont, template v2).
 *
 * - supplier_audit_templates.scoring_scheme: cara menjawab per template. Template v1 yang sudah ada
 *   tetap YES_NO_1_5 lewat default, sehingga audit lama tidak berubah.
 * - supplier_audit_answers.answer: tambah SCORED (score 0–4) dan NA (score kosong). CHECK constraint
 *   diperluas; kombinasi v1 (Ya → 1–5, Tidak → kosong) tetap berlaku.
 *
 * Idempoten terhadap skema yang tidak persis hasil migrasi: database yang dibangun dari dump bisa
 * tidak memiliki CHECK v1, dan percobaan yang gagal di tengah bisa sudah menambah kolom. Data
 * divalidasi sebelum DDL pertama agar kegagalan tidak meninggalkan skema setengah jalan.
 */
return new class extends Migration
{
    private const CHECK_NAME = 'supplier_audit_answers_score_check';

    private const LEGACY_CHECK = "(answer IS NULL AND score IS NULL)
        OR (answer IS NOT NULL AND answer = 'NO' AND score IS NULL)
        OR (answer IS NOT NULL AND answer = 'YES' AND (score IS NULL OR score BETWEEN 1 AND 5))";

    private const SCALE_CHECK = self::LEGACY_CHECK."
        OR (answer IS NOT NULL AND answer = 'NA' AND score IS NULL)
        OR (answer IS NOT NULL AND answer = 'SCORED' AND score IS NOT NULL AND score BETWEEN 0 AND 4)";

    public function up(): void
    {
        $enforce = $this->supportsRawEnumChanges();
        if ($enforce) {
            $this->assertRowsSatisfy(self::SCALE_CHECK);
        }

        if (! Schema::hasColumn('supplier_audit_templates', 'scoring_scheme')) {
            Schema::table('supplier_audit_templates', function (Blueprint $table) {
                $table->enum('scoring_scheme', ['YES_NO_1_5', 'SCALE_0_4_NA'])->default('YES_NO_1_5')->after('title');
            });
        }

        if (! $enforce) {
            return;
        }

        // Nilai enum baru ditambahkan di akhir (perubahan metadata saja); data lama memenuhi constraint baru.
        $this->dropCheckIfPresent();
        DB::statement("ALTER TABLE supplier_audit_answers MODIFY answer ENUM('YES', 'NO', 'SCORED', 'NA') NULL");
        DB::statement('ALTER TABLE supplier_audit_answers ADD CONSTRAINT '.self::CHECK_NAME.' CHECK ('.self::SCALE_CHECK.')');
    }

    public function down(): void
    {
        if (DB::table('supplier_audit_answers')->whereIn('answer', ['SCORED', 'NA'])->exists()
            || (Schema::hasColumn('supplier_audit_templates', 'scoring_scheme')
                && DB::table('supplier_audit_templates')->where('scoring_scheme', 'SCALE_0_4_NA')->exists())) {
            throw new RuntimeException('Supplier audit scale answers or templates already exist. Rolling back would discard audit history; keep this migration.');
        }

        if ($this->supportsRawEnumChanges()) {
            $this->assertRowsSatisfy(self::LEGACY_CHECK);
            $this->dropCheckIfPresent();
            DB::statement("ALTER TABLE supplier_audit_answers MODIFY answer ENUM('YES', 'NO') NULL");
            DB::statement('ALTER TABLE supplier_audit_answers ADD CONSTRAINT '.self::CHECK_NAME.' CHECK ('.self::LEGACY_CHECK.')');
        }

        if (Schema::hasColumn('supplier_audit_templates', 'scoring_scheme')) {
            Schema::table('supplier_audit_templates', function (Blueprint $table) {
                $table->dropColumn('scoring_scheme');
            });
        }
    }

    /** Sama dengan migrasi 2026_10_09_000001: enum + CHECK hanya ditegakkan di MySQL/MariaDB. */
    private function supportsRawEnumChanges(): bool
    {
        return in_array(DB::getDriverName(), ['mysql', 'mariadb'], true);
    }

    /** Setiap cabang eksplisit memeriksa answer IS NOT NULL sehingga ekspresi selalu TRUE/FALSE (tidak pernah UNKNOWN). */
    private function assertRowsSatisfy(string $check): void
    {
        $violations = DB::table('supplier_audit_answers')->whereRaw('NOT ('.$check.')')->count();
        if ($violations > 0) {
            throw new RuntimeException("{$violations} supplier audit answers violate the answer/score rules. Fix those rows before running this migration; no schema change was made.");
        }
    }

    /** DROP CONSTRAINT berlaku di MySQL ≥ 8.0.19 dan MariaDB; information_schema.table_constraints ada di keduanya. */
    private function dropCheckIfPresent(): void
    {
        $exists = DB::selectOne(
            "SELECT COUNT(*) AS total FROM information_schema.table_constraints
                WHERE constraint_schema = DATABASE() AND table_name = ? AND constraint_name = ? AND constraint_type = 'CHECK'",
            ['supplier_audit_answers', self::CHECK_NAME],
        );

        if ((int) $exists->total > 0) {
            DB::statement('ALTER TABLE supplier_audit_answers DROP CONSTRAINT '.self::CHECK_NAME);
        }
    }
};
