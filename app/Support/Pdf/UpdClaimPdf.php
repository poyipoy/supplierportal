<?php

namespace App\Support\Pdf;

use App\Models\GaUpdItem;
use App\Models\PaymentVoucher;
use App\Support\BusinessTime;
use App\Support\Money;
use Carbon\CarbonImmutable;

/**
 * Presenter and measured geometry for the A4 Landscape UPD printed sheet:
 * "PERJALANAN DINAS DALAM / LUAR KOTA — PT. ASTRA DAIDO STEEL INDONESIA".
 */
final class UpdClaimPdf
{
    /** Usable printable table width on A4 Landscape (297mm - 2 * 9mm margins). */
    public const TABLE_WIDTH_MM = 279.0;

    private const BODY_FONT_PT = 7.4;

    private const BODY_LINE_MM = 4.2;

    /**
     * Cell widths totalling ~279mm across all 13 columns matching the reference sheet proportions.
     *
     * @var array<string, float>
     */
    public const COLUMN_WIDTHS_MM = [
        'tgl' => 17.5,
        'claim' => 39.0,
        'tujuan' => 38.5,
        'ene' => 8.5,
        'km60' => 9.5,
        'amount' => 23.0,
        'atasan_rp' => 14.0,
        'atasan_paraf' => 10.0,
        'hrga_rp' => 14.0,
        'hrga_paraf' => 10.0,
        'direksi_rp' => 14.0,
        'direksi_paraf' => 10.0,
        'policy' => 71.0,
    ];

    /** @var array<int, string> */
    private const INDONESIAN_MONTHS = [
        1 => 'Januari',
        2 => 'Februari',
        3 => 'Maret',
        4 => 'April',
        5 => 'Mei',
        6 => 'Juni',
        7 => 'Juli',
        8 => 'Agustus',
        9 => 'September',
        10 => 'Oktober',
        11 => 'November',
        12 => 'Desember',
    ];

    /**
     * Build locale-invariant presentation data for pdf.upd-claim-voucher.
     *
     * @return array{
     *     fonts: array{font_regular: string, font_bold: string},
     *     company_name: string,
     *     period_label: string,
     *     rows: list<array{
     *         tgl: string,
     *         claim: string,
     *         tujuan: string,
     *         ene: string,
     *         km60: string,
     *         amount: string
     *     }>,
     *     total_formatted: string,
     *     filler_height_mm: float,
     *     footer_city_date: string,
     *     applicant_name: string,
     *     applicant_npk: string,
     *     voided_at: string,
     *     is_edited_by_ga: bool,
     *     columns: array<string, float>
     * }
     */
    public static function data(PaymentVoucher $voucher, ?string $branch = null): array
    {
        $resolvedBranch = FormDocument::normalizeBranch(
            $branch !== null && $branch !== '' ? $branch : $voucher->resolvedCompanyBranch()
        );
        $fonts = FormDocument::fonts();
        $claim = $voucher->gaClaim;

        $items = $claim !== null
            ? ($claim->relationLoaded('updItems') ? $claim->updItems : $claim->updItems()->get())
            : collect();

        $rows = [];
        $totalAmount = Money::ZERO;
        $estimatedBodyHeightMm = 0.0;

        foreach ($items->values() as $item) {
            /** @var GaUpdItem $item */
            $itemAmount = Money::normalize((string) ($item->amount ?? '0'), 2);
            $totalAmount = Money::add($totalAmount, $itemAmount);

            $row = [
                'tgl' => $item->item_date ? $item->item_date->locale('en')->format('j-M-y') : '-',
                'claim' => trim((string) $item->claim_description),
                'tujuan' => trim((string) ($item->destination ?? '')),
                'ene' => strtoupper(trim((string) ($item->eligibility_code ?: GaUpdItem::ELIGIBILITY_E))),
                'km60' => trim((string) ($item->km_over_60 ?? '')),
                'amount' => self::formatAmountNumber($itemAmount),
            ];

            $rows[] = $row;
            $estimatedBodyHeightMm += self::estimateRowHeightMm($row);
        }

        if ($items->isEmpty()) {
            $totalAmount = Money::normalize((string) ($voucher->net_amount ?? '0'), 2);
        }

        // Single-page printable height is 194mm (210mm - 2*8mm).
        // Header + 3-row thead + TOTAL row + signature footer take ~72mm (+13mm if VOID, +4mm if edited note).
        $isEditedByGa = $voucher->isEditedByGa();
        $targetBodyHeightMm = 114.0;
        if ($voucher->isCancelled()) {
            $targetBodyHeightMm -= 13.0;
        }
        if ($isEditedByGa) {
            $targetBodyHeightMm -= 4.0;
        }

        $fillerHeightMm = $estimatedBodyHeightMm < $targetBodyHeightMm
            ? max(4.0, round($targetBodyHeightMm - $estimatedBodyHeightMm, 1))
            : 0.0;

        $periodLabel = self::formatPeriod($claim?->upd_period, $claim?->claim_date ?? $voucher->voucher_date);
        $city = FormDocument::branchCity($resolvedBranch);
        $claimDate = $claim?->claim_date ?? $voucher->voucher_date ?? BusinessTime::today();
        $footerDate = self::formatIndonesianDate($claimDate);

        $applicantName = trim((string) ($claim?->employee?->name ?: $voucher->payee_name_snapshot ?: '-'));
        $applicantNpk = trim((string) ($claim?->upd_npk ?: $claim?->employee?->npk ?: '-'));

        $voidedAt = $voucher->voided_at
            ? BusinessTime::toBusiness($voucher->voided_at)->locale('en')->translatedFormat('d M Y H:i')
            : '-';

        return [
            'fonts' => $fonts,
            'company_name' => 'PT. ASTRA DAIDO STEEL INDONESIA',
            'period_label' => $periodLabel,
            'rows' => $rows,
            'total_formatted' => self::formatAmountNumber($totalAmount),
            'filler_height_mm' => $fillerHeightMm,
            'footer_city_date' => $city.', '.$footerDate,
            'applicant_name' => mb_strtoupper($applicantName, 'UTF-8'),
            'applicant_npk' => $applicantNpk !== '' ? $applicantNpk : '-',
            'voided_at' => $voidedAt,
            'is_edited_by_ga' => $isEditedByGa,
            'columns' => self::COLUMN_WIDTHS_MM,
        ];
    }

