<?php

namespace App\Support;

use App\Models\SupplierChangeRequest;
use App\Models\SupplierMasterDocument;
use App\Models\User;
use App\Support\Grid\VendorChangeRequestGridBuilder;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

/**
 * Pending vendor change requests of one Local vendor, shaped for the review panel on the vendor
 * detail pages (Finance Vendor Master, Purchasing Local Vendors). The approval rules mirror the
 * list grid (VendorChangeRequestGridBuilder): a bank change can be approved only with a
 * supplier-owned Surat Pernyataan Rekening, and contact changes are left to the Import supplier
 * review, as the list's excludingContact() does. The service re-checks everything on submit.
 */
final class VendorChangeReview
{
    /**
     * @return list<array{
     *     request: SupplierChangeRequest,
     *     key: string,
     *     type_label: string,
     *     requester: string|null,
     *     requested_at: Carbon|null,
     *     diffs: list<array{key: string, label: string, current: string|null, proposed: string|null, status: string}>,
     *     has_bank_change: bool,
     *     selected_document: array{name: string, url: string}|null,
     *     document_options: list<array{id: int, name: string}>,
     *     blocked: bool,
     *     approve_url: string,
     *     reject_url: string,
     * }>
     */
    public static function pendingFor(User $vendor, string $approveRoute, string $rejectRoute, ?Request $request = null): array
    {
        $supplier = $vendor->supplier;
        if ($supplier === null) {
            return [];
        }

        $bankDocuments = $supplier->masterDocuments
            ->where('document_type', SupplierMasterDocument::TYPE_SURAT_PERNYATAAN_REKENING)
            ->sortByDesc('id')
            ->values();

        return $supplier->changeRequests
            ->filter(static fn (SupplierChangeRequest $cr): bool => $cr->status === SupplierChangeRequest::STATUS_PENDING
                && ! $cr->isContactChange())
            ->sortBy('id')
            ->values()
            ->map(static function (SupplierChangeRequest $cr) use ($bankDocuments, $approveRoute, $rejectRoute, $request): array {
                $proposed = is_array($cr->proposed_data) ? $cr->proposed_data : [];
                $current = is_array($cr->current_data_snapshot) ? $cr->current_data_snapshot : [];

                $hasBankChange = ! empty($proposed['bank_name'])
                    || ! empty($proposed['account_number'])
                    || ! empty($proposed['account_holder_name']);

                $selectedId = (int) ($proposed['bank_confirmation_document_id'] ?? 0);
                $selected = $hasBankChange && $selectedId > 0
                    ? $bankDocuments->first(static fn ($doc): bool => (int) $doc->id === $selectedId)
                    : null;
                $needsSelection = $hasBankChange && $selected === null;

                return [
                    'request' => $cr,
                    'key' => (string) $cr->getRouteKey(),
                    'type_label' => match ($cr->change_type) {
                        SupplierChangeRequest::TYPE_PROFILE => __('local_procurement.vendor_ui.change_profile'),
                        SupplierChangeRequest::TYPE_BANK_ACCOUNT => __('local_procurement.vendor_ui.change_bank'),
                        default => ucwords(str_replace('_', ' ', (string) $cr->change_type)),
                    },
                    'requester' => $cr->requester?->name,
                    'requested_at' => $cr->created_at,
                    'diffs' => VendorChangeRequestGridBuilder::buildDiffs($proposed, $current),
                    'has_bank_change' => $hasBankChange,
                    'selected_document' => $selected === null ? null : [
                        'name' => (string) $selected->original_filename,
                        'url' => PortalPath::routePath('supplier-master-documents.show', $selected, $request),
                    ],
                    'document_options' => $needsSelection
                        ? $bankDocuments->map(static fn ($doc): array => [
                            'id' => (int) $doc->id,
                            'name' => (string) $doc->original_filename,
                        ])->values()->all()
                        : [],
                    'blocked' => $needsSelection && $bankDocuments->isEmpty(),
                    'approve_url' => PortalPath::routePath($approveRoute, $cr, $request),
                    'reject_url' => PortalPath::routePath($rejectRoute, $cr, $request),
                ];
            })
            ->all();
    }
}
