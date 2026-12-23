<?php

namespace App\Services\LocalInvoice;

use App\Models\LocalProcurementImport;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * What one worker stage of a PO/GR import cost: wall time, PHP CPU, rows per second,
 * peak memory and GC runs. Written as one JSON line to the `queue` log channel and kept
 * on the import for the admin health panel. Never row contents, file names or suppliers.
 * Measuring and logging are advisory: a failure here never changes the import.
 */
final class LocalProcurementImportMetrics
{
    public const STAGES = ['inspect', 'read', 'consolidate', 'commit'];

    /** @return array{wall: int, cpu: float, gc: int} */
    public function begin(): array
    {
        if (function_exists('memory_reset_peak_usage')) {
            memory_reset_peak_usage();
        }

        return ['wall' => hrtime(true), 'cpu' => self::cpuSeconds(), 'gc' => (int) (gc_status()['runs'] ?? 0)];
    }

    /**
     * @param  array{wall: int, cpu: float, gc: int}  $start
     * @param  array<string, scalar|null>  $extra  numbers and short codes only
     * @return array<string, scalar|null>
     */
    public function record(LocalProcurementImport $import, string $stage, array $start, int $rows, array $extra = []): array
    {
        $seconds = max(0.0, (hrtime(true) - $start['wall']) / 1e9);
        $cpu = max(0.0, self::cpuSeconds() - $start['cpu']);
        $metrics = array_merge([
            'seconds' => round($seconds, 3),
            'cpu_seconds' => round($cpu, 3),
            'cpu_percent' => $seconds > 0 ? (int) round(100 * $cpu / $seconds) : null,
            'rows' => $rows,
            'rows_per_second' => $seconds > 0 ? (int) round($rows / $seconds) : null,
            'peak_mb' => (int) round(memory_get_peak_usage(true) / 1048576),
            'gc_runs' => max(0, (int) (gc_status()['runs'] ?? 0) - $start['gc']),
            'recorded_at' => now()->toIso8601String(),
        ], $extra);
        try {
            Log::channel('queue')->info('local_import.stage', array_merge(['import_id' => $import->id, 'kind' => $import->kind,
                'attempt' => (int) $import->attempt, 'stage' => $stage], $metrics));
        } catch (\Throwable) {
            // A full disk or a broken log channel must not fail the import.
        }
        try {
            // Fenced: an older delivery never overwrites the measurements of a newer attempt.
            $owned = DB::table('local_procurement_imports')->where('id', $import->id)->where('owner_job_key', $import->owner_job_key);
            $row = (clone $owned)->first(['stage_metrics']);
            if ($row !== null) {
                $stored = is_string($row->stage_metrics) ? (json_decode($row->stage_metrics, true) ?: []) : [];
                $stored[$stage] = $metrics;
                $owned->update(['stage_metrics' => json_encode($stored, JSON_THROW_ON_ERROR)]);
            }
        } catch (\Throwable) {
            // Measurements are diagnostics; the import outcome is what matters.
        }

        return $metrics;
    }

    /** Seconds the import waited in the queue before this stage started, or null if unknown. */
    public static function queueWait(LocalProcurementImport $import): ?float
    {
        return $import->queued_at ? round(max(0, $import->queued_at->diffInMilliseconds(now(), false)) / 1000, 3) : null;
    }

    private static function cpuSeconds(): float
    {
        $usage = getrusage();

        return ($usage['ru_utime.tv_sec'] ?? 0) + ($usage['ru_stime.tv_sec'] ?? 0)
            + (($usage['ru_utime.tv_usec'] ?? 0) + ($usage['ru_stime.tv_usec'] ?? 0)) / 1e6;
    }
}
