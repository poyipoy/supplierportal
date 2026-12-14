<?php

namespace App\Support\Pdf;

use App\Models\GaClaim;
use App\Models\GaEntertainmentDetail;
use App\Models\PaymentVoucher;
use App\Support\BusinessTime;
use App\Support\Money;
use Illuminate\Support\Collection;

/**
 * Presenter and measured geometry for the fixed Indonesian A4 Landscape
 * Daftar Nominatif Biaya Entertainment dan Sejenisnya (Lampiran SE-27/PJ.22/1986).
 */
final class EntertainmentNominativePdf
{
    /** Usable printable table width on A4 Landscape (297mm - 2 * 9mm margins). */
    public const TABLE_WIDTH_MM = 279.0;

    /** Body font size in points and measured Noto Sans rendered line height in DomPDF. */
    private const BODY_FONT_PT = 7.2;

    private const BODY_LINE_MM = 4.5;

    /**
     * Cell content widths (excluding 1.4mm horizontal padding + borders per column).
     * Total rendered table width: 259.0mm content + 16.8mm padding + ~2.4mm borders ~= 278.2mm <= 279mm.
     *
     * @var array<string, float>
     */
    public const COLUMN_WIDTHS_MM = [
        'no' => 5.5,
        'given_on' => 15.5,
        'venue_name' => 37.0,
        'venue_address' => 18.5,
        'type' => 18.0,
        'amount' => 18.5,
        'total_person' => 15.0,
        'relation_name' => 20.0,
        'position' => 19.5,
        'company_name' => 45.0,
        'business_type' => 17.5,
        'sap_doc' => 29.0,
    ];

    /**
     * Build locale-invariant presentation data for pdf.entertainment-nominative-voucher.
     *
     * @return array{
     *     fonts: array{font_regular: string, font_bold: string},
     *     letterhead: array{branch: string, name: string, address: string, phone: ?string, email: ?string, website: ?string, header_image: ?string},
     *     rows: list<array{
     *         is_event_start: bool,
     *         is_first_event: bool,
     *         no: string,
     *         given_on: string,
     *         venue_name: string,
     *         venue_address: string,
     *         type: string,
     *         amount: string,
     *         total_person: string,
     *         relation_name: string,
     *         position: string,
     *         company_name: string,
     *         business_type: string,
     *         sap_doc: string
     *     }>,
     *     total_formatted: string,
     *     filler_height_mm: float,
     *     voided_at: string,
     *     is_edited_by_ga: bool,
     *     tax_year: string,
     *     columns: array<string, float>
     * }
     */
    public static function data(PaymentVoucher $voucher, ?string $branch = null): array
    {
        $resolvedBranch = FormDocument::normalizeBranch(
            $branch !== null && $branch !== '' ? $branch : $voucher->resolvedCompanyBranch()
        );
        $letterhead = FormDocument::letterhead($resolvedBranch);
        $fonts = FormDocument::fonts();

        $claim = $voucher->gaClaim;
        $details = $claim !== null ? $claim->resolvedEntertainmentDetails() : collect();

        $rows = [];
        $totalAmount = Money::ZERO;
        $estimatedBodyHeightMm = 0.0;

        foreach ($details->values() as $eventIndex => $detail) {
            /** @var GaEntertainmentDetail $detail */
            $eventAmount = Money::normalize((string) ($detail->amount ?? '0'), 2);
            $totalAmount = Money::add($totalAmount, $eventAmount);

            $relations = $detail->relationLoaded('relations')
                ? $detail->relations->values()
                : $detail->relations()->get()->values();

            $relationList = $relations->isNotEmpty()
                ? $relations->map(fn ($rel): array => [
                    'name' => trim((string) $rel->relation_name),
                    'position' => trim((string) $rel->position),
                    'company' => trim((string) $rel->company_name),
                    'business_type' => trim((string) $rel->business_type),
                ])->all()
                : [['name' => '-', 'position' => '-', 'company' => '-', 'business_type' => '-']];

            $uniqueCompanies = array_values(array_unique(array_column($relationList, 'company')));
            $uniqueBusinessTypes = array_values(array_unique(array_column($relationList, 'business_type')));
            $dedupeCompany = count($uniqueCompanies) <= 1;
            $dedupeBusinessType = count($uniqueBusinessTypes) <= 1;

            $givenOn = $detail->given_on ? $detail->given_on->format('d/m/Y') : '-';
            $typeText = $detail->typeDisplay('id');
            $amountFormatted = self::formatRupiah($eventAmount);
            $totalPerson = (string) max(1, (int) ($detail->total_person ?? count($relationList)));

            foreach ($relationList as $relIndex => $relation) {
                $isEventStart = $relIndex === 0;
                $isFirstEvent = $eventIndex === 0;

                $row = [
                    'is_event_start' => $isEventStart,
                    'is_first_event' => $isFirstEvent,
                    'no' => $isEventStart ? (string) ($eventIndex + 1) : '',
                    'given_on' => $isEventStart ? $givenOn : '',
                    'venue_name' => $isEventStart ? trim((string) $detail->venue_name) : '',
                    'venue_address' => $isEventStart ? trim((string) $detail->venue_address) : '',
                    'type' => $isEventStart ? $typeText : '',
                    'amount' => $isEventStart ? $amountFormatted : '',
                    'total_person' => $isEventStart ? $totalPerson : '',
                    'relation_name' => $relation['name'],
                    'position' => $relation['position'],
                    'company_name' => ($isEventStart || ! $dedupeCompany) ? $relation['company'] : '',
                    'business_type' => ($isEventStart || ! $dedupeBusinessType) ? $relation['business_type'] : '',
                    'sap_doc' => '',
                ];

                $rows[] = $row;
                $estimatedBodyHeightMm += self::estimateRowHeightMm($row);
            }
        }

        if ($details->isEmpty()) {
            $totalAmount = Money::normalize((string) ($voucher->net_amount ?? '0'), 2);
        }

        // Single-page printable height is 194mm (210mm - 2*8mm).
        // Header + title + table thead + TOTAL row + signature footer take ~70mm (+12mm if VOID, +4mm if edited note).
        $isEditedByGa = $voucher->isEditedByGa();
        $targetBodyHeightMm = $voucher->isCancelled() ? 98.0 : 112.0;
        if ($isEditedByGa) {
            $targetBodyHeightMm -= 4.0;
        }
        $fillerHeightMm = $estimatedBodyHeightMm < $targetBodyHeightMm
            ? max(4.0, round($targetBodyHeightMm - $estimatedBodyHeightMm, 1))
            : 0.0;

        $voidedAt = $voucher->voided_at
            ? BusinessTime::toBusiness($voucher->voided_at)->locale('en')->translatedFormat('d M Y H:i')
            : '-';

        return [
            'fonts' => $fonts,
            'letterhead' => $letterhead,
            'rows' => $rows,
            'total_formatted' => self::formatRupiah($totalAmount),
            'filler_height_mm' => $fillerHeightMm,
            'voided_at' => $voidedAt,
            'is_edited_by_ga' => $isEditedByGa,
            'tax_year' => self::resolveTaxYear($voucher, $claim, $details),
            'columns' => self::COLUMN_WIDTHS_MM,
        ];
    }

