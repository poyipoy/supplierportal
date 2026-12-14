<?php

namespace App\Jobs\Middleware;

use App\Exceptions\Queue\PermanentJobFailure;
use App\Support\Queue\FailureClassifier;
use App\Support\Queue\FailureKind;
use Closure;
use Illuminate\Contracts\Queue\Job;
use Illuminate\Queue\Jobs\SyncJob;
use Throwable;

/**
 * Fails a job at once when its error is permanent, so it goes straight to
 * failed_jobs instead of being retried. Every other error is rethrown and
 * follows the normal release/backoff path.
 *
 * Keep this middleware outermost: an inner middleware (chunk progress) must
 * never record a chunk whose handler threw.
 */
final class ClassifyJobFailure
{
    public function handle(object $job, Closure $next): mixed
    {
        try {
            return $next($job);
        } catch (Throwable $exception) {
            [$kind, $reason] = (new FailureClassifier)->decide($exception);

            if ($kind !== FailureKind::Permanent || ! $this->canFail($job)) {
                throw $exception;
            }

            $job->fail(PermanentJobFailure::wrap($exception, $reason));

            return null;
        }
    }

    private function canFail(object $job): bool
    {
        $queueJob = property_exists($job, 'job') ? $job->job : null;

        // The sync driver keeps the original exception, so a synchronous caller
        // (tests, local dispatch) still sees the failure it always saw.
        return $queueJob instanceof Job
            && ! $queueJob instanceof SyncJob
            && method_exists($job, 'fail');
    }
}
