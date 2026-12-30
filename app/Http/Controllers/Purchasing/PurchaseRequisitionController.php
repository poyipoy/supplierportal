<?php

namespace App\Http\Controllers\Purchasing;

use App\Exceptions\BusinessRuleException;
use App\Exports\PrFormExport;
use App\Exports\PrImportTemplateExport;
use App\Http\Controllers\Controller;
use App\Http\Requests\Export\Filters\RequisitionExportFilters;
use App\Http\Requests\ExportPrFormRequest;
use App\Http\Requests\Purchasing\CancelPurchaseRequisitionRequest;
use App\Http\Requests\SavePurchaseRequisitionRequest;
use App\Imports\PrItemsImport;
use App\Models\Period;
use App\Models\PrItem;
use App\Models\PurchaseRequisition;
use App\Models\Quotation;
use App\Models\User;
use App\Services\Procurement\PurchaseRequisitionCancellationService;
use App\Services\Procurement\PurchaseRequisitionSubmissionService;
use App\Services\Procurement\QuotationDeadlineService;
use App\Services\RegionalDisplayFormatter;
use App\Services\UserPreferenceService;
use App\Support\BusinessTime;
use App\Support\Grid\GridRequest;
use App\Support\Grid\GridResponse;
use App\Support\Grid\PurchaseRequisitionGridBuilder;
use App\Support\Grid\TableViewRegistry;
use App\Support\HashidCodec;
use App\Support\Money;
use App\Support\NumberFormat;
use App\Support\PortalPath;
use App\Support\Procurement\LogisticsTerms;
use App\Support\Procurement\QuotationDeadline;
use App\Support\Procurement\SealedOffers;
use App\Support\PurchasingNavigation;
use App\Support\SpreadsheetImportReader;
use DomainException;
use Illuminate\Contracts\View\View;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rules\File;
use Illuminate\Validation\ValidationException;
use Maatwebsite\Excel\Facades\Excel;
use PhpOffice\PhpSpreadsheet\Cell\Cell;
use PhpOffice\PhpSpreadsheet\Cell\DefaultValueBinder;
use Throwable;

class PurchaseRequisitionController extends Controller
{
    public function __construct(
        private readonly PurchaseRequisitionSubmissionService $submissionService,
    ) {}

    /**
     * Display a listing of the resource.
     */
    public function index(Request $request, UserPreferenceService $preferences, PurchaseRequisitionGridBuilder $gridBuilder)
    {
        $filters = RequisitionExportFilters::validated($request);

        $periods = Period::orderByDesc('year')->orderByRaw('month IS NULL DESC')->orderByDesc('month')->get();
        $userPrefs = $request->user() ? $preferences->for($request->user()) : [];
        $pageSize = (int) ($userPrefs['page_size'] ?? GridRequest::DEFAULT_PAGE_SIZE);
        $tableViewPayload = TableViewRegistry::ssrPayload($request->user(), PurchaseRequisitionGridBuilder::TABLE_KEY, $request);
        $gridColumns = $gridBuilder->columnDefinitions();

        // Grid-first deep links: a status link lands in the Status filter cell; a period link has no
        // exact column (the Period cell is free text), so it becomes a removable scope chip.
        $initialFilters = isset($filters['status']) ? ['status' => ['op' => 'eq', 'val' => $filters['status']]] : [];
        $initialSearch = trim((string) ($filters['search'] ?? ''));
        $scopeChips = [];
        if (! empty($filters['period_id'])) {
            $periodIds = is_array($filters['period_id']) ? array_map('intval', $filters['period_id']) : [(int) $filters['period_id']];
            $labels = collect($periodIds)
                ->map(static fn (int $pid) => $periods->firstWhere('id', $pid)?->display_label)
                ->filter()
                ->values()
                ->all();
            if ($labels !== []) {
                $valueLabel = count($labels) === 1
                    ? (string) $labels[0]
                    : __('table.lookup.selected_summary_more', ['first' => (string) $labels[0], 'count' => count($labels) - 1]);
                $scopeChips[] = ['name' => 'period_id', 'value' => implode(',', array_map('strval', $periodIds)), 'label' => __('purchasing.copy.period'), 'valueLabel' => $valueLabel];
            }
        }

        return view('purchasing.pr.index', compact(
            'periods',
            'pageSize',
            'tableViewPayload',
            'gridColumns',
            'initialFilters',
            'initialSearch',
            'scopeChips',
        ));
    }

