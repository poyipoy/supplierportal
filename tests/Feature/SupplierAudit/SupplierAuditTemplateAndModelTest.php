<?php

namespace Tests\Feature\SupplierAudit;

use App\Models\SupplierAudit;
use App\Models\SupplierAuditSection;
use App\Models\SupplierAuditTemplate;
use App\Support\StatusHelper;
use Database\Seeders\SupplierAuditTemplateSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;

class SupplierAuditTemplateAndModelTest extends SupplierAuditTestCase
{
    public static function activeStatuses(): array
    {
        return array_map(fn ($status) => [$status], SupplierAudit::ACTIVE_STATUSES);
    }

    #[DataProvider('activeStatuses')]
    public function test_database_rejects_a_second_active_audit_even_without_assignment_service(string $status): void
    {
        $audit = $this->assign($this->supplier());
        $copy = $audit->getAttributes();
        unset($copy['id'], $copy['active_supplier_id']);
        $copy['status'] = $status;
        $this->expectException(QueryException::class);
        DB::table('supplier_audits')->insert($copy);
    }

    public function test_terminal_audits_do_not_block_new_assignments_and_history_remains_available(): void
    {
        $supplier = $this->supplier();
        $first = $this->assign($supplier);
        $first->update(['status' => SupplierAudit::STATUS_CANCELLED]);
        $second = $this->assign($supplier);
        $second->update(['status' => SupplierAudit::STATUS_RESULT_PUBLISHED]);
        $third = $this->assign($supplier);

        $this->assertSame(3, SupplierAudit::where('supplier_id', $supplier->id)->count());
        $this->assertNull($first->fresh()->active_supplier_id);
        $this->assertNull($second->fresh()->active_supplier_id);
        $this->assertSame((int) $supplier->id, (int) $third->fresh()->active_supplier_id);
    }

    public function test_reactivating_a_terminal_audit_cannot_create_two_active_audits(): void
    {
        $supplier = $this->supplier();
        $first = $this->assign($supplier);
        $first->update(['status' => SupplierAudit::STATUS_CANCELLED]);
        $this->assign($supplier);
        $this->expectException(QueryException::class);
        $first->update(['status' => SupplierAudit::STATUS_DRAFT]);
    }

    public function test_seeder_creates_the_approved_checklists_and_is_idempotent(): void
    {
        $this->seed(SupplierAuditTemplateSeeder::class);

        $this->assertSame(2, SupplierAuditTemplate::count());
        $template = SupplierAuditTemplate::activeFor();
        $this->assertNotNull($template);
        $this->assertSame(SupplierAuditTemplate::CODE_ISO, $template->code);
        $this->assertSame(2, $template->version, 'Checklist Audit Subcont is the active checklist.');
        $this->assertSame(SupplierAuditTemplate::SCHEME_SCALE, $template->scoring_scheme);
        $this->assertSame(1, SupplierAuditTemplate::where('is_active', true)->count());

        $legacy = $this->legacyTemplate();
        $this->assertSame(SupplierAuditTemplate::SCHEME_YES_NO, $legacy->scoring_scheme);
        $sections = fn () => SupplierAuditSection::where('supplier_audit_template_id', $legacy->id);
        $this->assertSame(16, $sections()->where('level', 1)->count());
        $this->assertSame(4, $sections()->where('level', 2)->count());
        $this->assertSame(121, $legacy->criteria()->count());
        $this->assertSame(17, $sections()->has('criteria')->count());
        $this->assertSame(
            ['2.1' => '2', '6.1' => '6', '6.2' => '6', '12.1' => '12'],
            $sections()->where('level', 2)->with('parent')->orderBy('sort_order')->get()->mapWithKeys(fn ($s) => [$s->code => $s->parent->code])->all(),
        );
        $this->assertSame([1, 2, 3, 4], $sections()->where('level', 1)->distinct()->orderBy('sheet_number')->pluck('sheet_number')->all());
        $this->assertSame(1, $sections()->where('code', '4')->value('sheet_number'));
        $this->assertSame(4, $sections()->where('code', '13')->value('sheet_number'));
    }

