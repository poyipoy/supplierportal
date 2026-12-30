<?php

namespace App\Http\Controllers\Purchasing;

use App\Enums\PurchaseOrderStatus;
use App\Exceptions\BusinessRuleArgumentException;
use App\Exceptions\BusinessRuleException;
use App\Http\Controllers\Controller;
use App\Http\Requests\Export\Filters\PurchaseOrderExportFilters;
use App\Http\Requests\Procurement\ShortClosePurchaseOrderRequest;
use App\Models\PrItemAward;
use App\Models\PurchaseOrder;
use App\Models\Quotation;
use App\Models\Shipment;
use App\Models\User;
use App\Services\MaterialProgressService;
use App\Services\NotificationService;
use App\Services\Procurement\PoAcknowledgementService;
use App\Services\Procurement\PurchaseOrderDeliveryMetricsService;
use App\Services\Procurement\PurchaseOrderShortCloseService;
use App\Services\Procurement\PurchaseOrderStateEngine;
use App\Services\RegionalDisplayFormatter;
use App\Services\UserPreferenceService;
use App\Support\BusinessTime;
use App\Support\Grid\GridRequest;
use App\Support\Grid\GridResponse;
use App\Support\Grid\PurchaseOrderGridBuilder;
use App\Support\Grid\TableViewRegistry;
use App\Support\Negotiation\NegotiationPresenter;
use App\Support\NotificationCategory;
use App\Support\PortalPath;
use App\Support\PurchasingNavigation;
use App\Support\ServerTabsResponse;
use Illuminate\Contracts\View\View;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

class PurchaseOrderController extends Controller
{
    public function __construct(private readonly NotificationService $notifications) {}

    /**
     * List all POs.
     */
    public function index(Request $request, UserPreferenceService $preferences, RegionalDisplayFormatter $regionalFormatter, PurchaseOrderGridBuilder $gridBuilder)
    {
        $filters = PurchaseOrderExportFilters::validated($request, index: true);

        $suppliers = User::importEligible()
            ->orWhereIn('id', DB::table('purchase_orders')->distinct()->pluck('supplier_id'))
            ->get();

        $userPrefs = $request->user() ? $preferences->for($request->user()) : [];
        $pageSize = (int) ($userPrefs['page_size'] ?? GridRequest::DEFAULT_PAGE_SIZE);
        $tableViewPayload = TableViewRegistry::ssrPayload($request->user(), PurchaseOrderGridBuilder::TABLE_KEY, $request);
        $gridColumns = $gridBuilder->columnDefinitions();

        // Grid-first deep links: a status link lands in the Status filter cell; criteria without a
        // column (supplier, created date) become removable scope chips sent as grid parameters.
        $initialFilters = isset($filters['status']) ? ['status' => ['op' => 'eq', 'val' => $filters['status']]] : [];
        $initialSearch = trim((string) ($filters['search'] ?? $filters['po_number'] ?? ''));
        $scopeChips = $this->indexScopeChips($filters, $suppliers, $regionalFormatter);

        return view('purchasing.po.index', compact(
            'suppliers',
            'pageSize',
            'tableViewPayload',
            'gridColumns',
            'initialFilters',
            'initialSearch',
            'scopeChips',
        ));
    }

    /**
     * @param  array<string, mixed>  $filters  Output of PurchaseOrderExportFilters::validated() (supplier already resolved).
     * @return list<array{name: string, value: string, label: string, valueLabel: string}>
     */
    private function indexScopeChips(array $filters, Collection $suppliers, RegionalDisplayFormatter $regionalFormatter): array
    {
        $chips = [];
        if (! empty($filters['supplier_id'])) {
            $supplierIds = is_array($filters['supplier_id'])
                ? array_map('intval', $filters['supplier_id'])
                : [(int) $filters['supplier_id']];
            $matchedSuppliers = collect($supplierIds)
                ->map(static fn (int $sid) => $suppliers->firstWhere('id', $sid) ?? User::query()->find($sid))
                ->filter(static fn ($u): bool => $u instanceof User)
                ->values();
            if ($matchedSuppliers->isNotEmpty()) {
                $first = $matchedSuppliers->first();
                $valueLabel = $matchedSuppliers->count() === 1
                    ? (string) $first->name
                    : __('table.lookup.selected_summary_more', ['first' => (string) $first->name, 'count' => $matchedSuppliers->count() - 1]);
                $valueStr = $matchedSuppliers->map(static fn (User $u): string => (string) $u->getRouteKey())->implode(',');
                $chips[] = ['name' => 'supplier_id', 'value' => $valueStr, 'label' => __('purchasing.copy.supplier'), 'valueLabel' => $valueLabel];
            }
        }
        foreach (['start_date', 'end_date'] as $key) {
            if (! empty($filters[$key])) {
                $chips[] = [
                    'name' => $key,
                    'value' => (string) $filters[$key],
                    'label' => __('purchasing.copy.'.$key),
                    'valueLabel' => (string) $regionalFormatter->date(BusinessTime::parseDate((string) $filters[$key])),
                ];
            }
        }

        return $chips;
    }

