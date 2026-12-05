<?php

namespace App\Http\Controllers\Finance;

use App\Http\Controllers\Controller;
use App\Models\Department;
use App\Models\FinanceApprovalSetting;
use App\Models\GaClaim;
use App\Services\Ga\DeptHeadApprovalPolicyService;
use App\Services\Ga\GaDeptHeadApprovalService;
use App\Support\HashidCodec;
use Illuminate\Contracts\View\View;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

/**
 * Finance configuration for Department Head approval requirements:
 *  - Master global switch (ON/OFF)
 *  - Per-claim-type selection (all 6 GA claim types)
 *  - Per-department override (default / required / exempt)
 *  - Audited selective or bulk bypass for existing PENDING_DEPT_HEAD claims
 */
class ApprovalSettingController extends Controller
{
    public function index(Request $request, DeptHeadApprovalPolicyService $policy): View
    {
        Gate::authorize('manageApprovalSettings', GaClaim::class);

        $config = $policy->getConfig(fresh: true);
        $settingRecord = FinanceApprovalSetting::query()
            ->with('updater:id,name')
            ->where('setting_key', FinanceApprovalSetting::SETTING_DEPT_HEAD_APPROVAL)
            ->first();

        $departments = Department::query()
            ->with([
                'head:id,user_id,name,is_active',
                'head.user:id,name,is_active,account_status',
            ])
            ->withCount('activeEmployees')
            ->orderBy('name')
            ->get();

        $actor = $request->user();
        $actorEmployeeId = $actor->employee()->value('id');

        $pendingClaims = GaClaim::query()
            ->where('status', GaClaim::STATUS_PENDING_DEPT_HEAD)
            ->whereNull('advance_claim_id')
            ->with([
                'employee:id,user_id,name,department,department_id',
                'department:id,name,head_employee_id,dept_head_approval_mode,is_active',
                'paymentVoucher:id,ga_claim_id,voucher_number,status,net_amount',
            ])
            ->oldest('submitted_at')
            ->oldest('id')
            ->get();

        $pendingMeta = $pendingClaims->mapWithKeys(function (GaClaim $claim) use ($policy, $actor, $actorEmployeeId): array {
            $stillRequired = $policy->requiresFor((string) $claim->claim_type, $claim->department, $claim->advance_claim_id);
            $isOwn = ($actorEmployeeId !== null && (int) $actorEmployeeId === (int) $claim->employee_id)
                || ($claim->employee?->user_id !== null && (int) $claim->employee->user_id === (int) $actor->id);

            return [
                $claim->id => [
                    'still_required' => $stillRequired,
                    'can_bypass' => ! $isOwn,
                ],
            ];
        })->all();

        $notRequiredPendingCount = collect($pendingMeta)->where('still_required', false)->count();

        return view('finance.approval-settings.index', [
            'config' => $config,
            'settingRecord' => $settingRecord,
            'claimTypes' => GaClaim::CLAIM_TYPES,
            'gaGatedTypes' => GaClaim::GA_APPROVAL_CLAIM_TYPES,
            'gaApprovalEnabled' => GaClaim::gaApprovalEnabled(),
            'departments' => $departments,
            'departmentModes' => Department::DEPT_HEAD_MODES,
            'pendingClaims' => $pendingClaims,
            'pendingMeta' => $pendingMeta,
            'notRequiredPendingCount' => $notRequiredPendingCount,
        ]);
    }

    public function update(Request $request, DeptHeadApprovalPolicyService $policy): JsonResponse|RedirectResponse
    {
        Gate::authorize('manageApprovalSettings', GaClaim::class);

        $validated = $request->validate([
            'is_enabled' => ['nullable', 'boolean'],
            'claim_types' => ['nullable', 'array'],
            'claim_types.*' => ['string', Rule::in(GaClaim::CLAIM_TYPES)],
        ]);

        $enabled = $request->boolean('is_enabled');
        $claimTypes = array_values(array_map('strval', (array) ($validated['claim_types'] ?? [])));

        $policy->updateGlobalSettings($request->user(), $enabled, $claimTypes);

        $message = __('ga.approval_settings.feedback.saved');
        $redirect = route('finance.approval-settings.index');

        if ($request->expectsJson()) {
            $request->session()->flash('success', $message);

            return response()->json(['redirect' => $redirect]);
        }

        return redirect($redirect)->with('success', $message);
    }

    public function updateDepartment(
        Request $request,
        Department $department,
        DeptHeadApprovalPolicyService $policy
    ): JsonResponse|RedirectResponse {
        Gate::authorize('manageApprovalSettings', GaClaim::class);

        $validated = $request->validate([
            'dept_head_approval_mode' => ['required', 'string', Rule::in(Department::DEPT_HEAD_MODES)],
        ]);

        $updated = $policy->updateDepartmentMode(
            $request->user(),
            $department,
            (string) $validated['dept_head_approval_mode']
        );

        $message = __('ga.approval_settings.feedback.department_updated', [
            'department' => $updated->name,
            'mode' => $updated->deptHeadApprovalModeLabel(),
        ]);
        $redirect = route('finance.approval-settings.index');

        if ($request->expectsJson()) {
            $request->session()->flash('success', $message);

            return response()->json(['redirect' => $redirect]);
        }

        return redirect($redirect)->with('success', $message);
    }

    public function bypassDeptHead(
        Request $request,
        GaDeptHeadApprovalService $deptHeadService
    ): JsonResponse|RedirectResponse {
        Gate::authorize('manageApprovalSettings', GaClaim::class);

        $validated = $request->validateWithBag('deptHeadBypass', [
            'claim_hashes' => ['required', 'array', 'min:1'],
            'claim_hashes.*' => ['required', 'string'],
            'reason' => ['required', 'string', 'max:1000'],
        ], [
            'claim_hashes.required' => __('ga.approval_settings.validation.bypass_selection_required'),
            'claim_hashes.min' => __('ga.approval_settings.validation.bypass_selection_required'),
            'reason.required' => __('ga.approval_settings.validation.bypass_reason_required'),
        ]);

        $decodedIds = [];
        foreach ($validated['claim_hashes'] as $hash) {
            $id = HashidCodec::decode(trim((string) $hash));
            if ($id !== null) {
                $decodedIds[] = $id;
            }
        }

        $outcome = $deptHeadService->bypassPendingClaims($decodedIds, $request->user(), (string) $validated['reason']);
        $count = count($outcome['bypassed']);

        $message = $count > 0
            ? __('ga.approval_settings.feedback.bypassed', ['count' => $count])
            : __('ga.approval_settings.feedback.bypass_none');
        $redirect = route('finance.approval-settings.index');

        if ($request->expectsJson()) {
            $request->session()->flash($count > 0 ? 'success' : 'info', $message);

            return response()->json(['redirect' => $redirect]);
        }

        return redirect($redirect)->with($count > 0 ? 'success' : 'info', $message);
    }
}

