<?php

namespace App\Services\LocalInvoice;

use App\Models\LocalProcurementImport;
use App\Models\User;
use App\Services\NotificationService;

/**
 * One notification when the imports worker finishes a stage the operator may have
 * walked away from. The modal still reports the outcome; the database status stays
 * the only proof. Keyed per attempt and stage, so a retried delivery never repeats it.
 */
final class LocalProcurementImportNotifier
{
    private const OUTCOMES = [
        'preview' => ['READY' => 'ready', 'VALIDATION_FAILED' => 'needs_attention'],
        'confirm' => ['COMPLETED' => 'completed', 'VALIDATION_FAILED' => 'save_failed', 'FAILED' => 'save_failed'],
    ];

    public function finished(int $importId, string $stage): void
    {
        try {
            $import = LocalProcurementImport::find($importId);
            $outcome = $import ? (self::OUTCOMES[$stage][$import->status] ?? null) : null;
            $owner = $import ? User::find($import->user_id) : null;
            if ($outcome === null || $owner === null) {
                return;
            }
            $prefix = $owner->role === 'purchasing' ? 'purchasing.local-procurement' : 'finance.local-procurement';
            app(NotificationService::class)->send(
                recipients: $owner,
                event: 'local_import.'.$outcome,
                eventKey: 'local-import:'.$import->id.':'.$import->attempt.':'.$stage,
                title: 'local_procurement.notifications.'.$outcome.'_title',
                message: 'local_procurement.notifications.'.$outcome.'_body',
                url: route($prefix.'.index', [], false),
                icon: $outcome === 'completed' || $outcome === 'ready' ? 'check-circle' : 'alert-triangle',
                data: ['category' => 'other', 'domain' => 'global', 'local_procurement_import_id' => $import->id],
                replace: ['kind' => $import->kind, 'file' => $import->original_filename],
            );
        } catch (\Throwable $exception) {
            // The import outcome is already committed; a notification failure must not change it,
            // not even when reporting fails too (a full disk, a broken log channel).
            try {
                report($exception);
            } catch (\Throwable) {
            }
        }
    }
}
