<?php

namespace App\Services\Negotiation;

use App\Models\NegotiationAuditEvent;
use App\Models\NegotiationOfferVersion;
use App\Models\NegotiationThread;
use App\Support\Negotiation\CanonicalJson;
use App\Support\Negotiation\CanonicalOfferPayload;
use App\Support\Negotiation\NegotiationFeatures;
use Throwable;

/**
 * Verifies every negotiation thread's offer version content hashes and its
 * append-only HMAC audit event chain directly from persisted database columns.
 */
class NegotiationAuditVerifier
{
    public const STATUS_VALID = 'valid';

    public const STATUS_UNAUDITED = 'unaudited';

    public const STATUS_BROKEN = 'broken';

    /**
     * @return array{
     *     checked_count: int,
     *     valid_count: int,
     *     unaudited_count: int,
     *     failed_count: int,
     *     threads: list<array{
     *         thread_id: int,
     *         thread_hash: string,
     *         status: string,
     *         audit_seq: int,
     *         versions_checked: int,
     *         first_broken_seq: ?int,
     *         broken_offer_version: ?int,
     *         reason: ?string
     *     }>
     * }
     */
    public function verifyAll(?NegotiationThread $onlyThread = null): array
    {
        $results = [];
        $validCount = 0;
        $unauditedCount = 0;
        $failedCount = 0;
        $keyRing = NegotiationFeatures::auditKeyRing();

        $query = NegotiationThread::query()->orderBy('id');
        if ($onlyThread !== null) {
            $query->whereKey($onlyThread->getKey());
        }

        $query->chunkById(100, function ($threads) use (&$results, &$validCount, &$unauditedCount, &$failedCount, $keyRing): void {
            foreach ($threads as $thread) {
                $verdict = $this->verifyThread($thread, $keyRing);
                $results[] = $verdict;

                match ($verdict['status']) {
                    self::STATUS_VALID => $validCount++,
                    self::STATUS_UNAUDITED => $unauditedCount++,
                    default => $failedCount++,
                };
            }
        });

        return [
            'checked_count' => count($results),
            'valid_count' => $validCount,
            'unaudited_count' => $unauditedCount,
            'failed_count' => $failedCount,
            'threads' => $results,
        ];
    }

