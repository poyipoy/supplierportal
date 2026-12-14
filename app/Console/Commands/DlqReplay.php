<?php

namespace App\Console\Commands;

use App\Http\Controllers\ExportDownloadController;
use App\Models\ExportJob;
use App\Models\LocalProcurementImport;
use App\Models\User;
use App\Services\LocalInvoice\LocalProcurementImportService;
use App\Services\UserPreferenceService;
use App\Support\Export\ExportOptions;
use App\Support\ExportDispatcher;
use App\Support\Queue\DeadLetterStore;
use App\Support\Queue\FailureClassifier;
use App\Support\Queue\QueuePayloadMeta;
use App\Support\Queue\ReplayPolicy;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use RuntimeException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;

/**
 * Replays failed jobs safely. Dry run by default: it only prints what each
 * row would do (ReplayPolicy). With --execute, every row is handled in one
 * transaction on the failed-jobs connection:
 *
 *   1. lock the row (FOR UPDATE, replayed_at IS NULL): a second run or a
 *      concurrent operator cannot replay it again;
 *   2. re-evaluate the policy under that lock;
 *   3. act: raw re-push with a NEW uuid, or a domain replay for the owner;
 *   4. mark the row replayed (replayed_at, replayed_as, replay_count + 1).
 *
 * The raw push lands in the same database transaction as the mark, so it is
 * exactly-once (same reasoning as the atomic export handoff). Use this, not
 * queue:retry, which re-pushes the old uuid and skips every guard here.
 */
class DlqReplay extends Command
{
    protected $signature = 'dlq:replay
        {uuid?* : Failed job uuids to replay}
        {--class= : Job class (substring)}
        {--kind= : transient|permanent|timeout|exhausted}
        {--since= : Window such as 24h, 7d or an ISO date}
        {--limit=20 : Maximum rows per run}
        {--execute : Actually replay (default is a dry run)}
        {--reason= : Why (required with --execute; written to the queue log)}
        {--operator= : Who (required with --execute; written to the queue log)}
        {--force-raw : Allow a raw re-push of a job class the policy does not know}';

    protected $description = 'Replay failed queue jobs from the dead letter queue (dry run by default).';

    public function handle(DeadLetterStore $store, ReplayPolicy $policy): int
    {
        $uuids = array_values(array_filter((array) $this->argument('uuid')));
        $execute = (bool) $this->option('execute');

        if ($execute) {
            if (trim((string) $this->option('reason')) === '' || trim((string) $this->option('operator')) === '') {
                $this->error('--execute requires --reason and --operator.');

                return self::INVALID;
            }
            if ($uuids === [] && ! $this->option('class') && ! $this->option('kind')) {
                $this->error('--execute requires uuids or a --class/--kind filter.');

                return self::INVALID;
            }
        }
        if (! $store->hasMetadata()) {
            $this->error('The failed_jobs metadata migration is not applied; replay is unavailable.');

            return self::FAILURE;
        }

        try {
            $query = $store->filtered([
                'class' => $this->option('class') ?: null,
                'kind' => $this->option('kind') ?: null,
                'since' => $this->option('since') ?: null,
            ])->whereNull('replayed_at');
        } catch (InvalidArgumentException $exception) {
            $this->error($exception->getMessage());

            return self::INVALID;
        }
        if ($uuids !== []) {
            $query->whereIn('uuid', $uuids);
        }

        $rows = $query->orderBy('failed_at')->orderBy('id')
            ->limit(max(1, min(200, (int) $this->option('limit'))))
            ->get(['uuid']);

        if ($rows->isEmpty()) {
            $this->info('Nothing to replay.');

            return self::SUCCESS;
        }

        $results = [];
        foreach ($rows as $row) {
            $results[] = $execute
                ? $this->replay($store, $policy, (string) $row->uuid)
                : $this->preview($store, $policy, (string) $row->uuid);
        }

        $this->table(['uuid', 'job', 'action', 'result', 'detail'], $results);
        if (! $execute) {
            $this->comment('Dry run. Add --execute --reason="..." --operator="..." to replay.');
        }

        return collect($results)->contains(fn (array $result) => $result['result'] === 'error') ? self::FAILURE : self::SUCCESS;
    }

