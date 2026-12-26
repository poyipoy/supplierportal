<?php

namespace App\Services\Procurement;

use App\Enums\PurchaseRequisitionStatus;
use App\Enums\QuotationStatus;
use App\Exceptions\ProcurementAvailabilityException;
use App\Models\Attachment;
use App\Models\DocumentTimelineEvent;
use App\Models\ExchangeRate;
use App\Models\PrItem;
use App\Models\PurchaseRequisition;
use App\Models\Quotation;
use App\Models\QuotationItem;
use App\Services\FileSecurity\FileAccessGuard;
use App\Services\FileSecurity\FileInspectionService;
use App\Services\Materials\MaterialWeightCalculator;
use App\Services\Negotiation\AuditContext;
use App\Services\Negotiation\OfferVersionRecorder;
use App\Services\Timeline\DocumentTimelineRecorder;
use App\Support\Materials\DimensionRange;
use App\Support\Procurement\ProcurementFeatures;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

class QuotationSubmissionService
{
    public function __construct(
        private readonly MaterialWeightCalculator $weightCalculator,
        private readonly OfferVersionRecorder $versions,
    ) {}

    /**
     * Persist a draft or submitted quotation with row-level locks, MTC handling, and notifications.
     */
    public function save(
        Request $request,
        PurchaseRequisition $pr,
        int|string $prId,
        array $validated,
        bool $allUnavailable,
    ) {
        $quotation = Quotation::where('pr_id', $prId)
            ->where('supplier_id', auth()->id())
            ->first();

        if ($quotation && ! $quotation->canBeRevisedBySupplier()) {
            if ($request->expectsJson()) {
                throw ValidationException::withMessages([
                    'items' => __('supplier.copy.this_quotation_has_already_been_submitted_and_cannot_be_changed'),
                ]);
            }

            return redirect()->route('supplier.quotations.show', $quotation)
                ->with('error', __('supplier.copy.this_quotation_has_already_been_submitted_and_cannot_be_changed'));
        }

        $newlyCreatedFiles = [];

        try {
            DB::beginTransaction();

            $pr = PurchaseRequisition::whereKey($pr->id)->lockForUpdate()->firstOrFail();
            $supplierId = (int) auth()->id();

            if ($pr->status === PurchaseRequisition::STATUS_CANCELLED) {
                throw new ProcurementAvailabilityException(
                    ProcurementAvailabilityException::CODE_PR_CANCELLED,
                    __('supplier_requests.availability.pr_cancelled_toast'),
                );
            }

            if (! in_array($pr->status, ['submitted', 'bidding'], true)) {
                throw new ProcurementAvailabilityException(
                    ProcurementAvailabilityException::CODE_PR_UNAVAILABLE,
                    __('supplier.copy.this_requisition_is_no_longer_available_for_quotation'),
                );
            }

            if ($pr->allInvitedSuppliers()->exists()) {
                if ($pr->cancelledInvitedSuppliers()->where('users.id', $supplierId)->exists()) {
                    throw new ProcurementAvailabilityException(
                        ProcurementAvailabilityException::CODE_INVITATION_CANCELLED,
                        __('supplier_requests.availability.invitation_cancelled_toast'),
                    );
                }

                $isActivelyInvited = $pr->invitedSuppliers()->where('users.id', $supplierId)->exists();
                $hasOwnQuotation = Quotation::where('pr_id', $pr->id)->where('supplier_id', $supplierId)->exists();
                if (! $isActivelyInvited && ! $hasOwnQuotation) {
                    throw new AuthorizationException(__('supplier.copy.you_are_not_invited_to_submit_a_quotation_for_this_requisition'));
                }
            }
            $lockedPrItems = PrItem::where('pr_id', $pr->id)
                ->orderBy('id')->lockForUpdate()->get();
            $quotation = Quotation::where('pr_id', $pr->id)
                ->where('supplier_id', auth()->id())->lockForUpdate()->first();
            if ($quotation && (! $quotation->canBeRevisedBySupplier()
                || $quotation->isReferencedByAwardOrPurchaseOrder())) {
                throw new \RuntimeException(__('supplier.copy.this_quotation_is_locked_or_used_by_an_award_or_purchase_order_and_cannot_be_changed'));
            }
            $wasRevisionRequested = $quotation?->status === Quotation::STATUS_REVISION_REQUESTED;

            if ($quotation) {
                Gate::authorize('update', $quotation);
            }

            $submitting = $validated['action'] === 'submitted';
            // Decided on the locked row. A draft save and a requested revision stay possible.
            if ($submitting && ! $wasRevisionRequested && $pr->isQuotationClosed()) {
                throw new ProcurementAvailabilityException(
                    ProcurementAvailabilityException::CODE_DEADLINE_PASSED,
                    __('supplier.errors.deadline_passed'),
                );
            }
            $currentPrItemIds = $lockedPrItems->pluck('id')
                ->map(fn ($id) => (int) $id)
                ->sort()
                ->values()
                ->all();
            $validatedPrItemIds = collect($validated['items'])
                ->pluck('pr_item_id')
                ->map(fn ($id) => (int) $id)
                ->sort()
                ->values()
                ->all();
            if ($currentPrItemIds !== $validatedPrItemIds) {
                throw new \RuntimeException(__('supplier.copy.the_requisition_items_changed_while_the_quotation_was_being_saved_please_reload_and_try_again'));
            }

            $supplierCurrency = $validated['currency'] ?? $quotation?->currency ?? 'USD';
            $header = [
                'currency' => $supplierCurrency,
                'estimated_delivery' => $allUnavailable ? null : ($validated['estimated_delivery'] ?? null),
                'payment_terms' => $allUnavailable ? null : ($validated['payment_terms'] ?? null),
                'validity_period' => $allUnavailable ? null : ($validated['validity_period'] ?? null),
                'general_notes' => $validated['general_notes'] ?? null,
            ];
            $prItemsById = $lockedPrItems->load('materialMaster')->keyBy('id');

            if ($wasRevisionRequested && ! $submitting) {
                $this->saveRevisionDraft($request, $quotation, $header, $validated['items'], $prItemsById);
                DB::commit();

                return $this->savedResponse($request, $pr, __('supplier.copy.revised_quotation_draft_successfully_saved'));
            }

            if ($wasRevisionRequested) {
                $this->versions->baselineForLockedQuotation($quotation);
            }

            $nextStatus = $submitting ? Quotation::STATUS_SUBMITTED : Quotation::STATUS_DRAFT;
            $exchangeRateId = $quotation?->currency === $supplierCurrency ? $quotation?->exchange_rate_id : null;
            if ($submitting) {
                $rate = ExchangeRate::latestRate($supplierCurrency);
                if (! $rate && ! $allUnavailable) {
                    DB::rollBack();

                    return back()
                        ->withInput()
                        ->with('error', __('supplier.errors.rate_missing', ['currency' => $supplierCurrency]));
                }
                $exchangeRateId = $rate?->id;
            }

            $quotationAttributes = [
                ...$header,
                'submitted_at' => $submitting ? now() : $quotation?->submitted_at,
                'first_submitted_at' => $submitting
                    ? ($quotation?->first_submitted_at ?? now())
                    : $quotation?->first_submitted_at,
                'exchange_rate_id' => $exchangeRateId,
            ];

            if (! $quotation) {
                $quotation = Quotation::create([
                    ...$quotationAttributes,
                    'pr_id' => $prId,
                    'supplier_id' => $supplierId,
                    'status' => $nextStatus,
                ]);
                app(DocumentTimelineRecorder::class)->created(DocumentTimelineEvent::SUBJECT_QUOTATION, $quotation, auth()->user());
            } else {
                $nextStatusEnum = QuotationStatus::tryFromWithLegacy($nextStatus);
                if ($quotation->statusEnum() !== $nextStatusEnum) {
                    $quotation = app(QuotationStateEngine::class)->transition(
                        model: $quotation,
                        target: $nextStatusEnum,
                        actor: auth()->user(),
                        metadata: ['attributes' => $quotationAttributes]
                    );
                } else {
                    $quotation->update($quotationAttributes);
                }
            }

            $existingItemAttachments = $quotation ? $quotation->items()
                ->with('attachments')
                ->get()
                ->keyBy('pr_item_id')
                ->map(fn ($item) => $item->attachments) : collect();

            $currentQuotationAttachmentMap = [];
            foreach ($existingItemAttachments as $prAttachments) {
                foreach ($prAttachments as $att) {
                    $currentQuotationAttachmentMap[$att->id] = $att;
                }
            }

            if ($quotation) {
                $quotation->items()->delete();
            }

            $oldFilesToDelete = [];
            $newlyCreatedFiles = [];

            foreach ($validated['items'] as $index => $itemData) {
                /** @var PrItem $prItem */
                $prItem = $prItemsById->get((int) $itemData['pr_item_id']);
                $rawItem = $request->input("items.{$index}", $itemData);
                $rawItem = is_array($rawItem) ? $rawItem : $itemData;
                $quotationItem = $quotation->items()->create(
                    $this->offerItemAttributes($prItem, $itemData, $rawItem, $submitting),
                );

                $mtcFile = $request->file("items.{$index}.mtc_file");
                $copyAttachmentId = filter_var($rawItem['copy_from_attachment_id'] ?? null, FILTER_VALIDATE_INT);
                $copyAttachmentId = $copyAttachmentId === false ? null : $copyAttachmentId;
                $keepExisting = filter_var($rawItem['keep_existing_attachment'] ?? true, FILTER_VALIDATE_BOOLEAN);
                if (ProcurementFeatures::shipmentMtcEnabled()) {
                    $mtcFile = null;
                    $copyAttachmentId = null;
                    $keepExisting = true;
                }

                if ($mtcFile && $mtcFile->isValid()) {
                    $this->storeMtcAttachment($quotationItem, $mtcFile, $newlyCreatedFiles);
                    if ($existingItemAttachments->has($prItem->id)) {
                        foreach ($existingItemAttachments->get($prItem->id) as $oldAttachment) {
                            $oldFilesToDelete[] = $oldAttachment->file_path;
                            $oldAttachment->delete();
                        }
                    }
                } elseif ($copyAttachmentId) {
                    $newAttachment = $this->cloneMtcAttachment($quotationItem, $copyAttachmentId, $currentQuotationAttachmentMap, $newlyCreatedFiles);
                    if ($existingItemAttachments->has($prItem->id)) {
                        foreach ($existingItemAttachments->get($prItem->id) as $oldAttachment) {
                            if (! $newAttachment || $oldAttachment->file_path !== $newAttachment->file_path) {
                                $oldFilesToDelete[] = $oldAttachment->file_path;
                            }
                            $oldAttachment->delete();
                        }
                    }
                } elseif ($keepExisting && $existingItemAttachments->has($prItem->id)) {
                    foreach ($existingItemAttachments->get($prItem->id) as $attachment) {
                        app(FileAccessGuard::class)->assertReadable($attachment);
                        $attachment->update([
                            'attachable_id' => $quotationItem->id,
                        ]);
                    }
                } elseif ($existingItemAttachments->has($prItem->id)) {
                    foreach ($existingItemAttachments->get($prItem->id) as $oldAttachment) {
                        $oldFilesToDelete[] = $oldAttachment->file_path;
                        $oldAttachment->delete();
                    }
                }
            }

            if ($submitting && $pr->status === 'submitted') {
                app(PurchaseRequisitionStateEngine::class)->transition(
                    model: $pr,
                    target: PurchaseRequisitionStatus::BIDDING,
                    actor: auth()->user()
                );
            }

            if ($submitting) {
                $hasAvailable = $quotation->items()->where('is_available', true)->exists();
                $finalStatusEnum = $hasAvailable ? QuotationStatus::SUBMITTED : QuotationStatus::ALL_UNAVAILABLE;
                if ($quotation->statusEnum() !== $finalStatusEnum) {
                    $quotation = app(QuotationStateEngine::class)->transition(
                        model: $quotation,
                        target: $finalStatusEnum,
                        actor: auth()->user()
                    );
                }
                if ($wasRevisionRequested) {
                    $quotation->revisionDraft()->delete();
                }

                $this->versions->recordSupplierOffer(
                    $quotation,
                    $hasAvailable ? 'offer' : 'no_bid',
                    null,
                    $request->user(),
                    AuditContext::fromRequest($request),
                );
            }

            DB::commit();

            foreach ($oldFilesToDelete as $oldFilePath) {
                if ($oldFilePath && Storage::disk('private')->exists($oldFilePath)) {
                    Storage::disk('private')->delete($oldFilePath);
                }
            }

            $msg = $submitting
                ? ($wasRevisionRequested ? 'Revised quotation has been resubmitted.' : __('supplier.copy.quotation_successfully_sent'))
                : __('supplier.copy.draft_quotation_successfully_saved');

            return $this->savedResponse($request, $pr, $msg);
        } catch (ProcurementAvailabilityException|AuthorizationException $e) {
            DB::rollBack();
            foreach ($newlyCreatedFiles as $newFile) {
                if ($newFile && Storage::disk('private')->exists($newFile)) {
                    Storage::disk('private')->delete($newFile);
                }
            }
            throw $e;
        } catch (ValidationException $e) {
            DB::rollBack();
            foreach ($newlyCreatedFiles as $newFile) {
                Storage::disk('private')->delete($newFile);
            }
            throw $e;
        } catch (\DomainException|\InvalidArgumentException|\RuntimeException $e) {
            DB::rollBack();

            foreach ($newlyCreatedFiles as $newFile) {
                if ($newFile && Storage::disk('private')->exists($newFile)) {
                    Storage::disk('private')->delete($newFile);
                }
            }

            $message = $e->getMessage();
            if ($e instanceof QueryException) {
                report($e);
                $message = __('supplier.copy.failed_to_save_quotation_an_unexpected_error_occurred_please_try_again');
            }
            if ($request->expectsJson()) {
                throw ValidationException::withMessages(['items' => $message]);
            }

            return back()->withInput()->with('error', __('supplier.errors.save_with_reason', ['message' => $message]));
        } catch (Throwable $e) {
            DB::rollBack();
            report($e);

            foreach ($newlyCreatedFiles as $newFile) {
                if ($newFile && Storage::disk('private')->exists($newFile)) {
                    Storage::disk('private')->delete($newFile);
                }
            }

            if ($request->expectsJson()) {
                throw $e;
            }

            return back()->withInput()->with('error', __('supplier.copy.failed_to_save_quotation_an_unexpected_error_occurred_please_try_again'));
        }
    }

