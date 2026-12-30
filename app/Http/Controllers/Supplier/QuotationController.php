<?php

namespace App\Http\Controllers\Supplier;

use App\Exceptions\ProcurementAvailabilityException;
use App\Exports\QuotationFormExport;
use App\Exports\QuotationImportTemplateExport;
use App\Http\Controllers\Controller;
use App\Http\Requests\Export\Filters\QuotationExportFilters;
use App\Http\Requests\ExportQuotationFormRequest;
use App\Http\Requests\Supplier\StoreQuotationRequest;
use App\Imports\QuotationItemsImport;
use App\Models\Conversation;
use App\Models\ExchangeRate;
use App\Models\Period;
use App\Models\PurchaseRequisition;
use App\Models\Quotation;
use App\Models\QuotationItem;
use App\Services\Procurement\QuotationSubmissionService;
use App\Services\RegionalDisplayFormatter;
use App\Services\UserPreferenceService;
use App\Support\Grid\GridFilterCriterion;
use App\Support\Grid\GridRequest;
use App\Support\Grid\GridResponse;
use App\Support\Grid\SupplierQuotationGridBuilder;
use App\Support\Grid\SupplierQuotationPeriodGridBuilder;
use App\Support\Grid\TableViewRegistry;
use App\Support\Procurement\ProcurementFeatures;
use App\Support\Procurement\QuotationDeadline;
use App\Support\PurchasingNavigation;
use App\Support\SpreadsheetImportReader;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rules\File;
use Maatwebsite\Excel\Facades\Excel;
use PhpOffice\PhpSpreadsheet\Cell\Cell;
use PhpOffice\PhpSpreadsheet\Cell\DefaultValueBinder;
use Throwable;

class QuotationController extends Controller
{
    public function __construct(
        private readonly QuotationSubmissionService $submissionService,
    ) {}

    /**
     * Display open quotation periods.
     */
    public function index(Request $request, UserPreferenceService $preferences, SupplierQuotationPeriodGridBuilder $gridBuilder)
    {
        Gate::authorize('viewAny', Quotation::class);
        $supplierId = (int) auth()->id();

        $userPrefs = $request->user() ? $preferences->for($request->user()) : [];
        $pageSize = (int) ($userPrefs['page_size'] ?? GridRequest::DEFAULT_PAGE_SIZE);

        $exportPeriods = $gridBuilder->periodsQuery($supplierId)
            ->orderByDesc('year')
            ->orderByRaw('month IS NULL DESC')
            ->orderByDesc('month')
            ->get(['id', 'name', 'month', 'year']);

        return view('supplier.quotations.index', [
            'periods' => $exportPeriods,
            'pageSize' => $pageSize,
            'tableViewPayload' => TableViewRegistry::ssrPayload($request->user(), SupplierQuotationPeriodGridBuilder::TABLE_KEY, $request),
            'gridColumns' => $gridBuilder->columnDefinitions(),
            'initialSearch' => trim((string) $request->query('search', '')),
            'initialFilters' => [],
        ]);
    }

    /**
     * Structured, typed, zero-raw-HTML AG Grid endpoint for Supplier Quotation Periods.
     * STRICT ISOLATION: scoped to periods containing PRs accessible or quoted by auth()->id().
     */
    public function indexGridData(Request $request, SupplierQuotationPeriodGridBuilder $gridBuilder): GridResponse
    {
        Gate::authorize('viewAny', Quotation::class);

        return $gridBuilder->gridResponse($request, (int) auth()->id());
    }

    /**
     * Display PRs for a selected period.
     */
    public function period(Request $request, $period_id, UserPreferenceService $preferences, SupplierQuotationGridBuilder $gridBuilder)
    {
        Gate::authorize('viewAny', Quotation::class);
        $validated = QuotationExportFilters::validated($request, supplier: true);
        $period = Period::findOrFail($period_id);

        $userPrefs = $request->user() ? $preferences->for($request->user()) : [];
        $pageSize = (int) ($userPrefs['page_size'] ?? GridRequest::DEFAULT_PAGE_SIZE);
        $tableViewPayload = TableViewRegistry::ssrPayload($request->user(), SupplierQuotationGridBuilder::TABLE_KEY, $request);
        $gridColumns = $gridBuilder->columnDefinitions();

        $initialSearch = trim((string) ($validated['search'] ?? ''));
        $initialFilters = [];
        if (! empty($validated['pr_number'])) {
            $initialFilters['pr_number'] = [
                'op' => GridFilterCriterion::OP_CONTAINS,
                'val' => trim((string) $validated['pr_number']),
            ];
        }
        if (! empty($validated['status'])) {
            $initialFilters['status'] = [
                'op' => GridFilterCriterion::OP_EQ,
                'val' => (string) $validated['status'],
            ];
        }

        return view('supplier.quotations.period', compact(
            'period',
            'pageSize',
            'tableViewPayload',
            'gridColumns',
            'initialSearch',
            'initialFilters',
        ));
    }

