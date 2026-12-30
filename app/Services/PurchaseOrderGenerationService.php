<?php

namespace App\Services;

use App\Enums\PoSalesContractStatus;
use App\Enums\PurchaseRequisitionStatus;
use App\Enums\QuotationStatus;
use App\Exceptions\PoGenerationDisabledException;
use App\Models\DocumentTimelineEvent;
use App\Models\ExchangeRate;
use App\Models\PoDocument;
use App\Models\PoItemProgressUpdate;
use App\Models\PrItem;
use App\Models\PrItemAward;
use App\Models\PrItemAwardEvent;
use App\Models\PurchaseOrder;
use App\Models\PurchaseRequisition;
use App\Models\Quotation;
use App\Models\QuotationItem;
use App\Models\User;
use App\Services\Negotiation\NegotiationAwardGuard;
use App\Services\Pricing\ReferencePriceSnapshotService;
use App\Services\Procurement\PurchaseRequisitionStateEngine;
use App\Services\Procurement\QuotationStateEngine;
use App\Services\Timeline\DocumentTimelineRecorder;
use App\Support\BusinessTime;
use App\Support\Money;
use App\Support\NotificationCategory;
use App\Support\Procurement\LogisticsTerms;
use App\Support\Procurement\ProcurementFeatures;
use App\Support\Procurement\SealedOffers;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

class PurchaseOrderGenerationService
{
    public function __construct(
        protected NotificationService $notifications
    ) {}

    /**
     * Generate separate Purchase Orders from awarded items grouped by supplier.
     *
     * @param  Collection<int, PrItemAward>|array<int>  $awards  Awards or award IDs
     * @param array{
     *     estimated_arrival?: string|null,
     *     notes?: string|null,
     *     estimated_arrivals?: array<int, string>,
     *     supplier_notes?: array<int, string>
     * } $options
     * @return Collection<int, PurchaseOrder>
     *
    /**
     * Generate separate Purchase Orders from awarded items grouped by supplier (alias).
     */
    public function generatePurchaseOrdersForAwards(
        Collection|array $awards,
        User $creator,
        array $options = []
    ): Collection {
        return $this->generateFromAwards($awards, $creator, $options);
    }

    /**
     * Generate separate Purchase Orders from awarded items grouped by supplier.
     *
     * @param  Collection<int, PrItemAward>|array<int>  $awards  Awards or award IDs
     * @param array{
     *     estimated_arrival?: string|null,
     *     notes?: string|null,
     *     estimated_arrivals?: array<int, string>,
     *     supplier_notes?: array<int, string>
     * } $options
     * @return Collection<int, PurchaseOrder>
     *
     * @throws InvalidArgumentException
     * @throws \Throwable
     */
    public function generateFromAwards(
        Collection|array $awards,
        User $creator,
        array $options = []
    ): Collection {
        // Kill switch (I-20): first statement, before any lock or write, so all
        // three entry points stop and their enclosing transactions roll back.
        if (! ProcurementFeatures::poGenerationEnabled()) {
            throw new PoGenerationDisabledException;
        }

        $awardIds = collect($awards)->map(function ($award) {
            return $award instanceof PrItemAward ? (int) $award->id : (int) $award;
        })->filter(fn ($id) => $id > 0)->values()->all();

        if (empty($awardIds)) {
            throw new InvalidArgumentException(__('purchasing.copy.no_item_awards_selected_for_po_generation'));
        }

        sort($awardIds);

        // Parent identities only; no transaction snapshot before PR serialization.
        $awardReferences = PrItemAward::query()->whereIn('id', $awardIds)->orderBy('id')
            ->get(['id', 'pr_id', 'pr_item_id']);
        if ($awardReferences->count() !== count($awardIds)) {
            throw new InvalidArgumentException(__('purchasing.copy.one_or_more_selected_item_awards_could_not_be_found'));
        }

        return DB::transaction(function () use ($awardIds, $awardReferences, $creator, $options): Collection {
            $requisitions = $this->lockOpenRequisitions($awardReferences);
            [$awards, $offerVersionIds] = $this->lockAwardsWithSources($awardIds, $awardReferences);

            if (($options['require_single_supplier'] ?? false)
                && $awards->pluck('supplier_id')->unique()->count() !== 1) {
                throw new InvalidArgumentException(__('purchasing.copy.select_awards_from_exactly_one_supplier_for_consolidation'));
            }

            $this->assertAwardsStillOpen($awards);

            $writePath = ProcurementFeatures::orderedQuantityWriteEnabled();
            if ($writePath) {
                $this->assertOrderable($awards, $options['selections'] ?? [], $creator);
            } else {
                $this->assertLegacyOrderable($awards);
            }

            // Every supplier group is validated before the first PO is inserted.
            $plans = $awards->groupBy('supplier_id')
                ->map(fn (Collection $supplierAwards, int $supplierId): array => $this->planSupplierOrder($supplierId, $supplierAwards, $requisitions, $options));

            // Captured before the first PO insert so POs of this batch never
            // count as their own reference.
            $snapshotService = app(ReferencePriceSnapshotService::class);
            $currencyByAwardId = [];
            foreach ($plans as $plan) {
                foreach ($plan['awards'] as $award) {
                    $currencyByAwardId[$award->id] = $plan['currency'];
                }
            }
            $referenceBatch = $snapshotService->precomputeForAwards($awards, $currencyByAwardId, BusinessTime::now());

            $createdPos = collect();
            foreach ($plans as $supplierId => $plan) {
                $po = $this->createSupplierOrder($supplierId, $plan, $offerVersionIds, $creator, $options);
                $this->linkAwards($po, $plan['awards'], $writePath, $creator);

                foreach ($plan['awards'] as $award) {
                    $snapshotService->persistAwardSnapshot($award, $po, $referenceBatch);
                }

                $this->acceptQuotations($po, $plan, $creator);
                $this->notifySupplier($po, $plan['awards']->first()?->supplier);
                $createdPos->push($po);
            }

            foreach ($awards->pluck('pr_id')->unique() as $prId) {
                $this->settleRequisition((int) $prId, $creator);
            }

            return $createdPos;
        });
    }

