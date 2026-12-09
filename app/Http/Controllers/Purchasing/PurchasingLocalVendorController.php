<?php

namespace App\Http\Controllers\Purchasing;

use App\Http\Controllers\Controller;
use App\Models\LocalInvoice;
use App\Models\SupplierChangeRequest;
use App\Models\SupplierMasterDocument;
use App\Models\User;
use App\Services\VendorMaster\VendorChangeRequestService;
use App\Support\Grid\GridResponse;
use App\Support\Grid\PurchasingLocalVendorGridBuilder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

class PurchasingLocalVendorController extends Controller
{
    public function index(Request $request, PurchasingLocalVendorGridBuilder $gridBuilder)
    {
        $ssr = $gridBuilder->ssrPayload($request);

        $pendingRequests = SupplierChangeRequest::where('status', SupplierChangeRequest::STATUS_PENDING)
            ->excludingContact()
            ->whereHas('supplier', fn ($q) => $q->localEligible())
            ->with(['supplier.supplier', 'requester'])
            ->latest('id')
            ->get();
        $pendingRequests->load(['supplier.supplier.masterDocuments' => fn ($query) => $query
            ->where('document_type', SupplierMasterDocument::TYPE_SURAT_PERNYATAAN_REKENING)
            ->select(['id', 'supplier_id', 'document_type', 'original_filename'])]);

        return view('purchasing.local-vendors.index', array_merge($ssr, compact('pendingRequests')));
    }

    public function gridData(Request $request, PurchasingLocalVendorGridBuilder $gridBuilder): GridResponse
    {
        return $gridBuilder->gridResponse($request);
    }

    public function show(User $vendor)
    {
        abort_unless($vendor->isLocalEligible(), 404);

        $vendor->load(['supplier.bankAccounts', 'supplier.masterDocuments', 'supplier.changeRequests']);

        return view('purchasing.local-vendors.show', compact('vendor'));
    }

    public function approveChange(SupplierChangeRequest $request, Request $req, VendorChangeRequestService $service)
    {
        $validated = $req->validate([
            'notes' => 'nullable|string|max:1000',
            'bank_confirmation_document_id' => 'nullable|integer',
        ]);
        $service->approve($request, $req->user(), $validated['notes'] ?? null, $validated['bank_confirmation_document_id'] ?? null);

        return back()->with('success', __('local_procurement.vendor_ui.purchasing_approved'));
    }

    public function rejectChange(SupplierChangeRequest $request, Request $req, VendorChangeRequestService $service)
    {
        $req->validate(['notes' => 'required|string|max:1000']);
        $service->reject($request, $req->user(), $req->input('notes'));

        return back()->with('success', __('local_procurement.vendor_ui.purchasing_rejected'));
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
