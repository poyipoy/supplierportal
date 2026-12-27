<?php

namespace App\Support\Analytics;

final class AnalyticsMath
{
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
     * Compute the non-dominated 2D Pareto frontier sorted ascending along X.
     * Points with is_low_sample=true or non-finite coordinates are excluded.
     *
     * @param  list<array<string,mixed>>  $points
     * @return list<array<string,mixed>>
     */
    public static function paretoFrontier(
        array $points,
        string $xDirection = 'higher_is_better',
        string $yDirection = 'higher_is_better',
    ): array {
        $eligible = [];
        foreach ($points as $point) {
            if (! empty($point['is_low_sample'])) {
                continue;
            }
            $x = $point['x'] ?? null;
            $y = $point['y'] ?? null;
            if (! is_numeric($x) || ! is_numeric($y)) {
                continue;
            }
            $xf = (float) $x;
            $yf = (float) $y;
            if (! is_finite($xf) || ! is_finite($yf)) {
                continue;
            }
            $eligible[] = [
                'point' => $point,
                'x' => $xf,
                'y' => $yf,
            ];
        }

        if ($eligible === []) {
            return [];
        }

        $xHigher = $xDirection === 'higher_is_better';
        $yHigher = $yDirection === 'higher_is_better';

        // Sweep from best-X toward worst-X; break ties by best-Y first so dominated duplicates drop.
        usort($eligible, static function (array $a, array $b) use ($xHigher, $yHigher): int {
            if ($a['x'] !== $b['x']) {
                return $xHigher ? ($b['x'] <=> $a['x']) : ($a['x'] <=> $b['x']);
            }

            return $yHigher ? ($b['y'] <=> $a['y']) : ($a['y'] <=> $b['y']);
        });

        $frontier = [];
        $bestY = null;

        foreach ($eligible as $idx => $item) {
            $y = $item['y'];
            $isStrictlyBetterY = $bestY === null
                || ($yHigher ? $y > $bestY : $y < $bestY);
            $sameAsLast = $frontier !== []
                && end($frontier)['x'] === $item['x']
                && end($frontier)['y'] === $item['y'];

            if ($isStrictlyBetterY || $sameAsLast) {
                $frontier[] = $item;
                $bestY = $bestY === null ? $y : ($yHigher ? max($bestY, $y) : min($bestY, $y));
            }
        }

        // Return ordered left-to-right along X for clean polyline rendering.
        usort($frontier, static fn (array $a, array $b): int => $a['x'] <=> $b['x']);

        return array_values(array_map(static fn (array $row): array => $row['point'], $frontier));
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

    /**
     * Recommend log scale only when all finite values are strictly positive and skewed.
     *
     * @param  list<int|float|null>  $values
     */
    public static function shouldUseLogScale(array $values, float $ratioThreshold = 5.0): bool
    {
        $clean = array_values(array_filter(
            array_map(static fn ($v) => is_numeric($v) ? (float) $v : null, $values),
            static fn ($v) => $v !== null && is_finite($v),
        ));

        if (count($clean) < 3) {
            return false;
        }

        $min = min($clean);
        $max = max($clean);
        if ($min <= 0.0) {
            return false;
        }

        return ($max / $min) >= $ratioThreshold;
    }
}
