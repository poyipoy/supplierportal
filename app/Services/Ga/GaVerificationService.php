<?php

namespace App\Services\Ga;

use App\Enums\GaClaimStatus;
use App\Exceptions\BusinessRuleArgumentException;
use App\Exceptions\BusinessRuleException;
use App\Models\Department;
use App\Models\Employee;
use App\Models\EmployeeBankAccount;
use App\Models\GaClaim;
use App\Models\PaymentBatch;
use App\Models\PaymentGroup;
use App\Models\PaymentItem;
use App\Models\PaymentVoucher;
use App\Models\User;
use App\Services\LocalInvoice\LocalFinanceAuditService;
use App\Services\Payment\PaymentVoucherService;
use App\Support\BusinessTime;
use App\Support\Money;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

class GaVerificationService
{
    /**
     * Finance verifies GA claim supporting documents, locks bank snapshot, and auto-issues VC PaymentVoucher.
     */
    public function financeVerify(GaClaim $claim, User $financeActor, bool $approve, ?string $reason = null): GaClaim
    {
        if (! $financeActor->isFinance() && ! $financeActor->isAdmin()) {
            throw new BusinessRuleArgumentException(__('ga.validation.finance_role'));
        }

        if (! $approve && empty(trim((string) $reason))) {
            throw new BusinessRuleArgumentException(__('ga.validation.revision_reason'));
        }

        $voucherNumber = null;
        $cleanReason = trim((string) $reason);

        $updated = DB::transaction(function () use ($claim, $financeActor, $approve, $cleanReason, &$voucherNumber) {
            $employee = Employee::whereKey($claim->employee_id)->lockForUpdate()->firstOrFail();
            /** @var GaClaim $clm */
            $clm = GaClaim::where('id', $claim->id)->lockForUpdate()->firstOrFail();

            if (! in_array($clm->status, [GaClaim::STATUS_SUBMITTED, GaClaim::STATUS_BASIC_VERIFIED], true)) {
                throw new BusinessRuleException(__('ga.validation.basic_required'));
            }

            if ($clm->isAdvanceShortfall()) {
                throw new BusinessRuleException(__('ga.settlement.shortfall_managed_by_settlement'));
            }

            if ($approve) {
                $bankAccount = $this->resolveClaimBankAccount($clm, $employee, lock: true, requireActive: true);
                $approved = $this->approveClaimLocked(
                    clm: $clm,
                    employee: $employee,
                    bankAccount: $bankAccount,
                    actor: $financeActor,
                    event: 'approved',
                    reason: __('ga.history.approved'),
                    sourceDepartment: PaymentVoucher::departmentForUser($financeActor),
                );
                $clm = $approved['claim'];
                $voucherNumber = $approved['voucher']->voucher_number;
            } else {
                $clm = app(GaClaimStateEngine::class)->transition(
                    model: $clm,
                    target: GaClaimStatus::NEED_REVISION,
                    actor: $financeActor,
                    reason: $cleanReason,
                    metadata: [
                        'event' => 'revision_requested',
                        'from_status_override' => $clm->getOriginal('status'),
                        'attributes' => [
                            'revision_reason' => $cleanReason,
                        ],
                    ]
                );
            }

            return $clm->fresh(['paymentVoucher', 'employee.user', 'submitter']);
        });

        $claimService = app(GaClaimService::class);
        if ($approve && $voucherNumber !== null) {
            $claimService->notifyClaimantApproved($updated, $voucherNumber);
        } elseif (! $approve) {
            $claimService->notifyClaimantRevision($updated, $cleanReason);
        }

        return $updated;
    }

