<?php

namespace Tests\Unit\Analytics;

use App\Support\Analytics\AnalyticsMath;
use PHPUnit\Framework\TestCase;

class AnalyticsMathTest extends TestCase
{
    public function test_summary_computes_count_average_min_and_max_cleanly(): void
    {
        $this->assertNull(AnalyticsMath::summary([]));
        $this->assertNull(AnalyticsMath::summary([null, 'invalid', NAN]));

        $single = AnalyticsMath::summary([42]);
        $this->assertSame([
            'sample_n' => 1,
            'avg' => 42.0,
            'min' => 42.0,
            'max' => 42.0,
        ], $single);

        $multi = AnalyticsMath::summary([10, 20, 35, null, 'bad']);
        $this->assertSame([
            'sample_n' => 3,
            'avg' => 21.7,
            'min' => 10.0,
            'max' => 35.0,
        ], $multi);
    }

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

    public function test_quintiles_and_heat_buckets_rank_values_into_five_tiers(): void
    {
        $thresholds = AnalyticsMath::quintileThresholds([10, 20, 30, 40, 50, 60, 70, 80, 90, 100]);
        $this->assertCount(4, $thresholds);
        $this->assertSame(5, AnalyticsMath::heatBucket(95, $thresholds, true));
        $this->assertSame(1, AnalyticsMath::heatBucket(15, $thresholds, true));
        $this->assertSame(5, AnalyticsMath::heatBucket(15, $thresholds, false));
        $this->assertNull(AnalyticsMath::heatBucket(null, $thresholds, true));
    }

    public function test_a_column_with_one_shared_value_is_not_ranked(): void
    {
        $this->assertNull(AnalyticsMath::quintileThresholds([0, 0.0, '0', null]));
        $this->assertNull(AnalyticsMath::heatBucket(0, AnalyticsMath::quintileThresholds([0, 0, 0]), true));
        $this->assertNotNull(AnalyticsMath::quintileThresholds([0, 0, 1]));
    }
}
