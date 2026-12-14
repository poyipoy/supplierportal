<?php

namespace App\Jobs\Middleware;

use App\Services\ExportProgressService;
use Closure;
use Illuminate\Support\Facades\Log;
use Maatwebsite\Excel\Jobs\AppendDataToSheet;
use Maatwebsite\Excel\Jobs\AppendPaginatedToSheet;
use Maatwebsite\Excel\Jobs\AppendQueryToSheet;
use Throwable;

class TrackExportChunkProgress
{
    public function __construct(private readonly int $exportJobId) {}

    public function handle(object $job, Closure $next): void
    {
        [$chunkKey, $processedRows, $stableKey] = $this->chunkDetails($job);

        // A chunk appends rows to the shared temporary workbook. If a worker died
        // after the write but before the ack, the redelivered chunk must not append
        // the same rows again. Only stable keys are trusted here: a content-hash
        // key could match a different chunk that happens to hold equal data.
        if ($stableKey && $chunkKey !== null && $this->alreadyRecorded($chunkKey)) {
            return;
        }

        $next($job);

        if ($chunkKey === null || $processedRows < 1) {
            return;
        }

        try {
            app(ExportProgressService::class)->recordChunk(
                $this->exportJobId,
                $chunkKey,
                $processedRows,
            );
        } catch (Throwable $exception) {
            // Progress reporting must never retry a chunk after its rows were written.
            Log::warning('Export chunk progress could not be recorded.', [
                'export_job_id' => $this->exportJobId,
                'chunk_key' => $chunkKey,
                'exception_class' => $exception::class,
            ]);
        }
    }

    /** @return array{0: string|null, 1: int, 2: bool} key, rows, whether the key identifies one delivery stream */
    private function chunkDetails(object $job): array
    {
        if ($job instanceof AppendQueryToSheet) {
            return [
                'query:'.$job->sheetIndex.':'.$job->page,
                max(0, (int) $job->chunkSize),
                true,
            ];
        }

        if ($job instanceof AppendPaginatedToSheet) {
            return [
                'query:'.$job->sheetIndex.':'.$job->page,
                max(0, (int) $job->perPage),
                true,
            ];
        }

        if ($job instanceof AppendDataToSheet) {
            // The payload uuid survives a release; the database job id does not
            // (a released job is re-inserted under a new id).
            $queueJob = $job->job ?? null;
            $deliveryKey = null;
            if (is_object($queueJob) && method_exists($queueJob, 'uuid')) {
                $deliveryKey = $queueJob->uuid() ?: null;
            }
            if ($deliveryKey === null && is_object($queueJob) && method_exists($queueJob, 'getJobId')) {
                $deliveryKey = $queueJob->getJobId() ?: null;
            }
            $fallbackKey = hash('sha256', serialize($job->data));

            return [
                'data:'.$job->sheetIndex.':'.($deliveryKey ?: $fallbackKey),
                count($job->data),
                $queueJob !== null && is_object($queueJob) && method_exists($queueJob, 'uuid') && $queueJob->uuid(),
            ];
        }

        return [null, 0, false];
    }

    private function alreadyRecorded(string $chunkKey): bool
    {
        try {
            return app(ExportProgressService::class)->hasRecordedChunk($this->exportJobId, $chunkKey);
        } catch (Throwable) {
            // Unknown: run the chunk rather than silently drop its rows.
            return false;
        }
    }
}
