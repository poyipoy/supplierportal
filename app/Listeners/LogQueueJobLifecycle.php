<?php

namespace App\Listeners;

use App\Support\Queue\FailureClassifier;
use App\Support\Queue\FailureKind;
use App\Support\Queue\QueuePayloadMeta;
use Illuminate\Contracts\Queue\Job;
use Illuminate\Queue\Events\JobExceptionOccurred;
use Illuminate\Queue\Events\JobFailed;
use Illuminate\Queue\Events\JobRetryRequested;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Structured (JSON) queue lifecycle logging on the "queue" channel.
 *
 * Logged: uuid, job class, queue, attempt, failure kind/reason, root exception
 * class, fingerprint and the payload's "adasi" metadata. Never logged: the
 * payload itself, SQL, or messages of exceptions not written by this app.
 *
 * Registered explicitly in AppServiceProvider (event discovery is off). A log
 * failure is swallowed: logging must never change the queue lifecycle.
 */
final class LogQueueJobLifecycle
{
    public function handleException(JobExceptionOccurred $event): void
    {
        $this->safely(function () use ($event): void {
            $job = $event->job;
            $willRetry = ! $job->hasFailed() && ! $job->isDeleted();

            Log::channel('queue')->warning('queue.job_exception', $this->context($job, $event->exception, $event->connectionName) + [
                'attempt' => $job->attempts(),
                'max_tries' => $job->maxTries(),
                'will_retry' => $willRetry,
            ]);
        });
    }

    public function handleFailed(JobFailed $event): void
    {
        $this->safely(function () use ($event): void {
            $context = $this->context($event->job, $event->exception, $event->connectionName);
            if ($context['failure_kind'] === FailureKind::Transient->value) {
                $context['failure_kind'] = FailureKind::Exhausted->value;
            }

            $level = $context['failure_kind'] === FailureKind::Cancelled->value ? 'info' : 'error';
            Log::channel('queue')->log($level, 'queue.job_failed', $context);

            // Kept from the former broadcast-only listener: same line, same keys.
            if (str_contains((string) $context['job_class'], 'BroadcastNotificationCreated') || str_contains((string) $context['job_class'], 'BroadcastEvent')) {
                $meta = QueuePayloadMeta::read($event->job->payload());
                Log::warning('Queued notification broadcast failed.', [
                    'event_key' => $meta['event_key'] ?? null,
                    'recipient_id' => $meta['recipient_id'] ?? null,
                    'recipient_role' => $meta['recipient_role'] ?? null,
                    'channel' => 'broadcast',
                    'queue' => $event->job->getQueue(),
                    'exception_class' => $event->exception::class,
                ]);
            }
        });
    }

    public function handleRetryRequested(JobRetryRequested $event): void
    {
        $this->safely(function () use ($event): void {
            Log::channel('queue')->info('queue.retry_requested', [
                'uuid' => $event->payload()['uuid'] ?? null,
                'job_class' => $event->payload()['displayName'] ?? null,
            ]);
        });
    }

    /**
     * @return array<string, mixed>
     */
    private function context(Job $job, Throwable $exception, ?string $connection): array
    {
        $classifier = new FailureClassifier;
        [$kind, $reason] = $classifier->decide($exception);

        return [
            'uuid' => $job->uuid(),
            'job_class' => $job->resolveName(),
            'queue' => $job->getQueue(),
            'connection' => $connection,
            'failure_kind' => $kind->value,
            'failure_reason' => $reason,
            'exception_class' => FailureClassifier::cause($exception)::class,
            'exception_message' => $classifier->safeMessage($exception),
            'fingerprint' => substr($classifier->fingerprint($exception), 0, 16),
            'meta' => QueuePayloadMeta::read($job->payload()),
        ];
    }

    private function safely(callable $callback): void
    {
        try {
            $callback();
        } catch (Throwable) {
            // Logging is best effort.
        }
    }
}
