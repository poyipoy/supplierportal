<?php

namespace App\Exports;

use App\Contracts\GeneratesWorkbook;
use App\Contracts\TracksExportProgress;
use App\Exports\Concerns\InteractsWithExportProgress;
use App\Models\SupplierAudit;
use App\Models\SupplierAuditAnswer;
use App\Models\User;
use App\Support\SpreadsheetCellSanitizer;
use Illuminate\Contracts\Translation\HasLocalePreference;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Traits\Localizable;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Cell\DataValidation;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Border;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Worksheet\PageSetup;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use RuntimeException;

/**
 * Export jawaban Supplier Audit meniru template "FORM CHECKLIST AUDIT SUPPLIER & VENDOR".
 * Dibangun dari snapshot jawaban (bukan dari file template) dan dipecah 4 sheet sesuai
 * sheet_number_snapshot (D16). Kolom Point dan Temuan/Catatan sengaja kosong (D6);
 * baris Sub Total berisi rumus SUM kolom Point untuk penilaian offline Purchasing.
 */
class SupplierAuditExport implements GeneratesWorkbook, HasLocalePreference, TracksExportProgress
{
    use InteractsWithExportProgress;
    use Localizable;

    /** Bahasa workbook (judul kolom, legenda, label rumus), sama dengan Excel sumber checklist. */
    public const WORKBOOK_LOCALE = 'id';

    private const CHECK = '✓';

    /** Lebar kolom template Excel asli. */
    private const COLUMN_WIDTHS = ['A' => 4.3, 'B' => 2.9, 'C' => 96.4, 'D' => 5.4, 'E' => 4.9, 'F' => 14, 'G' => 27, 'H' => 21.4];

    /** Lebar kolom Checklist Audit Subcont (kolom E sedikit dilebarkan untuk "Observasi"). */
    private const SCALE_COLUMN_WIDTHS = ['A' => 7.5, 'B' => 48.3, 'C' => 14.2, 'D' => 36.7, 'E' => 11, 'F' => 35.3];

    /** Fill baris bagian pada Excel sumber. */
    private const SECTION_FILL = 'C1E5F5';

    /** Nilai N/A di kolom Skor; sama di semua locale agar rumus COUNTIF tetap berlaku. */
    private const NA_LABEL = 'N/A';

    private const FINDING_CATEGORIES = ['ok', 'observation', 'minor', 'major'];

    public function __construct(
        public readonly int $actorId,
        public readonly int $supplierAuditId,
    ) {}

    public function generateWorkbook(string $path, string $disk): void
    {
        $audit = $this->authorizedAudit();
        $spreadsheet = $this->render($audit);

        $tempPath = tempnam(sys_get_temp_dir(), 'supplier_audit_');
        if ($tempPath === false) {
            throw new RuntimeException('Failed to create temporary file for supplier audit export.');
        }

        try {
            (new Xlsx($spreadsheet))->save($tempPath);

            $stream = fopen($tempPath, 'r');
            try {
                Storage::disk($disk)->put($path, $stream);
            } finally {
                if (is_resource($stream)) {
                    fclose($stream);
                }
            }
        } finally {
            $spreadsheet->disconnectWorksheets();
            unset($spreadsheet);
            if (file_exists($tempPath)) {
                @unlink($tempPath);
            }
        }
    }

    public function progressTotalRows(): int
    {
        return SupplierAuditAnswer::where('supplier_audit_id', $this->supplierAuditId)->count();
    }

    /**
     * Workbook selalu berbahasa Indonesia seperti Excel sumber checklist, apa pun bahasa pemohon;
     * locale pemohon dipulihkan setelahnya. Label riwayat export di UI tetap mengikuti bahasa user.
     */
    public function render(SupplierAudit $audit): Spreadsheet
    {
        return $this->withLocale(self::WORKBOOK_LOCALE, fn () => $audit->usesScale()
            ? $this->renderScale($audit)
            : $this->renderYesNo($audit));
    }

