<?php

namespace App\Services\LocalInvoice;

use App\Models\LocalProcurementImport;
use Illuminate\Support\Facades\DB;

/**
 * Read-only figures for the admin import health panel: the imports queue now, and the
 * measured cost of recent worker stages (LocalProcurementImportMetrics). Every figure is
 * one bounded query; nothing here changes an import.
 */
final class LocalProcurementImportHealth
{
    private const RECENT = 50;

    public function snapshot(): array
    {
        $now = now();
        $limits = config('local_procurement_imports.health');
        $work = LocalProcurementImport::whereIn('status', LocalProcurementImport::QUEUE_WORK)->whereIn('kind', LocalProcurementImport::KINDS)
            ->whereNotNull('queued_at')->where(fn ($q) => $q->where('status', '!=', 'QUEUED')->orWhere('expires_at', '>', $now));
        $byStatus = (clone $work)->selectRaw('status, COUNT(*) AS imports, MIN(queued_at) AS oldest')->groupBy('status')->get()->keyBy('status');
        $oldest = $byStatus->pluck('oldest')->filter()->min();
        $queueName = (string) config('local_procurement_imports.queue');
        $jobs = DB::table('jobs')->where('queue', $queueName)->selectRaw('COUNT(*) AS jobs, SUM(reserved_at IS NOT NULL) AS reserved, MIN(created_at) AS oldest')->first();
        $failedSince = $now->copy()->subDay();
        $failed = DB::table('failed_jobs')->where('queue', $queueName)->where('failed_at', '>=', $failedSince)->count();
        $outcomes = LocalProcurementImport::whereIn('kind', LocalProcurementImport::KINDS)->where('updated_at', '>=', $now->copy()->subDays(7))
            ->whereIn('status', ['COMPLETED', 'VALIDATION_FAILED', 'FAILED'])->selectRaw('status, COUNT(*) AS imports')->groupBy('status')->pluck('imports', 'status');
        $queuedImports = (int) $byStatus->sum('imports');
        $waitSeconds = $oldest ? max(0, $now->getTimestamp() - strtotime((string) $oldest.' UTC')) : null;
        $jobAge = $jobs?->oldest ? max(0, $now->getTimestamp() - (int) $jobs->oldest) : null;

        return [
            'queue' => [
                'statuses' => collect(LocalProcurementImport::QUEUE_WORK)->mapWithKeys(fn ($status) => [$status => (int) ($byStatus[$status]->imports ?? 0)])->all(),
                'total' => $queuedImports,
                'limit' => (int) config('local_procurement_imports.max_queue_work'),
                'oldest_seconds' => $waitSeconds,
                'jobs' => (int) ($jobs->jobs ?? 0),
                'reserved' => (int) ($jobs->reserved ?? 0),
                'oldest_job_seconds' => $jobAge,
                'failed_24h' => $failed,
                'alert' => $queuedImports >= $limits['queue_depth'] || ($waitSeconds ?? 0) > $limits['queue_age_seconds'] || $failed > 0,
            ],
            'outcomes' => ['COMPLETED' => (int) ($outcomes['COMPLETED'] ?? 0), 'VALIDATION_FAILED' => (int) ($outcomes['VALIDATION_FAILED'] ?? 0),
                'FAILED' => (int) ($outcomes['FAILED'] ?? 0)],
            'switches' => [
                'projected_reader' => (bool) config('local_procurement_imports.projected_reader'),
                'set_based_commit' => (bool) config('local_procurement_imports.set_based_commit'),
                'commit_read_committed' => (bool) config('local_procurement_imports.commit_read_committed'),
                'paused' => (bool) cache()->get('local_procurement_imports.paused', false),
            ],
            'recent' => $this->recent($limits),
        ];
    }

    private function recent(array $limits): array
    {
        return LocalProcurementImport::whereIn('kind', LocalProcurementImport::KINDS)->whereNotNull('stage_metrics')
            ->latest('id')->limit(self::RECENT)->get(['id', 'kind', 'status', 'source_rows', 'stage_metrics', 'updated_at'])
            ->map(function (LocalProcurementImport $import) use ($limits) {
                $stages = array_intersect_key((array) $import->stage_metrics, array_flip(LocalProcurementImportMetrics::STAGES));
                $flags = [];
                foreach ($stages as $stage => $metrics) {
                    if (($metrics['cpu_percent'] ?? 0) > $limits['cpu_percent'] && ($metrics['seconds'] ?? 0) > $limits['cpu_seconds']) {
                        $flags[] = 'cpu';
                    }
                    if (($metrics['peak_mb'] ?? 0) > $limits['peak_mb']) {
                        $flags[] = 'memory';
                    }
                    if ($stage === 'read' && ($metrics['rows'] ?? 0) > $limits['slow_rows_min'] && ($metrics['rows_per_second'] ?? PHP_INT_MAX) < $limits['rows_per_second']) {
                        $flags[] = 'slow';
                    }
                    if ($stage === 'commit' && ($metrics['seconds'] ?? 0) > $limits['commit_seconds']) {
                        $flags[] = 'commit';
                    }
                }

                return ['id' => $import->hash, 'kind' => $import->kind, 'status' => $import->status, 'rows' => (int) $import->source_rows,
                    'updated_at' => $import->updated_at, 'stages' => $stages, 'flags' => array_values(array_unique($flags))];
            })->all();
    }
}
