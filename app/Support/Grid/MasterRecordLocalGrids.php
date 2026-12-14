<?php

namespace App\Support\Grid;

use App\Models\SupplierChangeRequest;
use App\Models\SupplierMasterDocument;
use App\Models\SupplierRegistrationAttempt;
use App\Models\SupplierRegistrationAudit;
use App\Services\RegionalDisplayFormatter;
use App\Support\PortalPath;
use App\Support\StatusHelper;

/**
 * Bounded satellite grids of the master/admin record pages (Wave 4): supplier master documents,
 * vendor change requests, registration attempts and the registration audit trail. Every URL is
 * root-relative (PortalPath::routePath) because GridUrl rejects absolute URLs on the APP_URL host.
 */
final class MasterRecordLocalGrids
{
    /**
     * Supplier master (legal) documents. `$openUrl` resolves the private download route the caller is
     * allowed to use (vendor master or a registration attempt).
     *
     * @param  iterable<SupplierMasterDocument>  $documents
     * @param  callable(SupplierMasterDocument): string  $openUrl
     * @return array{columns: list<array<string, mixed>>, rows: list<array<string, mixed>>, total: int, truncated: bool}
     */
    public static function supplierDocuments(iterable $documents, RegionalDisplayFormatter $formatter, callable $openUrl, bool $registrationLabels = false): array
    {
        $map = new GridColumnMap([
            GridColumn::text('document_type'),
            GridColumn::text('file_name'),
            GridColumn::number('file_size'),
            GridColumn::datetime('uploaded_at'),
        ]);

        $built = LocalGridRows::make($map, $documents, static function (SupplierMasterDocument $doc) use ($formatter, $openUrl, $registrationLabels): array {
            $url = $openUrl($doc);
            $typeLabel = self::documentTypeLabel((string) $doc->document_type, $registrationLabels);

            return GridResponse::row(
                id: (string) $doc->getRouteKey(),
                cells: [
                    'document_type' => GridCells::text((string) $doc->document_type, $typeLabel),
                    'file_name' => GridCells::link((string) $doc->original_filename, $url, target: '_blank'),
                    'file_size' => GridCells::number((int) $doc->file_size, number_format(((int) $doc->file_size) / 1024, 1).' KB', 0),
                    'uploaded_at' => GridCells::datetime($doc->created_at, formatted: $doc->created_at ? $formatter->timestamp($doc->created_at, 'datetime_comma') : '—'),
                ],
                actions: [
                    GridAction::make(key: 'detail', label: __('local_invoice.actions.download'), url: $url, primary: true, icon: 'download', target: '_blank'),
                ],
                mmtRef: (string) $doc->original_filename,
            );
        });

        return [
            'columns' => [
                ['field' => 'document_type', 'headerName' => __('local_invoice.labels.document_type'), 'type' => 'text', 'minWidth' => 170, 'width' => 220, 'sortable' => true, 'filter' => 'text', 'searchable' => true, 'nameColumn' => true],
                ['field' => 'file_name', 'headerName' => __('local_procurement.mmt.fields.document_file'), 'type' => 'link', 'minWidth' => 220, 'flex' => 1.6, 'sortable' => true, 'filter' => 'text', 'searchable' => true],
                ['field' => 'file_size', 'headerName' => __('ga.record.col_size'), 'type' => 'number', 'minWidth' => 100, 'width' => 120, 'sortable' => true, 'filter' => 'number', 'align' => 'right'],
                ['field' => 'uploaded_at', 'headerName' => __('local_procurement.mmt.fields.uploaded_at'), 'type' => 'datetime', 'minWidth' => 160, 'width' => 190, 'sortable' => true, 'filter' => 'date'],
                ['field' => 'actions', 'headerName' => __('common.table.action'), 'type' => 'actions', 'width' => 110, 'minWidth' => 96, 'sortable' => false, 'filter' => false, 'pinned' => 'right', 'lockPinned' => true],
            ],
            ...$built,
        ];
    }

