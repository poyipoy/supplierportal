<?php

namespace App\Exports;

use App\Contracts\GeneratesWorkbook;
use App\Contracts\TracksExportProgress;
use App\Exports\Concerns\InteractsWithExportProgress;
use App\Exports\Concerns\LocalizesExport;
use App\Models\GaClaim;
use App\Models\GaEntertainmentDetail;
use App\Models\User;
use App\Support\SpreadsheetCellSanitizer;
use Illuminate\Contracts\Translation\HasLocalePreference;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Storage;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use RuntimeException;

/**
 * Daftar nominatif biaya entertainment for Finance: one row per business relation,
 * the value printed only on the first row of each event so totals are not doubled.
 * Sources: Entertainment Sales claims (READY_TO_PAY/PAID) and ENTERTAINMENT advance
 * settlements (AWAITING_PAYMENT/COMPLETED). Report export, outside Advanced Export.
 */
class GaEntertainmentNominativeExport implements GeneratesWorkbook, HasLocalePreference, TracksExportProgress
{
    use InteractsWithExportProgress;
    use LocalizesExport;

    public function __construct(
        public readonly int $actorId,
        public readonly string $dateFrom,
        public readonly string $dateTo,
    ) {}

    public function query(): Builder
    {
        return GaEntertainmentDetail::query()
            ->with(['relations', 'claim.employee', 'claim.advanceSettlement'])
            ->whereBetween('given_on', [$this->dateFrom, $this->dateTo])
            ->whereHas('claim', fn ($claim) => $claim->where(function ($q): void {
                $q->where(fn ($sales) => $sales->where('claim_type', GaClaim::TYPE_ENTERTAINMENT_SALES)
                    ->whereIn('status', [GaClaim::STATUS_READY_TO_PAY, GaClaim::STATUS_PAID]))
                    ->orWhere(fn ($advance) => $advance->where('claim_type', GaClaim::TYPE_ADVANCE_PAYMENT)
                        ->whereHas('advanceSettlement', fn ($s) => $s->whereIn('status', ['AWAITING_PAYMENT', 'COMPLETED'])));
            }))
            ->orderBy('given_on')
            ->orderBy('ga_claim_id')
            ->orderBy('sort_order')
            ->orderBy('id');
    }

    public function progressTotalRows(): int
    {
        return (int) $this->query()->count();
    }

    public function generateWorkbook(string $path, string $disk): void
    {
        $actor = User::find($this->actorId);
        if ($actor === null || ! $actor->is_active || (! $actor->isFinance() && ! $actor->isAdmin() && ! $actor->isPurchasing() && ! $actor->isGa())) {
            throw new RuntimeException('Unauthorized actor for nominative export.');
        }

        $locale = $this->preferredLocale();
        $spreadsheet = new Spreadsheet;
        $sheet = $spreadsheet->getActiveSheet();
        $sheet->setTitle('Nominatif');
        $headings = array_map(fn (string $key): string => __('ga.nominative_export.columns.'.$key, [], $locale),
            ['no', 'given_on', 'venue', 'address', 'type', 'value', 'total_person', 'relation', 'position', 'company', 'business_type', 'purpose', 'claim', 'employee']);
        $sheet->fromArray($headings, null, 'A1');

        $row = 2;
        $number = 0;
        $this->query()->chunk(200, function ($details) use ($sheet, &$row, &$number, $locale): void {
            foreach ($details as $detail) {
                $claim = $detail->claim;
                $value = $detail->amount !== null
                    ? (string) $detail->amount
                    : ($claim->isAdvanceRequest() ? (string) $claim->advanceSettlement?->realization_amount : (string) $claim->amount);
                $totalPerson = (int) ($detail->total_person ?? max(1, $detail->relations->count()));
                $purpose = filled($detail->business_purpose) ? (string) $detail->business_purpose : (string) ($claim->description ?? '');
                $number++;
                foreach ($detail->relations as $index => $relation) {
                    $text = fn ($v) => SpreadsheetCellSanitizer::text($v);
                    $sheet->fromArray([
                        $index === 0 ? $number : null,
                        $index === 0 ? $detail->given_on?->format('Y-m-d') : null,
                        $index === 0 ? $text($detail->venue_name) : null,
                        $index === 0 ? $text($detail->venue_address) : null,
                        $index === 0 ? $text($detail->typeDisplay($locale)) : null,
                        $index === 0 && $value !== '' ? (float) $value : null,
                        $index === 0 ? $totalPerson : null,
                        $text($relation->relation_name),
                        $text($relation->position),
                        $text($relation->company_name),
                        $text($relation->business_type),
                        $index === 0 ? $text($purpose) : null,
                        $index === 0 ? $text($claim->claim_number) : null,
                        $index === 0 ? $text($claim->employee?->name) : null,
                    ], null, 'A'.$row);
                    $row++;
                }
            }
        });
        $lastDataRow = max(2, $row - 1);
        $sheet->getStyle('F2:F'.$lastDataRow)->getNumberFormat()->setFormatCode('#,##0.00');
        $sheet->getStyle('G2:G'.$lastDataRow)->getNumberFormat()->setFormatCode('0');

        $tempPath = tempnam(sys_get_temp_dir(), 'nominatif_');
        if ($tempPath === false) {
            throw new RuntimeException('Failed to create temporary file for spreadsheet export.');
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
            @unlink($tempPath);
        }
    }
}