    /**
     * First lock of the shared finalization order: purchase requisitions by id.
     *
     * @param  Collection<int, PrItemAward>  $awardReferences
     * @return Collection<int, PurchaseRequisition>
     */
    private function lockOpenRequisitions(Collection $awardReferences): Collection
    {
        $requisitions = PurchaseRequisition::query()
            ->whereIn('id', $awardReferences->pluck('pr_id')->unique()->sort()->values()->all())
            ->orderBy('id')
            ->lockForUpdate()
            ->get()
            ->keyBy('id');

        if ($requisitions->contains(fn (PurchaseRequisition $pr) => $pr->status === PurchaseRequisition::STATUS_CANCELLED)) {
            throw new InvalidArgumentException(__('purchasing.copy.pr_cancelled_action_blocked'));
        }
        $requisitions->each(SealedOffers::assertOpened(...));

        return $requisitions;
    }

    /**
     * Locks PR items, quotations (with their negotiation threads), quotation
     * items and finally the awards, each by id.
     *
     * @param  array<int, int>  $awardIds
     * @param  Collection<int, PrItemAward>  $awardReferences
     * @return array{0: Collection<int, PrItemAward>, 1: array<int, int|null>} awards and offer version id per quotation
     */
    private function lockAwardsWithSources(array $awardIds, Collection $awardReferences): array
    {
        PrItem::query()
            ->whereIn('id', $awardReferences->pluck('pr_item_id')->unique()->sort()->values()->all())
            ->orderBy('id')
            ->lockForUpdate()
            ->get();

        // Award writers lock PR items first, so these references are now stable.
        $awardReferences = PrItemAward::query()
            ->whereIn('id', $awardIds)
            ->orderBy('id')
            ->get(['id', 'quotation_id', 'quotation_item_id']);
        if ($awardReferences->count() !== count($awardIds)) {
            throw new InvalidArgumentException(__('purchasing.copy.one_or_more_selected_item_awards_changed_during_po_generation'));
        }

        $quotations = Quotation::with(['supplier', 'exchange_rate'])
            ->whereIn('id', $awardReferences->pluck('quotation_id')->unique()->sort()->values()->all())
            ->orderBy('id')
            ->lockForUpdate()
            ->get()->keyBy('id');

        // NEG-18 last guard: threads lock after their quotations, in quotation id order (§5.7).
        $offerVersionIds = [];
        $guard = app(NegotiationAwardGuard::class);
        foreach ($quotations as $quotation) {
            $offerVersionIds[$quotation->id] = $guard->assertAwardable($quotation)?->id;
        }

        $quotationItems = QuotationItem::query()
            ->whereIn('id', $awardReferences->pluck('quotation_item_id')->unique()->sort()->values()->all())
            ->orderBy('id')
            ->lockForUpdate()
            ->get()->keyBy('id');

        $awards = PrItemAward::query()
            ->whereIn('id', $awardIds)
            ->orderBy('id')
            ->lockForUpdate()
            ->get();
        if ($awards->count() !== count($awardIds)) {
            throw new InvalidArgumentException(__('purchasing.copy.one_or_more_selected_item_awards_could_not_be_found'));
        }

        $awards->load(['prItem', 'purchaseRequisition']);
        foreach ($awards as $award) {
            $award->setRelation('quotation', $quotations->get($award->quotation_id));
            $award->setRelation('quotationItem', $quotationItems->get($award->quotation_item_id));
        }

        return [$awards, $offerVersionIds];
    }

