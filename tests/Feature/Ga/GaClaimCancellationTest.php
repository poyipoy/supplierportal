<?php

namespace Tests\Feature\Ga;

use App\Exceptions\BusinessRuleException;
use App\Models\Employee;
use App\Models\GaClaim;
use App\Models\LocalFinanceAuditLog;
use App\Models\PaymentVoucher;
use App\Models\User;
use App\Services\Ga\GaClaimCancellationService;
use App\Services\Ga\GaClaimService;
use App\Services\Payment\PaymentBatchService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class GaClaimCancellationTest extends TestCase
{
    use RefreshDatabase;

    private User $finance;

    private User $purchasing;

    private User $employeeUser;

    private Employee $employee;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('private');

        $this->finance = $this->user('finance');
        $this->purchasing = $this->user('purchasing');
        $this->employeeUser = $this->user('employee');
        $this->employee = Employee::create([
            'user_id' => $this->employeeUser->id,
            'name' => 'Rina Wulandari',
            'department' => 'Sales',
            'bank_name' => 'BANK BCA',
            'account_number' => '5270884410',
            'account_holder_name' => 'Rina Wulandari',
            'is_active' => true,
        ]);
    }

    private function user(string $role): User
    {
        return User::factory()->create([
            'role' => $role,
            'is_active' => true,
            'account_status' => User::ACCOUNT_STATUS_ACTIVE,
            'must_change_password' => false,
        ]);
    }

    private function readyClaim(): GaClaim
    {
        return app(GaClaimService::class)->submitClaim($this->finance, [
            'employee_id' => $this->employee->id,
            'claim_type' => GaClaim::TYPE_BUSINESS_TRAVEL,
            'claim_date' => '2026-11-30',
            'amount' => '750000',
            'description' => 'Hotel Cikarang',
        ], [], directToDrp: true);
    }

    public function test_finance_cancels_ready_claim_and_voids_its_voucher(): void
    {
        $claim = $this->readyClaim();
        $voucher = $claim->paymentVoucher;
        $this->assertTrue($voucher->isFinal());

        $this->actingAs($this->finance)
            ->post(route('finance.ga-claims.cancel', $claim), ['reason' => 'Nota ganda dengan klaim sebelumnya'])
            ->assertRedirect(route('finance.ga-claims.show', $claim))
            ->assertSessionHas('success');

        $claim->refresh();
        $voucher->refresh();
        $this->assertSame(GaClaim::STATUS_CANCELLED, $claim->status);
        $this->assertSame(PaymentVoucher::STATUS_CANCELLED, $voucher->status);
        $this->assertSame($this->finance->id, (int) $voucher->voided_by);
        $this->assertSame('Nota ganda dengan klaim sebelumnya', $voucher->void_reason);
        $this->assertDatabaseHas('ga_claim_status_histories', ['ga_claim_id' => $claim->id, 'event' => 'cancelled', 'to_status' => GaClaim::STATUS_CANCELLED]);
        $this->assertTrue(LocalFinanceAuditLog::where('action', 'ga_claim_voucher_voided')->where('auditable_id', $voucher->id)->exists());
        $this->assertFalse(GaClaim::eligibleForPaymentBatch()->whereKey($claim->id)->exists());
        $this->assertTrue($this->employeeUser->notifications()->get()->contains(fn ($n) => ($n->data['event'] ?? null) === 'ga_claim.cancelled'));
    }

    public function test_reason_is_required_and_kept_in_its_own_error_bag(): void
    {
        $claim = $this->readyClaim();

        $this->actingAs($this->finance)
            ->from(route('finance.ga-claims.show', $claim))
            ->post(route('finance.ga-claims.cancel', $claim), ['reason' => '  '])
            ->assertSessionHasErrors('reason', null, 'cancelClaim');

        $this->assertSame(GaClaim::STATUS_READY_TO_PAY, $claim->fresh()->status);
    }

    public function test_purchasing_and_employee_cannot_cancel(): void
    {
        $claim = $this->readyClaim();

        foreach ([$this->purchasing, $this->employeeUser] as $actor) {
            $this->actingAs($actor)
                ->post(route('finance.ga-claims.cancel', $claim), ['reason' => 'Tidak berhak'])
                ->assertForbidden();
        }

        $this->assertSame(GaClaim::STATUS_READY_TO_PAY, $claim->fresh()->status);
    }

    public function test_claim_reserved_in_an_active_drp_batch_cannot_be_cancelled(): void
    {
        $claim = $this->readyClaim();
        app(PaymentBatchService::class)->createGaBatch($this->finance, [$claim->id]);

        try {
            app(GaClaimCancellationService::class)->cancel($claim, $this->finance, 'Terlambat');
            $this->fail('A reserved claim must not be cancelled.');
        } catch (BusinessRuleException) {
            $this->assertSame(GaClaim::STATUS_READY_TO_PAY, $claim->fresh()->status);
            $this->assertTrue($claim->paymentVoucher()->first()->isFinal());
        }
    }

    public function test_cancelled_claim_cannot_enter_a_drp_batch(): void
    {
        $claim = $this->readyClaim();
        app(GaClaimCancellationService::class)->cancel($claim, $this->finance, 'Dibatalkan');

        $this->expectException(BusinessRuleException::class);
        app(PaymentBatchService::class)->createGaBatch($this->finance, [$claim->id]);
    }

    public function test_only_ready_to_pay_claims_can_be_cancelled(): void
    {
        $submitted = app(GaClaimService::class)->submitClaim($this->employeeUser, [
            'claim_type' => GaClaim::TYPE_REIMBURSE_CLAIM,
            'claim_date' => '2026-11-30',
            'amount' => '100000',
        ]);

        $this->actingAs($this->finance)
            ->post(route('finance.ga-claims.cancel', $submitted), ['reason' => 'Belum disetujui'])
            ->assertForbidden();
        $this->assertSame(GaClaim::STATUS_SUBMITTED, $submitted->fresh()->status);
    }
}