    /**
     * Structured, typed, zero-raw-HTML AG Grid endpoint for supplier quotations within a period.
     */
    public function periodGridData(Request $request, Period $period, SupplierQuotationGridBuilder $gridBuilder): GridResponse
    {
        Gate::authorize('viewAny', Quotation::class);

        return $gridBuilder->gridResponse($request, $period, (int) auth()->id());
    }

    /**
     * Passive availability check polled by the quotation form to detect mid-form cancellation.
     */
    public function availability(Request $request, $pr_id): JsonResponse
    {
        Gate::authorize('viewAny', Quotation::class);
        $supplierId = (int) auth()->id();

        $pr = PurchaseRequisition::query()
            ->select(['id', 'pr_number', 'status', 'cancelled_at', 'quotation_deadline_at'])
            ->withExists([
                'cancelledInvitedSuppliers as is_cancelled_invitation' => fn ($query) => $query->where('users.id', $supplierId),
            ])
            ->findOrFail($pr_id);

        if (! $pr->isAccessibleBySupplier($supplierId)) {
            abort(403, __('supplier.copy.you_are_not_invited_to_submit_a_quotation_for_this_requisition'));
        }

        $isCancelledForSupplier = $pr->isCancelledForSupplier($supplierId);
        $available = ! $isCancelledForSupplier && in_array($pr->status, ['submitted', 'bidding'], true);

        $code = match (true) {
            $pr->isCancelled() => ProcurementAvailabilityException::CODE_PR_CANCELLED,
            $isCancelledForSupplier => ProcurementAvailabilityException::CODE_INVITATION_CANCELLED,
            ! $available => ProcurementAvailabilityException::CODE_PR_UNAVAILABLE,
            default => null,
        };

        $message = match ($code) {
            ProcurementAvailabilityException::CODE_PR_CANCELLED => __('supplier_requests.availability.pr_cancelled_banner'),
            ProcurementAvailabilityException::CODE_INVITATION_CANCELLED => __('supplier_requests.availability.invitation_cancelled_banner'),
            ProcurementAvailabilityException::CODE_PR_UNAVAILABLE => __('supplier.copy.this_requisition_is_no_longer_available_for_quotation'),
            default => null,
        };

        $deadline = $isCancelledForSupplier ? null : $pr->quotation_deadline_at;

        return response()->json([
            'deadline_at' => QuotationDeadline::iso($deadline),
            'server_now' => QuotationDeadline::iso(now()),
            'deadline_label' => $deadline ? app(RegionalDisplayFormatter::class)->zonedTimestamp($deadline) : null,
            'available' => $available,
            'status' => $isCancelledForSupplier ? 'cancelled' : ($available ? 'open' : 'closed'),
            'code' => $code,
            'message' => $message,
            'redirect_url' => route('supplier.requests.show', $pr),
        ])->header('Cache-Control', 'private, no-store, max-age=0');
    }

