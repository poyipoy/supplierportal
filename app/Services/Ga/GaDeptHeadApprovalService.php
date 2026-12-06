<?php

namespace App\Services\Ga;

use App\Enums\GaClaimStatus;
use App\Exceptions\BusinessRuleArgumentException;
use App\Exceptions\BusinessRuleException;
use App\Models\Department;
use App\Models\Employee;
use App\Models\EmployeeBankAccount;
use App\Models\GaClaim;
use App\Models\PaymentVoucher;
use App\Models\User;
use App\Services\LocalInvoice\LocalFinanceAuditService;
use App\Services\LocalInvoice\MakerCheckerService;
use App\Support\BusinessTime;
use App\Support\FinanceConfigurationGuard;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Department Head approval workflow for Advance Payment requests.
 *
 * Canonical lock order (deadlock-free with DepartmentService & GA payment paths):
 * departments (id asc) -> employees (id asc) -> employee_bank_accounts -> ga_claims -> payment_vouchers.
 */
class GaDeptHeadApprovalService
{
    /**
     * Authoritative eligibility evaluation shared by Policy, Controller, and Service.
     *
     * @return array{allowed: bool, escalated: bool, actor_employee: ?Employee, reason: ?string}
     */
    public function evaluateDecisionAccess(User $actor, GaClaim $claim, ?Department $department = null): array
    {
        if (! $actor->isAuthenticationEligible() || $actor->isSupplier()) {
            return ['allowed' => false, 'escalated' => false, 'actor_employee' => null, 'reason' => 'inactive_or_supplier'];
        }

        if ($claim->isAdvanceShortfall() || ! $claim->isPendingDeptHead()) {
            return ['allowed' => false, 'escalated' => false, 'actor_employee' => null, 'reason' => 'invalid_claim_state'];
        }

        $actorEmployee = $actor->relationLoaded('employee')
            ? $actor->employee
            : $actor->employee()->first(['id', 'user_id', 'is_active', 'department_id']);

        $claimant = $claim->relationLoaded('employee')
            ? $claim->employee
            : $claim->employee()->first(['id', 'user_id', 'is_active']);

        $dept = $department ?? ($claim->relationLoaded('department')
            ? $claim->department
            : ($claim->department_id !== null ? $claim->department()->with('head.user')->first() : null));

        $escalated = $claim->requiresDeptHeadEscalation($dept);

        $isPayee = ($claim->payee_user_id !== null && (int) $claim->payee_user_id === (int) $actor->id)
            || ($actorEmployee !== null && (int) $actorEmployee->id === (int) $claim->employee_id)
            || ($claimant !== null && $claimant->user_id !== null && (int) $claimant->user_id === (int) $actor->id);

        // Finance users may directly approve or reject an escalated Dept Head claim (including
        // their own Finance Dept Head claim) without escalating to another Finance user. Non-Finance
        // payees and non-escalated claims keep strict payee Segregation of Duties.
        $allowFinanceDirectSelfEscalation = $isPayee
            && $escalated
            && $actor->isFinance();

        if ($isPayee && ! $allowFinanceDirectSelfEscalation) {
            return ['allowed' => false, 'escalated' => true, 'actor_employee' => $actorEmployee, 'reason' => 'self_approval'];
        }

        if ($escalated) {
            $allowed = $actor->isFinance() || $actor->isAdmin();

            return [
                'allowed' => $allowed,
                'escalated' => true,
                'actor_employee' => $actorEmployee,
                'reason' => $allowed ? null : 'escalation_requires_finance_or_admin',
            ];
        }

        $isCurrentValidHead = $dept !== null
            && $dept->is_active
            && $dept->hasValidHead()
            && $actorEmployee !== null
            && $actorEmployee->is_active
            && (int) $dept->head_employee_id === (int) $actorEmployee->id;

        return [
            'allowed' => $isCurrentValidHead,
            'escalated' => false,
            'actor_employee' => $actorEmployee,
            'reason' => $isCurrentValidHead ? null : 'not_department_head',
        ];
    }

