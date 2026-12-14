<?php

namespace App\Queue;

use App\Support\Queue\FailureClassifier;
use App\Support\Queue\FailureKind;
use App\Support\Queue\QueuePayloadMeta;
use DateTimeInterface;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Queue\Failed\CountableFailedJobProvider;
use Illuminate\Queue\Failed\FailedJobProviderInterface;
use Illuminate\Queue\Failed\PrunableFailedJobProvider;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Wraps the configured failed-job provider (queue.failer). The original row is
 * written first and stays authoritative; this decorator then fills the DLQ
 * metadata columns (kind, reason, root class, fingerprint, entity) by uuid.
 *
 * Writing metadata can never break the worker: any error is logged and the
 * failed row is left as the framework wrote it.
 */
final class ClassifyingFailedJobProvider implements CountableFailedJobProvider, FailedJobProviderInterface, PrunableFailedJobProvider
{
    public function __construct(
        private readonly FailedJobProviderInterface $inner,
        private readonly ConnectionResolverInterface $db,
        private readonly ?string $database,
        private readonly string $table,
    ) {}

    public function inner(): FailedJobProviderInterface
    {
        return $this->inner;
    }

    public function log($connection, $queue, $payload, $exception)
    {
        $uuid = $this->inner->log($connection, $queue, $payload, $exception);

        if (is_string($uuid) && $uuid !== '') {
            $this->annotate($uuid, (string) $payload, $exception);
        }

        return $uuid;
    }

    /**
     * @return array<string, mixed>
     */
    public static function metadataFor(string $payload, Throwable $exception): array
    {
        $classifier = new FailureClassifier;
        [$kind, $reason] = $classifier->decide($exception);

        // A transient error that reached failed_jobs used up its retries.
        if ($kind === FailureKind::Transient) {
            $kind = FailureKind::Exhausted;
        }

        $decoded = json_decode($payload, true);
        $meta = QueuePayloadMeta::read(is_array($decoded) ? $decoded : null);

        return [
            'job_class' => mb_substr((string) ($decoded['displayName'] ?? ''), 0, 255) ?: null,
            'failure_kind' => $kind->value,
            'failure_reason' => mb_substr($reason, 0, 32),
            'exception_class' => mb_substr(FailureClassifier::cause($exception)::class, 0, 255),
            'fingerprint' => $classifier->fingerprint($exception),
            'entity_type' => isset($meta['entity_type']) ? mb_substr((string) $meta['entity_type'], 0, 64) : null,
            'entity_id' => isset($meta['entity_id']) && (int) $meta['entity_id'] > 0 ? (int) $meta['entity_id'] : null,
        ];
    }

    private function annotate(string $uuid, string $payload, Throwable $exception): void
    {
        try {
            $this->db->connection($this->database)->table($this->table)
                ->where('uuid', $uuid)
                ->update(self::metadataFor($payload, $exception));
        } catch (Throwable $metadataFailure) {
            try {
                Log::channel('queue')->warning('dlq.metadata_failed', [
                    'uuid' => $uuid,
                    'exception_class' => $metadataFailure::class,
                ]);
            } catch (Throwable) {
                // Nothing else to do: the failed row itself is intact.
            }
        }
    }

    public function ids($queue = null)
    {
        return $this->inner->ids($queue);
    }

    public function all()
    {
        return $this->inner->all();
    }

    public function find($id)
    {
        return $this->inner->find($id);
    }

    public function forget($id)
    {
        return $this->inner->forget($id);
    }

    public function flush($hours = null)
    {
        $this->inner->flush($hours);
    }

    public function prune(DateTimeInterface $before)
    {
        return $this->inner instanceof PrunableFailedJobProvider ? $this->inner->prune($before) : 0;
    }

    public function count($connection = null, $queue = null)
    {
        return $this->inner instanceof CountableFailedJobProvider ? $this->inner->count($connection, $queue) : count($this->inner->all());
    }
}
