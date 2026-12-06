<?php

namespace App\Http\Controllers\Purchasing;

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
use App\Services\Materials\PurchaseRequisitionItemSynchronizer;
use App\Services\NotificationService;
use App\Services\Procurement\PurchaseRequisitionCancellationService;
use App\Services\Procurement\PurchaseRequisitionSubmissionService;
use App\Support\BusinessTime;
use App\Support\NumberFormat;
use App\Support\Procurement\LogisticsTerms;
use App\Support\PurchasingNavigation;
use App\Support\SpreadsheetImportReader;
use App\Support\Ui\RowAction;
use DomainException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rules\File;
use Illuminate\Validation\ValidationException;
use Maatwebsite\Excel\Facades\Excel;
use PhpOffice\PhpSpreadsheet\Cell\Cell;
use PhpOffice\PhpSpreadsheet\Cell\DefaultValueBinder;
use Throwable;
use Yajra\DataTables\Facades\DataTables;

class PurchaseRequisitionController extends Controller
{
    public function __construct(
        private readonly NotificationService $notifications,
        private readonly PurchaseRequisitionItemSynchronizer $itemSynchronizer,
        private readonly PurchaseRequisitionSubmissionService $submissionService,
    ) {}

    /**
     * Display a listing of the resource.
     */
    public function index(Request $request)
    {
        $filters = RequisitionExportFilters::validated($request);
        if ($request->ajax()) {
            $query = PurchaseRequisition::query()
                ->select([
                    'purchase_requisitions.id',
                    'purchase_requisitions.period_id',
                    'purchase_requisitions.created_by',
                    'purchase_requisitions.pr_number',
                    'purchase_requisitions.status',
                    'purchase_requisitions.created_at',
                ])
                ->with([
                    'period:id,name,month,year',
                    'creator:id,name',
                ])
                ->withCount(['items', 'invitedSuppliers'])
                ->selectSub(
                    PrItem::query()
                        ->selectRaw('COALESCE(SUM(COALESCE(pr_items.weight_needed, 0) * CASE WHEN pr_items.quantity IS NULL OR pr_items.quantity < 1 THEN 1 ELSE pr_items.quantity END), 0)')
                        ->whereColumn('pr_items.pr_id', 'purchase_requisitions.id'),
                    'total_kg',
                )
                ->selectSub(
                    Quotation::query()
                        ->selectRaw('COUNT(DISTINCT quotations.supplier_id)')
                        ->whereColumn('quotations.pr_id', 'purchase_requisitions.id')
                        ->whereNotNull('quotations.submitted_at')
                        ->whereNull('quotations.deleted_at'),
                    'submitted_supplier_count',
                );

            RequisitionExportFilters::apply($query, $filters);

            $payload = DataTables::eloquent($query)
                ->defaultOrder(fn ($query) => $query->orderBy('purchase_requisitions.created_at', 'desc'))
                ->filter(fn ($query) => null)
                ->setRowId(fn (PurchaseRequisition $pr): string => $pr->getRouteKey())
                ->addIndexColumn()
                ->addColumn('pr_number_display', fn ($pr) => $pr->pr_number ?? '-')
                ->addColumn('period_name', fn ($pr) => $pr->period->display_label ?? '-')
                ->addColumn('creator_name', fn ($pr) => $pr->creator->name ?? '-')
                ->addColumn('item_count', fn ($pr) => trans_choice('purchasing.copy.item_count', (int) $pr->items_count, ['count' => (int) $pr->items_count]))
                ->orderColumn('item_count', 'items_count $1')
                ->editColumn('total_kg', fn ($pr) => NumberFormat::maxDecimals($pr->total_kg).' kg')
                ->addColumn('supplier_count', fn ($pr) => $pr->invited_suppliers_count)
                ->addColumn('status_badge', function ($pr) {
                    $tone = match ($pr->status) {
                        'draft' => 'neutral',
                        'submitted' => 'info',
                        'rejected', 'cancelled' => 'error',
                        'bidding' => 'warning',
                        'completed' => 'success',
                        default => 'neutral'
                    };
                    $statusLabel = match ($pr->status) {
                        'draft' => __('purchasing.copy.draft'),
                        'submitted' => __('purchasing.copy.submitted'),
                        'rejected' => __('purchasing.copy.rejected'),
                        'bidding' => __('purchasing.copy.bidding'),
                        'completed' => __('purchasing.copy.completed'),
                        'cancelled' => __('status.pr.cancelled'),
                        default => __('purchasing.copy.unknown_status'),
                    };

                    $responseChip = '';
                    if ($pr->status === 'bidding') {
                        $count = (int) ($pr->submitted_supplier_count ?? 0);
                        $responseChip = ' <span class="ui-status-chip ui-status-chip--neutral ui-tabular-nums tw:ms-1" title="'.e(__('purchasing.a11y.quotation_count', ['count' => $count])).'" aria-label="'.e(__('purchasing.a11y.quotation_count', ['count' => $count])).'">'.$count.'</span>';
                    }

                    return '<span class="ui-status-chip ui-status-chip--'.$tone.'">'.e($statusLabel).'</span>'.$responseChip;
                })
                ->addColumn('created_date', fn ($pr) => BusinessTime::format($pr->created_at, 'd M Y, H:i'))
                ->addColumn('action', function ($pr) {
                    $viewUrl = PurchasingNavigation::toRoute('purchasing.requisitions.show', $pr);
                    $editUrl = PurchasingNavigation::toRoute('purchasing.requisitions.edit', $pr);
                    $canEdit = $pr->created_by === auth()->id() && in_array($pr->status, ['draft', 'rejected'], true);
                    $secondaryActions = [];

                    if ($pr->created_by === auth()->id() && $pr->status === 'draft') {
                        $primaryAction = '<form action="'.route('purchasing.requisitions.submit', $pr).'" method="POST" class="draft-submit-form tw:m-0">'
                            .csrf_field()
                            .method_field('PUT')
                            .'<button type="button" class="ui-data-action ui-data-action--primary ui-focus-ring btn-submit-draft" aria-label="'.e(__('purchasing.action_names.submit_draft', ['name' => $pr->pr_number])).'">'
                            .__('purchasing.copy.submit')
                            .'</button></form>';
                        $secondaryActions[] = '<li><a href="'.$viewUrl.'" class="dropdown-item">'.e(__('purchasing.copy.view_details')).'</a></li>';
                        $secondaryActions[] = '<li><a href="'.$editUrl.'" class="dropdown-item">'.e(__('purchasing.copy.edit_draft')).'</a></li>';
                    } elseif ($canEdit) {
                        $primaryAction = RowAction::link($editUrl, __('purchasing.copy.edit'), 'primary', $pr->pr_number, [
                            'aria-label' => __('purchasing.copy.edit').' - '.__('purchasing.action_names.edit', ['name' => $pr->pr_number]),
                        ]);
                        $secondaryActions[] = '<li><a href="'.$viewUrl.'" class="dropdown-item">'.e(__('purchasing.copy.view_details')).'</a></li>';
                    } else {
                        $primaryAction = RowAction::detail($viewUrl, $pr->pr_number);
                    }

                    if ($canEdit) {
                        $secondaryActions[] = '<li><form action="'.route('purchasing.requisitions.destroy', $pr).'" method="POST" class="delete-form">'.csrf_field().method_field('DELETE').'<button type="button" class="dropdown-item tw:text-error btn-delete">'.e(__('purchasing.copy.delete_requisition')).'</button></form></li>';
                    }

                    if ($secondaryActions === []) {
                        return '<div class="tw:inline-flex tw:justify-end">'.$primaryAction.'</div>';
                    }

                    return '<div class="tw:inline-flex tw:items-center tw:justify-end tw:gap-1">'.$primaryAction
                        .'<div class="dropdown"><button type="button" class="ui-data-action ui-focus-ring dropdown-toggle" data-ui-dropdown-trigger popovertarget="dd-pr-'.e($pr->hash).'" aria-controls="dd-pr-'.e($pr->hash).'" aria-haspopup="menu" aria-expanded="false" aria-label="'.e(__('purchasing.action_names.more_actions_for', ['name' => $pr->pr_number])).'">'.e(__('purchasing.copy.more')).'</button>'
                        .'<ul id="dd-pr-'.e($pr->hash).'" popover="auto" data-ui-dropdown-menu class="dropdown-menu dropdown-menu-end">'.implode('', $secondaryActions).'</ul></div></div>';
                })
                ->rawColumns(['status_badge', 'action'])
                ->ignoreSelectsInCountQuery()
                ->only([
                    'DT_RowIndex',
                    'pr_number_display',
                    'period_name',
                    'creator_name',
                    'supplier_count',
                    'item_count',
                    'total_kg',
                    'status_badge',
                    'created_date',
                    'action',
                ])
                ->toArray();

            PurchasingNavigation::rememberRecordWindowFromDataTable('purchasing.requisitions.index', $payload, $request);

            return response()->json($payload);
        }

        $periods = Period::orderByDesc('year')->orderByRaw('month IS NULL DESC')->orderByDesc('month')->get();

        return view('purchasing.pr.index', compact('periods'));
    }

