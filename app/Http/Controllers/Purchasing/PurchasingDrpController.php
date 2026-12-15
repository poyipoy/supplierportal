<?php

declare(strict_types=1);

namespace App\Http\Controllers\Purchasing;

use App\Http\Controllers\Concerns\ShowsDrpLine;
use App\Http\Controllers\Controller;
use App\Http\Controllers\Finance\LocalInvoiceSettlementController;
use App\Models\GaClaim;
use App\Models\LocalInvoiceVoucher;
use App\Models\PaymentBatch;
use App\Models\PaymentItem;
use App\Models\SupplierOverpaymentRefund;
use App\Services\MenuAccess\MenuAccessService;
use App\Services\Payment\PaymentVoucherService;
use App\Support\Grid\FinanceDrpGridBuilder;
use App\Support\Grid\GridResponse;
use App\Support\PurchasingNavigation;
use App\Support\ServerTabsResponse;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class PurchasingDrpController extends Controller
{
    use ShowsDrpLine;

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

    public function show(Request $request, PaymentBatch $batch, PaymentVoucherService $voucherService): View
    {
        abort_unless(
            app(MenuAccessService::class)->canAccessPaymentBatch($request->user(), $batch, 'purchasing', allowPaidView: true),
            403,
            __('menu_access.errors.route_forbidden'),
        );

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
            'recordNav' => PurchasingNavigation::recordWindowNavigation(
                ['purchasing.drp.'.($batch->batch_type === PaymentBatch::TYPE_GA ? 'ga' : 'supplier'), 'purchasing.drp.paid.index'],
                'purchasing.drp.show',
                $batch->getRouteKey(),
            ),
            'voucherService' => $voucherService,
        ]);
    }

    public function showLine(
        PaymentBatch $batch,
        PaymentItem $paymentItem,
        PaymentVoucherService $voucherService,
        Request $request,
    ): View {
        abort_unless(
            app(MenuAccessService::class)->canAccessPaymentBatch($request->user(), $batch, 'purchasing', allowPaidView: true),
            403,
            __('menu_access.errors.route_forbidden'),
        );

        return $this->renderDrpLine($batch, $paymentItem, $voucherService, $request, readOnly: true);
    }

    public function indexPaid(Request $request, FinanceDrpGridBuilder $gridBuilder): View|JsonResponse
    {
        $request->validate(FinanceDrpGridBuilder::paidQueryRules());

        $ssr = $gridBuilder->paidSsr($request, readOnly: true);
        $paidFilters = $ssr['paidFilters'];
        $tab = $paidFilters['tab'];
        $type = $paidFilters['type'] ?? '';
        $q = $paidFilters['q'];
        $dateFrom = $paidFilters['date_from'];
        $dateTo = $paidFilters['date_to'];
        $overpaymentStatus = $paidFilters['overpayment_status'] ?? '';
        $metrics = $gridBuilder->paidMetrics();
        $openOverpaymentsCount = (int) SupplierOverpaymentRefund::where('status', SupplierOverpaymentRefund::STATUS_OPEN)->count();

        $viewData = array_merge($ssr, $gridBuilder->paidCommandBarState($paidFilters), compact(
            'tab',
            'type',
            'q',
            'dateFrom',
            'dateTo',
            'metrics',
            'overpaymentStatus',
            'openOverpaymentsCount',
        ));

        if (ServerTabsResponse::wants($request)) {
            return ServerTabsResponse::make(
                view('purchasing.drp._paid_table_content', $viewData)->render(),
                $tab,
                $request,
                [
                    'nav' => view('finance.drp._paid_status_nav', $viewData + ['paidRoute' => 'purchasing.drp.paid.index'])->render(),
                    'metrics' => $metrics,
                    'openOverpaymentsCount' => $openOverpaymentsCount,
                ],
            )->header('Cache-Control', 'private, no-store');
        }

        return view('purchasing.drp.paid', $viewData);
    }

    public function paidGridData(Request $request, FinanceDrpGridBuilder $gridBuilder): GridResponse
    {
        $request->validate(FinanceDrpGridBuilder::paidQueryRules());

        return $gridBuilder->paidGridResponse($request, readOnly: true);
    }

    public function printVoucher(
        Request $request,
        LocalInvoiceVoucher $voucher,
        LocalInvoiceSettlementController $settlementController
    ): Response {
        $batch = $voucher->batch;
        if ($batch instanceof PaymentBatch) {
            abort_unless(
                app(MenuAccessService::class)->canAccessPaymentBatch($request->user(), $batch, 'purchasing', allowPaidView: true),
                403,
                __('menu_access.errors.route_forbidden'),
            );
        }

        return $settlementController->printVoucher($request, $voucher);
    }
}