    /** @param  Collection<int, PrItemAward>  $awards */
    private function assertAwardsStillOpen(Collection $awards): void
    {
        foreach ($awards as $award) {
            if ($award->purchase_order_id !== null) {
                throw new InvalidArgumentException(__('purchasing.guard_copy.award_assigned', ['award' => $award->id, 'item' => $award->pr_item_id, 'po' => $award->purchase_order_id]));
            }

            if (! $award->quotationItem || ! $award->quotationItem->is_available) {
                throw new InvalidArgumentException(__('purchasing.guard_copy.award_unavailable', ['award' => $award->id]));
            }

            if (! $award->quotation || ! in_array($award->quotation->status, Quotation::AWARD_ELIGIBLE_STATUSES, true)) {
                throw new InvalidArgumentException(__('purchasing.guard_copy.award_ineligible', ['award' => $award->id, 'status' => $award->quotation?->status]));
            }
        }
    }

    /**
     * One PO carries one currency, one Port of Discharge + Incoterms (Q1 / I-11:
     * mixed PR values are rejected), and quotations that have no PO yet.
     *
     * @param  Collection<int, PrItemAward>  $awards
     * @param  Collection<int, PurchaseRequisition>  $requisitions
     * @param  array<string, mixed>  $options
     * @return array{
     *     awards: Collection<int, PrItemAward>,
     *     currency: string,
     *     port_of_discharge: ?string,
     *     incoterm: ?string,
     *     exchange_rate_id: ?int,
     *     quotation_ids: array<int, int>
     * }
     */
    private function planSupplierOrder(int $supplierId, Collection $awards, Collection $requisitions, array $options): array
    {
        $currencies = $awards->map(fn (PrItemAward $award) => $award->quotation?->currency)->filter()->unique();
        if ($currencies->count() > 1) {
            throw new InvalidArgumentException(__('purchasing.guard_copy.multiple_currencies', ['supplier' => $supplierId, 'currencies' => $currencies->implode(', ')]));
        }
        $currency = $currencies->first() ?? 'USD';

        [$portOfDischarge, $incoterm] = $this->uniformLogistics(
            $awards->pluck('pr_id')->unique()->sort()->values(),
            $requisitions
        );
        // D2: Purchasing may confirm or override the destination port at PO generation.
        $confirmedPort = $options['supplier_ports'][$supplierId] ?? ($options['port_of_discharge'] ?? null);
        if (is_string($confirmedPort) && in_array($confirmedPort, LogisticsTerms::ports(), true)) {
            $portOfDischarge = $confirmedPort;
        }

        $exchangeRateId = $awards->first()?->quotation?->exchange_rate_id ?: ExchangeRate::latestRate($currency)?->id;

        $quotationIds = $awards->pluck('quotation_id')->unique()->values()->all();
        $alreadyAssignedQuotations = DB::table('po_quotations')
            ->whereIn('quotation_id', $quotationIds)
            ->pluck('quotation_id');
        if ($alreadyAssignedQuotations->isNotEmpty()) {
            throw new InvalidArgumentException(__('purchasing.guard_copy.quotation_assigned', ['quotation' => $alreadyAssignedQuotations->first()]));
        }

        return [
            'awards' => $awards,
            'currency' => $currency,
            'port_of_discharge' => $portOfDischarge,
            'incoterm' => $incoterm,
            'exchange_rate_id' => $exchangeRateId,
            'quotation_ids' => $quotationIds,
        ];
    }