    /**
     * Show the form for creating a new resource.
     */
    public function create()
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

        return view('purchasing.pr.create', compact('periods', 'suppliers'));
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
        $validator = Validator::make($request->all(), [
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
    public function submitDraft(string $id)
    {
        $pr = PurchaseRequisition::findOrFail($id);

        if ($pr->created_by !== auth()->id() || $pr->status !== 'draft') {
            return redirect(PurchasingNavigation::backUrl('purchasing.requisitions.index'))
                ->with('error', __('purchasing.copy.only_your_draft_requisitions_can_be_submitted_from_this_list'));
        }

        // The list quick-submit posts no form fields; the draft must already
        // carry both logistics terms (decision 12, shared submit guard).
        try {
            LogisticsTerms::assertSubmittable($pr->port_of_discharge, $pr->incoterm);
        } catch (ValidationException $exception) {
            return redirect(PurchasingNavigation::backUrl('purchasing.requisitions.index'))
                ->withErrors($exception->errors())
                ->with('error', collect($exception->errors())->flatten()->first());
        }

        try {
            $this->submissionService->submitDraft($pr, auth()->user());

            return redirect(PurchasingNavigation::backUrl('purchasing.requisitions.index'))
                ->with('success', __('purchasing.copy.purchase_requisition_successfully_submitted'));
        } catch (ValidationException $exception) {
            return redirect(PurchasingNavigation::backUrl('purchasing.requisitions.index'))
                ->withErrors($exception->errors())
                ->with('error', __('purchasing.copy.complete_every_material_before_submitting_this_requisition'));
        } catch (Throwable $exception) {
            report($exception);

            return redirect(PurchasingNavigation::backUrl('purchasing.requisitions.index'))
                ->with('error', __('purchasing.copy.a_system_error_occurred_while_submitting_the_purchase_requisition'));
        }
    }

    /**
     * Store a newly created resource in storage.
     */
    public function store(SavePurchaseRequisitionRequest $request)
    {
        $validated = $request->validated();

        try {
            $this->submissionService->create($validated, auth()->user());

            $message = $validated['action'] === 'submitted'
                ? __('purchasing.copy.purchase_requisition_successfully_submitted')
                : __('purchasing.copy.purchase_requisition_successfully_saved_as_draft');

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

        $lowestTotalIdr = $quotations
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
        ));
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
    public function edit(string $id)
    {
        $pr = PurchaseRequisition::with([
            'period',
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

        return view('purchasing.pr.edit', compact('pr', 'periods', 'suppliers'));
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

            return redirect(PurchasingNavigation::backUrl('purchasing.requisitions.index'))->with('success', $message);

        } catch (ValidationException $exception) {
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
    public function destroy(string $id)
    {
        $pr = PurchaseRequisition::findOrFail($id);

        if ($pr->created_by !== auth()->id() || ! in_array($pr->status, ['draft', 'rejected'])) {
            return redirect(PurchasingNavigation::backUrl('purchasing.requisitions.index'))
                ->with('error', __('purchasing.copy.purchase_requisition_cannot_be_deleted_because_it_has_been_processed'));
        }

        $hasReferencedItems = $pr->items()
            ->where(function ($query) {
                $query->whereHas('quotationItems')->orWhereHas('qcItems');
            })
            ->exists();
        if ($hasReferencedItems) {
            return redirect(PurchasingNavigation::backUrl('purchasing.requisitions.index'))
                ->with('error', __('purchasing.copy.this_requisition_contains_material_referenced_by_a_quotation_or_qc_record_and_cannot_be_deleted'));
        }

        try {
            DB::beginTransaction();
            $pr->items()->delete();
            $pr->delete();
            DB::commit();

            return redirect(PurchasingNavigation::backUrl('purchasing.requisitions.index'))
                ->with('success', __('purchasing.copy.purchase_requisition_successfully_deleted'));
        } catch (\Exception $e) {
            DB::rollBack();

            return back()->with('error', __('purchasing.copy.an_error_occurred_while_deleting_data'));
        }
    }
}
