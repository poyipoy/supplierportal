<?php

namespace App\Http\Controllers\Ga;

use App\Enums\GaClaimStatus;
use App\Http\Controllers\Controller;
use App\Http\Requests\Ga\ResubmitGaClaimRequest;
use App\Http\Requests\Ga\StoreGaClaimRequest;
use App\Models\Employee;
use App\Models\FormDraft;
use App\Models\FormDraftDocument;
use App\Models\GaClaim;
use App\Models\PaymentVoucher;
use App\Services\Drafts\FormDraftService;
use App\Services\FileSecurity\FileAccessGuard;
use App\Services\Ga\DeptHeadApprovalPolicyService;
use App\Services\Ga\GaClaimService;
use App\Services\Ga\GaRelationSuggestions;
use App\Services\Payment\VoucherPdfRenderer;
use App\Support\BusinessTime;
use App\Support\Grid\GridFilterCriterion;
use App\Support\Grid\GridResponse;
use App\Support\Grid\SelfServiceClaimGridBuilder;
use App\Support\PurchasingNavigation;
use App\Support\Security\InlinePreviewResponse;
use Illuminate\Contracts\View\View;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\Response;

class SelfServiceClaimController extends Controller
{
    private function routePrefix(Request $request): string
    {
        return $request->user()?->isQc() ? 'qc.claims' : 'employee.claims';
    }

    public function index(Request $request, SelfServiceClaimGridBuilder $grid): View
    {
        $user = $request->user();
        /** @var Employee|null $employee */
        $employee = Employee::with('activeBankAccounts')->where('user_id', $user->id)->first();

        $filters = $request->validate([
            'q' => ['nullable', 'string', 'max:120'],
            'search' => ['nullable', 'string', 'max:120'],
            'status' => ['nullable', Rule::in(GaClaimStatus::values())],
            'claim_type' => ['nullable', Rule::in(GaClaim::CLAIM_TYPES)],
        ]);

        $routePrefix = $this->routePrefix($request);
        $ssr = $grid->ssrPayload($request, $user, $employee, $routePrefix, $filters);
        $drafts = FormDraft::where('user_id', $user->id)->where('form_key', FormDraft::FORM_GA_CLAIM)->latest('updated_at')->limit(50)->get();

        $initialSearch = trim((string) ($filters['q'] ?? $filters['search'] ?? ''));
        $initialFilters = [];
        if (! empty($filters['status'])) {
            $initialFilters['status'] = ['op' => GridFilterCriterion::OP_EQ, 'val' => (string) $filters['status']];
        }
        if (! empty($filters['claim_type'])) {
            $initialFilters['claim_type'] = ['op' => GridFilterCriterion::OP_EQ, 'val' => (string) $filters['claim_type']];
        }

        return view('employee.claims.index', [
            ...$ssr,
            'drafts' => $drafts,
            'employee' => $employee,
            'routePrefix' => $routePrefix,
            'initialSearch' => $initialSearch,
            'initialFilters' => $initialFilters,
        ]);
    }

    public function gridData(Request $request, SelfServiceClaimGridBuilder $grid): GridResponse
    {
        $user = $request->user();
        /** @var Employee|null $employee */
        $employee = Employee::query()->where('user_id', $user->id)->first();

        $filters = $request->validate([
            'q' => ['nullable', 'string', 'max:120'],
            'status' => ['nullable', Rule::in(GaClaimStatus::values())],
            'claim_type' => ['nullable', Rule::in(GaClaim::CLAIM_TYPES)],
        ]);

        return $grid->gridResponse($request, $user, $employee, $this->routePrefix($request), $filters);
    }