    /**
     * @param  array<string, string>  $keyRing
     * @return array{
     *     thread_id: int,
     *     thread_hash: string,
     *     status: string,
     *     audit_seq: int,
     *     versions_checked: int,
     *     first_broken_seq: ?int,
     *     broken_offer_version: ?int,
     *     reason: ?string
     * }
     */
    public function verifyThread(NegotiationThread $thread, array $keyRing = []): array
    {
        if ($keyRing === []) {
            $keyRing = NegotiationFeatures::auditKeyRing();
        }

        $versions = NegotiationOfferVersion::query()
            ->where('negotiation_thread_id', $thread->id)
            ->with('lines')
            ->orderBy('offer_version')
            ->get()
            ->keyBy('offer_version');

        foreach ($versions as $version) {
            $expectedContentHash = CanonicalOfferPayload::forVersion($version);
            if (! hash_equals((string) $version->content_hash, $expectedContentHash)) {
                return $this->verdict(
                    thread: $thread,
                    status: self::STATUS_BROKEN,
                    versionsChecked: $versions->count(),
                    firstBrokenSeq: null,
                    brokenOfferVersion: (int) $version->offer_version,
                    reason: 'content_hash_mismatch',
                );
            }
        }

        $events = NegotiationAuditEvent::query()
            ->where('negotiation_thread_id', $thread->id)
            ->orderBy('seq')
            ->orderBy('id')
            ->get();

        $declaredSeq = (int) $thread->audit_seq;
        if ($declaredSeq === 0) {
            if ($events->isEmpty() && $thread->audit_head_hash === null) {
                return $this->verdict(
                    thread: $thread,
                    status: self::STATUS_UNAUDITED,
                    versionsChecked: $versions->count(),
                );
            }

            $firstSeq = $events->isNotEmpty() ? (int) $events->first()->seq : 1;

            return $this->verdict(
                thread: $thread,
                status: self::STATUS_BROKEN,
                versionsChecked: $versions->count(),
                firstBrokenSeq: $firstSeq,
                reason: 'audit_head_mismatch',
            );
        }

        $expectedSeq = 1;
        $expectedPrevHash = null;

        foreach ($events as $event) {
            if ((int) $event->seq !== $expectedSeq) {
                return $this->verdict(
                    thread: $thread,
                    status: self::STATUS_BROKEN,
                    versionsChecked: $versions->count(),
                    firstBrokenSeq: $expectedSeq,
                    reason: 'sequence_gap_or_order_mismatch',
                );
            }

            if ($event->prev_hash !== $expectedPrevHash) {
                return $this->verdict(
                    thread: $thread,
                    status: self::STATUS_BROKEN,
                    versionsChecked: $versions->count(),
                    firstBrokenSeq: $expectedSeq,
                    reason: 'prev_hash_mismatch',
                );
            }

            $keyId = (string) $event->hash_key_id;
            $hmacKey = $keyRing[$keyId] ?? '';
            if ($hmacKey === '') {
                return $this->verdict(
                    thread: $thread,
                    status: self::STATUS_BROKEN,
                    versionsChecked: $versions->count(),
                    firstBrokenSeq: $expectedSeq,
                    reason: 'missing_audit_key',
                );
            }

            try {
                $canonical = CanonicalJson::encode(NegotiationAuditRecorder::canonicalEventInput([
                    'thread_id' => (int) $event->negotiation_thread_id,
                    'seq' => (int) $event->seq,
                    'event' => (string) $event->event,
                    'offer_version' => $event->offer_version,
                    'actor_id' => $event->actor_id,
                    'actor_name' => $event->actor_name,
                    'actor_side' => (string) $event->actor_side,
                    'actor_role' => $event->actor_role,
                    'session_ref' => $event->session_ref,
                    'device_hash' => $event->device_hash,
                    'ip_address' => $event->ip_address,
                    'user_agent' => $event->user_agent,
                    'idempotency_key' => $event->idempotency_key,
                    'request_fingerprint' => $event->request_fingerprint,
                    'payload' => $event->payload,
                    'occurred_at' => $event->occurred_at->setTimezone('UTC')->format('Y-m-d\TH:i:s\Z'),
                    'prev_hash' => $event->prev_hash,
                ]));
            } catch (Throwable) {
                return $this->verdict(
                    thread: $thread,
                    status: self::STATUS_BROKEN,
                    versionsChecked: $versions->count(),
                    firstBrokenSeq: $expectedSeq,
                    reason: 'canonical_encoding_failed',
                );
            }

            $expectedHash = hash_hmac('sha256', $canonical, $hmacKey);
            if (! hash_equals((string) $event->event_hash, $expectedHash)) {
                return $this->verdict(
                    thread: $thread,
                    status: self::STATUS_BROKEN,
                    versionsChecked: $versions->count(),
                    firstBrokenSeq: $expectedSeq,
                    reason: 'event_hash_mismatch',
                );
            }

            $recorded = $event->payload ?? [];
            if (array_key_exists('content_hash', $recorded)) {
                $version = $versions->get($event->offer_version);
                if ($version === null || ! $this->matchesOfferPayload($version, $recorded)) {
                    return $this->verdict(
                        thread: $thread,
                        status: self::STATUS_BROKEN,
                        versionsChecked: $versions->count(),
                        firstBrokenSeq: $expectedSeq,
                        brokenOfferVersion: $event->offer_version,
                        reason: 'audit_offer_mismatch',
                    );
                }
            }

            $expectedPrevHash = (string) $event->event_hash;
            $expectedSeq++;
        }

        if (($expectedSeq - 1) !== $declaredSeq || $expectedPrevHash !== $thread->audit_head_hash) {
            return $this->verdict(
                thread: $thread,
                status: self::STATUS_BROKEN,
                versionsChecked: $versions->count(),
                firstBrokenSeq: $expectedSeq <= $declaredSeq ? $expectedSeq : $declaredSeq,
                reason: 'tail_seq_or_head_mismatch',
            );
        }

        return $this->verdict(
            thread: $thread,
            status: self::STATUS_VALID,
            versionsChecked: $versions->count(),
        );
    }

    private function matchesOfferPayload(NegotiationOfferVersion $version, array $recorded): bool
    {
        foreach ($version->auditPayload() as $field => $value) {
            if (array_key_exists($field, $recorded) && $recorded[$field] !== $value) {
                return false;
            }
        }

        return true;
    }

    /**
     * @return array{
     *     thread_id: int,
     *     thread_hash: string,
     *     status: string,
     *     audit_seq: int,
     *     versions_checked: int,
     *     first_broken_seq: ?int,
     *     broken_offer_version: ?int,
     *     reason: ?string
     * }
     */
    private function verdict(
        NegotiationThread $thread,
        string $status,
        int $versionsChecked,
        ?int $firstBrokenSeq = null,
        ?int $brokenOfferVersion = null,
        ?string $reason = null,
    ): array {
        return [
            'thread_id' => (int) $thread->id,
            'thread_hash' => (string) $thread->getRouteKey(),
            'status' => $status,
            'audit_seq' => (int) $thread->audit_seq,
            'versions_checked' => $versionsChecked,
            'first_broken_seq' => $firstBrokenSeq,
            'broken_offer_version' => $brokenOfferVersion,
            'reason' => $reason,
        ];
    }
}
