<?php

namespace App\Jobs;

use App\Contracts\Queue\IdentifiesQueueEntity;
use App\Exceptions\ImportAttemptSuperseded;
use App\Exceptions\ImportBudgetExceeded;
use App\Exceptions\Queue\PermanentJobFailure;
use App\Jobs\Concerns\RetriesWithBackoff;
use App\Jobs\Middleware\ClassifyJobFailure;
use App\Models\LocalProcurementImport;
use App\Services\LocalInvoice\LocalProcurementImportNotifier;
use App\Services\LocalInvoice\LocalProcurementImportProgress;
use App\Services\LocalInvoice\LocalProcurementImportService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Str;
use Throwable;

class ProcessLocalProcurementImport implements IdentifiesQueueEntity, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, RetriesWithBackoff;

    public int $tries = 3;

    public int $timeout = 300;

    /** A job that hits its timeout fails at once instead of blocking the queue again. */
    public bool $failOnTimeout = true;

    public string $runKey;

    public function __construct(public int $importId, public string $stage)
    {
        $this->runKey = (string) Str::uuid();
    }

    public function queueEntity(): ?array
    {
        return ['type' => IdentifiesQueueEntity::LOCAL_PROCUREMENT_IMPORT, 'id' => $this->importId, 'key' => $this->runKey];
    }

    /** @return list<object> */
    public function middleware(): array
    {
        return [new ClassifyJobFailure];
    }

    public function handle(LocalProcurementImportService $service): void
    {
        $import = LocalProcurementImport::find($this->importId);
        if (! $import) {
            return;
        }
        $previous = app()->getLocale();
        app()->setLocale($import->locale);
        try {
            if ($this->stage === 'preview') {
                $service->preview($this->importId, $this->runKey);
            } elseif ($this->stage === 'confirm') {
                $service->commit($this->importId, $this->runKey);
            } else {
                throw new PermanentJobFailure('Unsupported import stage.');
            }
        } catch (ImportAttemptSuperseded $exception) {
            // An older delivery must acknowledge quietly, never fail the newer attempt.
            return;
        } catch (ImportBudgetExceeded $exception) {
            // Already rolled back and marked FAILED by the service. A retry would
            // repeat the same work under the same locks, so fail this delivery
            // once (recorded in failed_jobs) instead of releasing it.
            $this->fail($exception);
        } finally {
            app()->setLocale($previous);
        }
    }

    public function failed(?Throwable $exception): void
    {
        $changed = LocalProcurementImport::whereKey($this->importId)->where('owner_job_key', $this->runKey)
            ->where(fn ($q) => $q->whereNull('lease_expires_at')->orWhere('lease_expires_at', '<', now()))
            ->whereIn('status', ['QUEUED', 'READING', 'VALIDATING', 'IMPORTING'])
            ->update(['status' => 'FAILED', 'failure' => __('local_procurement.large_import.failed'), 'finished_at' => now(), 'lease_expires_at' => null]);
        if ($changed && ($import = LocalProcurementImport::find($this->importId))) {
            app(LocalProcurementImportProgress::class)->forget($import);
            if ($this->stage === 'confirm') {
                app(LocalProcurementImportNotifier::class)->finished($import->id, 'confirm');
            }
        }
    }
}
