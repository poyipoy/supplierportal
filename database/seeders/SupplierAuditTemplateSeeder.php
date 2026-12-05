<?php

namespace Database\Seeders;

use App\Models\SupplierAuditCriterion;
use App\Models\SupplierAuditSection;
use App\Models\SupplierAuditTemplate;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Template checklist Supplier Audit yang disetujui, satu fixture per versi:
 *
 * - v1: "FORM CHECKLIST AUDIT SUPPLIER & VENDOR — ISO 14001, ISO 9001 & AGC AFC", Ya/Tidak + Score 1–5.
 *   Teks berasal dari Excel terlampir dengan koreksi ejaan yang disetujui
 *   (docs/plans/IMPLEMENTATION-PLAN-SUPPLIER-AUDIT-20261008.md §4).
 * - v2: "Checklist Audit Subcont" (Checklist_Audit_Subcont_2026), Skor 0–4 / N/A; teks verbatim dari Excel.
 *
 * Idempoten per [code, version]; template yang sudah ada tidak pernah diubah. Versi yang baru dibuat
 * menjadi aktif bila ia versi tertinggi; template yang sudah ada tidak mengubah status aktif, sehingga
 * rollback manual (menonaktifkan v2 dan mengaktifkan v1) tidak tertimpa saat seeder dijalankan ulang.
 */
class SupplierAuditTemplateSeeder extends Seeder
{
    /** @var array<int, array{file: string, level_one: int, level_two: int, criteria: int, groups: int}> */
    public const FIXTURES = [
        1 => ['file' => 'supplier_audit_template_v1.json', 'level_one' => 16, 'level_two' => 4, 'criteria' => 121, 'groups' => 17],
        2 => ['file' => 'supplier_audit_template_v2.json', 'level_one' => 9, 'level_two' => 0, 'criteria' => 26, 'groups' => 9],
    ];

    public function run(): void
    {
        foreach (array_keys(self::FIXTURES) as $version) {
            $this->seedVersion($version);
        }
    }

    /**
     * Migrasi 2026_10_09_000002 hanya memanggil versi 1 karena berjalan sebelum kolom scoring_scheme ada.
     */
    public function seedVersion(int $version): SupplierAuditTemplate
    {
        $expected = self::FIXTURES[$version] ?? throw new RuntimeException("Unknown supplier audit template version {$version}.");
        $fixture = $this->fixture($expected['file'], $version);
        $this->assertFixtureShape($fixture, $expected);

        return DB::transaction(function () use ($fixture, $expected) {
            $template = SupplierAuditTemplate::where('code', $fixture['code'])
                ->where('version', $fixture['version'])
                ->lockForUpdate()
                ->first();

            $created = $template === null;
            if ($created) {
                $template = $this->createTemplate($fixture, $expected);
            } else {
                $this->assertStoredTemplate($template, $fixture, $expected);
            }

            $family = SupplierAuditTemplate::where('code', $template->code)->orderByDesc('version')->lockForUpdate()->get();
            /** @var SupplierAuditTemplate $latest */
            $latest = $family->first();

            if (($created && $latest->is($template)) || ! $family->contains('is_active', true)) {
                SupplierAuditTemplate::where('code', $latest->code)->whereKeyNot($latest->getKey())->update(['is_active' => false]);
                $latest->update(['is_active' => true]);
            }

            return $template->fresh();
        });
    }

    private function createTemplate(array $fixture, array $expected): SupplierAuditTemplate
    {
        $attributes = [
            'code' => $fixture['code'],
            'version' => $fixture['version'],
            'title' => $fixture['title'],
            'is_active' => false,
        ];
        // Fixture v1 tidak menyebut scheme: kolomnya belum ada saat v1 di-seed, default DB = YES_NO_1_5.
        if (isset($fixture['scoring_scheme'])) {
            $attributes['scoring_scheme'] = $fixture['scoring_scheme'];
        }
        $template = SupplierAuditTemplate::create($attributes);

        $sectionIds = [];
        foreach ($fixture['sections'] as $source) {
            $parentCode = $source['parent_code'] ?? null;
            $section = SupplierAuditSection::create([
                'supplier_audit_template_id' => $template->id,
                'parent_id' => $parentCode !== null ? $sectionIds[$parentCode] : null,
                'code' => $source['code'],
                'title' => $source['title'],
                'level' => $source['level'],
                'sheet_number' => $source['sheet_number'],
                'sort_order' => $source['sort_order'],
            ]);
            $sectionIds[$source['code']] = $section->id;

            foreach ($source['criteria'] as $criterion) {
                SupplierAuditCriterion::create([
                    'supplier_audit_section_id' => $section->id,
                    'number' => $criterion['number'],
                    'sort_order' => $criterion['sort_order'],
                    'text' => $criterion['text'],
                ]);
            }
        }

        $this->assertStoredTemplate($template, $fixture, $expected);

        return $template;
    }

    private function assertStoredTemplate(SupplierAuditTemplate $template, array $fixture, array $expected): void
    {
        $levelOne = $template->sections()->where('level', 1)->count();
        $levelTwo = $template->sections()->where('level', 2)->count();
        $criteria = $template->criteria()->count();
        $scheme = isset($fixture['scoring_scheme'])
            ? SupplierAuditTemplate::whereKey($template->getKey())->value('scoring_scheme')
            : null;

        if ($levelOne !== $expected['level_one'] || $levelTwo !== $expected['level_two'] || $criteria !== $expected['criteria']
            || $scheme !== ($fixture['scoring_scheme'] ?? null)) {
            throw new RuntimeException('Stored supplier audit template does not match the approved checklist.');
        }
    }

    private function assertFixtureShape(array $fixture, array $expected): void
    {
        $sections = collect($fixture['sections'] ?? []);
        $criteria = $sections->sum(fn (array $section) => count($section['criteria'] ?? []));
        $groups = $sections->filter(fn (array $section) => count($section['criteria'] ?? []) > 0)->count();

        if ($sections->where('level', 1)->count() !== $expected['level_one']
            || $sections->where('level', 2)->count() !== $expected['level_two']
            || $criteria !== $expected['criteria']
            || $groups !== $expected['groups']) {
            throw new RuntimeException('Supplier audit template fixture does not match the approved checklist.');
        }
    }

    private function fixture(string $file, int $version): array
    {
        $path = database_path('data/'.$file);
        $decoded = json_decode((string) file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);

        if (! is_array($decoded) || ! isset($decoded['code'], $decoded['version'], $decoded['title'], $decoded['sections'])
            || (int) $decoded['version'] !== $version
            || (isset($decoded['scoring_scheme']) && ! in_array($decoded['scoring_scheme'], SupplierAuditTemplate::SCHEMES, true))) {
            throw new RuntimeException('Supplier audit template fixture is malformed.');
        }

        return $decoded;
    }
}
