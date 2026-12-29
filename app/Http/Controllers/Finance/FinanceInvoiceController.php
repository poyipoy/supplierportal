<?php

namespace App\Http\Controllers\Finance;

use App\Exceptions\BusinessRuleViolation;
use App\Exports\LocalInvoicesExport;
use App\Http\Controllers\Controller;
use App\Http\Requests\Export\AdvancedExportRequest;
use App\Http\Requests\Export\Filters\LocalInvoiceExportFilters;
use App\Http\Requests\LocalInvoice\InvoiceFilterRequest;
use App\Http\Requests\LocalInvoice\RescheduleDeliveryRequest;
use App\Models\LocalInvoice;
use App\Models\User;
use App\Services\LocalInvoice\InvoiceExpiryService;
use App\Services\LocalInvoice\InvoicePhysicalReceiptService;
use App\Services\LocalInvoice\InvoiceQuery;
use App\Services\LocalInvoice\InvoiceVerificationService;
use App\Services\LocalInvoice\InvoiceWorkbenchSummaryService;
use App\Support\BusinessTime;
use App\Support\ExportConfirmation;
use App\Support\ExportDispatcher;
use App\Support\Grid\GridResponse;
use App\Support\Grid\LocalInvoiceGridBuilder;
use App\Support\PortalPath;
use App\Support\PurchasingNavigation;
use App\Support\ServerTabsResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

class FinanceInvoiceController extends Controller
{
    public function index(
        InvoiceFilterRequest $request,
        LocalInvoiceGridBuilder $gridBuilder,
        InvoiceWorkbenchSummaryService $summaryService,
    ) {
        $filters = $request->validated();
        $gridData = $gridBuilder->ssrData(
            request: $request,
            profile: LocalInvoiceGridBuilder::PROFILE_FINANCE,
            filters: $filters,
            dataUrl: PortalPath::routePath('finance.invoices.grid-data', [], $request),
            gridId: 'financeInvoicesGrid',
        );

        return view('finance.invoices.index', $gridData + [
            'filters' => $filters,
            'workbenchSummary' => $summaryService->summarize($filters),
            'workbenchSummaryUrl' => PortalPath::routePath('finance.invoices.summary', [], $request),
            'suppliers' => User::localEligible()->with('supplier')->orderBy('name')->get(),
            'title' => __('local_invoice.list.title'),
        ]);
    }

    public function summary(
        InvoiceFilterRequest $request,
        InvoiceWorkbenchSummaryService $summaryService,
    ) {
        return response()->json($summaryService->summarize($request->validated()));
    }

    public function gridData(InvoiceFilterRequest $request, LocalInvoiceGridBuilder $gridBuilder): GridResponse
    {
        return $gridBuilder->gridResponse(
            request: $request,
            profile: LocalInvoiceGridBuilder::PROFILE_FINANCE,
            filters: $request->validated(),
        );
    }

    public function show(LocalInvoice $invoice)
    {
        Gate::authorize('view', $invoice);

        $invoice->load([
            'supplier.supplier.bankAccounts',
            'supplier.supplier.activeBankAccount',
            'receipt',
            'revisions.documents',
            'statusHistories.actor',
            'physicalVerifications.actor',
            'currentVerification.verifier',
            'localPurchaseOrder',
            'goodsReceiptHistories.goodsReceipt',
            'voucher.payment.transfers',
        ]);

        return view('finance.invoices.show', [
            'invoice' => $invoice,
            'verification' => $invoice->currentVerification?->revision_number === $invoice->revision_number ? $invoice->currentVerification : null,
            'recordNav' => PurchasingNavigation::recordWindowNavigation('finance.invoices.index', 'finance.invoices.show', $invoice->getRouteKey()),
        ]);
    }

    public function receivePhysical(Request $request, LocalInvoice $invoice, InvoicePhysicalReceiptService $service)
    {
        $data = $request->validate([
            'receipt_qr' => ['required', 'string', 'max:2048'],
        ]);

        $service->recordReceipt($request->user(), $invoice, $request->input('notes'), $data['receipt_qr']);

        return back()->with('success', __('local_invoice.feedback.received'));
    }

