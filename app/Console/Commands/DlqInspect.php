<?php

namespace App\Console\Commands;

use App\Support\BusinessTime;
use App\Support\Queue\DeadLetterStore;
use App\Support\Queue\FailureKind;
use App\Support\Queue\QueuePayloadMeta;
use App\Support\Queue\ReplayPolicy;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;

/**
 * Read-only view of the dead letter queue (failed_jobs) and queue health.
 * It never unserializes a payload and never changes a row.
 */
class DlqInspect extends Command
{
    protected $signature = 'dlq:inspect
        {uuid? : Show one failed job in detail}
        {--queue= : Only this queue}
        {--class= : Job class (substring)}
        {--kind= : transient|permanent|timeout|cancelled|exhausted}
        {--since= : Window such as 24h, 7d or an ISO date}
        {--limit=50 : Maximum rows to list}
        {--stats : Counts by kind, class and fingerprint, plus pending queue depth}
        {--health : Alert on the queue log channel when thresholds are crossed}
        {--full : With a uuid, print the whole exception trace}
        {--json : Machine-readable output}';

    protected $description = 'Inspect failed queue jobs (the dead letter queue) and queue health.';

    public function handle(DeadLetterStore $store, ReplayPolicy $policy): int
    {
        try {
            if ($this->option('health')) {
                return $this->health($store);
            }
            if ($this->argument('uuid') !== null) {
                return $this->show($store, $policy, (string) $this->argument('uuid'));
            }

            return $this->option('stats') ? $this->stats($store) : $this->listRows($store, $policy);
        } catch (InvalidArgumentException $exception) {
            $this->error($exception->getMessage());

            return self::INVALID;
        }
    }

