<?php

namespace App\Http\Controllers\Purchasing;

use App\Enums\QuotationStatus;
use App\Http\Controllers\Controller;
use App\Http\Requests\Export\Filters\QuotationExportFilters;
use App\Models\Conversation;
use App\Models\ExchangeRate;
use App\Models\Period;
use App\Models\PrItem;
use App\Models\PrItemAward;
use App\Models\PrItemAwardEvent;
use App\Models\PurchaseRequisition;
use App\Models\Quotation;
use App\Models\QuotationItem;
use App\Models\User;
use App\Services\NotificationService;
use App\Services\Pricing\HistoricalReferencePriceService;
use App\Services\Pricing\ReferencePriceBenchmarkResolver;
use App\Services\Pricing\ReferencePriceRuleResolver;
use App\Services\PrItemAwardService;
use App\Services\Procurement\QuotationStateEngine;
use App\Services\PurchaseOrderGenerationService;
use App\Services\RegionalDisplayFormatter;
use App\Support\BusinessTime;
use App\Support\Grid\GridResponse;
use App\Support\Grid\PurchasingQuotationGridBuilder;
use App\Support\NotificationCategory;
use App\Support\Procurement\LogisticsTerms;
use App\Support\Procurement\OrderSelectionInput;
use App\Support\Procurement\ProcurementFeatures;
use App\Support\PurchasingNavigation;
use App\Support\StatusHelper;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

class QuotationListController extends Controller
{
    public function __construct(private readonly NotificationService $notifications) {}

    /**
     * List all incoming quotations for Purchasing.
     */
    public function index(Request $request, PurchasingQuotationGridBuilder $gridBuilder, RegionalDisplayFormatter $regionalFormatter)
    {
        $filters = QuotationExportFilters::validated($request);
        $ssr = $gridBuilder->ssrPayload($request);
        $quotations = $ssr['quotations'];

        PurchasingNavigation::rememberRecordWindow(
            'purchasing.quotations.index',
            $quotations->getCollection()->map->getRouteKey()->all(),
        );

        $suppliers = User::importEligible()
            ->orWhereIn('id', DB::table('quotations')->distinct()->pluck('supplier_id'))
            ->orderBy('name')->get();

        // Grid-first deep links: status, currency and PR number land in their filter cells; criteria
        // without a column (supplier, period, submitted month) become removable scope chips.
        $initialFilters = array_filter([
            'status' => isset($filters['status']) ? ['op' => 'eq', 'val' => $filters['status']] : null,
            'currency' => isset($filters['currency']) ? ['op' => 'eq', 'val' => $filters['currency']] : null,
            'pr_number' => trim((string) ($filters['pr_number'] ?? '')) !== '' ? ['op' => 'contains', 'val' => trim((string) $filters['pr_number'])] : null,
        ]);
        $initialSearch = trim((string) ($filters['search'] ?? ''));
        $scopeChips = $this->indexScopeChips($filters, $suppliers, $regionalFormatter);

        return view('purchasing.quotations.index', array_merge($ssr, compact('suppliers', 'initialFilters', 'initialSearch', 'scopeChips')));
    }

    /**
     * @param  array<string, mixed>  $filters  Output of QuotationExportFilters::validated() (supplier already resolved).
     * @return list<array{name: string, value: string, label: string, valueLabel: string}>
     */
    private function indexScopeChips(array $filters, Collection $suppliers, RegionalDisplayFormatter $regionalFormatter): array
    {
        $chips = [];
        if (! empty($filters['supplier_id'])) {
            $supplier = $suppliers->firstWhere('id', (int) $filters['supplier_id'])
                ?? User::query()->find((int) $filters['supplier_id']);
            if ($supplier instanceof User) {
                $chips[] = ['name' => 'supplier_id', 'value' => (string) $supplier->getRouteKey(), 'label' => __('purchasing.copy.supplier'), 'valueLabel' => (string) $supplier->name];
            }
        }
        if (! empty($filters['period_id'])) {
            $period = Period::query()->find((int) $filters['period_id']);
            if ($period instanceof Period) {
                $chips[] = ['name' => 'period_id', 'value' => (string) $period->id, 'label' => __('purchasing.copy.period'), 'valueLabel' => (string) $period->name];
            }
        }
        foreach (['date_from' => 'from_month', 'date_to' => 'to_month'] as $key => $labelKey) {
            if (! empty($filters[$key])) {
                $chips[] = [
                    'name' => $key,
                    'value' => (string) $filters[$key],
                    'label' => __('purchasing.copy.'.$labelKey),
                    'valueLabel' => $regionalFormatter->monthYear(BusinessTime::parseDate($filters[$key].'-01')),
                ];
            }
        }

        return $chips;
    }

