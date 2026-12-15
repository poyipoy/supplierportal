<?php

namespace App\Http\Controllers\Purchasing;

use App\Http\Controllers\Controller;
use App\Models\LocalInvoice;
use App\Models\SupplierChangeRequest;
use App\Models\User;
use App\Services\VendorMaster\VendorChangeRequestService;
use App\Support\Grid\GridResponse;
use App\Support\Grid\PurchasingLocalVendorGridBuilder;
use App\Support\Grid\VendorChangeRequestGridBuilder;
use App\Support\PurchasingNavigation;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

class PurchasingLocalVendorController extends Controller
{
    public function index(Request $request, PurchasingLocalVendorGridBuilder $gridBuilder, VendorChangeRequestGridBuilder $changeRequests)
    {
        $ssr = $gridBuilder->ssrPayload($request);
        $crSsr = $changeRequests->ssrPayload($request, 'purchasing.local_vendor_change_requests');
        PurchasingNavigation::rememberRowWindow('purchasing.local-vendors.index', $ssr['gridInitialRows'] ?? []);

        return view('purchasing.local-vendors.index', array_merge($ssr, $crSsr));
    }

    public function gridData(Request $request, PurchasingLocalVendorGridBuilder $gridBuilder): GridResponse
    {
        $response = $gridBuilder->gridResponse($request);
        PurchasingNavigation::rememberRowWindow('purchasing.local-vendors.index', $response->rows);

        return $response;
    }

    public function changeRequestsGridData(Request $request, VendorChangeRequestGridBuilder $changeRequests): GridResponse
    {
        return $changeRequests->gridResponse(
            request: $request,
            vendorShowRoute: 'purchasing.local-vendors.show',
            approveRoute: 'purchasing.local-vendors.change-requests.approve',
            rejectRoute: 'purchasing.local-vendors.change-requests.reject',
        );
    }

    public function show(User $vendor)
    {
        abort_unless($vendor->isLocalEligible(), 404);

        $vendor->load(['supplier.bankAccounts', 'supplier.masterDocuments', 'supplier.changeRequests.requester']);

        return view('purchasing.local-vendors.show', [
            'vendor' => $vendor,
            'recordNav' => PurchasingNavigation::recordWindowNavigation('purchasing.local-vendors.index', 'purchasing.local-vendors.show', $vendor->getRouteKey()),
        ]);
    }

    public function approveChange(SupplierChangeRequest $request, Request $req, VendorChangeRequestService $service)
    {
        $validated = $req->validate([
            'notes' => 'nullable|string|max:1000',
            'bank_confirmation_document_id' => 'nullable|integer',
        ]);
        $service->approve($request, $req->user(), $validated['notes'] ?? null, $validated['bank_confirmation_document_id'] ?? null);

        $message = __('local_procurement.vendor_ui.purchasing_approved');
        if ($req->expectsJson()) {
            return response()->json(['ok' => true, 'message' => $message]);
        }

        return back()->with('success', $message);
    }

    public function rejectChange(SupplierChangeRequest $request, Request $req, VendorChangeRequestService $service)
    {
        $req->validate(['notes' => 'required|string|max:1000']);
        $service->reject($request, $req->user(), $req->input('notes'));

        $message = __('local_procurement.vendor_ui.purchasing_rejected');
        if ($req->expectsJson()) {
            return response()->json(['ok' => true, 'message' => $message]);
        }

        return back()->with('success', $message);
    }

    /**
     * Purchasing Read-Only Verification View.
     */
    public function showInvoice(LocalInvoice $invoice)
    {
        Gate::authorize('view', $invoice);

        $invoice->load([
            'supplier.supplier',
            'receipt',
            'revisions.documents',
            'statusHistories.actor',
            'physicalVerifications.actor',
            'currentVerification.verifier',
        ]);

        return view('purchasing.local-vendors.invoice-show', [
            'invoice' => $invoice,
            'verification' => $invoice->currentVerification?->revision_number === $invoice->revision_number ? $invoice->currentVerification : null,
            'readOnly' => true,
        ]);
    }
}