    public function create(Request $request, ?FormDraft $draft = null): View
    {
        $user = $request->user();
        /** @var Employee|null $employee */
        $employee = Employee::with(['activeBankAccounts', 'departmentRef.head.user'])->where('user_id', $user->id)->first();
        $prefix = $this->routePrefix($request);
        $department = $employee?->departmentRef;
        $deptHeadValid = $department !== null && $department->is_active && $department->hasValidHead();
        $deptHeadPolicy = app(DeptHeadApprovalPolicyService::class);
        $deptHeadRequiredTypes = array_values(array_filter(
            GaClaim::CLAIM_TYPES,
            static fn (string $type): bool => $deptHeadPolicy->requiresFor($type, $department, null)
        ));
        $deptHeadInfo = [
            'has_department' => $department !== null && $department->is_active,
            'department_name' => $department?->name ?? $employee?->department,
            'has_head' => $department?->head_employee_id !== null,
            'is_valid' => $deptHeadValid,
            'head_name' => $deptHeadValid ? ($department->head?->name ?? $department->head?->user?->name) : null,
            'is_self_head' => $deptHeadValid && $employee !== null && (int) $department->head_employee_id === (int) $employee->id,
            'required_types' => $deptHeadRequiredTypes,
        ];

        $openAdvances = $employee === null
            ? collect()
            : GaClaim::openAdvanceRequestsFor($employee->id)->latest('id')->get(['id', 'claim_number', 'status', 'amount']);

        return view('employee.claims.create', [
            'employee' => $employee,
            'activeBankAccounts' => $employee?->activeBankAccounts ?? collect(),
            'routePrefix' => $prefix,
            'claimTypes' => GaClaim::CLAIM_TYPES,
            'defaultDate' => BusinessTime::today()->toDateString(),
            'draft' => $draft?->load('documents'),
            'draftFiles' => $draft === null ? [] : $draft->documents->map(fn (FormDraftDocument $doc): array => [
                'id' => 'd:'.$doc->id,
                'name' => (string) $doc->original_filename,
                'size' => (int) $doc->file_size,
                'url' => route($prefix.'.drafts.documents.show', [$draft, $doc]),
            ])->values()->all(),
            'openAdvance' => $openAdvances->first(),
            'openAdvances' => $openAdvances,
            'deptHeadInfo' => $deptHeadInfo,
            'relationSearchUrl' => route($prefix.'.relations.search'),
        ]);
    }

    public function store(StoreGaClaimRequest $request, GaClaimService $service, FormDraftService $drafts): JsonResponse|RedirectResponse
    {
        $user = $request->user();
        $prefix = $this->routePrefix($request);
        $draft = $drafts->resolveOwned($user, $request->input('draft'), FormDraft::FORM_GA_CLAIM);
        $kept = (array) $request->input('kept_document_ids', []);

        if ($request->isDraftIntent()) {
            $saved = $drafts->save($user, FormDraft::FORM_GA_CLAIM, $request->validated(), $request->allFiles(), $kept, $draft);

            return $this->respond($request, route($prefix.'.drafts.edit', $saved), __('ga.drafts.saved'));
        }

        $claim = $service->submitClaim($user, $request->validated(), $request->allFiles(), draft: $draft, keptDraftDocumentIds: $kept);

        $voucherNumber = (string) ($claim->paymentVoucher?->voucher_number ?? '');
        if ($claim->isPendingDeptHead() && $voucherNumber !== '') {
            $message = $claim->dept_head_escalated
                ? __('ga.feedback.advance_submitted_escalated', ['number' => $claim->claim_number, 'voucher' => $voucherNumber])
                : __('ga.feedback.advance_submitted_pending_dept_head', ['number' => $claim->claim_number, 'voucher' => $voucherNumber]);
        } else {
            $message = __('ga.feedback.submitted', ['number' => $claim->claim_number]);
        }

        $otherOpenAdvances = GaClaim::openAdvanceRequestsFor((int) $claim->employee_id)
            ->whereKeyNot($claim->id)
            ->latest('id')
            ->pluck('claim_number');
        $warning = $otherOpenAdvances->isNotEmpty()
            ? __('ga.advance.open_post_submit_warning', [
                'count' => $otherOpenAdvances->count(),
                'numbers' => $otherOpenAdvances->implode(', '),
            ])
            : null;

        return $this->respond($request, route($prefix.'.show', $claim), $message, $warning);
    }

