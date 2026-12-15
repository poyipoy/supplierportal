<?php

namespace App\Http\Controllers\Finance;

use App\Http\Controllers\Controller;
use App\Http\Requests\VendorMaster\UpdateSupplierPaymentTermRequest;
use App\Models\LocalInvoice;
use App\Models\SupplierChangeRequest;
use App\Models\User;
use App\Services\VendorMaster\VendorChangeRequestService;
use App\Services\VendorMaster\VendorMasterService;
use App\Support\Grid\FinanceVendorGridBuilder;
use App\Support\Grid\GridResponse;
use App\Support\Grid\VendorChangeRequestGridBuilder;
use App\Support\PurchasingNavigation;
use Illuminate\Http\Request;

class FinanceVendorController extends Controller
{
    public function index(Request $request, FinanceVendorGridBuilder $grid, VendorChangeRequestGridBuilder $changeRequests)
    {
        $ssr = $grid->ssrPayload($request);
        $crSsr = $changeRequests->ssrPayload($request, 'finance.vendor_change_requests');
        PurchasingNavigation::rememberRowWindow('finance.vendor-master.index', $ssr['gridInitialRows'] ?? []);

        return view('finance.vendors.index', [
            ...$ssr,
            ...$crSsr,
        ]);
    }

    public function gridData(Request $request, FinanceVendorGridBuilder $grid): GridResponse
    {
        $response = $grid->gridResponse($request);
        PurchasingNavigation::rememberRowWindow('finance.vendor-master.index', $response->rows);

        return $response;
    }

    public function changeRequestsGridData(Request $request, VendorChangeRequestGridBuilder $changeRequests): GridResponse
    {
        return $changeRequests->gridResponse(
            request: $request,
            vendorShowRoute: 'finance.vendor-master.show',
            approveRoute: 'finance.vendor-change-requests.approve',
            rejectRoute: 'finance.vendor-change-requests.reject',
        );
    }

    public function show(User $vendor)
    {
        abort_unless($vendor->isLocalEligible(), 404);

        $vendor->load(['supplier.bankAccounts', 'supplier.masterDocuments', 'supplier.changeRequests.requester']);

        return view('finance.vendors.show', [
            'vendor' => $vendor,
            'recordNav' => PurchasingNavigation::recordWindowNavigation('finance.vendor-master.index', 'finance.vendor-master.show', $vendor->getRouteKey()),
        ]);
    }

    public function editPaymentTerm(User $vendor)
    {
        abort_unless($vendor->isLocalEligible() && $vendor->supplier, 404);
        $this->authorize('updatePaymentTerm', $vendor->supplier);

        // Invoice yang belum diterima kasir akan memakai term baru saat diterima.
        $affectedInvoices = LocalInvoice::where('supplier_id', $vendor->id)
            ->whereIn('status', [LocalInvoice::STATUS_WAITING_PHYSICAL_DOCUMENT, LocalInvoice::STATUS_NEED_REVISION])
            ->count();

        return view('finance.vendors.payment-term', [
            'vendor' => $vendor,
            'supplier' => $vendor->supplier,
            'affectedInvoices' => $affectedInvoices,
        ]);
    }

    public function updatePaymentTerm(UpdateSupplierPaymentTermRequest $request, User $vendor, VendorMasterService $service)
    {
        $data = $request->validated();
        $service->updatePaymentTerm($vendor, (int) $data['payment_term_days'], $data['reason'], $request->user());

        return redirect()->route('finance.vendor-master.show', $vendor)
            ->with('success', __('local_procurement.payment_term.updated', ['days' => (int) $data['payment_term_days']]));
    }

    public function approveChange(SupplierChangeRequest $request, Request $req, VendorChangeRequestService $service)
    {
        $validated = $req->validate([
            'notes' => 'nullable|string|max:1000',
            'bank_confirmation_document_id' => 'nullable|integer',
        ]);
        $service->approve($request, $req->user(), $validated['notes'] ?? null, $validated['bank_confirmation_document_id'] ?? null);

        $message = __('finance.feedback.vendor_approved');
        if ($req->expectsJson()) {
            return response()->json(['ok' => true, 'message' => $message]);
        }

        return back()->with('success', $message);
    }

    public function rejectChange(SupplierChangeRequest $request, Request $req, VendorChangeRequestService $service)
    {
        $req->validate(['notes' => 'required|string|max:1000']);
        $service->reject($request, $req->user(), $req->input('notes'));

        $message = __('finance.feedback.vendor_rejected');
        if ($req->expectsJson()) {
            return response()->json(['ok' => true, 'message' => $message]);
        }

        return back()->with('success', $message);
    }
}
