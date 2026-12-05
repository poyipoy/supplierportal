<?php

namespace Tests\Feature\SupplierAudit;

use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\Group;
use RuntimeException;
use Tests\TestCase;

#[Group('schema-migration')]
class SupplierAuditScaleMigrationTest extends TestCase
{
    private const MIGRATION_SCHEMA = 'migrations/2026_12_05_000001_add_score_scale_to_supplier_audits.php';

    private const MIGRATION_SEED = 'migrations/2026_12_05_000002_seed_supplier_audit_subcont_template.php';

    protected function setUp(): void
    {
        parent::setUp();

        if (DB::selectOne('SELECT DATABASE() AS db')->db !== 'adasi_portal_test') {
            throw new RuntimeException('Migration verification requires adasi_portal_test.');
        }

        $this->artisan('migrate:fresh')->assertSuccessful();
    }

    protected function tearDown(): void
    {
        RefreshDatabaseState::$migrated = false;
        parent::tearDown();
    }

    public function test_scale_migrations_activate_subcont_checklist_keep_v1_history_and_guard_rollback(): void
    {
        $this->assertContains(DB::getDriverName(), ['mysql', 'mariadb']);
        $this->assertSame([
            [1, 'YES_NO_1_5', 0],
            [2, 'SCALE_0_4_NA', 1],
        ], $this->templates());

        $schema = require database_path(self::MIGRATION_SCHEMA);
        $seed = require database_path(self::MIGRATION_SEED);

        // Rollback tanpa pemakaian v2: template v2 dihapus, v1 aktif kembali, kolom dan enum kembali seperti semula.
        $seed->down();
        $schema->down();
        $this->assertFalse(Schema::hasColumn('supplier_audit_templates', 'scoring_scheme'));
        $this->assertSame(1, DB::table('supplier_audit_templates')->count());
        $this->assertTrue((bool) DB::table('supplier_audit_templates')->value('is_active'));

        // Audit v1 yang sedang berjalan sebelum migrasi.
        $purchasing = User::factory()->create(['role' => 'purchasing']);
        $legacyTemplateId = (int) DB::table('supplier_audit_templates')->value('id');
        $legacyAuditId = $this->insertAudit(User::factory()->create()->id, $legacyTemplateId, $purchasing->id);
        $criterionId = (int) DB::table('supplier_audit_criteria')->orderBy('sort_order')->value('id');
        $answerId = DB::table('supplier_audit_answers')->insertGetId([
            'supplier_audit_id' => $legacyAuditId,
            'supplier_audit_criterion_id' => $criterionId,
            'section_code_snapshot' => '1',
            'section_title_snapshot' => 'Kebijakan LK3',
            'sheet_number_snapshot' => 1,
            'criterion_number_snapshot' => 1,
            'sort_order_snapshot' => 1,
            'criterion_text_snapshot' => 'Legacy criterion',
            'answer' => 'YES',
            'score' => 5,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        try {
            DB::table('supplier_audit_answers')->where('id', $answerId)->update(['answer' => 'SCORED', 'score' => 3]);
            $this->fail('The pre-scale schema must reject SCORED answers.');
        } catch (QueryException) {
            $this->assertSame('YES', DB::table('supplier_audit_answers')->where('id', $answerId)->value('answer'));
        }

        // Kondisi DB lokal 2 Desember 2026: skema hasil dump tanpa CHECK v1, dan percobaan migrasi yang gagal
        // sudah menambah scoring_scheme tanpa tercatat di ledger. Migrasi harus tetap selesai.
        DB::statement('ALTER TABLE supplier_audit_answers DROP CONSTRAINT supplier_audit_answers_score_check');
        DB::statement("ALTER TABLE supplier_audit_templates ADD COLUMN scoring_scheme ENUM('YES_NO_1_5', 'SCALE_0_4_NA') NOT NULL DEFAULT 'YES_NO_1_5' AFTER title");
        $this->assertFalse($this->hasScoreCheck());

        // Data yang melanggar aturan (termasuk answer NULL dengan score terisi) menghentikan migrasi sebelum DDL pertama.
        foreach ([['NO', 2], [null, 3]] as [$badAnswer, $badScore]) {
            DB::table('supplier_audit_answers')->where('id', $answerId)->update(['answer' => $badAnswer, 'score' => $badScore]);
            try {
                $schema->up();
                $this->fail('Invalid answer rows must stop the migration.');
            } catch (RuntimeException $exception) {
                $this->assertStringContainsString('1 supplier audit answers violate', $exception->getMessage());
            }
            $this->assertSame("enum('YES','NO')", $this->answerColumnType());
            $this->assertFalse($this->hasScoreCheck());
        }
        DB::table('supplier_audit_answers')->where('id', $answerId)->update(['answer' => 'YES', 'score' => 5]);

        // Migrasi ulang: jawaban v1 utuh, template v1 diberi scheme Ya/Tidak, v2 aktif untuk penugasan baru.
        $schema->up();
        $seed->up();
        $this->assertSame("enum('YES','NO','SCORED','NA')", $this->answerColumnType());
        $this->assertTrue($this->hasScoreCheck());
        try {
            DB::table('supplier_audit_answers')->where('id', $answerId)->update(['answer' => 'SCORED', 'score' => null]);
            $this->fail('The restored CHECK constraint must reject SCORED without a score.');
        } catch (QueryException) {
            $this->assertSame(['YES', 5], $this->answer($answerId));
        }
        $this->assertSame([
            [1, 'YES_NO_1_5', 0],
            [2, 'SCALE_0_4_NA', 1],
        ], $this->templates());
        $this->assertSame(['YES', 5], $this->answer($answerId));
        $this->assertSame(26, DB::table('supplier_audit_criteria')
            ->join('supplier_audit_sections', 'supplier_audit_sections.id', '=', 'supplier_audit_criteria.supplier_audit_section_id')
            ->join('supplier_audit_templates', 'supplier_audit_templates.id', '=', 'supplier_audit_sections.supplier_audit_template_id')
            ->where('supplier_audit_templates.version', 2)->count());

        // Setelah v2 dipakai, kedua rollback menolak agar histori audit tidak hilang.
        $scaleTemplateId = (int) DB::table('supplier_audit_templates')->where('version', 2)->value('id');
        $this->insertAudit(User::factory()->create()->id, $scaleTemplateId, $purchasing->id);
        DB::table('supplier_audit_answers')->where('id', $answerId)->update(['answer' => 'NA', 'score' => null]);

        try {
            $seed->down();
            $this->fail('Seed rollback must refuse while audits use checklist v2.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('checklist v2', $exception->getMessage());
        }
        try {
            $schema->down();
            $this->fail('Schema rollback must refuse while scale answers exist.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('scale answers', $exception->getMessage());
        }
        $this->assertTrue(Schema::hasColumn('supplier_audit_templates', 'scoring_scheme'));
        $this->assertSame(['NA', null], $this->answer($answerId));
    }

    /** @return list<array{0:int, 1:string, 2:int}> */
    private function templates(): array
    {
        return DB::table('supplier_audit_templates')->orderBy('version')->get(['version', 'scoring_scheme', 'is_active'])
            ->map(fn ($row) => [(int) $row->version, (string) $row->scoring_scheme, (int) $row->is_active])
            ->all();
    }

    /** @return array{0:?string, 1:?int} */
    private function answer(int $answerId): array
    {
        $row = DB::table('supplier_audit_answers')->where('id', $answerId)->first(['answer', 'score']);

        return [$row->answer, $row->score === null ? null : (int) $row->score];
    }

    private function hasScoreCheck(): bool
    {
        return (int) DB::selectOne(
            "SELECT COUNT(*) AS total FROM information_schema.table_constraints
                WHERE constraint_schema = DATABASE() AND table_name = 'supplier_audit_answers'
                AND constraint_name = 'supplier_audit_answers_score_check' AND constraint_type = 'CHECK'",
        )->total === 1;
    }

    private function answerColumnType(): string
    {
        return (string) DB::selectOne(
            "SELECT column_type AS column_type FROM information_schema.columns
                WHERE table_schema = DATABASE() AND table_name = 'supplier_audit_answers' AND column_name = 'answer'",
        )->column_type;
    }

    private function insertAudit(int $supplierId, int $templateId, int $assignedBy): int
    {
        return DB::table('supplier_audits')->insertGetId([
            'supplier_id' => $supplierId,
            'supplier_audit_template_id' => $templateId,
            'period_label' => '2026 Semester II',
            'status' => 'ASSIGNED',
            'assigned_by' => $assignedBy,
            'assigned_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }
}