    public function verifySectionA(Request $request, LocalInvoice $invoice, InvoiceVerificationService $service)
    {
        $data = $request->validate([
            'invoice_check' => 'required|in:OK,NOT_OK',
            'invoice_notes' => 'nullable|string|max:1000',
            'tax_invoice_check' => 'required|in:OK,NOT_OK,NOT_APPLICABLE',
            'tax_invoice_notes' => 'nullable|string|max:1000',
            'po_check' => 'required|in:OK,NOT_OK',
            'po_notes' => 'nullable|string|max:1000',
            'delivery_note_check' => 'required|in:OK,NOT_OK,NOT_APPLICABLE',
            'delivery_note_notes' => 'nullable|string|max:1000',
            'gr_check' => 'required|in:OK,NOT_OK',
            'gr_notes' => 'nullable|string|max:1000',
        ]);

        try {
            $verification = $service->verifySectionA($invoice, $data, $request->user());
        } catch (\InvalidArgumentException|BusinessRuleViolation $e) {
            if ($request->ajax() || $request->wantsJson()) {
                return response()->json([
                    'success' => false,
                    'message' => $e->getMessage(),
                ], 422);
            }

            return redirect()->to(route('finance.invoices.show', $invoice).'#section-a')
                ->withInput()
                ->withErrors(['general' => $e->getMessage()]);
        }

        if ($request->ajax() || $request->wantsJson()) {
            return response()->json([
                'success' => true,
                'message' => __('local_invoice.feedback.section_a_saved'),
                'section' => 'A',
                'is_section_a_passed' => (bool) $verification->is_section_a_passed,
                'is_section_b_passed' => (bool) $verification->is_section_b_passed,
                'can_approve' => (bool) ($verification->is_section_a_passed && $verification->is_section_b_passed),
            ]);
        }

        return redirect()->to(route('finance.invoices.show', $invoice).'#section-a')
            ->with('success', __('local_invoice.feedback.section_a_saved'));
    }

    public function verifySectionB(Request $request, LocalInvoice $invoice, InvoiceVerificationService $service)
    {
        $amountRules = ['nullable', 'numeric', 'min:0', 'max:99999999999999.99', 'regex:/^\d{1,16}(\.\d{1,2})?$/'];
        $data = $request->validate([
            'ppn_status' => 'required|in:SESUAI,TIDAK_SESUAI',
            'verified_ppn' => $amountRules,
            'pph_23_applicable' => 'nullable|boolean',
            'pph_23_base' => $amountRules,
            'pph_23_rate' => ['nullable', 'numeric', 'min:0', 'max:100', 'regex:/^\d{1,3}(\.\d{1,4})?$/'],
            'pph_23_amount' => $amountRules,
            'pph_4_2_applicable' => 'nullable|boolean',
            'pph_4_2_amount' => $amountRules,
            'pph_21_applicable' => 'nullable|boolean',
            'pph_21_amount' => $amountRules,
            'tax_notes' => 'nullable|string|max:2000',
        ]);

        try {
            $verification = $service->verifySectionB($invoice, $data, $request->user());
        } catch (\InvalidArgumentException|BusinessRuleViolation $e) {
            if ($request->ajax() || $request->wantsJson()) {
                return response()->json([
                    'success' => false,
                    'message' => $e->getMessage(),
                ], 422);
            }

            return redirect()->to(route('finance.invoices.show', $invoice).'#section-b')
                ->withInput()
                ->withErrors(['general' => $e->getMessage()]);
        }

        if ($request->ajax() || $request->wantsJson()) {
            return response()->json([
                'success' => true,
                'message' => __('local_invoice.feedback.section_b_saved'),
                'section' => 'B',
                'is_section_a_passed' => (bool) $verification->is_section_a_passed,
                'is_section_b_passed' => (bool) $verification->is_section_b_passed,
                'can_approve' => (bool) ($verification->is_section_a_passed && $verification->is_section_b_passed),
            ]);
        }

        return redirect()->to(route('finance.invoices.show', $invoice).'#section-b')
            ->with('success', __('local_invoice.feedback.section_b_saved'));
    }

    public function approveReadyToPay(Request $request, LocalInvoice $invoice, InvoiceVerificationService $service)
    {
        $service->lockAndApprove($invoice, $request->user());

        return back()->with('success', __('local_invoice.feedback.approved'));
    }

    public function requestRevision(Request $request, LocalInvoice $invoice, InvoiceVerificationService $service)
    {
        $request->validate(['notes' => 'required|string|max:2000']);
        $service->requestRevision($invoice, $request->input('notes'), $request->user());

        return back()->with('success', __('local_invoice.feedback.revision_requested'));
    }

