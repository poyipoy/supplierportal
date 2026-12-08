<?php

declare(strict_types=1);

namespace App\Http\Controllers\Purchasing;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Finance\LocalInvoiceSettlementController;
use App\Models\GaClaim;
use App\Models\LocalInvoiceVoucher;
use App\Models\PaymentBatch;
use App\Models\SupplierOverpaymentRefund;
use App\Services\Payment\PaymentVoucherService;
use App\Support\Grid\FinanceDrpGridBuilder;
use App\Support\Grid\GridResponse;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class PurchasingDrpController extends Controller
{
    public function indexSupplier(Request $request, FinanceDrpGridBuilder $gridBuilder): View
    {
        return view('purchasing.drp.supplier', $gridBuilder->supplierBatchesSsr($request, readOnly: true));
    }

    public function supplierGridData(Request $request, FinanceDrpGridBuilder $gridBuilder): GridResponse
    {
        return $gridBuilder->supplierBatchesGridResponse($request, readOnly: true);
    }

    public function indexGa(Request $request, FinanceDrpGridBuilder $gridBuilder): View
    {
        return view('purchasing.drp.ga', $gridBuilder->gaBatchesSsr($request, readOnly: true));
    }

    public function gaGridData(Request $request, FinanceDrpGridBuilder $gridBuilder): GridResponse
    {
        return $gridBuilder->gaBatchesGridResponse($request, readOnly: true);
    }

    public function show(PaymentBatch $batch, PaymentVoucherService $voucherService): View
    {
        $batch->load([
            'groups.items.payable' => static function (MorphTo $morphTo): void {
                $morphTo->morphWith([
                    GaClaim::class => ['employee', 'paymentVoucher', 'bankAccount'],
                ]);
            },
            'groups.items.localInvoicePayment.overpayment',
            'groups.items.localInvoiceVoucher.payment.transfers',
            'creator',
            'finalizer',
        ]);

        return view('purchasing.drp.show', [
            'batch' => $batch,
            'voucherService' => $voucherService,
        ]);
    }

    public function indexPaid(Request $request, FinanceDrpGridBuilder $gridBuilder): View|JsonResponse
    {
        $ssr = $gridBuilder->paidSsr($request, readOnly: true);
        $paidFilters = $ssr['paidFilters'];
        $tab = $paidFilters['tab'];
        $type = $paidFilters['type'] ?? '';
        $q = $paidFilters['q'];
        $dateFrom = $paidFilters['date_from'];
        $dateTo = $paidFilters['date_to'];
        $overpaymentStatus = $paidFilters['overpayment_status'] ?? '';

        // Metrics calculations
        $unpaidStatuses = [
            PaymentBatch::STATUS_DRAFT,
            PaymentBatch::STATUS_FINALIZED,
            PaymentBatch::STATUS_PARTIALLY_PAID,
        ];

        $unpaidBatchesQuery = PaymentBatch::whereIn('status', $unpaidStatuses)
            ->where('status', '!=', PaymentBatch::STATUS_CANCELLED)
            ->where('total_net_amount', '>', 0);

        $paidBatchesQuery = PaymentBatch::where('status', PaymentBatch::STATUS_PAID);

        $unpaidCount = (int) (clone $unpaidBatchesQuery)->count();
        $unpaidAmount = (float) (clone $unpaidBatchesQuery)->sum('total_net_amount');
        $paidCount = (int) (clone $paidBatchesQuery)->count();
        $paidAmount = (float) (clone $paidBatchesQuery)->sum('total_net_amount');

        $metrics = [
            'total_batches' => $unpaidCount + $paidCount,
            'unpaid_count' => $unpaidCount,
            'unpaid_amount' => $unpaidAmount,
            'paid_count' => $paidCount,
            'paid_amount' => $paidAmount,
        ];

        $openOverpaymentsCount = (int) SupplierOverpaymentRefund::where('status', SupplierOverpaymentRefund::STATUS_OPEN)->count();

        $viewData = array_merge($ssr, compact(
            'tab',
            'type',
            'q',
            'dateFrom',
            'dateTo',
            'metrics',
            'overpaymentStatus',
            'openOverpaymentsCount',
        ));

        // AJAX: return JSON with rendered HTML fragment + metrics
        if ($request->ajax()) {
            return response()->json([
                'success' => true,
                'html' => view('purchasing.drp._paid_table_content', $viewData)->render(),
                'metrics' => $metrics,
                'tab' => $tab,
                'openOverpaymentsCount' => $openOverpaymentsCount,
                'url' => $request->fullUrl(),
            ]);
        }

        return view('purchasing.drp.paid', $viewData);
    }

    public function paidGridData(Request $request, FinanceDrpGridBuilder $gridBuilder): GridResponse
    {
        return $gridBuilder->paidGridResponse($request, readOnly: true);
    }

    public function printVoucher(
        Request $request,
        LocalInvoiceVoucher $voucher,
        LocalInvoiceSettlementController $settlementController
    ): Response {
        return $settlementController->printVoucher($request, $voucher);
    }
}