    public function test_subcont_checklist_matches_the_approved_excel(): void
    {
        $template = SupplierAuditTemplate::activeFor();
        $sections = SupplierAuditSection::where('supplier_audit_template_id', $template->id)->withCount('criteria')->orderBy('sort_order')->get();

        $this->assertSame('Checklist Audit Subcont', $template->title);
        $this->assertSame([
            '1' => 'PROCESS QUALITY CONTROL',
            '2' => 'OPERATION STANDARD',
            '3' => 'INSPECTION CONTROL',
            '4' => 'INSPECTION TOOLS, MC & EQUIPMENT CONTROL',
            '5' => 'OPERATION CONTROL',
            '6' => 'QUALITY CONTROL REFLECTION',
            '7' => 'NG-PART CONTROL',
            '8' => 'SERVICE RATE',
            '9' => 'K3 (KESELAMATAN & KESEHATAN KERJA)',
        ], $sections->pluck('title', 'code')->all());
        $this->assertSame([3, 3, 2, 2, 3, 4, 3, 3, 3], $sections->pluck('criteria_count')->all());
        $this->assertTrue($sections->every(fn ($section) => $section->level === 1 && $section->parent_id === null && $section->sheet_number === 1));

        $criteria = $template->criteria()->get();
        $this->assertSame(range(1, 26), $criteria->pluck('sort_order')->all());
        $this->assertSame('Setiap perubahan 4M (Man, Machine, Method, Material) dikendalikan, dan customer diberi tahu sebelum perubahan diterapkan.', $criteria->first()->text);
        $this->assertSame('Temuan audit sebelumnya telah ditindaklanjuti sampai berstatus closed.', $criteria->firstWhere('sort_order', 17)->text);
        $this->assertSame('Bahan kimia dan limbah B3 dikelola sesuai aturan: SDS/MSDS, label, penyimpanan, dan TPS limbah.', $criteria->last()->text);
    }

    public function test_seeder_respects_manual_rollback_and_recovers_when_nothing_is_active(): void
    {
        $this->useLegacyTemplate();
        $this->seed(SupplierAuditTemplateSeeder::class);
        $this->assertSame(1, SupplierAuditTemplate::activeFor()->version, 'Re-running the seeder keeps a manual rollback to v1.');

        SupplierAuditTemplate::query()->update(['is_active' => false]);
        $this->seed(SupplierAuditTemplateSeeder::class);
        $this->assertSame(2, SupplierAuditTemplate::activeFor()->version, 'With nothing active, the latest version is activated.');
    }

    public function test_seeded_text_uses_the_approved_corrections(): void
    {
        $legacy = $this->legacyTemplate();
        $sections = fn () => SupplierAuditSection::where('supplier_audit_template_id', $legacy->id);
        $this->assertSame('Peraturan Perundangan dan Persyaratan LK3SR Lainnya', $sections()->where('code', '3')->value('title'));
        $this->assertSame('Kebijakan LK3', $sections()->where('code', '1')->value('title'));
        $this->assertSame(2, $sections()->where('title', 'Penerapan dan Operasi')->count());

        $texts = $legacy->criteria()->pluck('text')->implode("\n");
        $this->assertStringContainsString('akan diperbaiki dan disesuaikan', $texts);
        $this->assertStringContainsString('secara kontinu', $texts);
        $this->assertStringContainsString('tidak mempekerjakan karyawan di bawah umur', $texts);
        foreach (['dieprbaiki', 'dokomunikasikan', 'penympanan', 'metholologi', 'QLKSR ', 'upd ating', 'costumer'] as $typo) {
            $this->assertStringNotContainsString($typo, $texts);
        }
    }

    public function test_status_helper_maps_supplier_audit_statuses(): void
    {
        $this->assertSame('info', StatusHelper::supplierAuditTone('ASSIGNED'));
        $this->assertSame('warning', StatusHelper::supplierAuditTone('REVISION_REQUESTED'));
        $this->assertSame('success', StatusHelper::supplierAuditTone('RESULT_PUBLISHED'));
        $this->assertSame('neutral', StatusHelper::supplierAuditTone('CANCELLED'));
        app()->setLocale('id');
        $this->assertSame('Hasil Terbit', StatusHelper::supplierAuditLabel('RESULT_PUBLISHED'));
    }