    /**
     * Structured, typed, zero-raw-HTML AG Grid endpoint for Purchasing Purchase Orders.
     */
    public function gridData(Request $request, PurchaseOrderGridBuilder $gridBuilder): GridResponse
    {
        return $gridBuilder->gridResponse($request);
    }

    /**
     * Redirect the retired quotation-level PO entry point to item-level awards.
     */
    public function create($quotation_id)
    {
        $quotation = Quotation::with('purchaseRequisition')->findOrFail($quotation_id);

        return redirect()->route('purchasing.comparison.show', $quotation->purchaseRequisition)
            ->with('error', __('purchasing.copy.new_purchase_orders_must_be_finalized_through_item_offer_selection'));
    }

    /**
     * Reject the retired quotation-level PO write contract.
     */
    public function store(Request $request)
    {
        $request->validate([
            'quotation_ids' => 'required|array|min:1',
            'quotation_ids.*' => 'required|integer|distinct|exists:quotations,id',
            'estimated_arrival' => 'required|date',
            'notes' => 'nullable|string',
        ]);

        return back()->withInput()->with(
            'error',
            __('purchasing.copy.new_purchase_orders_must_be_created_from_valid_item_offer_selections')
        );
    }

    /**
     * PO details: Info, Documents, Timeline.
     */
    public function show($id)
    {
        $po = PurchaseOrder::with([
            'supplier.supplier',
            'quotations.supplier',
            'quotations.items.prItem',
            'quotations.purchaseRequisition.period',
            'quotations.exchange_rate',
            'documents',
            'creator',
            'qcInspections.inspector',
            'qcInspections.items.prItem',
            'qcInspections.attachments',
            'qcInspections.materialClaims' => fn ($claims) => $claims->withTrashed(),
            'materialClaims',
            'awards.latestProgressUpdate.updatedByUser',
            'awards.prItem',
            'awards.quotation',
            'awards.quotationItem',
            'shipmentItems.shipment.documents.latestAttachment.fileInspection',
            'shipmentItems.shipment.items.purchaseOrder:id,po_number',
            'shipmentItems.shipment.mtcAttachments.fileInspection',
            'shipmentItems.shipment.mtcAttachments.uploader',
            'referencePriceSnapshots.award.prItem',
            'referencePriceSnapshots.referencePrice',
            'referencePriceSnapshots.mainCalculationSnapshot.rule',
            'referencePriceSnapshots.mainCalculationSnapshot.sources',
            'referencePriceSnapshots.alternativeCalculationSnapshot.rule',
            'referencePriceSnapshots.alternativeCalculationSnapshot.sources',
            'supplierSalesContractAttachment',
            'purchasingSalesContractAttachment',
            'shortClosedBy:id,name',
        ])->findOrFail($id);

        // Collect rates per quotation for display
        $quotationRates = $po->quotations->mapWithKeys(function ($q) {
            return [$q->id => $q->exchange_rate];
        });

        // Material progress projections and summary
        $progressService = app(MaterialProgressService::class);
        $poProgressSummary = $progressService->poSummary($po);
        $itemProjections = collect($poProgressSummary['items'] ?? []);

        // Customs summary derives the PO-level status from active shipment
        // documents on read; po_documents is refreshed by every write path.
        $customsSummary = $po->customsDocumentationSummary();
        $customsProgress = $po->customsDocumentationProgress();
        $completionMeta = app(PurchaseOrderDeliveryMetricsService::class)
            ->customsCompletionMeta($customsSummary);
        $completedDocs = $completionMeta['completedDocs'];
        $totalDocs = $completionMeta['totalDocs'];
        $allDocsComplete = $completionMeta['allDocsComplete'];
        $docProgress = $completionMeta['docProgress'];
        $recordNav = PurchasingNavigation::recordWindowNavigation(
            'purchasing.purchase-orders.index',
            'purchasing.purchase-orders.show',
            $po->getRouteKey(),
        );

        $offerBases = NegotiationPresenter::purchaseOrderOfferBases($po, auth()->user());

        return view('purchasing.po.show', compact('po', 'quotationRates', 'completedDocs', 'totalDocs', 'allDocsComplete', 'docProgress', 'itemProjections', 'poProgressSummary', 'customsSummary', 'customsProgress', 'recordNav', 'offerBases'));
    }