    public function gridData(Request $request, PurchasingQuotationGridBuilder $gridBuilder): GridResponse
    {
        return $gridBuilder->gridResponse($request);
    }

    private function resolveSupplierFilter(mixed $value): ?User
    {
        if ($value === null || $value === '') {
            return null;
        }

        abort_unless(is_string($value) && ! ctype_digit($value), 404);

        $supplier = (new User)->resolveRouteBinding($value);
        abort_unless($supplier instanceof User && $supplier->role === 'supplier', 404);

        return $supplier;
    }

    /**
     * Show quotation details.
     */
    public function show($id)
    {
        $quotation = Quotation::with([
            'supplier.supplier',
            'purchaseRequisition.awards',
            'purchaseRequisition.period',
            'items.prItem',
            'items.attachments',
            'exchange_rate',
            'attachments',
            'purchaseOrders',
            'reviewer',
        ])->findOrFail($id);

        // Use the quotation exchange-rate snapshot for consistent history conversion.
        $quotationRate = $quotation->exchange_rate;
        $latestRate = ExchangeRate::latestRate($quotation->currency);

        // Check whether a PO can be created.
        $hasAvailableItems = $quotation->hasAvailableItems();
        $awardsByPrItem = $quotation->purchaseRequisition->awards->keyBy('pr_item_id');
        $directPoItems = $quotation->items->map(function (QuotationItem $item) use ($awardsByPrItem): array {
            $award = $awardsByPrItem->get($item->pr_item_id);
            $eligible = $item->is_available && ($award === null || $award->purchase_order_id === null);
            $skipReason = match (true) {
                ! $item->is_available => 'Unavailable - skipped',
                $award?->purchase_order_id !== null => __('purchasing.copy.already_assigned_to_po_skipped'),
                default => null,
            };

            $specDifferent = $item->is_available && $item->availability_comparison['specification']['code'] === 'different';

            return [
                'item' => $item,
                'eligible' => $eligible,
                'skip_reason' => $skipReason,
                'amount' => $eligible ? (float) $item->resolved_amount : 0.0,
                // M04-W Order Qty controls (the award is reused when it points here).
                'ordered_qty' => (int) $award?->quotation_item_id === (int) $item->id ? $award?->ordered_qty : null,
                'spec_different' => $specDifferent,
                'spec_accepted' => $specDifferent && (int) $award?->quotation_item_id === (int) $item->id
                    && $award->isSpecAcceptanceCurrent($item->specificationSnapshot()),
            ];
        });
        $directPoTotalAmount = round((float) $directPoItems->sum('amount'), 4, PHP_ROUND_HALF_UP);
        $directPoTotalIdr = $quotationRate
            ? round($directPoTotalAmount * (float) $quotationRate->rate_to_idr, 4, PHP_ROUND_HALF_UP)
            : null;

        $canCreatePo = in_array($quotation->status, Quotation::AWARD_ELIGIBLE_STATUSES, true)
            && $quotation->purchaseOrders->isEmpty()
            && $quotation->purchaseRequisition->status !== 'completed'
            && ! $quotation->isExpired()
            && $directPoItems->contains('eligible', true);

        // Review controls follow the same rule the review actions enforce.
        $reviewLocked = $quotation->isReferencedByAwardOrPurchaseOrder();
        $canRequestRevision = ($quotation->canRequestRevision() || $quotation->canRequestValidityUpdateForExpiredAward())
            && ! in_array($quotation->purchaseRequisition->status, ['completed', PurchaseRequisition::STATUS_CANCELLED], true);
        $chatAvailable = in_array($quotation->status, ['submitted', 'revision_requested', 'accepted', 'all_unavailable'], true);
        $supplierDisplayName = $quotation->supplier->supplier->company_name
            ?? $quotation->supplier->name
            ?? __('purchasing.copy.supplier');

        $orderedQuantityWriteEnabled = ProcurementFeatures::orderedQuantityWriteEnabled();
        // Live Historical Rules reference price (Purchasing-only; current year YTD, never writes).
        $availableItems = $quotation->items->filter(fn (QuotationItem $item): bool => $item->is_available);
        $availableItems->each(fn (QuotationItem $item) => $item->setRelation('quotation', $quotation));
        $prItemsForBenchmark = $availableItems->pluck('prItem')->filter()->values();

        $historicalRefService = app(HistoricalReferencePriceService::class);
        $historicalRefService->clearMemo();
        app(ReferencePriceRuleResolver::class)->preload();
        $historicalRefService->preloadForBenchmarkPairs($prItemsForBenchmark, $availableItems);

        $benchmarkResolver = app(ReferencePriceBenchmarkResolver::class);
        $referencePrices = $availableItems
            ->mapWithKeys(fn (QuotationItem $item): array => [
                $item->id => $item->prItem
                    ? $benchmarkResolver->resolve(
                        prItem: $item->prItem,
                        quotationItem: $item,
                        targetCurrency: (string) $quotation->currency,
                        allYears: false,
                    )
                    : null,
            ])
            ->filter();

        $recordNav = PurchasingNavigation::recordWindowNavigation(
            'purchasing.quotations.index',
            'purchasing.quotations.show',
            $quotation->getRouteKey(),
        );

        return view('purchasing.quotations.show', compact(
            'quotation',
            'quotationRate',
            'latestRate',
            'canCreatePo',
            'canRequestRevision',
            'reviewLocked',
            'chatAvailable',
            'supplierDisplayName',
            'hasAvailableItems',
            'directPoItems',
            'directPoTotalAmount',
            'directPoTotalIdr',
            'orderedQuantityWriteEnabled',
            'referencePrices',
            'recordNav'
        ));
    }