    private function listRows(DeadLetterStore $store, ReplayPolicy $policy): int
    {
        $rows = $store->filtered($this->filters())
            ->orderByDesc('failed_at')->orderByDesc('id')
            ->limit(max(1, min(500, (int) $this->option('limit'))))
            ->get();

        $items = $rows->map(function (object $row) use ($policy): array {
            $meta = QueuePayloadMeta::read(DeadLetterStore::payloadOf($row));
            $verdict = $policy->evaluate($row);

            return [
                'uuid' => $row->uuid,
                'failed_at' => BusinessTime::format($row->failed_at, 'Y-m-d H:i:s', false),
                'queue' => $row->queue,
                'job_class' => class_basename(DeadLetterStore::jobClassOf($row)),
                'kind' => trim(($row->failure_kind ?? '?').'/'.($row->failure_reason ?? ''), '/'),
                'entity' => ($meta['entity_type'] ?? null) !== null ? $meta['entity_type'].':'.$meta['entity_id'] : '',
                'fingerprint' => substr((string) ($row->fingerprint ?? ''), 0, 12),
                'replayed' => ($row->replayed_at ?? null) !== null ? (string) ($row->replayed_as ?? 'yes') : '',
                'replay' => $verdict['action'].($verdict['action'] === ReplayPolicy::REFUSE ? ':'.$verdict['reason'] : ''),
            ];
        })->all();

        if ($this->option('json')) {
            $this->line((string) json_encode($items, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

            return self::SUCCESS;
        }

        if (! $store->hasMetadata()) {
            $this->warn('failed_jobs metadata columns are missing: kind/fingerprint are unavailable until the migration is applied.');
        }
        if ($items === []) {
            $this->info('No failed jobs match.');

            return self::SUCCESS;
        }

        $this->table(['uuid', 'failed at ('.BusinessTime::label().')', 'queue', 'job', 'kind/reason', 'entity', 'fingerprint', 'replayed as', 'replay'], $items);

        return self::SUCCESS;
    }

    private function show(DeadLetterStore $store, ReplayPolicy $policy, string $uuid): int
    {
        $row = $store->table()->where('uuid', $uuid)->first();
        if ($row === null) {
            $this->error('No failed job with that uuid.');

            return self::FAILURE;
        }

        $payload = DeadLetterStore::payloadOf($row);
        $trace = preg_split('/\R/', (string) $row->exception) ?: [];
        $details = [
            'uuid' => $row->uuid,
            'failed_at' => BusinessTime::format($row->failed_at, 'Y-m-d H:i:s'),
            'connection' => $row->connection,
            'queue' => $row->queue,
            'job_class' => DeadLetterStore::jobClassOf($row),
            'failure_kind' => $row->failure_kind ?? null,
            'failure_reason' => $row->failure_reason ?? null,
            'exception_class' => $row->exception_class ?? null,
            'fingerprint' => $row->fingerprint ?? null,
            'max_tries' => $payload['maxTries'] ?? null,
            'fail_on_timeout' => $payload['failOnTimeout'] ?? null,
            'adasi' => QueuePayloadMeta::read($payload),
            'replayed_at' => ($row->replayed_at ?? null) !== null ? BusinessTime::format($row->replayed_at, 'Y-m-d H:i:s') : null,
            'replayed_as' => $row->replayed_as ?? null,
            'replay_count' => (int) ($row->replay_count ?? 0),
            'replay_verdict' => $policy->evaluate($row),
            'exception' => $this->option('full') ? $trace : array_slice($trace, 0, 12),
        ];

        if ($this->option('json')) {
            $this->line((string) json_encode($details, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

            return self::SUCCESS;
        }

        foreach ($details as $key => $value) {
            if ($key === 'exception') {
                continue;
            }
            $this->line(sprintf('<info>%-16s</info> %s', $key, is_scalar($value) || $value === null ? (string) $value : json_encode($value, JSON_UNESCAPED_SLASHES)));
        }
        $this->newLine();
        $this->line('<comment>exception</comment>'.($this->option('full') ? '' : ' (first lines; --full for all)'));
        foreach ($details['exception'] as $line) {
            $this->line('  '.$line);
        }

        return self::SUCCESS;
    }

    private function stats(DeadLetterStore $store): int
    {
        $filters = $this->filters();
        $filters['since'] ??= '24h';
        $stats = [
            'window_since' => BusinessTime::format(DeadLetterStore::since($filters['since']), 'Y-m-d H:i:s'),
            'total' => $store->filtered($filters)->count(),
            'unreplayed' => $store->hasMetadata() ? $store->filtered($filters)->whereNull('replayed_at')->count() : null,
            'by_kind' => [],
            'by_class' => [],
            'top_fingerprints' => [],
            'pending' => $store->pendingSummary(),
        ];

        if ($store->hasMetadata()) {
            $stats['by_kind'] = $store->filtered($filters)->selectRaw('failure_kind, COUNT(*) AS total')
                ->groupBy('failure_kind')->orderByDesc('total')->pluck('total', 'failure_kind')->all();
            $stats['by_class'] = $store->filtered($filters)->selectRaw('job_class, COUNT(*) AS total')
                ->groupBy('job_class')->orderByDesc('total')->limit(20)->pluck('total', 'job_class')->all();
            // A poison pill shows up as one fingerprint repeated many times.
            $stats['top_fingerprints'] = $store->filtered($filters)
                ->where('failure_kind', '!=', FailureKind::Cancelled->value)
                ->selectRaw('fingerprint, MAX(exception_class) AS exception_class, MAX(job_class) AS job_class, COUNT(*) AS total')
                ->groupBy('fingerprint')->orderByDesc('total')->limit(10)->get()
                ->map(fn ($row) => ['fingerprint' => substr((string) $row->fingerprint, 0, 12), 'exception_class' => $row->exception_class, 'job_class' => $row->job_class, 'total' => (int) $row->total])
                ->all();
        }

        if ($this->option('json')) {
            $this->line((string) json_encode($stats, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

            return self::SUCCESS;
        }

        $this->info('Failed jobs since '.$stats['window_since'].': '.$stats['total'].($stats['unreplayed'] !== null ? ' ('.$stats['unreplayed'].' not replayed)' : ''));
        if ($stats['by_kind'] !== []) {
            $this->table(['kind', 'total'], collect($stats['by_kind'])->map(fn ($total, $kind) => [$kind ?: '?', $total])->values()->all());
            $this->table(['job class', 'total'], collect($stats['by_class'])->map(fn ($total, $class) => [$class ?: '?', $total])->values()->all());
            $this->table(['fingerprint', 'exception', 'job', 'total'], $stats['top_fingerprints']);
        }
        $this->table(['queue', 'pending', 'oldest pending (s)', 'stale reservations'], $stats['pending']);

        return self::SUCCESS;
    }

    private function health(DeadLetterStore $store): int
    {
        $thresholds = (array) config('queue.reliability.health', []);
        $maxAge = (int) ($thresholds['max_pending_age_seconds'] ?? 900);
        $maxFailed = (int) ($thresholds['max_failed_per_hour'] ?? 20);

        $alerts = [];
        foreach ($store->pendingSummary() as $queue) {
            if ($queue['oldest_pending_age_seconds'] !== null && $queue['oldest_pending_age_seconds'] > $maxAge) {
                $alerts[] = ['check' => 'pending_age', 'queue' => $queue['queue'], 'value' => $queue['oldest_pending_age_seconds'], 'threshold' => $maxAge];
            }
            if ($queue['stale_reservations'] > 0) {
                $alerts[] = ['check' => 'stale_reservations', 'queue' => $queue['queue'], 'value' => $queue['stale_reservations'], 'threshold' => 0];
            }
        }

        $recent = $store->table()->where('failed_at', '>=', Carbon::now()->subHour());
        if ($store->hasMetadata()) {
            $recent->where(fn ($query) => $query->whereNull('failure_kind')->orWhere('failure_kind', '!=', FailureKind::Cancelled->value));
        }
        $failedLastHour = $recent->count();
        if ($failedLastHour > $maxFailed) {
            $alerts[] = ['check' => 'failed_per_hour', 'queue' => null, 'value' => $failedLastHour, 'threshold' => $maxFailed];
        }

        foreach ($alerts as $alert) {
            Log::channel('queue')->error('queue.health_alert', $alert);
        }

        if ($this->option('json')) {
            $this->line((string) json_encode(['healthy' => $alerts === [], 'alerts' => $alerts], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
        } elseif ($alerts === []) {
            $this->info('Queue healthy.');
        } else {
            $this->table(['check', 'queue', 'value', 'threshold'], $alerts);
        }

        return $alerts === [] ? self::SUCCESS : self::FAILURE;
    }

    /**
     * @return array{queue: ?string, class: ?string, kind: ?string, since: ?string}
     */
    private function filters(): array
    {
        return [
            'queue' => $this->option('queue') ?: null,
            'class' => $this->option('class') ?: null,
            'kind' => $this->option('kind') ?: null,
            'since' => $this->option('since') ?: null,
        ];
    }
}