    private function saveRevisionDraft(Request $request, Quotation $quotation, array $header, array $items, Collection $prItems): void
    {
        $lines = [];
        foreach ($items as $index => $itemData) {
            foreach (['mtc_file', 'copy_from_attachment_id'] as $field) {
                if (! empty($itemData[$field])) {
                    throw ValidationException::withMessages([
                        "items.{$index}.{$field}" => __('supplier.copy.revision_draft_mtc_submit_only'),
                    ]);
                }
            }

            $rawItem = $request->input("items.{$index}", $itemData);
            $line = $this->offerItemAttributes(
                $prItems->get((int) $itemData['pr_item_id']),
                $itemData,
                is_array($rawItem) ? $rawItem : $itemData,
                submitting: false,
            );
            unset($line['amount']);
            $line['keep_existing_attachment'] = filter_var($itemData['keep_existing_attachment'] ?? true, FILTER_VALIDATE_BOOLEAN);
            $lines[] = $line;
        }

        $quotation->revisionDraft()->updateOrCreate([], [
            'saved_by' => $quotation->supplier_id,
            'payload' => [...$header, 'items' => $lines],
        ]);
    }

    private function offerItemAttributes(PrItem $prItem, array $itemData, array $rawItem, bool $submitting): array
    {
        $hasExplicitAvailability = array_key_exists('is_available', $rawItem)
            || (array_key_exists('availability', $rawItem)
                && trim((string) ($rawItem['availability'] ?? '')) !== '');
        $legacyPayload = ! $hasExplicitAvailability;
        $availabilityInput = array_key_exists('is_available', $rawItem)
            ? $rawItem['is_available']
            : ($rawItem['availability'] ?? true);
        $isAvailable = QuotationItem::normalizeAvailabilityState($availabilityInput);
        $rawPrice = $rawItem['price_per_kg'] ?? null;
        $price = $isAvailable && $rawPrice !== null && $rawPrice !== '' ? (float) $rawPrice : null;
        $lengthInput = array_key_exists('available_length_input', $rawItem)
            ? $rawItem['available_length_input']
            : ($rawItem['available_length'] ?? null);
        if (($lengthInput === null || $lengthInput === '')
            && ($rawItem['available_length_min'] ?? null) !== null
            && ($rawItem['available_length_max'] ?? null) !== null) {
            $lengthInput = (string) $rawItem['available_length_min'].'-'.(string) $rawItem['available_length_max'];
        }
        $length = DimensionRange::parse($lengthInput);
        $availability = QuotationItem::sanitizeAvailabilityData($rawItem, $prItem);
        $offeredQty = $availability['available_qty'];
        $offer = $isAvailable
            ? $this->resolveOfferedWeight($prItem, $rawItem, $length, $legacyPayload)
            : ['weight' => null, 'source' => null];
        if ($isAvailable
            && $offeredQty !== null
            && ! ProcurementFeatures::surplusOffersAllowed()
            && $offeredQty > $prItem->quantity_value) {
            throw new \RuntimeException(__('supplier.copy.the_offered_quantity_no_longer_fits_the_current_requested_quantity_please_reload_the_requisition_and'));
        }
        if ($submitting
            && $isAvailable
            && ! $legacyPayload
            && ($offeredQty === null || $offer['weight'] === null || $price === null)) {
            throw new \RuntimeException(__('supplier.copy.the_available_offer_changed_while_it_was_being_saved_please_reload_the_requisition_and_complete_the'));
        }

        $totalWeight = $offeredQty !== null && $offer['weight'] !== null
            ? round($offeredQty * $offer['weight'], 4, PHP_ROUND_HALF_UP)
            : null;
        $amount = match (true) {
            ! $isAvailable => 0.0,
            $legacyPayload => QuotationItem::calculateRequestedAmount($prItem, $price) ?? 0.0,
            $totalWeight === null => 0.0,
            default => QuotationItem::calculateOfferAmount($totalWeight, $price),
        };

        return [
            ...$availability,
            'pr_item_id' => $prItem->id,
            'price_per_kg' => $price,
            'amount' => $amount,
            'notes' => $itemData['notes'] ?? null,
            'offered_weight_per_unit' => $offer['weight'],
            'offered_weight_source' => $offer['source'],
        ];
    }

