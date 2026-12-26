<?php

namespace App\Services\VendorMaster;

use App\Exceptions\BusinessRuleException;
use App\Models\FileInspection;
use App\Models\SupplierImportLegalDocument;
use App\Models\User;
use App\Services\FileSecurity\FileInspectionService;
use App\Services\NotificationService;
use App\Services\Scorecard\ScorecardDatasetLoader;
use App\Support\NotificationCategory;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Throwable;

class ImportSupplierLegalDocumentService
{
    public function __construct(
        private readonly FileInspectionService $fileInspection,
        private readonly NotificationService $notifications,
    ) {}

    /**
     * Upload a new Import Supplier legal document version.
     * - Uploaded by Supplier → status PENDING (existing verified non-expired version remains active until approved).
     * - Uploaded by Purchasing/Admin on supplier's behalf → immediately VERIFIED.
     *
     * @param  array{doc_type: string, document_number?: ?string, expires_at?: ?string}  $data
     */
    public function upload(User $supplier, User $actor, array $data, UploadedFile $file): SupplierImportLegalDocument
    {
        if (! $supplier->isImportEligible()) {
            throw new BusinessRuleException(__('scorecard.legal.errors.supplier_not_import'));
        }

        $path = 'attachments/'.now()->format('Y/m').'/'.$file->hashName(); // biz-time:ignore storage path
        $stored = $this->fileInspection->storeUpload($file, 'vendor', $path, 'file');
        $isInternalAutoVerify = $actor->isPurchasing() || $actor->isAdmin();

        try {
            $document = DB::transaction(function () use ($supplier, $actor, $data, $stored, $isInternalAutoVerify): SupplierImportLegalDocument {
                // Serialize per-supplier legal document mutations on the supplier user row.
                User::query()->whereKey($supplier->id)->lockForUpdate()->firstOrFail();

                $documentNumber = isset($data['document_number']) && trim((string) $data['document_number']) !== ''
                    ? trim((string) $data['document_number'])
                    : null;
                $expiresAt = isset($data['expires_at']) && trim((string) $data['expires_at']) !== ''
                    ? trim((string) $data['expires_at'])
                    : null;

                $document = SupplierImportLegalDocument::create([
                    'supplier_id' => $supplier->id,
                    'doc_type' => (string) $data['doc_type'],
                    'document_number' => $documentNumber,
                    'expires_at' => $expiresAt,
                    'status' => $isInternalAutoVerify
                        ? SupplierImportLegalDocument::STATUS_VERIFIED
                        : SupplierImportLegalDocument::STATUS_PENDING,
                    'uploaded_by' => $actor->id,
                    'uploaded_by_role' => (string) $actor->role,
                    'reviewed_by' => $isInternalAutoVerify ? $actor->id : null,
                    'reviewed_at' => $isInternalAutoVerify ? now() : null,
                ]);

                $attachment = $document->attachments()->create([
                    'file_path' => $stored['file_path'],
                    'file_name' => $stored['file_name'],
                    'file_type' => $stored['file_type'],
                    'file_inspection_id' => $stored['file_inspection_id'],
                    'uploaded_by' => $actor->id,
                ]);

                $document->forceFill(['attachment_id' => $attachment->id])->save();

                return $document->fresh(['attachment', 'uploader', 'reviewer']);
            }, 3);
        } catch (Throwable $exception) {
            Storage::disk('private')->delete($stored['file_path']);
            FileInspection::whereKey($stored['file_inspection_id'])->update([
                'status' => 'ERROR',
                'error_code' => 'publication_failed',
            ]);
            throw $exception;
        }

        if (! $isInternalAutoVerify) {
            $reviewers = User::query()
                ->whereIn('role', ['purchasing', 'admin'])
                ->where('is_active', true)
                ->where('account_status', User::ACCOUNT_STATUS_ACTIVE)
                ->get();

            if ($reviewers->isNotEmpty()) {
                $this->notifications->send(
                    $reviewers,
                    'import_legal_document.submitted',
                    'import_legal_document.submitted:'.$document->id,
                    'scorecard.legal.notify.submitted_title',
                    'scorecard.legal.notify.submitted_body',
                    route('purchasing.import-suppliers.show', $supplier, absolute: false),
                    'file-check text-primary',
                    [
                        'category' => NotificationCategory::DOCUMENT,
                        'domain' => 'import',
                        'supplier_id' => $supplier->id,
                        'legal_document_id' => $document->id,
                    ],
                    [
                        'supplier' => $supplier->supplier?->company_name ?: $supplier->name,
                        'doc_type' => __('scorecard.legal.types.'.$document->doc_type),
                    ],
                );
            }
        }

        return $document;
    }