    public function canDecide(User $actor, GaClaim $claim, ?Department $department = null): bool
    {
        return $this->evaluateDecisionAccess($actor, $claim, $department)['allowed'];
    }

    public function isMakerCheckerBlocked(User $actor, GaClaim $claim, ?Department $department = null): bool
    {
        return false;
    }

    /**
     * Approve a pending Advance Payment request: transitions claim to READY_TO_PAY
     * and finalizes its already-issued PENDING_APPROVAL PaymentVoucher atomically.
     */
    public function approve(GaClaim $claim, User $actor, ?string $notes = null, ?string $overrideReason = null): GaClaim
    {
        if (! $actor->isAuthenticationEligible() || $actor->isSupplier()) {
            throw new BusinessRuleArgumentException(__('ga.dept_head.unauthorized'));
        }

        $cleanNotes = filled($notes) ? trim((string) $notes) : null;
        $voucherNumber = null;
        $wasEscalated = false;
        $nextStage = 'drp';

        $updated = DB::transaction(function () use ($claim, $actor, $cleanNotes, &$voucherNumber, &$wasEscalated, &$nextStage): GaClaim {
            // Canonical lock order: departments -> employees (id asc) -> bank account -> ga_claims -> payment_vouchers.
            $department = $claim->department_id !== null
                ? Department::query()->whereKey($claim->department_id)->lockForUpdate()->first()
                : null;

            $actorEmployeeId = Employee::query()->where('user_id', $actor->id)->value('id');
            $employeeIds = array_values(array_unique(array_filter([
                (int) $claim->employee_id,
                $department?->head_employee_id !== null ? (int) $department->head_employee_id : null,
                $actorEmployeeId !== null ? (int) $actorEmployeeId : null,
            ])));
            sort($employeeIds);

            $lockedEmployees = Employee::query()
                ->with('user')
                ->whereIn('id', $employeeIds)
                ->orderBy('id')
                ->lockForUpdate()
                ->get()
                ->keyBy('id');

            /** @var Employee $claimant */
            $claimant = $lockedEmployees->get((int) $claim->employee_id)
                ?? Employee::query()->with('user')->whereKey($claim->employee_id)->lockForUpdate()->firstOrFail();

            if ($department !== null && $department->head_employee_id !== null && $lockedEmployees->has((int) $department->head_employee_id)) {
                $department->setRelation('head', $lockedEmployees->get((int) $department->head_employee_id));
            }
            if ($actorEmployeeId !== null && $lockedEmployees->has((int) $actorEmployeeId)) {
                $actor->setRelation('employee', $lockedEmployees->get((int) $actorEmployeeId));
            }

            $bankAccount = $claim->employee_bank_account_id !== null
                ? EmployeeBankAccount::query()
                    ->whereKey($claim->employee_bank_account_id)
                    ->where('employee_id', $claimant->id)
                    ->lockForUpdate()
                    ->first()
                : $claimant->primaryActiveBankAccount(lock: true);

            /** @var GaClaim $locked */
            $locked = GaClaim::query()->whereKey($claim->id)->lockForUpdate()->firstOrFail();
            $locked->setRelation('employee', $claimant);
            if ($department !== null) {
                $locked->setRelation('department', $department);
            }

            if ($locked->isAdvanceShortfall() || ! $locked->isPendingDeptHead()) {
                throw new BusinessRuleException(__('ga.dept_head.invalid_status', ['status' => (string) $locked->status]));
            }

            $access = $this->evaluateDecisionAccess($actor, $locked, $department);
            if (! $access['allowed']) {
                throw new AuthorizationException(
                    $access['reason'] === 'self_approval'
                        ? __('ga.dept_head.self_approval_forbidden')
                        : __('ga.dept_head.unauthorized')
                );
            }

            $wasEscalated = $access['escalated'];
            if ($wasEscalated) {
                app(MakerCheckerService::class)->assertActorsRecorded(
                    'dept_head_escalation',
                    $locked,
                    $actor,
                    [$locked->submitted_by],
                    requireActors: true
                );
            }

            /** @var PaymentVoucher|null $voucher */
            $voucher = PaymentVoucher::query()->where('ga_claim_id', $locked->id)->lockForUpdate()->first();
            if ($voucher instanceof PaymentVoucher && ! $voucher->isPendingApproval()) {
                throw new BusinessRuleException(__('ga.dept_head.voucher_invalid_state'));
            }

            $now = BusinessTime::now();
            $actorEmployee = $access['actor_employee'];
            $event = $wasEscalated ? 'dept_head_escalated_approved' : 'dept_head_approved';
            $historyNote = $cleanNotes ?? ($wasEscalated
                ? __('ga.history.dept_head_escalated_approved', ['actor' => $actor->name])
                : __('ga.history.dept_head_approved', ['actor' => $actor->name]));

            $result = $this->advanceFromDeptHeadLocked(
                locked: $locked,
                claimant: $claimant,
                bankAccount: $bankAccount,
                voucher: $voucher,
                actor: $actor,
                event: $event,
                historyNote: $historyNote,
                attributes: [
                    'dept_head_employee_id' => $wasEscalated ? null : $actorEmployee?->id,
                    'dept_head_approved_by' => $actor->id,
                    'dept_head_approved_at' => $now,
                    'dept_head_escalated' => $wasEscalated,
                ],
                auditEvent: 'ga_claim_dept_head_approved',
                auditExtra: [
                    'dept_head_approved_by' => $actor->id,
                    'dept_head_employee_id' => $wasEscalated ? null : $actorEmployee?->id,
                    'dept_head_escalated' => $wasEscalated,
                    'notes' => $cleanNotes,
                ],
                voucherAuditExtra: ['escalated' => $wasEscalated],
            );

            $voucherNumber = $result['voucher_number'];
            $nextStage = $result['next'];

            return $result['claim']->fresh(['paymentVoucher', 'employee.user', 'submitter', 'department', 'deptHeadApprover']);
        });

        $claimService = app(GaClaimService::class);
        $claimService->notifyClaimantDeptHeadApproved($updated, $voucherNumber ?? '-', $wasEscalated);
        if ($nextStage === 'ga') {
            $claimService->notifyGaPending($updated);
        } elseif ($nextStage === 'drp') {
            $claimService->notifyFinanceDrpReady($updated);
        }

        return $updated;
    }

