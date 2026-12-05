<?php

namespace Tests\Feature\Ga;

use App\Exceptions\BusinessRuleViolation;
use App\Models\GaAdvanceSettlement;
use App\Models\GaClaim;
use App\Models\PaymentVoucher;
use App\Models\User;
use App\Services\Ga\GaAdvanceSettlementService;
use App\Services\Ga\GaApprovalService;
use App\Services\Ga\GaVerificationService;
use App\Services\Payment\PaymentBatchService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\Support\GaAdvanceFixtures;
use Tests\Support\GaNominativeFixtures;
use Tests\Support\NativeFileFixtures;
use Tests\TestCase;

class SettlementVoucherDownloadTest extends TestCase
{
    use GaAdvanceFixtures;
    use GaNominativeFixtures;
    use RefreshDatabase;

    private User $ga;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('private');
        config(['ga_claims.ga_approval.enabled' => true]);
        $this->bootAdvanceFixtures();
        $this->ga = $this->advanceUser('ga');
    }

    public function test_employee_can_download_advance_payment_voucher_from_settlement_form(): void
    {
        [$employeeUser] = $this->advanceEmployee('Siti Settlement Form');
        $advance = $this->disbursedAdvance($employeeUser, GaClaim::ADVANCE_ENTERTAINMENT, '1000000.00');
        $advanceVoucher = $advance->paymentVoucher;

        $this->actingAs($employeeUser)
            ->get(route('employee.claims.settlement.create', $advance))
            ->assertOk()
            ->assertSee($advanceVoucher->voucher_number)
            ->assertSee(route('employee.claims.voucher.print', $advance));

        $this->actingAs($employeeUser)
            ->get(route('employee.claims.voucher.print', $advance))
            ->assertOk()
            ->assertHeader('Content-Type', 'application/pdf');
    }

    public function test_entertainment_shortfall_settlement_allows_early_voucher_download_while_locked_from_drp_and_manual_verify(): void
    {
        [$employeeUser] = $this->advanceEmployee('Andi Shortfall Ent');
        $advance = $this->disbursedAdvance($employeeUser, GaClaim::ADVANCE_ENTERTAINMENT, '1000000.00');
        $settlement = $this->submitSettlement($employeeUser, $advance, '1350000.00', $this->nominativePayload());

        $this->assertSame('PENDING_GA', $settlement->status);
        $this->assertSame(GaAdvanceSettlement::OUTCOME_SHORTFALL, $settlement->outcome);

        $shortfall = $settlement->shortfallClaim;
        $this->assertNotNull($shortfall);
        $this->assertSame(GaClaim::STATUS_SUBMITTED, $shortfall->status);
        $this->assertNotNull($shortfall->paymentVoucher);
        $this->assertTrue($shortfall->paymentVoucher->isPendingApproval());
        $this->assertSame('350000.00', (string) $shortfall->amount);

        // Employee sees shortfall download button on parent advance detail & can download both shortfall voucher AND Daftar Nominatif!
        $this->actingAs($employeeUser)
            ->get(route('employee.claims.show', $advance))
            ->assertOk()
            ->assertSee($shortfall->claim_number)
            ->assertSee($shortfall->paymentVoucher->voucher_number)
            ->assertSee(route('employee.claims.voucher.print', $shortfall));

        $this->actingAs($employeeUser)
            ->get(route('employee.claims.voucher.print', $shortfall))
            ->assertOk()
            ->assertHeader('Content-Type', 'application/pdf');

        $this->actingAs($employeeUser)
            ->get(route('employee.claims.voucher.print', ['claim' => $advance, 'format' => 'nominative']))
            ->assertOk()
            ->assertHeader('Content-Type', 'application/pdf');

        // Pending shortfall voucher HTML has NO pending approval notice box (Item 1).
        $sfHtml = view('pdf.manual-payment-voucher', ['voucher' => $shortfall->paymentVoucher])->render();
        $this->assertStringNotContainsString('PENDING DEPARTMENT HEAD APPROVAL', $sfHtml);
        $this->assertStringNotContainsString('PENDING GA APPROVAL', $sfHtml);
        $this->assertStringNotContainsString('not valid for disbursement', $sfHtml);

        // Locked from DRP batch creation & independent Finance verification.
        $this->assertFalse(GaClaim::eligibleForPaymentBatch()->whereKey($shortfall->id)->exists());
        try {
            app(PaymentBatchService::class)->createGaBatch($this->advanceFinance, [$shortfall->id]);
            $this->fail('Pending shortfall must not enter DRP batch.');
        } catch (BusinessRuleViolation) {
            // Expected.
        }

        try {
            app(GaVerificationService::class)->financeVerify($shortfall, $this->advanceFinance, true);
            $this->fail('Finance must not verify shortfall claim independently of parent settlement.');
        } catch (BusinessRuleViolation) {
            // Expected.
        }

        // GA returning settlement for revision cancels pending shortfall & voids voucher.
        app(GaApprovalService::class)->reject($advance->fresh(), $this->ga, 'Perbaiki daftar relasi');
        $this->assertSame(GaClaim::STATUS_CANCELLED, $shortfall->fresh()->status);
        $this->assertSame(PaymentVoucher::STATUS_CANCELLED, $shortfall->paymentVoucher->fresh()->status);

        // Voided voucher still renders VOID / CANCELLED banner (Item 1 invariant).
        $voidHtml = view('pdf.manual-payment-voucher', ['voucher' => $shortfall->paymentVoucher->fresh()])->render();
        $this->assertStringContainsString('VOID / CANCELLED', $voidHtml);

        // Resubmitting creates fresh pending shortfall voucher, and GA approval finalizes it to READY_TO_PAY / FINAL!
        $resubmitted = $this->submitSettlement($employeeUser, $advance->fresh(), '1300000.00', $this->nominativePayload());
        $secondShortfall = $resubmitted->shortfallClaim;
        $this->assertNotNull($secondShortfall);
        $this->assertNotSame($shortfall->id, $secondShortfall->id);
        $this->assertTrue($secondShortfall->paymentVoucher->isPendingApproval());

        app(GaApprovalService::class)->approve($advance->fresh(), $this->ga);
        $this->assertSame(GaClaim::STATUS_READY_TO_PAY, $secondShortfall->fresh()->status);
        $this->assertTrue($secondShortfall->paymentVoucher->fresh()->isFinal());
        $this->assertTrue(GaClaim::eligibleForPaymentBatch()->whereKey($secondShortfall->id)->exists());
    }

    public function test_personal_shortfall_settlement_issues_early_downloadable_voucher_and_finance_revision_voids_it(): void
    {
        [$employeeUser, $employee] = $this->advanceEmployee('Lina Shortfall Personal');
        $advance = $this->disbursedAdvance($employeeUser, GaClaim::ADVANCE_PERSONAL, '1000000.00');

        $settlementService = app(GaAdvanceSettlementService::class);
        $settlement = $settlementService->submit($employeeUser, $advance, [
            'realization_amount' => '1200000.00',
            'shortfall_bank_account_id' => (int) $employee->activeBankAccounts()->value('id'),
        ], ['settlement_receipt' => [NativeFileFixtures::upload('nota-personal.pdf', 20)]]);

        $shortfall = $settlement->shortfallClaim;
        $this->assertNotNull($shortfall);
        $this->assertSame(GaClaim::STATUS_SUBMITTED, $shortfall->status);
        $this->assertTrue($shortfall->paymentVoucher->isPendingApproval());

        // Employee can download shortfall voucher while settlement awaits Finance verification.
        $this->actingAs($employeeUser)
            ->get(route('employee.claims.voucher.print', $shortfall))
            ->assertOk()
            ->assertHeader('Content-Type', 'application/pdf');

        // Finance requesting revision voids the pending shortfall voucher.
        $settlementService->verify($this->advanceFinance, $advance->fresh(), false, 'Bukti kurang lengkap');
        $this->assertSame(GaClaim::STATUS_CANCELLED, $shortfall->fresh()->status);
        $this->assertSame(PaymentVoucher::STATUS_CANCELLED, $shortfall->paymentVoucher->fresh()->status);
    }
}