    public function showLine(
        Request $request,
        int $po_id,
        int $award_id,
        MaterialProgressService $progressService,
    ): View {
        $po = PurchaseOrder::with([
            'supplier.supplier',
            'awards' => static fn ($q) => $q->select(['id', 'purchase_order_id'])->orderBy('id'),
        ])->findOrFail($po_id);

        Gate::authorize('view', $po);

        $award = PrItemAward::with([
            'prItem',
            'quotation.supplier.supplier',
            'quotationItem',
            'latestProgressUpdate.updatedByUser',
        ])->where('purchase_order_id', $po->id)->findOrFail($award_id);

        $projection = $progressService->projectionForAward($award);
        $history = $progressService->historyForAward($award);

        $orderedKeys = $po->awards
            ->map(static fn (PrItemAward $row): string => (string) $row->getRouteKey())
            ->all();

        $recordNav = PurchasingNavigation::siblingLineNavigation(
            $orderedKeys,
            (string) $award->getRouteKey(),
            static fn (string|int $hash): string => PortalPath::routePath(
                'purchasing.purchase-orders.lines.show',
                ['po_id' => $po, 'award_id' => $hash],
                $request,
            ),
        );

        return view('purchasing.po.line-show', [
            'po' => $po,
            'award' => $award,
            'projection' => $projection,
            'history' => $history,
            'poUrl' => PortalPath::routePath('purchasing.purchase-orders.show', $po, $request),
            'recordNav' => $recordNav,
        ]);
    }

    /**
     * Render the Master-Satellite preview tabs for a single Purchase Order.
     */
    public function satellite(Request $request, $id, RegionalDisplayFormatter $regionalFormatter)
    {
        $po = PurchaseOrder::query()
            ->with([
                'supplier:id,name',
                'awards.prItem',
                'awards.quotation',
                'awards.quotationItem',
                'quotations.items.prItem',
                'quotations.purchaseRequisition:id,pr_number,period_id',
                'quotations.exchange_rate',
                'shipmentItems.shipment',
                'materialClaims',
            ])
            ->findOrFail($id);

        Gate::authorize('view', $po);

        if (! ServerTabsResponse::wants($request)) {
            return redirect()->route('purchasing.purchase-orders.show', $po);
        }

        $orderedLines = $po->orderedLines();
        $shipments = $po->shipments();
        $claims = $po->materialClaims->sortByDesc('created_at')->values();

        $allowedTabs = ['items', 'shipments', 'claims'];
        $activeTab = (string) $request->query('tab', 'items');
        if (! in_array($activeTab, $allowedTabs, true)) {
            $activeTab = 'items';
        }

        $counts = [
            'items' => $orderedLines->count(),
            'shipments' => $shipments->count(),
            'claims' => $claims->count(),
        ];

        $viewData = [
            'po' => $po,
            'activeTab' => $activeTab,
            'counts' => $counts,
            'orderedLines' => $orderedLines,
            'shipments' => $shipments,
            'claims' => $claims,
            'regionalFormatter' => $regionalFormatter,
        ];

        return ServerTabsResponse::make(
            html: view('purchasing.po._mmt_satellite_content', $viewData)->render(),
            tab: $activeTab,
            request: $request,
            extra: [
                'nav' => view('purchasing.po._mmt_satellite_nav', $viewData)->render(),
            ],
        );
    }

    /**
     * Confirm material arrived.
     */
    public function confirmArrival(Request $request, $id)
    {
        $result = DB::transaction(function () use ($id) {
            $po = PurchaseOrder::query()
                ->whereKey($id)
                ->lockForUpdate()
                ->firstOrFail();

            if (! $po->isLegacyArrivalEligible()) {
                return [
                    'po' => $po,
                    'error' => __('purchasing.copy.this_purchase_order_uses_shipment_based_receiving_confirm_physical_arrival_from_the_relevant_shipmen'),
                ];
            }

            if (! in_array($po->status, ['active', 'overdue'], true)) {
                return [
                    'po' => $po,
                    'error' => __('purchasing.copy.material_arrival_can_only_be_confirmed_for_active_or_overdue_po_records'),
                ];
            }

            $po = app(PurchaseOrderStateEngine::class)->transition(
                model: $po,
                target: PurchaseOrderStatus::WAITING_QC,
                actor: auth()->user(),
                metadata: [
                    'attributes' => [
                        'actual_arrival' => BusinessTime::today()->toDateString(),
                    ],
                ]
            );

            return ['po' => $po->fresh(), 'error' => null];
        });

        $po = $result['po'];
        if ($result['error']) {
            return redirect()->route('purchasing.purchase-orders.show', $po)
                ->with('error', $result['error']);
        }

        // Notify all QC users: material arrived
        $qcUsers = User::where('role', 'qc')->where('is_active', true)->get();
        $this->notifications->send(
            $qcUsers,
            'po.material_arrived',
            "po.material_arrived:{$po->id}",
            'purchasing.copy.material_arrived_ready_for_inspection',
            'purchasing.notify.arrived_body',
            route('qc.inspections.create', $po, absolute: false),
            'package text-warning',
            [
                'category' => NotificationCategory::OTHER,
                'po_id' => $po->id,
                'po_number' => $po->po_number,
            ],
            ['po' => $po->po_number],
        );

        return redirect()->route('purchasing.purchase-orders.show', $po)
            ->with('success', __('purchasing.copy.material_arrival_confirmed_qc_will_be_notified_for_inspection'));
    }