    /**
     * Atomically lock bank snapshot, transition a locked claim to READY_TO_PAY,
     * and auto-issue its linked VC PaymentVoucher inside an active DB transaction.
     *
     * @return array{claim: GaClaim, voucher: PaymentVoucher}
     */
    public function approveClaimLocked(
        GaClaim $clm,
        Employee $employee,
        ?EmployeeBankAccount $bankAccount,
        User $actor,
        string $event = 'approved',
        ?string $reason = null,
        ?string $sourceDepartment = null
    ): array {
        $this->assertCompleteBankAccount($employee, $bankAccount);
        /** @var EmployeeBankAccount $bankAccount */
        $now = BusinessTime::now();

        $clm = app(GaClaimStateEngine::class)->transition(
            model: $clm,
            target: GaClaimStatus::READY_TO_PAY,
            actor: $actor,
            reason: $reason ?: __('ga.history.approved'),
            metadata: [
                'event' => $event,
                'from_status_override' => $clm->getOriginal('status'),
                'attributes' => [
                    'employee_bank_account_id' => $bankAccount->id,
                    'finance_verified_by' => $actor->id,
                    'finance_verified_at' => $now,
                    'ready_to_pay_at' => $now,
                    'approved_bank_snapshot' => $bankAccount->bankDetails(),
                    'approved_bank_hash' => $bankAccount->bankFingerprint(),
                ],
            ]
        );

        $voucher = $this->issueApprovedClaimVoucher($clm, $employee, $bankAccount, $actor, $sourceDepartment);

        return [
            'claim' => $clm,
            'voucher' => $voucher,
        ];
    }

    public function issueApprovedClaimVoucher(
        GaClaim $claim,
        Employee $employee,
        EmployeeBankAccount $bankAccount,
        User $financeActor,
        ?string $sourceDepartment = null,
        string $initialStatus = PaymentVoucher::STATUS_FINAL,
        string $auditEvent = 'ga_claim_voucher_issued'
    ): PaymentVoucher {
        $existing = PaymentVoucher::where('ga_claim_id', $claim->id)->lockForUpdate()->first();
        if ($existing instanceof PaymentVoucher) {
            return $existing;
        }

        $numbers = app(PaymentVoucherService::class);
        $amount = Money::normalize($claim->amount);
        $bankDetails = $bankAccount->bankDetails();
        $descriptionParts = array_filter([
            GaClaim::claimTypeLabel((string) $claim->claim_type, 'en'),
            filled($claim->description) ? trim((string) $claim->description) : null,
        ]);

        $snapshotDepartmentId = $claim->department_id ?? $employee->department_id;
        $snapshotDepartmentName = $snapshotDepartmentId !== null
            ? (Department::query()->whereKey($snapshotDepartmentId)->value('name') ?? $employee->department)
            : $employee->department;

        $voucher = PaymentVoucher::create([
            'voucher_number' => $numbers->nextVoucherNumber(),
            'voucher_date' => BusinessTime::today()->toDateString(),
            'source_department' => $sourceDepartment ?? PaymentVoucher::departmentForUser($financeActor),
            'company_branch' => $claim->resolvedCompanyBranch(),
            'status' => $initialStatus,
            'payment_method' => PaymentVoucher::METHOD_BANK,
            'payee_type' => PaymentVoucher::PAYEE_EMPLOYEE,
            'payee_supplier_id' => null,
            'payee_employee_id' => $employee->id,
            'payee_department_id' => $snapshotDepartmentId,
            'ga_claim_id' => $claim->id,
            'payee_name_snapshot' => trim((string) $employee->name),
            'payee_department_snapshot' => trim((string) $snapshotDepartmentName),
            'bank_name_snapshot' => $bankDetails['bank_name'],
            'bank_account_snapshot' => $bankDetails['account_number'],
            'bank_account_holder_snapshot' => $bankDetails['account_holder_name'],
            'npwp_snapshot' => null,
            'reference_number' => $claim->claim_number,
            'description' => implode(' - ', $descriptionParts),
            'notes' => null,
            'dpp_amount' => $amount,
            'ppn_amount' => '0.00',
            'pph_amount' => '0.00',
            'bank_fee' => '0.00',
            'net_amount' => $amount,
            'terbilang_snapshot' => $numbers->terbilangFromDecimal($amount),
            'created_by' => $financeActor->id,
            'issued_at' => BusinessTime::now(),
        ]);

        app(LocalFinanceAuditService::class)->record(
            $voucher,
            $auditEvent,
            $financeActor,
            null,
            [
                'voucher_number' => $voucher->voucher_number,
                'status' => $voucher->status,
                'company_branch' => $voucher->company_branch,
                'ga_claim_id' => $claim->id,
                'claim_number' => $claim->claim_number,
            ]
        );

        return $voucher;
    }

