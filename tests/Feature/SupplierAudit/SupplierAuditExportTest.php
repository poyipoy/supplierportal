<?php

namespace Tests\Feature\SupplierAudit;

use App\Exports\SupplierAuditExport;
use App\Jobs\ProcessExportJob;
use App\Models\ExportJob;
use App\Models\SupplierAudit;
use App\Models\User;
use App\Services\SupplierAudit\SupplierAuditAnswerService;
use App\Services\SupplierAudit\SupplierAuditReviewService;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use RuntimeException;

class SupplierAuditExportTest extends SupplierAuditTestCase
{
    public function test_export_is_only_available_for_submitted_or_published_audits(): void
    {
        Queue::fake();
        $supplier = $this->supplier();
        $audit = $this->assign($supplier);
        $url = route('purchasing.export.supplier-audits.detail', $audit);

        $this->actingAs($this->purchasing)->getJson($url)->assertForbidden();

        $this->submitComplete($audit, $supplier);
        app(SupplierAuditReviewService::class)->requestRevision($this->purchasing, $audit->fresh(), 'Ulang');
        $this->actingAs($this->purchasing)->getJson($url)->assertForbidden();

        $cancelled = $this->assign($this->supplier());
        app(SupplierAuditReviewService::class)->cancel($this->purchasing, $cancelled, 'Batal');
        $this->actingAs($this->purchasing)->postJson(route('purchasing.export.supplier-audits.detail', $cancelled))->assertForbidden();

        Queue::assertNothingPushed();
    }

    public function test_submitted_audit_export_is_queued_for_requesting_purchasing_user(): void
    {
        Queue::fake();
        $supplier = $this->supplier();
        $audit = $this->submitComplete($this->assign($supplier), $supplier);

        $this->actingAs($this->purchasing)->postJson(route('purchasing.export.supplier-audits.detail', $audit))
            ->assertStatus(202)
            ->assertJsonStructure(['message', 'export_job_id', 'status_url']);

        $job = ExportJob::latest('id')->first();
        $this->assertSame($this->purchasing->id, (int) $job->user_id);
        $this->assertSame(SupplierAuditExport::class, $job->export_class);
        $this->assertStringEndsWith('.xlsx', $job->file_name);
        Queue::assertPushed(ProcessExportJob::class);

        $this->actingAs($supplier)->postJson(route('purchasing.export.supplier-audits.detail', $audit))->assertForbidden();
    }

