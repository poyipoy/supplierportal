<?php

namespace App\Http\Controllers\LocalSupplier;

use App\Http\Controllers\Controller;
use App\Http\Requests\LocalInvoice\InvoiceFilterRequest;
use App\Http\Requests\LocalInvoice\RescheduleDeliveryRequest;
use App\Http\Requests\LocalInvoice\ResubmitLocalInvoiceRequest;
use App\Http\Requests\LocalInvoice\StoreLocalInvoiceRequest;
use App\Models\LocalGoodsReceipt;
use App\Models\LocalInvoice;
use App\Models\LocalPurchaseOrder;
use App\Services\LocalInvoice\InvoiceExpiryService;
use App\Services\LocalInvoice\InvoiceQuery;
use App\Services\LocalInvoice\InvoiceSubmissionService;
use App\Services\LocalInvoice\LocalPoReferenceService;
use App\Services\RegionalDisplayFormatter;
use App\Services\SupplierAudit\SupplierAuditInvoiceGate;
use App\Support\BusinessTime;
use App\Support\Grid\GridResponse;
use App\Support\Grid\LocalInvoiceGridBuilder;
use App\Support\PortalPath;
use App\Support\PurchasingNavigation;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Schema;

class InvoiceController extends Controller
{
    public function dashboard(InvoiceQuery $query)
    {
        return view('local-supplier.dashboard', $query->dashboard(auth()->id()));
    }

    public function index(InvoiceFilterRequest $request, LocalInvoiceGridBuilder $gridBuilder)
    {
        $gridData = $gridBuilder->ssrData(
            request: $request,
            profile: LocalInvoiceGridBuilder::PROFILE_LOCAL_SUPPLIER,
            filters: $request->validated(),
            dataUrl: PortalPath::routePath('local-supplier.invoices.grid-data', [], $request),
            gridId: 'localSupplierInvoicesGrid',
            owner: (int) $request->user()->id,
        );

        return view('local-supplier.invoices.index', array_merge($gridData, $this->indexCommandBarState($request->validated())));
    }

    /**
     * Grid-first deep links (PR-6): legacy filter-bar parameters land in the matching QBE cell
     * (status, submission date) or, without a supplier-visible column, a removable scope chip.
     * Built only from validated values so array or malformed input never reaches the view.
     *
     * @param  array<string, mixed>  $filters
     * @return array{initialFilters: array<string, array<string, string>>, scopeChips: list<array{name: string, value: string, label: string, valueLabel: string}>, initialSearch: string}
     */
    private function indexCommandBarState(array $filters): array
    {
        $string = static fn (string $key): ?string => isset($filters[$key]) && is_string($filters[$key]) && $filters[$key] !== '' ? $filters[$key] : null;

        $initialFilters = [];
        if (($status = $string('status')) !== null) {
            $initialFilters['status'] = ['op' => 'eq', 'val' => $status];
        }
        $from = $string('from');
        $to = $string('to');
        $submitted = match (true) {
            $from !== null && $to !== null => ['op' => 'between', 'val' => $from, 'val_to' => $to],
            $from !== null => ['op' => 'gte', 'val' => $from],
            $to !== null => ['op' => 'lte', 'val' => $to],
            default => null,
        };
        if ($submitted !== null) {
            $initialFilters['submitted_at'] = $submitted;
        }

        $formatter = app(RegionalDisplayFormatter::class);
        $scopeChips = [];
        foreach (['due_from' => 'local_invoice.filters.due_from', 'due_to' => 'local_invoice.filters.due_to'] as $key => $labelKey) {
            if (($date = $string($key)) !== null) {
                $scopeChips[] = ['name' => $key, 'value' => $date, 'label' => __($labelKey), 'valueLabel' => (string) $formatter->date(BusinessTime::parseDate($date), 'human')];
            }
        }
        $overpayment = strtolower((string) $string('overpayment_status'));
        if (in_array($overpayment, ['open', 'settled'], true)) {
            $scopeChips[] = [
                'name' => 'overpayment_status',
                'value' => $overpayment,
                'label' => __('finance.refund.status'),
                'valueLabel' => $overpayment === 'open' ? __('local_invoice.filters.refund_open') : __('finance.refund.completed_status'),
            ];
        }

        return [
            'initialFilters' => $initialFilters,
            'scopeChips' => $scopeChips,
            'initialSearch' => trim((string) $string('q')),
        ];
    }

