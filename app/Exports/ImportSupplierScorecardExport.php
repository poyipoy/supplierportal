<?php

namespace App\Exports;

use App\Contracts\GeneratesWorkbook;
use App\Contracts\TracksExportProgress;
use App\Data\Scorecard\ImportSupplierScorecardData;
use App\Data\Scorecard\ScorecardPeriod;
use App\Exports\Concerns\InteractsWithExportProgress;
use App\Models\User;
use App\Services\Scorecard\ImportSupplierScorecardService;
use App\Services\Scorecard\ScorecardMath;
use App\Support\BusinessTime;
use App\Support\SpreadsheetCellSanitizer;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Storage;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Border;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Worksheet\PageSetup;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use RuntimeException;

/**
 * 7-sheet Import Supplier Performance Scorecard v2 workbook export:
 * 1. Ringkasan Skor
 * 2. Quality
 * 3. Quantity
 * 4. Harga
 * 5. Pengiriman
 * 6. After Sales
 * 7. Legalitas
 */
class ImportSupplierScorecardExport implements GeneratesWorkbook, TracksExportProgress
{
    use InteractsWithExportProgress;

    private const HEADER_FILL = 'E8EEF5';

    public function __construct(
        public readonly int $actorId,
        public readonly ?int $supplierId,
        public readonly int $months,
        public readonly string $evaluationDate,
        public readonly ?string $gradeFilter = null,
        public readonly ?string $searchFilter = null,
    ) {}

    public function authorizeUser(User $user): void
    {
        if (! $user->is_active || ! $user->isAuthenticationEligible() || (! $user->isPurchasing() && ! $user->isAdmin())) {
            abort(403);
        }
    }

    public function progressTotalRows(): int
    {
        if ($this->supplierId !== null) {
            return 1;
        }

        return User::importEligible()->count();
    }

