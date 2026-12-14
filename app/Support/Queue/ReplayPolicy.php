<?php

namespace App\Support\Queue;

use App\Contracts\Queue\IdentifiesQueueEntity;
use App\Jobs\FinalizeExportJob;
use App\Jobs\GenerateWorkbookJob;
use App\Jobs\ProcessExportJob;
use App\Jobs\ProcessLocalPoDocumentBatch;
use App\Jobs\ProcessLocalProcurementImport;
use App\Jobs\StreamListExportJob;
use App\Models\ExportJob;
use App\Models\LocalProcurementImport;
use Illuminate\Support\Carbon;

/**
 * Decides how a failed_jobs row may be replayed. Fail-closed: anything not
 * listed here is refused. dlq:replay evaluates it twice: for the dry run, and
 * again under the row lock right before acting.
 *
 * Actions:
 *   raw     push the stored payload again (new uuid); only while the domain
 *           record is still in the state the job's own guard accepts
 *   export  create a new ExportJob for the original owner (ExportDispatcher::dispatchAs)
 *   import  re-preview the import for its owner (LocalProcurementImportService::revalidate);
 *           never confirms an import on anyone's behalf
 *   refuse  nothing is done; reason says why
 */
final class ReplayPolicy
{
    public const RAW = 'raw';

    public const EXPORT = 'export';

    public const IMPORT = 'import';

    public const REFUSE = 'refuse';

    /** Export record status each export job's guard accepts. */
    private const EXPORT_JOB_STATES = [
        ProcessExportJob::class => ExportJob::STATUS_QUEUED,
        GenerateWorkbookJob::class => ExportJob::STATUS_PROCESSING,
        StreamListExportJob::class => ExportJob::STATUS_PROCESSING,
        FinalizeExportJob::class => ExportJob::STATUS_PROCESSING,
    ];

    private const IMPORT_RAW_STATES = ['QUEUED', 'READING', 'VALIDATING', 'IMPORTING'];

    private const IMPORT_REVALIDATE_STATES = ['READY', 'VALIDATION_FAILED', 'FAILED'];

    /**
     * @param  object  $row  a failed_jobs row (stdClass)
     * @return array{action: string, reason: string}
     */
    public function evaluate(object $row, bool $forceRaw = false): array
    {
        if (($row->replayed_at ?? null) !== null) {
            return $this->refuse('already_replayed');
        }

        $payload = json_decode((string) ($row->payload ?? ''), true);
        if (! is_array($payload)) {
            return $this->refuse('unreadable_payload');
        }

        $meta = QueuePayloadMeta::read($payload);
        $jobClass = (string) (($row->job_class ?? null) ?: ($payload['displayName'] ?? ''));
        $kind = $row->failure_kind ?? null;

        if ($kind === FailureKind::Cancelled->value) {
            return $this->refuse('cancelled_by_user');
        }
        if (str_contains($jobClass, 'Broadcast')) {
            // A realtime push is stale by now; the notification itself is stored and polled.
            return $this->refuse('stale_realtime_push');
        }
        if ($jobClass === ProcessLocalPoDocumentBatch::class) {
            return $this->refuse('managed_by_po_documents_reconcile');
        }

        $entityType = ($row->entity_type ?? null) ?: ($meta['entity_type'] ?? null);
        $entityId = (int) (($row->entity_id ?? null) ?: ($meta['entity_id'] ?? 0));

        if ($entityType === IdentifiesQueueEntity::EXPORT_JOB && $entityId > 0
            && (isset(self::EXPORT_JOB_STATES[$jobClass]) || str_starts_with($jobClass, 'Maatwebsite\\Excel\\'))) {
            return $this->forExport($jobClass, $entityId);
        }

        if ($entityType === IdentifiesQueueEntity::LOCAL_PROCUREMENT_IMPORT && $entityId > 0 && $jobClass === ProcessLocalProcurementImport::class) {
            return $this->forImport($entityId, $meta['entity_key'] ?? null);
        }

        return $forceRaw
            ? ['action' => self::RAW, 'reason' => 'forced']
            : $this->refuse('unknown_job_class');
    }

    /**
     * @return array{action: string, reason: string}
     */
    private function forExport(string $jobClass, int $exportJobId): array
    {
        $record = ExportJob::query()->find($exportJobId);
        if ($record === null) {
            return $this->refuse('export_missing');
        }

        if ($record->status === ExportJob::STATUS_FAILED) {
            return ['action' => self::EXPORT, 'reason' => 'export_failed'];
        }
        if ($record->status === ExportJob::STATUS_COMPLETED) {
            return $this->refuse('export_completed');
        }
        if ($record->status === ExportJob::STATUS_CANCELLED) {
            return $this->refuse('cancelled_by_user');
        }

        // Still pending: only the exact job whose guard accepts this state may run
        // again. Excel chunks never do: the temporary workbook state is unknown.
        if ((self::EXPORT_JOB_STATES[$jobClass] ?? null) === $record->status) {
            return ['action' => self::RAW, 'reason' => 'export_pending'];
        }

        return $this->refuse('export_in_progress');
    }

    /**
     * @return array{action: string, reason: string}
     */
    private function forImport(int $importId, ?string $runKey): array
    {
        $import = LocalProcurementImport::query()->find($importId);
        if ($import === null) {
            return $this->refuse('import_missing');
        }

        $leaseFree = $import->lease_expires_at === null || $import->lease_expires_at->lt(Carbon::now());
        if ($runKey !== null && $import->owner_job_key === $runKey && $leaseFree
            && in_array($import->status, self::IMPORT_RAW_STATES, true)) {
            return ['action' => self::RAW, 'reason' => 'import_owned'];
        }

        if (in_array($import->status, self::IMPORT_REVALIDATE_STATES, true)) {
            return ['action' => self::IMPORT, 'reason' => 'import_revalidate'];
        }

        return $this->refuse($import->status === 'COMPLETED' ? 'import_completed' : 'import_in_progress');
    }

    /**
     * @return array{action: string, reason: string}
     */
    private function refuse(string $reason): array
    {
        return ['action' => self::REFUSE, 'reason' => $reason];
    }
}
