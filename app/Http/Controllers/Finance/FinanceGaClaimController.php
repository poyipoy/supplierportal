<?php

namespace App\Http\Controllers\Finance;

use App\Exports\GaEntertainmentNominativeExport;
use App\Http\Controllers\Controller;
use App\Http\Requests\Ga\ResubmitGaClaimRequest;
use App\Models\GaClaim;
use App\Models\PaymentVoucher;
use App\Services\Ga\GaClaimCancellationService;
use App\Services\Ga\GaClaimService;
use App\Services\Ga\GaVerificationService;
use App\Services\Payment\VoucherPdfRenderer;
use App\Support\ExportDispatcher;
use App\Support\Grid\FinanceGaClaimGridBuilder;
use App\Support\Grid\GridResponse;
use App\Support\PurchasingNavigation;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

class FinanceGaClaimController extends Controller
{
    public function index(Request $request)
    {
        $params = array_filter([
            'tab' => 'claims',
            'q' => $request->query('search') ?: $request->query('q'),
            'status' => $request->query('status'),
            'department' => $request->query('department'),
        ], static fn ($value) => filled($value));

        return redirect()->route('finance.payment-vouchers.index', $params);
    }

    public function gridData(Request $request, FinanceGaClaimGridBuilder $grid): GridResponse
    {
        return $grid->gridResponse($request);
    }

    public function show(GaClaim $claim)
    {
        $claim->load([
            'employee.user',
            'employee.activeBankAccounts',
            'department.head.user',
            'bankAccount',
            'documents',
            'statusHistories.actor',
            'receipt',
            'paymentVoucher',
            'deptHeadApprover',
            'deptHeadRejector',
            'gaEditor',
            'entertainmentDetails.relations',
            'updItems',
            'advanceClaim.entertainmentDetails.relations',
            'advanceSettlement.gaEditor',
            'advanceSettlement.shortfallClaim.paymentVoucher',
        ]);
        $claimTypes = GaClaim::CLAIM_TYPES;
        $isReservedInActiveBatch = $claim->isReadyToPay()
            && app(GaClaimCancellationService::class)->isReservedInActiveBatch($claim);

        $recordNav = PurchasingNavigation::recordWindowNavigation(
            ['finance.ga-claims.index', 'finance.payment-vouchers.index#claims', 'finance.ga-claims.advances.index'],
            'finance.ga-claims.show',
            $claim->getRouteKey(),
        );

        return view('finance.ga-claims.show', compact('claim', 'claimTypes', 'isReservedInActiveBatch', 'recordNav'));
    }

    public function resubmit(GaClaim $claim, ResubmitGaClaimRequest $request, GaClaimService $service)
    {
        $data = $request->validated();

        $service->resubmitClaim($request->user(), $claim, $data, $request->allFiles());

        $message = __('ga.feedback.resubmitted', ['number' => $claim->claim_number]);
        $redirect = route('finance.ga-claims.show', $claim);

        if ($request->expectsJson()) {
            $request->session()->flash('success', $message);

            return response()->json(['redirect' => $redirect]);
        }

        return redirect($redirect)->with('success', $message);
    }

    public function verify(GaClaim $claim, Request $request, GaVerificationService $service)
    {
        if ($request->filled('decision') && ! $request->has('approve')) {
            $request->merge([
                'approve' => $request->input('decision') === 'approve' ? 1 : 0,
            ]);
        }

        $request->validate([
            'decision' => ['nullable', Rule::in(['approve', 'revision'])],
            'approve' => ['required', 'boolean'],
            'reason' => ['required_if:approve,0', 'nullable', 'string', 'max:1000'],
        ]);

        $approve = $request->boolean('approve');

        $service->financeVerify(
            $claim,
            $request->user(),
            $approve,
            $request->input('reason')
        );

        return back()->with('success', __($approve ? 'ga.feedback.approved' : 'ga.feedback.revision_requested', ['number' => $claim->claim_number]));
    }

    public function printVoucher(Request $request, GaClaim $claim)
    {
        Gate::authorize('view', $claim);
        $voucher = $claim->paymentVoucher()->first();
        abort_unless($voucher instanceof PaymentVoucher, 404);
        Gate::authorize('print', $voucher);

        return app(VoucherPdfRenderer::class)->render($voucher, $request);
    }

    public function reverifyBank(GaClaim $claim, Request $request, GaVerificationService $service)
    {
        $service->reverifyBank($claim, $request->user());

        return back()->with('success', __('finance_controls.bank_reverified'));
    }

    public function cancel(GaClaim $claim, Request $request, GaClaimCancellationService $service)
    {
        $data = $request->validateWithBag(
            'cancelClaim',
            ['reason' => ['required', 'string', 'max:1000']],
            ['reason.required' => __('ga.cancel.reason_required')]
        );

        $cancelled = $service->cancel($claim, $request->user(), (string) $data['reason']);

        return redirect()->route('finance.ga-claims.show', $cancelled)
            ->with('success', __('ga.cancel.success', ['number' => $cancelled->claim_number]));
    }

    /**
     * K8: daftar nominatif biaya entertainment (async XLSX through the export queue).
     */
    public function nominativeExport(Request $request)
    {
        $data = $request->validateWithBag('nominativeExport', [
            'date_from' => ['required', 'date_format:Y-m-d'],
            'date_to' => ['required', 'date_format:Y-m-d', 'after_or_equal:date_from'],
        ]);

        $job = ExportDispatcher::dispatch(
            __('ga.nominative_export.job_label', ['from' => $data['date_from'], 'to' => $data['date_to']]),
            GaEntertainmentNominativeExport::class,
            [$request->user()->id, $data['date_from'], $data['date_to']],
            'Daftar_Nominatif_'.$data['date_from'].'_'.$data['date_to'].'.xlsx'
        );

        if ($request->expectsJson()) {
            return response()->json(['job' => $job->hash, 'message' => __('ga.nominative_export.queued')], 202);
        }

        return back()->with('success', __('ga.nominative_export.queued'));
    }
}