    public function test_workbook_mirrors_template_layout_with_four_sheets(): void
    {
        $this->useLegacyTemplate();
        $supplier = $this->supplier();
        $audit = $this->assign($supplier);
        $answers = $this->completeAnswers($audit, 'YES', 3);
        $ids = array_keys($answers);
        $answers[$ids[1]] = ['answer' => 'NO', 'score' => null];
        app(SupplierAuditAnswerService::class)->save($supplier, $audit, $answers, true);

        app()->setLocale('en');
        $spreadsheet = $this->generate($audit->fresh());

        $this->assertSame(['1', '2', '3', '4'], $spreadsheet->getSheetNames());

        $first = $spreadsheet->getSheet(0);
        $this->assertStringContainsString('FORM CHECKLIST AUDIT SUPPLIER & VENDOR', (string) $first->getCell('A1')->getValue());
        $vendorLine = (string) $first->getCell('A5')->getValue();
        $this->assertStringContainsString('Vendor '.$supplier->id, $vendorLine);
        $this->assertStringContainsString('2026 Semester II', $vendorLine);
        $this->assertStringNotContainsString('#REF', $vendorLine);
        // Selalu berbahasa Indonesia seperti template Excel asli, walau pemohon memakai bahasa Inggris.
        $this->assertSame(
            ['No', 'Kriteria Audit', 'Ya', 'Tidak', 'Score', 'Point', 'Temuan/Catatan'],
            array_map(fn (string $column) => $first->getCell($column.'6')->getValue(), ['A', 'B', 'D', 'E', 'F', 'G', 'H']),
        );
        $this->assertStringStartsWith('Supplier: Vendor '.$supplier->id.' — Periode:', $vendorLine);

        // Baris data pertama: judul bagian 1, lalu kriteria 1.1 (Ya, score 3) dan 1.2 (Tidak).
        $this->assertSame('1', (string) $first->getCell('A7')->getValue());
        $this->assertSame('Kebijakan LK3', $first->getCell('B7')->getValue());
        $this->assertSame(1, (int) $first->getCell('B8')->getValue());
        $this->assertSame('✓', $first->getCell('D8')->getValue());
        $this->assertSame('', (string) $first->getCell('E8')->getValue());
        $this->assertSame(3, (int) $first->getCell('F8')->getValue());
        $this->assertNull($first->getCell('G8')->getValue());
        $this->assertNull($first->getCell('H8')->getValue());
        $this->assertSame('✓', $first->getCell('E9')->getValue());
        $this->assertNull($first->getCell('F9')->getValue());

        // Sub Total kelompok 1 (11 kriteria: baris 8–18) ada di baris 19, sama seperti template.
        $this->assertSame('Sub Total', $first->getCell('A19')->getValue());
        $this->assertSame('=SUM(G8:G18)', $first->getCell('G19')->getValue());

        $subTotals = 0;
        foreach ($spreadsheet->getAllSheets() as $sheet) {
            foreach ($sheet->getRowIterator() as $row) {
                $value = $sheet->getCell('G'.$row->getRowIndex())->getValue();
                if (is_string($value) && str_starts_with($value, '=SUM(')) {
                    $subTotals++;
                    $this->assertStringNotContainsString('!', $value, 'SUM must not reference other sheets');
                }
            }
        }
        $this->assertSame(17, $subTotals);

        $second = $spreadsheet->getSheet(1);
        $this->assertStringContainsString('Vendor '.$supplier->id, (string) $second->getCell('A1')->getValue());
        $this->assertSame('Kriteria Audit', $second->getCell('B2')->getValue());
        $this->assertSame('5', (string) $second->getCell('A3')->getValue());
    }

