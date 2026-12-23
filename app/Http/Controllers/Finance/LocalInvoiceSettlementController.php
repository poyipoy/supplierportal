<?php

namespace App\Http\Controllers\Finance;

use App\Http\Controllers\Controller;
use App\Models\LocalInvoicePayment;
use App\Models\LocalInvoiceVoucher;
use App\Models\PaymentBatch;
use App\Models\PaymentItem;
use App\Models\SupplierOverpaymentRefund;
use App\Models\User;
use App\Services\MenuAccess\MenuAccessService;
use App\Services\Payment\LocalInvoicePaymentService;
use App\Services\Payment\LocalInvoiceVoucherService;
use App\Services\Payment\SupplierOverpaymentService;
use App\Support\Grid\FinanceOverpaymentGridBuilder;
use App\Support\Grid\GridFilterCriterion;
use App\Support\Grid\GridResponse;
use App\Support\Security\InlinePreviewResponse;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

class LocalInvoiceSettlementController extends Controller
{
    public function finalizeVoucher(Request $request, PaymentItem $item, LocalInvoiceVoucherService $service)
    {
        $this->authorizeBatchMenu($request, $item->group?->batch, allowPaidView: false);

        if (! $request->filled('payment_method')) {
            $request->merge(['payment_method' => LocalInvoiceVoucher::METHOD_BANK]);
        }
        $data = $request->validate(['voucher_date' => ['required', 'date_format:Y-m-d'], 'payment_method' => ['required', Rule::in([LocalInvoiceVoucher::METHOD_BANK])], 'remarks' => ['nullable', 'string', 'max:1000'], 'override_reason' => ['nullable', 'string', 'max:1000']]);
        $voucher = $service->finalize($item, $data, $request->user());

        return redirect()->route('finance.vouchers.show', $voucher)->with('success', __('finance.feedback.voucher_finalized'));
    }

    public function generateVoucher(Request $request, PaymentItem $item, LocalInvoiceVoucherService $service)
    {
        $this->authorizeBatchMenu($request, $item->group?->batch, allowPaidView: false);

        if (! $request->filled('payment_method')) {
            $request->merge(['payment_method' => LocalInvoiceVoucher::METHOD_BANK]);
        }
        $data = $request->validate([
            'voucher_date' => ['required', 'date_format:Y-m-d'],
            'payment_method' => ['required', Rule::in([LocalInvoiceVoucher::METHOD_BANK])],
            'remarks' => ['nullable', 'string', 'max:1000'],
            'override_reason' => ['nullable', 'string', 'max:1000'],
        ]);
        $voucher = $service->finalize($item, $data, $request->user());

        return redirect()->route('finance.vouchers.show', $voucher)->with('success', __('finance.feedback.voucher_created'));
    }

    public function showVoucher(Request $request, LocalInvoiceVoucher $voucher)
    {
        $this->authorizeBatchMenu($request, $voucher->batch, allowPaidView: true);

        $voucher->load(['invoice.supplier.supplier', 'batch', 'group', 'payment.transfers']);

        return view('finance.vouchers.show', compact('voucher'));
    }

    public function printVoucher(Request $request, LocalInvoiceVoucher $voucher)
    {
        if ($voucher->batch instanceof PaymentBatch) {
            $this->authorizeBatchMenu($request, $voucher->batch, allowPaidView: true);
        } else {
            Gate::authorize('view', $voucher);
        }

        $voucher->load(['invoice.supplier.supplier', 'batch', 'group.activeItems.payable']);
        $filename = preg_replace('/[^A-Za-z0-9._-]+/', '-', (string) $voucher->voucher_number).'.pdf';
        $pdf = Pdf::loadView('finance.vouchers.print', compact('voucher'))->setPaper('a4');
        if ($request->boolean('download')) {
            return $pdf->download($filename);
        }

        return InlinePreviewResponse::applySameOriginFramingHeaders($pdf->stream($filename));
    }

    public function primaryPayment(Request $request, LocalInvoiceVoucher $voucher, LocalInvoicePaymentService $service)
    {
        abort(403, __('finance.feedback.primary_disabled'));
    }

    public function correction(Request $request, LocalInvoicePayment $payment, LocalInvoicePaymentService $service)
    {
        $this->authorizeBatchMenu($request, $payment->voucher?->batch, allowPaidView: true);

        $service->recordCorrection($payment, $this->paymentData($request, true), $request->user());

        return back()->with('success', __('finance.feedback.correction_recorded'));
    }

