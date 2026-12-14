<?php

namespace App\Exports\Concerns;

use App\Contracts\Queue\IdentifiesQueueEntity;
use App\Jobs\Middleware\ClassifyJobFailure;
use App\Jobs\Middleware\StopCancelledExport;
use App\Jobs\Middleware\TrackExportChunkProgress;

trait InteractsWithExportProgress
{
    use LocalizesExport;

    private ?int $exportProgressJobId = null;

    private ?int $exportProgressTotalRows = null;

    public function setExportProgressContext(int $exportJobId): void
    {
        $this->exportProgressJobId = $exportJobId;
    }

    /** @return array<int, object> */
    public function middleware(): array
    {
        return $this->exportProgressJobId === null
            ? []
            : [
                // Outermost: a chunk whose handler threw is never recorded as progress.
                new ClassifyJobFailure,
                new StopCancelledExport($this->exportProgressJobId),
                new TrackExportChunkProgress($this->exportProgressJobId),
            ];
    }

    /**
     * Lets Maatwebsite chunk jobs, which carry this export, be traced to their
     * ExportJob record (QueuePayloadMeta, dlq:replay).
     *
     * @return array{type: string, id: int}|null
     */
    public function queueEntity(): ?array
    {
        return $this->exportProgressJobId === null
            ? null
            : ['type' => IdentifiesQueueEntity::EXPORT_JOB, 'id' => $this->exportProgressJobId];
    }

    public function querySize(): int
    {
        return $this->exportProgressTotalRows ??= max(0, $this->query()->setEagerLoads([])->reorder()->count());
    }
}
