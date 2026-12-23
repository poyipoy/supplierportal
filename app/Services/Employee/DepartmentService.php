<?php

namespace App\Services\Employee;

use App\Exceptions\BusinessRuleException;
use App\Models\Department;
use App\Models\Employee;
use App\Models\MasterDataAuditLog;
use App\Models\User;
use App\Services\LocalInvoice\LocalFinanceAuditService;
use App\Services\Materials\DeletionOutcome;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Throwable;

class DepartmentService
{
    public function __construct(
        private readonly LocalFinanceAuditService $financeAudit,
    ) {}

    public function create(string $name, ?int $headEmployeeId, User $actor, ?string $deptHeadApprovalMode = null): Department
    {
        $normalized = Department::normalizeName($name);
        if ($normalized === '') {
            throw ValidationException::withMessages([
                'name' => __('departments.validation.name_required'),
            ]);
        }

        try {
            return DB::transaction(function () use ($normalized, $headEmployeeId, $actor, $deptHeadApprovalMode): Department {
                $duplicate = Department::query()
                    ->whereRaw('LOWER(name) = ?', [Department::normalizedKey($normalized)])
                    ->lockForUpdate()
                    ->exists();

                if ($duplicate) {
                    throw ValidationException::withMessages([
                        'name' => __('departments.validation.name_taken'),
                    ]);
                }

                if ($headEmployeeId !== null) {
                    $head = Employee::query()
                        ->with('user')
                        ->whereKey($headEmployeeId)
                        ->lockForUpdate()
                        ->first();

                    $this->assertEligibleHead($head);
                }

                $resolvedMode = ($actor->isFinance() || $actor->isAdmin())
                    && $deptHeadApprovalMode !== null
                    && in_array($deptHeadApprovalMode, Department::DEPT_HEAD_MODES, true)
                    ? $deptHeadApprovalMode
                    : Department::DEPT_HEAD_MODE_DEFAULT;

                $department = Department::create([
                    'name' => $normalized,
                    'head_employee_id' => $headEmployeeId,
                    'dept_head_approval_mode' => $resolvedMode,
                    'is_active' => true,
                    'created_by' => $actor->id,
                    'updated_by' => $actor->id,
                ]);

                MasterDataAuditLog::record($department, MasterDataAuditLog::CREATED, null, $department->getAttributes(), $actor);

                return $department;
            });
        } catch (QueryException $exception) {
            if ($this->isUniqueViolation($exception)) {
                throw ValidationException::withMessages([
                    'name' => __('departments.validation.name_taken'),
                ]);
            }

            throw $exception;
        }
    }

    public function update(
        Department $department,
        string $name,
        ?int $headEmployeeId,
        User $actor,
        ?string $deptHeadApprovalMode = null,
        bool $skipUnchangedHeadValidation = false,
    ): Department {
        $normalized = Department::normalizeName($name);
        if ($normalized === '') {
            throw ValidationException::withMessages([
                'name' => __('departments.validation.name_required'),
            ]);
        }

        try {
            return DB::transaction(function () use ($department, $normalized, $headEmployeeId, $actor, $deptHeadApprovalMode, $skipUnchangedHeadValidation): Department {
                // Lock order: departments first, then employees.
                $locked = Department::query()
                    ->whereKey($department->id)
                    ->lockForUpdate()
                    ->firstOrFail();

                $duplicate = Department::query()
                    ->where('id', '!=', $locked->id)
                    ->whereRaw('LOWER(name) = ?', [Department::normalizedKey($normalized)])
                    ->lockForUpdate()
                    ->exists();

                if ($duplicate) {
                    throw ValidationException::withMessages([
                        'name' => __('departments.validation.name_taken'),
                    ]);
                }

                $currentHeadId = $locked->head_employee_id !== null ? (int) $locked->head_employee_id : null;
                if ($headEmployeeId !== null && ! ($skipUnchangedHeadValidation && $headEmployeeId === $currentHeadId)) {
                    $head = Employee::query()
                        ->with('user')
                        ->whereKey($headEmployeeId)
                        ->lockForUpdate()
                        ->first();

                    $this->assertEligibleHead($head);
                }

                $before = $locked->getAttributes();
                $nameChanged = $locked->name !== $normalized;

                $updatePayload = [
                    'name' => $normalized,
                    'head_employee_id' => $headEmployeeId,
                    'updated_by' => $actor->id,
                ];
                if (($actor->isFinance() || $actor->isAdmin())
                    && $deptHeadApprovalMode !== null
                    && in_array($deptHeadApprovalMode, Department::DEPT_HEAD_MODES, true)) {
                    $updatePayload['dept_head_approval_mode'] = $deptHeadApprovalMode;
                }

                $locked->update($updatePayload);

                if ($nameChanged) {
                    Employee::query()
                        ->where('department_id', $locked->id)
                        ->update(['department' => $normalized]);
                }

                MasterDataAuditLog::record($locked, MasterDataAuditLog::UPDATED, $before, $locked->getAttributes(), $actor);

                return $locked;
            });
        } catch (QueryException $exception) {
            if ($this->isUniqueViolation($exception)) {
                throw ValidationException::withMessages([
                    'name' => __('departments.validation.name_taken'),
                ]);
            }

            throw $exception;
        }
    }