    /**
     * Reject a pending Advance Payment request: atomically cancels claim (releasing the
     * open-advance lock) and voids its PENDING_APPROVAL PaymentVoucher with mandatory reason.
     */
    public function reject(GaClaim $claim, User $actor, string $reason, ?string $overrideReason = null): GaClaim
    {
        if (! $actor->isAuthenticationEligible() || $actor->isSupplier()) {
            throw new BusinessRuleArgumentException(__('ga.dept_head.unauthorized'));
        }

        $cleanReason = trim($reason);
        if ($cleanReason === '') {
            throw ValidationException::withMessages([
                'reason' => __('ga.dept_head.reject_reason_required'),
            ]);
        }

        $voucherNumber = null;

        $rejected = DB::transaction(function () use ($claim, $actor, $cleanReason, &$voucherNumber): GaClaim {
            // Canonical lock order: departments -> employees (id asc) -> ga_claims -> payment_vouchers.
            $department = $claim->department_id !== null
                ? Department::query()->whereKey($claim->department_id)->lockForUpdate()->first()
                : null;

            $actorEmployeeId = Employee::query()->where('user_id', $actor->id)->value('id');
            $employeeIds = array_values(array_unique(array_filter([
                (int) $claim->employee_id,
                $department?->head_employee_id !== null ? (int) $department->head_employee_id : null,
                $actorEmployeeId !== null ? (int) $actorEmployeeId : null,
            ])));
            sort($employeeIds);

            $lockedEmployees = Employee::query()
                ->with('user')
                ->whereIn('id', $employeeIds)
                ->orderBy('id')
                ->lockForUpdate()
                ->get()
                ->keyBy('id');

            /** @var Employee $claimant */
            $claimant = $lockedEmployees->get((int) $claim->employee_id)
                ?? Employee::query()->with('user')->whereKey($claim->employee_id)->lockForUpdate()->firstOrFail();

            if ($department !== null && $department->head_employee_id !== null && $lockedEmployees->has((int) $department->head_employee_id)) {
                $department->setRelation('head', $lockedEmployees->get((int) $department->head_employee_id));
            }
            if ($actorEmployeeId !== null && $lockedEmployees->has((int) $actorEmployeeId)) {
                $actor->setRelation('employee', $lockedEmployees->get((int) $actorEmployeeId));
            }

            /** @var GaClaim $locked */
            $locked = GaClaim::query()->whereKey($claim->id)->lockForUpdate()->firstOrFail();
            $locked->setRelation('employee', $claimant);
            if ($department !== null) {
                $locked->setRelation('department', $department);
            }

            if ($locked->isAdvanceShortfall() || ! $locked->isPendingDeptHead()) {
                throw new BusinessRuleException(__('ga.dept_head.invalid_status', ['status' => (string) $locked->status]));
            }

            $access = $this->evaluateDecisionAccess($actor, $locked, $department);
            if (! $access['allowed']) {
                throw new AuthorizationException(
                    $access['reason'] === 'self_approval'
                        ? __('ga.dept_head.self_approval_forbidden')
                        : __('ga.dept_head.unauthorized')
                );
            }

            $wasEscalated = $access['escalated'];
            if ($wasEscalated) {
                app(MakerCheckerService::class)->assertActorsRecorded(
                    'dept_head_escalation',
                    $locked,
                    $actor,
                    [$locked->submitted_by],
                    requireActors: true
                );
            }

            /** @var PaymentVoucher|null $voucher */
            $voucher = PaymentVoucher::query()->where('ga_claim_id', $locked->id)->lockForUpdate()->first();
            $now = BusinessTime::now();
            $actorEmployee = $access['actor_employee'];
            $event = $wasEscalated ? 'dept_head_escalated_rejected' : 'dept_head_rejected';

            $locked = app(GaClaimStateEngine::class)->transition(
                model: $locked,
                target: GaClaimStatus::CANCELLED,
                actor: $actor,
                reason: $cleanReason,
                metadata: [
                    'event' => $event,
                    'from_status_override' => GaClaim::STATUS_PENDING_DEPT_HEAD,
                    'attributes' => [
                        'dept_head_employee_id' => $wasEscalated ? null : $actorEmployee?->id,
                        'dept_head_rejected_by' => $actor->id,
                        'dept_head_rejected_at' => $now,
                        'dept_head_escalated' => $wasEscalated,
                    ],
                ]
            );

            $audit = app(LocalFinanceAuditService::class);
            if ($voucher instanceof PaymentVoucher && ($voucher->isPendingApproval() || $voucher->isFinal())) {
                $beforeVoucher = $voucher->only(['status', 'voided_by', 'voided_at', 'void_reason']);
                $voucher->update([
                    'status' => PaymentVoucher::STATUS_CANCELLED,
                    'voided_by' => $actor->id,
                    'voided_at' => $now,
                    'void_reason' => $cleanReason,
                ]);
                $voucherNumber = (string) $voucher->voucher_number;
                $audit->record($voucher, 'ga_claim_voucher_voided', $actor, $beforeVoucher, $voucher->only(array_keys($beforeVoucher)));
            }

            $audit->record(
                $locked,
                'ga_claim_dept_head_rejected',
                $actor,
                ['status' => GaClaim::STATUS_PENDING_DEPT_HEAD],
                [
                    'status' => GaClaim::STATUS_CANCELLED,
                    'dept_head_rejected_by' => $actor->id,
                    'dept_head_employee_id' => $locked->dept_head_employee_id,
                    'dept_head_escalated' => $wasEscalated,
                    'reason' => $cleanReason,
                ]
            );

            return $locked->fresh(['paymentVoucher', 'employee.user', 'submitter', 'department', 'deptHeadRejector']);
        });

        app(GaClaimService::class)->notifyClaimantDeptHeadRejected(
            $rejected,
            $voucherNumber ?? (string) $rejected->paymentVoucher?->voucher_number,
            $cleanReason
        );

        return $rejected;
    }

