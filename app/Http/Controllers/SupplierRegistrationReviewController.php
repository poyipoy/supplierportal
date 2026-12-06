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
use App\Support\ServerTabsResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

class SupplierRegistrationReviewController extends Controller
{
    public function __construct(
        protected SupplierRegistrationService $registrationService,
    ) {}

    /**
     * Display a listing of supplier registration attempts.
     */
    public function index(Request $request)
    {
        $statusFilter = strtoupper((string) $request->input('status', 'ALL'));

        // Standard server-side pagination for requests (Server-tabs and initial load)
        $query = SupplierRegistrationAttempt::query()
            ->with(['user.supplier', 'reviewer', 'user.registrationAccesses'])
            ->orderByDesc('submitted_at');

        if ($statusFilter !== 'ALL' && in_array($statusFilter, [
            SupplierRegistrationAttempt::STATUS_PENDING,
            SupplierRegistrationAttempt::STATUS_REVISION,
            SupplierRegistrationAttempt::STATUS_APPROVED,
            SupplierRegistrationAttempt::STATUS_REJECTED,
        ], true)) {
            $query->where('status', $statusFilter);
        }

        if ($search = trim((string) $request->input('search'))) {
            $query->where(function ($q) use ($search) {
                $q->whereHas('user.supplier', function ($sq) use ($search) {
                    $sq->where('company_name', 'like', "%{$search}%")
                        ->orWhere('nib', 'like', "%{$search}%")
                        ->orWhere('npwp', 'like', "%{$search}%")
                        ->orWhere('pic_name', 'like', "%{$search}%");
                })->orWhereHas('user.registrationAccesses', function ($aq) use ($search) {
                    $aq->where('registration_reference', 'like', "%{$search}%");
                });
            });
        }

        $attempts = $query->paginate(15)->withQueryString();

        $counts = [
            'ALL' => SupplierRegistrationAttempt::count(),
            'PENDING' => SupplierRegistrationAttempt::where('status', SupplierRegistrationAttempt::STATUS_PENDING)->count(),
            'REVISION' => SupplierRegistrationAttempt::where('status', SupplierRegistrationAttempt::STATUS_REVISION)->count(),
            'APPROVED' => SupplierRegistrationAttempt::where('status', SupplierRegistrationAttempt::STATUS_APPROVED)->count(),
            'REJECTED' => SupplierRegistrationAttempt::where('status', SupplierRegistrationAttempt::STATUS_REJECTED)->count(),
        ];

        $viewData = [
            'attempts' => $attempts,
            'statusFilter' => $statusFilter,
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
     * Securely download registration document for reviewer.
     */
    public function downloadDocument(SupplierRegistrationAttempt $attempt, SupplierMasterDocument $document)
    {
        if ((int) $document->supplier_id !== (int) $attempt->user_id) {
            abort(403, __('local_procurement.registration.document_unauthorized'));
        }

        if (! Storage::disk('private')->exists($document->file_path)) {
            abort(404, __('local_procurement.registration.document_missing'));
        }

        $snapshotIds = collect($attempt->submission_snapshot['documents'] ?? [])->pluck('document_id')->map(fn ($id) => (int) $id);
        abort_unless($snapshotIds->contains((int) $document->id), 403, __('local_procurement.registration.document_unauthorized'));
        app(FileAccessGuard::class)->assertReadable($document);

        return Storage::disk('private')->download(
            $document->file_path,
            $document->original_filename,
            [
                'X-Content-Type-Options' => 'nosniff',
                'Cache-Control' => 'no-store, private',
                'Pragma' => 'no-cache',
            ]
        );
    }
}