    public function gridData(InvoiceFilterRequest $request, LocalInvoiceGridBuilder $gridBuilder): GridResponse
    {
        return $gridBuilder->gridResponse(
            request: $request,
            profile: LocalInvoiceGridBuilder::PROFILE_LOCAL_SUPPLIER,
            filters: $request->validated(),
            owner: (int) $request->user()->id,
        );
    }

    public function searchPurchaseOrders(Request $request, LocalPoReferenceService $poReferenceService, SupplierAuditInvoiceGate $auditGate): JsonResponse
    {
        Gate::authorize('create', LocalInvoice::class);
        abort_if($auditGate->blockingAudit($request->user()) !== null, 403, __('supplier_audit.invoice_block.short'));

        $query = (string) $request->input('q', '');
        $authoritative = Schema::hasColumn('local_invoices', 'local_purchase_order_id')
            && Schema::hasColumn('local_goods_receipts', 'status')
            && LocalPurchaseOrder::where('supplier_id', $request->user()->id)->exists();
        if ($authoritative) {
            $orders = LocalPurchaseOrder::where('supplier_id', $request->user()->id)
                ->where('status', LocalPurchaseOrder::STATUS_OPEN)
                ->whereHas('goodsReceipts', fn ($q) => $q->where('status', LocalGoodsReceipt::STATUS_AVAILABLE))
                ->when($query !== '', function ($q) use ($query) {
                    $search = '%'.addcslashes(trim($query), '%_').'%';
                    $q->where(function ($q) use ($search) {
                        $q->where('po_number', 'like', $search)->orWhere('pr_number', 'like', $search);
                    });
                })
                ->with(['goodsReceipts' => fn ($q) => $q->where('status', LocalGoodsReceipt::STATUS_AVAILABLE)->orderBy('gr_date')])
                ->latest('id')->limit(10)->get();

            return response()->json(['data' => $orders->map(function (LocalPurchaseOrder $po) {
                $previouslyInvoiced = (float) LocalInvoice::where('local_purchase_order_id', $po->id)
                    ->whereNotIn('status', [LocalInvoice::STATUS_REJECTED, LocalInvoice::STATUS_CANCELLED, LocalInvoice::STATUS_EXPIRED])
                    ->sum('invoice_amount');
                $remainingAmount = max(0.0, round((float) $po->total_amount - $previouslyInvoiced, 2));

                return [
                    'id' => $po->id,
                    'po_number' => $po->po_number,
                    'pr_number' => $po->pr_number,
                    'description' => $po->description,
                    'total_amount' => (float) $po->total_amount,
                    'formatted_total_amount' => 'Rp '.number_format($po->total_amount, 0, ',', '.'),
                    'remaining_amount' => $remainingAmount,
                    'formatted_remaining_amount' => 'Rp '.number_format($remainingAmount, 0, ',', '.'),
                    'has_gr' => true,
                    'gr_reference' => $po->goodsReceipts->pluck('gr_number')->implode(', '),
                    'status' => $po->status,
                    'goods_receipts' => $po->goodsReceipts->map(fn (LocalGoodsReceipt $gr) => [
                        'id' => $gr->id, 'gr_number' => $gr->gr_number, 'gr_date' => $gr->gr_date?->format('Y-m-d'), 'qty' => (float) $gr->qty, 'uom' => $gr->uom,
                    ])->values(),
                ];
            })->values()]);
        }
        $results = $poReferenceService->searchInternalPos($request->user(), $query, 10);

        return response()->json([
            'data' => $results,
        ]);
    }

    public function create(SupplierAuditInvoiceGate $auditGate)
    {
        Gate::authorize('create', LocalInvoice::class);

        // D13: arahkan ke form audit yang terlambat; pengajuan invoice baru dibuka lagi setelah submit.
        if ($blockingAudit = $auditGate->blockingAudit(auth()->user())) {
            return redirect()->route('local-supplier.supplier-audits.edit', $blockingAudit)
                ->with('warning', $auditGate->message($blockingAudit));
        }

        return view('local-supplier.invoices.create', ['purchaseOrders' => $this->eligiblePurchaseOrders()]);
    }