    /**
     * Scoped queue query for the Dept Head Approvals screen (pending or history tab).
     */
    public function scopedQueueQuery(User $actor, string $tab = 'pending'): Builder
    {
        $headedIds = $actor->headedActiveDepartmentIds();
        $actorEmployeeId = $actor->relationLoaded('employee')
            ? $actor->employee?->id
            : $actor->employee()->value('id');
        $isEscalationRole = $actor->isFinance() || $actor->isAdmin();

        $query = GaClaim::query()
            ->whereNull('advance_claim_id');

        if ($tab === 'history') {
            $query->where(function (Builder $sub): void {
                $sub->whereNotNull('dept_head_approved_at')
                    ->orWhereNotNull('dept_head_rejected_at');
            });

            $query->where(function (Builder $scope) use ($actor, $headedIds, $isEscalationRole): void {
                $scope->where('dept_head_approved_by', $actor->id)
                    ->orWhere('dept_head_rejected_by', $actor->id);

                if ($headedIds !== []) {
                    $scope->orWhereIn('department_id', $headedIds);
                }

                if ($isEscalationRole) {
                    $scope->orWhere('dept_head_escalated', true);
                }
            });

            return $query;
        }

        // Pending tab: strictly actionable PENDING_DEPT_HEAD claims.
        $query->where('status', GaClaim::STATUS_PENDING_DEPT_HEAD);

        // Enforce payee SoD for non-Finance users and for all non-escalated claims; Finance users
        // may directly decide escalated Dept Head claims (including Finance Dept Head self-claims).
        $applyPayeeExclusion = function (Builder $sub) use ($actor, $actorEmployeeId): void {
            $sub->where(function (Builder $notPayee) use ($actor): void {
                $notPayee->whereNull('payee_user_id')
                    ->orWhere('payee_user_id', '!=', $actor->id);
            });
            if ($actorEmployeeId !== null) {
                $sub->where('employee_id', '!=', (int) $actorEmployeeId);
            }
            $sub->whereDoesntHave('employee', fn (Builder $emp) => $emp->where('user_id', $actor->id));
        };

        if (! $actor->isFinance()) {
            $applyPayeeExclusion($query);
        }

        $query->where(function (Builder $scope) use ($headedIds, $isEscalationRole, $actor, $applyPayeeExclusion): void {
            $hasBranch = false;

            if ($headedIds !== []) {
                $hasBranch = true;
                $scope->where(function (Builder $normal) use ($headedIds, $actor, $applyPayeeExclusion): void {
                    if ($actor->isFinance()) {
                        $applyPayeeExclusion($normal);
                    }
                    $normal->whereIn('department_id', $headedIds)
                        ->where('dept_head_escalated', false)
                        ->whereNotExists(function ($exists): void {
                            $exists->selectRaw('1')
                                ->from('departments')
                                ->whereColumn('departments.id', 'ga_claims.department_id')
                                ->whereColumn('departments.head_employee_id', 'ga_claims.employee_id');
                        });
                });
            }

            if ($isEscalationRole) {
                $method = $hasBranch ? 'orWhere' : 'where';
                $hasBranch = true;
                $scope->{$method}(function (Builder $esc): void {
                    $esc->where('dept_head_escalated', true)
                        ->orWhereExists(function ($exists): void {
                            $exists->selectRaw('1')
                                ->from('departments')
                                ->whereColumn('departments.id', 'ga_claims.department_id')
                                ->whereColumn('departments.head_employee_id', 'ga_claims.employee_id');
                        });
                });
            }

            if (! $hasBranch) {
                $scope->whereRaw('1 = 0');
            }
        });

        return $query;
    }