    /**
     * @return array{uuid: string, job: string, action: string, result: string, detail: string}
     */
    private function preview(DeadLetterStore $store, ReplayPolicy $policy, string $uuid): array
    {
        $row = $store->table()->where('uuid', $uuid)->first();
        if ($row === null) {
            return $this->result($uuid, null, ReplayPolicy::REFUSE, 'refused', 'missing');
        }
        $verdict = $policy->evaluate($row, (bool) $this->option('force-raw'));

        return $this->result($uuid, $row, $verdict['action'], $verdict['action'] === ReplayPolicy::REFUSE ? 'refused' : 'would_replay', $verdict['reason']);
    }

    /**
     * @return array{uuid: string, job: string, action: string, result: string, detail: string}
     */
    private function replay(DeadLetterStore $store, ReplayPolicy $policy, string $uuid): array
    {
        $outcome = null;

        try {
            $outcome = $store->connection()->transaction(function () use ($store, $policy, $uuid): array {
                $row = $store->table()->where('uuid', $uuid)->whereNull('replayed_at')->lockForUpdate()->first();
                if ($row === null) {
                    return [null, ReplayPolicy::REFUSE, 'refused', 'already_replayed'];
                }

                $verdict = $policy->evaluate($row, (bool) $this->option('force-raw'));
                if ($verdict['action'] === ReplayPolicy::REFUSE) {
                    return [$row, ReplayPolicy::REFUSE, 'refused', $verdict['reason']];
                }

                $covered = $this->alreadyReplayedEntity($store, $row);
                $replayedAs = $covered !== null
                    ? 'covered_by:'.$covered
                    : match ($verdict['action']) {
                        ReplayPolicy::RAW => $this->pushRaw($store, $row),
                        ReplayPolicy::EXPORT => $this->replayExport((int) $row->entity_id),
                        ReplayPolicy::IMPORT => $this->replayImport((int) $row->entity_id),
                    };

                $store->table()->where('uuid', $uuid)->update([
                    'replayed_at' => Carbon::now(),
                    'replayed_as' => mb_substr($replayedAs, 0, 64),
                    'replay_count' => (int) $row->replay_count + 1,
                ]);

                return [$row, $verdict['action'], $covered !== null ? 'covered' : 'replayed', $replayedAs];
            });
        } catch (ValidationException $exception) {
            // Live guards (row limit, concurrency cap, import admission) said no.
            return $this->skipped($uuid, 'skipped', implode(' ', $exception->validator->errors()->all()));
        } catch (AuthorizationException|HttpExceptionInterface $exception) {
            // A live policy or state guard refused (403/409/419): not an error, the record moved on.
            $status = $exception instanceof HttpExceptionInterface ? $exception->getStatusCode() : 403;
            if ($status >= 500) {
                return $this->skipped($uuid, 'error', $exception::class.': HTTP '.$status);
            }

            return $this->skipped($uuid, 'skipped', 'HTTP '.$status.($exception->getMessage() !== '' ? ': '.$exception->getMessage() : ''));
        } catch (Throwable $exception) {
            return $this->skipped($uuid, 'error', FailureClassifier::cause($exception)::class.': '.((new FailureClassifier)->safeMessage($exception) ?? 'see queue log'));
        }

        [$row, $action, $result, $detail] = $outcome;
        if ($result !== 'refused') {
            Log::channel('queue')->info('dlq.replayed', [
                'uuid' => $uuid,
                'job_class' => $row !== null ? DeadLetterStore::jobClassOf($row) : null,
                'action' => $action,
                'replayed_as' => $detail,
                'operator' => (string) $this->option('operator'),
                'reason' => Str::limit((string) $this->option('reason'), 500, ''),
            ]);
        }

        return $this->result($uuid, $row, $action, $result, $detail);
    }

    /**
     * Another failed row of the same record was already replayed after this
     * row failed: replaying again would run the same work twice.
     */
    private function alreadyReplayedEntity(DeadLetterStore $store, object $row): ?string
    {
        if (($row->entity_type ?? null) === null || ($row->entity_id ?? null) === null) {
            return null;
        }

        $other = $store->table()
            ->where('entity_type', $row->entity_type)
            ->where('entity_id', $row->entity_id)
            ->where('uuid', '!=', $row->uuid)
            ->whereNotNull('replayed_at')
            ->where('replayed_at', '>=', $row->failed_at)
            ->orderByDesc('replayed_at')
            ->value('replayed_as');

        return $other !== null ? (string) $other : null;
    }

