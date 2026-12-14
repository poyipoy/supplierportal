<?php

namespace App\Support\Queue;

use Illuminate\Database\Connection;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use InvalidArgumentException;

/**
 * Read access to failed_jobs (the dead letter queue) and to the pending jobs
 * table, shared by dlq:inspect and dlq:replay. Never unserializes payloads.
 */
final class DeadLetterStore
{
    private ?bool $hasMetadata = null;

    public function connection(): Connection
    {
        return DB::connection(config('queue.failed.database'));
    }

    public function table(): Builder
    {
        return $this->connection()->table((string) config('queue.failed.table', 'failed_jobs'));
    }

    /** Whether the DLQ metadata migration (2026_12_14_000001) is applied. */
    public function hasMetadata(): bool
    {
        return $this->hasMetadata ??= Schema::connection($this->connection()->getName())
            ->hasColumn((string) config('queue.failed.table', 'failed_jobs'), 'failure_kind');
    }

    /**
     * @param  array{queue?: ?string, class?: ?string, kind?: ?string, since?: ?string}  $filters
     */
    public function filtered(array $filters): Builder
    {
        $query = $this->table();

        if (($filters['queue'] ?? null) !== null) {
            $query->where('queue', $filters['queue']);
        }
        if (($filters['since'] ?? null) !== null) {
            $query->where('failed_at', '>=', self::since($filters['since']));
        }
        if (($filters['class'] ?? null) !== null) {
            $this->hasMetadata()
                ? $query->where('job_class', 'like', '%'.addcslashes($filters['class'], '%_\\').'%')
                : $query->where('payload', 'like', '%'.addcslashes($filters['class'], '%_\\').'%');
        }
        if (($filters['kind'] ?? null) !== null) {
            if (FailureKind::tryFrom($filters['kind']) === null) {
                throw new InvalidArgumentException('Unknown failure kind: '.$filters['kind']);
            }
            if (! $this->hasMetadata()) {
                throw new InvalidArgumentException('--kind needs the failed_jobs metadata migration.');
            }
            $query->where('failure_kind', $filters['kind']);
        }

        return $query;
    }

    /**
     * "24h", "7d", "90m" or an ISO date/time; returned in UTC storage time.
     */
    public static function since(string $value): Carbon
    {
        if (preg_match('/^(\d+)([mhd])$/', trim($value), $match) === 1) {
            $amount = (int) $match[1];

            return match ($match[2]) {
                'm' => Carbon::now()->subMinutes($amount),
                'h' => Carbon::now()->subHours($amount),
                'd' => Carbon::now()->subDays($amount),
            };
        }

        return Carbon::parse($value)->utc();
    }

    /**
     * Per queue: ready jobs, age of the oldest ready job, and reservations
     * older than retry_after (a worker died or hung while holding them).
     *
     * @return list<array{queue: string, pending: int, oldest_pending_age_seconds: int|null, stale_reservations: int}>
     */
    public function pendingSummary(): array
    {
        $config = (array) config('queue.connections.database', []);
        $table = (string) ($config['table'] ?? 'jobs');
        $retryAfter = (int) ($config['retry_after'] ?? 90);
        $now = Carbon::now()->getTimestamp();

        $rows = DB::connection($config['connection'] ?? null)->table($table)
            ->selectRaw('queue')
            ->selectRaw('SUM(CASE WHEN reserved_at IS NULL AND available_at <= ? THEN 1 ELSE 0 END) AS pending', [$now])
            ->selectRaw('MIN(CASE WHEN reserved_at IS NULL AND available_at <= ? THEN available_at END) AS oldest_available', [$now])
            ->selectRaw('SUM(CASE WHEN reserved_at IS NOT NULL AND reserved_at <= ? THEN 1 ELSE 0 END) AS stale', [$now - $retryAfter])
            ->groupBy('queue')
            ->orderBy('queue')
            ->get();

        return $rows->map(fn ($row): array => [
            'queue' => (string) $row->queue,
            'pending' => (int) $row->pending,
            'oldest_pending_age_seconds' => $row->oldest_available !== null ? max(0, $now - (int) $row->oldest_available) : null,
            'stale_reservations' => (int) $row->stale,
        ])->values()->all();
    }

    /**
     * @return array<string, mixed>
     */
    public static function payloadOf(object $row): array
    {
        $payload = json_decode((string) ($row->payload ?? ''), true);

        return is_array($payload) ? $payload : [];
    }

    public static function jobClassOf(object $row): string
    {
        return (string) (($row->job_class ?? null) ?: (self::payloadOf($row)['displayName'] ?? ''));
    }
}