    private function savedResponse(Request $request, PurchaseRequisition $pr, string $message): JsonResponse|RedirectResponse
    {
        if ($request->expectsJson()) {
            $request->session()->flash('success', $message);

            return response()->json(['redirect' => route('supplier.quotations.period', $pr->period_id)]);
        }

        return redirect()->route('supplier.quotations.period', $pr->period_id)->with('success', $message);
    }

    /**
     * @return array{weight: ?float, source: ?string, error: ?string}
     */
    public function resolveOfferedWeight(
        PrItem $prItem,
        array $item,
        ?DimensionRange $length,
        bool $legacyPayload,
    ): array {
        $rawWeight = $item['offered_weight_per_unit'] ?? null;
        $hasWeight = $rawWeight !== null && $rawWeight !== '' && is_numeric($rawWeight) && (float) $rawWeight > 0;
        $manualOverride = $this->booleanInput($item['offered_weight_manual_override'] ?? false);

        if ($length?->isRange()) {
            if ($hasWeight) {
                return [
                    'weight' => round((float) $rawWeight, 4, PHP_ROUND_HALF_UP),
                    'source' => QuotationItem::OFFER_WEIGHT_SOURCE_ESTIMATED,
                    'error' => null,
                ];
            }

            return [
                'weight' => $legacyPayload ? (float) $prItem->weight_needed : null,
                'source' => null,
                'error' => __('supplier.copy.a_length_range_requires_a_supplier_provided_offer_kg_unit_marked_as_estimated'),
            ];
        }

        $sanitized = QuotationItem::sanitizeAvailabilityData($item, $prItem);
        $dimensions = [];
        foreach (PrItem::relevantDimensionFields($prItem->shape) as $field) {
            $dimensions[$field] = $field === 'length'
                ? $length?->exact
                : ($sanitized['available_'.$field] ?? null);
        }
        $hasCompleteGeometry = collect(PrItem::relevantDimensionFields($prItem->shape))
            ->every(fn (string $field) => isset($dimensions[$field]) && is_numeric($dimensions[$field]) && (float) $dimensions[$field] > 0);

        if ($manualOverride) {
            if ($hasWeight) {
                return [
                    'weight' => round((float) $rawWeight, 4, PHP_ROUND_HALF_UP),
                    'source' => QuotationItem::OFFER_WEIGHT_SOURCE_ESTIMATED,
                    'error' => null,
                ];
            }

            return [
                'weight' => null,
                'source' => null,
                'error' => __('supplier.copy.offer_kg_unit_must_be_greater_than_zero_when_manual_override_is_selected'),
            ];
        }

        if ($hasCompleteGeometry && $prItem->materialMaster) {
            $calculation = $this->weightCalculator->calculate(
                $prItem->materialMaster,
                $prItem->shape,
                $dimensions,
                1,
            );

            if ($calculation->isCalculated()
                && $calculation->unitKg !== null
                && (float) $calculation->unitKg > 0) {
                if ($hasWeight && abs((float) $rawWeight - (float) $calculation->unitKg) > QuotationItem::AVAILABILITY_TOLERANCE) {
                    return [
                        'weight' => round((float) $rawWeight, 4, PHP_ROUND_HALF_UP),
                        'source' => QuotationItem::OFFER_WEIGHT_SOURCE_ESTIMATED,
                        'error' => null,
                    ];
                }

                return [
                    'weight' => (float) $calculation->unitKg,
                    'source' => QuotationItem::OFFER_WEIGHT_SOURCE_AUTO,
                    'error' => null,
                ];
            }
        }

        if ($hasWeight) {
            return [
                'weight' => round((float) $rawWeight, 4, PHP_ROUND_HALF_UP),
                'source' => QuotationItem::OFFER_WEIGHT_SOURCE_ESTIMATED,
                'error' => null,
            ];
        }

        if ($legacyPayload) {
            return [
                'weight' => (float) $prItem->weight_needed,
                'source' => null,
                'error' => null,
            ];
        }

        return [
            'weight' => null,
            'source' => null,
            'error' => __('supplier.copy.complete_the_offered_dimensions_or_provide_offer_kg_unit_before_saving_this_available_item'),
        ];
    }