    public function setActive(Department $department, bool $isActive, User $actor): Department
    {
        return DB::transaction(function () use ($department, $isActive, $actor): Department {
            // Lock order: departments -> employees.
            $locked = Department::query()
                ->whereKey($department->id)
                ->lockForUpdate()
                ->firstOrFail();

            if (! $isActive) {
                $activeMembers = Employee::query()
                    ->where('department_id', $locked->id)
                    ->where('is_active', true)
                    ->lockForUpdate()
                    ->count();

                if ($activeMembers > 0) {
                    throw new BusinessRuleException(
                        __('departments.errors.cannot_deactivate_with_active_members', ['count' => $activeMembers])
                    );
                }
            }

            if ((bool) $locked->is_active === $isActive) {
                return $locked;
            }

            $before = $locked->getAttributes();
            $locked->update([
                'is_active' => $isActive,
                'updated_by' => $actor->id,
            ]);

            MasterDataAuditLog::record($locked, MasterDataAuditLog::STATUS_CHANGED, $before, $locked->getAttributes(), $actor);

            return $locked;
        });
    }

    /**
     * Two-phase guarded hard delete matching MasterDataDeletionService.
     */
    public function delete(Department $department, User $actor): DeletionOutcome
    {
        try {
            $outcome = DB::transaction(function () use ($department, $actor): DeletionOutcome {
                $locked = Department::query()
                    ->whereKey($department->id)
                    ->lockForUpdate()
                    ->firstOrFail();

                $counts = $this->referenceCounts($locked);

                if (array_sum($counts) > 0) {
                    return DeletionOutcome::refused($counts, 'referenced');
                }

                $before = $locked->getAttributes();
                $locked->delete();
                MasterDataAuditLog::record($locked, MasterDataAuditLog::DELETED, $before, null, $actor);

                return DeletionOutcome::deleted();
            });
        } catch (QueryException $exception) {
            if (! $this->isForeignKeyRestrict($exception)) {
                throw $exception;
            }

            $fresh = Department::query()->find($department->id) ?? $department;
            $outcome = DeletionOutcome::refused($this->referenceCounts($fresh), 'fk_restrict');
        }

        if (! $outcome->deleted) {
            $this->auditRefusal($department, $outcome, $actor);
        }

        return $outcome;
    }

    public function moveEmployee(Employee $employee, Department $targetDepartment, ?User $actor = null): Employee
    {
        for ($attempt = 0; $attempt < 2; $attempt++) {
            $expectedSourceId = Employee::query()->whereKey($employee->id)->value('department_id');

            $result = DB::transaction(function () use ($employee, $targetDepartment, $actor, $expectedSourceId): ?Employee {
                $deptIds = array_values(array_unique(array_filter([
                    $expectedSourceId !== null ? (int) $expectedSourceId : null,
                    (int) $targetDepartment->id,
                ])));
                sort($deptIds, SORT_NUMERIC);

                // Lock order: departments (ascending id) -> employees.
                $lockedDepartments = Department::query()
                    ->whereIn('id', $deptIds)
                    ->orderBy('id')
                    ->lockForUpdate()
                    ->get()
                    ->keyBy('id');

                $lockedEmployee = Employee::query()
                    ->whereKey($employee->id)
                    ->lockForUpdate()
                    ->firstOrFail();

                $actualSourceId = $lockedEmployee->department_id !== null ? (int) $lockedEmployee->department_id : null;
                if ($actualSourceId !== ($expectedSourceId !== null ? (int) $expectedSourceId : null)
                    && $actualSourceId !== null
                    && ! $lockedDepartments->has($actualSourceId)) {
                    return null;
                }

                $lockedTarget = $lockedDepartments->get($targetDepartment->id);
                if ($lockedTarget === null || ! $lockedTarget->is_active) {
                    throw new BusinessRuleException(__('departments.errors.target_inactive'));
                }

                if ($actualSourceId === (int) $lockedTarget->id) {
                    if ($lockedEmployee->department !== $lockedTarget->name) {
                        $lockedEmployee->department = $lockedTarget->name;
                        $lockedEmployee->save();
                    }

                    return $lockedEmployee;
                }

                $before = [
                    'department_id' => $lockedEmployee->department_id,
                    'department' => $lockedEmployee->department,
                ];

                $lockedEmployee->department_id = $lockedTarget->id;
                $lockedEmployee->department = $lockedTarget->name;
                $lockedEmployee->save();

                if ($actor !== null) {
                    $this->financeAudit->record(
                        $lockedEmployee,
                        'employee_department_changed',
                        $actor,
                        $before,
                        [
                            'department_id' => $lockedEmployee->department_id,
                            'department' => $lockedEmployee->department,
                        ],
                    );
                }

                return $lockedEmployee;
            });

            if ($result !== null) {
                return $result;
            }
        }

        throw new BusinessRuleException(__('departments.errors.target_inactive'));
    }