    /**
     * Review a pending legal document submission (approve or reject).
     */
    public function review(SupplierImportLegalDocument $document, User $reviewer, string $decision, ?string $notes = null): SupplierImportLegalDocument
    {
        if (! $reviewer->isPurchasing() && ! $reviewer->isAdmin()) {
            throw new BusinessRuleException(__('scorecard.legal.errors.reviewer_unauthorized'));
        }

        $trimmedNotes = $notes !== null && trim($notes) !== '' ? trim($notes) : null;
        if ($decision === 'reject' && $trimmedNotes === null) {
            throw new BusinessRuleException(__('scorecard.legal.errors.reject_notes_required'));
        }

        $updated = DB::transaction(function () use ($document, $reviewer, $decision, $trimmedNotes): SupplierImportLegalDocument {
            User::query()->whereKey($document->supplier_id)->lockForUpdate()->firstOrFail();

            /** @var SupplierImportLegalDocument $locked */
            $locked = SupplierImportLegalDocument::query()->whereKey($document->id)->lockForUpdate()->firstOrFail();

            if (! $locked->isPending()) {
                throw new BusinessRuleException(__('scorecard.legal.errors.already_reviewed'));
            }

            $locked->forceFill([
                'status' => $decision === 'approve'
                    ? SupplierImportLegalDocument::STATUS_VERIFIED
                    : SupplierImportLegalDocument::STATUS_REJECTED,
                'reviewed_by' => $reviewer->id,
                'reviewed_at' => now(),
                'review_notes' => $trimmedNotes,
            ])->save();

            return $locked->fresh(['supplier', 'attachment', 'uploader', 'reviewer']);
        }, 3);

        $supplier = $updated->supplier;
        if ($supplier instanceof User && $supplier->isImportEligible()) {
            $approved = $updated->isVerified();
            $this->notifications->send(
                collect([$supplier]),
                $approved ? 'import_legal_document.approved' : 'import_legal_document.rejected',
                'import_legal_document.reviewed:'.$updated->id,
                $approved ? 'scorecard.legal.notify.approved_title' : 'scorecard.legal.notify.rejected_title',
                $approved ? 'scorecard.legal.notify.approved_body' : 'scorecard.legal.notify.rejected_body',
                route('supplier.company-profile.show', [], absolute: false),
                $approved ? 'check-circle text-success' : 'x-circle text-danger',
                [
                    'category' => NotificationCategory::DOCUMENT,
                    'domain' => 'import',
                    'legal_document_id' => $updated->id,
                ],
                [
                    'doc_type' => __('scorecard.legal.types.'.$updated->doc_type),
                    'notes' => $updated->review_notes ?? '-',
                ],
            );
        }

        return $updated;
    }

    /**
     * Build a structured summary of the 3 required legal document slots for UI display.
     *
     * @return array<string, array{
     *     doc_type: string,
     *     points: int,
     *     active: ?SupplierImportLegalDocument,
     *     latest: ?SupplierImportLegalDocument,
     *     pending: ?SupplierImportLegalDocument,
     *     history: Collection<int, SupplierImportLegalDocument>,
     *     effective_status: string
     * }>
     */
    public function summaryForSupplier(User $supplier, ?string $evaluationDate = null): array
    {
        $all = SupplierImportLegalDocument::query()
            ->where('supplier_id', $supplier->id)
            ->with(['attachment.fileInspection', 'uploader:id,name', 'reviewer:id,name'])
            ->orderByDesc('id')
            ->get()
            ->groupBy('doc_type');

        $summary = [];
        foreach (SupplierImportLegalDocument::DOC_TYPES as $docType) {
            $docs = $all->get($docType, collect());
            /** @var SupplierImportLegalDocument|null $latest */
            $latest = $docs->first();
            /** @var SupplierImportLegalDocument|null $pending */
            $pending = $docs->first(fn (SupplierImportLegalDocument $d): bool => $d->isPending());
            /** @var SupplierImportLegalDocument|null $latestVerified */
            $latestVerified = $docs->first(fn (SupplierImportLegalDocument $d): bool => $d->isVerified());
            $isReadable = $latestVerified !== null && ScorecardDatasetLoader::isAttachmentReadable($latestVerified->attachment);
            $active = ($latestVerified !== null && $latestVerified->isActiveOn($evaluationDate) && $isReadable) ? $latestVerified : null;

            $effectiveStatus = match (true) {
                $active !== null => 'active',
                $pending !== null => 'pending',
                $latestVerified !== null && $latestVerified->isExpiredOn($evaluationDate) => 'expired',
                $latestVerified !== null && ! $isReadable => 'unreadable',
                $latest !== null && $latest->isRejected() => 'rejected',
                default => 'missing',
            };

            $summary[$docType] = [
                'doc_type' => $docType,
                'points' => SupplierImportLegalDocument::pointsFor($docType),
                'active' => $active,
                'latest' => $latest,
                'pending' => $pending,
                'history' => $docs->take(5)->values(),
                'effective_status' => $effectiveStatus,
            ];
        }

        return $summary;
    }
}