    /**
     * Display the quotation create/edit form for a selected PR.
     */
    public function create($pr_id)
    {
        Gate::authorize('create', Quotation::class);
        $supplierId = (int) auth()->id();
        $pr = PurchaseRequisition::with([
            'allInvitedSuppliers',
            'quotations' => fn ($q) => $q->where('supplier_id', $supplierId),
        ])->findOrFail($pr_id);

        if (! $pr->isAccessibleBySupplier($supplierId)) {
            abort(403, __('supplier.copy.you_are_not_invited_to_submit_a_quotation_for_this_requisition'));
        }

        if ($pr->isCancelledForSupplier($supplierId)) {
            $warning = $pr->isCancelled()
                ? __('supplier_requests.availability.pr_cancelled_redirect')
                : __('supplier_requests.availability.invitation_cancelled_redirect');

            return redirect()->route('supplier.requests.show', $pr)->with('warning', $warning);
        }

        if (! in_array($pr->status, ['submitted', 'bidding'], true)) {
            return redirect()->route('supplier.quotations.index')->with('error', __('supplier.copy.this_requisition_is_not_available_for_quotation'));
        }

        $pr->load('items');

        // Find an existing quotation.
        $quotation = Quotation::with('items.attachments')
            ->where('pr_id', $pr_id)
            ->where('supplier_id', $supplierId)
            ->first();

        // Final quotations are read-only; drafts and revision_requested quotations can be edited.
        if ($quotation && ! $quotation->canBeRevisedBySupplier()) {
            return redirect()->route('supplier.quotations.show', $quotation)
                ->with('info', __('supplier.copy.you_have_already_submitted_a_quotation_for_this_requisition'));
        }
        // store() refuses to revise a quotation an award or PO refers to; do not
        // offer a form that can only be refused.
        if ($quotation && $quotation->isReferencedByAwardOrPurchaseOrder()) {
            return redirect()->route('supplier.quotations.show', $quotation)
                ->with('error', __('supplier.copy.this_quotation_is_locked_or_used_by_an_award_or_purchase_order_and_cannot_be_changed'));
        }
        if ($quotation) {
            Gate::authorize('update', $quotation);
        }

        $revisionDraft = $quotation?->status === Quotation::STATUS_REVISION_REQUESTED
            ? $quotation->revisionDraft()->first()
            : null;
        $revisionDraftSavedAt = null;
        $revisionDraftItemsChanged = false;
        $revisionDraftVersion = null;
        if ($revisionDraft) {
            $payload = $revisionDraft->payload;
            $draftLines = collect($payload['items'])->keyBy('pr_item_id');
            $publishedLines = $quotation->items->keyBy('pr_item_id');
            $revisionDraftItemsChanged = $draftLines->keys()->sort()->values()->all() !== $pr->items->pluck('id')->sort()->values()->all();
            $revisionDraftSavedAt = app(RegionalDisplayFormatter::class)->timestamp($revisionDraft->updated_at);
            $revisionDraftVersion = hash('sha256', json_encode([$payload, $pr->items->modelKeys()], JSON_THROW_ON_ERROR));

            $quotation = clone $quotation;
            $quotation->fill(Arr::only($payload, ['currency', 'estimated_delivery', 'payment_terms', 'validity_period', 'general_notes']));
            $quotation->setRelation('items', $pr->items
                ->filter(fn ($prItem) => $draftLines->has($prItem->id))
                ->map(function ($prItem) use ($draftLines, $publishedLines): QuotationItem {
                    $line = $draftLines->get($prItem->id);
                    $item = new QuotationItem(Arr::except($line, 'keep_existing_attachment'));
                    $item->setRelation('attachments', $line['keep_existing_attachment']
                        ? ($publishedLines->get($prItem->id)?->attachments ?? collect())
                        : collect());

                    return $item;
                })->values());
        }

        $currencyOptions = ExchangeRate::CURRENCIES;
        $supplierCurrency = old('currency', $quotation?->currency);
        if (! in_array($supplierCurrency, $currencyOptions, true)) {
            $supplierCurrency = '';
        }

        $supplierRate = $supplierCurrency ? ExchangeRate::latestRate($supplierCurrency) : null;
        $currencyRates = ExchangeRate::query()
            ->whereIn('currency', $currencyOptions)
            ->orderByDesc('valid_from')
            ->get()
            ->unique('currency')
            ->mapWithKeys(fn ($rate) => [$rate->currency => (float) $rate->rate_to_idr])
            ->all();

        $surplusOffersAllowed = ProcurementFeatures::surplusOffersAllowed();
        $shipmentMtcEnabled = ProcurementFeatures::shipmentMtcEnabled();

        return view('supplier.quotations.create', compact(
            'pr', 'quotation', 'supplierCurrency', 'supplierRate', 'currencyOptions', 'currencyRates',
            'surplusOffersAllowed', 'shipmentMtcEnabled', 'revisionDraftSavedAt', 'revisionDraftItemsChanged', 'revisionDraftVersion',
        ));
    }

    public function importTemplate(Request $request, $pr_id)
    {
        try {
            $pr = $this->importableRequisition($pr_id);
        } catch (ProcurementAvailabilityException $exception) {
            $pr = PurchaseRequisition::findOrFail($pr_id);

            return $this->cancelledAvailabilityResponse($request, $pr, $exception->errorCode, $exception->getMessage());
        }

        $safeNumber = trim((string) preg_replace('/[^A-Za-z0-9_-]+/', '_', $pr->pr_number ?? ''), '_');
        $safeNumber = $safeNumber !== '' ? $safeNumber : 'PR_'.$pr->id;

        return Excel::download(
            new QuotationImportTemplateExport($pr->id),
            'template_import_quotation_'.$safeNumber.'.xlsx'
        );
    }

