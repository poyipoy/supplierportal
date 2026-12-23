<?php

namespace App\Http\Controllers;

use App\Http\Requests\SupplierRegistration\ApproveRegistrationRequest;
use App\Http\Requests\SupplierRegistration\RejectRegistrationRequest;
use App\Http\Requests\SupplierRegistration\RevisionRequest;
use App\Models\Supplier;
use App\Models\SupplierBankAccount;
use App\Models\SupplierMasterDocument;
use App\Models\SupplierRegistrationAttempt;
use App\Models\SupplierRegistrationAudit;
use App\Services\FileSecurity\FileAccessGuard;
use App\Services\SupplierRegistrationService;
use App\Support\Grid\GridResponse;
use App\Support\Grid\SupplierRegistrationGridBuilder;
use App\Support\PurchasingNavigation;
use App\Support\Security\InlinePreviewResponse;
use App\Support\ServerTabsResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class SupplierRegistrationReviewController extends Controller
{
    public function __construct(
        protected SupplierRegistrationService $registrationService,
    ) {}

    /**
     * Display a listing of supplier registration attempts.
     */
    public function index(Request $request, SupplierRegistrationGridBuilder $grid)
    {
        $validated = $request->validate([
            'status' => ['nullable', 'string', Rule::in([
                'ALL',
                'all',
                ...SupplierRegistrationGridBuilder::ALLOWED_STATUSES,
                ...array_map('strtolower', SupplierRegistrationGridBuilder::ALLOWED_STATUSES),
            ])],
            'search' => ['nullable', 'string', 'max:120'],
            'q' => ['nullable', 'string', 'max:120'],
        ]);
        $statusFilter = strtoupper((string) ($validated['status'] ?? 'ALL'));
        $initialSearch = trim((string) ($validated['search'] ?? $validated['q'] ?? ''));
        $ssr = $grid->ssrPayload($request, $statusFilter);
        PurchasingNavigation::rememberRowWindow('supplier-registrations.index', $ssr['gridInitialRows'] ?? []);

        $counts = [
            'ALL' => SupplierRegistrationAttempt::count(),
            'PENDING' => SupplierRegistrationAttempt::where('status', SupplierRegistrationAttempt::STATUS_PENDING)->count(),
            'REVISION' => SupplierRegistrationAttempt::where('status', SupplierRegistrationAttempt::STATUS_REVISION)->count(),
            'APPROVED' => SupplierRegistrationAttempt::where('status', SupplierRegistrationAttempt::STATUS_APPROVED)->count(),
            'REJECTED' => SupplierRegistrationAttempt::where('status', SupplierRegistrationAttempt::STATUS_REJECTED)->count(),
        ];

        $viewData = [
            ...$ssr,
            'statusFilter' => $statusFilter,
            'initialSearch' => $initialSearch,
            'counts' => $counts,
        ];

        // Tab/pencarian/paginasi tanpa reload: tabel + nav (href membawa pencarian, hitungan segar) dirender ulang server.
        if (ServerTabsResponse::wants($request)) {
            return ServerTabsResponse::make(
                view('supplier-registrations._attempts_content', $viewData)->render(),
                $statusFilter,
                $request,
                ['nav' => view('supplier-registrations._status_nav', $viewData)->render()],
            );
        }

        return view('supplier-registrations.index', $viewData);
    }

    public function gridData(Request $request, SupplierRegistrationGridBuilder $grid): GridResponse
    {
        $request->validate([
            'status' => ['nullable', 'string', Rule::in([
                'ALL',
                'all',
                ...SupplierRegistrationGridBuilder::ALLOWED_STATUSES,
                ...array_map('strtolower', SupplierRegistrationGridBuilder::ALLOWED_STATUSES),
            ])],
            'search' => ['nullable', 'string', 'max:120'],
            'q' => ['nullable', 'string', 'max:120'],
        ]);

        $response = $grid->gridResponse($request);
        PurchasingNavigation::rememberRowWindow('supplier-registrations.index', $response->rows);

        return $response;
    }

    /**
     * Display the registration attempt details for review.
     */
    public function show(SupplierRegistrationAttempt $attempt)
    {
        $attempt->load([
            'user.supplier',
            'user.supplierBankAccounts',
            'user.supplierMasterDocuments',
            'user.supplierScopes',
            'audits' => fn ($q) => $q->orderByDesc('created_at'),
            'reviewer',
        ]);

        $history = SupplierRegistrationAttempt::query()
            ->with('reviewer')
            ->where('user_id', $attempt->user_id)
            ->orderByDesc('attempt_number')
            ->get();

        $activeAccess = $attempt->user->registrationAccesses()
            ->whereNull('revoked_at')
            ->latest()
            ->first();

        return view('supplier-registrations.show', [
            'attempt' => $attempt,
            'user' => $attempt->user,
            'supplier' => $attempt->user->supplier,
            'bankAccount' => $attempt->user->supplierBankAccounts->last(),
            'documents' => $attempt->user->supplierMasterDocuments->keyBy('document_type'),
            'history' => $history,
            'audits' => $attempt->audits,
            'activeAccess' => $activeAccess,
            'recordNav' => PurchasingNavigation::recordWindowNavigation('supplier-registrations.index', 'supplier-registrations.show', $attempt->getRouteKey()),
        ]);
    }

    /**
     * Request revision on the registration attempt.
     */
    public function requestRevision(RevisionRequest $request, SupplierRegistrationAttempt $attempt)
    {
        try {
            $this->registrationService->requestRevision(
                attempt: $attempt,
                reviewer: $request->user(),
                reason: $request->validated('reason'),
            );

            return redirect()->route('supplier-registrations.show', $attempt->hash)
                ->with('success', __('local_procurement.registration.revision_requested'));
        } catch (\DomainException $e) {
            return back()->with('error', $e->getMessage());
        } catch (\Throwable $e) {
            report($e);

            return back()->with('error', __('local_procurement.registration.unexpected'));
        }
    }

    /**
     * Reject the registration attempt.
     */
    public function reject(RejectRegistrationRequest $request, SupplierRegistrationAttempt $attempt)
    {
        try {
            $this->registrationService->rejectRegistration(
                attempt: $attempt,
                reviewer: $request->user(),
                reason: $request->validated('reason'),
            );

            return redirect()->route('supplier-registrations.show', $attempt->hash)
                ->with('success', __('local_procurement.registration.rejected_feedback'));
        } catch (\DomainException $e) {
            return back()->with('error', $e->getMessage());
        } catch (\Throwable $e) {
            report($e);

            return back()->with('error', __('local_procurement.registration.unexpected'));
        }
    }

    /**
     * Atomically approve the registration attempt and assign scope.
     */
    public function approve(ApproveRegistrationRequest $request, SupplierRegistrationAttempt $attempt)
    {
        try {
            $this->registrationService->approveRegistration(
                attempt: $attempt,
                reviewer: $request->user(),
                scopes: [Supplier::SCOPE_LOCAL],
                vendorCategory: $request->validated('vendor_category'),
                notes: $request->validated('notes'),
                confirmBankDeclaration: $request->boolean('confirm_bank_declaration'),
            );

            $redirect = redirect()->route('supplier-registrations.show', $attempt->hash)
                ->with('success', __('local_procurement.registration.approved_feedback'));

            // Report what the service actually decided, not a re-derivation of it.
            $bankVerified = SupplierRegistrationAudit::query()
                ->where('attempt_id', $attempt->id)->where('event', 'bank_account_verified')->exists();

            if (! $bankVerified && $attempt->user->supplierBankAccounts()->where('status', SupplierBankAccount::STATUS_PENDING)->exists()) {
                $redirect->with('warning', __('local_procurement.registration.approved_bank_pending'));
            }

            return $redirect;
        } catch (ValidationException $e) {
            return back()->withErrors($e->errors());
        } catch (\DomainException $e) {
            return back()->with('error', $e->getMessage());
        } catch (\Throwable $e) {
            report($e);

            return back()->with('error', __('local_procurement.registration.unexpected'));
        }
    }

    /**
     * Securely view or download registration document for reviewer.
     */
    public function downloadDocument(Request $request, SupplierRegistrationAttempt $attempt, SupplierMasterDocument $document)
    {
        if ((int) $document->supplier_id !== (int) $attempt->user_id) {
            abort(403, __('local_procurement.registration.document_unauthorized'));
        }

        $disk = Storage::disk('private');
        if (! $disk->exists($document->file_path)) {
            abort(404, __('local_procurement.registration.document_missing'));
        }

        $snapshotIds = collect($attempt->submission_snapshot['documents'] ?? [])->pluck('document_id')->map(fn ($id) => (int) $id);
        abort_unless($snapshotIds->contains((int) $document->id), 403, __('local_procurement.registration.document_unauthorized'));
        app(FileAccessGuard::class)->assertReadable($document);

        $mimeType = $disk->mimeType($document->file_path) ?: $document->mime_type;

        return InlinePreviewResponse::diskResponse(
            $disk,
            $document->file_path,
            $document->original_filename,
            $mimeType,
            $request->boolean('inline')
        );
    }
}
