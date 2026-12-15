<?php

namespace App\Http\Controllers\Finance;

use App\Http\Controllers\Controller;
use App\Models\Department;
use App\Models\FinanceApprovalSetting;
use App\Models\GaClaim;
use App\Services\Ga\DeptHeadApprovalPolicyService;
use App\Services\Ga\GaDeptHeadApprovalService;
use App\Services\RegionalDisplayFormatter;
use App\Services\UserPreferenceService;
use App\Support\Grid\GridAction;
use App\Support\Grid\GridCells;
use App\Support\Grid\GridColumn;
use App\Support\Grid\GridColumnMap;
use App\Support\Grid\GridEloquentFilters;
use App\Support\Grid\GridFilterCriterion;
use App\Support\Grid\GridQueryApplier;
use App\Support\Grid\GridRequest;
use App\Support\Grid\GridResponse;
use App\Support\Grid\TableViewRegistry;
use App\Support\HashidCodec;
use App\Support\PortalPath;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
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
    public function index(
        Request $request,
        DeptHeadApprovalPolicyService $policy,
        UserPreferenceService $preferences,
        RegionalDisplayFormatter $regionalFormatter,
    ): View {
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

        $deptById = $departments->keyBy('id');
        $pendingSummaryRows = GaClaim::query()
            ->where('status', GaClaim::STATUS_PENDING_DEPT_HEAD)
            ->whereNull('advance_claim_id')
            ->selectRaw('claim_type, department_id, COUNT(*) as cnt')
            ->groupBy('claim_type', 'department_id')
            ->get();

        $pendingCount = 0;
        $notRequiredPendingCount = 0;
        foreach ($pendingSummaryRows as $summaryRow) {
            $rowCount = (int) $summaryRow->cnt;
            $pendingCount += $rowCount;
            $dept = $summaryRow->department_id !== null ? $deptById->get((int) $summaryRow->department_id) : null;
            if (! $policy->requiresFor((string) $summaryRow->claim_type, $dept, null)) {
                $notRequiredPendingCount += $rowCount;
            }
        }

        $userPrefs = $request->user() ? $preferences->for($request->user()) : [];
        $pendingPageSize = (int) ($userPrefs['page_size'] ?? GridRequest::DEFAULT_PAGE_SIZE);
        if (! in_array($pendingPageSize, GridRequest::ALLOWED_PAGE_SIZES, true)) {
            $pendingPageSize = GridRequest::DEFAULT_PAGE_SIZE;
        }

        return view('finance.approval-settings.index', [
            'config' => $config,
            'settingRecord' => $settingRecord,
            'claimTypes' => GaClaim::CLAIM_TYPES,
            'gaGatedTypes' => GaClaim::GA_APPROVAL_CLAIM_TYPES,
            'gaApprovalEnabled' => GaClaim::gaApprovalEnabled(),
            'departments' => $departments,
            'departmentModes' => Department::DEPT_HEAD_MODES,
            'pendingCount' => $pendingCount,
            'notRequiredPendingCount' => $notRequiredPendingCount,
            'pendingGridColumns' => $this->pendingGridColumns(),
            'pendingViewPayload' => TableViewRegistry::ssrPayload($request->user(), 'finance.approval_settings.pending_claims', $request),
            'pendingPageSize' => $pendingPageSize,
            'regionalFormatter' => $regionalFormatter,
        ]);
    }

    public function pendingClaimsGridData(
        Request $request,
        DeptHeadApprovalPolicyService $policy,
        RegionalDisplayFormatter $regionalFormatter,
    ): GridResponse {
        Gate::authorize('manageApprovalSettings', GaClaim::class);

        $actor = $request->user();
        $actorEmployeeId = $actor->employee()->value('id');

        $query = GaClaim::query()
            ->where('ga_claims.status', GaClaim::STATUS_PENDING_DEPT_HEAD)
            ->whereNull('ga_claims.advance_claim_id')
            ->with([
                'employee:id,user_id,name,department,department_id',
                'department:id,name,head_employee_id,dept_head_approval_mode,is_active',
                'paymentVoucher:id,ga_claim_id,voucher_number,status,net_amount',
            ]);

        $page = GridQueryApplier::apply(
            query: $query,
            request: GridRequest::fromHttpRequest($request),
            columns: $this->pendingGridColumnMap($policy, $actor, $actorEmployeeId),
            defaultOrder: static function (Builder $q): void {
                $q->orderBy('ga_claims.submitted_at')->orderBy('ga_claims.id');
            },
            tieBreaker: static function (Builder $q): void {
                $q->orderBy('ga_claims.id');
            },
        );

        return GridResponse::fromPage($page, static function (GaClaim $claim) use ($request, $policy, $regionalFormatter, $actor, $actorEmployeeId): array {
            $stillRequired = $policy->requiresFor((string) $claim->claim_type, $claim->department, $claim->advance_claim_id);
            $isOwn = ($actorEmployeeId !== null && (int) $actorEmployeeId === (int) $claim->employee_id)
                || ($claim->employee?->user_id !== null && (int) $claim->employee->user_id === (int) $actor->id);
            $canBypass = ! $isOwn;
            $showUrl = PortalPath::routePath('finance.ga-claims.show', $claim, $request);

            if (! $canBypass) {
                $policyCell = GridCells::status('self_claim', __('ga.approval_settings.self_claim_cannot_bypass'), 'neutral');
            } elseif ($stillRequired) {
                $policyCell = GridCells::status('required', __('ga.approval_settings.policy_match_required'), 'warning');
            } else {
                $policyCell = GridCells::status('exempt', __('ga.approval_settings.policy_match_exempt'), 'info');
            }

            return GridResponse::row(
                id: $claim->hash,
                cells: [
                    'claim_number' => GridCells::link(
                        raw: $claim->claim_number,
                        href: $showUrl,
                        subtitle: $claim->paymentVoucher?->voucher_number,
                    ),
                    'employee_name' => GridCells::text(
                        raw: $claim->employee?->name,
                        formatted: $claim->employee?->name ?? '—',
                        subtitle: $claim->resolvedDepartmentName(),
                    ),
                    'claim_type' => GridCells::text(
                        raw: (string) $claim->claim_type,
                        formatted: $claim->typeDisplay(),
                    ),
                    'amount' => GridCells::money(
                        raw: $claim->amount,
                        currency: 'IDR',
                        formatted: 'Rp '.$regionalFormatter->money($claim->amount, 2),
                    ),
                    'policy_status' => $policyCell,
                ],
                actions: [
                    GridAction::make(
                        key: 'detail',
                        label: __('common.actions.details'),
                        url: $showUrl,
                        primary: true,
                    ),
                ],
                mmtRef: $claim->claim_number,
                selectable: $canBypass,
                extraMeta: [
                    'can_bypass' => $canBypass,
                    'still_required' => $stillRequired,
                ],
            );
        });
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

    private function pendingGridColumnMap(
        ?DeptHeadApprovalPolicyService $policy = null,
        mixed $actor = null,
        mixed $actorEmployeeId = null,
    ): GridColumnMap {
        return new GridColumnMap([
            GridColumn::text(
                key: 'claim_number',
                dbColumn: 'ga_claims.claim_number',
                searchable: true,
                sortable: true,
                filterable: true,
                searchUsing: static function (Builder $q, string $search): void {
                    GridQueryApplier::applyLike($q, 'ga_claims.claim_number', $search, GridFilterCriterion::OP_CONTAINS, false, 'and');
                    $q->orWhereHas('paymentVoucher', static function (Builder $v) use ($search): void {
                        GridQueryApplier::applyLike($v, 'payment_vouchers.voucher_number', $search, GridFilterCriterion::OP_CONTAINS);
                    });
                },
            ),
            GridColumn::text(
                key: 'employee_name',
                searchable: true,
                sortable: true,
                filterable: true,
                searchUsing: static function (Builder $q, string $search): void {
                    $q->whereHas('employee', static function (Builder $emp) use ($search): void {
                        GridQueryApplier::applyLike($emp, 'employees.name', $search, GridFilterCriterion::OP_CONTAINS, false, 'and');
                        GridQueryApplier::applyLike($emp, 'employees.department', $search, GridFilterCriterion::OP_CONTAINS, false, 'or');
                    })->orWhereHas('department', static function (Builder $dept) use ($search): void {
                        GridQueryApplier::applyLike($dept, 'departments.name', $search, GridFilterCriterion::OP_CONTAINS);
                    });
                },
                filterUsing: static function (Builder $q, GridFilterCriterion $criterion): void {
                    GridEloquentFilters::applyRelatedText($q, 'employee', 'employees.name', $criterion);
                },
                sortUsing: static function (Builder $q, string $dir): void {
                    $direction = strtolower($dir) === 'asc' ? 'ASC' : 'DESC';
                    $q->orderByRaw("(SELECT e.name FROM employees AS e WHERE e.id = ga_claims.employee_id LIMIT 1) {$direction}");
                },
            ),
            GridColumn::enum(
                key: 'claim_type',
                dbColumn: 'ga_claims.claim_type',
                allowedValues: GaClaim::CLAIM_TYPES,
                sortable: true,
                filterable: true,
            ),
            GridColumn::number(
                key: 'amount',
                dbColumn: 'ga_claims.amount',
                sortable: true,
                filterable: true,
            ),
            GridColumn::enum(
                key: 'policy_status',
                allowedValues: ['self_claim', 'required', 'exempt'],
                sortable: false,
                filterable: true,
                filterUsing: static function (Builder $q, GridFilterCriterion $criterion) use ($policy, $actor, $actorEmployeeId): void {
                    $values = $criterion->op === GridFilterCriterion::OP_IN
                        ? $criterion->values
                        : ($criterion->val !== null ? [$criterion->val] : []);
                    if ($values === [] || $policy === null) {
                        return;
                    }
                    $candidates = GaClaim::query()
                        ->where('status', GaClaim::STATUS_PENDING_DEPT_HEAD)
                        ->whereNull('advance_claim_id')
                        ->with(['employee:id,user_id', 'department:id,head_employee_id,dept_head_approval_mode,is_active'])
                        ->get(['id', 'employee_id', 'department_id', 'claim_type', 'advance_claim_id']);

                    $matchedIds = [];
                    foreach ($candidates as $candidate) {
                        $isOwn = ($actorEmployeeId !== null && (int) $actorEmployeeId === (int) $candidate->employee_id)
                            || ($actor !== null && $candidate->employee?->user_id !== null && (int) $candidate->employee->user_id === (int) $actor->id);
                        $state = $isOwn
                            ? 'self_claim'
                            : ($policy->requiresFor((string) $candidate->claim_type, $candidate->department, $candidate->advance_claim_id) ? 'required' : 'exempt');
                        $matches = in_array($state, $values, true);
                        if ($criterion->op === GridFilterCriterion::OP_NEQ ? ! $matches : $matches) {
                            $matchedIds[] = $candidate->id;
                        }
                    }

                    if ($matchedIds === []) {
                        $q->whereRaw('1 = 0');
                    } else {
                        $q->whereIn('ga_claims.id', $matchedIds);
                    }
                },
            ),
        ]);
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function pendingGridColumns(): array
    {
        return [
            [
                'field' => 'claim_number',
                'headerName' => __('ga.detail.number'),
                'type' => 'link',
                'minWidth' => 190,
                'flex' => 1.1,
                'sortable' => true,
                'filter' => 'text',
                'pinned' => 'left',
                'lockPinned' => true,
                'required' => true,
            ],
            [
                'field' => 'employee_name',
                'headerName' => __('ga.labels.employee'),
                'type' => 'text',
                'minWidth' => 200,
                'flex' => 1.2,
                'sortable' => true,
                'filter' => 'text',
            ],
            [
                'field' => 'claim_type',
                'headerName' => __('ga.labels.claim_type'),
                'type' => 'text',
                'width' => 170,
                'minWidth' => 150,
                'sortable' => true,
                'filter' => 'select',
                'filterOptions' => collect(GaClaim::CLAIM_TYPES)->map(static fn (string $type): array => [
                    'value' => $type,
                    'label' => GaClaim::claimTypeLabel($type),
                ])->values()->all(),
            ],
            [
                'field' => 'amount',
                'headerName' => __('ga.labels.claim_amount'),
                'type' => 'money',
                'width' => 170,
                'minWidth' => 150,
                'sortable' => true,
                'filter' => 'number',
            ],
            [
                'field' => 'policy_status',
                'headerName' => __('ga.approval_settings.effective_col'),
                'type' => 'status',
                'minWidth' => 190,
                'flex' => 1,
                'sortable' => false,
                'filter' => 'select',
                'filterOptions' => [
                    ['value' => 'required', 'label' => __('ga.approval_settings.policy_match_required')],
                    ['value' => 'exempt', 'label' => __('ga.approval_settings.policy_match_exempt')],
                    ['value' => 'self_claim', 'label' => __('ga.approval_settings.self_claim_cannot_bypass')],
                ],
            ],
            [
                'field' => 'actions',
                'headerName' => __('common.table.action'),
                'type' => 'actions',
                'width' => 110,
                'minWidth' => 96,
                'sortable' => false,
                'filter' => false,
                'pinned' => 'right',
                'lockPinned' => true,
                'required' => true,
            ],
        ];
    }
}