    public function pendingCountFor(User $actor): int
    {
        if (! $actor->canAccessDeptHeadApprovals()) {
            return 0;
        }

        return $this->scopedQueueQuery($actor, 'pending')->count();
    }

    /**
     * Audited Finance/Admin bypass for existing PENDING_DEPT_HEAD claims (selective or bulk).
     * Releases claims directly to their next workflow stage (PENDING_GA, READY_TO_PAY + FINAL voucher,
     * or SUBMITTED) while enforcing Segregation of Duties (payee cannot bypass own claim).
     *
     * @param  list<int>  $claimIds
     * @return array{bypassed: list<GaClaim>, skipped: int}
     */
    public function bypassPendingClaims(array $claimIds, User $actor, string $reason): array
    {
        if (! $actor->isAuthenticationEligible() || (! $actor->isFinance() && ! $actor->isAdmin())) {
            throw new AuthorizationException(__('ga.validation.finance_role'));
        }

        $cleanReason = trim($reason);
        if ($cleanReason === '') {
            throw ValidationException::withMessages([
                'reason' => __('ga.approval_settings.validation.bypass_reason_required'),
            ]);
        }

        $ids = array_values(array_unique(array_filter(array_map('intval', $claimIds), static fn (int $id): bool => $id > 0)));
        if ($ids === []) {
            throw ValidationException::withMessages([
                'claim_ids' => __('ga.approval_settings.validation.bypass_selection_required'),
            ]);
        }
        sort($ids, SORT_NUMERIC);

        $notifications = [];

        $result = DB::transaction(function () use ($ids, $actor, $cleanReason, &$notifications): array {
            $preview = GaClaim::query()
                ->whereIn('id', $ids)
                ->get(['id', 'department_id', 'employee_id', 'employee_bank_account_id']);

            $deptIds = $preview->pluck('department_id')->filter()->map(fn ($v) => (int) $v)->unique()->sort()->values()->all();
            $empIds = $preview->pluck('employee_id')->filter()->map(fn ($v) => (int) $v)->unique()->sort()->values()->all();
            $bankIds = $preview->pluck('employee_bank_account_id')->filter()->map(fn ($v) => (int) $v)->unique()->sort()->values()->all();

            // Canonical lock order: departments -> employees -> employee_bank_accounts -> ga_claims -> payment_vouchers.
            if ($deptIds !== []) {
                Department::query()->whereIn('id', $deptIds)->orderBy('id')->lockForUpdate()->get();
            }
            $lockedEmployees = $empIds !== []
                ? Employee::query()->with('user')->whereIn('id', $empIds)->orderBy('id')->lockForUpdate()->get()->keyBy('id')
                : collect();
            $lockedBanks = $bankIds !== []
                ? EmployeeBankAccount::query()->whereIn('id', $bankIds)->orderBy('id')->lockForUpdate()->get()->keyBy('id')
                : collect();

            $lockedClaims = GaClaim::query()->whereIn('id', $ids)->orderBy('id')->lockForUpdate()->get();
            $lockedVouchers = PaymentVoucher::query()->whereIn('ga_claim_id', $ids)->orderBy('id')->lockForUpdate()->get()->keyBy('ga_claim_id');

            $actorEmployeeId = Employee::query()->where('user_id', $actor->id)->value('id');
            $bypassed = [];
            $skipped = 0;

            foreach ($lockedClaims as $locked) {
                if ($locked->isAdvanceShortfall() || ! $locked->isPendingDeptHead()) {
                    $skipped++;

                    continue;
                }

                /** @var Employee $claimant */
                $claimant = $lockedEmployees->get((int) $locked->employee_id)
                    ?? Employee::query()->with('user')->whereKey($locked->employee_id)->lockForUpdate()->firstOrFail();

                // Segregation of Duties: payee cannot bypass their own claim.
                if (
                    ($locked->payee_user_id !== null && (int) $locked->payee_user_id === (int) $actor->id)
                    || ($actorEmployeeId !== null && (int) $actorEmployeeId === (int) $locked->employee_id)
                    || ($claimant->user_id !== null && (int) $claimant->user_id === (int) $actor->id)
                ) {
                    throw new AuthorizationException(__('ga.dept_head.self_approval_forbidden'));
                }

                $bankAccount = $locked->employee_bank_account_id !== null
                    ? $lockedBanks->get((int) $locked->employee_bank_account_id)
                    : $claimant->primaryActiveBankAccount(lock: true);

                /** @var PaymentVoucher|null $voucher */
                $voucher = $lockedVouchers->get($locked->id);
                if ($voucher instanceof PaymentVoucher && ! $voucher->isPendingApproval()) {
                    throw new BusinessRuleException(__('ga.dept_head.voucher_invalid_state'));
                }

                $outcome = $this->advanceFromDeptHeadLocked(
                    locked: $locked,
                    claimant: $claimant,
                    bankAccount: $bankAccount,
                    voucher: $voucher,
                    actor: $actor,
                    event: 'dept_head_bypassed',
                    historyNote: __('ga.history.dept_head_bypassed', ['actor' => $actor->name, 'reason' => $cleanReason]),
                    attributes: [],
                    auditEvent: 'ga_claim_dept_head_bypassed',
                    auditExtra: ['reason' => $cleanReason, 'bypassed_by' => $actor->id],
                    voucherAuditExtra: ['bypassed' => true],
                );

                $fresh = $outcome['claim']->fresh(['paymentVoucher', 'employee.user', 'submitter', 'department']);
                $bypassed[] = $fresh;
                $notifications[] = [
                    'claim' => $fresh,
                    'next' => $outcome['next'],
                    'reason' => $cleanReason,
                ];
            }

            return [
                'bypassed' => $bypassed,
                'skipped' => $skipped + max(0, count($ids) - $lockedClaims->count()),
            ];
        });

        $claimService = app(GaClaimService::class);
        foreach ($notifications as $item) {
            /** @var GaClaim $itemClaim */
            $itemClaim = $item['claim'];
            $claimService->notifyClaimantEvent(
                $itemClaim,
                'ga_claim.dept_head_bypassed',
                'ga-claim:dept-head-bypassed:'.$itemClaim->id,
                'ga.notifications.dept_head_bypassed_title',
                'ga.notifications.dept_head_bypassed_body',
                ['number' => (string) $itemClaim->claim_number, 'reason' => (string) $item['reason']],
                'fast-forward'
            );
            if ($item['next'] === 'ga') {
                $claimService->notifyGaPending($itemClaim);
            } elseif ($item['next'] === 'drp') {
                $claimService->notifyFinanceDrpReady($itemClaim);
            }
        }

        return $result;
    }