    /**
     * Structured, typed, zero-raw-HTML AG Grid endpoint for Purchasing Requisitions.
     */
    public function gridData(Request $request, PurchaseRequisitionGridBuilder $gridBuilder): GridResponse
    {
        return $gridBuilder->gridResponse($request, (int) auth()->id());
    }

    /**
     * Authorized JSON preview of PR line items for the PR index slide-over drawer.
     */
    public function itemsPreview(
        Request $request,
        PurchaseRequisition $requisition,
        RegionalDisplayFormatter $regionalFormatter,
    ): JsonResponse {
        $requisition->load([
            'period:id,name,month,year',
            'creator:id,name',
            'items' => static fn ($q) => $q->orderBy('id'),
        ]);

        $submittedCount = (int) Quotation::query()
            ->where('pr_id', $requisition->id)
            ->whereNotNull('submitted_at')
            ->whereNull('deleted_at')
            ->distinct('supplier_id')
            ->count('supplier_id');

        $statusMeta = PurchaseRequisitionGridBuilder::statusMeta((string) $requisition->status, $submittedCount);
        $totalQty = 0;
        $totalWeightKg = Money::zero(4);

        $items = $requisition->items->values()->map(static function (PrItem $item, int $idx) use (&$totalQty, &$totalWeightKg, $regionalFormatter): array {
            $qty = $item->quantity_value;
            $unitWeight = Money::normalize((string) ($item->weight_needed ?? '0'), 4);
            $lineWeight = Money::multiply($unitWeight, (string) $qty, 4);
            $totalQty += $qty;
            $totalWeightKg = Money::add($totalWeightKg, $lineWeight, 4);

            return [
                'line_no' => $idx + 1,
                'material_name' => (string) ($item->material_name ?? ''),
                'hs_code' => $item->hs_code ? (string) $item->hs_code : null,
                'shape' => $item->shape ? (string) $item->shape : null,
                'shape_label' => $item->shape ? PrItem::shapeLabel((string) $item->shape) : '—',
                'dimension_label' => $item->dimension_label,
                'quantity' => $qty,
                'quantity_formatted' => $regionalFormatter->number((string) $qty, 'plain'),
                'unit_weight_kg' => $unitWeight,
                'unit_weight_kg_formatted' => $regionalFormatter->number(NumberFormat::maxDecimals((float) $unitWeight), 'decimal').' kg',
                'total_weight_kg' => $lineWeight,
                'total_weight_kg_formatted' => $regionalFormatter->number(NumberFormat::maxDecimals((float) $lineWeight), 'decimal').' kg',
                'remark' => $item->remark !== null && trim((string) $item->remark) !== '' ? trim((string) $item->remark) : null,
            ];
        })->all();

        $detailUrl = PortalPath::httpPath(
            PurchasingNavigation::toRoute('purchasing.requisitions.show', $requisition, false),
            $request,
        );

        return response()->json([
            'id' => $requisition->getRouteKey(),
            'pr_number' => (string) ($requisition->pr_number ?? ''),
            'period_label' => $requisition->period?->display_label,
            'creator_name' => $requisition->creator?->name,
            'status' => (string) $requisition->status,
            'status_label' => $statusMeta['label'],
            'status_tone' => $statusMeta['tone'],
            'detail_url' => $detailUrl,
            'summary' => [
                'item_count' => count($items),
                'total_qty' => $totalQty,
                'total_qty_formatted' => $regionalFormatter->number((string) $totalQty, 'plain'),
                'total_weight_kg' => $totalWeightKg,
                'total_weight_kg_formatted' => $regionalFormatter->number(NumberFormat::maxDecimals((float) $totalWeightKg), 'decimal'),
            ],
            'items' => $items,
        ], 200, [
            'Cache-Control' => 'private, no-store',
        ]);
    }

