<?php

namespace App\Services\Scorecard;

use App\Support\BusinessTime;
use App\Support\Money;
use Carbon\CarbonInterface;

/**
 * Full-precision BCMath scoring math, continuous threshold mapping (zero gaps),
 * half-up 2-decimal display rounding, proportional normalization, and WIB calendar diffs.
 */
final class ScorecardMath
{
    public const WORKING_SCALE = 12;

    public const DISPLAY_SCALE = 2;

    public static function normalize(string|int|float $value, int $scale = self::WORKING_SCALE): string
    {
        return Money::normalize($value, $scale);
    }

    public static function add(string|int|float $a, string|int|float $b, int $scale = self::WORKING_SCALE): string
    {
        return bcadd(self::normalize($a, $scale), self::normalize($b, $scale), $scale);
    }

    public static function sub(string|int|float $a, string|int|float $b, int $scale = self::WORKING_SCALE): string
    {
        return bcsub(self::normalize($a, $scale), self::normalize($b, $scale), $scale);
    }

    public static function mul(string|int|float $a, string|int|float $b, int $scale = self::WORKING_SCALE): string
    {
        return bcmul(self::normalize($a, $scale), self::normalize($b, $scale), $scale);
    }

    public static function div(string|int|float $a, string|int|float $b, int $scale = self::WORKING_SCALE): string
    {
        return bcdiv(self::normalize($a, $scale), self::normalize($b, $scale), $scale);
    }

    public static function compare(string|int|float $a, string|int|float $b, int $scale = self::WORKING_SCALE): int
    {
        return bccomp(self::normalize($a, $scale), self::normalize($b, $scale), $scale);
    }

    /**
     * @param  list<string|int|float>  $values
     */
    public static function avg(array $values): ?string
    {
        $count = count($values);
        if ($count === 0) {
            return null;
        }

        $sum = self::normalize('0');
        foreach ($values as $value) {
            $sum = self::add($sum, $value);
        }

        return self::div($sum, (string) $count);
    }

    /**
     * Round half-up to 2 decimals for UI/export presentation & Grade determination.
     */
    public static function roundDisplay(string|int|float $exact): string
    {
        return Money::normalize($exact, self::DISPLAY_SCALE);
    }

    /**
     * KPI 1 — Quality (20%): NG Ratio = (Total NG pcs / Total Ordered pcs) * 100%.
     * Continuous: <= 5% -> 100; (5%, 10%] -> 80; (10%, 15%] -> 60; > 15% -> 40.
     */
    public static function qualityScore(string $ngRatioPercent): int
    {
        if (self::compare($ngRatioPercent, '5') <= 0) {
            return 100;
        }
        if (self::compare($ngRatioPercent, '10') <= 0) {
            return 80;
        }
        if (self::compare($ngRatioPercent, '15') <= 0) {
            return 60;
        }

        return 40;
    }

    /**
     * KPI 2 — Quantity (15%): Qty Ratio = (Physical Arrived [Good + NG] / Total Ordered pcs) * 100%.
     * Continuous: >= 100% -> 100; [97.5%, 100%) -> 80; [95%, 97.5%) -> 60; < 95% -> 40.
     */
    public static function quantityScore(string $qtyRatioPercent): int
    {
        if (self::compare($qtyRatioPercent, '100') >= 0) {
            return 100;
        }
        if (self::compare($qtyRatioPercent, '97.5') >= 0) {
            return 80;
        }
        if (self::compare($qtyRatioPercent, '95') >= 0) {
            return 60;
        }

        return 40;
    }

    /**
     * KPI 3 — Harga (25%): Delta% = ((price_now - price_prev) / price_prev) * 100%.
     * Continuous: <= 0% -> 100; (0%, 2.5%] -> 80; (2.5%, 5%] -> 60; > 5% -> 40.
     */
    public static function priceItemScore(string $deltaPercent): int
    {
        if (self::compare($deltaPercent, '0') <= 0) {
            return 100;
        }
        if (self::compare($deltaPercent, '2.5') <= 0) {
            return 80;
        }
        if (self::compare($deltaPercent, '5') <= 0) {
            return 60;
        }

        return 40;
    }

    /**
     * KPI 4 — Pengiriman (20%): Avg calendar days WIB from shipment submitted_at to first QC submit.
     * Continuous: <= 100 -> 100; (100, 130] -> 80; (130, 160] -> 60; > 160 -> 40.
     */
    public static function deliveryScore(string $avgDays): int
    {
        if (self::compare($avgDays, '100') <= 0) {
            return 100;
        }
        if (self::compare($avgDays, '130') <= 0) {
            return 80;
        }
        if (self::compare($avgDays, '160') <= 0) {
            return 60;
        }

        return 40;
    }