    /**
     * Atomically award eligible items from one quotation and generate its PO.
     */
    public function generatePo(
        Request $request,
        $id,
        PrItemAwardService $awardService,
        PurchaseOrderGenerationService $poService
    ) {
        $validated = $request->validate([
            'estimated_arrival' => 'nullable|date',
            'notes' => 'nullable|string|max:1000',
            'port_of_discharge' => ['required', Rule::in(LogisticsTerms::ports())],
            'confirm_port_of_discharge' => 'accepted',
            // M04-W: values are validated per line by PrItemAwardService.
            'order_qty' => 'nullable|array',
            'accept_spec' => 'nullable|array',
        ], [
            'confirm_port_of_discharge.accepted' => __('purchasing.copy.confirm_port_of_discharge_required'),
        ]);
        $orderSelections = OrderSelectionInput::fromRequest($request);

        $prId = Quotation::query()->whereKey($id)->value('pr_id');
        abort_if($prId === null, 404);

        try {
            $po = DB::transaction(function () use ($id, $prId, $request, $validated, $orderSelections, $awardService, $poService) {
                $lockedPr = PurchaseRequisition::query()
                    ->whereKey($prId)
                    ->lockForUpdate()
                    ->firstOrFail();

                $lockedPrItems = PrItem::query()
                    ->where('pr_id', $lockedPr->id)
                    ->orderBy('id')
                    ->lockForUpdate()
                    ->get()
                    ->keyBy('id');

                $lockedQuotation = Quotation::query()
                    ->whereKey($id)
                    ->lockForUpdate()
                    ->firstOrFail();

                if ((int) $lockedQuotation->pr_id !== (int) $lockedPr->id) {
                    throw new InvalidArgumentException(__('purchasing.copy.the_quotation_no_longer_belongs_to_this_purchase_requisition'));
                }

                if ($lockedPr->status === PurchaseRequisition::STATUS_CANCELLED) {
                    throw new InvalidArgumentException(__('purchasing.copy.pr_cancelled_action_blocked'));
                }

                if ($lockedPr->status === 'completed') {
                    throw new InvalidArgumentException(__('purchasing.copy.a_purchase_order_cannot_be_generated_because_this_purchase_requisition_is_already_completed'));
                }

                if (! in_array($lockedQuotation->status, Quotation::AWARD_ELIGIBLE_STATUSES, true)) {
                    throw new InvalidArgumentException(__('purchasing.errors.ineligible_quotation', ['status' => StatusHelper::quotationLabel($lockedQuotation->status)]));
                }

                if ($lockedQuotation->isExpired()) {
                    throw new InvalidArgumentException(__('purchasing.copy.this_quotation_has_expired_ask_the_supplier_to_submit_a_revision_before_generating_a_purchase_order'));
                }

                if ($lockedQuotation->purchaseOrders()->exists()) {
                    throw new InvalidArgumentException(__('purchasing.copy.this_quotation_is_already_assigned_to_a_purchase_order'));
                }

                $lockedQuotationItems = QuotationItem::query()
                    ->where('quotation_id', $lockedQuotation->id)
                    ->orderBy('id')
                    ->lockForUpdate()
                    ->get();

                $lockedAwards = PrItemAward::query()
                    ->whereIn('pr_item_id', $lockedPrItems->keys())
                    ->orderBy('id')
                    ->lockForUpdate()
                    ->get()
                    ->keyBy('pr_item_id');

                $selections = [];
                foreach ($lockedQuotationItems as $quotationItem) {
                    if (! $lockedPrItems->has($quotationItem->pr_item_id)) {
                        throw new InvalidArgumentException(__('purchasing.copy.a_quotation_item_no_longer_belongs_to_this_purchase_requisition'));
                    }

                    $existingAward = $lockedAwards->get($quotationItem->pr_item_id);
                    if (! $quotationItem->is_available || $existingAward?->purchase_order_id !== null) {
                        continue;
                    }

                    $selections[(int) $quotationItem->pr_item_id] = (int) $quotationItem->id;
                }

                if ($selections === []) {
                    throw new InvalidArgumentException(__('purchasing.copy.no_available_quotation_items_remain_eligible_for_purchase_order_generation'));
                }

                $awards = $awardService->awardBatch($lockedPr, $selections, $request->user(), $orderSelections);
                $purchaseOrders = $poService->generateFromAwards($awards, $request->user(), [
                    'estimated_arrival' => $validated['estimated_arrival'] ?? null,
                    'notes' => $validated['notes'] ?? null,
                    'port_of_discharge' => $validated['port_of_discharge'],
                ]);

                if ($purchaseOrders->count() !== 1) {
                    throw new InvalidArgumentException(__('purchasing.copy.direct_quotation_generation_must_produce_exactly_one_purchase_order'));
                }

                return $purchaseOrders->firstOrFail();
            });
        } catch (ValidationException $exception) {
            // Line-keyed order quantity / acceptance errors (M04-W).
            throw $exception;
        } catch (InvalidArgumentException $exception) {
            return back()->withInput()->with('error', $exception->getMessage());
        } catch (UniqueConstraintViolationException $exception) {
            report($exception);

            return back()->withInput()->with(
                'error',
                __('purchasing.copy.the_quotation_selection_or_purchase_order_state_changed_while_it_was_being_finalized_please_refresh')
            );
        } catch (\Throwable $exception) {
            report($exception);

            return back()->withInput()->with('error', __('purchasing.copy.failed_to_generate_the_purchase_order_from_this_quotation'));
        }

        return redirect()->route('purchasing.purchase-orders.show', $po)
            ->with('success', __('purchasing.feedback.po_created', ['po' => $po->po_number]));
    }