    /**
     * Resolve the tax year from the earliest entertainment date, falling back
     * to the voucher date and then the claim date.
     *
     * @param  Collection<int, GaEntertainmentDetail>  $details
     */
    private static function resolveTaxYear(PaymentVoucher $voucher, ?GaClaim $claim, Collection $details): string
    {
        $earliestGivenOn = $details
            ->pluck('given_on')
            ->filter()
            ->sortBy(fn ($date): int => $date->getTimestamp())
            ->first();

        if ($earliestGivenOn !== null) {
            return $earliestGivenOn->format('Y');
        }

        if ($voucher->voucher_date !== null) {
            return $voucher->voucher_date->format('Y');
        }

        if ($claim?->claim_date !== null) {
            return $claim->claim_date->format('Y');
        }

        return '';
    }

    /**
     * Format Rupiah matching the printed nominative tax form: dot thousands,
     * omitting ",00" when exact whole Rupiah (e.g. 226.500, 1.080.400).
     */
    public static function formatRupiah(string $amount): string
    {
        $normalized = Money::normalize($amount, 2);
        $negative = str_starts_with($normalized, '-');
        $unsigned = $negative ? substr($normalized, 1) : $normalized;

        [$integerPart, $fractionPart] = explode('.', $unsigned);
        $formattedInt = (string) preg_replace('/\B(?=(\d{3})+(?!\d))/', '.', $integerPart);
        $formatted = $fractionPart === '00' ? $formattedInt : $formattedInt.','.$fractionPart;

        return $negative ? '-'.$formatted : $formatted;
    }

    /**
     * @param  array<string, mixed>  $row
     */
    private static function estimateRowHeightMm(array $row): float
    {
        $maxLines = 1;
        $measuredCols = ['venue_name', 'venue_address', 'type', 'relation_name', 'position', 'company_name', 'business_type'];

        foreach ($measuredCols as $col) {
            $value = trim((string) ($row[$col] ?? ''));
            if ($value === '') {
                continue;
            }
            $usableWidth = max(5.0, self::COLUMN_WIDTHS_MM[$col] - 0.5);
            $lines = count(FormDocument::wrap($value, $usableWidth, self::BODY_FONT_PT));
            if ($lines > $maxLines) {
                $maxLines = $lines;
            }
        }

        $topPad = $row['is_event_start']
            ? ($row['is_first_event'] ? 1.0 : 1.5)
            : 0.4;
        $bottomPad = 0.3;

        return ($maxLines * self::BODY_LINE_MM) + $topPad + $bottomPad;
    }
}
