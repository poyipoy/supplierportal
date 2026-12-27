<?php

namespace App\Http\Controllers\Ga;

use App\Exceptions\BusinessRuleException;
use App\Http\Controllers\Controller;
use App\Models\Department;
use App\Models\Employee;
use App\Models\GaClaim;
use App\Models\User;
use App\Services\Employee\DepartmentService;
use App\Services\Ga\EmployeeAccountService;
use App\Services\Ga\EmployeeBankAccountService;
use App\Services\LocalInvoice\LocalFinanceAuditService;
use App\Support\Grid\EmployeeGridBuilder;
use App\Support\Grid\GridFilterCriterion;
use App\Support\Grid\GridInlineBatch;
use App\Support\Grid\GridInlineConflictException;
use App\Support\Grid\GridInlineVersion;
use App\Support\Grid\GridRequest;
use App\Support\Grid\GridResponse;
use App\Support\HashidCodec;
use App\Support\PurchasingNavigation;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;
use Illuminate\Validation\ValidationException;

class EmployeeController extends Controller
{
    private function routePrefix(Request $request): string
    {
        return $request->routeIs('finance.employees.*') ? 'finance.employees' : 'ga.employees';
    }

    private function resolveDepartmentFilter(Request $request): ?Department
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

        return $department;
    }

    public function index(Request $request, EmployeeAccountService $accounts, EmployeeGridBuilder $grid)
    {
        $selectedDepartment = $this->resolveDepartmentFilter($request);
        $actor = $request->user();
        $routePrefix = $this->routePrefix($request);
        $ssr = $grid->ssrPayload($request, $routePrefix, $selectedDepartment);

        // Grid rows already carry the edit payload. Only a failed submission needs a
        // server-rendered edit form and the lookup labels for its original input.
        $oldModal = $request->old('_employee_modal');
        $failedEditEmployee = null;
        if (is_string($oldModal) && str_starts_with($oldModal, 'edit_')) {
            $token = substr($oldModal, 5);
            $employeeId = ctype_digit($token) ? (int) $token : HashidCodec::decode($token);
            if ($employeeId !== null) {
                $failedEditEmployee = $ssr['employees']->getCollection()->firstWhere('id', $employeeId);
                if ($failedEditEmployee === null && ! ctype_digit($token)) {
                    $failedEditEmployee = Employee::query()
                        ->with(['user:id,name,email,role,is_active', 'departmentRef:id,name,is_active'])
                        ->withCount('activeBankAccounts')
                        ->find($employeeId);
                }
            }
        }
        $restoreAddForm = $oldModal === 'add';
        $availableUsers = $restoreAddForm ? $accounts->availableInternalUsers(null, $actor) : collect();
        $allLinkableUsers = $failedEditEmployee
            ? User::query()
                ->whereIn('role', EmployeeAccountService::linkableRolesFor($actor))
                ->where('is_active', true)
                ->where('account_status', User::ACCOUNT_STATUS_ACTIVE)
                ->with('employee:id,user_id,name')
                ->orderBy('name')
                ->get(['id', 'name', 'email', 'role'])
            : collect();
        $activeDepartments = ($restoreAddForm || $failedEditEmployee)
            ? Department::query()->active()->orderBy('name')->get(['id', 'name'])
            : collect();
        $canEditDepartment = $actor->isFinance() || $actor->isAdmin();

        $initialSearch = GridRequest::queryString($request, 'search');
        if ($initialSearch === '') {
            $initialSearch = GridRequest::queryString($request, 'q');
        }

        $initialFilters = [];
        $statusFilter = GridRequest::queryString($request, 'status');
        if (in_array($statusFilter, ['active', 'inactive'], true)) {
            $initialFilters['status'] = ['op' => GridFilterCriterion::OP_EQ, 'val' => $statusFilter];
        }

        $scopeChips = [];
        if ($selectedDepartment instanceof Department) {
            $scopeChips[] = [
                'name' => 'department',
                'value' => (string) $selectedDepartment->hash,
                'label' => __('departments.filters.department_label'),
                'valueLabel' => (string) $selectedDepartment->name,
            ];
        }

        return view('ga.employees.index', [
            ...$ssr,
            'availableUsers' => $availableUsers,
            'allLinkableUsers' => $allLinkableUsers,
            'activeDepartments' => $activeDepartments,
            'failedEditEmployee' => $failedEditEmployee,
            'canEditDepartment' => $canEditDepartment,
            'routePrefix' => $routePrefix,
            'initialSearch' => $initialSearch,
            'initialFilters' => $initialFilters,
            'scopeChips' => $scopeChips,
        ]);
    }

    public function gridData(Request $request, EmployeeGridBuilder $grid): GridResponse
    {
        $selectedDepartment = $this->resolveDepartmentFilter($request);

        return $grid->gridResponse($request, $this->routePrefix($request), $selectedDepartment);
    }

    public function inlineUpdate(
        Request $request,
        EmployeeAccountService $accounts,
        DepartmentService $departmentService,
        EmployeeGridBuilder $grid,
        LocalFinanceAuditService $audit,
    ): JsonResponse {
        $actor = $request->user();
        abort_unless($actor?->is_active && ($actor->isGa() || $actor->isFinance() || $actor->isAdmin()), 403);

        $entries = GridInlineBatch::parse($request, ['name', 'department', 'status'], GridInlineBatch::ID_HASHID);
        $canEditDepartment = $actor->isFinance() || $actor->isAdmin();
        $routePrefix = $this->routePrefix($request);

        return GridInlineBatch::execute($entries, function (array $entry) use (
            $request,
            $actor,
            $accounts,
            $departmentService,
            $grid,
            $audit,
            $canEditDepartment,
            $routePrefix,
        ): array {
            $changes = $entry['changes'];
            if (! $canEditDepartment && array_key_exists('department', $changes)) {
                throw new AuthorizationException(__('departments.validation.ga_cannot_change_department'));
            }

            $deptChanged = array_key_exists('department', $changes);
            $resolvedTargetDepartmentId = null;
            if ($deptChanged) {
                $rawDept = $changes['department'];
                $trimmedDept = is_string($rawDept) ? trim($rawDept) : '';
                $decodedDept = $trimmedDept !== '' ? HashidCodec::decode($trimmedDept) : null;
                if ($decodedDept === null || ! Department::query()->whereKey($decodedDept)->exists()) {
                    throw ValidationException::withMessages([
                        'department' => [__('departments.validation.department_invalid')],
                    ]);
                }
                $resolvedTargetDepartmentId = $decodedDept;
            }

            $updatedEmployee = null;
            for ($attempt = 0; $attempt < 2 && $updatedEmployee === null; $attempt++) {
                $expectedCurrentDeptId = Employee::query()->whereKey($entry['modelId'])->value('department_id');
                if ($expectedCurrentDeptId === null && ! Employee::query()->whereKey($entry['modelId'])->exists()) {
                    throw new ModelNotFoundException;
                }

                $deptIdsToLock = array_values(array_unique(array_filter([
                    $expectedCurrentDeptId !== null ? (int) $expectedCurrentDeptId : null,
                    $canEditDepartment && $deptChanged && $resolvedTargetDepartmentId !== null ? (int) $resolvedTargetDepartmentId : null,
                ])));
                sort($deptIdsToLock, SORT_NUMERIC);

                // Lock order: departments (ascending id) -> employees.
                $lockedDepartments = $deptIdsToLock === []
                    ? collect()
                    : Department::query()
                        ->whereIn('id', $deptIdsToLock)
                        ->orderBy('id')
                        ->lockForUpdate()
                        ->get()
                        ->keyBy('id');

                /** @var Employee $locked */
                $locked = Employee::query()
                    ->with(['user:id,name,email,role,is_active', 'bankAccounts', 'departmentRef:id,name,is_active'])
                    ->withCount('activeBankAccounts')
                    ->whereKey($entry['modelId'])
                    ->lockForUpdate()
                    ->firstOrFail();

                $actualCurrentDeptId = $locked->department_id !== null ? (int) $locked->department_id : null;
                if ($actualCurrentDeptId !== ($expectedCurrentDeptId !== null ? (int) $expectedCurrentDeptId : null)
                    && $actualCurrentDeptId !== null
                    && ! $lockedDepartments->has($actualCurrentDeptId)) {
                    continue;
                }

                $snapshot = EmployeeGridBuilder::inlineSnapshot($locked);
                if (! GridInlineVersion::matches($entry['version'], $locked, $snapshot)) {
                    throw new GridInlineConflictException(
                        __('table.inline.conflict_message'),
                        $grid->mapEmployeeRow($locked, $request, $routePrefix, $canEditDepartment),
                    );
                }

                $nextNameCandidate = array_key_exists('name', $changes)
                    ? trim((string) ($changes['name'] ?? ''))
                    : (string) $locked->name;
                $statusCandidate = array_key_exists('status', $changes)
                    ? trim((string) ($changes['status'] ?? ''))
                    : ($locked->is_active ? 'active' : 'inactive');

                $validated = Validator::make([
                    'name' => $nextNameCandidate,
                    'status' => $statusCandidate,
                ], [
                    'name' => ['required', 'string', 'max:150'],
                    'status' => ['required', Rule::in(['active', 'inactive'])],
                ])->validate();

                $wasActive = (bool) $locked->is_active;
                $nextActive = $validated['status'] === 'active';
                $targetDeptId = ($canEditDepartment && $deptChanged)
                    ? $resolvedTargetDepartmentId
                    : $actualCurrentDeptId;
                $effectiveDept = $targetDeptId !== null ? $lockedDepartments->get($targetDeptId) : null;
                $isMovingDepartment = $canEditDepartment && $deptChanged && $targetDeptId !== $actualCurrentDeptId;

                if ($isMovingDepartment && (! $effectiveDept instanceof Department || ! $effectiveDept->is_active)) {
                    throw ValidationException::withMessages([
                        'department' => [__('departments.validation.department_invalid')],
                    ]);
                }

                if ($wasActive && ! $nextActive) {
                    try {
                        $departmentService->assertNotHead($locked);
                    } catch (BusinessRuleException $e) {
                        throw ValidationException::withMessages(['status' => [$e->getMessage()]]);
                    }
                }

                if (! $wasActive && $nextActive) {
                    if (! $effectiveDept instanceof Department) {
                        throw ValidationException::withMessages([
                            'status' => [__('departments.errors.cannot_activate_employee_without_department')],
                        ]);
                    }
                    if (! $effectiveDept->is_active) {
                        throw ValidationException::withMessages([
                            'status' => [__('departments.errors.cannot_activate_employee_inactive_department', ['department' => $effectiveDept->name])],
                        ]);
                    }
                }

                $beforeAttrs = [
                    'name' => $locked->name,
                    'is_active' => $wasActive,
                    'department_id' => $locked->department_id,
                    'department' => $locked->department,
                ];

                $updatePayload = [
                    'name' => $validated['name'],
                    'is_active' => $nextActive,
                ];
                if ($isMovingDepartment && $effectiveDept instanceof Department) {
                    $updatePayload['department_id'] = $effectiveDept->id;
                    $updatePayload['department'] = $effectiveDept->name;
                }

                $locked->update($updatePayload);

                if ($isMovingDepartment) {
                    $audit->record(
                        $locked,
                        'employee_department_changed',
                        $actor,
                        ['department_id' => $beforeAttrs['department_id'], 'department' => $beforeAttrs['department']],
                        ['department_id' => $locked->department_id, 'department' => $locked->department],
                    );
                }

                if ($wasActive !== $nextActive) {
                    $audit->record(
                        $locked,
                        $nextActive ? 'employee_activated' : 'employee_deactivated',
                        $actor,
                        ['is_active' => $wasActive],
                        ['is_active' => $nextActive],
                    );
                    $accounts->syncEmployeeActiveState($locked->fresh(), $actor);
                } elseif ($beforeAttrs['name'] !== $locked->name) {
                    $audit->record(
                        $locked,
                        'employee_updated',
                        $actor,
                        ['name' => $beforeAttrs['name']],
                        ['name' => $locked->name],
                    );
                }

                $updatedEmployee = $locked->fresh([
                    'user:id,name,email,role,is_active',
                    'bankAccounts',
                    'departmentRef:id,name,is_active',
                ]);
                $updatedEmployee?->loadCount('activeBankAccounts');
            }

            if (! $updatedEmployee instanceof Employee) {
                throw ValidationException::withMessages([
                    'department' => [__('departments.errors.target_inactive')],
                ]);
            }

            return $grid->mapEmployeeRow($updatedEmployee, $request, $routePrefix, $canEditDepartment);
        });
    }

    public function show(Request $request, Employee $employee, EmployeeBankAccountService $bankAccountService)
    {
        $employee->load(['user:id,name,email,role,is_active', 'bankAccounts', 'departmentRef:id,name,is_active']);

        $frozenClaimRows = GaClaim::query()
            ->where('employee_id', $employee->id)
            ->whereIn('status', GaClaim::FROZEN_BANK_STATUSES)
            ->get(['employee_bank_account_id']);

        $frozenAccountIds = [];
        $hasLegacyFrozen = false;
        foreach ($frozenClaimRows as $row) {
            if ($row->employee_bank_account_id !== null) {
                $frozenAccountIds[(int) $row->employee_bank_account_id] = true;
            } else {
                $hasLegacyFrozen = true;
            }
        }
        if ($hasLegacyFrozen) {
            $primary = $employee->bankAccounts->firstWhere('is_primary', true);
            if ($primary) {
                $frozenAccountIds[(int) $primary->id] = true;
            }
        }

        $activeBankCount = $employee->bankAccounts->where('is_active', true)->count();
        $duplicateWarnings = $bankAccountService->crossEmployeeDuplicatesFor($employee);
        $routePrefix = $this->routePrefix($request);
        $recordNav = PurchasingNavigation::recordWindowNavigation($routePrefix.'.index', $routePrefix.'.show', $employee->getRouteKey());

        return view('ga.employees.show', compact(
            'employee',
            'frozenAccountIds',
            'activeBankCount',
            'duplicateWarnings',
            'routePrefix',
            'recordNav'
        ));
    }

    public function store(Request $request, EmployeeAccountService $accounts, EmployeeBankAccountService $bankAccounts)
    {
        $rawAccountMode = $request->input('account_mode', EmployeeAccountService::MODE_NONE);
        $accountMode = is_string($rawAccountMode) ? $rawAccountMode : EmployeeAccountService::MODE_NONE;
        $allowedLinkRoles = EmployeeAccountService::linkableRolesFor($request->user());
        $resolvedDepartmentId = null;

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:150'],
            'npk' => ['nullable', 'string', 'max:40'],
            'department_id' => [
                'bail',
                'required',
                'string',
                function (string $attribute, mixed $value, callable $fail) use (&$resolvedDepartmentId): void {
                    if (! is_string($value)) {
                        return;
                    }

                    $decoded = HashidCodec::decode(trim($value));
                    if ($decoded === null || ! Department::query()->whereKey($decoded)->where('is_active', true)->exists()) {
                        $fail(__('departments.validation.department_invalid'));

                        return;
                    }

                    $resolvedDepartmentId = $decoded;
                },
            ],
            'bank_name' => ['required', 'string', 'max:100'],
            'account_number' => ['required', 'string', 'max:50'],
            'account_holder_name' => ['required', 'string', 'max:150'],
            'bank_label' => ['nullable', 'string', 'max:60'],
            'account_mode' => ['nullable', Rule::in([
                EmployeeAccountService::MODE_NONE,
                EmployeeAccountService::MODE_CREATE_NEW,
                EmployeeAccountService::MODE_LINK_EXISTING,
            ])],
            'account_email' => [
                'exclude_unless:account_mode,'.EmployeeAccountService::MODE_CREATE_NEW,
                Rule::requiredIf($accountMode === EmployeeAccountService::MODE_CREATE_NEW),
                'nullable',
                'string',
                'email',
                'max:255',
                'unique:users,email',
            ],
            'account_password' => [
                'exclude_unless:account_mode,'.EmployeeAccountService::MODE_CREATE_NEW,
                Rule::requiredIf($accountMode === EmployeeAccountService::MODE_CREATE_NEW),
                'nullable',
                'string',
                Password::defaults(),
                'confirmed',
            ],
            'linked_user_id' => [
                'exclude_unless:account_mode,'.EmployeeAccountService::MODE_LINK_EXISTING,
                Rule::requiredIf($accountMode === EmployeeAccountService::MODE_LINK_EXISTING),
                'nullable',
                'integer',
                Rule::exists('users', 'id')->where(fn ($q) => $q
                    ->whereIn('role', $allowedLinkRoles)
                    ->where('is_active', true)
                    ->where('account_status', User::ACCOUNT_STATUS_ACTIVE)),
                Rule::unique('employees', 'user_id'),
            ],
        ]);

        DB::transaction(function () use ($request, $validated, $resolvedDepartmentId, $accounts, $bankAccounts): void {
            // Lock order: departments -> employees.
            $lockedDepartment = Department::query()
                ->whereKey($resolvedDepartmentId)
                ->where('is_active', true)
                ->lockForUpdate()
                ->first();

            if (! $lockedDepartment instanceof Department) {
                throw ValidationException::withMessages([
                    'department_id' => __('departments.validation.department_invalid'),
                ]);
            }

            $employee = new Employee([
                'name' => $validated['name'],
                'npk' => filled($validated['npk'] ?? null) ? trim((string) $validated['npk']) : null,
                'department_id' => $lockedDepartment->id,
                'department' => $lockedDepartment->name,
                'bank_name' => trim((string) $validated['bank_name']),
                'account_number' => trim((string) $validated['account_number']),
                'account_holder_name' => trim((string) $validated['account_holder_name']),
                'is_active' => true,
            ]);
            $employee->skipInitialBankProvision = true;
            $employee->save();

            $bankAccounts->create($employee, [
                'bank_name' => $validated['bank_name'],
                'account_number' => $validated['account_number'],
                'account_holder_name' => $validated['account_holder_name'],
                'label' => $validated['bank_label'] ?? null,
            ], $request->user(), makePrimary: true);

            app(LocalFinanceAuditService::class)->record($employee, 'employee_created', $request->user(), null, $employee->toArray());

            $accounts->applyAccountConfiguration($employee, $validated, $request->user());
        });

        return redirect()
            ->route($this->routePrefix($request).'.index')
            ->with('success', __('ga.feedback.employee_added', ['name' => $validated['name']]));
    }

    public function update(
        Request $request,
        Employee $employee,
        EmployeeAccountService $accounts,
        EmployeeBankAccountService $bankAccounts,
        DepartmentService $departmentService,
    ) {
        $actor = $request->user();
        $canEditDepartment = $actor->isFinance() || $actor->isAdmin();
        if ($request->filled('_employee_modal')) {
            $request->merge(['_employee_modal' => 'edit_'.$employee->hash]);
        }
        $rawAccountMode = $request->input('account_mode', EmployeeAccountService::MODE_KEEP);
        $accountMode = is_string($rawAccountMode) ? $rawAccountMode : EmployeeAccountService::MODE_KEEP;
        $allowedLinkRoles = EmployeeAccountService::linkableRolesFor($actor);
        $resolvedTargetDepartmentId = $employee->department_id !== null ? (int) $employee->department_id : null;

        $departmentRule = $canEditDepartment
            ? [
                'bail',
                'required',
                'string',
                function (string $attribute, mixed $value, callable $fail) use ($employee, &$resolvedTargetDepartmentId): void {
                    if (! is_string($value)) {
                        return;
                    }

                    $decoded = HashidCodec::decode(trim($value));
                    if ($decoded === null) {
                        $fail(__('departments.validation.department_invalid'));

                        return;
                    }

                    $target = Department::query()->find($decoded);
                    if (! $target instanceof Department) {
                        $fail(__('departments.validation.department_invalid'));

                        return;
                    }

                    if ($decoded !== (int) $employee->department_id && ! $target->is_active) {
                        $fail(__('departments.validation.department_invalid'));

                        return;
                    }

                    $resolvedTargetDepartmentId = $decoded;
                },
            ]
            : [
                'bail',
                'nullable',
                'string',
                function (string $attribute, mixed $value, callable $fail) use ($employee): void {
                    if ($value === null || ! is_string($value) || trim($value) === '') {
                        return;
                    }

                    $decoded = HashidCodec::decode(trim($value));
                    if ($decoded === null || $decoded !== (int) $employee->department_id) {
                        $fail(__('departments.validation.ga_cannot_change_department'));
                    }
                },
            ];

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:150'],
            'npk' => ['nullable', 'string', 'max:40'],
            'department_id' => $departmentRule,
            'bank_name' => ['sometimes', 'required_with:account_number,account_holder_name', 'string', 'max:100'],
            'account_number' => ['sometimes', 'required_with:bank_name,account_holder_name', 'string', 'max:50'],
            'account_holder_name' => ['sometimes', 'required_with:bank_name,account_number', 'string', 'max:150'],
            'is_active' => ['required', 'boolean'],
            'account_mode' => ['nullable', Rule::in([
                EmployeeAccountService::MODE_KEEP,
                EmployeeAccountService::MODE_NONE,
                EmployeeAccountService::MODE_CREATE_NEW,
                EmployeeAccountService::MODE_LINK_EXISTING,
                EmployeeAccountService::MODE_UNLINK,
            ])],
            'account_email' => [
                'exclude_unless:account_mode,'.EmployeeAccountService::MODE_CREATE_NEW,
                Rule::requiredIf($accountMode === EmployeeAccountService::MODE_CREATE_NEW),
                'nullable',
                'string',
                'email',
                'max:255',
                'unique:users,email',
            ],
            'account_password' => [
                'exclude_unless:account_mode,'.EmployeeAccountService::MODE_CREATE_NEW,
                Rule::requiredIf($accountMode === EmployeeAccountService::MODE_CREATE_NEW),
                'nullable',
                'string',
                Password::defaults(),
                'confirmed',
            ],
            'linked_user_id' => [
                'exclude_unless:account_mode,'.EmployeeAccountService::MODE_LINK_EXISTING,
                Rule::requiredIf($accountMode === EmployeeAccountService::MODE_LINK_EXISTING),
                'nullable',
                'integer',
                Rule::exists('users', 'id')->where(fn ($q) => $q
                    ->whereIn('role', $allowedLinkRoles)
                    ->where('is_active', true)
                    ->where('account_status', User::ACCOUNT_STATUS_ACTIVE)),
                Rule::unique('employees', 'user_id')->ignore($employee->id),
            ],
        ]);

        // Defense-in-depth: block legacy free-text `department` tampering by GA.
        $rawLegacyDepartment = $request->input('department');
        if (! $canEditDepartment
            && $request->filled('department')
            && (! is_string($rawLegacyDepartment)
                || Department::normalizedKey($rawLegacyDepartment) !== Department::normalizedKey((string) $employee->department))) {
            throw ValidationException::withMessages([
                'department_id' => __('departments.validation.ga_cannot_change_department'),
            ]);
        }

        $hasBankFields = array_key_exists('bank_name', $validated)
            && array_key_exists('account_number', $validated)
            && array_key_exists('account_holder_name', $validated);

        $committed = false;
        for ($attempt = 0; $attempt < 2 && ! $committed; $attempt++) {
            $expectedCurrentDeptId = Employee::query()->whereKey($employee->id)->value('department_id');

            $committed = DB::transaction(function () use (
                $employee,
                $validated,
                $actor,
                $accounts,
                $bankAccounts,
                $departmentService,
                $hasBankFields,
                $canEditDepartment,
                $resolvedTargetDepartmentId,
                $accountMode,
                $expectedCurrentDeptId
            ): bool {
                $deptIdsToLock = array_values(array_unique(array_filter([
                    $expectedCurrentDeptId !== null ? (int) $expectedCurrentDeptId : null,
                    $canEditDepartment && $resolvedTargetDepartmentId !== null ? (int) $resolvedTargetDepartmentId : null,
                ])));
                sort($deptIdsToLock, SORT_NUMERIC);

                // Lock order: departments (ascending id) -> employees.
                $lockedDepartments = $deptIdsToLock === []
                    ? collect()
                    : Department::query()
                        ->whereIn('id', $deptIdsToLock)
                        ->orderBy('id')
                        ->lockForUpdate()
                        ->get()
                        ->keyBy('id');

                $locked = Employee::whereKey($employee->id)->lockForUpdate()->firstOrFail();

                $actualCurrentDeptId = $locked->department_id !== null ? (int) $locked->department_id : null;
                if ($actualCurrentDeptId !== ($expectedCurrentDeptId !== null ? (int) $expectedCurrentDeptId : null)
                    && $actualCurrentDeptId !== null
                    && ! $lockedDepartments->has($actualCurrentDeptId)) {
                    return false;
                }

                $wasActive = (bool) $locked->is_active;
                $nextActive = (bool) $validated['is_active'];

                $effectiveDeptId = $canEditDepartment
                    ? $resolvedTargetDepartmentId
                    : $actualCurrentDeptId;
                $effectiveDept = $effectiveDeptId !== null ? $lockedDepartments->get($effectiveDeptId) : null;
                $isMovingDepartment = $canEditDepartment && $effectiveDeptId !== $actualCurrentDeptId;

                if ($isMovingDepartment && (! $effectiveDept instanceof Department || ! $effectiveDept->is_active)) {
                    throw ValidationException::withMessages([
                        'department_id' => __('departments.validation.department_invalid'),
                    ]);
                }

                if ($wasActive && ! $nextActive) {
                    $departmentService->assertNotHead($locked);
                }

                if (! $wasActive && $nextActive) {
                    if (! $effectiveDept instanceof Department) {
                        throw new BusinessRuleException(__('departments.errors.cannot_activate_employee_without_department'));
                    }
                    if (! $effectiveDept->is_active) {
                        throw new BusinessRuleException(
                            __('departments.errors.cannot_activate_employee_inactive_department', ['department' => $effectiveDept->name])
                        );
                    }
                }

                $replacingHeadAccount = $locked->user_id !== null && (
                    in_array($accountMode, [
                        EmployeeAccountService::MODE_UNLINK,
                        EmployeeAccountService::MODE_NONE,
                        EmployeeAccountService::MODE_CREATE_NEW,
                    ], true)
                    || ($accountMode === EmployeeAccountService::MODE_LINK_EXISTING
                        && (int) ($validated['linked_user_id'] ?? 0) !== (int) $locked->user_id)
                );
                if ($replacingHeadAccount) {
                    $departmentService->assertNotHead($locked);
                }

                $beforeDepartment = [
                    'department_id' => $locked->department_id,
                    'department' => $locked->department,
                ];

                $updatePayload = [
                    'name' => $validated['name'],
                    'is_active' => $nextActive,
                ];
                if (array_key_exists('npk', $validated)) {
                    $updatePayload['npk'] = filled($validated['npk']) ? trim((string) $validated['npk']) : null;
                }

                if ($isMovingDepartment && $effectiveDept instanceof Department) {
                    $updatePayload['department_id'] = $effectiveDept->id;
                    $updatePayload['department'] = $effectiveDept->name;
                }

                $locked->update($updatePayload);

                if ($isMovingDepartment) {
                    app(LocalFinanceAuditService::class)->record(
                        $locked,
                        'employee_department_changed',
                        $actor,
                        $beforeDepartment,
                        [
                            'department_id' => $locked->department_id,
                            'department' => $locked->department,
                        ],
                    );
                }

                if ($hasBankFields) {
                    $primary = $locked->primaryBankAccount()->lockForUpdate()->first();
                    if ($primary) {
                        $bankAccounts->update($locked, $primary, [
                            'bank_name' => $validated['bank_name'],
                            'account_number' => $validated['account_number'],
                            'account_holder_name' => $validated['account_holder_name'],
                            'label' => $primary->label,
                        ], $actor);
                    } else {
                        $bankAccounts->create($locked, [
                            'bank_name' => $validated['bank_name'],
                            'account_number' => $validated['account_number'],
                            'account_holder_name' => $validated['account_holder_name'],
                        ], $actor, makePrimary: true);
                    }
                }

                $updated = $accounts->applyAccountConfiguration($locked->fresh(), $validated, $actor);
                if ($wasActive !== $nextActive) {
                    $accounts->syncEmployeeActiveState($updated, $actor);
                }

                return true;
            });
        }

        if (! $committed) {
            throw new BusinessRuleException(__('departments.errors.target_inactive'));
        }

        return redirect()
            ->route($this->routePrefix($request).'.index')
            ->with('success', __('ga.feedback.employee_updated', ['name' => $validated['name']]));
    }

    public function toggleStatus(
        Request $request,
        Employee $employee,
        EmployeeAccountService $accounts,
        DepartmentService $departmentService,
    ) {
        $validated = $request->validate([
            'target_active' => ['sometimes', 'required', 'boolean'],
        ]);
        $hasExplicitTarget = array_key_exists('target_active', $validated);

        $result = null;
        for ($attempt = 0; $attempt < 2 && $result === null; $attempt++) {
            $expectedDeptId = Employee::query()->whereKey($employee->id)->value('department_id');

            $result = DB::transaction(function () use (
                $employee,
                $request,
                $accounts,
                $departmentService,
                $hasExplicitTarget,
                $validated,
                $expectedDeptId
            ): ?array {
                // Lock order: departments -> employees.
                $lockedDepartment = $expectedDeptId !== null
                    ? Department::query()->whereKey($expectedDeptId)->lockForUpdate()->first()
                    : null;

                $locked = Employee::whereKey($employee->id)->lockForUpdate()->firstOrFail();

                $actualDeptId = $locked->department_id !== null ? (int) $locked->department_id : null;
                if ($actualDeptId !== ($expectedDeptId !== null ? (int) $expectedDeptId : null)) {
                    return null;
                }

                $beforeActive = (bool) $locked->is_active;
                $targetActive = $hasExplicitTarget
                    ? filter_var($validated['target_active'], FILTER_VALIDATE_BOOLEAN)
                    : ! $beforeActive;

                if ($hasExplicitTarget && $beforeActive === $targetActive) {
                    throw new BusinessRuleException(__($targetActive
                        ? 'ga.validation.employee_already_active'
                        : 'ga.validation.employee_already_inactive', ['name' => $locked->name]));
                }

                if ($beforeActive && ! $targetActive) {
                    $departmentService->assertNotHead($locked);
                }

                if (! $beforeActive && $targetActive) {
                    if (! $lockedDepartment instanceof Department) {
                        throw new BusinessRuleException(__('departments.errors.cannot_activate_employee_without_department'));
                    }
                    if (! $lockedDepartment->is_active) {
                        throw new BusinessRuleException(
                            __('departments.errors.cannot_activate_employee_inactive_department', ['department' => $lockedDepartment->name])
                        );
                    }
                }

                $locked->update(['is_active' => $targetActive]);
                app(LocalFinanceAuditService::class)->record(
                    $locked,
                    $targetActive ? 'employee_activated' : 'employee_deactivated',
                    $request->user(),
                    ['is_active' => $beforeActive],
                    ['is_active' => $targetActive]
                );
                $accounts->syncEmployeeActiveState($locked->fresh(), $request->user());

                return [
                    'is_active' => $targetActive,
                    'name' => $locked->name,
                ];
            });
        }

        if ($result === null) {
            throw new BusinessRuleException(__('departments.errors.cannot_activate_employee_without_department'));
        }

        return back(302, [], route($this->routePrefix($request).'.index'))->with(
            'success',
            __($result['is_active'] ? 'ga.feedback.employee_activated' : 'ga.feedback.employee_deactivated', [
                'name' => $result['name'],
            ])
        );
    }
}
