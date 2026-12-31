<?php

namespace App\Support\Analytics;

final class AnalyticsMath
{
    /**
     * Plain arithmetic summary (count, average, min, max) rounded to one decimal place.
     *
     * @param  list<int|float|null>  $values
     * @return array{sample_n:int,avg:float,min:float,max:float}|null
     */
    public static function summary(array $values, int $precision = 1): ?array
    {
        $clean = array_values(array_filter(
            array_map(static fn ($v) => is_numeric($v) ? (float) $v : null, $values),
            static fn ($v) => $v !== null && is_finite($v),
        ));

        $count = count($clean);
        if ($count === 0) {
            return null;
        }

        return [
            'sample_n' => $count,
            'avg' => round(array_sum($clean) / $count, $precision),
            'min' => round(min($clean), $precision),
            'max' => round(max($clean), $precision),
        ];
    }

    /**
     * Exact R-7 linear-interpolated percentiles for MySQL 8.0 and MariaDB 11.4 parity.
     *
     * @param  list<int|float>  $values
     * @return array{sample_n:int,min:float,p10:float,p25:float,p50:float,p75:float,p90:float,max:float}|null
     */
    public static function percentiles(array $values): ?array
    {
        $clean = array_values(array_filter(
            array_map(static fn ($v) => is_numeric($v) ? (float) $v : null, $values),
            static fn ($v) => $v !== null && is_finite($v),
        ));

        $count = count($clean);
        if ($count === 0) {
            return null;
        }

        sort($clean, SORT_NUMERIC);

        return [
            'sample_n' => $count,
            'min' => round($clean[0], 2),
            'p10' => round(self::quantileSorted($clean, 0.10), 2),
            'p25' => round(self::quantileSorted($clean, 0.25), 2),
            'p50' => round(self::quantileSorted($clean, 0.50), 2),
            'p75' => round(self::quantileSorted($clean, 0.75), 2),
            'p90' => round(self::quantileSorted($clean, 0.90), 2),
            'max' => round($clean[$count - 1], 2),
        ];
    }

    /**
     * @param  list<float>  $sorted
     */
    private static function quantileSorted(array $sorted, float $p): float
    {
        $n = count($sorted);
        if ($n === 1) {
            return $sorted[0];
        }

        $h = ($n - 1) * $p;
        $lo = (int) floor($h);
        $hi = (int) ceil($h);

        if ($lo === $hi) {
            return $sorted[$lo];
        }

        return $sorted[$lo] + ($h - $lo) * ($sorted[$hi] - $sorted[$lo]);
    }

    /**
     * Compute 4 quintile cutoffs [p20, p40, p60, p80] for 5-bucket heatmap tables.
     *
     * @param  list<int|float|null>  $values
     * @return array{0:float,1:float,2:float,3:float}|null
     */
    public static function quintileThresholds(array $values): ?array
    {
        $clean = array_values(array_filter(
            array_map(static fn ($v) => is_numeric($v) ? (float) $v : null, $values),
            static fn ($v) => $v !== null && is_finite($v),
        ));

        if (count($clean) < 2) {
            return null;
        }

        sort($clean, SORT_NUMERIC);

        // One shared value has no ranking: shading it would call every row a leader.
        if ($clean[0] === $clean[count($clean) - 1]) {
            return null;
        }

        return [
            round(self::quantileSorted($clean, 0.20), 2),
            round(self::quantileSorted($clean, 0.40), 2),
            round(self::quantileSorted($clean, 0.60), 2),
            round(self::quantileSorted($clean, 0.80), 2),
        ];
    }

    /**
     * Map a scalar value to heat bucket 1..5 (5 = best, 1 = worst).
     *
     * @param  array{0:float,1:float,2:float,3:float}|null  $thresholds
     */
    public static function heatBucket(float|int|null $value, ?array $thresholds, bool $higherIsBetter = true): ?int
    {
        if ($value === null || ! is_finite((float) $value) || $thresholds === null) {
            return null;
        }

        $v = (float) $value;
        $rank = 1;
        foreach ($thresholds as $cutoff) {
            if ($v >= $cutoff) {
                $rank++;
            }
        }
        $rank = max(1, min(5, $rank));

        return $higherIsBetter ? $rank : (6 - $rank);
    }
}