    /**
     * Show the form for creating a new resource.
     */
    public function create(Request $request, RegionalDisplayFormatter $regionalFormatter)
    {
        $periods = Period::where('status', 'open')->orderByDesc('year')->orderByRaw('month IS NULL DESC')->orderByDesc('month')->get();
        $suppliers = User::importEligible()
            ->with('supplier')
            ->orderBy('name')
            ->get();

        if ($periods->isEmpty()) {
            return redirect(PurchasingNavigation::backUrl('purchasing.requisitions.index'))
                ->with('error', __('purchasing.copy.no_active_open_period_please_contact_admin_to_open_a_period'));
        }

        $duplicatePr = null;
        $duplicateParam = trim((string) $request->query('duplicate', ''));
        if ($duplicateParam !== '') {
            $candidate = (new PurchaseRequisition)->resolveRouteBinding($duplicateParam);
            if ($candidate instanceof PurchaseRequisition) {
                $candidate->load([
                    'items.hsCodeRule:id,material_category',
                    'items.materialMaster:id,material_code,hs_category',
                    'invitedSuppliers:id',
                ]);
                $duplicatePr = $candidate;
            }
        }

        $prFormContext = $this->buildPrFormViewContext(null, $regionalFormatter, $request);

        return view('purchasing.pr.create', compact('periods', 'suppliers', 'duplicatePr', 'prFormContext'));
    }

    public function importTemplate()
    {
        return Excel::download(new PrImportTemplateExport, 'template_import_pr.xlsx');
    }

    public function exportForm(ExportPrFormRequest $request)
    {
        $validated = $request->validated();
        $items = $validated['items'] ?? [];
        $prNumber = trim((string) ($validated['pr_number'] ?? ''));
        $safeNumber = trim((string) preg_replace('/[^A-Za-z0-9_-]+/', '_', $prNumber), '_');
        $filename = $safeNumber !== ''
            ? 'template_import_pr_'.$safeNumber.'.xlsx'
            : 'template_import_pr.xlsx';

        $response = Excel::download(
            new PrFormExport($items),
            $filename
        );
        $response->headers->set('Cache-Control', 'no-store, private');
        Cell::setValueBinder(new DefaultValueBinder);

        return $response;
    }

    public function importPreview(Request $request)
    {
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

        $import = app(PrItemsImport::class);

        try {
            SpreadsheetImportReader::import($import, $request->file('import_file'));
        } catch (Throwable $exception) {
            report($exception);

            return response()->json(
                $this->importFailurePayload([__('purchasing.copy.the_spreadsheet_could_not_be_read_verify_the_file_and_try_again')]),
                422
            );
        }

        return response()->json(
            $import->preview(),
            $import->hasBlockingErrors() ? 422 : 200
        );
    }

