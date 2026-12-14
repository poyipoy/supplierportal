<?php

namespace App\Jobs;

use App\Contracts\GeneratesWorkbook;
use App\Contracts\Queue\IdentifiesQueueEntity;
use App\Contracts\TracksExportProgress;
use App\Exceptions\Queue\PermanentJobFailure;
use App\Jobs\Concerns\RetriesWithBackoff;
use App\Jobs\Middleware\ClassifyJobFailure;
use App\Models\ExportJob;
use App\Services\ExportProgressService;
use App\Services\UserPreferenceService;
use App\Support\ExportDispatcher;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Throwable;

class GenerateWorkbookJob implements IdentifiesQueueEntity, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, RetriesWithBackoff, SerializesModels;

    public int $tries = 3;

    public int $timeout = 600;

    /** A job that hits its timeout fails at once instead of blocking the queue again. */
    public bool $failOnTimeout = true;

    public string $locale = 'en';

    public function __construct(public readonly int $exportJobId, string $locale = 'en')
    {
        $this->locale = UserPreferenceService::normalizeLocale($locale);
    }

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
        $record = ExportJob::find($this->exportJobId);

        if ($record === null || $record->status !== ExportJob::STATUS_PROCESSING) {
            return;
        }

        if (! ExportDispatcher::isSupported($record->export_class) || ! class_exists($record->export_class)) {
            throw new PermanentJobFailure('Unsupported export class.');
        }

        $exportClass = $record->export_class;
        $export = new $exportClass(...$record->export_args);
        $export->setExportLocale($this->locale);

        if (! $export instanceof GeneratesWorkbook) {
            throw new PermanentJobFailure('The export does not support workbook generation.');
        }

        if ($export instanceof TracksExportProgress) {
            $export->setExportProgressContext((int) $record->getKey());
        }

        $path = $record->file_path ?: ('exports/'.$record->user_id.'/'.$record->getKey().'/'.$record->file_name);
        $disk = $record->disk ?: 'private';

        $previousLocale = app()->getLocale();
        try {
            app()->setLocale(UserPreferenceService::normalizeLocale($this->locale));
            $export->generateWorkbook($path, $disk);
        } finally {
            app()->setLocale($previousLocale);
        }

        FinalizeExportJob::dispatch((int) $record->getKey())->onQueue('exports');
    }

    public function failed(Throwable $exception): void
    {
        app(ExportProgressService::class)->fail($this->exportJobId, $exception);
    }
}