    private function pushRaw(DeadLetterStore $store, object $row): string
    {
        $queueConnection = (string) $row->connection;
        $queueDatabase = config("queue.connections.{$queueConnection}.driver") === 'database'
            ? (config("queue.connections.{$queueConnection}.connection") ?: config('database.default'))
            : null;
        $failedDatabase = config('queue.failed.database') ?: config('database.default');

        // Exactly-once needs the push and the replayed mark in one transaction.
        if ($queueDatabase === null || $queueDatabase !== $failedDatabase || $store->connection()->getName() !== $queueDatabase) {
            throw new RuntimeException('Raw replay requires the database queue on the failed-jobs connection.');
        }

        $payload = DeadLetterStore::payloadOf($row);
        $newUuid = (string) Str::uuid();
        $payload['uuid'] = $newUuid;
        unset($payload['attempts']);
        $payload[QueuePayloadMeta::KEY] = array_merge(QueuePayloadMeta::read($payload), [
            'replay_of' => (string) $row->uuid,
            'replayed_at' => Carbon::now()->getTimestamp(),
        ]);

        Queue::connection($queueConnection)->pushRaw(
            (string) json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
            (string) $row->queue,
        );

        return 'job:'.$newUuid;
    }

    private function replayExport(int $exportJobId): string
    {
        $record = ExportJob::query()->findOrFail($exportJobId);
        $owner = User::query()->find($record->user_id);
        if (! $owner instanceof User || ! $owner->isAuthenticationEligible()) {
            throw ValidationException::withMessages(['owner' => 'The export owner is no longer an active user.']);
        }
        // The same access rules as a rerun from the export center: the Local/Import
        // split, and EnforceSupplierDomain (a supplier needs the import scope for exports.*).
        if (! ExportDownloadController::domainAllows($owner, (string) $record->export_class)
            || ($owner->isSupplier() && ! $owner->hasSupplierScope('import'))) {
            throw ValidationException::withMessages(['owner' => 'The export owner may no longer access this export.']);
        }

        $options = $record->export_options !== null ? ExportOptions::fromArray($record->export_options) : null;

        $previousLocale = app()->getLocale();
        try {
            // The export renders in its owner's language, as a live request would.
            app()->setLocale(UserPreferenceService::normalizeLocale(app(UserPreferenceService::class)->for($owner)['locale'] ?? 'en'));
            $replay = ExportDispatcher::dispatchAs(
                $owner,
                (string) $record->label,
                (string) $record->export_class,
                (array) $record->export_args,
                (string) $record->file_name,
                $options,
            );
        } finally {
            app()->setLocale($previousLocale);
        }

        return 'export_job:'.$replay->getKey();
    }

    private function replayImport(int $importId): string
    {
        $import = LocalProcurementImport::query()->findOrFail($importId);
        $owner = User::query()->find($import->user_id);
        if (! $owner instanceof User || ! $owner->isAuthenticationEligible()) {
            throw ValidationException::withMessages(['owner' => 'The import owner is no longer an active user.']);
        }

        // Re-preview only, as the owner. Confirming stays the owner's decision.
        $revalidated = app(LocalProcurementImportService::class)->revalidate($owner, $import, (int) $import->attempt);

        return 'import:'.$revalidated->getKey().':attempt:'.$revalidated->attempt;
    }

    /**
     * @return array{uuid: string, job: string, action: string, result: string, detail: string}
     */
    private function skipped(string $uuid, string $result, string $detail): array
    {
        Log::channel('queue')->warning('dlq.replay_skipped', [
            'uuid' => $uuid,
            'result' => $result,
            'detail' => Str::limit($detail, 300, ''),
            'operator' => (string) $this->option('operator'),
        ]);

        return ['uuid' => $uuid, 'job' => '', 'action' => '', 'result' => $result, 'detail' => Str::limit($detail, 120)];
    }

    /**
     * @return array{uuid: string, job: string, action: string, result: string, detail: string}
     */
    private function result(string $uuid, ?object $row, string $action, string $result, string $detail): array
    {
        return [
            'uuid' => $uuid,
            'job' => $row !== null ? class_basename(DeadLetterStore::jobClassOf($row)) : '',
            'action' => $action,
            'result' => $result,
            'detail' => $detail,
        ];
    }
}