    /**
     * Submit an existing draft requisition from the requisition list.
     */
    public function submitDraft(Request $request, string $id)
    {
        $pr = PurchaseRequisition::findOrFail($id);

        if ($pr->created_by !== auth()->id() || $pr->status !== 'draft') {
            $message = __('purchasing.copy.only_your_draft_requisitions_can_be_submitted_from_this_list');
            if ($request->expectsJson()) {
                return response()->json(['success' => false, 'message' => $message], 403);
            }

            return redirect(PurchasingNavigation::backUrl('purchasing.requisitions.index'))
                ->with('error', $message);
        }

        // The list quick-submit posts no form fields; the draft must already
        // carry both logistics terms (decision 12, shared submit guard) and a
        // quotation deadline that has not passed.
        try {
            LogisticsTerms::assertSubmittable($pr->port_of_discharge, $pr->incoterm);
            QuotationDeadline::assertSubmittable($pr->quotation_deadline_at, $pr->is_sealed);
        } catch (ValidationException $exception) {
            $message = (string) collect($exception->errors())->flatten()->first();
            if ($request->expectsJson()) {
                return response()->json([
                    'success' => false,
                    'message' => $message,
                    'errors' => $exception->errors(),
                ], 422);
            }

            return redirect(PurchasingNavigation::backUrl('purchasing.requisitions.index'))
                ->withErrors($exception->errors())
                ->with('error', $message);
        }

        try {
            $this->submissionService->submitDraft($pr, auth()->user());
            $message = __('purchasing.copy.purchase_requisition_successfully_submitted');
            if ($request->expectsJson()) {
                return response()->json(['success' => true, 'message' => $message]);
            }

            return redirect(PurchasingNavigation::backUrl('purchasing.requisitions.index'))
                ->with('success', $message);
        } catch (ValidationException $exception) {
            $message = __('purchasing.copy.complete_every_material_before_submitting_this_requisition');
            if ($request->expectsJson()) {
                return response()->json([
                    'success' => false,
                    'message' => $message,
                    'errors' => $exception->errors(),
                ], 422);
            }

            return redirect(PurchasingNavigation::backUrl('purchasing.requisitions.index'))
                ->withErrors($exception->errors())
                ->with('error', $message);
        } catch (Throwable $exception) {
            report($exception);
            $message = __('purchasing.copy.a_system_error_occurred_while_submitting_the_purchase_requisition');
            if ($request->expectsJson()) {
                return response()->json(['success' => false, 'message' => $message], 500);
            }

            return redirect(PurchasingNavigation::backUrl('purchasing.requisitions.index'))
                ->with('error', $message);
        }
    }

    /**
     * Store a newly created resource in storage.
     */
    public function store(SavePurchaseRequisitionRequest $request)
    {
        $validated = $request->validated();

        try {
            $pr = $this->submissionService->create($validated, auth()->user());

            $message = $validated['action'] === 'submitted'
                ? __('purchasing.copy.purchase_requisition_successfully_submitted')
                : __('purchasing.copy.purchase_requisition_successfully_saved_as_draft');

            if ($validated['action'] === 'draft' && ($validated['save_mode'] ?? 'exit') === 'stay') {
                return redirect()->route('purchasing.requisitions.edit', $pr)->with('success', $message);
            }

            return redirect(PurchasingNavigation::backUrl('purchasing.requisitions.index'))->with('success', $message);

        } catch (ValidationException $exception) {
            throw $exception;
        } catch (Throwable $exception) {
            report($exception);

            return back()->withInput()->with('error', __('purchasing.copy.a_system_error_occurred_while_saving_the_requisition'));
        }
    }

