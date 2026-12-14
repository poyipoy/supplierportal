<?php

namespace App\Http\Controllers\Ga;

use App\Http\Controllers\Controller;
use App\Models\Department;
use App\Models\GaClaim;
use App\Models\PaymentVoucher;
use App\Models\User;
use App\Services\Ga\GaDeptHeadApprovalService;
use App\Services\Payment\VoucherPdfRenderer;
use App\Support\Grid\DeptHeadApprovalGridBuilder;
use App\Support\Grid\GridResponse;
use App\Support\HashidCodec;
use App\Support\PurchasingNavigation;
use App\Support\ServerTabsResponse;
use Illuminate\Contracts\View\View;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\Response;

class DeptHeadApprovalController extends Controller
{
    public function index(Request $request, GaDeptHeadApprovalService $service, DeptHeadApprovalGridBuilder $grid): View|JsonResponse
    {
        Gate::authorize('viewDeptHeadQueue', GaClaim::class);

        $user = $request->user();
        $tab = $request->query('tab') === 'history' ? 'history' : 'pending';
        $selectedDepartment = $this->resolveDepartmentFilterParam($request);

        $filters = $request->validate([
            'q' => ['nullable', 'string', 'max:120'],
            'category' => ['nullable', Rule::in(GaClaim::ADVANCE_CATEGORIES)],
            'claim_type' => ['nullable', Rule::in(GaClaim::CLAIM_TYPES)],
        ]);

        $pendingCount = $service->scopedQueueQuery($user, 'pending')->count();
        $historyCount = $service->scopedQueueQuery($user, 'history')->count();
        $ssr = $grid->ssrPayload($request, $tab, $filters, $selectedDepartment);

        $headedIds = $user->headedActiveDepartmentIds();
        $headedDepartments = $headedIds !== []
            ? Department::query()->whereIn('id', $headedIds)->orderBy('name')->get(['id', 'name'])
            : collect();

        $viewData = [
            ...$ssr,
            'tab' => $tab,
            'filters' => $filters,
            'pendingCount' => $pendingCount,
            'historyCount' => $historyCount,
            'headedDepartments' => $headedDepartments,
            'selectedDepartment' => $selectedDepartment,
            'isEscalationRole' => $user->isFinance() || $user->isAdmin(),
        ];

        if (ServerTabsResponse::wants($request)) {
            return ServerTabsResponse::make(
                view('dept-head.approvals._content', $viewData)->render(),
                $tab,
                $request,
                ['nav' => view('dept-head.approvals._tabs', $viewData)->render()],
            )->header('Cache-Control', 'private, no-store');
        }

        return view('dept-head.approvals.index', $viewData);
    }

    public function gridData(Request $request, DeptHeadApprovalGridBuilder $grid): GridResponse
    {
        Gate::authorize('viewDeptHeadQueue', GaClaim::class);

        $tab = $request->query('tab') === 'history' ? 'history' : 'pending';
        $selectedDepartment = $this->resolveDepartmentFilterParam($request);

        $filters = $request->validate([
            'q' => ['nullable', 'string', 'max:120'],
            'category' => ['nullable', Rule::in(GaClaim::ADVANCE_CATEGORIES)],
            'claim_type' => ['nullable', Rule::in(GaClaim::CLAIM_TYPES)],
        ]);

        return $grid->gridResponse($request, $tab, $filters, $selectedDepartment);
    }

    public function show(Request $request, GaClaim $claim, GaDeptHeadApprovalService $service): View
    {
        Gate::authorize('viewAsDeptHead', $claim);

        $claim->load([
            'employee.user:id,name,email',
            'department.head.user:id,name,is_active,account_status',
            'bankAccount',
            'paymentVoucher.creator:id,name',
            'paymentVoucher.voider:id,name',
            'documents',
            'statusHistories.actor:id,name',
            'submitter:id,name',
            'deptHeadApprover:id,name',
            'deptHeadRejector:id,name',
            'deptHeadEmployee:id,name',
            'entertainmentDetails.relations',
            'updItems',
            'advanceSettlement.shortfallClaim.paymentVoucher',
        ]);

        $user = $request->user();
        $access = $service->evaluateDecisionAccess($user, $claim, $claim->department);
        $canDecide = $access['allowed'];
        $isEscalated = $claim->requiresDeptHeadEscalation($claim->department);
        $makerCheckerBlocked = $service->isMakerCheckerBlocked($user, $claim, $claim->department);
        $canAdminOverride = $makerCheckerBlocked
            && $user->isAdmin()
            && (bool) config('finance.maker_checker.allow_admin_override', false);

        return view('dept-head.approvals.show', [
            'claim' => $claim,
            'canDecide' => $canDecide,
            'decisionReason' => $access['reason'],
            'isEscalated' => $isEscalated,
            'makerCheckerBlocked' => $makerCheckerBlocked,
            'canAdminOverride' => $canAdminOverride,
            'recordNav' => PurchasingNavigation::recordWindowNavigation('dept-head.approvals.index', 'dept-head.approvals.show', $claim->getRouteKey()),
        ]);
    }

