<?php

namespace App\Services;

use App\Enums\ShipmentStatus;
use App\Exceptions\BusinessRuleArgumentException;
use App\Exceptions\CommercialInvoiceRequiredException;
use App\Models\Attachment;
use App\Models\DocumentTimelineEvent;
use App\Models\FileInspection;
use App\Models\MaterialClaim;
use App\Models\PoDocument;
use App\Models\PrItemAward;
use App\Models\PurchaseOrder;
use App\Models\QuotationItem;
use App\Models\Shipment;
use App\Models\ShipmentDocument;
use App\Models\ShipmentItem;
use App\Models\ShipmentPreshipmentInspection;
use App\Models\User;
use App\Services\FileSecurity\FileInspectionService;
use App\Services\Procurement\PreshipmentInspectionService;
use App\Services\Procurement\ShipmentStateEngine;
use App\Services\Timeline\DocumentTimelineRecorder;
use App\Support\BusinessTime;
use App\Support\NotificationCategory;
use App\Support\Procurement\CustomsDocumentationProgressCalculator;
use App\Support\Procurement\ProcurementFeatures;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use InvalidArgumentException;
use Throwable;

class ShipmentService
{
    private const LEGACY_ONLY_ARRIVAL_MESSAGE = 'shipments.validation.legacy_only_arrival';

    // Bounded retry for InnoDB deadlocks (1213) between concurrent submissions.
    // Safe because submitShipment is the outermost transaction on every path,
    // its callback has no file or audit side effects, every attempt re-reads
    // and re-validates under fresh locks, and the notification is after-commit.
    private const SUBMIT_ATTEMPTS = 3;

    public function __construct(
        protected NotificationService $notifications,
        protected ?PreshipmentInspectionService $preshipment = null,
    ) {
        $this->preshipment ??= app(PreshipmentInspectionService::class);
    }

    /**
     * Calculate remaining quantity for a PO item.
     *
     * @return array{
     *     ordered: float,
     *     allocated: float,
     *     remaining: float,
     *     is_fully_allocated: bool
     * }
     */
    public function getItemDeliveryStatus(int $poId, int $quotationItemId): array
    {
        return PurchaseOrder::findOrFail($poId)->itemFulfillmentStatus($quotationItemId);
    }

    /**
     * A supplier may only ship awarded items at the Ready to Ship stage.
     * Callers pass an award read inside the shipment transaction, after the PO
     * lock, so isReadyToShip() queries the newest progress row fresh. Legacy POs
     * without awards have no progress and never reach this check.
     *
     * @throws BusinessRuleArgumentException
     */
    private function assertAwardReadyToShip(PrItemAward $award): void
    {
        if (! ProcurementFeatures::requireReadyToShipForShipment() || $award->isReadyToShip()) {
            return;
        }

        $award->loadMissing('prItem');

        throw new BusinessRuleArgumentException(__('shipments.guard_copy.material_not_ready_to_ship', [
            'material' => $award->prItem?->material_name ?? '#'.$award->id,
        ]));
    }

    /**
     * Create a new shipment in draft status.
     *
     * @param array{
     *     shipment_date?: string|null,
     *     estimated_arrival_date?: string|null,
     *     notes?: string|null,
     *     items?: array<int, array{purchase_order_id: int, quotation_item_id: int, shipped_qty: int, actual_weight_kg: numeric-string|float, notes?: string|null}>
     * } $data
     */
    public function createDraft(User $supplier, array $data = []): Shipment
    {
        return DB::transaction(fn (): Shipment => $this->persistDraftWithinTransaction($supplier, $data));
    }

