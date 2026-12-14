<?php

namespace App\Support\Queue;

use App\Contracts\Queue\IdentifiesQueueEntity;
use App\Notifications\SystemNotification;
use Illuminate\Broadcasting\BroadcastEvent;
use Illuminate\Notifications\Events\BroadcastNotificationCreated;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Stamps an "adasi" key into every queued payload, while the job is still an
 * object (Queue::createPayloadUsing runs before serialization):
 *
 *   entity_type, entity_id  the domain record the job works on
 *   entity_key              optional delivery identity (import runKey)
 *   idempotency_key         entity + job class; stable across releases
 *   dispatched_at           unix seconds
 *   event_key, recipient_*  realtime notification pushes only
 *
 * Failure logging and dlq:* read this key instead of unserializing payloads.
 * It never throws: a dispatch must not fail because of metadata.
 */
final class QueuePayloadMeta
{
    public const KEY = 'adasi';

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public static function forPayload(array $payload): array
    {
        try {
            $job = $payload['data']['command'] ?? null;
            if (! is_object($job)) {
                return [];
            }

            $meta = ['dispatched_at' => time()]; // biz-time:ignore unix timestamp for diagnostics

            $entity = self::entityOf($job);
            if ($entity !== null) {
                $meta['entity_type'] = $entity['type'];
                $meta['entity_id'] = $entity['id'];
                $meta['idempotency_key'] = $entity['type'].':'.$entity['id'].':'.class_basename($job);
                if (isset($entity['key'])) {
                    $meta['entity_key'] = $entity['key'];
                }
            }

            if ($job instanceof BroadcastEvent && $job->event instanceof BroadcastNotificationCreated) {
                $notification = $job->event->notification;
                $notifiable = $job->event->notifiable;
                $meta['event_key'] = $notification instanceof SystemNotification ? $notification->eventKey() : null;
                $meta['recipient_id'] = is_object($notifiable) && method_exists($notifiable, 'getKey') ? $notifiable->getKey() : null;
                $meta['recipient_role'] = is_object($notifiable) ? ($notifiable->role ?? null) : null;
            }

            return [self::KEY => $meta];
        } catch (Throwable $exception) {
            try {
                Log::channel('queue')->warning('Queue payload metadata could not be built.', [
                    'exception_class' => $exception::class,
                ]);
            } catch (Throwable) {
                // Metadata is best effort.
            }

            return [];
        }
    }

    /**
     * @return array{type: string, id: int, key?: string}|null
     */
    public static function entityOf(object $job): ?array
    {
        // Maatwebsite jobs carry the export as sheetExport (chunks) or export (QueueExport).
        foreach ([$job, $job->sheetExport ?? null, $job->export ?? null] as $candidate) {
            if (! is_object($candidate)) {
                continue;
            }
            if (! $candidate instanceof IdentifiesQueueEntity && ! method_exists($candidate, 'queueEntity')) {
                continue;
            }

            $entity = $candidate->queueEntity();
            if (is_array($entity) && isset($entity['type'], $entity['id']) && (int) $entity['id'] > 0) {
                $resolved = ['type' => (string) $entity['type'], 'id' => (int) $entity['id']];
                if (isset($entity['key']) && is_string($entity['key']) && $entity['key'] !== '') {
                    $resolved['key'] = $entity['key'];
                }

                return $resolved;
            }
        }

        return null;
    }

    /**
     * The metadata of a stored payload (array or JSON string).
     *
     * @return array<string, mixed>
     */
    public static function read(array|string|null $payload): array
    {
        if (is_string($payload)) {
            $payload = json_decode($payload, true);
        }

        $meta = is_array($payload) ? ($payload[self::KEY] ?? null) : null;

        return is_array($meta) ? $meta : [];
    }
}
