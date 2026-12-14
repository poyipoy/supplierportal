<?php

namespace App\Http\Controllers\Accounting;

use App\Http\Controllers\Controller;
use App\Http\Requests\LocalInvoice\InvoiceFilterRequest;
use App\Models\LocalInvoice;
use App\Models\User;
use App\Services\LocalInvoice\InvoiceQuery;
use App\Support\Grid\GridResponse;
use App\Support\Grid\LocalInvoiceGridBuilder;
use App\Support\PortalPath;
use App\Support\PurchasingNavigation;
use Illuminate\Support\Facades\Gate;

class InvoiceController extends Controller
{
    public function dashboard(InvoiceQuery $query)
    {
        return view('accounting.dashboard', $query->dashboard());
    }

    public function index(InvoiceFilterRequest $request, LocalInvoiceGridBuilder $gridBuilder)
    {
        $filters = $request->validated();
        $physical = $request->routeIs('accounting.physical-verification');
        $payments = $request->routeIs('accounting.payment-schedule');
        $lockedStatus = $physical ? LocalInvoice::STATUS_WAITING_PHYSICAL_DOCUMENT : null;
        $title = $physical ? __('accounting.titles.physical') : ($payments ? __('accounting.titles.payments') : __('accounting.titles.register'));

        $dataUrl = match (true) {
            $physical => PortalPath::routePath('accounting.physical-verification.grid-data', [], $request),
            $payments => PortalPath::routePath('accounting.payment-schedule.grid-data', [], $request),
            default => PortalPath::routePath('accounting.invoices.grid-data', [], $request),
        };

        $gridData = $gridBuilder->ssrData(
            request: $request,
            profile: LocalInvoiceGridBuilder::PROFILE_ACCOUNTING,
            filters: $filters,
            dataUrl: $dataUrl,
            gridId: 'accountingInvoicesGrid',
            payments: $payments,
            includePaymentDate: $payments,
            lockedStatus: $lockedStatus,
        );

        return view('accounting.invoices.index', $gridData + [
            'suppliers' => User::localEligible()->with('supplier')->orderBy('name')->get(),
            'title' => $title,
            'payments' => $payments,
            'statusLocked' => $physical,
        ]);
    }

    public function gridData(InvoiceFilterRequest $request, LocalInvoiceGridBuilder $gridBuilder): GridResponse
    {
        return $gridBuilder->gridResponse(
            request: $request,
            profile: LocalInvoiceGridBuilder::PROFILE_ACCOUNTING,
            filters: $request->validated(),
        );
    }

    public function physicalVerificationGridData(InvoiceFilterRequest $request, LocalInvoiceGridBuilder $gridBuilder): GridResponse
    {
        return $gridBuilder->gridResponse(
            request: $request,
            profile: LocalInvoiceGridBuilder::PROFILE_ACCOUNTING,
            filters: $request->validated(),
            lockedStatus: LocalInvoice::STATUS_WAITING_PHYSICAL_DOCUMENT,
        );
    }

    public function paymentScheduleGridData(InvoiceFilterRequest $request, LocalInvoiceGridBuilder $gridBuilder): GridResponse
    {
        return $gridBuilder->gridResponse(
            request: $request,
            profile: LocalInvoiceGridBuilder::PROFILE_ACCOUNTING,
            filters: $request->validated(),
            payments: true,
            includePaymentDate: true,
        );
    }

    public function show(LocalInvoice $invoice)
    {
        Gate::authorize('view', $invoice);
        $invoice->load(['supplier.supplier', 'receipt', 'revisions.documents', 'statusHistories.actor', 'physicalVerifications.actor']);
        $workflowActions = [];

        $recordNav = PurchasingNavigation::recordWindowNavigation('accounting.invoices.index', 'accounting.invoices.show', $invoice->getRouteKey());

        return view('accounting.invoices.show', compact('invoice', 'workflowActions', 'recordNav'));
    }
}
