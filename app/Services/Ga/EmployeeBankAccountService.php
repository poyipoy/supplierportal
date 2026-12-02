<?php

namespace App\Services\Ga;

use App\Models\Employee;
use App\Models\EmployeeBankAccount;
use App\Models\User;
use App\Services\LocalInvoice\LocalFinanceAuditService;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class EmployeeBankAccountService
{
    public function __construct(
        private readonly LocalFinanceAuditService $audit,
    ) {}

    public function assertAuthorizedActor(?User $actor): void
    {
        if (! $actor?->is_active || (! $actor->isGa() && ! $actor->isAdmin() && ! $actor->isFinance())) {
            throw ValidationException::withMessages(['bank_name' => __('finance_controls.bank_actor')]);
        }
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function create(Employee $employee, array $data, User $actor, bool $makePrimary = false): EmployeeBankAccount
    {
        $this->assertAuthorizedActor($actor);
        $normalized = $this->normalizePayload($data);

        return DB::transaction(function () use ($employee, $normalized, $actor, $makePrimary): EmployeeBankAccount {
            /** @var Employee $lockedEmployee */
            $lockedEmployee = Employee::whereKey($employee->id)->lockForUpdate()->firstOrFail();

            $this->assertNoEmployeeDuplicate($lockedEmployee->id, $normalized['bank_name'], $normalized['account_number']);

            $hasExisting = EmployeeBankAccount::where('employee_id', $lockedEmployee->id)->lockForUpdate()->exists();
            $shouldBePrimary = ! $hasExisting || $makePrimary;

            if ($shouldBePrimary && $hasExisting) {
                $this->clearPrimarySlot($lockedEmployee->id);
            }

            try {
                /** @var EmployeeBankAccount $account */
                $account = EmployeeBankAccount::create([
                    'employee_id' => $lockedEmployee->id,
                    'bank_name' => $normalized['bank_name'],
                    'account_number' => $normalized['account_number'],
                    'account_holder_name' => $normalized['account_holder_name'],
                    'label' => $normalized['label'],
                    'is_primary' => $shouldBePrimary,
                    'primary_slot' => $shouldBePrimary ? 1 : null,
                    'is_active' => true,
                ]);
            } catch (QueryException $e) {
                if ($this->isUniqueConstraintViolation($e)) {
                    throw ValidationException::withMessages([
                        'account_number' => __('ga.bank_accounts.duplicate_per_employee'),
                    ]);
                }
                throw $e;
            }

            if ($shouldBePrimary) {
                $this->syncEmployeePrimaryMirror($lockedEmployee, $account);
            }

            $this->audit->record(
                $account,
                'employee_bank_account_created',
                $actor,
                null,
                $account->only(['bank_name', 'account_number', 'account_holder_name', 'label', 'is_primary', 'is_active']),
                ['employee_id' => $lockedEmployee->id]
            );

            return $account->fresh();
        });
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function update(Employee $employee, EmployeeBankAccount $bankAccount, array $data, User $actor): EmployeeBankAccount
    {
        $this->assertAuthorizedActor($actor);
        $normalized = $this->normalizePayload($data);

        return DB::transaction(function () use ($employee, $bankAccount, $normalized, $actor): EmployeeBankAccount {
            /** @var Employee $lockedEmployee */
            $lockedEmployee = Employee::whereKey($employee->id)->lockForUpdate()->firstOrFail();
            /** @var EmployeeBankAccount $locked */
            $locked = EmployeeBankAccount::whereKey($bankAccount->id)
                ->where('employee_id', $lockedEmployee->id)
                ->lockForUpdate()
                ->firstOrFail();

            $this->assertNoEmployeeDuplicate(
                $lockedEmployee->id,
                $normalized['bank_name'],
                $normalized['account_number'],
                $locked->id
            );

            $before = $locked->only(['bank_name', 'account_number', 'account_holder_name', 'label']);
            $bankFieldsChanged = $locked->bank_name !== $normalized['bank_name']
                || $locked->account_number !== $normalized['account_number']
                || $locked->account_holder_name !== $normalized['account_holder_name'];

            if ($bankFieldsChanged && $locked->hasFrozenClaims(lock: true)) {
                throw ValidationException::withMessages(['bank_name' => __('finance_controls.bank_frozen')]);
            }

            $locked->bankChangeActor = $actor;
            $locked->skipModelAudit = true;

            try {
                $locked->fill([
                    'bank_name' => $normalized['bank_name'],
                    'account_number' => $normalized['account_number'],
                    'account_holder_name' => $normalized['account_holder_name'],
                    'label' => $normalized['label'],
                ])->save();
            } catch (QueryException $e) {
                if ($this->isUniqueConstraintViolation($e)) {
                    throw ValidationException::withMessages([
                        'account_number' => __('ga.bank_accounts.duplicate_per_employee'),
                    ]);
                }
                throw $e;
            } finally {
                $locked->skipModelAudit = false;
            }

            $after = $locked->only(['bank_name', 'account_number', 'account_holder_name', 'label']);

            if ($locked->is_primary && $bankFieldsChanged) {
                $this->syncEmployeePrimaryMirror($lockedEmployee, $locked);
            }

            if ($before !== $after) {
                $this->audit->record(
                    $locked,
                    $bankFieldsChanged ? 'employee_bank_changed' : 'employee_bank_account_updated',
                    $actor,
                    $before,
                    $after,
                    ['employee_id' => $lockedEmployee->id]
                );
            }

            return $locked->fresh();
        });
    }

    public function setPrimary(Employee $employee, EmployeeBankAccount $bankAccount, User $actor): EmployeeBankAccount
    {
        $this->assertAuthorizedActor($actor);

        return DB::transaction(function () use ($employee, $bankAccount, $actor): EmployeeBankAccount {
            /** @var Employee $lockedEmployee */
            $lockedEmployee = Employee::whereKey($employee->id)->lockForUpdate()->firstOrFail();
            /** @var EmployeeBankAccount $target */
            $target = EmployeeBankAccount::whereKey($bankAccount->id)
                ->where('employee_id', $lockedEmployee->id)
                ->lockForUpdate()
                ->firstOrFail();

            if (! $target->is_active) {
                throw ValidationException::withMessages([
                    'bank_account' => __('ga.bank_accounts.cannot_set_inactive_primary'),
                ]);
            }

            if ($target->is_primary && (int) $target->primary_slot === 1) {
                $this->syncEmployeePrimaryMirror($lockedEmployee, $target);

                return $target;
            }

            $previousPrimary = EmployeeBankAccount::where('employee_id', $lockedEmployee->id)
                ->where('is_primary', true)
                ->lockForUpdate()
                ->first();

            $this->clearPrimarySlot($lockedEmployee->id);

            $target->fill([
                'is_primary' => true,
                'primary_slot' => 1,
            ])->save();

            $this->syncEmployeePrimaryMirror($lockedEmployee, $target);

            $this->audit->record(
                $target,
                'employee_primary_bank_changed',
                $actor,
                $previousPrimary?->only(['id', 'bank_name', 'account_number', 'account_holder_name']),
                $target->only(['id', 'bank_name', 'account_number', 'account_holder_name']),
                ['employee_id' => $lockedEmployee->id]
            );

            return $target->fresh();
        });
    }

    public function toggleActive(Employee $employee, EmployeeBankAccount $bankAccount, bool $targetActive, User $actor): EmployeeBankAccount
    {
        $this->assertAuthorizedActor($actor);

        return DB::transaction(function () use ($employee, $bankAccount, $targetActive, $actor): EmployeeBankAccount {
            /** @var Employee $lockedEmployee */
            $lockedEmployee = Employee::whereKey($employee->id)->lockForUpdate()->firstOrFail();
            /** @var EmployeeBankAccount $target */
            $target = EmployeeBankAccount::whereKey($bankAccount->id)
                ->where('employee_id', $lockedEmployee->id)
                ->lockForUpdate()
                ->firstOrFail();

            if ($target->is_active === $targetActive) {
                return $target;
            }

            if (! $targetActive) {
                if ($target->is_primary) {
                    throw ValidationException::withMessages([
                        'bank_account' => __('ga.bank_accounts.cannot_deactivate_primary'),
                    ]);
                }

                $otherActiveCount = EmployeeBankAccount::where('employee_id', $lockedEmployee->id)
                    ->where('id', '!=', $target->id)
                    ->where('is_active', true)
                    ->lockForUpdate()
                    ->count();

                if ($lockedEmployee->is_active && $otherActiveCount < 1) {
                    throw ValidationException::withMessages([
                        'bank_account' => __('ga.bank_accounts.cannot_deactivate_last'),
                    ]);
                }

                if ($target->hasFrozenClaims(lock: true)) {
                    throw ValidationException::withMessages([
                        'bank_account' => __('finance_controls.bank_frozen'),
                    ]);
                }
            }

            $before = ['is_active' => $target->is_active];
            $target->bankChangeActor = $actor;
            $target->skipModelAudit = true;

            try {
                $target->update(['is_active' => $targetActive]);
            } finally {
                $target->skipModelAudit = false;
            }

            $this->audit->record(
                $target,
                'employee_bank_account_status_changed',
                $actor,
                $before,
                ['is_active' => $target->is_active],
                ['employee_id' => $lockedEmployee->id]
            );

            return $target->fresh();
        });
    }

    /**
     * Non-blocking cross-employee duplicate lookup for visual audit warnings on Employee Detail.
     *
     * @return array<int, list<string>> Map of employee_bank_accounts.id => list of other employee names sharing (bank_name, account_number)
     */
    public function crossEmployeeDuplicatesFor(Employee $employee): array
    {
        $accounts = $employee->relationLoaded('bankAccounts')
            ? $employee->bankAccounts
            : $employee->bankAccounts()->get();

        if ($accounts->isEmpty()) {
            return [];
        }

        $pairs = $accounts
            ->map(static fn (EmployeeBankAccount $acc): array => [
                'bank_name' => trim((string) $acc->bank_name),
                'account_number' => trim((string) $acc->account_number),
            ])
            ->filter(static fn (array $p): bool => $p['bank_name'] !== '' && $p['account_number'] !== '')
            ->values();

        if ($pairs->isEmpty()) {
            return [];
        }

        $matches = EmployeeBankAccount::query()
            ->with('employee:id,name')
            ->where('employee_id', '!=', $employee->id)
            ->where(function ($query) use ($pairs): void {
                foreach ($pairs as $pair) {
                    $query->orWhere(function ($q) use ($pair): void {
                        $q->where('bank_name', $pair['bank_name'])
                            ->where('account_number', $pair['account_number']);
                    });
                }
            })
            ->get(['id', 'employee_id', 'bank_name', 'account_number']);

        $byKey = [];
        foreach ($matches as $match) {
            $key = strtolower(trim((string) $match->bank_name)).'|'.trim((string) $match->account_number);
            $otherName = trim((string) ($match->employee?->name ?? ''));
            if ($otherName !== '') {
                $byKey[$key][$otherName] = true;
            }
        }

        $warnings = [];
        foreach ($accounts as $acc) {
            $key = strtolower(trim((string) $acc->bank_name)).'|'.trim((string) $acc->account_number);
            if (! empty($byKey[$key])) {
                $warnings[$acc->id] = array_keys($byKey[$key]);
            }
        }

        return $warnings;
    }

    /**
     * Write-through mirror of the employee's Primary bank account onto employees.(bank_name, account_number, account_holder_name).
     */
    public function syncEmployeePrimaryMirror(Employee $lockedEmployee, EmployeeBankAccount $primary): void
    {
        $details = $primary->bankDetails();
        if ($lockedEmployee->bankDetails() === $details) {
            return;
        }

        $lockedEmployee->syncingPrimaryBankMirror = true;
        try {
            $lockedEmployee->fill($details)->save();
        } finally {
            $lockedEmployee->syncingPrimaryBankMirror = false;
        }
    }

    private function clearPrimarySlot(int $employeeId): void
    {
        EmployeeBankAccount::where('employee_id', $employeeId)
            ->where(function ($q): void {
                $q->where('is_primary', true)->orWhereNotNull('primary_slot');
            })
            ->lockForUpdate()
            ->update([
                'is_primary' => false,
                'primary_slot' => null,
            ]);
    }

    private function assertNoEmployeeDuplicate(int $employeeId, string $bankName, string $accountNumber, ?int $ignoreId = null): void
    {
        $query = EmployeeBankAccount::where('employee_id', $employeeId)
            ->whereRaw('LOWER(bank_name) = ?', [strtolower($bankName)])
            ->where('account_number', $accountNumber);

        if ($ignoreId !== null) {
            $query->where('id', '!=', $ignoreId);
        }

        if ($query->lockForUpdate()->exists()) {
            throw ValidationException::withMessages([
                'account_number' => __('ga.bank_accounts.duplicate_per_employee'),
            ]);
        }
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array{bank_name: string, account_number: string, account_holder_name: string, label: ?string}
     */
    private function normalizePayload(array $data): array
    {
        $bankName = trim((string) ($data['bank_name'] ?? ''));
        $accountNumber = trim((string) ($data['account_number'] ?? ''));
        $holderName = trim((string) ($data['account_holder_name'] ?? ''));
        $label = trim((string) ($data['label'] ?? ''));

        if ($bankName === '' || $accountNumber === '' || $holderName === '') {
            throw ValidationException::withMessages([
                'bank_name' => __('finance_controls.bank_incomplete'),
            ]);
        }

        return [
            'bank_name' => $bankName,
            'account_number' => $accountNumber,
            'account_holder_name' => $holderName,
            'label' => $label !== '' ? $label : null,
        ];
    }

    private function isUniqueConstraintViolation(QueryException $e): bool
    {
        $sqlState = (string) ($e->errorInfo[0] ?? $e->getCode());
        $driverCode = (int) ($e->errorInfo[1] ?? 0);

        return $sqlState === '23000' || $driverCode === 1062 || $driverCode === 19;
    }
}
