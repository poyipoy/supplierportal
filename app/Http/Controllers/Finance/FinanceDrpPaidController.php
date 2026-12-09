<?php

namespace App\Http\Controllers\Finance;

use App\Http\Controllers\Controller;
use App\Models\PaymentBatch;
use App\Models\SupplierOverpaymentRefund;
use App\Services\Payment\PaymentExecutionService;
use App\Services\RegionalDisplayFormatter;
use App\Support\Grid\FinanceDrpGridBuilder;
use App\Support\Grid\GridResponse;
use App\Support\ServerTabsResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\ValidationException;

class FinanceDrpPaidController extends Controller
{
    public function index(Request $request, FinanceDrpGridBuilder $gridBuilder)
    {
        $request->validate(FinanceDrpGridBuilder::paidQueryRules());

        $metrics = $gridBuilder->paidMetrics();
        $openOverpaymentsCount = (int) SupplierOverpaymentRefund::where('status', SupplierOverpaymentRefund::STATUS_OPEN)->count();
        $gridData = $gridBuilder->paidSsr($request);
        $filters = $gridData['paidFilters'];
        $tab = $filters['tab'];
        $type = $filters['type'];
        $q = $filters['q'];
        $dateFrom = $filters['date_from'];
        $dateTo = $filters['date_to'];
        $overpaymentStatus = $filters['overpayment_status'];

        $viewData = array_merge(
            $gridData,
            $gridBuilder->paidCommandBarState($filters),
            compact('tab', 'type', 'q', 'dateFrom', 'dateTo', 'overpaymentStatus', 'metrics', 'openOverpaymentsCount'),
        );

        if (ServerTabsResponse::wants($request)) {
            return ServerTabsResponse::make(
                view('finance.drp._paid_table_content', $viewData)->render(),
                $tab,
                $request,
                [
                    'nav' => view('finance.drp._paid_status_nav', $viewData + ['paidRoute' => 'finance.drp.paid.index'])->render(),
                    'metrics' => $metrics,
                    'openOverpaymentsCount' => $openOverpaymentsCount,
                ],
            )->header('Cache-Control', 'private, no-store');
        }

        return view('finance.drp.paid', $viewData);
    }

    public function gridData(Request $request, FinanceDrpGridBuilder $gridBuilder): GridResponse
    {
        $request->validate(FinanceDrpGridBuilder::paidQueryRules());

        return $gridBuilder->paidGridResponse($request);
    }

    public function markPaidModal(PaymentBatch $batch, RegionalDisplayFormatter $regionalFormatter): Response
    {
        $batch->load([
            'creator',
            'finalizer',
            'groups.items.localInvoiceVoucher',
            'groups.items.localInvoicePayment.overpayment',
            'groups.items.payable',
        ])->loadCount('groups');

        if (
            ! in_array($batch->status, [PaymentBatch::STATUS_FINALIZED, PaymentBatch::STATUS_PARTIALLY_PAID], true)
            || $batch->hasUnvoucheredSupplierItems()
        ) {
            abort(422, __('finance.paid_feedback.draft'));
        }

        return response()
            ->view('finance.drp._mark_paid_modal', [
                'batch' => $batch,
                'regionalFormatter' => $regionalFormatter,
            ])
            ->header('Cache-Control', 'private, no-store');
    }

    public function markBatchPaid(PaymentBatch $batch, Request $request, PaymentExecutionService $service)
    {
        if ($batch->isDraft()) {
            throw ValidationException::withMessages([
                'batch' => __('finance.paid_feedback.draft'),
            ]);
        }

        if ($batch->isPaid()) {
            throw ValidationException::withMessages([
                'batch' => __('finance.paid_feedback.already_paid', ['number' => $batch->batch_number]),
            ]);
        }

        $data = $request->validate([
            'transfer_reference' => ['nullable', 'string', 'max:100'],
            'transfer_date' => ['required', 'date_format:Y-m-d'],
            'payment_notes' => ['nullable', 'string', 'max:1000'],
            'override_reason' => ['nullable', 'string', 'max:1000'],
            'custom_amounts' => ['nullable', 'array'],
            'custom_amounts.*' => ['nullable', 'numeric', 'gt:0', 'regex:/^\d{1,18}(\.\d{1,2})?$/'],
            'correction_reasons' => ['nullable', 'array'],
            'correction_reasons.*' => ['nullable', 'string', 'max:1000'],
        ]);

        $service->markEntireBatchPaid($batch, $data, $request->user());

        $freshBatch = $batch->fresh(['groups.items.localInvoicePayment.overpayment']);
        $totalOverpayment = (float) $freshBatch->total_overpayment_amount;

        if ($freshBatch->status === PaymentBatch::STATUS_PARTIALLY_PAID) {
            $message = __($totalOverpayment > 0 ? 'finance.paid_feedback.partial_overpayment' : 'finance.paid_feedback.partial', ['number' => $batch->batch_number, 'amount' => number_format($totalOverpayment, 0, ',', '.')]);
        } else {
            if ($totalOverpayment > 0) {
                $message = __('finance.paid_feedback.paid_overpayment', ['number' => $batch->batch_number, 'amount' => number_format($totalOverpayment, 0, ',', '.')]);
            } else {
                $message = __('finance.paid_feedback.paid', ['number' => $batch->batch_number]);
            }
        }

        return back()->with('success', $message);
    }
}
