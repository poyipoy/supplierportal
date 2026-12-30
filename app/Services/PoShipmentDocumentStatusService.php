<?php

namespace App\Services;

use App\Exceptions\BusinessRuleArgumentException;
use App\Exceptions\PoShipmentDocumentBatchRefused;
use App\Models\Attachment;
use App\Models\PoDocument;
use App\Models\PurchaseOrder;
use App\Models\Shipment;
use App\Models\ShipmentDocument;
use App\Models\ShipmentItem;
use App\Models\User;
use App\Services\FileSecurity\FileAccessGuard;
use App\Support\BusinessTime;
use App\Support\HashidCodec;
use App\Support\NotificationCategory;
use App\Support\NotificationDomain;
use App\Support\Procurement\CustomsDocumentationProgressCalculator;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class PoShipmentDocumentStatusService
{
    public const ALLOWED_TARGETS = CustomsDocumentationProgressCalculator::ALLOWED_TARGETS;

    private const PROJECTION_RELATIONS = [
        'documents',
        'shipmentItems.shipment.documents.latestAttachment.fileInspection',
        'shipmentItems.shipment.items.purchaseOrder:id,po_number',
    ];

    public function __construct(
        private readonly CustomsDocumentationProgressCalculator $progressCalculator,
        private readonly FileAccessGuard $fileAccessGuard,
        private readonly NotificationService $notifications,
    ) {}

    /**
     * Atomically update explicitly selected Shipment documents for a given PurchaseOrder and doc_type.
     *
     * @param  array<int, array<string, mixed>>  $rows
     * @return array<string, mixed>
     *
     * @throws PoShipmentDocumentBatchRefused
     */
    public function updateSelected(
        PurchaseOrder $po,
        string $docType,
        array $rows,
        string $target,
        ?string $reason,
        User $actor,
    ): array {
        return $this->applyRows($po, $docType, $rows, $target, $reason, $actor);
    }

    /**
     * Update one document of a single Shipment (shipment detail page) under the
     * same rules, locks, audit trail and notifications as updateSelected().
     * Every purchase order linked to the shipment is refreshed.
     *
     * @param  array{expected_status?: ?string, expected_attachment?: ?string}  $expectations
     * @return array<string, mixed>
     *
     * @throws PoShipmentDocumentBatchRefused
     */
    public function updateShipmentDocument(
        Shipment $shipment,
        string $docType,
        array $expectations,
        string $target,
        ?string $reason,
        User $actor,
    ): array {
        $row = ['shipment' => (string) $shipment->hash];
        if (array_key_exists('expected_status', $expectations)) {
            $row['expected_status'] = $expectations['expected_status'];
        }
        if (array_key_exists('expected_attachment', $expectations)) {
            $row['expected_attachment'] = $expectations['expected_attachment'];
        }

        return $this->applyRows(null, $docType, [$row], $target, $reason, $actor);
    }

    /**
     * Batch update multiple document statuses on a single shipment.
     *
     * @param  array<int, array{document_id?: ?int, doc_type?: ?string, status: string, reason?: ?string, expected_status?: ?string, expected_attachment?: ?string}>  $documentsStatusData
     * @return array<string, mixed>
     *
     * @throws PoShipmentDocumentBatchRefused
     */
    public function updateShipmentDocumentsBatch(
        Shipment $shipment,
        array $documentsStatusData,
        User $actor,
    ): array {
        $shipmentDocs = $shipment->documents()->get()->keyBy('id');
        $specs = [];

        foreach ($documentsStatusData as $item) {
            $doc = null;
            if (isset($item['document_id'])) {
                $doc = $shipmentDocs->get($item['document_id']);
            }
            $docType = $doc?->doc_type ?? ($item['doc_type'] ?? null);
            if (! $docType) {
                throw new BusinessRuleArgumentException(__('documents.sync.invalid_doc_type'));
            }

            $row = [
                'shipment' => (string) $shipment->hash,
            ];
            if (array_key_exists('expected_status', $item)) {
                $row['expected_status'] = $item['expected_status'];
            }
            if (array_key_exists('expected_attachment', $item)) {
                $row['expected_attachment'] = $item['expected_attachment'];
            }

            $specs[$docType] = [
                'rows' => [$row],
                'target_status' => $item['status'],
                'reason' => $item['reason'] ?? null,
            ];
        }

        return $this->updateMultiType(null, $specs, $actor);
    }

    /**
     * Batch update multiple document types from PO dialog.
     *
     * @param  array<string, array{rows: array, target_status: string, reason?: ?string}>  $payloadByDocType
     * @return array<string, mixed>
     *
     * @throws PoShipmentDocumentBatchRefused
     */
    public function updatePoDocumentsMultiType(
        PurchaseOrder $po,
        array $payloadByDocType,
        User $actor,
    ): array {
        return $this->updateMultiType($po, $payloadByDocType, $actor);
    }

    /**
     * @param  array<int, array<string, mixed>>  $rows
     * @return array<string, mixed>
     *
     * @throws PoShipmentDocumentBatchRefused
     */
    private function applyRows(
        ?PurchaseOrder $po,
        string $docType,
        array $rows,
        string $target,
        ?string $reason,
        User $actor,
    ): array {
        return $this->updateMultiType($po, [
            $docType => [
                'rows' => $rows,
                'target_status' => $target,
                'reason' => $reason,
            ],
        ], $actor);
    }

    /**
     * Atomically update documents across multiple doc_types.
     * All-or-nothing: if any row in any doc_type fails validation or is stale,
     * the entire batch is rejected and rolled back.
     *
     * @param  array<string, array{rows: array, target_status?: string, target?: string, reason?: ?string}>  $payloadByDocType
     * @return array<string, mixed>
     *
     * @throws PoShipmentDocumentBatchRefused
     */
    public function updateMultiType(
        ?PurchaseOrder $po,
        array $payloadByDocType,
        User $actor,
    ): array {
        $specs = $this->normalizeSpecs($payloadByDocType);

        try {
            $applied = DB::transaction(fn (): array => $this->applyBatch($po, $specs, $actor), 3);
        } catch (PoShipmentDocumentBatchRefused $refused) {
            throw $po === null ? $refused : $this->withFreshProjection($refused, $po, $specs);
        }

        $batchUuid = (string) Str::uuid();
        $affectedPos = $this->loadPosWithDocuments($applied['affected_po_ids']);
        $affectedPoSummaries = [];

        foreach ($applied['affected_po_ids'] as $affectedPoId) {
            $affectedPo = $affectedPos->get($affectedPoId);
            if (! $affectedPo) {
                continue;
            }

            array_push($affectedPoSummaries, ...$this->summarizeAndNotifyPurchasing(
                $affectedPo,
                $specs,
                array_values(array_unique($applied['updated_document_ids_by_po'][$affectedPoId] ?? [])),
                $applied['was_all_received_by_po'][$affectedPoId] ?? false,
                $batchUuid,
            ));
        }

        foreach ($specs as $docType => $spec) {
            $this->notifySuppliers($applied['updated_shipments'][$docType] ?? [], $docType, $spec['target'], $batchUuid, $po);
        }

        $projection = $po === null
            ? null
            : $this->progressCalculator->calculate($affectedPos->get((int) $po->id) ?? $po->fresh());

        return $this->batchResponse($applied['rows'], $affectedPoSummaries, $projection, $specs);
    }

    /**
     * @param  array<string, array{rows: array, target_status?: string, target?: string, reason?: ?string}>  $payloadByDocType
     * @return array<string, array{target: string, reason: string, rows: array<int, array<string, mixed>>}>
     */
    private function normalizeSpecs(array $payloadByDocType): array
    {
        if ($payloadByDocType === [] || count($payloadByDocType) > 4) {
            throw new BusinessRuleArgumentException(__('documents.sync.invalid_row_count'));
        }

        $specs = [];
        foreach ($payloadByDocType as $docType => $spec) {
            if (! in_array($docType, ShipmentDocument::DOC_TYPES, true)) {
                throw new BusinessRuleArgumentException(__('documents.sync.invalid_doc_type'));
            }

            $target = (string) ($spec['target_status'] ?? $spec['target'] ?? '');
            if (! in_array($target, self::ALLOWED_TARGETS[$docType] ?? [], true)) {
                throw new BusinessRuleArgumentException(__('documents.sync.invalid_target_status'));
            }

            $rows = $spec['rows'] ?? [];
            if ($rows === [] || count($rows) > 50) {
                throw new BusinessRuleArgumentException(__('documents.sync.invalid_row_count'));
            }

            $specs[$docType] = [
                'target' => $target,
                'reason' => trim((string) ($spec['reason'] ?? '')),
                'rows' => $this->normalizeRows($rows),
            ];
        }

        return $specs;
    }

    /**
     * Runs inside the transaction. Lock order: shipments, shipment_documents,
     * po_documents, attachments; every row is checked before the first write.
     *
     * @param  array<string, array{target: string, reason: string, rows: array<int, array<string, mixed>>}>  $specs
     * @return array{
     *     rows: array<int, array<string, mixed>>,
     *     affected_po_ids: array<int, int>,
     *     updated_document_ids_by_po: array<int, array<int, int>>,
     *     updated_shipments: array<string, array<int, array<int, Shipment>>>,
     *     was_all_received_by_po: array<int, bool>
     * }
     */
    private function applyBatch(?PurchaseOrder $po, array $specs, User $actor): array
    {
        $docTypes = array_keys($specs);
        $shipmentIds = $this->requestedShipmentIds($specs);

        $shipments = $this->lockShipments($shipmentIds);
        $this->authorizeReview($shipments, $actor);
        $documents = $this->lockShipmentDocuments($shipmentIds, $docTypes);

        $linkedPoIds = $this->linkedPoIdsByShipment($po, $shipmentIds, $shipments);
        $affectedPoIds = array_values(array_unique(array_merge($po ? [(int) $po->id] : [], ...array_values($linkedPoIds))));
        sort($affectedPoIds);

        $this->lockPoDocuments($affectedPoIds, $docTypes);
        $attachments = $this->lockLatestAttachments($documents);

        $plans = $this->planRows($specs, $shipments, $documents, $linkedPoIds, $attachments);
        $this->refuseUnlessAllApplicable($plans);

        $wasAllReceived = $this->loadPosWithDocuments($affectedPoIds)
            ->map(fn (PurchaseOrder $affectedPo): bool => (bool) ($this->progressCalculator->calculate($affectedPo)['all_received'] ?? false))
            ->all();

        $updatedDocumentIds = [];
        $updatedShipments = [];
        foreach ($specs as $docType => $spec) {
            $plansByShipment = collect($plans)->where('doc_type', $docType)->keyBy('shipment_id');

            foreach ($shipmentIds as $shipmentId) {
                $plan = $plansByShipment->get($shipmentId);
                if (! $plan || $plan['result'] !== 'updated') {
                    continue;
                }

                /** @var Shipment $shipment */
                $shipment = $shipments->get($shipmentId);
                $document = $this->documentFor($documents, $shipmentId, $docType) ?? $this->createLockedShipmentDocument($shipment, $docType);
                $this->writeStatus($document, $shipment, $plan['from'], $spec, $po, $actor);

                foreach ($linkedPoIds[$shipmentId] ?? [] as $affectedPoId) {
                    $updatedDocumentIds[$affectedPoId][] = (int) $document->id;
                }
                $updatedShipments[$docType][(int) $shipment->supplier_id][] = $shipment;
            }
        }

        PoDocument::recomputeAfterCommit(array_keys($updatedDocumentIds), $docTypes);

        return [
            'rows' => array_map(fn (array $plan): array => Arr::except($plan, 'shipment_id'), $plans),
            'affected_po_ids' => $affectedPoIds,
            'updated_document_ids_by_po' => $updatedDocumentIds,
            'updated_shipments' => $updatedShipments,
            'was_all_received_by_po' => $wasAllReceived,
        ];
    }

    /**
     * @param  array<string, array{target: string, reason: string, rows: array<int, array<string, mixed>>}>  $specs
     * @return array<int, int>
     */
    private function requestedShipmentIds(array $specs): array
    {
        return collect($specs)
            ->pluck('rows')
            ->flatten(1)
            ->pluck('shipment_id')
            ->filter(fn ($id) => is_int($id) && $id > 0)
            ->unique()
            ->sort()
            ->values()
            ->all();
    }

    /**
     * @param  array<int, int>  $shipmentIds
     * @return Collection<int, Shipment>
     */
    private function lockShipments(array $shipmentIds): Collection
    {
        return $shipmentIds === []
            ? collect()
            : Shipment::withTrashed()
                ->whereIn('id', $shipmentIds)
                ->orderBy('id')
                ->lockForUpdate()
                ->get()
                ->keyBy('id');
    }

    /** @param  Collection<int, Shipment>  $shipments */
    private function authorizeReview(Collection $shipments, User $actor): void
    {
        if ($shipments->isEmpty()) {
            Gate::forUser($actor)->authorize('reviewDocument', new Shipment);
        }

        foreach ($shipments as $shipment) {
            Gate::forUser($actor)->authorize('reviewDocument', $shipment);
        }
    }

    /**
     * @param  array<int, int>  $shipmentIds
     * @param  array<int, string>  $docTypes
     * @return Collection<int, ShipmentDocument>
     */
    private function lockShipmentDocuments(array $shipmentIds, array $docTypes): Collection
    {
        return $shipmentIds === []
            ? collect()
            : ShipmentDocument::query()
                ->whereIn('shipment_id', $shipmentIds)
                ->whereIn('doc_type', $docTypes)
                ->orderBy('shipment_id')
                ->orderBy('id')
                ->lockForUpdate()
                ->get();
    }

    /**
     * PO ids per shipment. A deleted shipment, or one that does not carry the
     * requested PO, has no entry and is refused as not linked.
     *
     * @param  array<int, int>  $shipmentIds
     * @param  Collection<int, Shipment>  $shipments
     * @return array<int, array<int, int>>
     */
    private function linkedPoIdsByShipment(?PurchaseOrder $po, array $shipmentIds, Collection $shipments): array
    {
        $itemsByShipment = $shipmentIds === []
            ? collect()
            : ShipmentItem::query()
                ->whereIn('shipment_id', $shipmentIds)
                ->orderBy('shipment_id')
                ->orderBy('id')
                ->get()
                ->groupBy('shipment_id');

        $linkedPoIds = [];
        foreach ($shipmentIds as $shipmentId) {
            $shipment = $shipments->get($shipmentId);
            if (! $shipment || $shipment->trashed()) {
                continue;
            }

            $poIds = $itemsByShipment->get($shipmentId, collect())
                ->pluck('purchase_order_id')
                ->filter()
                ->map(fn ($id) => (int) $id)
                ->unique()
                ->sort()
                ->values()
                ->all();

            if ($po === null || in_array((int) $po->id, $poIds, true)) {
                $linkedPoIds[$shipmentId] = $poIds;
            }
        }

        return $linkedPoIds;
    }

    /**
     * Locks the cached PO statuses by PO id and creates the missing rows.
     *
     * @param  array<int, int>  $poIds
     * @param  array<int, string>  $docTypes
     */
    private function lockPoDocuments(array $poIds, array $docTypes): void
    {
        $existing = PoDocument::query()
            ->whereIn('po_id', $poIds)
            ->whereIn('doc_type', $docTypes)
            ->orderBy('po_id')
            ->orderBy('id')
            ->lockForUpdate()
            ->get()
            ->keyBy(fn (PoDocument $document): string => "{$document->po_id}_{$document->doc_type}");

        foreach ($poIds as $poId) {
            foreach ($docTypes as $docType) {
                if ($existing->has("{$poId}_{$docType}")) {
                    continue;
                }

                $created = PoDocument::create([
                    'po_id' => $poId,
                    'doc_type' => $docType,
                    'status' => PoDocument::STATUSES[0],
                ]);
                PoDocument::query()->whereKey($created->id)->lockForUpdate()->first();
            }
        }
    }

    /**
     * @param  Collection<int, ShipmentDocument>  $documents
     * @return array<int, Attachment|null>
     */
    private function lockLatestAttachments(Collection $documents): array
    {
        $attachments = [];
        foreach ($documents as $document) {
            $attachments[$document->id] = Attachment::query()
                ->where('attachable_type', ShipmentDocument::class)
                ->where('attachable_id', $document->id)
                ->orderByDesc('created_at')
                ->orderByDesc('id')
                ->lockForUpdate()
                ->first();
        }

        return $attachments;
    }

    /** @param  Collection<int, ShipmentDocument>  $documents */
    private function documentFor(Collection $documents, int $shipmentId, string $docType): ?ShipmentDocument
    {
        return $documents->first(fn (ShipmentDocument $document): bool => (int) $document->shipment_id === $shipmentId && $document->doc_type === $docType);
    }

    /**
     * One plan per requested row, in request order, without writing anything.
     *
     * @param  array<string, array{target: string, reason: string, rows: array<int, array<string, mixed>>}>  $specs
     * @param  Collection<int, Shipment>  $shipments
     * @param  Collection<int, ShipmentDocument>  $documents
     * @param  array<int, array<int, int>>  $linkedPoIds
     * @param  array<int, Attachment|null>  $attachments
     * @return array<int, array<string, mixed>>
     */
    private function planRows(array $specs, Collection $shipments, Collection $documents, array $linkedPoIds, array $attachments): array
    {
        $plans = [];
        foreach ($specs as $docType => $spec) {
            foreach ($spec['rows'] as $row) {
                $shipmentId = $row['shipment_id'];
                $shipment = $shipmentId ? $shipments->get($shipmentId) : null;
                $document = $shipmentId ? $this->documentFor($documents, $shipmentId, $docType) : null;
                $attachment = $document ? ($attachments[$document->id] ?? null) : null;
                $currentStatus = $document->status ?? ShipmentDocument::STATUS_PENDING;

                [$result, $reasonCode] = $this->decideRow(
                    $row,
                    $spec['target'],
                    $spec['reason'],
                    $shipment && isset($linkedPoIds[$shipmentId]) ? $shipment : null,
                    $currentStatus,
                    $attachment,
                );
                $applicable = $reasonCode === null;

                $plans[] = [
                    'doc_type' => $docType,
                    'shipment' => $shipment ? (string) $shipment->hash : (string) $row['raw_shipment'],
                    'shipment_id' => $shipmentId,
                    'shipment_number' => $shipment?->shipment_number,
                    'result' => $result,
                    'reason_code' => $reasonCode,
                    'message' => $applicable ? null : __('documents.sync.reasons.'.$reasonCode),
                    'from' => $currentStatus,
                    'to' => $applicable ? $spec['target'] : null,
                    'current_status' => $applicable ? $spec['target'] : $currentStatus,
                    'current_attachment' => $attachment?->hash,
                ];
            }
        }

        return $plans;
    }

    /**
     * @param  array<string, mixed>  $row
     * @param  Shipment|null  $shipment  null when the shipment is missing or not linked
     * @return array{0: string, 1: ?string} result and refusal code
     */
    private function decideRow(array $row, string $target, string $reason, ?Shipment $shipment, string $currentStatus, ?Attachment $attachment): array
    {
        if (! $shipment) {
            return ['rejected', 'not_linked'];
        }

        if (! in_array($shipment->status, CustomsDocumentationProgressCalculator::ACTIVE_SHIPMENT_STATUSES, true)) {
            return ['rejected', 'invalid_shipment_status'];
        }

        if ($row['expected_status'] !== null && $currentStatus !== $row['expected_status']) {
            return ['stale', 'stale_status'];
        }

        $needsEvidence = in_array($target, CustomsDocumentationProgressCalculator::VERIFIED_STATUSES, true);
        $attachmentId = $attachment ? (int) $attachment->id : null;

        if ($needsEvidence
            && $row['expected_attachment_provided']
            && ($row['expected_attachment_invalid'] || $row['expected_attachment_id'] !== $attachmentId)) {
            return ['stale', 'stale_attachment'];
        }

        if ($currentStatus === $target) {
            return ['skipped', null];
        }

        if ($reason === '' && (PoDocument::STATUS_RANKS[$target] ?? 0) <= (PoDocument::STATUS_RANKS[$currentStatus] ?? 0)) {
            return ['rejected', 'reason_required'];
        }

        if ($needsEvidence && ! $attachment) {
            return ['rejected', 'missing_attachment'];
        }

        if ($needsEvidence && ! in_array($this->fileAccessGuard->classification($attachment), CustomsDocumentationProgressCalculator::VALID_EVIDENCE_CLASSIFICATIONS, true)) {
            return ['rejected', 'invalid_attachment'];
        }

        return ['updated', null];
    }

    /**
     * One refused row refuses the whole batch; stale rows answer 409.
     *
     * @param  array<int, array<string, mixed>>  $plans
     *
     * @throws PoShipmentDocumentBatchRefused
     */
    private function refuseUnlessAllApplicable(array $plans): void
    {
        $results = array_column($plans, 'result');
        $hasStale = in_array('stale', $results, true);
        if (! $hasStale && ! in_array('rejected', $results, true)) {
            return;
        }

        $rows = array_map(function (array $plan): array {
            if (in_array($plan['result'], ['updated', 'skipped'], true)) {
                $plan['result'] = 'not_applied';
                $plan['reason_code'] = null;
                $plan['message'] = __('documents.sync.reasons.not_applied');
                $plan['to'] = null;
                $plan['current_status'] = $plan['from'];
            }

            return Arr::except($plan, 'shipment_id');
        }, $plans);

        throw new PoShipmentDocumentBatchRefused(
            errorCode: $hasStale ? 'stale_state' : 'validation_failed',
            message: $hasStale ? __('documents.sync.batch_refused_stale') : __('documents.sync.batch_refused_invalid'),
            rows: $rows,
            httpStatus: $hasStale ? 409 : 422,
        );
    }

    private function createLockedShipmentDocument(Shipment $shipment, string $docType): ShipmentDocument
    {
        $document = ShipmentDocument::create([
            'shipment_id' => $shipment->id,
            'doc_type' => $docType,
            'status' => ShipmentDocument::STATUS_PENDING,
        ]);

        return ShipmentDocument::query()->whereKey($document->id)->lockForUpdate()->first() ?? $document;
    }

    /** @param  array{target: string, reason: string, rows: array<int, array<string, mixed>>}  $spec */
    private function writeStatus(ShipmentDocument $document, Shipment $shipment, string $from, array $spec, ?PurchaseOrder $po, User $actor): void
    {
        $notes = $document->notes;
        if ($spec['reason'] !== '') {
            $auditLine = sprintf(
                '[%s] %s (%s -> %s): %s',
                BusinessTime::now()->format('Y-m-d H:i:s'),
                $actor->name,
                $from,
                $spec['target'],
                $spec['reason'],
            );
            $notes = $notes !== null && trim($notes) !== '' ? $notes."\n".$auditLine : $auditLine;
        }

        $document->update([
            'status' => $spec['target'],
            'notes' => $notes,
        ]);

        Log::info('po.shipment_document.status_updated', [
            'actor_id' => $actor->id,
            'po_id' => $po?->id,
            'po_number' => $po?->po_number,
            'shipment_id' => $shipment->id,
            'shipment_number' => $shipment->shipment_number,
            'shipment_document_id' => $document->id,
            'doc_type' => $document->doc_type,
            'from_status' => $from,
            'to_status' => $spec['target'],
            'reason' => $spec['reason'] !== '' ? $spec['reason'] : null,
        ]);
    }

    /**
     * @param  array<int, int>  $poIds
     * @return Collection<int, PurchaseOrder>
     */
    private function loadPosWithDocuments(array $poIds): Collection
    {
        return PurchaseOrder::query()
            ->with(['creator', ...self::PROJECTION_RELATIONS])
            ->whereIn('id', $poIds)
            ->orderBy('id')
            ->get()
            ->keyBy('id');
    }

    /** @param  array<string, array{target: string, reason: string, rows: array<int, array<string, mixed>>}>  $specs */
    private function withFreshProjection(PoShipmentDocumentBatchRefused $refused, PurchaseOrder $po, array $specs): PoShipmentDocumentBatchRefused
    {
        $freshPo = PurchaseOrder::query()->with(self::PROJECTION_RELATIONS)->find($po->id) ?? $po;
        $projection = $this->progressCalculator->calculate($freshPo);

        return new PoShipmentDocumentBatchRefused(
            errorCode: $refused->errorCode,
            message: $refused->getMessage(),
            rows: $refused->rows,
            rowsState: $this->rowsState($projection, $specs),
            projection: $projection,
            httpStatus: $refused->httpStatus,
        );
    }

    /**
     * Row states are only returned when the batch covers a single document type.
     *
     * @param  array<string, mixed>|null  $projection
     * @param  array<string, array<string, mixed>>  $specs
     * @return array<int, array<string, mixed>>
     */
    private function rowsState(?array $projection, array $specs): array
    {
        return count($specs) === 1
            ? ($projection['documents'][array_key_first($specs)]['rows'] ?? [])
            : [];
    }

    /**
     * @param  array<string, array{target: string, reason: string, rows: array<int, array<string, mixed>>}>  $specs
     * @param  array<int, int>  $updatedDocumentIds
     * @return array<int, array<string, mixed>>
     */
    private function summarizeAndNotifyPurchasing(PurchaseOrder $po, array $specs, array $updatedDocumentIds, bool $wasAllReceived, string $batchUuid): array
    {
        $progress = $this->progressCalculator->calculate($po);
        $allReceived = (bool) ($progress['all_received'] ?? false);
        $summaries = [];

        foreach ($specs as $docType => $spec) {
            $poDocument = $po->documents->firstWhere('doc_type', $docType);

            $summaries[] = [
                'po_id' => (int) $po->id,
                'po_hash' => (string) $po->hash,
                'po_number' => (string) $po->po_number,
                'doc_type' => $docType,
                'po_document_status' => $poDocument->status ?? PoDocument::STATUSES[0],
                'all_received' => $allReceived,
                'all_verified' => (bool) ($progress['all_verified'] ?? false),
            ];

            if ($updatedDocumentIds !== [] && $po->creator) {
                $this->notifyDocumentUpdated($po, $po->creator, $poDocument, $docType, $spec['target'], $updatedDocumentIds, $batchUuid);
            }
        }

        if ($allReceived && ! $wasAllReceived && $po->creator) {
            $this->notifyAllDocumentsReceived($po, $po->creator, $updatedDocumentIds, $batchUuid);
        }

        return $summaries;
    }

    /** @param  array<int, int>  $updatedDocumentIds */
    private function notifyDocumentUpdated(PurchaseOrder $po, User $recipient, ?PoDocument $poDocument, string $docType, string $target, array $updatedDocumentIds, string $batchUuid): void
    {
        $this->notifications->send(
            $recipient,
            'document.status_updated',
            "document.status_updated:{$po->id}:{$docType}:{$target}:{$batchUuid}",
            'documents.copy.document_status_updated',
            'documents.notify.shipment_updated_body',
            route('purchasing.purchase-orders.show', $po, absolute: false),
            'file-check text-primary',
            [
                'category' => NotificationCategory::DOCUMENT,
                'document_id' => $poDocument?->id,
                'shipment_document_ids' => $updatedDocumentIds,
                'doc_type' => $docType,
                'status' => $target,
                'count' => count($updatedDocumentIds),
                'po_id' => $po->id,
                'po_number' => $po->po_number,
            ],
            [
                'po' => $po->po_number,
                'count' => count($updatedDocumentIds),
            ],
            [
                'document' => 'documents.notify.type_'.$docType,
                'status' => 'documents.notify.status_'.$target,
            ],
        );
    }

    /** @param  array<int, int>  $updatedDocumentIds */
    private function notifyAllDocumentsReceived(PurchaseOrder $po, User $recipient, array $updatedDocumentIds, string $batchUuid): void
    {
        $this->notifications->send(
            $recipient,
            'document.all_completed',
            "document.all_completed:{$po->id}:{$batchUuid}",
            'documents.copy.all_import_documents_complete',
            'documents.notify.completed_body',
            route('purchasing.purchase-orders.show', $po, absolute: false),
            'circle-check text-success',
            [
                'category' => NotificationCategory::DOCUMENT,
                'document_id' => null,
                'shipment_document_ids' => $updatedDocumentIds,
                'po_id' => $po->id,
                'po_number' => $po->po_number,
            ],
            ['po' => $po->po_number],
        );
    }

    /**
     * @param  array<int, array<string, mixed>>  $rows
     * @param  array<int, array<string, mixed>>  $affectedPoSummaries
     * @param  array<string, mixed>|null  $projection
     * @param  array<string, array<string, mixed>>  $specs
     * @return array<string, mixed>
     */
    private function batchResponse(array $rows, array $affectedPoSummaries, ?array $projection, array $specs): array
    {
        $updated = collect($rows)->where('result', 'updated')->count();
        $skipped = collect($rows)->where('result', 'skipped')->count();

        return [
            'success' => true,
            'message' => __('documents.sync.updated_success', [
                'updated' => $updated,
                'skipped' => $skipped,
            ]),
            'counts' => [
                'updated' => $updated,
                'skipped' => $skipped,
                'total' => count($rows),
            ],
            'rows' => $rows,
            'affected_pos' => $affectedPoSummaries,
            'rows_state' => $this->rowsState($projection, $specs),
            'projection' => $projection,
        ];
    }

    /**
     * One notification per supplier for the shipment documents changed in a batch.
     *
     * @param  array<int, array<int, Shipment>>  $shipmentsBySupplier
     */
    private function notifySuppliers(array $shipmentsBySupplier, string $docType, string $target, string $batchUuid, ?PurchaseOrder $po): void
    {
        foreach ($shipmentsBySupplier as $supplierId => $shipments) {
            $supplier = User::find($supplierId);
            if (! $supplier) {
                continue;
            }

            $url = count($shipments) === 1 || $po === null
                ? route('supplier.shipments.show', $shipments[0], absolute: false)
                : route('supplier.purchase-orders.show', $po, absolute: false);

            $this->notifications->send(
                $supplier,
                'shipment.document_status_updated',
                "shipment.document_status_updated:{$docType}:{$target}:{$batchUuid}:supplier:{$supplierId}",
                'documents.copy.document_status_updated',
                'documents.notify.supplier_shipment_updated_body',
                $url,
                'file-check text-primary',
                [
                    'category' => NotificationCategory::DOCUMENT,
                    'domain' => NotificationDomain::IMPORT,
                    'shipment_ids' => array_map(fn (Shipment $shipment) => (int) $shipment->id, $shipments),
                    'doc_type' => $docType,
                    'status' => $target,
                ],
                [
                    'shipment' => implode(', ', array_map(fn (Shipment $shipment) => (string) $shipment->shipment_number, $shipments)),
                ],
                [
                    'document' => 'documents.notify.type_'.$docType,
                    'status' => 'documents.notify.status_'.$target,
                ],
            );
        }
    }

    /**
     * @param  array<int, array<string, mixed>>  $rows
     * @return array<int, array{
     *     raw_shipment: string,
     *     shipment_id: ?int,
     *     expected_status: ?string,
     *     expected_attachment_provided: bool,
     *     expected_attachment_id: ?int,
     *     expected_attachment_invalid: bool
     * }>
     */
    private function normalizeRows(array $rows): array
    {
        $normalized = [];
        $seenShipmentIds = [];

        foreach ($rows as $row) {
            if (! is_array($row)) {
                throw new BusinessRuleArgumentException(__('documents.sync.invalid_row_payload'));
            }

            $rawShipment = isset($row['shipment']) ? trim((string) $row['shipment']) : '';
            $shipmentId = null;

            if ($rawShipment !== '' && ! ctype_digit($rawShipment)) {
                $shipmentId = HashidCodec::decode($rawShipment);
            }

            if ($shipmentId !== null) {
                if (isset($seenShipmentIds[$shipmentId])) {
                    throw new BusinessRuleArgumentException(__('documents.sync.duplicate_shipment_row'));
                }
                $seenShipmentIds[$shipmentId] = true;
            }

            $expectedStatus = isset($row['expected_status']) && is_string($row['expected_status']) && trim($row['expected_status']) !== ''
                ? trim($row['expected_status'])
                : null;

            $expectedAttachmentProvided = array_key_exists('expected_attachment', $row);
            $expectedAttachmentId = null;
            $expectedAttachmentInvalid = false;

            if ($expectedAttachmentProvided && $row['expected_attachment'] !== null && $row['expected_attachment'] !== '') {
                $rawAttachment = trim((string) $row['expected_attachment']);
                if (ctype_digit($rawAttachment)) {
                    $expectedAttachmentInvalid = true;
                } else {
                    $decodedAttachment = HashidCodec::decode($rawAttachment);
                    if ($decodedAttachment === null) {
                        $expectedAttachmentInvalid = true;
                    } else {
                        $expectedAttachmentId = $decodedAttachment;
                    }
                }
            }

            $normalized[] = [
                'raw_shipment' => $rawShipment,
                'shipment_id' => $shipmentId,
                'expected_status' => $expectedStatus,
                'expected_attachment_provided' => $expectedAttachmentProvided,
                'expected_attachment_id' => $expectedAttachmentId,
                'expected_attachment_invalid' => $expectedAttachmentInvalid,
            ];
        }

        return $normalized;
    }
}