    /**
     * GEN-03 Mode 1: download the entered, unsaved form as an import-compatible
     * XLSX. Authorised like import-preview; validated before any output; no
     * database write and no ExportJob.
     */
    public function exportForm(Request $request, $pr_id)
    {
        try {
            $pr = $this->importableRequisition($pr_id);
        } catch (ProcurementAvailabilityException $exception) {
            $pr = PurchaseRequisition::findOrFail($pr_id);

            return $this->cancelledAvailabilityResponse($request, $pr, $exception->errorCode, $exception->getMessage());
        }

        $validated = ExportQuotationFormRequest::validateFor($request, $pr);
        $safeNumber = trim((string) preg_replace('/[^A-Za-z0-9_-]+/', '_', $pr->pr_number ?? ''), '_');
        $safeNumber = $safeNumber !== '' ? $safeNumber : 'PR_'.$pr->id;

        $response = Excel::download(
            new QuotationFormExport($pr, $validated['items']),
            'template_import_quotation_'.$safeNumber.'.xlsx'
        );
        $response->headers->set('Cache-Control', 'no-store, private');
        // The file is written; do not leave the export's value binder registered globally.
        Cell::setValueBinder(new DefaultValueBinder);

        return $response;
    }

    public function importPreview(Request $request, $pr_id)
    {
        try {
            $pr = $this->importableRequisition($pr_id);
        } catch (ProcurementAvailabilityException $exception) {
            $pr = PurchaseRequisition::findOrFail($pr_id);

            return $this->cancelledAvailabilityResponse($request, $pr, $exception->errorCode, $exception->getMessage(), forceJson: true);
        }

        $validator = Validator::make(['import_file' => $request->file('import_file')], [
            'import_file' => [
                'required',
                File::types(['xlsx', 'xls', 'csv'])->max(10240),
                'extensions:xlsx,xls,csv',
            ],
        ]);

        if ($validator->fails()) {
            return response()->json(
                $this->importFailurePayload($validator->errors()->get('import_file')),
                422
            );
        }

        $import = new QuotationItemsImport($pr->items);

        try {
            SpreadsheetImportReader::import($import, $request->file('import_file'));
        } catch (Throwable $exception) {
            report($exception);

            return response()->json(
                $this->importFailurePayload([__('supplier.copy.the_spreadsheet_could_not_be_read_verify_the_file_and_try_again')]),
                422
            );
        }

        return response()->json(
            $import->preview(),
            $import->hasBlockingErrors() ? 422 : 200
        );
    }

    /**
     * Save quotation as draft or submitted.
     */
    public function store(Request $request, $pr_id)
    {
        Gate::authorize('create', Quotation::class);
        $supplierId = (int) auth()->id();
        $pr = PurchaseRequisition::with([
            'allInvitedSuppliers',
            'items.materialMaster',
        ])->findOrFail($pr_id);

        if (! $pr->isAccessibleBySupplier($supplierId)) {
            abort(403, __('supplier.copy.you_are_not_invited_to_submit_a_quotation_for_this_requisition'));
        }

        if ($pr->isCancelledForSupplier($supplierId)) {
            $code = $pr->isCancelled()
                ? ProcurementAvailabilityException::CODE_PR_CANCELLED
                : ProcurementAvailabilityException::CODE_INVITATION_CANCELLED;

            return $this->cancelledAvailabilityResponse($request, $pr, $code);
        }

        if (! in_array($pr->status, ['submitted', 'bidding'], true)) {
            if ($request->expectsJson()) {
                return $this->cancelledAvailabilityResponse(
                    $request,
                    $pr,
                    ProcurementAvailabilityException::CODE_PR_UNAVAILABLE,
                    __('supplier.copy.this_requisition_is_not_available_for_quotation'),
                );
            }

            return redirect()->route('supplier.quotations.index')->with('error', __('supplier.copy.this_requisition_is_not_available_for_quotation'));
        }

        $payload = StoreQuotationRequest::validateFor($request, $pr, $this->submissionService);

        try {
            return $this->submissionService->save(
                $request,
                $pr,
                $pr_id,
                $payload['validated'],
                $payload['allUnavailable'],
            );
        } catch (ProcurementAvailabilityException $exception) {
            // The requisition is still open, only late: nothing is locked and the input is kept.
            if ($exception->errorCode === ProcurementAvailabilityException::CODE_DEADLINE_PASSED) {
                return $request->expectsJson()
                    ? response()->json([
                        'success' => false,
                        'code' => $exception->errorCode,
                        'message' => $exception->getMessage(),
                        'errors' => ['action' => [$exception->getMessage()]],
                    ], 422)
                    : back()->withInput()->with('error', $exception->getMessage());
            }

            return $this->cancelledAvailabilityResponse($request, $pr, $exception->errorCode, $exception->getMessage());
        }
    }

