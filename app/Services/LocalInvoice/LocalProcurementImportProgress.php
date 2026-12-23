<?php

namespace App\Services\LocalInvoice;

use App\Models\LocalProcurementImport;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/** Advisory worker telemetry. Only the committed database status proves success. */
final class LocalProcurementImportProgress
{
    private function key(LocalProcurementImport $import): string
    {
        return 'local-import-progress:'.$import->id.':'.$import->owner_job_key;
    }

    public function write(LocalProcurementImport $import, string $phase, int $current, int $total, string $execution, bool $onlyIfMissing = false): void
    {
        try {
            $store = Cache::store('file');
            // The phase start gives the rate behind the remaining-time estimate.
            $previous = $onlyIfMissing ? null : $store->get($this->key($import));
            $phaseStarted = is_array($previous) && ($previous['phase'] ?? null) === $phase && ($previous['execution'] ?? null) === $execution
                && ($previous['attempt'] ?? null) === (int) $import->attempt ? ($previous['phase_started_at'] ?? null) : null;
            $value = ['owner' => $import->owner_job_key, 'attempt' => (int) $import->attempt,
                'execution' => $execution, 'phase' => $phase, 'current' => $current,
                'total' => $total, 'updated_at' => now()->toIso8601String(), 'phase_started_at' => $phaseStarted ?? now()->toIso8601String()];
            $stored = $onlyIfMissing
                ? $store->add($this->key($import), $value, 3600)
                : $store->put($this->key($import), $value, 3600);
            if (! $stored && ! $onlyIfMissing) {
                $this->warn('Import progress could not be published.', $import->id);
            }
        } catch (\Throwable $exception) {
            // Progress must never change the outcome of the financial transaction.
            $this->warn('Import progress storage is unavailable.', $import->id);
        }
    }

    public function forget(LocalProcurementImport $import): void
    {
        try {
            Cache::store('file')->forget($this->key($import));
        } catch (\Throwable $exception) {
            $this->warn('Import progress cleanup is unavailable.', $import->id);
        }
    }

    private function warn(string $message, int $importId): void
    {
        try {
            Log::warning($message, ['import_id' => $importId]);
        } catch (\Throwable $exception) {
            // Diagnostic storage is advisory too, including when the disk is full.
        }
    }

    public function read(LocalProcurementImport $import, ?string $status = null): array
    {
        $status ??= $import->status;
        $phase = $status;
        $current = (int) $import->processed_rows;
        $total = null;
        $execution = null;
        $updated = $import->updated_at?->toIso8601String();
        $mode = in_array($status, ['QUEUED', 'READING', 'VALIDATING', 'IMPORTING'], true) ? 'indeterminate' : 'none';
        $stale = false;
        $rate = null;
        $eta = null;
        if (in_array($status, ['READING', 'VALIDATING'], true)) {
            // Preview stages: rows read, or rows consolidated out of the rows read.
            $snapshot = $this->snapshot($import, [$status]);
            if ($snapshot !== null) {
                $current = max(0, (int) $snapshot['current']);
                $total = (int) $snapshot['total'] > 0 ? (int) $snapshot['total'] : null;
                $execution = $snapshot['execution'];
                $updated = $snapshot['updated_at'];
                $stale = CarbonImmutable::parse($updated)->lt(now()->subSeconds(60));
                [$rate, $eta] = $this->estimate($snapshot, $current, $total);
                // The row total while reading is an estimate from the file, so the bar stays indeterminate.
                if ($status === 'VALIDATING' && $total !== null && $current < $total) {
                    $mode = 'determinate';
                }
            }
        } elseif ($status === 'IMPORTING') {
            $phase = 'AWAITING_PROGRESS';
            try {
                $snapshot = Cache::store('file')->get($this->key($import));
                if (is_array($snapshot) && ($snapshot['owner'] ?? null) === $import->owner_job_key
                    && ($snapshot['attempt'] ?? null) === (int) $import->attempt
                    && in_array($snapshot['phase'] ?? null, ['WAITING_SAVE', 'PREPARING', 'SAVING', 'FINALIZING', 'RETRYING'], true)) {
                    $phase = $snapshot['phase'];
                    $current = max(0, (int) $snapshot['current']);
                    $total = max(0, (int) $snapshot['total']);
                    $execution = $snapshot['execution'];
                    $updated = $snapshot['updated_at'];
                    $stale = CarbonImmutable::parse($updated)->lt(now()->subSeconds(60));
                    if ($phase === 'SAVING' && $total > 0 && $current < $total) {
                        $mode = 'determinate';
                        [$rate, $eta] = $this->estimate($snapshot, $current, $total);
                    }
                }
            } catch (\Throwable $exception) {
                // Missing telemetry is unknown progress, never an import failure.
            }
        } elseif ($status === 'COMPLETED') {
            $current = (int) (($import->summary['newPo'] ?? 0) + ($import->summary['existingPo'] ?? 0)
                + ($import->summary['newGr'] ?? 0) + ($import->summary['existingGr'] ?? 0));
            $total = $current;
            $mode = 'determinate';
        }

        return ['phase' => $phase, 'mode' => $mode, 'current' => $current, 'total' => $total,
            'percent' => $status === 'COMPLETED' ? 100 : ($mode === 'determinate' ? min(99, intdiv($current * 100, max(1, $total))) : null),
            'execution' => $execution, 'updated_at' => $updated, 'stale' => $stale,
            'rate_per_second' => $rate, 'eta_seconds' => $stale ? null : $eta];
    }