    /**
     * @param  array<string, mixed>  $plan  from planSupplierOrder()
     * @param  array<int, int|null>  $offerVersionIds
     * @param  array<string, mixed>  $options
     */
    private function createSupplierOrder(int $supplierId, array $plan, array $offerVersionIds, User $creator, array $options): PurchaseOrder
    {
        $po = PurchaseOrder::create([
            'supplier_id' => $supplierId,
            'currency' => $plan['currency'],
            'exchange_rate_id' => $plan['exchange_rate_id'],
            'po_number' => PurchaseOrder::generatePoNumber(),
            'status' => 'active',
            'sales_contract_status' => PoSalesContractStatus::PENDING_SUPPLIER->value,
            'created_by' => $creator->id,
            'estimated_arrival' => $options['estimated_arrivals'][$supplierId]
                ?? $options['estimated_arrival']
                ?? now()->addDays(14)->toDateString(),
            'notes' => $options['supplier_notes'][$supplierId] ?? $options['notes'] ?? null,
            'port_of_discharge' => $plan['port_of_discharge'],
            'incoterm' => $plan['incoterm'],
        ]);
        app(DocumentTimelineRecorder::class)->created(DocumentTimelineEvent::SUBJECT_PO, $po, $creator);

        $po->quotations()->attach(collect($plan['quotation_ids'])->mapWithKeys(
            fn ($quotationId) => [$quotationId => ['negotiation_offer_version_id' => $offerVersionIds[$quotationId] ?? null]]
        )->all());

        foreach (['invoice', 'bl', 'packing_list', 'form_e'] as $docType) {
            PoDocument::create([
                'po_id' => $po->id,
                'doc_type' => $docType,
                'status' => 'pending',
            ]);
        }

        return $po;
    }

    /**
     * Ordered values are frozen once, in the transaction that creates the PO
     * (I-1, I-17); material progress starts at "Order Confirmed" (E3).
     *
     * @param  Collection<int, PrItemAward>  $awards
     */
    private function linkAwards(PurchaseOrder $po, Collection $awards, bool $freezeOrderedValues, User $creator): void
    {
        PrItemAward::whereIn('id', $awards->pluck('id'))
            ->update(['purchase_order_id' => $po->id]);

        if ($freezeOrderedValues) {
            foreach ($awards as $award) {
                $this->freezeOrderedValues($award, $po, $creator);
            }
        }

        foreach ($awards as $award) {
            $initialOrderedQty = (int) ($award->ordered_qty ?? $award->quotationItem?->fulfillment_quantity ?? $award->prItem?->quantity_value ?? 1);
            PoItemProgressUpdate::create([
                'pr_item_award_id' => $award->id,
                'status' => PoItemProgressUpdate::STATUS_ORDER_CONFIRMED,
                'supplier_controlled_qty_snapshot' => max(1, $initialOrderedQty),
                'estimated_ready_date' => $award->quotation?->estimated_delivery,
                'note' => null,
                'updated_by' => $creator->id,
            ]);
        }
    }

    /** @param  array<string, mixed>  $plan  from planSupplierOrder() */
    private function acceptQuotations(PurchaseOrder $po, array $plan, User $creator): void
    {
        foreach (Quotation::with('items')->whereIn('id', $plan['quotation_ids'])->get() as $quotation) {
            $totalItemsCount = $quotation->items->count();
            $awardedItemsCount = $plan['awards']->where('quotation_id', $quotation->id)->count();

            $notes = $quotation->reviewer_notes;
            if ($totalItemsCount > $awardedItemsCount) {
                $partialNote = "Partial award: {$awardedItemsCount} of {$totalItemsCount} items awarded to PO {$po->po_number}.";
                $notes = $notes ? "{$notes} | {$partialNote}" : $partialNote;
            }

            $attributes = [
                'reviewed_at' => now(),
                'reviewed_by' => $creator->id,
                'reviewer_notes' => $notes,
            ];
            if ($quotation->statusEnum() === QuotationStatus::ACCEPTED) {
                $quotation->update($attributes);

                continue;
            }

            app(QuotationStateEngine::class)->transition(
                model: $quotation,
                target: QuotationStatus::ACCEPTED,
                actor: $creator,
                metadata: ['attributes' => $attributes]
            );
        }
    }

    private function notifySupplier(PurchaseOrder $po, ?User $supplier): void
    {
        if (! $supplier) {
            return;
        }

        $this->notifications->send(
            $supplier,
            'po.issued',
            "po.issued:{$po->id}",
            'purchasing.copy.new_po_issued',
            'purchasing.notify.po_issued_body',
            route('supplier.purchase-orders.show', $po, absolute: false),
            'receipt text-primary',
            [
                'category' => NotificationCategory::OTHER,
                'po_id' => $po->id,
                'po_number' => $po->po_number,
            ],
            ['po' => $po->po_number],
        );
    }