    public function accept(Request $request, $id)
    {
        $request->validate(['reviewer_notes' => 'nullable|string|max:1000']);

        try {
            $quotation = DB::transaction(function () use ($id, $request) {
                $quotation = $this->lockQuotationForReview($id);
                $quotation->load(['supplier', 'purchaseRequisition', 'purchaseOrders', 'items']);
                if ($quotation->purchaseRequisition->status === PurchaseRequisition::STATUS_CANCELLED) {
                    throw new InvalidArgumentException(__('purchasing.copy.pr_cancelled_action_blocked'));
                }
                $this->assertNotReferencedByAwardOrPurchaseOrder($quotation);

                if (! $quotation->canApproveBy(auth()->user())) {
                    throw new InvalidArgumentException(__('purchasing.copy.this_quotation_cannot_be_accepted'));
                }
                if (! $quotation->hasAvailableItems()) {
                    throw new InvalidArgumentException(__('purchasing.copy.this_quotation_cannot_be_accepted_because_all_items_are_marked_as_not_available_by_the_supplier'));
                }
                if ($quotation->isExpired()) {
                    throw new InvalidArgumentException(__('purchasing.copy.this_quotation_has_expired_ask_the_supplier_to_submit_a_revision_before_accepting_it'));
                }

                $quotation = app(QuotationStateEngine::class)->transition(
                    model: $quotation,
                    target: QuotationStatus::ACCEPTED,
                    actor: auth()->user(),
                    metadata: [
                        'attributes' => [
                            'reviewed_at' => now(),
                            'reviewed_by' => auth()->id(),
                            'reviewer_notes' => $request->input('reviewer_notes'),
                        ],
                    ]
                );

                return $quotation;
            });
        } catch (InvalidArgumentException $exception) {
            return back()->with('error', $exception->getMessage());
        }

        $this->notifySupplierOfReview($quotation, 'accepted', 'purchasing.notify.accepted_title', 'purchasing.notify.accepted_body');

        return back()->with('success', __('purchasing.copy.quotation_successfully_accepted'));
    }