    /**
     * Atomically create a shipment draft (plus staged Commercial Invoice / MTC uploads),
     * persist PSI snapshot/master opt-in, and optionally submit within one transaction
     * so failed submission rules never leave orphan drafts or stale master PSI data.
     *
     * @param  list<UploadedFile>  $mtcFiles
     * @return array{shipment: Shipment, commercial_invoice_required: bool, commercial_invoice_message: ?string}
     */
    public function createShipmentFromForm(
        User $supplier,
        array $data,
        bool $submit,
        ?UploadedFile $commercialInvoiceFile = null,
        array $mtcFiles = [],
    ): array {
        $inspections = app(FileInspectionService::class);
        $disk = Storage::disk('private');
        $stagedInvoice = null;
        $stagedMtc = [];
        $stagedPaths = [];
        $stagedInspectionIds = [];

        try {
            if ($commercialInvoiceFile !== null) {
                $path = 'attachments/'.now()->format('Y/m').'/'.$commercialInvoiceFile->hashName(); // biz-time:ignore storage path
                $stagedInvoice = ['path' => $path, ...$inspections->storeUpload($commercialInvoiceFile, 'shipment', $path, 'commercial_invoice_file')];
                $stagedPaths[] = $path;
                $stagedInspectionIds[] = $stagedInvoice['file_inspection_id'];
            }

            foreach (array_values($mtcFiles) as $index => $mtcFile) {
                $path = 'attachments/'.now()->format('Y/m').'/'.$mtcFile->hashName(); // biz-time:ignore storage path
                $stored = ['path' => $path, ...$inspections->storeUpload($mtcFile, 'mtc', $path, "mtc_files.{$index}")];
                $stagedMtc[] = $stored;
                $stagedPaths[] = $path;
                $stagedInspectionIds[] = $stored['file_inspection_id'];
            }

            return DB::transaction(function () use ($supplier, $data, $submit, $stagedInvoice, $stagedMtc): array {
                $shipment = $this->persistDraftWithinTransaction($supplier, $data);

                if ($stagedInvoice !== null) {
                    $invoiceDoc = $shipment->documents()
                        ->where('doc_type', ShipmentDocument::DOC_TYPE_INVOICE)
                        ->lockForUpdate()
                        ->first();

                    if ($invoiceDoc !== null) {
                        $invoiceDoc->attachments()->create([
                            'file_path' => $stagedInvoice['file_path'],
                            'file_name' => $stagedInvoice['file_name'],
                            'file_type' => $stagedInvoice['file_type'],
                            'file_inspection_id' => $stagedInvoice['file_inspection_id'],
                            'uploaded_by' => $supplier->id,
                        ]);

                        $invoiceDoc->update([
                            'document_number' => $data['invoice_number'] ?? $invoiceDoc->document_number,
                            'status' => $invoiceDoc->status === ShipmentDocument::STATUS_PENDING
                                ? (CustomsDocumentationProgressCalculator::INITIAL_UPLOAD_STATUS[$invoiceDoc->doc_type] ?? ShipmentDocument::STATUS_RECEIVED)
                                : $invoiceDoc->status,
                        ]);

                        $this->syncInvoiceNumberFromDocument($shipment, $invoiceDoc, $data['invoice_number'] ?? null);
                        PoDocument::syncFromShipmentDocument($invoiceDoc);
                    }
                }

                if ($stagedMtc !== []) {
                    foreach ($stagedMtc as $file) {
                        $shipment->attachments()->create([
                            'file_path' => $file['file_path'],
                            'file_name' => $file['file_name'],
                            'file_type' => $file['file_type'],
                            'file_inspection_id' => $file['file_inspection_id'],
                            'uploaded_by' => $supplier->id,
                        ]);
                    }
                }

                if (! $submit) {
                    return [
                        'shipment' => $shipment->fresh(['items', 'documents', 'preshipmentInspection']),
                        'commercial_invoice_required' => false,
                        'commercial_invoice_message' => null,
                    ];
                }

                return $this->submitShipmentWithinTransaction($shipment, $data, deferMissingInvoiceException: true);
            }, $submit ? self::SUBMIT_ATTEMPTS : 1);
        } catch (Throwable $exception) {
            if ($stagedPaths !== []) {
                $disk->delete($stagedPaths);
            }
            if ($stagedInspectionIds !== []) {
                FileInspection::whereIn('id', $stagedInspectionIds)->update([
                    'status' => 'ERROR',
                    'error_code' => 'publication_failed',
                ]);
            }

            throw $exception;
        }
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function persistDraftWithinTransaction(User $supplier, array $data = []): Shipment
    {
        $invoiceNumber = $this->nullableTrim($data['invoice_number'] ?? null);
        $supplierReference = $this->nullableTrim($data['supplier_reference'] ?? null);
        $replacement = $this->resolveReplacementFields($supplier, $data, (array) ($data['items'] ?? []));

        $shipment = Shipment::create([
            'shipment_number' => Shipment::generateShipmentNumber(),
            'supplier_id' => $supplier->id,
            'status' => Shipment::STATUS_DRAFT,
            'shipment_date' => $data['shipment_date'] ?? BusinessTime::today()->toDateString(),
            'estimated_arrival_date' => $data['estimated_arrival_date'] ?? BusinessTime::today()->addDays(14)->toDateString(),
            'invoice_number' => $invoiceNumber,
            'supplier_reference' => $supplierReference,
            'is_replacement' => $replacement['is_replacement'],
            'replacement_claim_id' => $replacement['replacement_claim_id'],
            'notes' => $data['notes'] ?? null,
            'created_by' => $supplier->id,
        ]);
        app(DocumentTimelineRecorder::class)->created(DocumentTimelineEvent::SUBJECT_SHIPMENT, $shipment, $supplier);

        // Create default 4 shipment documents
        foreach (ShipmentDocument::DOC_TYPES as $docType) {
            ShipmentDocument::create([
                'shipment_id' => $shipment->id,
                'doc_type' => $docType,
                'document_number' => $docType === 'invoice' ? $invoiceNumber : null,
                'status' => ShipmentDocument::STATUS_PENDING,
            ]);
        }

        if (! empty($data['items'])) {
            $this->syncDraftItemsWithinTransaction($shipment, $data['items']);
        }

        if (! empty($data['preshipment']) && is_array($data['preshipment'])) {
            $this->preshipment->persistForShipment($shipment, $supplier, $data['preshipment'], true);
        }

        return $shipment->fresh(['items', 'documents', 'preshipmentInspection']);
    }

    /**
     * Sync items on a draft shipment.
     *
     * @param  array<int, array{purchase_order_id: int, quotation_item_id: int, shipped_qty: int, actual_weight_kg: numeric-string|float, notes?: string|null}>  $items
     */
    public function syncDraftItems(Shipment $shipment, array $items): void
    {
        DB::transaction(function () use ($shipment, $items): void {
            $lockedShipment = Shipment::whereKey($shipment->id)->lockForUpdate()->firstOrFail();
            $this->syncDraftItemsWithinTransaction($lockedShipment, $items);
        });
    }

    /**
     * Apply draft item changes while the caller's transaction owns the
     * shipment row and every affected PurchaseOrder row.
     *
     * @param  array<int, array{purchase_order_id: int, quotation_item_id: int, shipped_qty: int, actual_weight_kg: numeric-string|float, notes?: string|null}>  $items
     */
    private function syncDraftItemsWithinTransaction(Shipment $shipment, array $items): void
    {
        if ($shipment->status !== Shipment::STATUS_DRAFT) {
            throw new InvalidArgumentException(__('shipments.guard_copy.modify_status', ['status' => $shipment->status]));
        }

        // Defense in depth: reject duplicate allocations for the same PO item within one shipment
        $duplicates = collect($items)
            ->groupBy(fn ($i) => (int) ($i['purchase_order_id'] ?? 0).':'.(int) ($i['quotation_item_id'] ?? 0))
            ->filter(fn ($group) => $group->count() > 1);

        if ($duplicates->isNotEmpty()) {
            throw new InvalidArgumentException(__('shipments.copy.duplicate_item_entries_detected_for_the_same_purchase_order_item_in_this_shipment'));
        }

        $existingPoIds = $shipment->items()->pluck('purchase_order_id');
        $poIds = collect($items)
            ->pluck('purchase_order_id')
            ->merge($existingPoIds)
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->sort()
            ->values()
            ->all();
        $pos = PurchaseOrder::with(['awards'])
            ->whereIn('id', $poIds)
            ->orderBy('id')
            ->lockForUpdate()
            ->get()
            ->keyBy('id');

        if ($pos->count() !== count($poIds)) {
            throw new InvalidArgumentException(__('shipments.copy.one_or_more_referenced_purchase_orders_could_not_be_found'));
        }

        // Validate supplier ownership on every PO
        foreach ($pos as $po) {
            if ((int) $po->supplier_id !== (int) $shipment->supplier_id) {
                throw new InvalidArgumentException(__('shipments.guard_copy.po_supplier', ['po' => $po->po_number, 'supplier' => $shipment->supplier_id]));
            }

            if ($po->hasLegacyOnlyArrivalState()) {
                throw new InvalidArgumentException(__(self::LEGACY_ONLY_ARRIVAL_MESSAGE));
            }

            if (ProcurementFeatures::requirePoAcknowledgementBeforeShipment() && ! $po->isAcknowledged()) {
                throw new BusinessRuleArgumentException(__('purchasing.po_ack.errors.acknowledgement_required_before_shipment', [
                    'po' => $po->po_number,
                ]));
            }

            $this->assertSalesContractHandshakeComplete($po);
        }

        $validatedItems = [];
        foreach ($items as $item) {
            $rawQty = $item['shipped_qty'] ?? $item['shipped_quantity'] ?? null;
            if ($rawQty === null || $rawQty === '') {
                throw new InvalidArgumentException(__('shipments.copy.shipped_quantity_must_be_greater_than_zero'));
            }

            if (! is_numeric($rawQty) || (float) $rawQty != (int) $rawQty || (int) $rawQty <= 0) {
                throw new InvalidArgumentException(__('shipments.copy.shipped_quantity_must_be_a_positive_integer'));
            }
            $shippedQty = (int) $rawQty;

            // Weight is a distinct physical measurement, never derived from the
            // piece count. `shipped_quantity` is a legacy *quantity* alias only.
            $rawWeight = $item['actual_weight_kg'] ?? null;
            if ($rawWeight === null || $rawWeight === '' || ! is_numeric($rawWeight) || (float) $rawWeight <= 0) {
                throw new InvalidArgumentException(__('shipments.copy.actual_weight_kg_must_be_supplied_explicitly_and_be_greater_than_zero'));
            }
            $actualWeightKg = round((float) $rawWeight, 4);

            $poId = (int) $item['purchase_order_id'];
            $qItemId = (int) $item['quotation_item_id'];
            $po = $pos->get($poId);

            if (! $po) {
                throw new InvalidArgumentException(__('shipments.errors.po_not_found', ['id' => $poId]));
            }

            // Cross-validate commercial source consistency
            $award = null;
            if ($po->awards()->exists()) {
                $award = PrItemAward::where('purchase_order_id', $poId)
                    ->where('quotation_item_id', $qItemId)
                    ->first();

                if (! $award) {
                    throw new InvalidArgumentException(__('shipments.guard_copy.item_po', ['item' => $qItemId, 'po' => $po->po_number]));
                }

                if ((int) $award->supplier_id !== (int) $shipment->supplier_id) {
                    throw new InvalidArgumentException(__('shipments.guard_copy.item_supplier', ['supplier' => $shipment->supplier_id]));
                }

                $this->assertAwardReadyToShip($award);
            } else {
                $isLegacyItem = DB::table('po_quotations')
                    ->join('quotation_items', 'quotation_items.quotation_id', '=', 'po_quotations.quotation_id')
                    ->where('po_quotations.po_id', $poId)
                    ->where('quotation_items.id', $qItemId)
                    ->exists();

                if (! $isLegacyItem) {
                    throw new InvalidArgumentException(__('shipments.guard_copy.item_po', ['item' => $qItemId, 'po' => $po->po_number]));
                }
            }

            $validatedItems[] = [
                'item' => $item,
                'po_id' => $poId,
                'award_id' => $award?->id,
                'shipped_qty' => $shippedQty,
                'actual_weight_kg' => $actualWeightKg,
            ];
        }

        $shipment->items()->delete();

        foreach ($validatedItems as $validatedItem) {
            $item = $validatedItem['item'];

            ShipmentItem::create([
                'shipment_id' => $shipment->id,
                'purchase_order_id' => $validatedItem['po_id'],
                'quotation_item_id' => (int) $item['quotation_item_id'],
                'pr_item_award_id' => $validatedItem['award_id'],
                'shipped_qty' => $validatedItem['shipped_qty'],
                'actual_weight_kg' => $validatedItem['actual_weight_kg'],
                'notes' => $item['notes'] ?? null,
            ]);
        }
    }

    /**
     * Update supplier-owned draft shipment metadata and line items atomically.
     */
    public function updateDraft(int|Shipment $shipment, User $supplier, array $data): Shipment
    {
        $shipmentId = $shipment instanceof Shipment ? $shipment->id : $shipment;

        return DB::transaction(function () use ($shipmentId, $supplier, $data) {
            $lockedShipment = Shipment::whereKey($shipmentId)->lockForUpdate()->firstOrFail();

            if ((int) $lockedShipment->supplier_id !== (int) $supplier->id) {
                throw new InvalidArgumentException(__('shipments.copy.this_shipment_does_not_belong_to_the_authenticated_supplier'));
            }

            if ($lockedShipment->status !== Shipment::STATUS_DRAFT) {
                throw new InvalidArgumentException(__('shipments.copy.only_draft_shipments_can_be_edited'));
            }

            $attributes = [
                'shipment_date' => $data['shipment_date'],
                'estimated_arrival_date' => $data['estimated_arrival_date'],
                'notes' => $data['notes'] ?? null,
            ];
            if (array_key_exists('invoice_number', $data)) {
                $trimmedInvoice = $this->nullableTrim($data['invoice_number']);
                if ($trimmedInvoice !== null || $lockedShipment->invoice_number === null) {
                    $attributes['invoice_number'] = $trimmedInvoice;
                }
            }
            if (array_key_exists('supplier_reference', $data)) {
                $attributes['supplier_reference'] = $this->nullableTrim($data['supplier_reference']);
            }
            if (array_key_exists('is_replacement', $data) || array_key_exists('replacement_claim_id', $data)) {
                $effectiveItems = array_key_exists('items', $data)
                    ? (array) $data['items']
                    : $lockedShipment->items()
                        ->get(['purchase_order_id'])
                        ->map(static fn ($item): array => ['purchase_order_id' => (int) $item->purchase_order_id])
                        ->all();
                $replacement = $this->resolveReplacementFields(
                    $supplier,
                    [
                        'is_replacement' => $data['is_replacement'] ?? $lockedShipment->is_replacement,
                        'replacement_claim_id' => array_key_exists('replacement_claim_id', $data)
                            ? $data['replacement_claim_id']
                            : $lockedShipment->replacement_claim_id,
                    ],
                    $effectiveItems,
                );
                $attributes['is_replacement'] = $replacement['is_replacement'];
                $attributes['replacement_claim_id'] = $replacement['replacement_claim_id'];
            }
            $lockedShipment->update($attributes);

            if (array_key_exists('invoice_number', $attributes)) {
                $lockedShipment->documents()
                    ->where('doc_type', ShipmentDocument::DOC_TYPE_INVOICE)
                    ->update(['document_number' => $attributes['invoice_number']]);
            }

            $this->syncDraftItems($lockedShipment, $data['items']);

            if (! empty($data['preshipment']) && is_array($data['preshipment'])) {
                $this->preshipment->persistForShipment($lockedShipment, $supplier, $data['preshipment'], true);
            }

            return $lockedShipment->fresh(['items', 'documents', 'preshipmentInspection']);
        });
    }

    /**
     * Update Pre-Shipment Inspection snapshot for a supplier-owned shipment.
     * Allowed while Draft (may also opt-in to update master) or Submitted
     * (snapshot only; real changes increment revision_count and notify Purchasing).
     * Arrived and Cancelled shipments are refused fail-closed.
     *
     * @param  array<string, mixed>  $data
     */
    public function updatePreshipment(int|Shipment $shipment, User $supplier, array $data): ?ShipmentPreshipmentInspection
    {
        $shipmentId = $shipment instanceof Shipment ? $shipment->id : $shipment;

        return DB::transaction(function () use ($shipmentId, $supplier, $data): ?ShipmentPreshipmentInspection {
            $lockedShipment = Shipment::query()->whereKey($shipmentId)->lockForUpdate()->firstOrFail();

            if ((int) $lockedShipment->supplier_id !== (int) $supplier->id) {
                throw new InvalidArgumentException(__('shipments.copy.this_shipment_does_not_belong_to_the_authenticated_supplier'));
            }

            if (! in_array($lockedShipment->status, [Shipment::STATUS_DRAFT, Shipment::STATUS_SUBMITTED], true)) {
                throw new BusinessRuleArgumentException(__('shipments.preshipment.status_refused'));
            }

            $poIds = $lockedShipment->items()
                ->pluck('purchase_order_id')
                ->map(fn ($id) => (int) $id)
                ->unique()
                ->sort()
                ->values()
                ->all();

            if ($poIds !== []) {
                $lockedPos = PurchaseOrder::query()
                    ->whereIn('id', $poIds)
                    ->orderBy('id')
                    ->lockForUpdate()
                    ->get();

                foreach ($lockedPos as $po) {
                    $this->assertSalesContractHandshakeComplete($po);
                }
            }

            $snapshot = $this->preshipment->persistForShipment(
                $lockedShipment,
                $supplier,
                $data,
                $lockedShipment->status === Shipment::STATUS_DRAFT
            );

            if ($lockedShipment->status === Shipment::STATUS_SUBMITTED && ($snapshot === null || ! $snapshot->isCompleteForSubmission())) {
                throw new BusinessRuleArgumentException(__('shipments.preshipment.required_to_submit'));
            }

            return $snapshot;
        });
    }

    /**
     * Submit and finalize a shipment with deterministic row locking and concurrency checks.
     *
     * @param array{
     *     shipment_date?: string|null,
     *     estimated_arrival_date?: string|null,
     *     notes?: string|null,
     *     items?: array<int, array{purchase_order_id: int, quotation_item_id: int, shipped_qty: int, actual_weight_kg: numeric-string|float, notes?: string|null}>
     * } $data
     *
     * @throws InvalidArgumentException
     */
    public function submitShipment(int|Shipment $shipment, array $data = []): Shipment
    {
        $shipmentId = $shipment instanceof Shipment ? $shipment->id : $shipment;

        $result = DB::transaction(function () use ($shipmentId, $data): array {
            /** @var Shipment|null $lockedShipment */
            $lockedShipment = Shipment::where('id', $shipmentId)->lockForUpdate()->first();
            if (! $lockedShipment) {
                throw new InvalidArgumentException(__('shipments.errors.not_found', ['id' => $shipmentId]));
            }

            return $this->submitShipmentWithinTransaction($lockedShipment, $data, deferMissingInvoiceException: false);
        }, self::SUBMIT_ATTEMPTS);

        return $result['shipment'];
    }

    /**
     * Validate and submit a locked draft shipment inside the caller's transaction.
     *
     * @param  array<string, mixed>  $data
     * @return array{shipment: Shipment, commercial_invoice_required: bool, commercial_invoice_message: ?string}
     */
    private function submitShipmentWithinTransaction(
        Shipment $lockedShipment,
        array $data = [],
        bool $deferMissingInvoiceException = false,
    ): array {
        if ($lockedShipment->status !== Shipment::STATUS_DRAFT) {
            throw new InvalidArgumentException(__('shipments.guard_copy.submit_status', ['number' => $lockedShipment->shipment_number, 'status' => $lockedShipment->status]));
        }

        // A locking read does not establish a REPEATABLE READ snapshot.
        // The first ordinary read must follow acquisition of every PO lock.
        $itemsData = $data['items'] ?? $lockedShipment->items()
            ->orderBy('id')->lockForUpdate()->get()->map(fn ($item) => [
                'purchase_order_id' => $item->purchase_order_id,
                'quotation_item_id' => $item->quotation_item_id,
                'shipped_qty' => $item->shipped_qty,
                'actual_weight_kg' => $item->actual_weight_kg,
                'notes' => $item->notes,
            ])->all();

        if (empty($itemsData)) {
            throw new InvalidArgumentException(__('shipments.copy.a_shipment_must_contain_at_least_one_item_allocation'));
        }

        // Defense in depth: disallow duplicate item entries within the same shipment request
        $duplicates = collect($itemsData)
            ->groupBy(fn ($i) => (int) ($i['purchase_order_id'] ?? 0).':'.(int) ($i['quotation_item_id'] ?? 0))
            ->filter(fn ($group) => $group->count() > 1);

        if ($duplicates->isNotEmpty()) {
            throw new InvalidArgumentException(__('shipments.copy.duplicate_item_entries_detected_for_the_same_purchase_order_item_in_this_shipment'));
        }

        $itemsData = collect($itemsData)
            ->sortBy(fn ($item) => sprintf(
                '%020d:%020d',
                (int) ($item['purchase_order_id'] ?? 0),
                (int) ($item['quotation_item_id'] ?? 0)
            ))
            ->values()
            ->all();

        // Lock all affected POs deterministically
        $poIds = collect($itemsData)->pluck('purchase_order_id')->unique()->sort()->values()->all();
        $lockedPos = PurchaseOrder::with(['awards'])->whereIn('id', $poIds)
            ->orderBy('id')
            ->lockForUpdate()
            ->get()
            ->keyBy('id');

        if ($lockedPos->count() !== count($poIds)) {
            throw new InvalidArgumentException(__('shipments.copy.one_or_more_referenced_purchase_orders_could_not_be_found'));
        }

        // Invariant 5: ONE SHIPMENT -> EXACTLY ONE SUPPLIER
        foreach ($lockedPos as $po) {
            if ((int) $po->supplier_id !== (int) $lockedShipment->supplier_id) {
                throw new InvalidArgumentException(__('shipments.guard_copy.multiple_suppliers', ['po' => $po->po_number]));
            }

            if (! in_array($po->status, ['active', 'overdue', 'waiting_qc'])) {
                throw new InvalidArgumentException(__('shipments.guard_copy.po_ineligible', ['po' => $po->po_number, 'status' => $po->status]));
            }

            if ($po->hasLegacyOnlyArrivalState()) {
                throw new InvalidArgumentException(__(self::LEGACY_ONLY_ARRIVAL_MESSAGE));
            }

            $this->assertSalesContractHandshakeComplete($po);
        }

        // Lock all quotation items deterministically
        $qItemIds = collect($itemsData)->pluck('quotation_item_id')->unique()->sort()->values()->all();
        $lockedQItems = QuotationItem::with('prItem')
            ->whereIn('id', $qItemIds)
            ->orderBy('id')
            ->lockForUpdate()
            ->get()
            ->keyBy('id');

        // Validate PSI and all item allocations BEFORE Commercial Invoice check so invalid
        // remaining_qty / Ready-to-Ship / PSI fails atomically and never leaves an orphan Draft.
        $this->preshipment->assertCompleteForSubmission($lockedShipment);

        // Values proven by the validation pass below, consumed verbatim by the
        // persistence pass. Re-deriving them a second time is how the
        // pcs -> kg fallback survived the first remediation.
        $verifiedItems = [];

        // Cross-validate source consistency and Invariant 7: SUM(active shipment quantities) <= ordered quantity
        foreach ($itemsData as $itemIndex => $itemAlloc) {
            $poId = (int) $itemAlloc['purchase_order_id'];
            $qItemId = (int) $itemAlloc['quotation_item_id'];

            $rawQty = $itemAlloc['shipped_qty'] ?? $itemAlloc['shipped_quantity'] ?? null;
            if ($rawQty === null || $rawQty === '') {
                throw new InvalidArgumentException(__('shipments.copy.shipped_quantity_must_be_greater_than_zero'));
            }
            if (! is_numeric($rawQty) || (float) $rawQty != (int) $rawQty || (int) $rawQty <= 0) {
                throw new InvalidArgumentException(__('shipments.copy.shipped_quantity_must_be_a_positive_integer'));
            }
            $shippedQty = (int) $rawQty;

            // Weight is a distinct physical measurement, never derived from the
            // piece count. `shipped_quantity` is a legacy *quantity* alias only.
            $rawWeight = $itemAlloc['actual_weight_kg'] ?? null;
            if ($rawWeight === null || $rawWeight === '' || ! is_numeric($rawWeight) || (float) $rawWeight <= 0) {
                throw new InvalidArgumentException(__('shipments.copy.actual_weight_kg_must_be_supplied_explicitly_and_be_greater_than_zero'));
            }
            $actualWeightKg = round((float) $rawWeight, 4);

            $po = $lockedPos->get($poId);
            if (! $po) {
                throw new InvalidArgumentException(__('shipments.errors.po_not_found', ['id' => $poId]));
            }

            // Cross-validate quotation item belongs to this PO (commercial consistency)
            $award = null;
            if ($po->awards()->exists()) {
                $award = PrItemAward::where('purchase_order_id', $poId)
                    ->where('quotation_item_id', $qItemId)
                    ->first();

                if (! $award) {
                    throw new InvalidArgumentException(__('shipments.guard_copy.item_po', ['item' => $qItemId, 'po' => $po->po_number]));
                }

                if ((int) $award->supplier_id !== (int) $lockedShipment->supplier_id) {
                    throw new InvalidArgumentException(__('shipments.guard_copy.item_supplier', ['supplier' => $lockedShipment->supplier_id]));
                }

                // The authoritative check: the PO row is locked here, and
                // updateProgress locks the PO first too, so a concurrent
                // progress change cannot slip between this read and commit.
                $this->assertAwardReadyToShip($award);
            } else {
                $isLegacyItem = DB::table('po_quotations')
                    ->join('quotation_items', 'quotation_items.quotation_id', '=', 'po_quotations.quotation_id')
                    ->where('po_quotations.po_id', $poId)
                    ->where('quotation_items.id', $qItemId)
                    ->exists();

                if (! $isLegacyItem) {
                    throw new InvalidArgumentException(__('shipments.guard_copy.item_po', ['item' => $qItemId, 'po' => $po->po_number]));
                }
            }

            $qItem = $lockedQItems->get($qItemId);
            if (! $qItem) {
                throw new InvalidArgumentException(__('shipments.guard_copy.item_missing', ['item' => $qItemId]));
            }

            // PO serialization precedes the consistent-read snapshot used by
            // fulfillment, including QC and claims. Do not lock another
            // draft's lines here: its submitter may already be waiting on PO.
            $fulfillment = $po->itemFulfillmentStatus($qItemId, $lockedShipment->id);
            $remainingQty = (int) $fulfillment['remaining_qty'];

            if ($shippedQty > $remainingQty) {
                throw new InvalidArgumentException(
                    __('shipments.guard_copy.quantity_remaining', ['qty' => $shippedQty, 'remaining' => $remainingQty, 'material' => $qItem->prItem?->material_name])
                );
            }

            $verifiedItems[$itemIndex] = [
                'purchase_order_id' => $poId,
                'quotation_item_id' => $qItemId,
                'pr_item_award_id' => $award?->id,
                'shipped_qty' => $shippedQty,
                'actual_weight_kg' => $actualWeightKg,
                'notes' => $itemAlloc['notes'] ?? null,
            ];
        }

        // E5 & E6: when the Commercial Invoice delivery gate is active, both
        // the invoice_number and the Commercial Invoice file must exist before
        // the shipment leaves draft. Checked after item/PSI validation so valid
        // drafts can be saved to attach the invoice file on shipment detail.
        if (ProcurementFeatures::requireCommercialInvoiceForShipment()) {
            if (trim((string) $lockedShipment->invoice_number) === '' || ! $this->hasCommercialInvoiceFile($lockedShipment)) {
                $missingInvoice = new CommercialInvoiceRequiredException;
                if (! $deferMissingInvoiceException) {
                    throw $missingInvoice;
                }

                return [
                    'shipment' => $lockedShipment->fresh(['items', 'documents', 'supplier', 'preshipmentInspection']),
                    'commercial_invoice_required' => true,
                    'commercial_invoice_message' => $missingInvoice->getMessage(),
                ];
            }
        }

        // Persist the verified items
        $lockedShipment->items()->delete();
        foreach ($verifiedItems as $verified) {
            ShipmentItem::create([
                'shipment_id' => $lockedShipment->id,
                'purchase_order_id' => $verified['purchase_order_id'],
                'quotation_item_id' => $verified['quotation_item_id'],
                'pr_item_award_id' => $verified['pr_item_award_id'],
                'shipped_qty' => $verified['shipped_qty'],
                'actual_weight_kg' => $verified['actual_weight_kg'],
                'notes' => $verified['notes'],
            ]);
        }

        // Update shipment to SUBMITTED
        $lockedShipment = app(ShipmentStateEngine::class)->transition(
            model: $lockedShipment,
            target: ShipmentStatus::SUBMITTED,
            metadata: [
                'attributes' => [
                    'submitted_at' => now(),
                    'shipment_date' => $data['shipment_date'] ?? $lockedShipment->shipment_date ?? BusinessTime::today()->toDateString(),
                    'estimated_arrival_date' => $data['estimated_arrival_date'] ?? $lockedShipment->estimated_arrival_date ?? BusinessTime::today()->addDays(14)->toDateString(),
                    'notes' => $data['notes'] ?? $lockedShipment->notes,
                ],
            ]
        );

        // The shipment now counts toward each PO's derived document status.
        PoDocument::recomputeAfterCommit($lockedPos->pluck('id')->all());

        // Notify purchasing team
        $purchasingUsers = User::where('role', 'purchasing')->where('is_active', true)->get();
        $poNumbers = $lockedPos->pluck('po_number')->implode(', ');
        $this->notifications->send(
            $purchasingUsers,
            'shipment.submitted',
            "shipment.submitted:{$lockedShipment->id}",
            'shipments.copy.new_shipment_submitted',
            'shipments.notify.submitted_body',
            route('purchasing.purchase-orders.show', $lockedPos->first(), absolute: false),
            'truck text-primary',
            [
                'category' => NotificationCategory::OTHER,
                'shipment_id' => $lockedShipment->id,
                'shipment_number' => $lockedShipment->shipment_number,
            ],
            ['supplier' => $lockedShipment->supplier->name, 'shipment' => $lockedShipment->shipment_number, 'po' => $poNumbers],
        );

        return [
            'shipment' => $lockedShipment->fresh(['items', 'documents', 'supplier', 'preshipmentInspection']),
            'commercial_invoice_required' => false,
            'commercial_invoice_message' => null,
        ];
    }

    /**
     * Resolve and authorize replacement shipment flags against supplier ownership and included POs.
     *
     * @param  array<string, mixed>  $data
     * @param  array<int, array<string, mixed>>  $items
     * @return array{is_replacement: bool, replacement_claim_id: ?int}
     */
    private function resolveReplacementFields(User $supplier, array $data, array $items): array
    {
        $isReplacement = filter_var($data['is_replacement'] ?? false, FILTER_VALIDATE_BOOLEAN);
        if (! $isReplacement) {
            return [
                'is_replacement' => false,
                'replacement_claim_id' => null,
            ];
        }

        $rawClaim = $data['replacement_claim_id'] ?? null;
        if ($rawClaim === null || trim((string) $rawClaim) === '') {
            return [
                'is_replacement' => true,
                'replacement_claim_id' => null,
            ];
        }

        $claim = is_int($rawClaim) || ctype_digit((string) $rawClaim)
            ? MaterialClaim::query()->find((int) $rawClaim)
            : (new MaterialClaim)->resolveRouteBinding((string) $rawClaim);

        if (! $claim instanceof MaterialClaim || (int) $claim->supplier_id !== (int) $supplier->id) {
            throw new BusinessRuleArgumentException(__('shipments.replacement.invalid_claim'));
        }

        $itemPoIds = collect($items)
            ->pluck('purchase_order_id')
            ->filter()
            ->map(static fn ($id): int => (int) $id)
            ->unique()
            ->all();

        if ($itemPoIds !== [] && ! in_array((int) $claim->po_id, $itemPoIds, true)) {
            throw new BusinessRuleArgumentException(__('shipments.replacement.claim_po_mismatch'));
        }

        return [
            'is_replacement' => true,
            'replacement_claim_id' => (int) $claim->id,
        ];
    }

    /**
     * Cancel an active or draft shipment and release its reserved allocation.
     */
    public function cancelShipment(int|Shipment $shipment, User $user): Shipment
    {
        $shipmentId = $shipment instanceof Shipment ? $shipment->id : $shipment;

        return DB::transaction(function () use ($shipmentId) {
            /** @var Shipment|null $lockedShipment */
            $lockedShipment = Shipment::where('id', $shipmentId)->lockForUpdate()->first();
            if (! $lockedShipment) {
                throw new InvalidArgumentException(__('shipments.errors.not_found', ['id' => $shipmentId]));
            }

            if ($lockedShipment->status === Shipment::STATUS_ARRIVED) {
                throw new InvalidArgumentException(__('shipments.copy.cannot_cancel_a_shipment_that_has_already_arrived'));
            }

            if ($lockedShipment->status === Shipment::STATUS_CANCELLED) {
                return $lockedShipment;
            }

            $lockedShipment = app(ShipmentStateEngine::class)->transition(
                model: $lockedShipment,
                target: ShipmentStatus::CANCELLED
            );

            // A cancelled shipment no longer counts toward the derived PO document status.
            PoDocument::recomputeAfterCommit($lockedShipment->items()->pluck('purchase_order_id')->all());

            return $lockedShipment->fresh(['items']);
        });
    }

    /**
     * Confirm physical arrival for a shipment.
     *
     * @param  array{actual_arrival_date?: string|null}  $options
     */
    public function confirmArrival(
        int|Shipment $shipment,
        User $purchasingUser,
        array $options = []
    ): Shipment {
        $shipmentId = $shipment instanceof Shipment ? $shipment->id : $shipment;

        return DB::transaction(function () use ($shipmentId, $purchasingUser, $options) {
            /** @var Shipment|null $lockedShipment */
            $lockedShipment = Shipment::with(['items.purchaseOrder', 'supplier'])->where('id', $shipmentId)->lockForUpdate()->first();
            if (! $lockedShipment) {
                throw new InvalidArgumentException(__('shipments.errors.not_found', ['id' => $shipmentId]));
            }

            if ($lockedShipment->status !== Shipment::STATUS_SUBMITTED) {
                throw new InvalidArgumentException(__('shipments.guard_copy.arrival_status', ['status' => $lockedShipment->status]));
            }

            $arrivalDate = $options['actual_arrival_date'] ?? BusinessTime::today()->toDateString();

            $lockedShipment = app(ShipmentStateEngine::class)->transition(
                model: $lockedShipment,
                target: ShipmentStatus::ARRIVED,
                actor: $purchasingUser,
                metadata: [
                    'attributes' => [
                        'actual_arrival_date' => $arrivalDate,
                    ],
                ]
            );
            $lockedShipment->loadMissing(['items.purchaseOrder', 'supplier']);

            // Update associated POs under deterministic locks.
            $poIds = $lockedShipment->items
                ->pluck('purchase_order_id')
                ->unique()
                ->sort()
                ->values()
                ->all();
            $pos = PurchaseOrder::query()
                ->whereIn('id', $poIds)
                ->orderBy('id')
                ->lockForUpdate()
                ->get();
            foreach ($pos as $po) {
                $po->update([
                    'actual_arrival' => $arrivalDate,
                ]);
                $po->reconcileOperationalStatus();

                // Notify QC team for inspection
                $qcUsers = User::where('role', 'qc')->where('is_active', true)->get();
                $this->notifications->send(
                    $qcUsers,
                    'po.material_arrived',
                    "shipment.arrived:{$lockedShipment->id}:po:{$po->id}",
                    'shipments.notify.arrived_title',
                    'shipments.notify.arrived_body',
                    route('qc.inspections.create', $po, absolute: false),
                    'package text-warning',
                    [
                        'category' => NotificationCategory::OTHER,
                        'po_id' => $po->id,
                        'po_number' => $po->po_number,
                        'shipment_id' => $lockedShipment->id,
                    ],
                    ['po' => $po->po_number, 'shipment' => $lockedShipment->shipment_number],
                );
            }

            return $lockedShipment->fresh(['items', 'documents']);
        });
    }

    /**
     * Upload or update a shipment document attachment.
     */
    public function uploadDocument(
        ShipmentDocument $document,
        UploadedFile $file,
        User $user,
        ?string $documentNumber = null
    ): Attachment {
        $document->loadMissing('shipment');
        if (! $document->shipment || (int) $document->shipment->supplier_id !== (int) $user->id) {
            throw new InvalidArgumentException(__('shipments.copy.this_shipment_document_does_not_belong_to_the_authenticated_supplier'));
        }

        $this->assertDocumentUploadAllowed($document, $document->shipment);

        $path = 'attachments/'.now()->format('Y/m').'/'.$file->hashName(); // biz-time:ignore storage path

        $disk = Storage::disk('private');
        $stored = app(FileInspectionService::class)->storeUpload($file, 'shipment', $path, 'file');

        try {
            return DB::transaction(function () use ($document, $documentNumber, $stored, $user) {
                $lockedShipment = Shipment::query()->whereKey($document->shipment_id)->lockForUpdate()->firstOrFail();
                $lockedDocument = ShipmentDocument::query()
                    ->where('shipment_id', $lockedShipment->id)
                    ->whereKey($document->id)
                    ->lockForUpdate()
                    ->firstOrFail();

                if ((int) $lockedShipment->supplier_id !== (int) $user->id) {
                    throw new InvalidArgumentException(__('shipments.copy.this_shipment_document_does_not_belong_to_the_authenticated_supplier'));
                }

                $this->assertDocumentUploadAllowed($lockedDocument, $lockedShipment);

                $priorCount = $lockedDocument->attachments()->count();

                $attachment = $lockedDocument->attachments()->create([
                    'file_path' => $stored['file_path'],
                    'file_name' => $stored['file_name'],
                    'file_type' => $stored['file_type'],
                    'file_inspection_id' => $stored['file_inspection_id'],
                    'uploaded_by' => $user->id,
                ]);

                // First file enters the doc type's workflow; a replacement file
                // keeps the reviewed status (verify checks the latest attachment).
                $lockedDocument->update([
                    'document_number' => $documentNumber ?? $lockedDocument->document_number,
                    'status' => $lockedDocument->status === ShipmentDocument::STATUS_PENDING
                        ? (CustomsDocumentationProgressCalculator::INITIAL_UPLOAD_STATUS[$lockedDocument->doc_type] ?? ShipmentDocument::STATUS_RECEIVED)
                        : $lockedDocument->status,
                    ...$this->revisionAttributes($priorCount),
                ]);

                $this->syncInvoiceNumberFromDocument($lockedShipment, $lockedDocument, $documentNumber);
                PoDocument::syncFromShipmentDocument($lockedDocument);

                if ($priorCount > 0) {
                    DB::afterCommit(fn () => $this->notifyDocumentRevised($lockedShipment, [$lockedDocument]));
                }

                return $attachment;
            });
        } catch (Throwable $exception) {
            $disk->delete($path);
            FileInspection::whereKey($stored['file_inspection_id'])->update([
                'status' => 'ERROR',
                'error_code' => 'publication_failed',
            ]);

            throw $exception;
        }
    }

    /**
     * Batch upload multiple documents for a shipment atomically.
     * All files are inspected first. If any file fails admission or the transaction rolls back,
     * all stored files on disk are deleted and their inspections set to ERROR.
     *
     * @param  array<int, array{doc_type: string, file: UploadedFile, document_number?: ?string}>  $documentsData
     * @return list<Attachment>
     */
    public function uploadDocumentsBatch(
        Shipment $shipment,
        array $documentsData,
        User $user
    ): array {
        if ((int) $shipment->supplier_id !== (int) $user->id) {
            throw new InvalidArgumentException(__('shipments.copy.this_shipment_document_does_not_belong_to_the_authenticated_supplier'));
        }

        if ($shipment->status === Shipment::STATUS_CANCELLED) {
            throw new InvalidArgumentException(__('shipments.guard_copy.cancelled_document_upload'));
        }

        if ($documentsData === [] || count($documentsData) > 4) {
            throw new InvalidArgumentException(__('documents.sync.invalid_row_count'));
        }

        $existingDocs = $shipment->documents()->whereIn('doc_type', array_column($documentsData, 'doc_type'))->get()->keyBy('doc_type');
        foreach ($documentsData as $item) {
            $existing = $existingDocs->get($item['doc_type']);
            if ($existing && in_array($existing->status, [ShipmentDocument::STATUS_VERIFIED, ShipmentDocument::STATUS_DONE], true)) {
                throw new InvalidArgumentException(__('shipments.guard_copy.final_document_upload'));
            }
        }

        $inspections = app(FileInspectionService::class);
        $disk = Storage::disk('private');
        $stored = [];

        try {
            foreach (array_values($documentsData) as $index => $item) {
                $file = $item['file'];
                $path = 'attachments/'.now()->format('Y/m').'/'.$file->hashName(); // biz-time:ignore storage path
                $stored[] = [
                    'path' => $path,
                    'doc_type' => $item['doc_type'],
                    'document_number' => $item['document_number'] ?? null,
                    ...$inspections->storeUpload($file, 'shipment', $path, "documents.{$index}.file"),
                ];
            }

            return DB::transaction(function () use ($shipment, $stored, $user) {
                $lockedShipment = Shipment::query()->whereKey($shipment->id)->lockForUpdate()->firstOrFail();
                if ((int) $lockedShipment->supplier_id !== (int) $user->id) {
                    throw new InvalidArgumentException(__('shipments.copy.this_shipment_document_does_not_belong_to_the_authenticated_supplier'));
                }
                if ($lockedShipment->status === Shipment::STATUS_CANCELLED) {
                    throw new InvalidArgumentException(__('shipments.guard_copy.cancelled_document_upload'));
                }

                $lockedDocs = ShipmentDocument::query()
                    ->where('shipment_id', $lockedShipment->id)
                    ->whereIn('doc_type', array_column($stored, 'doc_type'))
                    ->lockForUpdate()
                    ->get()
                    ->keyBy('doc_type');

                $attachments = [];
                $revisedDocuments = [];
                foreach ($stored as $item) {
                    $docType = $item['doc_type'];
                    /** @var ShipmentDocument|null $lockedDocument */
                    $lockedDocument = $lockedDocs->get($docType);

                    if (! $lockedDocument) {
                        $lockedDocument = ShipmentDocument::create([
                            'shipment_id' => $lockedShipment->id,
                            'doc_type' => $docType,
                            'status' => ShipmentDocument::STATUS_PENDING,
                        ]);
                        $lockedDocument = ShipmentDocument::query()
                            ->whereKey($lockedDocument->id)
                            ->lockForUpdate()
                            ->first() ?? $lockedDocument;
                        $lockedDocs->put($docType, $lockedDocument);
                    }

                    $this->assertDocumentUploadAllowed($lockedDocument, $lockedShipment);

                    $priorCount = $lockedDocument->attachments()->count();

                    $attachment = $lockedDocument->attachments()->create([
                        'file_path' => $item['file_path'],
                        'file_name' => $item['file_name'],
                        'file_type' => $item['file_type'],
                        'file_inspection_id' => $item['file_inspection_id'],
                        'uploaded_by' => $user->id,
                    ]);

                    $lockedDocument->update([
                        'document_number' => $item['document_number'] ?? $lockedDocument->document_number,
                        'status' => $lockedDocument->status === ShipmentDocument::STATUS_PENDING
                            ? (CustomsDocumentationProgressCalculator::INITIAL_UPLOAD_STATUS[$lockedDocument->doc_type] ?? ShipmentDocument::STATUS_RECEIVED)
                            : $lockedDocument->status,
                        ...$this->revisionAttributes($priorCount),
                    ]);

                    $this->syncInvoiceNumberFromDocument($lockedShipment, $lockedDocument, $item['document_number'] ?? null);
                    PoDocument::syncFromShipmentDocument($lockedDocument);

                    if ($priorCount > 0) {
                        $revisedDocuments[] = $lockedDocument;
                    }

                    $attachments[] = $attachment;
                }

                if ($revisedDocuments !== []) {
                    DB::afterCommit(fn () => $this->notifyDocumentRevised($lockedShipment, $revisedDocuments));
                }

                return $attachments;
            });
        } catch (Throwable $exception) {
            foreach ($stored as $item) {
                $disk->delete($item['path']);
                FileInspection::whereKey($item['file_inspection_id'])->update([
                    'status' => 'ERROR',
                    'error_code' => 'publication_failed',
                ]);
            }

            throw $exception;
        }
    }

    /**
     * Mission 05 (Q6B): append MTC files to the owner's shipment. Allowed only
     * while Draft or Submitted (fail-closed allow-list; Arrived/Cancelled and
     * any other status are refused, T-6). Files are inspected with the 'mtc'
     * profile before the transaction and removed again if it fails.
     *
     * @param  list<UploadedFile>  $files
     * @return list<Attachment>
     */
    public function uploadMtc(int|Shipment $shipment, array $files, User $user): array
    {
        $shipmentId = $shipment instanceof Shipment ? $shipment->id : $shipment;
        $current = Shipment::query()->findOrFail($shipmentId);
        $this->assertMtcChangeAllowed($current, $user, Shipment::MTC_UPLOAD_STATUSES);

        $inspections = app(FileInspectionService::class);
        $stored = [];
        try {
            foreach (array_values($files) as $index => $file) {
                $path = 'attachments/'.now()->format('Y/m').'/'.$file->hashName(); // biz-time:ignore storage path
                $stored[] = ['path' => $path, ...$inspections->storeUpload($file, 'mtc', $path, "mtc_files.{$index}")];
            }

            return DB::transaction(function () use ($shipmentId, $stored, $user) {
                $locked = Shipment::query()->whereKey($shipmentId)->lockForUpdate()->firstOrFail();
                $this->assertMtcChangeAllowed($locked, $user, Shipment::MTC_UPLOAD_STATUSES);

                return array_map(fn (array $file) => $locked->attachments()->create([
                    'file_path' => $file['file_path'],
                    'file_name' => $file['file_name'],
                    'file_type' => $file['file_type'],
                    'file_inspection_id' => $file['file_inspection_id'],
                    'uploaded_by' => $user->id,
                ]), $stored);
            });
        } catch (Throwable $exception) {
            foreach ($stored as $file) {
                Storage::disk('private')->delete($file['path']);
                FileInspection::whereKey($file['file_inspection_id'])->update(['status' => 'ERROR', 'error_code' => 'publication_failed']);
            }

            throw $exception;
        }
    }

    /**
     * Remove one MTC file while the shipment is still a Draft (Submitted
     * shipments are append-only). The attachment must belong to this shipment
     * (anti-IDOR); the file is deleted only after the row removal commits.
     */
    public function removeMtc(int|Shipment $shipment, int|Attachment $attachment, User $user): void
    {
        $shipmentId = $shipment instanceof Shipment ? $shipment->id : $shipment;
        $attachmentId = $attachment instanceof Attachment ? $attachment->id : $attachment;

        DB::transaction(function () use ($shipmentId, $attachmentId, $user) {
            $locked = Shipment::query()->whereKey($shipmentId)->lockForUpdate()->firstOrFail();
            $this->assertMtcChangeAllowed($locked, $user, Shipment::MTC_DELETE_STATUSES);

            /** @var Attachment $file */
            $file = $locked->attachments()->whereKey($attachmentId)->lockForUpdate()->firstOrFail();
            $path = $file->file_path;
            $file->delete();

            DB::afterCommit(fn () => Storage::disk('private')->delete($path));
        });
    }

    /**
     * @param  list<string>  $allowedStatuses
     */
    private function assertMtcChangeAllowed(Shipment $shipment, User $user, array $allowedStatuses): void
    {
        if ((int) $shipment->supplier_id !== (int) $user->id) {
            throw new InvalidArgumentException(__('shipments.copy.this_shipment_document_does_not_belong_to_the_authenticated_supplier'));
        }

        if (! in_array($shipment->status, $allowedStatuses, true)) {
            throw new InvalidArgumentException(__($shipment->status === Shipment::STATUS_SUBMITTED
                ? 'shipments.mtc.submitted_append_only'
                : 'shipments.mtc.status_refused'));
        }
    }

    private function assertDocumentUploadAllowed(ShipmentDocument $document, Shipment $shipment): void
    {
        if ($shipment->status === Shipment::STATUS_CANCELLED) {
            throw new InvalidArgumentException(__('shipments.guard_copy.cancelled_document_upload'));
        }

        if (in_array($document->status, [ShipmentDocument::STATUS_VERIFIED, ShipmentDocument::STATUS_DONE], true)) {
            throw new InvalidArgumentException(__('shipments.guard_copy.final_document_upload'));
        }
    }

    /**
     * D4/E1: a handshake PO (sales_contract_status set) needs the Purchasing
     * signed sales contract and a supplier acknowledgement before shipping.
     * Legacy POs (no handshake) pass unchanged.
     *
     * @throws BusinessRuleArgumentException
     */
    private function assertSalesContractHandshakeComplete(PurchaseOrder $po): void
    {
        if (! ProcurementFeatures::requireSalesContractBeforeShipment() || ! $po->requiresSalesContractHandshake()) {
            return;
        }

        if (! $po->hasSignedSalesContract()) {
            throw new BusinessRuleArgumentException(__('purchasing.po_ack.errors.signed_sales_contract_required_before_shipment', [
                'po' => $po->po_number,
            ]));
        }

        if (! $po->isAcknowledged()) {
            throw new BusinessRuleArgumentException(__('purchasing.po_ack.errors.acknowledgement_required_before_shipment', [
                'po' => $po->po_number,
            ]));
        }
    }

    private function hasCommercialInvoiceFile(Shipment $shipment): bool
    {
        return $shipment->documents()
            ->where('doc_type', ShipmentDocument::DOC_TYPE_INVOICE)
            ->whereHas('attachments')
            ->exists();
    }

    /**
     * E10: a file uploaded on top of an existing one is a revision.
     *
     * @return array<string, mixed>
     */
    private function revisionAttributes(int $priorAttachmentCount): array
    {
        if ($priorAttachmentCount < 1) {
            return [];
        }

        return [
            'revision_count' => $priorAttachmentCount,
            'last_revised_at' => BusinessTime::now(),
        ];
    }

    /**
     * E6: the Commercial Invoice reference and shipments.invoice_number stay equal.
     */
    private function syncInvoiceNumberFromDocument(Shipment $shipment, ShipmentDocument $document, ?string $documentNumber): void
    {
        $number = $this->nullableTrim($documentNumber);
        if ($document->doc_type !== ShipmentDocument::DOC_TYPE_INVOICE || $number === null || $number === $shipment->invoice_number) {
            return;
        }

        $shipment->update(['invoice_number' => $number]);
    }

    /**
     * @param  list<ShipmentDocument>  $documents
     */
    private function notifyDocumentRevised(Shipment $shipment, array $documents): void
    {
        $purchasingUsers = User::where('role', 'purchasing')->where('is_active', true)->get();
        if ($purchasingUsers->isEmpty()) {
            return;
        }

        $shipment->loadMissing('supplier');
        $docTypes = collect($documents)->pluck('doc_type')->unique()->values()->all();
        $revision = collect($documents)->max(fn (ShipmentDocument $doc) => (int) $doc->revision_count);

        $this->notifications->send(
            $purchasingUsers,
            'shipment.document_revised',
            "shipment.document_revised:{$shipment->id}:".implode(',', $docTypes).':'.$revision,
            'shipments.notify.document_revised_title',
            'shipments.notify.document_revised_body',
            route('purchasing.shipments.show', $shipment, absolute: false),
            'file-pen-line text-warning',
            [
                'category' => NotificationCategory::OTHER,
                'shipment_id' => $shipment->id,
                'shipment_number' => $shipment->shipment_number,
                'doc_types' => $docTypes,
            ],
            ['supplier' => $shipment->supplier?->name ?? '-', 'shipment' => $shipment->shipment_number, 'revision' => $revision],
        );
    }

    private function nullableTrim(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }

        $trimmed = trim((string) $value);

        return $trimmed === '' ? null : $trimmed;
    }
}