    /**
     * A PR completes only when every item is on a PO; until then it stays in
     * bidding and competing quotations remain open.
     */
    private function settleRequisition(int $prId, User $creator): void
    {
        $pr = PurchaseRequisition::with(['items', 'awards'])->find($prId);
        if (! $pr) {
            return;
        }

        $orderedAwards = $pr->awards->whereNotNull('purchase_order_id');
        if ($pr->items->isEmpty() || $orderedAwards->count() !== $pr->items->count()) {
            if ($pr->status !== 'bidding') {
                app(PurchaseRequisitionStateEngine::class)->transition(
                    model: $pr,
                    target: PurchaseRequisitionStatus::BIDDING,
                    actor: $creator
                );
            }

            return;
        }

        if ($pr->statusEnum() !== PurchaseRequisitionStatus::COMPLETED) {
            app(PurchaseRequisitionStateEngine::class)->transition(
                model: $pr,
                target: PurchaseRequisitionStatus::COMPLETED,
                actor: $creator
            );
        }

        $this->rejectLosingQuotations($pr, $orderedAwards->pluck('quotation_id')->unique()->all(), $creator);
    }

    /** @param  array<int, int>  $winningQuotationIds */
    private function rejectLosingQuotations(PurchaseRequisition $pr, array $winningQuotationIds, User $creator): void
    {
        $losingQuotations = Quotation::where('pr_id', $pr->id)
            ->whereNotIn('id', $winningQuotationIds)
            ->whereIn('status', [Quotation::STATUS_SUBMITTED, 'revision_requested'])
            ->lockForUpdate()
            ->get();

        foreach ($losingQuotations as $quotation) {
            app(QuotationStateEngine::class)->transition(
                model: $quotation,
                target: QuotationStatus::REJECTED,
                actor: $creator,
                metadata: [
                    'attributes' => [
                        'reviewed_at' => now(),
                        'reviewed_by' => $creator->id,
                        'reviewer_notes' => __('purchasing.copy.awarded_to_alternative_supplier_offers'),
                    ],
                ]
            );
        }
    }

    /**
     * Mission 04-W (I-1, I-4): apply any submitted selection under the award
     * locks, then require an ordered quantity within 1..offered and, for a
     * different specification, an acceptance whose hash matches the current
     * offer. Every failing line is reported, keyed to its PR item.
     *
     * @param  Collection<int, PrItemAward>  $awards
     * @param  array<int, array{order_qty?: mixed, accept_spec?: mixed}>  $selections  keyed by pr_item_id
     *
     * @throws ValidationException
     */
    private function assertOrderable(Collection $awards, array $selections, User $creator): void
    {
        $awardService = app(PrItemAwardService::class);
        $errors = [];

        foreach ($awards as $award) {
            $quotationItem = $award->quotationItem;
            $quotationItem->setRelation('prItem', $award->prItem);
            $awardService->applySelection($award, $quotationItem, $selections[$award->pr_item_id] ?? [], $creator);

            $prItemId = (int) $award->pr_item_id;
            $material = $award->prItem?->material_name ?? '#'.$prItemId;
            $offered = (int) $quotationItem->fulfillment_quantity;
            if ($award->ordered_qty === null) {
                $errors["order_qty.{$prItemId}"] = __('procurement.ordered_quantity.order_qty_required', ['material' => $material, 'max' => $offered]);
            } elseif ($award->ordered_qty < 1 || $award->ordered_qty > $offered) {
                $errors["order_qty.{$prItemId}"] = __('procurement.ordered_quantity.order_qty_range', ['material' => $material, 'max' => $offered]);
            }

            if ($quotationItem->availability_comparison['specification']['code'] === 'different'
                && ! $award->isSpecAcceptanceCurrent($quotationItem->specificationSnapshot())) {
                $errors["accept_spec.{$prItemId}"] = __($award->spec_accepted_at === null
                    ? 'procurement.ordered_quantity.spec_acceptance_required'
                    : 'procurement.ordered_quantity.spec_acceptance_stale', ['material' => $material]);
            }
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }
    }