    public function reject(Request $request, $id)
    {
        $request->validate([
            'reviewer_notes' => 'required|string|max:1000',
        ], [
            'reviewer_notes.required' => __('purchasing.copy.rejection_notes_are_required'),
        ]);

        try {
            $quotation = DB::transaction(function () use ($id, $request) {
                $quotation = $this->lockQuotationForReview($id);
                $quotation->load(['supplier', 'purchaseRequisition', 'purchaseOrders', 'items']);
                if ($quotation->purchaseRequisition->status === PurchaseRequisition::STATUS_CANCELLED) {
                    throw new InvalidArgumentException(__('purchasing.copy.pr_cancelled_action_blocked'));
                }
                $this->assertNotReferencedByAwardOrPurchaseOrder($quotation);

                if (! $quotation->canApproveBy(auth()->user())) {
                    throw new InvalidArgumentException(__('purchasing.copy.this_quotation_cannot_be_rejected'));
                }
                if (! $quotation->hasAvailableItems()) {
                    throw new InvalidArgumentException(__('purchasing.copy.cannot_reject_a_quotation_that_has_no_available_items'));
                }

                $quotation = app(QuotationStateEngine::class)->transition(
                    model: $quotation,
                    target: QuotationStatus::REJECTED,
                    actor: auth()->user(),
                    metadata: [
                        'attributes' => [
                            'reviewed_at' => now(),
                            'reviewed_by' => auth()->id(),
                            'reviewer_notes' => $request->reviewer_notes,
                        ],
                    ]
                );

                return $quotation;
            });
        } catch (InvalidArgumentException $exception) {
            return back()->with('error', $exception->getMessage());
        }

        $this->notifySupplierOfReview($quotation, 'rejected', 'purchasing.notify.rejected_title', 'purchasing.notify.rejected_body');

        return back()->with('success', __('purchasing.copy.quotation_successfully_rejected'));
    }

    /**
     * Ask the supplier to revise an expired quotation.
     */
    public function requestRevision(Request $request, $id)
    {
        $request->validate([
            'revision_note' => 'required|string|max:1000',
        ], [
            'revision_note.required' => __('purchasing.copy.revision_notes_are_required'),
        ]);

        $revisionNote = trim((string) $request->input('revision_note', ''));
        try {
            $quotation = DB::transaction(function () use ($id, $revisionNote) {
                $quotation = $this->lockQuotationForReview($id);
                $quotation->load(['supplier.supplier', 'purchaseRequisition', 'purchaseOrders', 'items']);
                if ($quotation->purchaseRequisition->status === PurchaseRequisition::STATUS_CANCELLED) {
                    throw new InvalidArgumentException(__('purchasing.copy.pr_cancelled_action_blocked'));
                }
                if ($quotation->purchaseRequisition->status === 'completed') {
                    throw new InvalidArgumentException(__('purchasing.copy.the_pr_is_completed_a_quotation_revision_cannot_be_requested'));
                }

                if ($quotation->isReferencedByAwardOrPurchaseOrder()) {
                    if (! $quotation->canRequestValidityUpdateForExpiredAward()) {
                        throw new InvalidArgumentException(__('notifications.conversation.quotation_in_use'));
                    }

                    $this->releaseUnorderedAwardsForExpiredRevision($quotation);
                } elseif (! $quotation->canRequestRevision()) {
                    throw new InvalidArgumentException(__('purchasing.copy.a_revision_can_only_be_requested_for_submitted_or_unavailable_quotations_that_have_not_been_used_to'));
                }

                $quotation = app(QuotationStateEngine::class)->transition(
                    model: $quotation,
                    target: QuotationStatus::REVISION_REQUESTED,
                    actor: auth()->user(),
                    metadata: [
                        'attributes' => [
                            'reviewed_at' => now(),
                            'reviewed_by' => auth()->id(),
                            'reviewer_notes' => $revisionNote !== '' ? $revisionNote : null,
                        ],
                    ]
                );

                $conversation = Conversation::firstOrCreate([
                    'conversable_type' => PurchaseRequisition::class,
                    'conversable_id' => $quotation->pr_id,
                    'purchasing_user_id' => auth()->id(),
                    'supplier_user_id' => $quotation->supplier_id,
                ]);

                $message = __(! $quotation->hasAvailableItems()
                    ? 'notifications.conversation.revise_unavailable'
                    : 'notifications.conversation.revise_expired', [
                        'pr_number' => $quotation->purchaseRequisition->pr_number ?? '#'.$quotation->pr_id,
                    ]);

                if ($revisionNote !== '') {
                    $message = __('notifications.conversation.with_revision_note', ['message' => $message, 'note' => $revisionNote]);
                }

                $conversation->messages()->create([
                    'sender_id' => auth()->id(),
                    'body' => $message,
                ]);

                return $quotation;
            });
        } catch (InvalidArgumentException $exception) {
            return back()->with('error', $exception->getMessage());
        }

        $this->notifySupplierOfReview(
            $quotation,
            'revision_requested',
            'purchasing.copy.quotation_revision_requested',
            'purchasing.notify.revision_body',
        );

        $showParameters = [$quotation];
        if (PurchasingNavigation::isSafeUrl($request->input('return_url'))) {
            $showParameters['return_url'] = $request->input('return_url');
        }

        return redirect()->route('purchasing.quotations.show', $showParameters)
            ->with('success', __('purchasing.copy.quotation_revision_request_has_been_sent_to_the_supplier'));
    }