    public function store(StoreLocalInvoiceRequest $request, InvoiceSubmissionService $service)
    {
        $invoice = $service->submit($request->user(), $request->validated(), $request->allFiles());

        return $this->submittedResponse($request, $invoice, __('local_invoice.feedback.submitted'));
    }

    public function show(LocalInvoice $invoice)
    {
        Gate::authorize('view', $invoice);
        $invoice->load([
            'supplier.supplier',
            'receipt',
            'revisions.documents',
            'statusHistories.actor',
            'physicalVerifications.actor',
            'localPurchaseOrder',
            'goodsReceiptHistories.goodsReceipt',
            'voucher',
            'payment.transfers',
            'payment.overpayment',
        ]);

        $recordNav = PurchasingNavigation::recordWindowNavigation('local-supplier.invoices.index', 'local-supplier.invoices.show', $invoice->getRouteKey());

        return view('local-supplier.invoices.show', compact('invoice', 'recordNav'));
    }

    public function revision(LocalInvoice $invoice)
    {
        Gate::authorize('resubmit', $invoice);
        abort_unless(in_array($invoice->status, [LocalInvoice::STATUS_NEED_REVISION, ...LocalInvoice::RECOVERABLE_STATUSES], true), 409);
        $invoice->load(['statusHistories', 'goodsReceiptHistories.goodsReceipt']);

        return view('local-supplier.invoices.revision', ['invoice' => $invoice, 'purchaseOrders' => $this->eligiblePurchaseOrders($invoice)]);
    }

    public function resubmit(ResubmitLocalInvoiceRequest $request, LocalInvoice $invoice, InvoiceSubmissionService $service)
    {
        $service->resubmit($request->user(), $invoice, $request->validated(), $request->allFiles());

        return $this->submittedResponse($request, $invoice, __('local_invoice.feedback.resubmitted'));
    }

    /**
     * Async (file-preserving) submits receive a JSON redirect; classic posts keep the redirect.
     */
    private function submittedResponse(Request $request, LocalInvoice $invoice, string $message)
    {
        $url = route('local-supplier.invoices.receipt', $invoice);

        if ($request->expectsJson()) {
            $request->session()->flash('success', $message);

            return response()->json(['redirect' => $url]);
        }

        return redirect()->to($url)->with('success', $message);
    }

    public function cancel(Request $request, LocalInvoice $invoice, InvoiceSubmissionService $service)
    {
        $service->cancel($request->user(), $invoice);

        return redirect()->route('local-supplier.invoices.index')->with('success', __('local_invoice.feedback.cancelled'));
    }

    public function rescheduleDelivery(RescheduleDeliveryRequest $request, LocalInvoice $invoice, InvoiceExpiryService $service)
    {
        $service->rescheduleDelivery($invoice, BusinessTime::parseDate($request->validated('scheduled_physical_delivery_date')), $request->user());

        return back()->with('success', __('local_invoice.feedback.rescheduled'));
    }

    private function eligiblePurchaseOrders(?LocalInvoice $invoice = null)
    {
        if (! Schema::hasColumn('local_invoices', 'local_purchase_order_id') || ! Schema::hasColumn('local_goods_receipts', 'status')) {
            return collect();
        }

        return LocalPurchaseOrder::where('supplier_id', auth()->id())
            ->where(function ($q) use ($invoice) {
                $q->where('status', LocalPurchaseOrder::STATUS_OPEN);
                if ($invoice?->local_purchase_order_id) {
                    $q->orWhere('id', $invoice->local_purchase_order_id);
                }
            })
            ->whereHas('goodsReceipts', fn ($q) => $q->where('status', LocalGoodsReceipt::STATUS_AVAILABLE)
                ->when($invoice, fn ($q) => $q->orWhere('current_invoice_id', $invoice->id)))
            ->with([
                'goodsReceipts' => fn ($q) => $q->where('status', LocalGoodsReceipt::STATUS_AVAILABLE)
                    ->when($invoice, fn ($q) => $q->orWhere('current_invoice_id', $invoice->id))->orderBy('gr_date'),
                'invoices' => fn ($q) => $q->whereNotIn('status', [LocalInvoice::STATUS_REJECTED, LocalInvoice::STATUS_CANCELLED, LocalInvoice::STATUS_EXPIRED]),
            ])
            ->orderByDesc('po_date')->get();
    }
}