    /**
     * KPI 5.1 — After Sales Ketersediaan (max 70).
     * Continuous: >= 90% -> 70; [70%, 90%) -> 60; [50%, 70%) -> 50; < 50% -> 40.
     */
    public static function afterSalesAvailabilityScore(string $ratioPercent): int
    {
        if (self::compare($ratioPercent, '90') >= 0) {
            return 70;
        }
        if (self::compare($ratioPercent, '70') >= 0) {
            return 60;
        }
        if (self::compare($ratioPercent, '50') >= 0) {
            return 50;
        }

        return 40;
    }

    /**
     * KPI 5.2 — After Sales Respon Quotation (max 20).
     * Continuous: <= 7 -> 20; (7, 14] -> 15; (14, 21] -> 10; > 21 -> 5.
     */
    public static function afterSalesQuotationResponseScore(string $avgDays): int
    {
        if (self::compare($avgDays, '7') <= 0) {
            return 20;
        }
        if (self::compare($avgDays, '14') <= 0) {
            return 15;
        }
        if (self::compare($avgDays, '21') <= 0) {
            return 10;
        }

        return 5;
    }

    /**
     * KPI 5.3 — After Sales Kelengkapan Dokumen (max 10).
     * 5/5 -> 10; 4/5 -> 7; 3/5 -> 5; 1-2/5 -> 3; 0/5 -> 0.
     */
    public static function afterSalesDocCompletenessScore(int $completeCount): int
    {
        return match (true) {
            $completeCount >= 5 => 10,
            $completeCount === 4 => 7,
            $completeCount === 3 => 5,
            $completeCount >= 1 => 3,
            default => 0,
        };
    }

    /**
     * Proportional normalization when 1+ KPI is N/A while >= 1 PO has QC in period.
     */
    public static function normalizeTotalExact(string $sumWeightedExact, int $activeWeightSum): ?string
    {
        if ($activeWeightSum <= 0) {
            return null;
        }

        $normalizedSum = self::normalize($sumWeightedExact);
        if ($activeWeightSum === 100) {
            return $normalizedSum;
        }

        return self::div(
            self::mul($normalizedSum, '100'),
            (string) $activeWeightSum,
        );
    }

    /**
     * Final Grade derived from the 2-decimal half-up display Total Score.
     */
    public static function gradeFromDisplayScore(?string $displayTotalScore, bool $hasCompletedQcInPeriod): string
    {
        if (! $hasCompletedQcInPeriod || $displayTotalScore === null) {
            return 'N/A';
        }

        if (bccomp($displayTotalScore, '80.00', self::DISPLAY_SCALE) >= 0) {
            return 'A';
        }
        if (bccomp($displayTotalScore, '50.00', self::DISPLAY_SCALE) >= 0) {
            return 'B';
        }

        return 'C';
    }

    /**
     * Calendar day difference in WIB (Asia/Jakarta): dateWib(end) - dateWib(start).
     * Clamped to >= 0 if anomalous clock skew places end before start.
     */
    public static function calendarDaysWib(CarbonInterface|string $start, CarbonInterface|string $end): int
    {
        return self::calendarDaysWibNullable($start, $end) ?? 0;
    }

    /**
     * Strict calendar day difference in WIB (Asia/Jakarta): returns null when end date precedes start date
     * so corrupted/inverted timestamps are excluded rather than awarded a perfect 0-day score.
     */
    public static function calendarDaysWibNullable(CarbonInterface|string $start, CarbonInterface|string $end): ?int
    {
        $startDay = BusinessTime::toBusiness($start)->startOfDay();
        $endDay = BusinessTime::toBusiness($end)->startOfDay();
        $diff = (int) $startDay->diffInDays($endDay, false);

        return $diff < 0 ? null : $diff;
    }

    /**
     * Human-readable localized label for a KPI breakdown exclusion reason (shared by UI & XLSX export).
     */
    public static function formatExclusionReason(?string $reason): string
    {
        if ($reason === null || trim($reason) === '') {
            return __('scorecard.detail.status_excluded');
        }

        if (str_starts_with($reason, 'missing_sub_variables:')) {
            $rawParts = array_filter(explode(',', substr($reason, strlen('missing_sub_variables:'))));
            $translatedParts = array_map(static function (string $part): string {
                $key = 'scorecard.detail.sub_variable_names.'.trim($part);

                return __($key) !== $key ? __($key) : trim($part);
            }, $rawParts);

            return __('scorecard.detail.exclusion_reasons.missing_sub_variables', [
                'parts' => implode(', ', $translatedParts),
            ]);
        }

        $key = 'scorecard.detail.exclusion_reasons.'.$reason;

        return __($key) !== $key ? __($key) : __('scorecard.detail.status_excluded');
    }
}
