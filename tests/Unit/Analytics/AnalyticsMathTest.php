<?php

namespace Tests\Unit\Analytics;

use App\Support\Analytics\AnalyticsMath;
use PHPUnit\Framework\TestCase;

class AnalyticsMathTest extends TestCase
{
    public function test_percentiles_handles_empty_single_and_skewed_sets(): void
    {
        $this->assertNull(AnalyticsMath::percentiles([]));
        $this->assertNull(AnalyticsMath::percentiles([null, 'invalid', NAN]));

        $single = AnalyticsMath::percentiles([42]);
        $this->assertSame(1, $single['sample_n']);
        $this->assertSame(42.0, $single['p50']);
        $this->assertSame(42.0, $single['p10']);
        $this->assertSame(42.0, $single['p90']);

        $dist = AnalyticsMath::percentiles([10, 20, 30, 40, 50, 60, 70, 80, 90, 100]);
        $this->assertSame(10, $dist['sample_n']);
        $this->assertSame(19.0, $dist['p10']);
        $this->assertSame(32.5, $dist['p25']);
        $this->assertSame(55.0, $dist['p50']);
        $this->assertSame(77.5, $dist['p75']);
        $this->assertSame(91.0, $dist['p90']);
    }

    public function test_pareto_frontier_excludes_low_sample_and_dominated_points(): void
    {
        $points = [
            ['id' => 'dominated', 'x' => 70, 'y' => 70, 'is_low_sample' => false],
            ['id' => 'low-sample-outlier', 'x' => 100, 'y' => 100, 'is_low_sample' => true],
            ['id' => 'leader-high-y', 'x' => 60, 'y' => 95, 'is_low_sample' => false],
            ['id' => 'leader-balanced', 'x' => 85, 'y' => 88, 'is_low_sample' => false],
            ['id' => 'leader-high-x', 'x' => 94, 'y' => 78, 'is_low_sample' => false],
        ];

        $frontier = AnalyticsMath::paretoFrontier($points, 'higher_is_better', 'higher_is_better');
        $this->assertSame(
            ['leader-high-y', 'leader-balanced', 'leader-high-x'],
            array_column($frontier, 'id'),
        );

        // Lower-X (price/lead time) & Higher-Y (availability/quality)
        $costPoints = [
            ['id' => 'cheap-good', 'x' => 10000, 'y' => 90, 'is_low_sample' => false],
            ['id' => 'expensive-worse', 'x' => 15000, 'y' => 85, 'is_low_sample' => false],
            ['id' => 'expensive-best', 'x' => 18000, 'y' => 98, 'is_low_sample' => false],
        ];
        $costFrontier = AnalyticsMath::paretoFrontier($costPoints, 'lower_is_better', 'higher_is_better');
        $this->assertSame(['cheap-good', 'expensive-best'], array_column($costFrontier, 'id'));
    }

    public function test_quintiles_heat_buckets_and_log_scale_detection(): void
    {
        $thresholds = AnalyticsMath::quintileThresholds([10, 20, 30, 40, 50, 60, 70, 80, 90, 100]);
        $this->assertCount(4, $thresholds);
        $this->assertSame(5, AnalyticsMath::heatBucket(95, $thresholds, true));
        $this->assertSame(1, AnalyticsMath::heatBucket(15, $thresholds, true));
        $this->assertSame(5, AnalyticsMath::heatBucket(15, $thresholds, false));
        $this->assertNull(AnalyticsMath::heatBucket(null, $thresholds, true));

        $this->assertTrue(AnalyticsMath::shouldUseLogScale([10, 25, 80]));
        $this->assertFalse(AnalyticsMath::shouldUseLogScale([0, 25, 80]));
        $this->assertFalse(AnalyticsMath::shouldUseLogScale([40, 50, 80]));
    }
}