    public function respondPromiseChange(Request $request, $id, PoAcknowledgementService $acknowledgementService)
    {
        $po = PurchaseOrder::findOrFail($id);

        $validated = $request->validate([
            'decision' => ['required', 'string', 'in:accept,reject'],
            'response_notes' => ['nullable', 'string', 'max:2000'],
        ]);

        try {
            $updatedPo = $acknowledgementService->respondImportPromiseChange($po, $request->user(), $validated);
        } catch (BusinessRuleArgumentException|BusinessRuleException $e) {
            return back()->withInput()->with('error', $e->getMessage());
        }

        $message = $validated['decision'] === 'accept'
            ? __('purchasing.po_ack.messages.change_accepted')
            : __('purchasing.po_ack.messages.change_rejected');

        return redirect()->route('purchasing.purchase-orders.show', $updatedPo)
            ->with('success', $message);
    }

    public function uploadSignedSalesContract(Request $request, $id, PoAcknowledgementService $acknowledgementService)
    {
        $po = PurchaseOrder::findOrFail($id);

        $validated = $request->validate([
            'signed_sales_contract_file' => ['required', 'file', 'mimes:pdf,jpg,jpeg,png,doc,docx', 'max:10240'],
            'sales_contract_notes' => ['nullable', 'string', 'max:2000'],
        ]);

        try {
            $updatedPo = $acknowledgementService->uploadPurchasingSignedSalesContract(
                $po,
                $request->file('signed_sales_contract_file'),
                $request->user(),
                $validated['sales_contract_notes'] ?? null
            );
        } catch (BusinessRuleArgumentException|BusinessRuleException|\InvalidArgumentException $e) {
            if ($request->expectsJson()) {
                return response()->json(['message' => $e->getMessage()], 422);
            }

            return back()->withInput()->with('error', $e->getMessage());
        }

        if ($request->expectsJson()) {
            $request->session()->flash('success', __('purchasing.copy.sales_contract_status_purchasing_signed'));

            return response()->json(['redirect' => route('purchasing.purchase-orders.show', $updatedPo)]);
        }

        return redirect()->route('purchasing.purchase-orders.show', $updatedPo)
            ->with('success', __('purchasing.copy.sales_contract_status_purchasing_signed'));
    }

    public function requestSalesContractRevision(Request $request, $id, PoAcknowledgementService $acknowledgementService)
    {
        $po = PurchaseOrder::findOrFail($id);

        $validated = $request->validate([
            'sales_contract_notes' => ['required', 'string', 'max:2000'],
        ]);

        try {
            $updatedPo = $acknowledgementService->requestSalesContractRevision(
                $po,
                $request->user(),
                $validated['sales_contract_notes']
            );
        } catch (BusinessRuleArgumentException|BusinessRuleException|\InvalidArgumentException $e) {
            return back()->withInput()->with('error', $e->getMessage());
        }

        return redirect()->route('purchasing.purchase-orders.show', $updatedPo)
            ->with('success', __('purchasing.copy.sales_contract_status_revision_requested'));
    }

    public function shortClose(
        ShortClosePurchaseOrderRequest $request,
        $id,
        PurchaseOrderShortCloseService $service,
    ) {
        $po = PurchaseOrder::findOrFail($id);
        Gate::authorize('shortClose', $po);

        try {
            $updatedPo = $service->shortClose(
                $po,
                $request->user(),
                (string) $request->validated('short_close_reason'),
            );
        } catch (BusinessRuleArgumentException|BusinessRuleException $e) {
            if ($request->expectsJson()) {
                return response()->json([
                    'message' => $e->getMessage(),
                    'errors' => ['short_close_reason' => [$e->getMessage()]],
                ], 422);
            }

            return back()->withInput()->with('error', $e->getMessage());
        }

        $message = __('purchasing.short_close.feedback.completed', ['po' => $updatedPo->po_number]);
        if ($request->expectsJson()) {
            $request->session()->flash('success', $message);

            return response()->json(['redirect' => route('purchasing.purchase-orders.show', $updatedPo)]);
        }

        return redirect()->route('purchasing.purchase-orders.show', $updatedPo)
            ->with('success', $message);
    }
}