    /**
     * Vendor master change requests (profile / bank). Read-only history: no detail page per request.
     *
     * @param  iterable<SupplierChangeRequest>  $requests
     * @return array{columns: list<array<string, mixed>>, rows: list<array<string, mixed>>, total: int, truncated: bool}
     */
    public static function vendorChangeRequests(iterable $requests, RegionalDisplayFormatter $formatter): array
    {
        $map = new GridColumnMap([
            GridColumn::text('change_type'),
            GridColumn::text('status'),
            GridColumn::datetime('submitted_at'),
            GridColumn::text('review_notes'),
        ]);

        $built = LocalGridRows::make($map, $requests, static function (SupplierChangeRequest $cr) use ($formatter): array {
            $typeLabel = match ($cr->change_type) {
                'profile' => __('local_procurement.vendor_ui.change_profile'),
                'bank_account' => __('local_procurement.vendor_ui.change_bank'),
                default => ucwords(str_replace('_', ' ', (string) $cr->change_type)),
            };

            return GridResponse::row(
                id: 'vendor-cr-'.$cr->id,
                cells: [
                    'change_type' => GridCells::text((string) $cr->change_type, $typeLabel),
                    'status' => GridCells::status((string) $cr->status, StatusHelper::localFinanceLabel((string) $cr->status), StatusHelper::localFinanceTone((string) $cr->status)),
                    'submitted_at' => GridCells::datetime($cr->created_at, formatted: $cr->created_at ? $formatter->timestamp($cr->created_at, 'datetime') : '—'),
                    'review_notes' => GridCells::text($cr->review_notes, $cr->review_notes ?: '—'),
                ],
                mmtRef: $typeLabel,
            );
        });

        return [
            'columns' => [
                ['field' => 'change_type', 'headerName' => __('local_invoice.labels.type'), 'type' => 'text', 'minWidth' => 160, 'width' => 200, 'sortable' => true, 'filter' => 'text', 'searchable' => true, 'nameColumn' => true],
                ['field' => 'status', 'headerName' => __('local_invoice.labels.status'), 'type' => 'status', 'minWidth' => 130, 'width' => 150, 'sortable' => true, 'filter' => 'text', 'searchable' => true],
                ['field' => 'submitted_at', 'headerName' => __('local_invoice.labels.date'), 'type' => 'datetime', 'minWidth' => 160, 'width' => 180, 'sortable' => true, 'filter' => 'date'],
                ['field' => 'review_notes', 'headerName' => __('local_invoice.labels.review_notes'), 'type' => 'text', 'minWidth' => 220, 'flex' => 1.5, 'sortable' => true, 'filter' => 'text', 'searchable' => true],
            ],
            ...$built,
        ];
    }

    /**
     * Registration attempts of one supplier account; every other attempt drills to its own review page.
     *
     * @param  iterable<SupplierRegistrationAttempt>  $attempts
     * @return array{columns: list<array<string, mixed>>, rows: list<array<string, mixed>>, total: int, truncated: bool}
     */
    public static function registrationAttempts(iterable $attempts, int $currentAttemptId, RegionalDisplayFormatter $formatter): array
    {
        $map = new GridColumnMap([
            GridColumn::number('attempt_number'),
            GridColumn::text('status'),
            GridColumn::datetime('submitted_at'),
        ]);

        $built = LocalGridRows::make($map, $attempts, static function (SupplierRegistrationAttempt $h) use ($currentAttemptId, $formatter): array {
            $label = __('local_procurement.registration.attempt', ['attempt' => $h->attempt_number]);
            $statusValue = $h->status instanceof \BackedEnum ? (string) $h->status->value : (string) $h->status;
            $actions = (int) $h->id === $currentAttemptId ? [] : [
                GridAction::make(
                    key: 'detail',
                    label: __('local_procurement.registration.view_attempt'),
                    url: PortalPath::routePath('supplier-registrations.show', $h->hash),
                    primary: true,
                ),
            ];

            return GridResponse::row(
                id: (string) $h->getRouteKey(),
                cells: [
                    'attempt_number' => GridCells::number((int) $h->attempt_number, $label, 0),
                    'status' => GridCells::status($statusValue, StatusHelper::registrationLabel($h->status), StatusHelper::registrationTone($h->status)),
                    'submitted_at' => GridCells::datetime($h->submitted_at, formatted: $h->submitted_at ? $formatter->timestamp($h->submitted_at, 'datetime_comma') : '—'),
                ],
                actions: $actions,
                mmtRef: $label,
            );
        });

        return [
            'columns' => [
                ['field' => 'attempt_number', 'headerName' => __('local_procurement.registration.attempts'), 'type' => 'number', 'minWidth' => 140, 'width' => 170, 'sortable' => true, 'filter' => 'number', 'nameColumn' => true],
                ['field' => 'status', 'headerName' => __('local_invoice.labels.status'), 'type' => 'status', 'minWidth' => 130, 'width' => 160, 'sortable' => true, 'filter' => 'text', 'searchable' => true],
                ['field' => 'submitted_at', 'headerName' => __('local_procurement.registration.submitted_at_column'), 'type' => 'datetime', 'minWidth' => 170, 'flex' => 1, 'sortable' => true, 'filter' => 'date'],
            ],
            ...$built,
        ];
    }

