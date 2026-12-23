<?php

namespace App\Listeners;

use App\Jobs\RelayNegotiationEvent;
use App\Support\BusinessTime;
use App\Support\Negotiation\NegotiationOpsLog;
use App\Support\Queue\QueuePayloadMeta;
use Illuminate\Contracts\Queue\Job;
use Illuminate\Queue\Events\JobExceptionOccurred;
use Illuminate\Queue\Events\JobProcessed;
use Illuminate\Queue\Events\JobProcessing;
use Throwable;

/**
 * NEG-31: one JSON line per RelayNegotiationEvent run with its duration, queue wait and outcome.
 * Only the job uuid, attempt, queue and the payload's entity id are logged, never the message.
 * Registered explicitly in AppServiceProvider (event discovery is off).
 */
final class LogNegotiationRelayDuration
{
    /** @var array<string, int> hrtime start per "uuid:attempt" of the jobs running in this worker */
    private static array $started = [];

    public function processing(JobProcessing $event): void
    {
        if ($this->isRelay($event->job)) {
            self::$started[$this->key($event->job)] = hrtime(true);
        }
    }

    public function processed(JobProcessed $event): void
    {
        $this->finish($event->job, $event->connectionName, 'processed');
    }

    public function exception(JobExceptionOccurred $event): void
    {
        $this->finish($event->job, $event->connectionName, 'exception');
    }

    private function finish(Job $job, string $connection, string $outcome): void
    {
        try {
            if (! $this->isRelay($job)) {
                return;
            }
            $key = $this->key($job);
            $started = self::$started[$key] ?? null;
            unset(self::$started[$key]);
            $payload = $job->payload();
            $meta = QueuePayloadMeta::read($payload);
            $createdAt = $payload['createdAt'] ?? null;

            NegotiationOpsLog::info('negotiation.relay_finished', [
                'uuid' => $job->uuid(),
                'outcome' => $outcome,
                'duration_ms' => $started === null ? null : intdiv(hrtime(true) - $started, 1_000_000),
                'wait_seconds' => is_int($createdAt) ? max(0, BusinessTime::now()->getTimestamp() - $createdAt) : null,
                'attempt' => $job->attempts(),
                'queue' => $job->getQueue(),
                'connection' => $connection,
                'entity_type' => $meta['entity_type'] ?? null,
                'entity_id' => $meta['entity_id'] ?? null,
            ]);
        } catch (Throwable) {
            // Logging must never alter the job outcome.
        }
    }

    private function isRelay(Job $job): bool
    {
        try {
            return $job->resolveName() === RelayNegotiationEvent::class;
        } catch (Throwable) {
            return false;
        }
    }

    private function key(Job $job): string
    {
        return ($job->uuid() ?? spl_object_id($job)).':'.$job->attempts();
    }
}
