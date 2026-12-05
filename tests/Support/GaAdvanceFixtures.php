<?php

namespace Tests\Support;

use App\Models\Department;
use App\Models\Employee;
use App\Models\GaAdvanceSettlement;
use App\Models\GaClaim;
use App\Models\User;
use App\Services\Ga\GaAdvanceSettlementService;
use App\Services\Ga\GaClaimService;
use App\Services\Ga\GaDeptHeadApprovalService;
use App\Services\Payment\PaymentBatchService;
use App\Services\Payment\PaymentExecutionService;

/**
 * Advance Payment requests driven through the real services. An employee may hold only one
 * open advance, so every advance gets its own employee. Call Storage::fake('private') and
 * bootAdvanceFixtures() in setUp().
 */
trait GaAdvanceFixtures
{
    protected User $advanceFinance;

    protected User $advanceDeptHeadUser;

    protected Department $advanceDepartment;

    private int $advanceEmployeeSequence = 0;

    protected function bootAdvanceFixtures(string $departmentName = 'Sales'): void
    {
        $this->advanceFinance = $this->advanceUser('finance');
        $this->advanceDeptHeadUser = $this->advanceUser('employee');
        $this->advanceDepartment = Department::create(['name' => $departmentName, 'is_active' => true]);
        $head = Employee::create([
            'user_id' => $this->advanceDeptHeadUser->id,
            'name' => 'Hendra Dept Head',
            'department' => $departmentName,
            'department_id' => $this->advanceDepartment->id,
            'bank_name' => 'BANK BCA',
            'account_number' => '5270884400',
            'account_holder_name' => 'Hendra Dept Head',
            'is_active' => true,
        ]);
        $this->advanceDepartment->update(['head_employee_id' => $head->id]);
    }

    protected function advanceUser(string $role): User
    {
        return User::factory()->create([
            'role' => $role,
            'is_active' => true,
            'account_status' => User::ACCOUNT_STATUS_ACTIVE,
            'must_change_password' => false,
        ]);
    }

    /**
     * @return array{0: User, 1: Employee}
     */
    protected function advanceEmployee(string $name, ?Department $department = null): array
    {
        $department ??= $this->advanceDepartment;
        $user = $this->advanceUser('employee');
        $sequence = ++$this->advanceEmployeeSequence;
        $employee = Employee::create([
            'user_id' => $user->id,
            'name' => $name,
            'department' => $department->name,
            'department_id' => $department->id,
            'bank_name' => 'BANK BCA',
            'account_number' => '52708845'.str_pad((string) $sequence, 2, '0', STR_PAD_LEFT),
            'account_holder_name' => $name,
            'is_active' => true,
        ]);

        return [$user, $employee];
    }

    protected function requestAdvance(User $user, string $category = GaClaim::ADVANCE_PERSONAL, string $amount = '1000000.00'): GaClaim
    {
        return app(GaClaimService::class)->submitClaim($user, [
            'claim_type' => GaClaim::TYPE_ADVANCE_PAYMENT,
            'advance_category' => $category,
            'claim_date' => '2026-11-24',
            'amount' => $amount,
            'description' => 'Uang muka kunjungan customer Karawang',
        ]);
    }

    protected function approveAdvance(GaClaim $claim): GaClaim
    {
        return app(GaDeptHeadApprovalService::class)->approve($claim, $this->advanceDeptHeadUser)->fresh();
    }

    protected function disburseThroughDrp(GaClaim $claim, string $transferDate = '2026-11-28'): GaClaim
    {
        $batches = app(PaymentBatchService::class);
        $batch = $batches->finalizeBatch($batches->createGaBatch($this->advanceFinance, [$claim->id]), $this->advanceFinance);
        app(PaymentExecutionService::class)->markGroupPaid($batch->groups->firstOrFail(), [
            'transfer_reference' => 'TRF-ADV-'.$claim->id,
            'transfer_date' => $transferDate,
        ], $this->advanceFinance);

        return $claim->fresh();
    }

    protected function disbursedAdvance(User $user, string $category = GaClaim::ADVANCE_PERSONAL, string $amount = '1000000.00', string $transferDate = '2026-11-28'): GaClaim
    {
        return $this->disburseThroughDrp($this->approveAdvance($this->requestAdvance($user, $category, $amount)), $transferDate);
    }

    /**
     * Submits a Personal settlement with the inputs its derived outcome requires.
     *
     * @param  array<string, mixed>  $extra
     */
    protected function submitSettlement(User $user, GaClaim $advance, string $realization, array $extra = []): GaAdvanceSettlement
    {
        $outcome = GaAdvanceSettlementService::outcomeFor((string) $advance->amount, $realization);
        $data = ['realization_amount' => $realization] + $extra;
        $uploads = ['settlement_receipt' => [NativeFileFixtures::upload('nota.pdf', 20)]];

        if ($outcome === GaAdvanceSettlement::OUTCOME_REFUND) {
            $data['refund_transfer_date'] ??= '2026-11-29';
            $uploads['refund_proof'] = [NativeFileFixtures::upload('bukti-transfer.pdf', 20)];
        }
        if ($outcome === GaAdvanceSettlement::OUTCOME_SHORTFALL) {
            $data['shortfall_bank_account_id'] ??= (int) $advance->employee->activeBankAccounts()->value('id');
        }

        return app(GaAdvanceSettlementService::class)->submit($user, $advance, $data, $uploads);
    }
}