    public function assertBankSnapshot(GaClaim $claim, Employee $employee, ?EmployeeBankAccount $lockedBankAccount = null): array
    {
        $bankAccount = $lockedBankAccount ?? $this->resolveClaimBankAccount($claim, $employee, lock: false, requireActive: true);
        $this->assertCompleteBankAccount($employee, $bankAccount);
        /** @var EmployeeBankAccount $bankAccount */
        $snapshot = $claim->approved_bank_snapshot;
        $canonical = is_array($snapshot) ? array_replace(array_fill_keys(Employee::BANK_FIELDS, ''), array_intersect_key($snapshot, array_flip(Employee::BANK_FIELDS))) : [];
        if (! is_array($snapshot) || count($snapshot) !== count(Employee::BANK_FIELDS) || in_array('', $canonical, true) || ! is_string($claim->approved_bank_hash)
            || ! hash_equals($bankAccount->bankFingerprint(), $claim->approved_bank_hash)
            || ! hash_equals(hash('sha256', json_encode($canonical, JSON_THROW_ON_ERROR)), $claim->approved_bank_hash)) {
            throw ValidationException::withMessages(['claim' => __('finance_controls.bank_snapshot')]);
        }

        // Detect out-of-band tampering on the employees primary mirror as well.
        if ($bankAccount->is_primary && (in_array('', $employee->bankDetails(), true) || ! hash_equals($employee->bankFingerprint(), $bankAccount->bankFingerprint()))) {
            throw ValidationException::withMessages(['claim' => __('finance_controls.bank_snapshot')]);
        }

        return $canonical;
    }

    public function reverifyBank(GaClaim $claim, User $actor): GaClaim
    {
        Gate::forUser($actor)->authorize('reverifyBank', $claim);

        return DB::transaction(function () use ($claim, $actor) {
            $employee = Employee::whereKey($claim->employee_id)->lockForUpdate()->firstOrFail();
            $locked = GaClaim::whereKey($claim->id)->lockForUpdate()->firstOrFail();
            Gate::forUser($actor)->authorize('reverifyBank', $locked);
            $reserved = PaymentItem::where('payable_type', GaClaim::class)->where('payable_id', $locked->id)
                ->where('status', PaymentItem::STATUS_ACTIVE)
                ->whereHas('group', fn ($group) => $group->where('status', PaymentGroup::STATUS_UNPAID)
                    ->whereHas('batch', fn ($batch) => $batch->whereIn('status', PaymentBatch::ACTIVE_STATUSES)))
                ->exists();
            if ($reserved || $locked->approved_bank_snapshot !== null || $locked->approved_bank_hash !== null) {
                throw ValidationException::withMessages(['claim' => __('finance_controls.bank_reverify')]);
            }
            $bankAccount = $this->resolveClaimBankAccount($locked, $employee, lock: true, requireActive: true);
            $this->assertCompleteBankAccount($employee, $bankAccount);
            /** @var EmployeeBankAccount $bankAccount */
            $before = $locked->only(['employee_bank_account_id', 'approved_bank_snapshot', 'approved_bank_hash', 'finance_verified_by', 'finance_verified_at']);
            $locked->update([
                'employee_bank_account_id' => $bankAccount->id,
                'approved_bank_snapshot' => $bankAccount->bankDetails(),
                'approved_bank_hash' => $bankAccount->bankFingerprint(),
                'finance_verified_by' => $actor->id,
                'finance_verified_at' => BusinessTime::now(),
            ]);
            app(LocalFinanceAuditService::class)->record($locked, 'ga_bank_reverified', $actor, $before, $locked->only(array_keys($before)));

            return $locked->fresh();
        });
    }

    private function resolveClaimBankAccount(GaClaim $claim, Employee $employee, bool $lock = false, bool $requireActive = true): ?EmployeeBankAccount
    {
        if ($claim->employee_bank_account_id !== null) {
            $query = EmployeeBankAccount::whereKey($claim->employee_bank_account_id)
                ->where('employee_id', $employee->id);
            if ($lock) {
                $query->lockForUpdate();
            }
            $account = $query->first();
        } else {
            $query = $employee->primaryBankAccount();
            if ($lock) {
                $query->lockForUpdate();
            }
            $account = $query->first();
        }

        if ($account === null) {
            return null;
        }

        if ($requireActive && ! $account->is_active) {
            return null;
        }

        return $account;
    }

    private function assertCompleteBankAccount(Employee $employee, ?EmployeeBankAccount $bankAccount): void
    {
        if (! $employee->is_active || $bankAccount === null || ! $bankAccount->is_active || ! $bankAccount->hasCompleteBankDetails()) {
            throw ValidationException::withMessages(['claim' => __('finance_controls.bank_snapshot')]);
        }
    }
}