    /**
     * Display the specified resource.
     */
    public function show(string $id)
    {
        $pr = PurchaseRequisition::with([
            'period',
            'items.hsCodeRule:id,material_category',
            'items.materialMaster:id,material_code,hs_category',
            'invitedSuppliers.supplier',
            'cancelledInvitedSuppliers.supplier',
            'quotations.supplier',
            'quotations.items.prItem',
            'quotations.exchange_rate',
            'creator',
            'cancelledBy',
        ])->findOrFail($id);

        // Quotation exposes total_amount/total_idr accessors backed by the
        // stored Offer Amount (with the model's documented legacy fallback).
        $quotations = $pr->quotations;

        $lowestTotalIdr = $pr->hasSealedOffers() ? null : $quotations
            ->pluck('total_idr')
            ->filter(fn ($total) => $total !== null && $total > 0)
            ->min();

        $submittedQuotationCount = Quotation::query()
            ->where('pr_id', $pr->id)
            ->whereNotNull('submitted_at')
            ->whereNull('deleted_at')
            ->distinct('supplier_id')
            ->count('supplier_id');
        $totalKg = $pr->items->sum(fn ($item) => $item->total_weight);
        // Footer totals are server-authoritative (decision 06).
        $totalQty = (int) $pr->items->sum(fn ($item) => $item->quantity_value);

        $hasAnyQuotation = Quotation::withTrashed()
            ->where('pr_id', $pr->id)
            ->exists();
        $canCancelPr = $pr->canBeCancelled();

        // Supplier invitation management: only for a requisition that is open
        // for quotations and already restricted to an invitation list.
        $canManageSuppliers = in_array($pr->status, PurchaseRequisitionSupplierController::MUTABLE_STATUSES, true)
            && $pr->invitedSuppliers->isNotEmpty();
        $invitableSuppliers = collect();
        $suppliersWithQuotation = [];
        $cancelledSupplierIds = $pr->cancelledInvitedSuppliers
            ->pluck('id')
            ->map(fn ($sid) => (int) $sid)
            ->all();
        if ($canManageSuppliers) {
            $invitableSuppliers = User::importEligible()
                ->whereNotIn('id', $pr->invitedSuppliers->pluck('id'))
                ->with('supplier')
                ->orderBy('name')
                ->get();
            $suppliersWithQuotation = Quotation::withTrashed()
                ->where('pr_id', $pr->id)
                ->pluck('supplier_id')
                ->map(fn ($id) => (int) $id)
                ->all();
        }
        $invitationEvents = $pr->supplierInvitationEvents()
            ->with(['supplier.supplier', 'actor'])
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->limit(20)
            ->get();

        $recordNav = PurchasingNavigation::recordWindowNavigation(
            'purchasing.requisitions.index',
            'purchasing.requisitions.show',
            $pr->getRouteKey(),
        );

        return view('purchasing.pr.show', compact(
            'pr',
            'quotations',
            'lowestTotalIdr',
            'submittedQuotationCount',
            'totalKg',
            'totalQty',
            'hasAnyQuotation',
            'canCancelPr',
            'canManageSuppliers',
            'invitableSuppliers',
            'suppliersWithQuotation',
            'cancelledSupplierIds',
            'invitationEvents',
            'recordNav',
        ) + [
            'sealedState' => $pr->is_sealed ? SealedOffers::statusText($pr) : null,
            'canOpenOffers' => auth()->user()->role === 'purchasing' && $pr->hasSealedOffers()
                && in_array($pr->status, QuotationDeadlineService::EXTENDABLE_STATUSES, true),
        ]);
    }

    public function showLine(
        Request $request,
        PurchaseRequisition $requisition,
        PrItem $prItem,
    ): View {
        abort_unless((int) $prItem->pr_id === (int) $requisition->id, 404);

        $requisition->loadMissing('period');
        $prItem->load([
            'hsCodeRule:id,material_category',
            'materialMaster:id,material_code,hs_category',
            'quotationItems' => static fn ($q) => $q->with([
                'quotation.supplier.supplier',
            ])->orderBy('id'),
        ]);

        $orderedIds = $requisition->items()->orderBy('id')->pluck('id')->all();
        $recordNav = PurchasingNavigation::siblingLineNavigation(
            $orderedIds,
            $prItem->id,
            static fn (string|int $id): string => PortalPath::routePath(
                'purchasing.requisitions.lines.show',
                ['requisition' => $requisition, 'prItem' => HashidCodec::encode((int) $id)],
                $request,
            ),
        );

        return view('purchasing.pr.line-show', [
            'pr' => $requisition,
            'prItem' => $prItem,
            'quotationItems' => $prItem->quotationItems,
            'prUrl' => PortalPath::routePath('purchasing.requisitions.show', $requisition, $request),
            'recordNav' => $recordNav,
        ]);
    }