    public function test_scale_workbook_mirrors_subcont_checklist_with_live_section_formulas(): void
    {
        $supplier = $this->supplier();
        $audit = $this->assign($supplier);
        $answers = $this->completeRatings($audit, '4');
        $ids = array_keys($answers);
        $answers[$ids[1]] = ['rating' => '2'];
        $answers[$ids[2]] = ['rating' => 'NA'];
        $answers[$ids[3]] = ['rating' => '0'];
        app(SupplierAuditAnswerService::class)->save($supplier, $audit, $answers, true);

        // Pemohon berbahasa Inggris tetap menerima workbook berbahasa Indonesia, sama dengan Excel sumber.
        app()->setLocale('en');
        $spreadsheet = $this->generate($audit->fresh());
        $this->assertSame('en', app()->getLocale(), 'The requester locale is restored after rendering.');
        $this->assertSame(['Checklist'], $spreadsheet->getSheetNames());
        $sheet = $spreadsheet->getSheet(0);

        // Kop: identitas audit; Tanggal Audit dan Lead Auditor sengaja kosong untuk auditor.
        $this->assertSame('Checklist Audit Subcont', $sheet->getCell('A1')->getValue());
        $this->assertSame('Supplier', $sheet->getCell('C1')->getValue());
        $this->assertSame('Vendor '.$supplier->id, $sheet->getCell('D1')->getValue());
        $this->assertSame('Tanggal Audit', $sheet->getCell('C2')->getValue());
        $this->assertNull($sheet->getCell('D2')->getValue());
        $this->assertSame('Lead Auditor', $sheet->getCell('C3')->getValue());
        $this->assertNull($sheet->getCell('D3')->getValue());
        $this->assertSame('Periode', $sheet->getCell('C4')->getValue());
        $this->assertSame('2026 Semester II', $sheet->getCell('D4')->getValue());
        $this->assertSame('Skala Skor', $sheet->getCell('A5')->getValue());
        $this->assertStringContainsString('0 = Tidak ada / tidak dilakukan', (string) $sheet->getCell('B5')->getValue());
        $this->assertStringContainsString('N/A = Tidak relevan (dikeluarkan dari skor maksimum)', (string) $sheet->getCell('B5')->getValue());
        $this->assertSame('Temuan', $sheet->getCell('A6')->getValue());
        $this->assertStringContainsString('Observasi = potensi masalah / peluang perbaikan', (string) $sheet->getCell('B6')->getValue());
        $this->assertSame(
            ['No.', 'Item Pemeriksaan / Kriteria', "Skor\n(0–4 / N/A)", 'Catatan Temuan / Bukti Objektif', "Kategori\nTemuan", "Ref. Foto /\nDokumen"],
            array_map(fn (string $column) => $sheet->getCell($column.'8')->getValue(), ['A', 'B', 'C', 'D', 'E', 'F']),
        );

        // Bagian 1 (baris 9) memakai rumus yang sama dengan Excel sumber.
        $max = 'Maks.';
        $achievement = 'Pencapaian';
        $this->assertSame('1', (string) $sheet->getCell('A9')->getValue());
        $this->assertSame('PROCESS QUALITY CONTROL', $sheet->getCell('B9')->getValue());
        $this->assertSame('=IF(COUNT(C10:C12)=0,"",SUM(C10:C12))', $sheet->getCell('C9')->getValue());
        $this->assertSame(
            '="'.$max.' "&4*(COUNTA(B10:B12)-COUNTIF(C10:C12,"N/A"))&IF(COUNT(C10:C12)=0,"","   |   '.$achievement.': "&TEXT(SUM(C10:C12)/MAX(1,4*(COUNTA(B10:B12)-COUNTIF(C10:C12,"N/A"))),"0%"))',
            $sheet->getCell('D9')->getValue(),
        );
        // 4 + 2 + N/A → Skor 6 dari Maks. 8 = 75%.
        $this->assertSame(6, (int) $sheet->getCell('C9')->getCalculatedValue());
        $this->assertSame($max.' 8   |   '.$achievement.': 75%', $sheet->getCell('D9')->getCalculatedValue());

        $this->assertSame('1.1', $sheet->getCell('A10')->getValue());
        $this->assertSame(4, $sheet->getCell('C10')->getValue());
        $this->assertSame(2, $sheet->getCell('C11')->getValue());
        $this->assertSame('N/A', $sheet->getCell('C12')->getValue());
        $this->assertSame('2.1', $sheet->getCell('A14')->getValue());
        $this->assertSame(0, $sheet->getCell('C14')->getValue());
        foreach (['D10', 'E10', 'F10'] as $auditorCell) {
            $this->assertNull($sheet->getCell($auditorCell)->getValue(), "{$auditorCell} diisi auditor.");
        }
        $this->assertSame('"0,1,2,3,4,N/A"', $sheet->getCell('C10')->getDataValidation()->getFormula1());
        $this->assertSame('"OK,Observasi,Minor,Major"', $sheet->getCell('E10')->getDataValidation()->getFormula1());

        // 9 baris bagian + 26 kriteria mulai baris 9: baris terakhir = 43, sama dengan Excel sumber.
        $this->assertSame('9.3', $sheet->getCell('A43')->getValue());
        $this->assertStringStartsWith('Bahan kimia dan limbah B3', (string) $sheet->getCell('B43')->getValue());
        $this->assertSame(43, $sheet->getHighestDataRow());
    }

    public function test_worker_rejects_non_purchasing_actor(): void
    {
        $supplier = $this->supplier();
        $audit = $this->submitComplete($this->assign($supplier), $supplier);
        $finance = User::factory()->create(['role' => 'finance']);

        $this->expectException(RuntimeException::class);
        (new SupplierAuditExport($finance->id, $audit->id))->generateWorkbook('exports/test.xlsx', 'private');
    }

    private function generate(SupplierAudit $audit): Spreadsheet
    {
        (new SupplierAuditExport($this->purchasing->id, $audit->id))->generateWorkbook('exports/audit.xlsx', 'private');
        $path = tempnam(sys_get_temp_dir(), 'audit_test_');
        file_put_contents($path, Storage::disk('private')->get('exports/audit.xlsx'));

        try {
            return IOFactory::load($path);
        } finally {
            @unlink($path);
        }
    }
}
