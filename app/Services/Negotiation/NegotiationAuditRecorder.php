<?php

namespace App\Services\Negotiation;

use App\Models\NegotiationAuditEvent;
use App\Models\NegotiationThread;
use App\Models\User;
use App\Support\BusinessTime;
use App\Support\Negotiation\CanonicalJson;
use App\Support\Negotiation\NegotiationFeatures;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;
use RuntimeException;

/**
 * Append-only HMAC-chained negotiation audit recorder.
 */
class NegotiationAuditRecorder
{
    private const ALLOWED_SIDES = ['BUYER', 'SUPPLIER', 'SYSTEM'];

    /**
     * @param  array<string, mixed>  $payload
     */
    public function record(
        NegotiationThread $thread,
        string $event,
        ?User $actor,
        AuditContext $context,
        array $payload = [],
        ?int $offerVersion = null,
        ?string $idempotencyKey = null,
        ?string $requestFingerprint = null,
        ?string $actorSide = null,
        ?string $actorRole = null,
    ): NegotiationAuditEvent {
        if (! NegotiationFeatures::hasValidAuditConfiguration()) {
            throw new RuntimeException('Negotiation audit HMAC key and key ID must be configured.');
        }

        $key = NegotiationFeatures::auditKey();
        $keyId = NegotiationFeatures::auditKeyId();
        $resolvedSide = $this->resolveActorSide($actor, $actorSide);
        $resolvedRole = $actor !== null
            ? Str::limit((string) ($actorRole ?? $actor->role), 20, '')
            : null;
        $resolvedActorName = $actor !== null
            ? Str::limit(mb_scrub((string) $actor->name, 'UTF-8'), 255, '')
            : null;

        return DB::transaction(function () use (
            $thread,
            $event,
            $actor,
            $resolvedActorName,
            $resolvedSide,
            $resolvedRole,
            $context,
            $payload,
            $offerVersion,
            $idempotencyKey,
            $requestFingerprint,
            $key,
            $keyId,
        ): NegotiationAuditEvent {
            $lockedThread = NegotiationThread::query()
                ->whereKey($thread->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            $seq = (int) $lockedThread->audit_seq + 1;
            $prevHash = $lockedThread->audit_head_hash;
            $occurredAt = BusinessTime::toStorage(BusinessTime::now())->startOfSecond();

            $canonicalInput = self::canonicalEventInput([
                'thread_id' => (int) $lockedThread->getKey(),
                'seq' => $seq,
                'event' => $event,
                'offer_version' => $offerVersion,
                'actor_id' => $actor?->getKey() !== null ? (int) $actor->getKey() : null,
                'actor_name' => $resolvedActorName,
                'actor_side' => $resolvedSide,
                'actor_role' => $resolvedRole,
                'session_ref' => $context->sessionRef,
                'device_hash' => $context->deviceHash,
                'ip_address' => $context->ipAddress,
                'user_agent' => $context->userAgent,
                'idempotency_key' => $idempotencyKey,
                'request_fingerprint' => $requestFingerprint,
                'payload' => $payload,
                'occurred_at' => $occurredAt->setTimezone('UTC')->format('Y-m-d\TH:i:s\Z'),
                'prev_hash' => $prevHash,
            ]);

            $eventHash = hash_hmac('sha256', CanonicalJson::encode($canonicalInput), $key);

            $auditEvent = NegotiationAuditEvent::query()->create([
                'negotiation_thread_id' => (int) $lockedThread->getKey(),
                'seq' => $seq,
                'event' => Str::limit($event, 40, ''),
                'offer_version' => $offerVersion,
                'actor_id' => $actor?->getKey() !== null ? (int) $actor->getKey() : null,
                'actor_name' => $resolvedActorName,
                'actor_side' => $resolvedSide,
                'actor_role' => $resolvedRole,
                'session_ref' => $context->sessionRef,
                'device_hash' => $context->deviceHash,
                'ip_address' => $context->ipAddress,
                'user_agent' => $context->userAgent,
                'idempotency_key' => $idempotencyKey,
                'request_fingerprint' => $requestFingerprint,
                'payload' => $payload,
                'prev_hash' => $prevHash,
                'event_hash' => $eventHash,
                'hash_key_id' => $keyId,
                'occurred_at' => $occurredAt,
            ]);

            $lockedThread->forceFill([
                'audit_seq' => $seq,
                'audit_head_hash' => $eventHash,
            ])->save();

            if ($thread !== $lockedThread) {
                $thread->forceFill([
                    'audit_seq' => $seq,
                    'audit_head_hash' => $eventHash,
                ])->syncOriginalAttribute('audit_seq')->syncOriginalAttribute('audit_head_hash');
            }

            return $auditEvent;
        }, 3);
    }

    /**
     * Build the exact canonical structure hashed into `event_hash`.
     * Used by both recording and verification so database JSON column
     * formatting differences (MySQL vs MariaDB) never affect hashes.
     *
     * @param  array<string, mixed>  $attributes
     * @return array<string, mixed>
     */
    public static function canonicalEventInput(array $attributes): array
    {
        return [
            'thread_id' => (int) $attributes['thread_id'],
            'seq' => (int) $attributes['seq'],
            'event' => (string) $attributes['event'],
            'offer_version' => $attributes['offer_version'] !== null ? (int) $attributes['offer_version'] : null,
            'actor_id' => $attributes['actor_id'] !== null ? (int) $attributes['actor_id'] : null,
            'actor_name' => $attributes['actor_name'] !== null ? (string) $attributes['actor_name'] : null,
            'actor_side' => (string) $attributes['actor_side'],
            'actor_role' => $attributes['actor_role'] !== null ? (string) $attributes['actor_role'] : null,
            'session_ref' => $attributes['session_ref'] !== null ? (string) $attributes['session_ref'] : null,
            'device_hash' => $attributes['device_hash'] !== null ? (string) $attributes['device_hash'] : null,
            'ip_address' => $attributes['ip_address'] !== null ? (string) $attributes['ip_address'] : null,
            'user_agent' => $attributes['user_agent'] !== null ? (string) $attributes['user_agent'] : null,
            'idempotency_key' => $attributes['idempotency_key'] !== null ? (string) $attributes['idempotency_key'] : null,
            'request_fingerprint' => $attributes['request_fingerprint'] !== null ? (string) $attributes['request_fingerprint'] : null,
            'payload' => $attributes['payload'],
            'occurred_at' => (string) $attributes['occurred_at'],
            'prev_hash' => $attributes['prev_hash'] !== null ? (string) $attributes['prev_hash'] : null,
        ];
    }

    private function resolveActorSide(?User $actor, ?string $actorSide): string
    {
        if ($actor === null) {
            return 'SYSTEM';
        }

        $side = $actorSide ?? ($actor->role === 'supplier' ? 'SUPPLIER' : 'BUYER');
        if (! in_array($side, self::ALLOWED_SIDES, true)) {
            throw new InvalidArgumentException("Invalid negotiation audit actor side [{$side}].");
        }

        return $side;
    }
}

