<?php

namespace App\Http\Controllers;

use App\Exceptions\BusinessRuleViolation;
use App\Http\Requests\Scorecard\ReviewImportLegalDocumentRequest;
use App\Http\Requests\Scorecard\StoreImportLegalDocumentRequest;
use App\Models\SupplierImportLegalDocument;
use App\Models\User;
use App\Services\VendorMaster\ImportSupplierLegalDocumentService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
use Illuminate\Validation\ValidationException;

class ImportSupplierLegalDocumentController extends Controller
{
    public function __construct(
        private readonly ImportSupplierLegalDocumentService $service,
    ) {}

    public function storeBySupplier(StoreImportLegalDocumentRequest $request): JsonResponse|RedirectResponse
    {
        /** @var User $supplier */
        $supplier = $request->user();
        Gate::authorize('uploadForSupplier', [SupplierImportLegalDocument::class, $supplier]);

        try {
            $this->service->upload($supplier, $supplier, $request->validated(), $request->file('file'));
        } catch (BusinessRuleViolation $exception) {
            if ($request->expectsJson()) {
                throw ValidationException::withMessages(['file' => $exception->getMessage()]);
            }

            return back()->withInput()->with('error', $exception->getMessage());
        }

        $redirect = $request->input('return_to') === 'scorecard' && Route::has('supplier.scorecard.show')
            ? route('supplier.scorecard.show', ['tab' => 'kpi-legality'])
            : route('supplier.company-profile.show');

        return $this->respond($request, $redirect, __('scorecard.legal.feedback.uploaded_pending'));
    }

    public function storeByInternal(StoreImportLegalDocumentRequest $request, User $vendor): JsonResponse|RedirectResponse
    {
        abort_unless($vendor->isImportEligible(), 404);
        Gate::authorize('uploadForSupplier', [SupplierImportLegalDocument::class, $vendor]);

        try {
            $this->service->upload($vendor, $request->user(), $request->validated(), $request->file('file'));
        } catch (BusinessRuleViolation $exception) {
            if ($request->expectsJson()) {
                throw ValidationException::withMessages(['file' => $exception->getMessage()]);
            }

            return back()->withInput()->with('error', $exception->getMessage());
        }

        $redirect = $this->internalRedirectUrl($request, $vendor);

        return $this->respond($request, $redirect, __('scorecard.legal.feedback.uploaded_verified'));
    }

    public function review(ReviewImportLegalDocumentRequest $request, SupplierImportLegalDocument $legalDocument): JsonResponse|RedirectResponse
    {
        Gate::authorize('review', $legalDocument);

        $validated = $request->validated();
        $decision = (string) $validated['decision'];

        try {
            $updated = $this->service->review($legalDocument, $request->user(), $decision, $validated['review_notes'] ?? null);
        } catch (BusinessRuleViolation $exception) {
            if ($request->expectsJson()) {
                throw ValidationException::withMessages(['review_notes' => $exception->getMessage()]);
            }

            return back()->withInput()->with('error', $exception->getMessage());
        }

        $message = $decision === 'approve'
            ? __('scorecard.legal.feedback.approved')
            : __('scorecard.legal.feedback.rejected');

        $redirect = $this->internalRedirectUrl($request, $updated->supplier);

        return $this->respond($request, $redirect, $message);
    }

    private function internalRedirectUrl(Request $request, User $vendor): string
    {
        if ($request->user()->isAdmin()) {
            return Route::has('admin.supplier-scorecards.show')
                ? route('admin.supplier-scorecards.show', ['vendor' => $vendor, 'tab' => 'kpi-legality'])
                : route('admin.dashboard');
        }

        if ($request->input('return_to') === 'scorecard' && Route::has('purchasing.supplier-scorecards.show')) {
            return route('purchasing.supplier-scorecards.show', ['vendor' => $vendor, 'tab' => 'kpi-legality']);
        }

        return route('purchasing.import-suppliers.show', $vendor);
    }

    private function respond(Request $request, string $redirectUrl, string $message): JsonResponse|RedirectResponse
    {
        if ($request->expectsJson()) {
            $request->session()->flash('success', $message);

            return response()->json(['redirect' => $redirectUrl]);
        }

        return redirect()->to($redirectUrl)->with('success', $message);
    }
}
