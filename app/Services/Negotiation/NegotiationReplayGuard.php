<?php

namespace App\Services\Negotiation;

use App\Exceptions\Negotiation\IdempotencyConflictException;
use App\Models\NegotiationAuditEvent;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;

/**
 * Looks up actor-scoped idempotency keys inside a binding action transaction
 * and turns conflicting payloads or duplicate-key races into clean outcomes.
 */
class NegotiationReplayGuard
{
    /**
     * Callers run inside a transaction before changing thread/quotation state.
     */
    public function find(int $actorId, string $idempotencyKey, string $requestFingerprint): ?NegotiationAuditEvent
    {
        $normalizedKey = strtolower(trim($idempotencyKey));
        if ($normalizedKey === '') {
            return null;
        }

        $existing = NegotiationAuditEvent::query()
            ->where('actor_id', $actorId)
            ->where('idempotency_key', $normalizedKey)
            ->lockForUpdate()
            ->first();

        if ($existing === null) {
            return null;
        }

        if (! hash_equals((string) $existing->request_fingerprint, $requestFingerprint)) {
            throw new IdempotencyConflictException(__('negotiation.errors.idempotency_key_reused'));
        }

        return $existing;
    }

    public function resolveUniqueViolation(
        QueryException $exception,
        int $actorId,
        string $idempotencyKey,
        string $requestFingerprint,
    ): NegotiationAuditEvent {
        if (! $this->isDuplicateKeyViolation($exception)) {
            throw $exception;
        }

        $normalizedKey = strtolower(trim($idempotencyKey));
        $existing = NegotiationAuditEvent::query()
            ->where('actor_id', $actorId)
            ->where('idempotency_key', $normalizedKey)
            ->lockForUpdate()
            ->first();

        if ($existing === null) {
            throw $exception;
        }

        if (! hash_equals((string) $existing->request_fingerprint, $requestFingerprint)) {
            throw new IdempotencyConflictException(__('negotiation.errors.idempotency_key_reused'));
        }

        return $existing;
    }

    private function isDuplicateKeyViolation(QueryException $exception): bool
    {
        if ($exception instanceof UniqueConstraintViolationException) {
            return true;
        }

        $sqlState = (string) ($exception->errorInfo[0] ?? $exception->getCode());
        $driverCode = (int) ($exception->errorInfo[1] ?? 0);

        return $sqlState === '23000' && $driverCode === 1062;
    }
}