    public function reject(Request $request, LocalInvoice $invoice, InvoiceVerificationService $service)
    {
        $data = $request->validate(['notes' => 'required|string|max:2000']);
        $service->reject($invoice, $data['notes'], $request->user());

        return back()->with('success', __('local_invoice.feedback.rejected'));
    }

    public function rescheduleDelivery(RescheduleDeliveryRequest $request, LocalInvoice $invoice, InvoiceExpiryService $service)
    {
        $service->rescheduleDelivery($invoice, BusinessTime::parseDate($request->validated('scheduled_physical_delivery_date')), $request->user());

        return back()->with('success', __('local_invoice.feedback.rescheduled'));
    }

    public function masterInvoice(InvoiceFilterRequest $request, InvoiceQuery $query, LocalInvoiceGridBuilder $gridBuilder)
    {
        $filters = $request->validated();
        $rawTab = strtoupper((string) ($filters['payment_status'] ?? 'ALL'));
        $paymentStatus = in_array($rawTab, ['ALL', 'UNPAID', 'PAID'], true) ? $rawTab : 'ALL';

        $baseFilters = collect($filters)->except('payment_status')->all();
        $baseQuery = $query->filtered($baseFilters);
        $paidCount = (clone $baseQuery)->whereIn('local_invoices.status', [LocalInvoice::STATUS_PAID, 'COMPLETED'])->count();
        $unpaidCount = (clone $baseQuery)->whereNotIn('local_invoices.status', [LocalInvoice::STATUS_PAID, 'COMPLETED'])->count();
        $counts = [
            'ALL' => $paidCount + $unpaidCount,
            'UNPAID' => $unpaidCount,
            'PAID' => $paidCount,
        ];

        $gridData = $gridBuilder->ssrData(
            request: $request,
            profile: LocalInvoiceGridBuilder::PROFILE_FINANCE_MASTER,
            filters: $filters,
            dataUrl: PortalPath::routePath('finance.master-invoices.grid-data', [], $request),
            gridId: 'financeMasterInvoicesGrid',
            payments: false,
            includePaymentDate: true,
        );

        $viewData = $gridData + [
            'filters' => $filters,
            'paymentStatus' => $paymentStatus,
            'counts' => $counts,
            'suppliers' => User::localEligible()->with('supplier')->orderBy('name')->get(),
        ];

        if (ServerTabsResponse::wants($request)) {
            return ServerTabsResponse::make(
                html: view('finance.master-invoices._content', $viewData)->render(),
                tab: $paymentStatus,
                request: $request,
                extra: [
                    'nav' => view('finance.master-invoices._status_nav', $viewData)->render(),
                    'counts' => $counts,
                ],
            );
        }

        return view('finance.master-invoices.index', $viewData);
    }

    public function masterGridData(InvoiceFilterRequest $request, LocalInvoiceGridBuilder $gridBuilder): GridResponse
    {
        return $gridBuilder->gridResponse(
            request: $request,
            profile: LocalInvoiceGridBuilder::PROFILE_FINANCE_MASTER,
            filters: $request->validated(),
            payments: false,
            includePaymentDate: true,
        );
    }

    public function exportMasterInvoice(AdvancedExportRequest $request)
    {
        $filters = LocalInvoiceExportFilters::validated($request);
        if ($request->isMethod('get')) {
            return ExportConfirmation::make($request, __('exports.job_labels.invoice_master'));
        }

        $job = ExportDispatcher::dispatch(
            __('exports.job_labels.invoice_master'),
            LocalInvoicesExport::class,
            [$request->user()->id, $filters, false],
            'master-invoices-'.now()->format('Ymd-His').'.xlsx', // biz-time:ignore instant filename
            $request->exportOptions('finance.local-invoices'),
        );

        if ($request->wantsJson()) {
            return response()->json([
                'message' => __('local_invoice.feedback.export_queued'),
                'export_job_id' => $job->getRouteKey(),
                'exports_url' => PortalPath::routePath('exports.index', [], $request),
                'status_url' => PortalPath::routePath('exports.status', $job, $request),
                'cancel_url' => PortalPath::routePath('exports.cancel', $job, $request),
            ], 202);
        }

        return redirect()->route('exports.index')->with('success', __('local_invoice.feedback.export_queued'));
    }
}