    public function generateWorkbook(string $path, string $disk): void
    {
        $this->authorizedActor();
        $period = ScorecardPeriod::rolling($this->months, BusinessTime::parseDate($this->evaluationDate));
        $scorecards = $this->resolveScorecards($period);

        $spreadsheet = $this->render($scorecards, $period);

        $tempPath = tempnam(sys_get_temp_dir(), 'import_scorecard_');
        if ($tempPath === false) {
            throw new RuntimeException('Failed to create temporary file for import supplier scorecard export.');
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

    /**
     * @param  list<ImportSupplierScorecardData>  $scorecards
     */
    public function render(array $scorecards, ScorecardPeriod $period): Spreadsheet
    {
        $spreadsheet = new Spreadsheet;
        $spreadsheet->getDefaultStyle()->getFont()->setName('Calibri')->setSize(10);
        $spreadsheet->removeSheetByIndex(0);

        $this->buildSummarySheet($spreadsheet->createSheet(), $scorecards, $period);
        $this->buildQualitySheet($spreadsheet->createSheet(), $scorecards);
        $this->buildQuantitySheet($spreadsheet->createSheet(), $scorecards);
        $this->buildPriceSheet($spreadsheet->createSheet(), $scorecards);
        $this->buildDeliverySheet($spreadsheet->createSheet(), $scorecards);
        $this->buildAfterSalesSheet($spreadsheet->createSheet(), $scorecards);
        $this->buildLegalitySheet($spreadsheet->createSheet(), $scorecards);

        $spreadsheet->setActiveSheetIndex(0);

        return $spreadsheet;
    }

    /**
     * @param  list<ImportSupplierScorecardData>  $scorecards
     */
    private function buildSummarySheet(Worksheet $sheet, array $scorecards, ScorecardPeriod $period): void
    {
        $sheet->setTitle('Ringkasan Skor');
        $sheet->setCellValue('A1', SpreadsheetCellSanitizer::text(__('scorecard.export.report_title'), ''));
        $sheet->getStyle('A1')->getFont()->setBold(true)->setSize(13);
        $sheet->setCellValue('A2', SpreadsheetCellSanitizer::text(__('scorecard.export.period_meta', [
            'months' => $period->months,
            'start' => $period->startDateWib->toDateString(),
            'end' => $period->endDateWib->toDateString(),
        ]), ''));

        $headers = [
            __('scorecard.export.cols.no'),
            __('scorecard.export.cols.supplier'),
            __('scorecard.export.cols.email'),
            __('scorecard.export.cols.evaluated_pos'),
            __('scorecard.kpis.quality').' (20%)',
            __('scorecard.kpis.quantity').' (15%)',
            __('scorecard.kpis.price').' (25%)',
            __('scorecard.kpis.delivery').' (20%)',
            __('scorecard.kpis.after_sales').' (15%)',
            __('scorecard.kpis.legality').' (5%)',
            __('scorecard.export.cols.active_weight'),
            __('scorecard.export.cols.normalized'),
            __('scorecard.export.cols.total_score'),
            __('scorecard.export.cols.grade'),
        ];

        $headerRow = 4;
        $this->writeHeaderRow($sheet, $headerRow, $headers);
        $row = $headerRow + 1;

        foreach ($scorecards as $idx => $sc) {
            $values = [
                $idx + 1,
                $sc->companyName,
                $sc->email,
                $sc->evaluatedPoCount,
                $this->numericOrNa($sc->kpi('quality')->weightedScoreDisplay),
                $this->numericOrNa($sc->kpi('quantity')->weightedScoreDisplay),
                $this->numericOrNa($sc->kpi('price')->weightedScoreDisplay),
                $this->numericOrNa($sc->kpi('delivery')->weightedScoreDisplay),
                $this->numericOrNa($sc->kpi('after_sales')->weightedScoreDisplay),
                $this->numericOrNa($sc->kpi('legality')->weightedScoreDisplay),
                $sc->activeWeightSum.'%',
                $sc->isNormalized ? __('scorecard.export.yes') : __('scorecard.export.no'),
                $this->numericOrNa($sc->totalScoreDisplay),
                $sc->grade,
            ];
            $this->writeDataRow($sheet, $row, $values);
            $row++;
        }

        $this->finalizeSheet($sheet, $headerRow, $row - 1, count($headers), [
            1 => 6, 2 => 28, 3 => 26, 4 => 14, 5 => 14, 6 => 14, 7 => 14, 8 => 16, 9 => 16, 10 => 14, 11 => 14, 12 => 14, 13 => 14, 14 => 10,
        ]);
    }

    /**
     * @param  list<ImportSupplierScorecardData>  $scorecards
     */
    private function buildQualitySheet(Worksheet $sheet, array $scorecards): void
    {
        $sheet->setTitle('Quality');
        $headers = [
            __('scorecard.export.cols.supplier'),
            __('scorecard.export.cols.po_number'),
            __('scorecard.export.cols.qc_date'),
            __('scorecard.export.cols.ordered_qty'),
            __('scorecard.export.cols.ng_qty'),
            __('scorecard.export.cols.ng_ratio'),
            __('scorecard.export.cols.po_score'),
            __('scorecard.export.cols.status'),
        ];
        $this->writeHeaderRow($sheet, 1, $headers);
        $row = 2;

        foreach ($scorecards as $sc) {
            foreach ($sc->kpi('quality')->breakdown as $entry) {
                $this->writeDataRow($sheet, $row, [
                    $sc->companyName,
                    $entry['po_number'] ?? '-',
                    $entry['qc_date'] ?? '-',
                    $entry['ordered_qty'] ?? 0,
                    $entry['ng_qty'] ?? 'N/A',
                    $entry['ng_ratio_display'] !== null ? $entry['ng_ratio_display'].'%' : 'N/A',
                    $entry['score'] ?? 'N/A',
                    $this->exclusionLabel($entry['excluded'] ?? false, $entry['exclusion_reason'] ?? null),
                ]);
                $row++;
            }
        }

        $this->finalizeSheet($sheet, 1, $row - 1, count($headers), [1 => 26, 2 => 18, 3 => 14, 4 => 14, 5 => 12, 6 => 14, 7 => 12, 8 => 24]);
    }

    /**
     * @param  list<ImportSupplierScorecardData>  $scorecards
     */
    private function buildQuantitySheet(Worksheet $sheet, array $scorecards): void
    {
        $sheet->setTitle('Quantity');
        $headers = [
            __('scorecard.export.cols.supplier'),
            __('scorecard.export.cols.po_number'),
            __('scorecard.export.cols.qc_date'),
            __('scorecard.export.cols.ordered_qty'),
            __('scorecard.export.cols.arrived_qty'),
            __('scorecard.export.cols.good_qty'),
            __('scorecard.export.cols.ng_qty'),
            __('scorecard.export.cols.qty_ratio'),
            __('scorecard.export.cols.short_closed'),
            __('scorecard.export.cols.po_score'),
            __('scorecard.export.cols.status'),
        ];
        $this->writeHeaderRow($sheet, 1, $headers);
        $row = 2;

        foreach ($scorecards as $sc) {
            foreach ($sc->kpi('quantity')->breakdown as $entry) {
                $this->writeDataRow($sheet, $row, [
                    $sc->companyName,
                    $entry['po_number'] ?? '-',
                    $entry['qc_date'] ?? '-',
                    $entry['ordered_qty'] ?? 0,
                    $entry['arrived_qty'] ?? 'N/A',
                    $entry['good_qty'] ?? 'N/A',
                    $entry['ng_qty'] ?? 'N/A',
                    $entry['qty_ratio_display'] !== null ? $entry['qty_ratio_display'].'%' : 'N/A',
                    ! empty($entry['is_short_closed']) ? __('scorecard.export.yes') : __('scorecard.export.no'),
                    $entry['score'] ?? 'N/A',
                    $this->exclusionLabel($entry['excluded'] ?? false, $entry['exclusion_reason'] ?? null),
                ]);
                $row++;
            }
        }

        $this->finalizeSheet($sheet, 1, $row - 1, count($headers), [1 => 26, 2 => 18, 3 => 14, 4 => 13, 5 => 16, 6 => 12, 7 => 12, 8 => 14, 9 => 14, 10 => 12, 11 => 24]);
    }

    /**
     * @param  list<ImportSupplierScorecardData>  $scorecards
     */
    private function buildPriceSheet(Worksheet $sheet, array $scorecards): void
    {
        $sheet->setTitle('Harga');
        $headers = [
            __('scorecard.export.cols.supplier'),
            __('scorecard.export.cols.po_number'),
            __('scorecard.export.cols.po_date'),
            __('scorecard.export.cols.material'),
            __('scorecard.export.cols.shape'),
            __('scorecard.export.cols.prev_po'),
            __('scorecard.export.cols.currency'),
            __('scorecard.export.cols.prev_price'),
            __('scorecard.export.cols.current_price'),
            __('scorecard.export.cols.delta_percent'),
            __('scorecard.export.cols.weight_kg'),
            __('scorecard.export.cols.item_score'),
            __('scorecard.export.cols.po_score'),
            __('scorecard.export.cols.status'),
        ];
        $this->writeHeaderRow($sheet, 1, $headers);
        $row = 2;

        foreach ($scorecards as $sc) {
            foreach ($sc->kpi('price')->breakdown as $poEntry) {
                $items = $poEntry['items'] ?? [];
                if ($items === []) {
                    $this->writeDataRow($sheet, $row, [
                        $sc->companyName,
                        $poEntry['po_number'] ?? '-',
                        $poEntry['po_date'] ?? '-',
                        '-',
                        '-',
                        '-',
                        $poEntry['currency'] ?? '-',
                        'N/A',
                        'N/A',
                        'N/A',
                        '-',
                        'N/A',
                        'N/A',
                        $this->exclusionLabel($poEntry['excluded'] ?? false, $poEntry['exclusion_reason'] ?? null),
                    ]);
                    $row++;

                    continue;
                }

                foreach ($items as $item) {
                    $this->writeDataRow($sheet, $row, [
                        $sc->companyName,
                        $poEntry['po_number'] ?? '-',
                        $poEntry['po_date'] ?? '-',
                        $item['material_name'] ?? '-',
                        $item['shape'] ?: '-',
                        $item['prev_po_number'] ?? __('scorecard.detail.first_purchase'),
                        $item['comparison_currency'] ?? $item['currency'] ?? '-',
                        $item['price_prev_display'] !== null ? (float) $item['price_prev_display'] : '-',
                        $item['price_now_display'] !== null ? (float) $item['price_now_display'] : '-',
                        $item['delta_percent_display'] !== null ? $item['delta_percent_display'].'%' : __('scorecard.detail.first_purchase'),
                        (float) ($item['kg'] ?? 0),
                        $item['score'] ?? 'N/A',
                        $poEntry['score_display'] !== null ? (float) $poEntry['score_display'] : 'N/A',
                        $this->exclusionLabel($poEntry['excluded'] ?? false, $poEntry['exclusion_reason'] ?? null),
                    ]);
                    $row++;
                }
            }
        }

        $this->finalizeSheet($sheet, 1, $row - 1, count($headers), [1 => 24, 2 => 18, 3 => 13, 4 => 20, 5 => 12, 6 => 18, 7 => 11, 8 => 14, 9 => 14, 10 => 14, 11 => 13, 12 => 12, 13 => 12, 14 => 22]);
    }

    /**
     * @param  list<ImportSupplierScorecardData>  $scorecards
     */
    private function buildDeliverySheet(Worksheet $sheet, array $scorecards): void
    {
        $sheet->setTitle('Pengiriman');
        $headers = [
            __('scorecard.export.cols.supplier'),
            __('scorecard.export.cols.po_number'),
            __('scorecard.export.cols.shipment_number'),
            __('scorecard.export.cols.submitted_date'),
            __('scorecard.export.cols.qc_date'),
            __('scorecard.export.cols.lead_time_days'),
            __('scorecard.export.cols.po_avg_days'),
            __('scorecard.export.cols.po_score'),
            __('scorecard.export.cols.status'),
        ];
        $this->writeHeaderRow($sheet, 1, $headers);
        $row = 2;

        foreach ($scorecards as $sc) {
            foreach ($sc->kpi('delivery')->breakdown as $poEntry) {
                $shipments = $poEntry['shipments'] ?? [];
                if ($shipments === []) {
                    $this->writeDataRow($sheet, $row, [
                        $sc->companyName,
                        $poEntry['po_number'] ?? '-',
                        '-',
                        '-',
                        $poEntry['qc_date'] ?? '-',
                        'N/A',
                        'N/A',
                        'N/A',
                        $this->exclusionLabel($poEntry['excluded'] ?? false, $poEntry['exclusion_reason'] ?? null),
                    ]);
                    $row++;

                    continue;
                }

                foreach ($shipments as $ship) {
                    $this->writeDataRow($sheet, $row, [
                        $sc->companyName,
                        $poEntry['po_number'] ?? '-',
                        $ship['shipment_number'] ?? '-',
                        $ship['submitted_date'] ?? '-',
                        $ship['qc_date'] ?? '-',
                        $ship['days'] ?? 0,
                        $poEntry['avg_days_display'] !== null ? (float) $poEntry['avg_days_display'] : 'N/A',
                        $poEntry['score'] ?? 'N/A',
                        $this->exclusionLabel($poEntry['excluded'] ?? false, $poEntry['exclusion_reason'] ?? null),
                    ]);
                    $row++;
                }
            }
        }

        $this->finalizeSheet($sheet, 1, $row - 1, count($headers), [1 => 24, 2 => 18, 3 => 18, 4 => 14, 5 => 14, 6 => 14, 7 => 14, 8 => 12, 9 => 24]);
    }

    /**
     * @param  list<ImportSupplierScorecardData>  $scorecards
     */
    private function buildAfterSalesSheet(Worksheet $sheet, array $scorecards): void
    {
        $sheet->setTitle('After Sales');
        $headers = [
            __('scorecard.export.cols.supplier'),
            __('scorecard.export.cols.po_number'),
            __('scorecard.export.cols.qc_date'),
            __('scorecard.export.cols.avail_ratio'),
            __('scorecard.export.cols.avail_score'),
            __('scorecard.export.cols.quote_resp_days'),
            __('scorecard.export.cols.quote_resp_score'),
            __('scorecard.export.cols.doc_score'),
            __('scorecard.export.cols.po_score'),
            __('scorecard.export.cols.status'),
        ];
        $this->writeHeaderRow($sheet, 1, $headers);
        $row = 2;

        foreach ($scorecards as $sc) {
            foreach ($sc->kpi('after_sales')->breakdown as $entry) {
                $avail = $entry['availability'] ?? null;
                $resp = $entry['response'] ?? null;
                $docs = $entry['documents'] ?? null;
                $this->writeDataRow($sheet, $row, [
                    $sc->companyName,
                    $entry['po_number'] ?? '-',
                    $entry['qc_date'] ?? '-',
                    $avail !== null ? $avail['ratio_display'].'%' : 'N/A',
                    $avail !== null ? $avail['score'] : 'N/A',
                    $resp !== null ? (float) $resp['avg_days_display'] : 'N/A',
                    $resp !== null ? $resp['score'] : 'N/A',
                    $docs !== null ? (float) $docs['score_display'] : 'N/A',
                    $entry['total_score_display'] !== null ? (float) $entry['total_score_display'] : 'N/A',
                    $this->exclusionLabel($entry['excluded'] ?? false, $entry['exclusion_reason'] ?? null),
                ]);
                $row++;
            }
        }

        $this->finalizeSheet($sheet, 1, $row - 1, count($headers), [1 => 24, 2 => 18, 3 => 14, 4 => 14, 5 => 14, 6 => 16, 7 => 16, 8 => 14, 9 => 14, 10 => 26]);
    }

    /**
     * @param  list<ImportSupplierScorecardData>  $scorecards
     */
    private function buildLegalitySheet(Worksheet $sheet, array $scorecards): void
    {
        $sheet->setTitle('Legalitas');
        $headers = [
            __('scorecard.export.cols.supplier'),
            __('scorecard.legal.fields.doc_type'),
            __('scorecard.legal.fields.document_number'),
            __('scorecard.legal.fields.expires_at'),
            __('scorecard.export.cols.status'),
            __('scorecard.export.cols.max_points'),
            __('scorecard.export.cols.earned_points'),
            __('scorecard.export.cols.weighted_score'),
        ];
        $this->writeHeaderRow($sheet, 1, $headers);
        $row = 2;

        foreach ($scorecards as $sc) {
            $legalityKpi = $sc->kpi('legality');
            foreach ($legalityKpi->breakdown as $entry) {
                $statusKey = (string) ($entry['status'] ?? 'missing');
                $statusLabel = __('scorecard.legal.statuses.'.$statusKey);
                $this->writeDataRow($sheet, $row, [
                    $sc->companyName,
                    __('scorecard.legal.types.'.($entry['doc_type'] ?? 'business_license')),
                    $entry['document_number'] ?: '-',
                    $entry['expires_at'] ?: __('scorecard.legal.no_expiry'),
                    $statusLabel,
                    (int) ($entry['max_points'] ?? 0),
                    (int) ($entry['earned_points'] ?? 0),
                    (float) ($legalityKpi->weightedScoreDisplay ?? '0.00'),
                ]);
                $row++;
            }
        }

        $this->finalizeSheet($sheet, 1, $row - 1, count($headers), [1 => 26, 2 => 20, 3 => 20, 4 => 16, 5 => 18, 6 => 12, 7 => 14, 8 => 14]);
    }

    /**
     * @param  list<string>  $headers
     */
    private function writeHeaderRow(Worksheet $sheet, int $row, array $headers): void
    {
        foreach ($headers as $index => $label) {
            $col = Coordinate::stringFromColumnIndex($index + 1);
            $sheet->setCellValueExplicit("{$col}{$row}", SpreadsheetCellSanitizer::text($label, ''), DataType::TYPE_STRING);
        }

        $lastCol = Coordinate::stringFromColumnIndex(count($headers));
        $style = $sheet->getStyle("A{$row}:{$lastCol}{$row}");
        $style->getFont()->setBold(true);
        $style->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB(self::HEADER_FILL);
        $style->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER)->setVertical(Alignment::VERTICAL_CENTER)->setWrapText(true);
        $sheet->getRowDimension($row)->setRowHeight(24);
    }

    /**
     * @param  list<mixed>  $values
     */
    private function writeDataRow(Worksheet $sheet, int $row, array $values): void
    {
        foreach ($values as $index => $value) {
            $col = Coordinate::stringFromColumnIndex($index + 1);
            $cell = "{$col}{$row}";
            if (is_int($value) || is_float($value)) {
                $sheet->setCellValue($cell, $value);
                if (is_float($value)) {
                    $sheet->getStyle($cell)->getNumberFormat()->setFormatCode('#,##0.00');
                }
            } else {
                $sheet->setCellValueExplicit($cell, SpreadsheetCellSanitizer::text((string) $value, ''), DataType::TYPE_STRING);
            }
        }
    }

    /**
     * @param  array<int, float|int>  $widths
     */
    private function finalizeSheet(Worksheet $sheet, int $headerRow, int $lastRow, int $colCount, array $widths): void
    {
        $lastCol = Coordinate::stringFromColumnIndex($colCount);
        $effectiveLastRow = max($headerRow, $lastRow);
        $sheet->getStyle("A{$headerRow}:{$lastCol}{$effectiveLastRow}")
            ->getBorders()->getAllBorders()->setBorderStyle(Border::BORDER_THIN);

        foreach ($widths as $colIndex => $width) {
            $sheet->getColumnDimension(Coordinate::stringFromColumnIndex($colIndex))->setWidth($width);
        }

        $sheet->freezePane('A'.($headerRow + 1));
        $sheet->getPageSetup()
            ->setPaperSize(PageSetup::PAPERSIZE_A4)
            ->setOrientation(PageSetup::ORIENTATION_LANDSCAPE)
            ->setFitToWidth(1)
            ->setFitToHeight(0)
            ->setRowsToRepeatAtTopByStartAndEnd($headerRow, $headerRow);
    }

    private function numericOrNa(?string $display): float|string
    {
        return $display !== null ? (float) $display : 'N/A';
    }

    private function exclusionLabel(bool $excluded, ?string $reason): string
    {
        if (! $excluded) {
            return __('scorecard.detail.status_evaluated');
        }

        return ScorecardMath::formatExclusionReason($reason);
    }

    /**
     * @return list<ImportSupplierScorecardData>
     */
    private function resolveScorecards(ScorecardPeriod $period): array
    {
        /** @var Collection<int, User> $suppliers */
        $suppliers = $this->supplierId !== null
            ? User::importEligible()->with('supplier')->whereKey($this->supplierId)->get()
            : User::importEligible()->with('supplier')->orderBy('name')->get();

        $results = array_values(app(ImportSupplierScorecardService::class)->evaluateMany($suppliers, $period));

        usort($results, static function (ImportSupplierScorecardData $a, ImportSupplierScorecardData $b): int {
            if ($a->hasSufficientData !== $b->hasSufficientData) {
                return $a->hasSufficientData ? -1 : 1;
            }
            if ($a->hasSufficientData && $a->totalScoreExact !== null && $b->totalScoreExact !== null) {
                $cmp = bccomp($b->totalScoreExact, $a->totalScoreExact, 12);
                if ($cmp !== 0) {
                    return $cmp;
                }
            }

            return strcasecmp($a->companyName, $b->companyName);
        });

        if ($this->supplierId === null) {
            if ($this->gradeFilter !== null && $this->gradeFilter !== '') {
                $results = array_values(array_filter(
                    $results,
                    fn (ImportSupplierScorecardData $sc): bool => $sc->grade === $this->gradeFilter,
                ));
            }
            if ($this->searchFilter !== null && trim($this->searchFilter) !== '') {
                $needle = mb_strtolower(trim($this->searchFilter));
                $results = array_values(array_filter(
                    $results,
                    static fn (ImportSupplierScorecardData $sc): bool => str_contains(mb_strtolower($sc->companyName), $needle)
                        || str_contains(mb_strtolower($sc->supplierName), $needle)
                        || str_contains(mb_strtolower($sc->email), $needle),
                ));
            }
        }

        return $results;
    }

    private function authorizedActor(): User
    {
        $actor = User::find($this->actorId);
        if ($actor === null || ! $actor->is_active || ! $actor->isAuthenticationEligible() || (! $actor->isPurchasing() && ! $actor->isAdmin())) {
            throw new RuntimeException('Unauthorized actor for import supplier scorecard export.');
        }

        return $actor;
    }
}