    /**
     * Place in the imports queue, counting work that entered the queue earlier and has not
     * finished, the running stage included. Null when the import is not waiting.
     */
    public function queuePosition(LocalProcurementImport $import, string $status, ?string $phase): ?int
    {
        $waiting = $status === 'QUEUED' || ($status === 'IMPORTING' && in_array($phase, ['WAITING_SAVE', 'AWAITING_PROGRESS'], true));
        if (! $waiting || $import->queued_at === null) {
            return null;
        }
        $queuedAt = $import->queued_at;

        return LocalProcurementImport::whereIn('status', LocalProcurementImport::QUEUE_WORK)->whereIn('kind', LocalProcurementImport::KINDS)
            ->where('id', '!=', $import->id)
            ->where(fn ($q) => $q->where('queued_at', '<', $queuedAt)->orWhere(fn ($same) => $same->where('queued_at', $queuedAt)->where('id', '<', $import->id)))
            ->where(fn ($q) => $q->where('status', '!=', 'QUEUED')->orWhere('expires_at', '>', now()))
            ->count() + 1;
    }

    private function snapshot(LocalProcurementImport $import, array $phases): ?array
    {
        try {
            $snapshot = Cache::store('file')->get($this->key($import));
        } catch (\Throwable) {
            return null;
        }

        return is_array($snapshot) && ($snapshot['owner'] ?? null) === $import->owner_job_key
            && ($snapshot['attempt'] ?? null) === (int) $import->attempt
            && in_array($snapshot['phase'] ?? null, $phases, true) ? $snapshot : null;
    }

    /** @return array{?int, ?int} rows per second and seconds left, from the work done since the phase started */
    private function estimate(array $snapshot, int $current, ?int $total): array
    {
        try {
            $elapsed = CarbonImmutable::parse($snapshot['phase_started_at'] ?? $snapshot['updated_at'])
                ->diffInMilliseconds(CarbonImmutable::parse($snapshot['updated_at']), false) / 1000;
        } catch (\Throwable) {
            return [null, null];
        }
        // Too little work yet to say anything useful.
        if ($elapsed < 2 || $current < 1) {
            return [null, null];
        }
        $rate = $current / $elapsed;
        $sinceUpdate = max(0, CarbonImmutable::parse($snapshot['updated_at'])->diffInMilliseconds(now(), false) / 1000);
        $eta = $total !== null && $total > $current ? max(1, (int) ceil(($total - $current) / $rate - $sinceUpdate)) : null;

        return [(int) round($rate), $eta];
    }
}
