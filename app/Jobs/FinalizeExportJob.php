<?php

namespace App\Jobs;

use App\Contracts\Queue\IdentifiesQueueEntity;
use App\Jobs\Concerns\RetriesWithBackoff;
use App\Jobs\Middleware\ClassifyJobFailure;
use App\Models\ExportJob;
use App\Services\ExportProgressService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Throwable;

class FinalizeExportJob implements IdentifiesQueueEntity, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, RetriesWithBackoff, SerializesModels;

    public int $tries = 3;

    public int $timeout = 600;

    /** A job that hits its timeout fails at once instead of blocking the queue again. */
    public bool $failOnTimeout = true;

    public function __construct(public readonly int $exportJobId) {}

    public function queueEntity(): ?array
    {
        return ['type' => IdentifiesQueueEntity::EXPORT_JOB, 'id' => $this->exportJobId];
    }

    /** @return list<object> */
    public function middleware(): array
    {
        return [new ClassifyJobFailure];
    }

    public function handle(ExportProgressService $progress): void
    {
        if (ExportJob::query()->whereKey($this->exportJobId)->value('status') === ExportJob::STATUS_CANCELLED) {
            $progress->cleanupCancelledFile($this->exportJobId);

            return;
        }

        $progress->complete($this->exportJobId);
    }

    /**
     * This job also runs standalone (after workbook generation or streaming),
     * outside the Excel chain whose catch callback marks the export failed.
     * Without this the export stays PROCESSING and holds a concurrency slot.
     */
    public function failed(Throwable $exception): void
    {
        app(ExportProgressService::class)->fail($this->exportJobId, $exception);
    }
}