    /**
     * Terminally cancel a submitted Purchase Requisition that has zero quotations.
     */
    public function cancel(
        CancelPurchaseRequisitionRequest $request,
        string $id,
        PurchaseRequisitionCancellationService $cancellationService,
    ) {
        $pr = PurchaseRequisition::findOrFail($id);

        try {
            $cancellationService->cancel(
                $pr,
                $request->user(),
                (string) $request->validated('cancellation_reason'),
            );
        } catch (DomainException $exception) {
            if ($request->expectsJson()) {
                return response()->json([
                    'message' => $exception->getMessage(),
                    'errors' => [
                        'cancellation_reason' => [$exception->getMessage()],
                    ],
                ], 422);
            }

            return back()->withInput()->with('error', $exception->getMessage());
        }

        $parameters = [$pr];
        if (PurchasingNavigation::isSafeUrl($request->input('return_url'))) {
            $parameters['return_url'] = $request->input('return_url');
        }
        $redirectUrl = route('purchasing.requisitions.show', $parameters);

        if ($request->expectsJson()) {
            $request->session()->flash('success', __('purchasing.copy.pr_cancelled_success'));

            return response()->json([
                'success' => true,
                'redirect' => $redirectUrl,
            ]);
        }

        return redirect($redirectUrl)
            ->with('success', __('purchasing.copy.pr_cancelled_success'));
    }

    /**
     * Show the form for editing the specified resource.
     */
    public function edit(Request $request, string $id, RegionalDisplayFormatter $regionalFormatter)
    {
        $pr = PurchaseRequisition::with([
            'period',
            'creator',
            'items.hsCodeRule:id,material_category',
            'items.materialMaster:id,material_code,hs_category',
            'invitedSuppliers.supplier',
        ])->findOrFail($id);

        if ($pr->created_by !== auth()->id() || ! in_array($pr->status, ['draft', 'rejected'])) {
            return redirect(PurchasingNavigation::backUrl('purchasing.requisitions.index'))
                ->with('error', __('purchasing.copy.you_cannot_edit_this_requisition'));
        }

        $this->submissionService->resolveUnlinkedMaterials($pr);

        $periods = Period::where('status', 'open')
            ->orWhere('id', $pr->period_id) // Allow keeping current period even if closed
            ->orderByDesc('year')->orderByRaw('month IS NULL DESC')->orderByDesc('month')->get();

        $existingInvitedIds = $pr->invitedSuppliers->pluck('id')->all();
        $suppliers = User::importEligible()
            ->orWhereIn('id', $existingInvitedIds)
            ->with('supplier')
            ->orderBy('name')
            ->get();

        $prFormContext = $this->buildPrFormViewContext($pr, $regionalFormatter, $request);

        return view('purchasing.pr.edit', compact('pr', 'periods', 'suppliers', 'prFormContext'));
    }

    /**
     * Build formatted Infor LN tdpur2600m000 form metadata (requester, timestamps, bounded edit navigation).
     *
     * @return array<string, mixed>
     */
    private function buildPrFormViewContext(
        ?PurchaseRequisition $pr,
        RegionalDisplayFormatter $regionalFormatter,
        Request $request,
    ): array {
        $requester = $pr?->creator ?? $request->user();
        $timestamp = $pr?->created_at ?? BusinessTime::now();
        $navUrls = ['first' => null, 'prev' => null, 'next' => null, 'last' => null];

        if ($pr instanceof PurchaseRequisition && $request->user()) {
            $ownerScope = static fn () => PurchaseRequisition::query()
                ->select(['id'])
                ->where('created_by', $request->user()->id)
                ->whereIn('status', ['draft', 'rejected']);

            $first = $ownerScope()->orderBy('id')->first();
            $last = $ownerScope()->orderByDesc('id')->first();
            $prev = $ownerScope()->where('id', '<', $pr->id)->orderByDesc('id')->first();
            $next = $ownerScope()->where('id', '>', $pr->id)->orderBy('id')->first();

            $toEdit = static fn (?PurchaseRequisition $target): ?string => $target && $target->id !== $pr->id
                ? route('purchasing.requisitions.edit', $target)
                : null;

            $navUrls = [
                'first' => $toEdit($first),
                'prev' => $toEdit($prev),
                'next' => $toEdit($next),
                'last' => $toEdit($last),
            ];
        }

        return [
            'requester_code' => $requester ? str_pad((string) $requester->id, 4, '0', STR_PAD_LEFT) : '',
            'requester_name' => $requester ? (string) $requester->name : '',
            'date_display' => $regionalFormatter->timestamp($timestamp, 'date'),
            'time_display' => $regionalFormatter->time($timestamp),
            'nav_urls' => $navUrls,
        ];
    }