    public function editDraft(Request $request, FormDraft $draft): View
    {
        abort_unless($draft->form_key === FormDraft::FORM_GA_CLAIM && $request->user()->can('view', $draft), 404);

        return $this->create($request, $draft);
    }

    public function destroyDraft(Request $request, FormDraft $draft, FormDraftService $drafts): RedirectResponse
    {
        abort_unless($draft->form_key === FormDraft::FORM_GA_CLAIM && $request->user()->can('delete', $draft), 404);
        $drafts->discard($request->user(), $draft);

        return redirect()->route($this->routePrefix($request).'.index')->with('success', __('ga.drafts.discarded'));
    }

    public function showDraftDocument(Request $request, FormDraft $draft, FormDraftDocument $draftDocument): Response
    {
        abort_unless($request->user()->can('view', $draft) && (int) $draftDocument->form_draft_id === (int) $draft->id, 404);
        app(FileAccessGuard::class)->assertReadable($draftDocument);

        return InlinePreviewResponse::diskResponse(
            Storage::disk('private'),
            $draftDocument->file_path,
            $draftDocument->original_filename ?: basename($draftDocument->file_path),
            $draftDocument->mime_type,
            $request->boolean('inline')
        );
    }

    /**
     * Relation suggestions from the current user's own submitted nominative records only.
     */
    public function relationSuggestions(Request $request): JsonResponse
    {
        $term = trim((string) $request->query('q', ''));
        if (mb_strlen($term) < 2) {
            return response()->json(['data' => []]);
        }

        return response()->json(['data' => app(GaRelationSuggestions::class)->forUser($request->user(), $term)]);
    }

    private function respond(Request $request, string $redirect, string $message, ?string $warning = null): JsonResponse|RedirectResponse
    {
        if ($request->expectsJson()) {
            $request->session()->flash('success', $message);
            if ($warning !== null) {
                $request->session()->flash('warning', $warning);
            }

            return response()->json(['redirect' => $redirect]);
        }

        $response = redirect($redirect)->with('success', $message);

        return $warning !== null ? $response->with('warning', $warning) : $response;
    }

    public function show(Request $request, GaClaim $claim): View
    {
        Gate::authorize('view', $claim);
        $claim->load([
            'employee.activeBankAccounts',
            'department.head.user',
            'bankAccount',
            'documents',
            'statusHistories.actor',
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

        $routePrefix = $this->routePrefix($request);

        return view('employee.claims.show', [
            'claim' => $claim,
            'routePrefix' => $routePrefix,
            'claimTypes' => GaClaim::CLAIM_TYPES,
            'recordNav' => PurchasingNavigation::recordWindowNavigation($routePrefix.'.index', $routePrefix.'.show', $claim->getRouteKey()),
        ]);
    }

    public function resubmit(ResubmitGaClaimRequest $request, GaClaim $claim, GaClaimService $service): JsonResponse|RedirectResponse
    {
        $data = $request->validated();

        $service->resubmitClaim($request->user(), $claim, $data, $request->allFiles());

        $prefix = $this->routePrefix($request);
        $message = __('ga.feedback.resubmitted', ['number' => $claim->claim_number]);
        $redirect = route($prefix.'.show', $claim);

        if ($request->expectsJson()) {
            $request->session()->flash('success', $message);

            return response()->json(['redirect' => $redirect]);
        }

        return redirect($redirect)->with('success', $message);
    }

    public function printVoucher(Request $request, GaClaim $claim): Response
    {
        Gate::authorize('view', $claim);
        $voucher = $claim->paymentVoucher()->first();
        abort_unless($voucher instanceof PaymentVoucher, 404);
        Gate::authorize('print', $voucher);

        return app(VoucherPdfRenderer::class)->render($voucher, $request);
    }
}