    public function overpayments(Request $request, FinanceOverpaymentGridBuilder $grid)
    {
        $filters = $request->validate([
            'q' => ['nullable', 'string', 'max:100'],
            'search' => ['nullable', 'string', 'max:100'],
            'status' => ['nullable', Rule::in([SupplierOverpaymentRefund::STATUS_OPEN, SupplierOverpaymentRefund::STATUS_SETTLED])],
            'supplier_id' => ['nullable', 'string', 'max:100'],
            'date_from' => ['nullable', 'date_format:Y-m-d'],
            'date_to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:date_from'],
        ]);

        $ssr = $grid->ssrPayload($request, $filters);

        $initialSearch = trim((string) ($filters['q'] ?? $filters['search'] ?? ''));
        $initialFilters = [];
        if (! empty($filters['status'])) {
            $initialFilters['status'] = [
                'op' => GridFilterCriterion::OP_EQ,
                'val' => (string) $filters['status'],
            ];
        }

        $scopeChips = [];
        $selectedSupplier = $ssr['selectedSupplier'] ?? null;
        if ($selectedSupplier instanceof User) {
            $scopeChips[] = [
                'name' => 'supplier_id',
                'value' => (string) $selectedSupplier->hash,
                'label' => __('local_invoice.labels.supplier'),
                'valueLabel' => (string) ($selectedSupplier->supplier?->company_name ?: $selectedSupplier->name),
            ];
        }
        if (! empty($filters['date_from'])) {
            $scopeChips[] = [
                'name' => 'date_from',
                'value' => (string) $filters['date_from'],
                'label' => __('finance.refund_surface.created_from'),
                'valueLabel' => (string) $filters['date_from'],
            ];
        }
        if (! empty($filters['date_to'])) {
            $scopeChips[] = [
                'name' => 'date_to',
                'value' => (string) $filters['date_to'],
                'label' => __('finance.refund_surface.created_to'),
                'valueLabel' => (string) $filters['date_to'],
            ];
        }

        return view('finance.overpayments.index', [
            ...$ssr,
            'initialSearch' => $initialSearch,
            'initialFilters' => $initialFilters,
            'scopeChips' => $scopeChips,
        ]);
    }

    public function overpaymentsGridData(Request $request, FinanceOverpaymentGridBuilder $grid): GridResponse
    {
        $filters = $request->validate([
            'q' => ['nullable', 'string', 'max:100'],
            'status' => ['nullable', Rule::in([SupplierOverpaymentRefund::STATUS_OPEN, SupplierOverpaymentRefund::STATUS_SETTLED])],
            'supplier_id' => ['nullable', 'string', 'max:100'],
            'date_from' => ['nullable', 'date_format:Y-m-d'],
            'date_to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:date_from'],
        ]);

        return $grid->gridResponse($request, $filters);
    }

    public function refund(Request $request, SupplierOverpaymentRefund $refund, SupplierOverpaymentService $service)
    {
        $data = $request->validate(['refund_amount' => ['required', 'numeric', 'gt:0', 'regex:/^\d{1,18}(\.\d{1,2})?$/'], 'refund_date' => ['required', 'date_format:Y-m-d'], 'notes' => ['nullable', 'string', 'max:1000'], 'proof' => ['required', 'file', 'mimes:pdf,jpg,jpeg,png', 'max:10240']]);
        $service->settle($refund, $data, $request->file('proof'), $request->user());

        if ($request->expectsJson()) {
            $request->session()->flash('success', __('finance.feedback.refund_settled'));

            return response()->json(['redirect' => route('finance.overpayments.index')]);
        }

        return back()->with('success', __('finance.feedback.refund_settled'));
    }

    private function authorizeBatchMenu(Request $request, ?PaymentBatch $batch, bool $allowPaidView): void
    {
        if (! $batch instanceof PaymentBatch) {
            return;
        }

        $user = $request->user();
        if (! $user instanceof User) {
            abort(403);
        }

        $area = $user->role === 'purchasing' ? 'purchasing' : 'finance';

        abort_unless(
            app(MenuAccessService::class)->canAccessPaymentBatch($user, $batch, $area, $allowPaidView),
            403,
            __('menu_access.errors.route_forbidden'),
        );
    }

    private function paymentData(Request $request, bool $correction = false): array
    {
        return $request->validate(['amount' => ['required', 'numeric', 'gt:0', 'regex:/^\d{1,18}(\.\d{1,2})?$/'], 'transfer_reference' => ['required', 'string', 'max:100'], 'transfer_date' => ['required', 'date_format:Y-m-d'], 'correction_reason' => [$correction ? 'required' : 'nullable', 'string', 'max:1000'], 'notes' => ['nullable', 'string', 'max:1000'], 'override_reason' => ['nullable', 'string', 'max:1000']]);
    }
}