    private function booleanInput(mixed $value): bool
    {
        if (is_bool($value)) {
            return $value;
        }

        if (is_numeric($value)) {
            return (int) $value === 1;
        }

        return filter_var($value, FILTER_VALIDATE_BOOLEAN) ?? false;
    }

    private function storeMtcAttachment(QuotationItem $quotationItem, UploadedFile $file, array &$newlyCreatedFiles = []): void
    {
        $fileName = $file->hashName();
        $path = 'attachments/'.now()->format('Y/m').'/'.$fileName; // biz-time:ignore storage path

        $stored = app(FileInspectionService::class)->storeUpload($file, 'mtc', $path, 'items');

        $newlyCreatedFiles[] = $path;

        $quotationItem->attachments()->create([
            'file_path' => $stored['file_path'],
            'file_name' => $stored['file_name'],
            'file_type' => $stored['file_type'],
            'file_inspection_id' => $stored['file_inspection_id'],
            'uploaded_by' => auth()->id(),
        ]);
    }

    private function cloneMtcAttachment(
        QuotationItem $targetItem,
        int $sourceAttachmentId,
        array $currentQuotationAttachmentMap,
        array &$newlyCreatedFiles = []
    ): ?Attachment {
        $sourceAttachment = $currentQuotationAttachmentMap[$sourceAttachmentId] ?? null;

        if (! $sourceAttachment) {
            $sourceAttachment = Attachment::query()
                ->whereKey($sourceAttachmentId)
                ->where('uploaded_by', auth()->id())
                ->where('attachable_type', QuotationItem::class)
                ->whereHasMorph('attachable', [QuotationItem::class], function ($q) {
                    $q->whereHas('quotation', function ($q2) {
                        $q2->where('supplier_id', auth()->id());
                    });
                })
                ->first();
        }

        if (! $sourceAttachment) {
            return null;
        }

        app(FileAccessGuard::class)->assertReadable($sourceAttachment);

        $sourcePath = $sourceAttachment->file_path;
        if (! $sourcePath || str_contains($sourcePath, '..') || ! str_starts_with($sourcePath, 'attachments/')) {
            return null;
        }

        if (! Storage::disk('private')->exists($sourcePath)) {
            return null;
        }

        $ext = strtolower(pathinfo($sourceAttachment->file_name, PATHINFO_EXTENSION));
        if (! in_array($ext, ['pdf', 'jpg', 'jpeg', 'png'], true)) {
            return null;
        }

        $targetDirectory = 'attachments/'.now()->format('Y/m'); // biz-time:ignore storage path
        $targetFileName = Str::random(40).'.'.$ext;
        $targetPath = $targetDirectory.'/'.$targetFileName;

        $stored = app(FileInspectionService::class)->storePath(
            Storage::disk('private')->path($sourcePath), $sourceAttachment->file_name, 'mtc', $targetPath, 'items'
        );
        $newlyCreatedFiles[] = $targetPath;

        return $targetItem->attachments()->create([
            'file_path' => $stored['file_path'],
            'file_name' => $stored['file_name'],
            'file_type' => $stored['file_type'],
            'file_inspection_id' => $stored['file_inspection_id'],
            'uploaded_by' => auth()->id(),
        ]);
    }
}
