<?php

namespace Tests\Unit\Queue;

use App\Jobs\FinalizeExportJob;
use App\Jobs\ProcessExportJob;
use App\Jobs\ProcessLocalProcurementImport;
use App\Support\Queue\RetryBackoff;
use Tests\TestCase;

class RetryBackoffTest extends TestCase
{
    public function test_delays_grow_exponentially_within_jitter_bounds(): void
    {
        config(['queue.reliability.backoff' => ['base_seconds' => 30, 'multiplier' => 4, 'max_seconds' => 600, 'jitter' => 0.2]]);

        for ($run = 0; $run < 200; $run++) {
            $delays = RetryBackoff::delays(4);

            $this->assertCount(4, $delays);
            $this->assertGreaterThanOrEqual(24, $delays[0]);
            $this->assertLessThanOrEqual(36, $delays[0]);
            $this->assertGreaterThanOrEqual(96, $delays[1]);
            $this->assertLessThanOrEqual(144, $delays[1]);
            foreach ($delays as $index => $delay) {
                $this->assertLessThanOrEqual(600, $delay, 'Never above the cap.');
                if ($index > 0) {
                    $this->assertGreaterThanOrEqual($delays[$index - 1], $delay, 'Never decreasing.');
                }
            }
        }
    }

    public function test_no_retries_means_no_delays_and_jitter_is_clamped(): void
    {
        $this->assertSame([], RetryBackoff::delays(0));

        config(['queue.reliability.backoff' => ['base_seconds' => 10, 'multiplier' => 2, 'max_seconds' => 100, 'jitter' => 0]]);
        $this->assertSame([10, 20, 40, 80, 100], RetryBackoff::delays(5));
    }

    public function test_jobs_use_the_method_and_fail_on_timeout(): void
    {
        foreach ([new ProcessExportJob(1), new FinalizeExportJob(1), new ProcessLocalProcurementImport(1, 'preview')] as $job) {
            // Laravel prefers a $backoff property over backoff(): it must be gone.
            $this->assertFalse(property_exists($job, 'backoff'), $job::class.' must not declare $backoff.');
            $this->assertCount($job->tries - 1, $job->backoff());
            $this->assertTrue($job->failOnTimeout, $job::class.' must fail on timeout.');
        }
    }
}