    /**
     * Display quotation details.
     */
    public function show($id)
    {
        $quotation = Quotation::with(['items.prItem', 'items.attachments', 'items.award.purchaseOrder', 'purchaseOrders', 'purchaseRequisition.period', 'exchange_rate'])
            ->findOrFail($id);

        Gate::authorize('view', $quotation);

        $conversation = $quotation->negotiationThread?->conversation;
        if ($conversation && ! $conversation->isMember(auth()->id())) {
            $conversation = null;
        }
        $conversation ??= Conversation::where('conversable_type', PurchaseRequisition::class)
            ->where('conversable_id', $quotation->pr_id)
            ->where('supplier_user_id', auth()->id())->forUser(auth()->user())
            ->oldest('id')->first();

        $recordNav = PurchasingNavigation::recordWindowNavigation('supplier.quotations.index', 'supplier.quotations.show', $quotation->getRouteKey());

        return view('supplier.quotations.show', compact('quotation', 'conversation', 'recordNav'));
    }

    private function importableRequisition($prId): PurchaseRequisition
    {
        Gate::authorize('create', Quotation::class);
        $supplier = auth()->user();

        if (! $supplier || ! $supplier->is_active) {
            abort(403, __('supplier.copy.this_supplier_account_is_not_active'));
        }

        $supplierId = (int) $supplier->id;
        $pr = PurchaseRequisition::with([
            'items',
            'allInvitedSuppliers',
            'quotations' => fn ($query) => $query->where('supplier_id', $supplierId),
        ])->findOrFail($prId);

        if (! $pr->isAccessibleBySupplier($supplierId)) {
            abort(403, __('supplier.copy.you_are_not_invited_to_submit_a_quotation_for_this_requisition'));
        }

        if ($pr->isCancelledForSupplier($supplierId)) {
            throw new ProcurementAvailabilityException(
                $pr->isCancelled()
                    ? ProcurementAvailabilityException::CODE_PR_CANCELLED
                    : ProcurementAvailabilityException::CODE_INVITATION_CANCELLED,
                $pr->isCancelled()
                    ? __('supplier_requests.availability.pr_cancelled_toast')
                    : __('supplier_requests.availability.invitation_cancelled_toast'),
            );
        }

        if (! in_array($pr->status, ['submitted', 'bidding'], true)) {
            abort(403, __('supplier.copy.this_requisition_is_not_available_for_quotation_import'));
        }

        $quotation = $pr->quotations->first();

        if ($quotation && ! $quotation->canBeRevisedBySupplier()) {
            abort(403, __('supplier.copy.this_quotation_can_no_longer_be_imported_or_changed'));
        }
        if ($quotation) {
            Gate::authorize('update', $quotation);
        }

        return $pr;
    }

    private function cancelledAvailabilityResponse(
        Request $request,
        PurchaseRequisition $pr,
        string $code,
        ?string $message = null,
        bool $forceJson = false,
    ): JsonResponse|RedirectResponse {
        $resolvedMessage = $message ?? match ($code) {
            ProcurementAvailabilityException::CODE_PR_CANCELLED => __('supplier_requests.availability.pr_cancelled_toast'),
            ProcurementAvailabilityException::CODE_INVITATION_CANCELLED => __('supplier_requests.availability.invitation_cancelled_toast'),
            default => __('supplier.copy.this_requisition_is_no_longer_available_for_quotation'),
        };

        $isCancelledCode = in_array($code, [
            ProcurementAvailabilityException::CODE_PR_CANCELLED,
            ProcurementAvailabilityException::CODE_INVITATION_CANCELLED,
        ], true);

        $redirectUrl = $isCancelledCode
            ? route('supplier.requests.show', $pr)
            : route('supplier.quotations.index');

        if ($forceJson || $request->expectsJson() || $request->ajax()) {
            return response()->json([
                'success' => false,
                'code' => $code,
                'status' => $isCancelledCode ? 'cancelled' : 'closed',
                'message' => $resolvedMessage,
                'redirect' => $redirectUrl,
            ], 409);
        }

        return redirect($redirectUrl)->with($isCancelledCode ? 'warning' : 'error', $resolvedMessage);
    }

    private function importFailurePayload(array $messages): array
    {
        return [
            'success' => false,
            'rows' => [],
            'warnings' => [],
            'summary' => [
                'total' => 0,
                'valid' => 0,
                'invalid' => 0,
            ],
            'errors' => collect($messages)
                ->map(fn (string $message) => [
                    'row' => null,
                    'column' => 'import_file',
                    'message' => $message,
                ])
                ->values()
                ->all(),
        ];
    }
}
