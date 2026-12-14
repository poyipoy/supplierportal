<?php

namespace App\Http\Controllers\Concerns;

use App\Enums\GaClaimStatus;
use App\Exports\GaEntertainmentNominativeExport;
use App\Exports\PaymentVouchersExport;
use App\Http\Requests\Export\AdvancedExportRequest;
use App\Http\Requests\Export\Filters\PaymentVoucherExportFilters;
use App\Http\Requests\Ga\ResubmitGaClaimRequest;
use App\Http\Requests\Payment\StoreManualPaymentVoucherRequest;
use App\Http\Requests\Payment\VoidManualPaymentVoucherRequest;
use App\Models\Department;
use App\Models\Employee;
use App\Models\FormDraft;
use App\Models\FormDraftDocument;
use App\Models\GaClaim;
use App\Models\PaymentVoucher;
use App\Models\PaymentVoucherDocument;
use App\Services\Drafts\FormDraftService;
use App\Services\FileSecurity\FileAccessGuard;
use App\Services\Ga\GaClaimService;
use App\Services\Ga\GaRelationSuggestions;
use App\Services\Payment\ManualPaymentVoucherService;
use App\Services\Payment\VoucherPdfRenderer;
use App\Services\RegionalDisplayFormatter;
use App\Support\BusinessTime;
use App\Support\Export\ExportOptionsResolver;
use App\Support\ExportConfirmation;
use App\Support\ExportDispatcher;
use App\Support\Grid\GridResponse;
use App\Support\Grid\PaymentVoucherGridBuilder;
use App\Support\HashidCodec;
use App\Support\PortalPath;
use App\Support\PurchasingNavigation;
use App\Support\Security\InlinePreviewResponse;
use App\Support\ServerTabsResponse;
use Illuminate\Contracts\View\View;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;

trait HandlesManualPaymentVouchers
{
    abstract protected function routePrefix(): string;

    public function index(Request $request, PaymentVoucherGridBuilder $gridBuilder): View|JsonResponse
    {
        Gate::authorize('viewAny', PaymentVoucher::class);

        $tab = $request->query('tab') === 'claims' ? 'claims' : 'vouchers';
        // Server tabs swap only the tab nav and table region, so full-page-only data (drafts) is skipped for fragments.
        $wantsFragment = ServerTabsResponse::wants($request);
        $user = $request->user();
        $isFinanceOrAdmin = $user->isFinance() || $user->isAdmin();
        $canExportNominative = $isFinanceOrAdmin || $user->isPurchasing() || $user->isGa();
        $nominativeExportUrl = $isFinanceOrAdmin
            ? route('finance.ga-claims.nominative-export')
            : ($canExportNominative ? route($this->routePrefix().'.nominative-export') : null);

        $linkedEmployeeId = Employee::where('user_id', $user->id)->value('id');
        $claimsBaseQuery = GaClaim::query();
        $vouchersBaseQuery = PaymentVoucher::query();

        $voucherCount = (clone $vouchersBaseQuery)->count();
        $actionableClaimsCount = $isFinanceOrAdmin
            ? (clone $claimsBaseQuery)->whereIn('status', [GaClaim::STATUS_SUBMITTED, GaClaim::STATUS_BASIC_VERIFIED])->count()
            : (clone $claimsBaseQuery)
                ->where('status', GaClaim::STATUS_NEED_REVISION)
                ->where(function ($sub) use ($user, $linkedEmployeeId): void {
                    $sub->where('submitted_by', $user->id);
                    if ($linkedEmployeeId !== null) {
                        $sub->orWhere('employee_id', $linkedEmployeeId);
                    }
                })
                ->count();
        $totalClaimsCount = (clone $claimsBaseQuery)->count();
        // Owner-only drafts (decision K6/K11): never visible to other users.
        $drafts = $wantsFragment
            ? collect()
            : FormDraft::where('user_id', $user->id)->where('form_key', FormDraft::FORM_PAYMENT_VOUCHER)->latest('updated_at')->limit(50)->get();
        $filterDepartments = Department::query()->orderBy('name')->get(['id', 'name', 'is_active']);

        if ($tab === 'claims') {
            $selectedClaimDepartment = $this->resolveDepartmentFilterParam($request, 'department');

            $filters = $request->validate([
                'q' => ['nullable', 'string', 'max:120'],
                'status' => ['nullable', Rule::in(GaClaimStatus::values())],
                'claim_type' => ['nullable', Rule::in(GaClaim::CLAIM_TYPES)],
                'date_from' => ['nullable', 'date_format:Y-m-d'],
                'date_to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:date_from'],
            ]);

            $ssr = $gridBuilder->claimsSsr($request, $this->routePrefix(), $filters, $selectedClaimDepartment);

            return $this->renderPaymentVoucherIndex($request, array_merge($ssr, $this->gridFirstIndexState('claims', $filters, $selectedClaimDepartment), [
                'tab' => 'claims',
                'vouchers' => null,
                'filters' => $filters,
                'filterDepartments' => $filterDepartments,
                'selectedClaimDepartment' => $selectedClaimDepartment,
                'selectedPayeeDepartment' => null,
                'routePrefix' => $this->routePrefix(),
                'isFinanceOrAdmin' => $isFinanceOrAdmin,
                'canExportNominative' => $canExportNominative,
                'nominativeExportUrl' => $nominativeExportUrl,
                'voucherCount' => $voucherCount,
                'actionableClaimsCount' => $actionableClaimsCount,
                'totalClaimsCount' => $totalClaimsCount,
                'drafts' => $drafts,
                'claimTypes' => GaClaim::CLAIM_TYPES,
            ]));
        }