    /**
     * Format Rupiah number matching Image 2 (comma thousands, omitting ".00" on exact integers,
     * e.g. "400,010" and "1,485,530").
     */
    public static function formatAmountNumber(string $amount): string
    {
        $normalized = Money::normalize($amount, 2);
        $negative = str_starts_with($normalized, '-');
        $unsigned = $negative ? substr($normalized, 1) : $normalized;

        [$integerPart, $fractionPart] = explode('.', $unsigned);
        $formattedInt = (string) preg_replace('/\B(?=(\d{3})+(?!\d))/', ',', $integerPart);
        $formatted = $fractionPart === '00' ? $formattedInt : $formattedInt.'.'.$fractionPart;

        return $negative ? '-'.$formatted : $formatted;
    }

    public static function formatPeriod(?string $updPeriod, mixed $fallbackDate = null): string
    {
        if (is_string($updPeriod) && preg_match('/^(\d{4})-(0[1-9]|1[0-2])$/', trim($updPeriod), $matches) === 1) {
            $parsed = CarbonImmutable::createFromDate((int) $matches[1], (int) $matches[2], 1);

            return $parsed->locale('en')->format('M-y');
        }

        if ($fallbackDate instanceof \DateTimeInterface) {
            return CarbonImmutable::instance($fallbackDate)->locale('en')->format('M-y');
        }

        return BusinessTime::today()->locale('en')->format('M-y');
    }

    public static function formatIndonesianDate(mixed $date): string
    {
        $carbon = $date instanceof \DateTimeInterface
            ? CarbonImmutable::instance($date)
            : BusinessTime::today();

        $month = self::INDONESIAN_MONTHS[(int) $carbon->format('n')] ?? $carbon->format('F');

        return $carbon->format('j').' '.$month.' '.$carbon->format('Y');
    }

    /**
     * @param  array<string, string>  $row
     */
    private static function estimateRowHeightMm(array $row): float
    {
        $maxLines = 1;
        foreach (['claim', 'tujuan'] as $col) {
            $value = $row[$col] ?? '';
            if ($value === '') {
                continue;
            }
            $usableWidth = max(6.0, self::COLUMN_WIDTHS_MM[$col] - 2.0);
            $lines = count(FormDocument::wrap($value, $usableWidth, self::BODY_FONT_PT));
            if ($lines > $maxLines) {
                $maxLines = $lines;
            }
        }

        return ($maxLines * self::BODY_LINE_MM) + 0.8;
    }
}