    public function approve(Request $request, GaClaim $claim, GaDeptHeadApprovalService $service): JsonResponse|RedirectResponse
    {
        Gate::authorize('decideAsDeptHead', $claim);

        $data = $request->validateWithBag('deptHeadApprove', [
            'notes' => ['nullable', 'string', 'max:1000'],
            'override_reason' => ['nullable', 'string', 'max:1000'],
            'return_to' => ['nullable', 'string', Rule::in(['dept_head', 'payment_voucher', 'finance_ga_claim'])],
        ]);

        $approved = $service->approve(
            claim: $claim,
            actor: $request->user(),
            notes: $data['notes'] ?? null,
            overrideReason: $data['override_reason'] ?? null,
        );

        $voucherNumber = (string) ($approved->paymentVoucher?->voucher_number ?? '-');
        $message = __('ga.dept_head.approved_feedback', [
            'claim' => $approved->claim_number,
            'voucher' => $voucherNumber,
        ]);
        $redirect = $this->resolveDecisionRedirect($request->user(), $approved, $data['return_to'] ?? null);

        if ($request->expectsJson()) {
            $request->session()->flash('success', $message);

            return response()->json(['redirect' => $redirect]);
        }

        return redirect($redirect)->with('success', $message);
    }

    public function reject(Request $request, GaClaim $claim, GaDeptHeadApprovalService $service): JsonResponse|RedirectResponse
    {
        Gate::authorize('decideAsDeptHead', $claim);

        $data = $request->validateWithBag(
            'deptHeadReject',
            [
                'reason' => ['required', 'string', 'max:1000'],
                'override_reason' => ['nullable', 'string', 'max:1000'],
                'return_to' => ['nullable', 'string', Rule::in(['dept_head', 'payment_voucher', 'finance_ga_claim'])],
            ],
            [
                'reason.required' => __('ga.dept_head.reject_reason_required'),
            ]
        );

        $rejected = $service->reject(
            claim: $claim,
            actor: $request->user(),
            reason: (string) $data['reason'],
            overrideReason: $data['override_reason'] ?? null,
        );

        $voucherNumber = (string) ($rejected->paymentVoucher?->voucher_number ?? '-');
        $message = __('ga.dept_head.rejected_feedback', [
            'claim' => $rejected->claim_number,
            'voucher' => $voucherNumber,
        ]);
        $redirect = $this->resolveDecisionRedirect($request->user(), $rejected, $data['return_to'] ?? null);

        if ($request->expectsJson()) {
            $request->session()->flash('success', $message);

            return response()->json(['redirect' => $redirect]);
        }

        return redirect($redirect)->with('success', $message);
    }

    /**
     * Resolve an allowlisted post-decision redirect target matching the caller's screen.
     */
    private function resolveDecisionRedirect(User $user, GaClaim $claim, ?string $returnTo): string
    {
        if ($returnTo === 'payment_voucher' && $claim->paymentVoucher) {
            $routePrefix = match (true) {
                $user->isFinance() || $user->isAdmin() => 'finance',
                $user->isPurchasing() => 'purchasing',
                $user->isGa() => 'ga',
                default => null,
            };

            if ($routePrefix !== null && $user->can('view', $claim->paymentVoucher)) {
                return route($routePrefix.'.payment-vouchers.show', $claim->paymentVoucher);
            }
        }

        if ($returnTo === 'finance_ga_claim' && ($user->isFinance() || $user->isAdmin())) {
            return route('finance.ga-claims.show', $claim);
        }

        return route('dept-head.approvals.show', $claim);
    }

    public function printVoucher(Request $request, GaClaim $claim): Response
    {
        Gate::authorize('viewAsDeptHead', $claim);

        $voucher = $claim->paymentVoucher()->first();
        abort_unless($voucher instanceof PaymentVoucher, 404);
        Gate::authorize('print', $voucher);

        return app(VoucherPdfRenderer::class)->render($voucher, $request);
    }

    private function resolveDepartmentFilterParam(Request $request): ?Department
    {
        if (! $request->filled('department')) {
            return null;
        }

        $rawValue = $request->query('department');
        abort_unless(is_string($rawValue), 404);

        $decodedId = HashidCodec::decode(trim($rawValue));
        abort_if($decodedId === null, 404);

        $department = Department::query()->find($decodedId);
        abort_unless($department instanceof Department, 404);

        $user = $request->user();
        if (! $user?->isFinance() && ! $user?->isAdmin()) {
            abort_unless(in_array($department->id, $user?->headedActiveDepartmentIds() ?? [], true), 404);
        }

        return $department;
    }
}