    public function test_late_label_follows_business_calendar_boundary(): void
    {
        $supplier = $this->supplier();
        Carbon::setTestNow(Carbon::parse('2026-10-10 03:00:00', 'UTC'));
        $audit = $this->assign($supplier, '2026-10-20');

        // 2026-10-20 23:59:59 WIB = 16:59:59 UTC: masih hari deadline.
        Carbon::setTestNow(Carbon::parse('2026-10-20 16:59:59', 'UTC'));
        $this->assertFalse($audit->fresh()->isLate());
        $this->assertSame(0, SupplierAudit::late()->count());

        // 2026-10-21 00:00 WIB = 17:00 UTC: sudah lewat.
        Carbon::setTestNow(Carbon::parse('2026-10-20 17:00:00', 'UTC'));
        $this->assertTrue($audit->fresh()->isLate());
        $this->assertSame(1, SupplierAudit::late()->count());

        $this->submitComplete($audit, $supplier);
        $this->assertFalse($audit->fresh()->isLate());
        $this->assertSame(0, SupplierAudit::late()->count());

        Carbon::setTestNow();
    }

    public function test_audit_without_deadline_is_never_late(): void
    {
        $audit = $this->assign($this->supplier());
        Carbon::setTestNow(Carbon::parse('2030-01-01 00:00:00', 'UTC'));
        $this->assertFalse($audit->fresh()->isLate());
        Carbon::setTestNow();
    }

    public function test_database_check_constraint_rejects_score_on_no_answer(): void
    {
        if (! in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
            $this->markTestSkipped('CHECK constraint only applies to MySQL/MariaDB.');
        }

        $audit = $this->assign($this->supplier());
        $answer = $this->answerFor($audit, $this->firstCriterionId($audit));

        $this->expectException(QueryException::class);
        $answer->forceFill(['answer' => 'NO', 'score' => 3])->save();
    }

    public function test_database_check_constraint_enforces_scale_combinations(): void
    {
        if (! in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
            $this->markTestSkipped('CHECK constraint only applies to MySQL/MariaDB.');
        }

        $audit = $this->assign($this->supplier());
        $answerId = $this->answerFor($audit, $this->firstCriterionId($audit))->id;
        $write = fn (?string $answer, ?int $score) => DB::table('supplier_audit_answers')->where('id', $answerId)->update(['answer' => $answer, 'score' => $score]);

        foreach ([['SCORED', 0], ['SCORED', 4], ['NA', null], ['YES', 5], ['NO', null], [null, null]] as [$answer, $score]) {
            $write($answer, $score);
            $row = DB::table('supplier_audit_answers')->where('id', $answerId)->first(['answer', 'score']);
            $this->assertSame([$answer, $score], [$row->answer, $row->score === null ? null : (int) $row->score]);
        }

        // MySQL membatalkan statement yang gagal saja, sehingga setiap kombinasi bisa dicoba berurutan.
        // Termasuk answer NULL dengan score terisi (harus gagal, tidak boleh lolos via SQL UNKNOWN).
        foreach ([['SCORED', null], ['SCORED', 5], ['NA', 0], ['YES', 0], ['NO', 2], [null, 0], [null, 3], [null, 5]] as [$answer, $score]) {
            try {
                $write($answer, $score);
                $this->fail("CHECK constraint accepted answer={$answer} score=".var_export($score, true));
            } catch (QueryException) {
                $this->assertNull(DB::table('supplier_audit_answers')->where('id', $answerId)->value('answer'));
            }
        }
    }

    private function legacyTemplate(): SupplierAuditTemplate
    {
        return SupplierAuditTemplate::where('code', SupplierAuditTemplate::CODE_ISO)->where('version', 1)->firstOrFail();
    }
}