    public function assertEligibleHead(?Employee $employee): void
    {
        if ($employee === null || ! $employee->is_active || $employee->user_id === null) {
            throw ValidationException::withMessages([
                'head_employee_id' => __('departments.validation.head_ineligible'),
            ]);
        }

        $user = $employee->relationLoaded('user') ? $employee->user : $employee->user()->first();
        if ($user === null || ! $user->isAuthenticationEligible()) {
            throw ValidationException::withMessages([
                'head_employee_id' => __('departments.validation.head_ineligible'),
            ]);
        }
    }

    public function assertNotHead(Employee $employee): void
    {
        $headedNames = Department::query()
            ->where('head_employee_id', $employee->id)
            ->orderBy('name')
            ->pluck('name')
            ->all();

        if ($headedNames !== []) {
            throw new BusinessRuleException(
                __('departments.errors.employee_is_head', ['departments' => implode(', ', $headedNames)])
            );
        }
    }

    /**
     * Format a human-readable deletion refusal message from reference counts.
     *
     * @param  array<string, int>  $counts
     */
    public function formatDeleteRefusalMessage(array $counts): string
    {
        $parts = [];

        if (($counts['employees'] ?? 0) > 0) {
            $parts[] = __('departments.errors.ref_employees', ['count' => $counts['employees']]);
        }
        if (($counts['ga_claims'] ?? 0) > 0) {
            $parts[] = __('departments.errors.ref_ga_claims', ['count' => $counts['ga_claims']]);
        }
        if (($counts['payment_vouchers'] ?? 0) > 0) {
            $parts[] = __('departments.errors.ref_payment_vouchers', ['count' => $counts['payment_vouchers']]);
        }
        if (($counts['head'] ?? 0) > 0) {
            $parts[] = __('departments.errors.ref_head');
        }

        return __('departments.errors.delete_refused', ['details' => implode(', ', $parts)]);
    }

    /**
     * Active employees with an active, authentication-eligible portal account.
     *
     * @return Collection<int, Employee>
     */
    public function eligibleHeadCandidates(): Collection
    {
        return Employee::query()
            ->where('is_active', true)
            ->whereNotNull('user_id')
            ->whereHas('user', fn ($q) => $q
                ->where('is_active', true)
                ->where('account_status', User::ACCOUNT_STATUS_ACTIVE))
            ->with(['departmentRef:id,name', 'user:id,name,email,role,is_active,account_status'])
            ->orderBy('name')
            ->get(['id', 'user_id', 'name', 'department', 'department_id', 'is_active']);
    }

    /**
     * @return array<string, int>
     */
    protected function referenceCounts(Department $department): array
    {
        return [
            'employees' => DB::table('employees')->where('department_id', $department->id)->count(),
            'ga_claims' => DB::table('ga_claims')->where('department_id', $department->id)->count(),
            'payment_vouchers' => DB::table('payment_vouchers')->where('payee_department_id', $department->id)->count(),
            'head' => $department->head_employee_id !== null ? 1 : 0,
        ];
    }

    private function auditRefusal(Department $department, DeletionOutcome $outcome, User $actor): void
    {
        try {
            MasterDataAuditLog::record($department, MasterDataAuditLog::DELETE_REFUSED, null, [
                'reason' => $outcome->reason,
                'references' => $outcome->counts,
            ], $actor);
        } catch (Throwable $exception) {
            report($exception);
        }
    }

    private function isUniqueViolation(QueryException $exception): bool
    {
        return ($exception->errorInfo[0] ?? null) === '23000' && (int) ($exception->errorInfo[1] ?? 0) === 1062;
    }

    private function isForeignKeyRestrict(QueryException $exception): bool
    {
        return ($exception->errorInfo[0] ?? null) === '23000' && (int) ($exception->errorInfo[1] ?? 0) === 1451;
    }
}