    private function renderYesNo(SupplierAudit $audit): Spreadsheet
    {
        $spreadsheet = new Spreadsheet;
        $spreadsheet->removeSheetByIndex(0);

        $sheets = $audit->answerSections()->groupBy('sheet', preserveKeys: false);
        $vendorLine = SpreadsheetCellSanitizer::text(__('supplier_audit.export.vendor_header', [
            'supplier' => $audit->supplierName(),
            'period' => $audit->period_label,
        ]), '');

        foreach ($sheets->values() as $index => $sections) {
            $sheet = $spreadsheet->createSheet();
            $sheet->setTitle((string) ($index + 1));
            $this->renderSheet($sheet, $sections, $index === 0, (string) $audit->template?->title, $vendorLine);
        }

        $spreadsheet->setActiveSheetIndex(0);

        return $spreadsheet;
    }

    private function renderSheet(Worksheet $sheet, Collection $sections, bool $first, string $title, string $vendorLine): void
    {
        foreach (self::COLUMN_WIDTHS as $column => $width) {
            $sheet->getColumnDimension($column)->setWidth($width);
        }

        $row = 1;
        if ($first) {
            $sheet->mergeCells('A1:H4');
            $sheet->setCellValue('A1', SpreadsheetCellSanitizer::text($title, ''));
            $sheet->getStyle('A1')->getFont()->setBold(true)->setSize(20);
            $sheet->getStyle('A1')->getAlignment()->setWrapText(true)
                ->setHorizontal(Alignment::HORIZONTAL_CENTER)->setVertical(Alignment::VERTICAL_CENTER);
            $this->border($sheet, 'A1:H4');
            $row = 5;
        }

        $sheet->mergeCells("A{$row}:H{$row}");
        $sheet->setCellValue("A{$row}", $vendorLine);
        $sheet->getStyle("A{$row}")->getFont()->setBold(true);
        $this->border($sheet, "A{$row}:H{$row}");
        $row++;

        $headerRow = $row;
        $sheet->setCellValue("A{$row}", __('supplier_audit.export.columns.no'));
        $sheet->mergeCells("B{$row}:C{$row}");
        $sheet->setCellValue("B{$row}", __('supplier_audit.export.columns.criterion'));
        $sheet->setCellValue("D{$row}", __('supplier_audit.export.columns.yes'));
        $sheet->setCellValue("E{$row}", __('supplier_audit.export.columns.no_answer'));
        $sheet->setCellValue("F{$row}", __('supplier_audit.export.columns.score'));
        $sheet->setCellValue("G{$row}", __('supplier_audit.export.columns.point'));
        $sheet->setCellValue("H{$row}", __('supplier_audit.export.columns.finding'));
        $sheet->getStyle("A{$row}:H{$row}")->getFont()->setBold(true);
        $sheet->getStyle("A{$row}:H{$row}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
        $this->border($sheet, "A{$row}:H{$row}");
        $row++;

        $lastParent = null;
        foreach ($sections as $section) {
            $parentCode = $section['parent_code'];

            if ($parentCode !== null && $parentCode !== $lastParent) {
                $row = $this->heading($sheet, $row, $parentCode, (string) $section['parent_title']);
                $lastParent = $parentCode;
            } elseif ($parentCode === null) {
                $lastParent = $section['code'];
            }

            $row = $this->heading($sheet, $row, $section['code'], $section['title']);

            $firstCriterionRow = $row;
            foreach ($section['answers'] as $answer) {
                $sheet->setCellValue("B{$row}", $answer->criterion_number_snapshot);
                $sheet->setCellValue("C{$row}", SpreadsheetCellSanitizer::text($answer->criterion_text_snapshot, ''));
                $sheet->setCellValue("D{$row}", $answer->answer === SupplierAuditAnswer::ANSWER_YES ? self::CHECK : '');
                $sheet->setCellValue("E{$row}", $answer->answer === SupplierAuditAnswer::ANSWER_NO ? self::CHECK : '');
                if ($answer->score !== null) {
                    $sheet->setCellValue("F{$row}", (int) $answer->score);
                }
                $sheet->getStyle("C{$row}")->getAlignment()->setWrapText(true)->setVertical(Alignment::VERTICAL_TOP);
                $sheet->getStyle("D{$row}:F{$row}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER)->setVertical(Alignment::VERTICAL_TOP);
                $this->border($sheet, "A{$row}:H{$row}");
                $row++;
            }
            $lastCriterionRow = $row - 1;

            $sheet->mergeCells("A{$row}:E{$row}");
            $sheet->setCellValue("A{$row}", __('supplier_audit.export.sub_total'));
            $sheet->setCellValue("G{$row}", "=SUM(G{$firstCriterionRow}:G{$lastCriterionRow})");
            $sheet->getStyle("A{$row}:H{$row}")->getFont()->setBold(true);
            $this->border($sheet, "A{$row}:H{$row}");
            $sheet->getStyle("A{$row}:H{$row}")->getBorders()->getBottom()->setBorderStyle(Border::BORDER_DOUBLE);
            $row += 2;
        }

        $sheet->getPageSetup()
            ->setPaperSize(PageSetup::PAPERSIZE_A4)
            ->setOrientation(PageSetup::ORIENTATION_PORTRAIT)
            ->setFitToWidth(1)
            ->setFitToHeight(0)
            ->setRowsToRepeatAtTopByStartAndEnd($headerRow, $headerRow);
    }

    /**
     * Template skala (Checklist Audit Subcont): satu sheet meniru Excel sumber. Skor supplier terisi;
     * Catatan Temuan, Kategori Temuan, Ref. Foto/Dokumen, Tanggal Audit, dan Lead Auditor dikosongkan
     * untuk auditor. Baris bagian memuat rumus Skor, Maks., dan Pencapaian yang sama dengan Excel sumber
     * sehingga ikut berubah bila auditor mengoreksi skor.
     */
    private function renderScale(SupplierAudit $audit): Spreadsheet
    {
        $spreadsheet = new Spreadsheet;
        $spreadsheet->getDefaultStyle()->getFont()->setSize(9);
        $sheet = $spreadsheet->getActiveSheet();
        $sheet->setTitle(__('supplier_audit.export.scale.sheet'));
        foreach (self::SCALE_COLUMN_WIDTHS as $column => $width) {
            $sheet->getColumnDimension($column)->setWidth($width);
        }

        // Kop: judul + identitas audit (Tanggal Audit dan Lead Auditor diisi auditor).
        $sheet->mergeCells('A1:B4');
        $sheet->setCellValue('A1', SpreadsheetCellSanitizer::text((string) $audit->template?->title, ''));
        $sheet->getStyle('A1')->getFont()->setBold(true)->setSize(14);
        $identity = [
            'supplier' => $audit->supplierName(),
            'audit_date' => '',
            'lead_auditor' => '',
            'period' => (string) $audit->period_label,
        ];
        $row = 1;
        foreach ($identity as $label => $value) {
            $sheet->setCellValue("C{$row}", __('supplier_audit.export.scale.'.$label));
            $sheet->mergeCells("D{$row}:F{$row}");
            if ($value !== '') {
                $sheet->setCellValueExplicit("D{$row}", SpreadsheetCellSanitizer::text($value, ''), DataType::TYPE_STRING);
            }
            $row++;
        }
        $sheet->getStyle('C1:C4')->getFont()->setBold(true);
        $this->border($sheet, 'C1:F4');

        // Legenda skala skor dan kategori temuan.
        $scoreOptions = collect(SupplierAuditAnswer::RATINGS)
            ->map(fn (string $rating) => $rating === SupplierAuditAnswer::RATING_NA ? self::NA_LABEL : $rating);
        $scaleLines = collect(SupplierAuditAnswer::RATINGS)
            ->map(fn (string $rating) => ($rating === SupplierAuditAnswer::RATING_NA ? self::NA_LABEL : $rating)
                .' = '.__('supplier_audit.scale.'.strtolower($rating)));
        $categoryLines = collect(self::FINDING_CATEGORIES)
            ->map(fn (string $key) => __('supplier_audit.export.scale.categories.'.$key).' = '.__('supplier_audit.export.scale.category_help.'.$key));
        foreach ([5 => ['scale_label', $scaleLines, 70], 6 => ['finding_label', $categoryLines, 49]] as $legendRow => [$label, $lines, $height]) {
            $sheet->setCellValue("A{$legendRow}", __('supplier_audit.export.scale.'.$label));
            $sheet->mergeCells("B{$legendRow}:F{$legendRow}");
            $sheet->setCellValue("B{$legendRow}", $lines->implode("\n"));
            $sheet->getRowDimension($legendRow)->setRowHeight($height);
        }
        $sheet->getStyle('A5:A6')->getFont()->setBold(true);
        $sheet->getStyle('A5:A6')->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
        $this->border($sheet, 'A5:F6');

        // Header tabel.
        $headerRow = 8;
        foreach (['A' => 'no', 'B' => 'item', 'C' => 'score', 'D' => 'note', 'E' => 'category', 'F' => 'reference'] as $column => $key) {
            $sheet->setCellValue("{$column}{$headerRow}", __('supplier_audit.export.scale.columns.'.$key));
        }
        $sheet->getRowDimension($headerRow)->setRowHeight(26);
        $sheet->getStyle("A{$headerRow}:F{$headerRow}")->getFont()->setBold(true);
        $sheet->getStyle("A{$headerRow}:F{$headerRow}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);

        $scoreValidation = $this->listValidation($scoreOptions->implode(','));
        $categoryValidation = $this->listValidation(collect(self::FINDING_CATEGORIES)
            ->map(fn (string $key) => __('supplier_audit.export.scale.categories.'.$key))->implode(','));
        $maxLabel = $this->formulaText(__('supplier_audit.export.scale.max'));
        $achievementLabel = $this->formulaText(__('supplier_audit.export.scale.achievement'));

        $row = $headerRow + 1;
        foreach ($audit->answerSections() as $section) {
            $sectionRow = $row;
            $first = $row + 1;
            $last = $row + $section['answers']->count();
            $scores = "C{$first}:C{$last}";
            $maxExpr = "4*(COUNTA(B{$first}:B{$last})-COUNTIF({$scores},\"".self::NA_LABEL.'"))';

            $sheet->setCellValueExplicit("A{$sectionRow}", $section['code'], DataType::TYPE_STRING);
            $sheet->setCellValue("B{$sectionRow}", SpreadsheetCellSanitizer::text($section['title'], ''));
            $sheet->setCellValue("C{$sectionRow}", "=IF(COUNT({$scores})=0,\"\",SUM({$scores}))");
            $sheet->mergeCells("D{$sectionRow}:F{$sectionRow}");
            $sheet->setCellValue("D{$sectionRow}", "=\"{$maxLabel} \"&{$maxExpr}&IF(COUNT({$scores})=0,\"\",\"   |   {$achievementLabel}: \"&TEXT(SUM({$scores})/MAX(1,{$maxExpr}),\"0%\"))");
            $sectionStyle = $sheet->getStyle("A{$sectionRow}:F{$sectionRow}");
            $sectionStyle->getFont()->setBold(true);
            $sectionStyle->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB(self::SECTION_FILL);
            $sectionStyle->getAlignment()->setVertical(Alignment::VERTICAL_CENTER);
            $sheet->getStyle("A{$sectionRow}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
            $sheet->getStyle("C{$sectionRow}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);

            $row = $first;
            foreach ($section['answers'] as $answer) {
                $sheet->setCellValueExplicit("A{$row}", $section['code'].'.'.$answer->criterion_number_snapshot, DataType::TYPE_STRING);
                $sheet->setCellValue("B{$row}", SpreadsheetCellSanitizer::text($answer->criterion_text_snapshot, ''));
                if ($answer->answer === SupplierAuditAnswer::ANSWER_SCORED && $answer->score !== null) {
                    $sheet->setCellValue("C{$row}", (int) $answer->score);
                } elseif ($answer->answer === SupplierAuditAnswer::ANSWER_NA) {
                    $sheet->setCellValueExplicit("C{$row}", self::NA_LABEL, DataType::TYPE_STRING);
                }
                $sheet->getCell("C{$row}")->setDataValidation(clone $scoreValidation);
                $sheet->getCell("E{$row}")->setDataValidation(clone $categoryValidation);
                $sheet->getStyle("A{$row}:F{$row}")->getAlignment()->setVertical(Alignment::VERTICAL_TOP);
                $sheet->getStyle("A{$row}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
                $sheet->getStyle("C{$row}:E{$row}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
                $sheet->getStyle("C{$row}")->getFont()->setBold(true)->setSize(10);
                $sheet->getStyle("D{$row}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_LEFT);
                $row++;
            }
        }

        $lastRow = max($headerRow, $row - 1);
        $this->border($sheet, "A{$headerRow}:F{$lastRow}");
        $sheet->getStyle("A1:F{$lastRow}")->getAlignment()->setWrapText(true);
        $sheet->getStyle('A1:F8')->getAlignment()->setVertical(Alignment::VERTICAL_CENTER);

        $sheet->getPageSetup()
            ->setPaperSize(PageSetup::PAPERSIZE_A4)
            ->setOrientation(PageSetup::ORIENTATION_PORTRAIT)
            ->setFitToWidth(1)
            ->setFitToHeight(0)
            ->setRowsToRepeatAtTopByStartAndEnd($headerRow, $headerRow);

        return $spreadsheet;
    }

    private function listValidation(string $values): DataValidation
    {
        return (new DataValidation)
            ->setType(DataValidation::TYPE_LIST)
            ->setErrorStyle(DataValidation::STYLE_STOP)
            ->setAllowBlank(true)
            ->setShowDropDown(true)
            ->setShowErrorMessage(true)
            ->setFormula1('"'.$values.'"');
    }

    /** Literal teks di dalam rumus Excel: tanda kutip digandakan. */
    private function formulaText(string $text): string
    {
        return str_replace('"', '""', $text);
    }

    private function heading(Worksheet $sheet, int $row, string $code, string $title): int
    {
        $sheet->setCellValueExplicit("A{$row}", $code, DataType::TYPE_STRING);
        $sheet->mergeCells("B{$row}:H{$row}");
        $sheet->setCellValue("B{$row}", SpreadsheetCellSanitizer::text($title, ''));
        $sheet->getStyle("A{$row}:H{$row}")->getFont()->setBold(true);
        $this->border($sheet, "A{$row}:H{$row}");

        return $row + 1;
    }

    private function border(Worksheet $sheet, string $range): void
    {
        $sheet->getStyle($range)->getBorders()->getAllBorders()->setBorderStyle(Border::BORDER_THIN);
    }

    /** Diulang di worker: actor harus Purchasing aktif dan audit masih exportable. */
    private function authorizedAudit(): SupplierAudit
    {
        $actor = User::find($this->actorId);
        if ($actor === null || ! $actor->is_active || ! $actor->isPurchasing()) {
            throw new RuntimeException('Unauthorized actor for supplier audit export.');
        }

        $audit = SupplierAudit::with(['supplier.supplier', 'template', 'answers'])->find($this->supplierAuditId);
        if ($audit === null || ! $audit->isExportable()) {
            throw new RuntimeException('Supplier audit is not exportable.');
        }

        return $audit;
    }
}