    /**
     * Lock the requisition before the quotation, the order every award, PO,
     * supplier and conversation writer uses, so a review cannot interleave with
     * an award being saved for the same quotation.
     */
    private function lockQuotationForReview($id): Quotation
    {
        $prId = Quotation::query()->whereKey($id)->value('pr_id');
        abort_if($prId === null, 404);

        PurchaseRequisition::query()->whereKey($prId)->lockForUpdate()->firstOrFail();

        return Quotation::query()->whereKey($id)->where('pr_id', $prId)->lockForUpdate()->firstOrFail();
    }

    private function assertNotReferencedByAwardOrPurchaseOrder(Quotation $quotation): void
    {
        if ($quotation->isReferencedByAwardOrPurchaseOrder()) {
            throw new InvalidArgumentException(__('notifications.conversation.quotation_in_use'));
        }
    }

    private function releaseUnorderedAwardsForExpiredRevision(Quotation $quotation): void
    {
        $awards = $quotation->referencingAwardsQuery()
            ->whereNull('purchase_order_id')
            ->orderBy('id')
            ->lockForUpdate()
            ->get();

        foreach ($awards as $award) {
            PrItemAwardEvent::create([
                'pr_item_award_id' => $award->id,
                'pr_id' => $award->pr_id,
                'pr_item_id' => $award->pr_item_id,
                'quotation_item_id' => $award->quotation_item_id,
                'purchase_order_id' => null,
                'event' => 'award_released_for_revision',
                'payload' => [
                    'quotation_id' => $quotation->id,
                    'reason' => 'expired_quotation_revision_requested',
                ],
                'actor_id' => auth()->id(),
            ]);

            $award->delete();
        }
    }

    private function notifySupplierOfReview(Quotation $quotation, string $eventSuffix, string $title, string $message): void
    {
        $quotation->loadMissing(['supplier', 'purchaseRequisition']);
        $reviewKey = $quotation->reviewed_at?->format('YmdHis.u') ?? $quotation->updated_at?->format('YmdHis.u');

        $this->notifications->send(
            $quotation->supplier,
            "quotation.{$eventSuffix}",
            "quotation.{$eventSuffix}:{$quotation->id}:{$reviewKey}",
            $title,
            $message,
            route('supplier.quotations.show', $quotation, absolute: false),
            $eventSuffix === 'revision_requested' ? 'refresh-cw text-warning' : 'tags text-primary',
            [
                'category' => NotificationCategory::QUOTATION,
                'quotation_id' => $quotation->id,
                'pr_id' => $quotation->pr_id,
                'pr_number' => $quotation->purchaseRequisition->pr_number,
            ],
            ['pr_number' => $quotation->purchaseRequisition->pr_number ?? '-'],
        );
    }
}