    /**
     * Update the specified resource in storage.
     */
    public function update(SavePurchaseRequisitionRequest $request, string $id)
    {
        $pr = PurchaseRequisition::findOrFail($id);

        if ($pr->created_by !== auth()->id() || ! in_array($pr->status, ['draft', 'rejected'])) {
            return redirect(PurchasingNavigation::backUrl('purchasing.requisitions.index'))
                ->with('error', __('purchasing.copy.you_cannot_edit_this_requisition'));
        }

        $validated = $request->validated();

        try {
            $this->submissionService->update($pr, $validated, $request, auth()->user());

            $message = $validated['action'] === 'submitted'
                ? __('purchasing.copy.purchase_requisition_successfully_submitted')
                : __('purchasing.copy.draft_purchase_requisition_successfully_updated');

            if ($validated['action'] === 'draft' && ($validated['save_mode'] ?? 'exit') === 'stay') {
                return redirect()->route('purchasing.requisitions.edit', $pr)->with('success', $message);
            }

            return redirect(PurchasingNavigation::backUrl('purchasing.requisitions.index'))->with('success', $message);

        } catch (ValidationException|BusinessRuleException $exception) {
            throw $exception;
        } catch (Throwable $exception) {
            report($exception);

            return back()->withInput()->with('error', __('purchasing.copy.a_system_error_occurred_while_saving_the_requisition'));
        }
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

    /**
     * Remove the specified resource from storage.
     */
    public function destroy(Request $request, string $id)
    {
        $pr = PurchaseRequisition::findOrFail($id);

        if ($pr->created_by !== auth()->id() || ! in_array($pr->status, ['draft', 'rejected'])) {
            $message = __('purchasing.copy.purchase_requisition_cannot_be_deleted_because_it_has_been_processed');
            if ($request->expectsJson()) {
                return response()->json(['success' => false, 'message' => $message], 403);
            }

            return redirect(PurchasingNavigation::backUrl('purchasing.requisitions.index'))
                ->with('error', $message);
        }

        $hasReferencedItems = $pr->items()
            ->where(function ($query) {
                $query->whereHas('quotationItems')->orWhereHas('qcItems');
            })
            ->exists();
        if ($hasReferencedItems) {
            $message = __('purchasing.copy.this_requisition_contains_material_referenced_by_a_quotation_or_qc_record_and_cannot_be_deleted');
            if ($request->expectsJson()) {
                return response()->json(['success' => false, 'message' => $message], 422);
            }

            return redirect(PurchasingNavigation::backUrl('purchasing.requisitions.index'))
                ->with('error', $message);
        }

        try {
            DB::beginTransaction();
            $pr->items()->delete();
            $pr->delete();
            DB::commit();

            $message = __('purchasing.copy.purchase_requisition_successfully_deleted');
            if ($request->expectsJson()) {
                return response()->json(['success' => true, 'message' => $message]);
            }

            return redirect(PurchasingNavigation::backUrl('purchasing.requisitions.index'))
                ->with('success', $message);
        } catch (\Exception $e) {
            DB::rollBack();

            $message = __('purchasing.copy.an_error_occurred_while_deleting_data');
            if ($request->expectsJson()) {
                return response()->json(['success' => false, 'message' => $message], 500);
            }

            return back()->with('error', $message);
        }
    }
}