    /**
     * Frozen values are written once and never recomputed (I-17). KG and
     * amount follow the resolver's "selected" formula, rounded to 4 dp.
     */
    private function freezeOrderedValues(PrItemAward $award, PurchaseOrder $po, User $creator): void
    {
        $quotationItem = $award->quotationItem;
        $weightPerUnit = Money::normalize($quotationItem->offered_weight_per_unit ?? $award->prItem?->weight_needed, 4);
        $totalWeight = Money::multiply($award->ordered_qty, $weightPerUnit, 4);
        $pricePerKg = Money::normalize($quotationItem->price_per_kg, 4);
        $amount = Money::multiply($totalWeight, $pricePerKg, 4);

        $award->forceFill([
            'purchase_order_id' => $po->id,
            'ordered_weight_per_unit' => $weightPerUnit,
            'ordered_total_weight_kg' => $totalWeight,
            'ordered_price_per_kg' => $pricePerKg,
            'ordered_amount' => $amount,
        ])->save();

        PrItemAwardEvent::create([
            'pr_item_award_id' => $award->id,
            'pr_id' => $award->pr_id,
            'pr_item_id' => $award->pr_item_id,
            'quotation_item_id' => $award->quotation_item_id,
            'purchase_order_id' => $po->id,
            'event' => PrItemAwardEvent::ORDERED_VALUES_FROZEN,
            'payload' => [
                'ordered_qty' => $award->ordered_qty,
                'ordered_weight_per_unit' => $weightPerUnit,
                'ordered_total_weight_kg' => $totalWeight,
                'ordered_price_per_kg' => $pricePerKg,
                'ordered_amount' => $amount,
                'requested_qty' => $award->prItem?->quantity_value,
                'offered_qty' => $quotationItem->fulfillment_quantity,
                'offer_version' => app(NegotiationAwardGuard::class)->offerVersionNumberFor((int) $award->quotation_id),
            ],
            'actor_id' => $creator->id,
        ]);
    }

    /**
     * Mission 04-R fail-closed legacy guard (I-21). Without the ordered-quantity
     * write path, a PO line is the full offer. The path cannot freeze a
     * Purchasing selection or price a non-offer quantity, so it refuses instead
     * of silently ordering the offer:
     *  (b) any unassigned award carrying a selection (ordered qty or spec
     *      acceptance), whatever the quantities;
     *  (a) an unselected offer whose quantity differs from the PR quantity.
     *
     * @param  Collection<int, PrItemAward>  $awards
     *
     * @throws InvalidArgumentException
     */
    private function assertLegacyOrderable(Collection $awards): void
    {
        foreach ($awards as $award) {
            $context = ' ['.($award->purchaseRequisition?->pr_number ?? '#'.$award->pr_id).', award '.$award->id.']';

            if ($award->purchase_order_id === null && $award->hasPurchasingSelection()) {
                throw new InvalidArgumentException(__('procurement.ordered_quantity.selection_unfinalizable').$context);
            }

            $offered = $award->quotationItem?->fulfillment_quantity;
            $requested = $award->prItem?->quantity_value;
            if ($offered !== null && $requested !== null && (int) $offered !== (int) $requested) {
                throw new InvalidArgumentException(__('procurement.ordered_quantity.selection_required').$context);
            }
        }
    }

    /**
     * The single (port, incoterm) pair shared by every participating PR, read
     * from the rows locked above. NULL is a distinct value: two legacy PRs
     * without logistics still consolidate, NULL never mixes with a value.
     *
     * @param  Collection<int, int>  $prIds
     * @param  Collection<int, PurchaseRequisition>  $requisitions
     * @return array{0: ?string, 1: ?string}
     *
     * @throws InvalidArgumentException
     */
    private function uniformLogistics(Collection $prIds, Collection $requisitions): array
    {
        $terms = $prIds->map(function (int $prId) use ($requisitions): array {
            $pr = $requisitions->get($prId);

            return [
                'pr' => $pr?->pr_number ?? '#'.$prId,
                'port' => $pr?->port_of_discharge,
                'incoterm' => $pr?->incoterm,
            ];
        });

        $distinct = $terms->unique(fn (array $term) => json_encode([$term['port'], $term['incoterm']]));

        if ($distinct->count() > 1) {
            throw new InvalidArgumentException(__('procurement.logistics.mixed_consolidation', [
                'details' => $terms
                    ->map(fn (array $term) => $term['pr'].' ('.LogisticsTerms::describe($term['port'], $term['incoterm']).')')
                    ->implode(' ≠ '),
            ]));
        }

        $term = $terms->first();

        return [$term['port'] ?? null, $term['incoterm'] ?? null];
    }
}