        $selectedPayeeDepartment = $this->resolveDepartmentFilterParam($request, 'payee_department');

        $filters = $request->validate([
            'q' => ['nullable', 'string', 'max:120'],
            'department' => ['nullable', Rule::in(PaymentVoucher::DEPARTMENTS)],
            'status' => ['nullable', Rule::in(PaymentVoucher::STATUSES)],
            'payee_type' => ['nullable', Rule::in(PaymentVoucher::PAYEE_TYPES)],
            'claim_type' => ['nullable', Rule::in(GaClaim::CLAIM_TYPES)],
            'date_from' => ['nullable', 'date_format:Y-m-d'],
            'date_to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:date_from'],
        ]);

        $ssr = $gridBuilder->vouchersSsr($request, $this->routePrefix(), $filters, $selectedPayeeDepartment);

        return $this->renderPaymentVoucherIndex($request, array_merge($ssr, $this->gridFirstIndexState('vouchers', $filters, $selectedPayeeDepartment), [
            'tab' => 'vouchers',
            'claims' => null,
            'filters' => $filters,
            'filterDepartments' => $filterDepartments,
            'selectedClaimDepartment' => null,
            'selectedPayeeDepartment' => $selectedPayeeDepartment,
            'routePrefix' => $this->routePrefix(),
            'isFinanceOrAdmin' => $isFinanceOrAdmin,
            'canExportNominative' => $canExportNominative,
            'nominativeExportUrl' => $nominativeExportUrl,
            'voucherCount' => $voucherCount,
            'actionableClaimsCount' => $actionableClaimsCount,
            'totalClaimsCount' => $totalClaimsCount,
            'drafts' => $drafts,
            'claimTypes' => GaClaim::CLAIM_TYPES,
        ]));
    }

    /**
     * Grid-first deep links: status (and the voucher department / claim type) land in their filter
     * cells; criteria without a column (payee source, department hash, date window) become scope chips.
     *
     * @param  array<string, mixed>  $filters  Validated index filters for the active tab.
     * @return array{initialFilters: array<string, array{op: string, val: string}>, initialSearch: string, scopeChips: list<array{name: string, value: string, label: string, valueLabel: string}>}
     */
    private function gridFirstIndexState(string $tab, array $filters, ?Department $department): array
    {
        $formatter = app(RegionalDisplayFormatter::class);
        $cells = $tab === 'claims'
            ? ['status' => 'status', 'claim_type' => 'claim_type']
            : ['status' => 'status', 'department' => 'source_department', 'claim_type' => 'claim_type'];
        $initialFilters = [];
        foreach ($cells as $param => $column) {
            if (! empty($filters[$param])) {
                $initialFilters[$column] = ['op' => 'eq', 'val' => (string) $filters[$param]];
            }
        }

        $scopeChips = [];
        if ($tab === 'vouchers' && ! empty($filters['payee_type'])) {
            $scopeChips[] = ['name' => 'payee_type', 'value' => (string) $filters['payee_type'], 'label' => __('payment_voucher.filters.payee_type'), 'valueLabel' => PaymentVoucher::payeeTypeLabel((string) $filters['payee_type'])];
        }
        if ($department instanceof Department) {
            $scopeChips[] = $tab === 'claims'
                ? ['name' => 'department', 'value' => (string) $department->hash, 'label' => __('departments.filters.department_label'), 'valueLabel' => (string) $department->name]
                : ['name' => 'payee_department', 'value' => (string) $department->hash, 'label' => __('departments.filters.payee_department_label'), 'valueLabel' => (string) $department->name];
        }
        foreach (['date_from', 'date_to'] as $key) {
            if (! empty($filters[$key])) {
                $date = BusinessTime::parseDate((string) $filters[$key]);
                $scopeChips[] = [
                    'name' => $key,
                    'value' => $date->toDateString(),
                    'label' => __('payment_voucher.filters.'.($tab === 'claims' ? 'claim_' : 'voucher_').$key),
                    'valueLabel' => (string) $formatter->date($date),
                ];
            }
        }

        return [
            'initialFilters' => $initialFilters,
            'initialSearch' => trim((string) ($filters['q'] ?? '')),
            'scopeChips' => $scopeChips,
        ];
    }

    public function gridData(Request $request, PaymentVoucherGridBuilder $gridBuilder): GridResponse
    {
        Gate::authorize('viewAny', PaymentVoucher::class);

        return $gridBuilder->gridResponse($request, $this->routePrefix());
    }

    /**
     * Full page, or (AdasiServerTabs request) the swapped table region plus the re-rendered tab nav so counts stay fresh.
     *
     * @param  array<string, mixed>  $viewData
     */
    private function renderPaymentVoucherIndex(Request $request, array $viewData): View|JsonResponse
    {
        if (ServerTabsResponse::wants($request)) {
            return ServerTabsResponse::make(
                view('payment-vouchers._content', $viewData)->render(),
                $viewData['tab'],
                $request,
                ['nav' => view('payment-vouchers._tabs', $viewData)->render()],
            )->header('Cache-Control', 'private, no-store');
        }

        return view('payment-vouchers.index', $viewData);
    }

    private function resolveDepartmentFilterParam(Request $request, string $paramName): ?Department
    {
        if (! $request->filled($paramName)) {
            return null;
        }

        $rawValue = $request->query($paramName);
        abort_unless(is_string($rawValue), 404);

        $decodedId = HashidCodec::decode(trim($rawValue));
        abort_if($decodedId === null, 404);

        $department = Department::query()->find($decodedId);
        abort_unless($department instanceof Department, 404);

        return $department;
    }

    public function editDraft(Request $request, FormDraft $draft, ManualPaymentVoucherService $service): View
    {
        Gate::authorize('create', PaymentVoucher::class);
        abort_unless($draft->form_key === FormDraft::FORM_PAYMENT_VOUCHER && $request->user()->can('view', $draft), 404);
        $draft->load('documents');
        $payload = (array) $draft->payload;

        return view('payment-vouchers.create', array_merge(
            $service->formOptions(null, $request->user()),
            [
                'routePrefix' => $this->routePrefix(),
                'defaultDate' => $payload['voucher_date'] ?? BusinessTime::today()->toDateString(),
                'initialPayeeType' => $payload['payee_type'] ?? null,
                'draft' => $draft,
                'draftPrefill' => $payload,
                'draftFiles' => $draft->documents->map(fn (FormDraftDocument $doc): array => [
                    'id' => 'd:'.$doc->id,
                    'name' => (string) $doc->original_filename,
                    'size' => (int) $doc->file_size,
                    'url' => route($this->routePrefix().'.drafts.documents.show', [$draft, $doc]),
                ])->values()->all(),
            ]
        ));
    }

    public function destroyDraft(Request $request, FormDraft $draft, FormDraftService $drafts): RedirectResponse
    {
        abort_unless($draft->form_key === FormDraft::FORM_PAYMENT_VOUCHER && $request->user()->can('delete', $draft), 404);
        $drafts->discard($request->user(), $draft);

        return redirect()->route($this->routePrefix().'.index')->with('success', __('ga.drafts.discarded'));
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

    public function relationSuggestions(Request $request): JsonResponse
    {
        Gate::authorize('create', PaymentVoucher::class);
        $term = trim((string) $request->query('q', ''));

        $suggestions = app(GaRelationSuggestions::class);
        $history = mb_strlen($term) < 2 ? [] : $suggestions->forUser($request->user(), $term);

        return response()->json(['data' => [...$history, ...$suggestions->localSuppliers($term)]]);
    }

    public function create(Request $request, ManualPaymentVoucherService $service): View
    {
        Gate::authorize('create', PaymentVoucher::class);

        $duplicate = null;
        if ($request->filled('duplicate_from')) {
            $hash = (string) $request->query('duplicate_from');
            abort_if(ctype_digit($hash), 404);
            $resolved = (new PaymentVoucher)->resolveRouteBinding($hash);
            abort_unless($resolved instanceof PaymentVoucher, 404);
            Gate::authorize('view', $resolved);
            abort_if($resolved->isGaClaimVoucher(), 403);
            $duplicate = $resolved;
        }

        $requestedPayeeType = $request->query('payee_type');
        $initialPayeeType = in_array($requestedPayeeType, PaymentVoucher::PAYEE_TYPES, true)
            ? $requestedPayeeType
            : null;

        return view('payment-vouchers.create', array_merge(
            $service->formOptions($duplicate, $request->user()),
            [
                'routePrefix' => $this->routePrefix(),
                'defaultDate' => BusinessTime::today()->toDateString(),
                'initialPayeeType' => $initialPayeeType,
            ]
        ));
    }

    public function store(
        StoreManualPaymentVoucherRequest $request,
        ManualPaymentVoucherService $service,
        GaClaimService $gaClaimService
    ): JsonResponse|RedirectResponse {
        $validated = $request->validated();
        $user = $request->user();
        $drafts = app(FormDraftService::class);
        $draft = $drafts->resolveOwned($user, $request->input('draft'), FormDraft::FORM_PAYMENT_VOUCHER);
        $kept = array_values(array_filter((array) $request->input('kept_document_ids', []), 'is_string'));

        if ($request->isDraftIntent()) {
            $saved = $drafts->save($user, FormDraft::FORM_PAYMENT_VOUCHER, $validated + $request->only(['company_branch', 'payee_type', 'payee_supplier_hash', 'payee_employee_id', 'employee_bank_account_id', 'claim_type', 'advance_category', 'upd_period', 'upd_npk', 'upd_items', 'voucher_date', 'reference_number', 'description', 'notes', 'dpp_amount', 'ppn_amount', 'pph_amount', 'bank_fee', 'payee_name', 'npwp', 'bank_name', 'account_number', 'account_holder_name', 'entertainment_items', 'entertainment', 'relations']), $request->allFiles(), $kept, $draft);
            $redirect = route($this->routePrefix().'.drafts.edit', $saved);
            if ($request->expectsJson()) {
                $request->session()->flash('success', __('ga.drafts.saved'));

                return response()->json(['redirect' => $redirect]);
            }

            return redirect($redirect)->with('success', __('ga.drafts.saved'));
        }
        if (($validated['payee_type'] ?? null) === PaymentVoucher::PAYEE_EMPLOYEE) {
            try {
                $claim = $gaClaimService->submitClaim(
                    $user,
                    [
                        'employee_id' => (int) $validated['payee_employee_id'],
                        'employee_bank_account_id' => $validated['employee_bank_account_id'] ?? null,
                        'claim_type' => (string) $validated['claim_type'],
                        'company_branch' => $validated['company_branch'] ?? null,
                        'claim_date' => (string) $validated['voucher_date'],
                        'amount' => $validated['dpp_amount'],
                        'description' => $validated['description'] ?? null,
                        'advance_category' => $validated['advance_category'] ?? null,
                        'upd_period' => $validated['upd_period'] ?? null,
                        'upd_npk' => $validated['upd_npk'] ?? null,
                        'upd_items' => $validated['upd_items'] ?? null,
                        'entertainment_items' => $validated['entertainment_items'] ?? null,
                        'entertainment' => $validated['entertainment'] ?? null,
                        'relations' => $validated['relations'] ?? [],
                    ],
                    $request->allFiles(),
                    directToDrp: true,
                    draft: $draft,
                    keptDraftDocumentIds: $kept
                );
            } catch (ValidationException $e) {
                $errors = $e->errors();
                if (isset($errors['amount'])) {
                    $errors['dpp_amount'] = array_merge($errors['dpp_amount'] ?? [], $errors['amount']);
                    unset($errors['amount']);
                }
                throw ValidationException::withMessages($errors);
            }

            $voucherNumber = $claim->paymentVoucher?->voucher_number;
            if ($claim->isPendingDeptHead() && $voucherNumber) {
                $message = $claim->dept_head_escalated
                    ? __('payment_voucher.feedback.employee_advance_pending_escalation', [
                        'claim' => $claim->claim_number,
                        'voucher' => $voucherNumber,
                    ])
                    : __('payment_voucher.feedback.employee_advance_pending_dept_head', [
                        'claim' => $claim->claim_number,
                        'voucher' => $voucherNumber,
                    ]);
            } else {
                $message = $voucherNumber
                    ? __('payment_voucher.feedback.employee_claim_direct_drp', [
                        'claim' => $claim->claim_number,
                        'voucher' => $voucherNumber,
                    ])
                    : __('ga.feedback.submitted', ['number' => $claim->claim_number]);
            }
            $redirect = ($user->isFinance() || $user->isAdmin())
                ? route('finance.ga-claims.show', $claim)
                : route($this->routePrefix().'.claims.show', $claim);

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

        $voucher = $service->issue(
            $user,
            $validated,
            $request->file('supporting'),
            $draft,
            $kept
        );

        $message = __('payment_voucher.feedback.created', ['number' => $voucher->voucher_number]);
        $redirect = route($this->routePrefix().'.show', $voucher);

        if ($request->expectsJson()) {
            $request->session()->flash('success', $message);

            return response()->json(['redirect' => $redirect]);
        }

        return redirect($redirect)->with('success', $message);
    }

    public function nominativeExport(Request $request): JsonResponse|RedirectResponse
    {
        $user = $request->user();
        abort_unless(
            $user !== null
            && $user->is_active
            && ($user->isFinance() || $user->isAdmin() || $user->isPurchasing() || $user->isGa()),
            403
        );

        $data = $request->validateWithBag('nominativeExport', [
            'date_from' => ['required', 'date_format:Y-m-d'],
            'date_to' => ['required', 'date_format:Y-m-d', 'after_or_equal:date_from'],
        ]);

        $job = ExportDispatcher::dispatch(
            __('ga.nominative_export.job_label', ['from' => $data['date_from'], 'to' => $data['date_to']]),
            GaEntertainmentNominativeExport::class,
            [$user->id, $data['date_from'], $data['date_to']],
            'Daftar_Nominatif_'.$data['date_from'].'_'.$data['date_to'].'.xlsx'
        );

        if ($request->expectsJson()) {
            return response()->json(['job' => $job->hash, 'message' => __('ga.nominative_export.queued')], 202);
        }

        return back()->with('success', __('ga.nominative_export.queued'));
    }

    /**
     * Advanced + Quick Export of the Payment Voucher list (vouchers tab). The export
     * key is the route prefix, fixed per controller, so audience never comes from the request.
     */
    public function export(AdvancedExportRequest $request): JsonResponse|RedirectResponse|View
    {
        Gate::authorize('viewAny', PaymentVoucher::class);

        $user = $request->user();
        $exportKey = $this->routePrefix();
        $filters = PaymentVoucherExportFilters::validated($request);

        if ($request->isMethod('get')) {
            return ExportConfirmation::make($request, __('exports.job_labels.payment_voucher_list'));
        }

        $job = ExportDispatcher::dispatch(
            __('exports.job_labels.payment_voucher_list'),
            PaymentVouchersExport::class,
            [$user->id, $filters],
            'payment-vouchers-'.now()->format('Ymd-His').'.xlsx', // biz-time:ignore instant filename
            $request->exportOptions($exportKey) ?? ExportOptionsResolver::resolve($exportKey, $user, []),
        );

        if ($request->wantsJson()) {
            return response()->json([
                'message' => __('payment_voucher.feedback.export_queued'),
                'export_job_id' => $job->getRouteKey(),
                'exports_url' => PortalPath::routePath('exports.index', [], $request),
                'status_url' => PortalPath::routePath('exports.status', $job, $request),
                'cancel_url' => PortalPath::routePath('exports.cancel', $job, $request),
            ], 202);
        }

        return redirect()->route('exports.index')->with('success', __('payment_voucher.feedback.export_queued'));
    }

    public function show(PaymentVoucher $paymentVoucher): View
    {
        Gate::authorize('view', $paymentVoucher);

        $paymentVoucher->load([
            'supplierUser.supplier',
            'employee',
            'gaClaim.employee.user',
            'gaClaim.employee.activeBankAccounts',
            'gaClaim.bankAccount',
            'gaClaim.paymentVoucher',
            'gaClaim.department.head.user',
            'gaClaim.deptHeadApprover',
            'gaClaim.deptHeadRejector',
            'gaClaim.gaEditor',
            'gaClaim.entertainmentDetails.relations',
            'gaClaim.updItems',
            'gaClaim.advanceClaim.entertainmentDetails.relations',
            'gaClaim.advanceSettlement.gaEditor',
            'gaClaim.advanceSettlement.shortfallClaim.paymentVoucher',
            'creator',
            'voider',
            'documents',
        ]);

        return view('payment-vouchers.show', [
            'voucher' => $paymentVoucher,
            'routePrefix' => $this->routePrefix(),
            'recordNav' => PurchasingNavigation::recordWindowNavigation($this->routePrefix().'.index', $this->routePrefix().'.show', $paymentVoucher->getRouteKey()),
        ]);
    }

    public function showClaim(GaClaim $claim): View
    {
        Gate::authorize('view', $claim);
        $claim->load([
            'employee',
            'department.head.user',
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

        return view('employee.claims.show', [
            'claim' => $claim,
            'routePrefix' => $this->routePrefix().'.claims',
            'backUrl' => route($this->routePrefix().'.index', ['tab' => 'claims']),
            'claimTypes' => GaClaim::CLAIM_TYPES,
            'recordNav' => PurchasingNavigation::recordWindowNavigation($this->routePrefix().'.index#claims', $this->routePrefix().'.claims.show', $claim->getRouteKey()),
        ]);
    }

    public function resubmitClaim(ResubmitGaClaimRequest $request, GaClaim $claim, GaClaimService $service): JsonResponse|RedirectResponse
    {
        $service->resubmitClaim($request->user(), $claim, $request->validated(), $request->allFiles());

        $message = __('ga.feedback.resubmitted', ['number' => $claim->claim_number]);
        $redirect = route($this->routePrefix().'.claims.show', $claim);

        if ($request->expectsJson()) {
            $request->session()->flash('success', $message);

            return response()->json(['redirect' => $redirect]);
        }

        return redirect($redirect)->with('success', $message);
    }

    public function printClaimVoucher(Request $request, GaClaim $claim): Response
    {
        Gate::authorize('view', $claim);
        $voucher = $claim->paymentVoucher()->first();
        abort_unless($voucher instanceof PaymentVoucher, 404);
        Gate::authorize('print', $voucher);

        return app(VoucherPdfRenderer::class)->render($voucher, $request);
    }

    public function print(Request $request, PaymentVoucher $paymentVoucher): Response
    {
        Gate::authorize('print', $paymentVoucher);

        return app(VoucherPdfRenderer::class)->render($paymentVoucher, $request);
    }

    public function void(VoidManualPaymentVoucherRequest $request, PaymentVoucher $paymentVoucher, ManualPaymentVoucherService $service): RedirectResponse
    {
        $updated = $service->void($paymentVoucher, $request->user(), (string) $request->validated('void_reason'));

        return redirect()
            ->route($this->routePrefix().'.show', $updated)
            ->with('success', __('payment_voucher.feedback.voided', ['number' => $updated->voucher_number]));
    }

    public function showDocument(Request $request, PaymentVoucher $paymentVoucher, PaymentVoucherDocument $document): Response
    {
        abort_unless((int) $document->payment_voucher_id === (int) $paymentVoucher->id, 404);
        Gate::authorize('view', $document);
        app(FileAccessGuard::class)->assertReadable($document);
        abort_unless(Storage::disk('private')->exists($document->file_path), 404);

        return InlinePreviewResponse::diskResponse(
            Storage::disk('private'),
            $document->file_path,
            $document->document_type.'_'.($document->original_filename ?: basename($document->file_path)),
            $document->mime_type,
            $request->boolean('inline')
        );
    }
}