    /**
     * Advance a locked PENDING_DEPT_HEAD claim to its next valid workflow stage:
     *  - PENDING_GA when GA approval is required (voucher stays PENDING_APPROVAL if issued)
     *  - READY_TO_PAY + FINAL voucher when a pending voucher exists and GA approval is not required
     *  - SUBMITTED when no voucher exists and GA approval is not required
     *
     * @param  array<string, mixed>  $attributes
     * @param  array<string, mixed>  $auditExtra
     * @param  array<string, mixed>  $voucherAuditExtra
     * @return array{claim: GaClaim, next: string, voucher_number: ?string}
     */
    private function advanceFromDeptHeadLocked(
        GaClaim $locked,
        Employee $claimant,
        ?EmployeeBankAccount $bankAccount,
        ?PaymentVoucher $voucher,
        User $actor,
        string $event,
        string $historyNote,
        array $attributes,
        string $auditEvent,
        array $auditExtra = [],
        array $voucherAuditExtra = [],
    ): array {
        $now = BusinessTime::now();
        $needsGa = GaClaim::requiresGaApproval((string) $locked->claim_type, $locked->advance_claim_id);
        $audit = app(LocalFinanceAuditService::class);
        $voucherNumber = $voucher?->voucher_number;

        if ($needsGa) {
            $locked = app(GaClaimStateEngine::class)->transition(
                model: $locked,
                target: GaClaimStatus::PENDING_GA,
                actor: $actor,
                reason: $historyNote,
                metadata: [
                    'event' => $event,
                    'from_status_override' => GaClaim::STATUS_PENDING_DEPT_HEAD,
                    'attributes' => $attributes,
                ]
            );

            $audit->record($locked, $auditEvent, $actor, ['status' => GaClaim::STATUS_PENDING_DEPT_HEAD], [
                'status' => GaClaim::STATUS_PENDING_GA,
                'voucher_number' => $voucherNumber,
                ...$auditExtra,
            ]);

            return ['claim' => $locked, 'next' => 'ga', 'voucher_number' => $voucherNumber];
        }

        if ($voucher instanceof PaymentVoucher) {
            // Re-verify locked destination bank integrity and claim ceiling before unlocking DRP eligibility.
            app(GaVerificationService::class)->assertBankSnapshot($locked, $claimant, $bankAccount);
            app(FinanceConfigurationGuard::class)->amount((string) $locked->amount, 'ga_claim_max_amount', 'amount', '0.01');

            $locked = app(GaClaimStateEngine::class)->transition(
                model: $locked,
                target: GaClaimStatus::READY_TO_PAY,
                actor: $actor,
                reason: $historyNote,
                metadata: [
                    'event' => $event,
                    'from_status_override' => GaClaim::STATUS_PENDING_DEPT_HEAD,
                    'attributes' => [
                        ...$attributes,
                        'ready_to_pay_at' => $now,
                    ],
                ]
            );

            $beforeVoucher = $voucher->only(['status']);
            $voucher->update(['status' => PaymentVoucher::STATUS_FINAL]);
            $voucherNumber = (string) $voucher->voucher_number;

            $audit->record($locked, $auditEvent, $actor, ['status' => GaClaim::STATUS_PENDING_DEPT_HEAD], [
                'status' => GaClaim::STATUS_READY_TO_PAY,
                'voucher_number' => $voucherNumber,
                ...$auditExtra,
            ]);
            $audit->record(
                $voucher,
                'ga_claim_voucher_finalized',
                $actor,
                $beforeVoucher,
                ['status' => PaymentVoucher::STATUS_FINAL],
                ['ga_claim_id' => $locked->id, ...$voucherAuditExtra]
            );

            return ['claim' => $locked, 'next' => 'drp', 'voucher_number' => $voucherNumber];
        }

        $locked = app(GaClaimStateEngine::class)->transition(
            model: $locked,
            target: GaClaimStatus::SUBMITTED,
            actor: $actor,
            reason: $historyNote,
            metadata: [
                'event' => $event,
                'from_status_override' => GaClaim::STATUS_PENDING_DEPT_HEAD,
                'attributes' => $attributes,
            ]
        );

        $audit->record($locked, $auditEvent, $actor, ['status' => GaClaim::STATUS_PENDING_DEPT_HEAD], [
            'status' => GaClaim::STATUS_SUBMITTED,
            'voucher_number' => null,
            ...$auditExtra,
        ]);

        return ['claim' => $locked, 'next' => 'finance', 'voucher_number' => null];
    }
}