    /**
     * Registration audit trail (append-only events).
     *
     * @param  iterable<SupplierRegistrationAudit>  $audits
     * @return array{columns: list<array<string, mixed>>, rows: list<array<string, mixed>>, total: int, truncated: bool}
     */
    public static function registrationAudits(iterable $audits, RegionalDisplayFormatter $formatter): array
    {
        $map = new GridColumnMap([
            GridColumn::text('event'),
            GridColumn::text('actor'),
            GridColumn::datetime('created_at'),
            GridColumn::text('notes'),
        ]);

        $built = LocalGridRows::make($map, $audits, static function (SupplierRegistrationAudit $audit, int $idx) use ($formatter): array {
            $eventLabel = match ($audit->event) {
                'registration_submitted' => __('local_procurement.registration.event_submitted'),
                'registration_resubmitted' => __('local_procurement.registration.event_resubmitted'),
                'revision_requested' => __('local_procurement.registration.event_revision'),
                'registration_rejected' => __('local_procurement.registration.event_rejected'),
                'registration_approved' => __('local_procurement.registration.event_approved'),
                'scope_assigned' => __('local_procurement.registration.event_scope'),
                'account_activated' => __('local_procurement.registration.event_activated'),
                'bank_account_verified' => __('local_procurement.registration.event_bank_verified'),
                'status_accessed_credentials' => __('local_procurement.registration.event_status_accessed'),
                default => str_replace('_', ' ', strtoupper((string) $audit->event)),
            };
            $actor = __('local_procurement.registration.actor', [
                'name' => $audit->actor?->name ?? __('local_procurement.registration.system_applicant'),
                'role' => $audit->actor_role,
            ]);

            return GridResponse::row(
                id: 'registration-audit-'.($audit->id ?? $idx + 1),
                cells: [
                    'event' => GridCells::text((string) $audit->event, $eventLabel),
                    'actor' => GridCells::text($actor, $actor),
                    'created_at' => GridCells::datetime($audit->created_at, formatted: $audit->created_at ? $formatter->timestamp($audit->created_at, 'datetime_comma') : '—'),
                    'notes' => GridCells::text($audit->notes, $audit->notes ?: '—'),
                ],
                mmtRef: $eventLabel,
            );
        });

        return [
            'columns' => [
                ['field' => 'event', 'headerName' => __('local_procurement.registration.audit_event_column'), 'type' => 'text', 'minWidth' => 180, 'width' => 220, 'sortable' => true, 'filter' => 'text', 'searchable' => true, 'nameColumn' => true],
                ['field' => 'actor', 'headerName' => __('local_procurement.registration.audit_actor_column'), 'type' => 'text', 'minWidth' => 180, 'width' => 220, 'sortable' => true, 'filter' => 'text', 'searchable' => true],
                ['field' => 'created_at', 'headerName' => __('local_invoice.labels.date'), 'type' => 'datetime', 'minWidth' => 160, 'width' => 180, 'sortable' => true, 'filter' => 'date'],
                ['field' => 'notes', 'headerName' => __('common.record_workspace.notes'), 'type' => 'text', 'minWidth' => 220, 'flex' => 1.5, 'sortable' => true, 'filter' => 'text', 'searchable' => true],
            ],
            ...$built,
        ];
    }

    /**
     * Label of a supplier master document type: the vendor master pages use the vendor_ui catalog,
     * the registration review keeps its own labels (unknown types print the raw code there).
     */
    public static function documentTypeLabel(string $type, bool $registrationLabels = false): string
    {
        if (! $registrationLabels) {
            return __('local_procurement.vendor_ui.document_types.'.strtolower($type));
        }

        return match ($type) {
            'SURAT_PERNYATAAN_REKENING' => __('local_procurement.registration.doc_bank_declaration'),
            'SKD' => __('local_procurement.registration.doc_domicile'),
            'COMPANY_PROFILE' => __('local_procurement.registration.doc_company_profile'),
            'OTHER' => __('local_procurement.registration.doc_other'),
            default => $type,
        };
    }
}
