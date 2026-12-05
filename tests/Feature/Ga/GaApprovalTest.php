<?php

namespace Tests\Feature\Ga;

use App\Exceptions\BusinessRuleViolation;
use App\Models\Employee;
use App\Models\GaAdvanceSettlement;
use App\Models\GaClaim;
use App\Models\PaymentItem;
use App\Models\PaymentVoucher;
use App\Models\User;
use App\Services\Ga\GaAdvanceSettlementService;
use App\Services\Ga\GaApprovalService;
use App\Services\Ga\GaClaimCancellationService;
use App\Services\Ga\GaClaimService;
use App\Services\Ga\GaVerificationService;
use App\Services\Payment\PaymentBatchService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\GaAdvanceFixtures;
use Tests\Support\GaNominativeFixtures;
use Tests\Support\NativeFileFixtures;
use Tests\TestCase;

/**
 * GA approval stage (4 Dec 2026): Entertainment Sales, Business Travel, UPD Employee and UPD
 * Sales claims, and Entertainment advance settlements, wait for GA before Finance/DRP.
 * Reimburse/Claim and Personal advances are not gated.
 */
class GaApprovalTest extends TestCase
{
    use GaAdvanceFixtures;
    use GaNominativeFixtures;
    use RefreshDatabase;

    private User $ga;

    private User $otherGa;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('private');
        config(['ga_claims.ga_approval.enabled' => true]);
        $this->bootAdvanceFixtures();
        $this->ga = $this->advanceUser('ga');
        $this->otherGa = $this->advanceUser('ga');
    }

    private function submit(User $actor, string $type, string $amount = '450000.00', bool $directToDrp = false, ?int $employeeId = null): GaClaim
    {
        $data = [
            'claim_type' => $type,
            'claim_date' => '2026-11-20',
            'amount' => $amount,
            'description' => 'Perjalanan dinas customer Cikarang',
        ];
        if ($type === GaClaim::TYPE_ENTERTAINMENT_SALES) {
            $data = [...$data, ...$this->nominativePayload()];
        } elseif (in_array($type, [GaClaim::TYPE_UPD_EMPLOYEE, GaClaim::TYPE_UPD_SALES], true)) {
            $data['upd_period'] = '2026-11';
            $data['upd_npk'] = '5391';
            $data['upd_items'] = [[
                'item_date' => '2026-11-20',
                'claim_description' => 'BENSIN',
                'destination' => 'SPBU KM 88',
                'eligibility_code' => 'E',
                'km_over_60' => '',
                'amount' => $amount,
            ]];
        }
        if ($employeeId !== null) {
            $data['employee_id'] = $employeeId;
        }

        return app(GaClaimService::class)->submitClaim(
            $actor,
            $data,
            ['supporting' => [NativeFileFixtures::upload('nota.pdf', 20)]],
            directToDrp: $directToDrp,
        );
    }

    private function assertRefused(callable $action): void
    {
        try {
            $action();
        } catch (BusinessRuleViolation|AuthorizationException) {
            $this->addToAssertionCount(1);

            return;
        }

        $this->fail('Expected the action to be refused.');
    }

    private function createDrpBatch(GaClaim $claim): void
    {
        $batches = app(PaymentBatchService::class);
        $batches->finalizeBatch($batches->createGaBatch($this->advanceFinance, [$claim->id]), $this->advanceFinance);
    }

    public function test_entertainment_sales_voucher_waits_for_ga_then_becomes_drp_eligible(): void
    {
        [$employeeUser] = $this->advanceEmployee('Rina Wulandari');
        $claim = $this->submit($employeeUser, GaClaim::TYPE_ENTERTAINMENT_SALES, '3000000.00');

        $this->assertSame(GaClaim::STATUS_PENDING_GA, $claim->status);
        $voucher = $claim->paymentVoucher;
        $this->assertInstanceOf(PaymentVoucher::class, $voucher);
        $this->assertTrue($voucher->isPendingApproval());
        $this->assertNotNull($claim->approved_bank_snapshot, 'Bank snapshot is frozen at submission for the later DRP check.');
        $this->assertTrue(
            DB::table('notifications')->where('notifiable_id', $this->ga->id)->where('data', 'like', '%'.$claim->claim_number.'%')->exists(),
            'Active GA users are notified that a claim waits for them.'
        );
        $this->assertRefused(fn () => $this->createDrpBatch($claim));

        $approved = app(GaApprovalService::class)->approve($claim, $this->ga);

        $this->assertSame(GaClaim::STATUS_READY_TO_PAY, $approved->status);
        $this->assertTrue($approved->paymentVoucher->isFinal());
        $this->assertSame($this->ga->id, (int) $approved->ga_approved_by);
        $this->assertNotNull($approved->ready_to_pay_at);
        $this->assertTrue($approved->statusHistories()->where('event', 'ga_approved')->exists());

        $this->createDrpBatch($approved);
        $this->assertTrue(PaymentItem::query()->whereMorphedTo('payable', $approved)->exists());
    }

    public function test_payment_voucher_module_submission_of_a_gated_type_also_waits_for_ga(): void
    {
        [, $employee] = $this->advanceEmployee('Bayu Saputra');
        $claim = $this->submit($this->ga, GaClaim::TYPE_BUSINESS_TRAVEL, directToDrp: true, employeeId: $employee->id);

        $this->assertSame(GaClaim::STATUS_PENDING_GA, $claim->status);
        $this->assertTrue($claim->paymentVoucher->isPendingApproval());

        // The submitter may decide (same rule as GA basic verification); only the payee may not.
        $approved = app(GaApprovalService::class)->approve($claim, $this->ga);
        $this->assertSame(GaClaim::STATUS_READY_TO_PAY, $approved->status);
        $this->assertTrue($approved->paymentVoucher->isFinal());
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function financeVerifiedGatedTypes(): array
    {
        return [
            'business travel' => [GaClaim::TYPE_BUSINESS_TRAVEL],
        ];
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function updVoucherGatedTypes(): array
    {
        return [
            'upd employee' => [GaClaim::TYPE_UPD_EMPLOYEE],
            'upd sales' => [GaClaim::TYPE_UPD_SALES],
        ];
    }

    #[DataProvider('financeVerifiedGatedTypes')]
    public function test_gated_self_service_claim_reaches_finance_only_after_ga(string $type): void
    {
        [$employeeUser] = $this->advanceEmployee('Dewi Lestari');
        $claim = $this->submit($employeeUser, $type);

        $this->assertSame(GaClaim::STATUS_PENDING_GA, $claim->status);
        $this->assertNull($claim->paymentVoucher);
        $this->assertRefused(fn () => app(GaVerificationService::class)->financeVerify($claim, $this->advanceFinance, true));

        $approved = app(GaApprovalService::class)->approve($claim, $this->ga, 'Itinerary sesuai SPPD');
        $this->assertSame(GaClaim::STATUS_BASIC_VERIFIED, $approved->status);
        $this->assertSame($this->ga->id, (int) $approved->ga_approved_by);
        $this->assertSame($this->ga->id, (int) $approved->basic_verified_by);

        $verified = app(GaVerificationService::class)->financeVerify($approved, $this->advanceFinance, true);
        $this->assertSame(GaClaim::STATUS_READY_TO_PAY, $verified->status);
        $this->assertTrue($verified->fresh()->paymentVoucher->isFinal());
    }

    #[DataProvider('updVoucherGatedTypes')]
    public function test_upd_self_service_claim_issues_pending_voucher_and_enters_drp_after_ga(string $type): void
    {
        [$employeeUser] = $this->advanceEmployee('Dewi UPD');
        $claim = $this->submit($employeeUser, $type);

        $this->assertSame(GaClaim::STATUS_PENDING_GA, $claim->status);
        $this->assertNotNull($claim->paymentVoucher);
        $this->assertTrue($claim->paymentVoucher->isPendingApproval());
        $this->assertRefused(fn () => $this->createDrpBatch($claim));

        $approved = app(GaApprovalService::class)->approve($claim, $this->ga, 'Rincian UPD valid');
        $this->assertSame(GaClaim::STATUS_READY_TO_PAY, $approved->status);
        $this->assertTrue($approved->fresh()->paymentVoucher->isFinal());
    }

    public function test_reimburse_claim_and_personal_advance_are_not_gated_by_ga(): void
    {
        [$employeeUser] = $this->advanceEmployee('Agus Pratama');
        $reimburse = $this->submit($employeeUser, GaClaim::TYPE_REIMBURSE_CLAIM);
        $this->assertSame(GaClaim::STATUS_SUBMITTED, $reimburse->status);
        $this->assertNull(app(GaApprovalService::class)->pendingSubject($reimburse));

        [$advanceUser] = $this->advanceEmployee('Sari Personal');
        $advance = $this->requestAdvance($advanceUser);
        $this->assertSame(GaClaim::STATUS_PENDING_DEPT_HEAD, $advance->status, 'The advance request itself stays Dept Head only.');

        [$settleUser] = $this->advanceEmployee('Tono Personal');
        $personal = $this->disbursedAdvance($settleUser);
        $settlement = $this->submitSettlement($settleUser, $personal, '1000000.00');
        $this->assertSame('SUBMITTED', $settlement->status);
    }

    public function test_balanced_entertainment_settlement_goes_to_finance_after_ga(): void
    {
        [$employeeUser] = $this->advanceEmployee('Lina Entertainment');
        $advance = $this->disbursedAdvance($employeeUser, GaClaim::ADVANCE_ENTERTAINMENT);
        $settlement = $this->submitSettlement($employeeUser, $advance, '1000000.00', $this->nominativePayload());

        $this->assertSame('PENDING_GA', $settlement->status);
        $this->assertSame(GaClaim::ADVANCE_STATE_AWAITING_GA, $advance->fresh()->advanceState());
        $this->assertSame(GaApprovalService::SUBJECT_SETTLEMENT, app(GaApprovalService::class)->pendingSubject($advance->fresh()));
        $this->assertRefused(fn () => app(GaAdvanceSettlementService::class)->verify($this->advanceFinance, $advance->fresh(), true));

        app(GaApprovalService::class)->approve($advance->fresh(), $this->ga);

        $settlement->refresh();
        $this->assertSame('SUBMITTED', $settlement->status);
        $this->assertSame($this->ga->id, (int) $settlement->ga_approved_by);
        $this->assertSame(GaClaim::ADVANCE_STATE_AWAITING_FINANCE, $advance->fresh()->advanceState());
        $this->assertTrue($settlement->histories()->where('event', 'ga_approved')->exists());
    }

    public function test_entertainment_shortfall_voucher_is_issued_pending_and_finalized_on_ga_approval(): void
    {
        [$employeeUser] = $this->advanceEmployee('Joko Shortfall');
        $advance = $this->disbursedAdvance($employeeUser, GaClaim::ADVANCE_ENTERTAINMENT);
        $settlement = $this->submitSettlement($employeeUser, $advance, '1250000.00', $this->nominativePayload());

        $this->assertSame('PENDING_GA', $settlement->status);
        $this->assertSame(GaAdvanceSettlement::OUTCOME_SHORTFALL, $settlement->outcome);
        $this->assertNotNull($settlement->shortfall_claim_id, 'Early pending shortfall voucher issued for download during settlement.');
        $pendingShortfall = $settlement->shortfallClaim;
        $this->assertSame(GaClaim::STATUS_SUBMITTED, $pendingShortfall->status);
        $this->assertTrue($pendingShortfall->paymentVoucher->isPendingApproval());
        $this->assertRefused(fn () => $this->createDrpBatch($pendingShortfall));

        app(GaApprovalService::class)->approve($advance->fresh(), $this->ga);

        $settlement->refresh();
        $this->assertSame('AWAITING_PAYMENT', $settlement->status);
        $shortfall = $settlement->shortfallClaim;
        $this->assertSame($pendingShortfall->id, $shortfall->id);
        $this->assertSame(GaClaim::STATUS_READY_TO_PAY, $shortfall->status);
        $this->assertTrue($shortfall->paymentVoucher->isFinal());
        $this->assertNull(app(GaApprovalService::class)->pendingSubject($shortfall), 'Shortfall claims are never GA-gated themselves.');
    }

    public function test_ga_returns_settlement_for_revision_and_resubmission_waits_for_ga_again(): void
    {
        [$employeeUser] = $this->advanceEmployee('Mira Revisi');
        $advance = $this->disbursedAdvance($employeeUser, GaClaim::ADVANCE_ENTERTAINMENT);
        $this->submitSettlement($employeeUser, $advance, '900000.00', $this->nominativePayload());

        app(GaApprovalService::class)->reject($advance->fresh(), $this->ga, 'Nota restoran tidak terbaca');

        $settlement = $advance->fresh()->advanceSettlement;
        $this->assertSame('NEED_REVISION', $settlement->status);
        $this->assertSame('Nota restoran tidak terbaca', $settlement->revision_reason);
        $this->assertSame(GaClaim::ADVANCE_STATE_OPEN, $advance->fresh()->advanceState());

        $resubmitted = $this->submitSettlement($employeeUser, $advance->fresh(), '900000.00', $this->nominativePayload());
        $this->assertSame('PENDING_GA', $resubmitted->status);
        $this->assertSame(2, (int) $resubmitted->revision_number);
        $this->assertNull($resubmitted->ga_approved_at);
    }

    public function test_ga_rejection_cancels_the_claim_and_voids_its_voucher(): void
    {
        [$employeeUser] = $this->advanceEmployee('Rudi Entertain');
        $claim = $this->submit($employeeUser, GaClaim::TYPE_ENTERTAINMENT_SALES, '2000000.00');

        try {
            app(GaApprovalService::class)->reject($claim, $this->ga, '   ');
            $this->fail('A blank reason must be refused.');
        } catch (ValidationException) {
            $this->assertSame(GaClaim::STATUS_PENDING_GA, $claim->fresh()->status);
        }

        $rejected = app(GaApprovalService::class)->reject($claim, $this->ga, 'Tamu bukan relasi bisnis');

        $this->assertSame(GaClaim::STATUS_CANCELLED, $rejected->status);
        $this->assertSame($this->ga->id, (int) $rejected->ga_rejected_by);
        $this->assertSame(PaymentVoucher::STATUS_CANCELLED, $rejected->paymentVoucher->status);
        $this->assertSame('Tamu bukan relasi bisnis', $rejected->paymentVoucher->void_reason);
        $this->assertRefused(fn () => app(GaApprovalService::class)->approve($rejected, $this->ga));
    }

    public function test_payee_cannot_decide_own_claim_and_other_roles_are_refused(): void
    {
        $gaEmployee = Employee::create([
            'user_id' => $this->ga->id,
            'name' => 'Galih GA Staff',
            'department' => $this->advanceDepartment->name,
            'department_id' => $this->advanceDepartment->id,
            'bank_name' => 'BANK BCA',
            'account_number' => '5270884499',
            'account_holder_name' => 'Galih GA Staff',
            'is_active' => true,
        ]);
        $own = $this->submit($this->ga, GaClaim::TYPE_BUSINESS_TRAVEL, directToDrp: true, employeeId: $gaEmployee->id);
        $service = app(GaApprovalService::class);

        $this->assertSame(['allowed' => false, 'reason' => 'self_approval'], $service->evaluateDecisionAccess($this->ga, $own));
        $this->assertFalse($service->scopedQueueQuery($this->ga, 'pending')->whereKey($own->id)->exists(), 'Own claims are not in the approver queue.');
        $this->assertTrue($service->scopedQueueQuery($this->otherGa, 'pending')->whereKey($own->id)->exists());
        $this->assertRefused(fn () => $service->approve($own, $this->ga));
        $this->assertRefused(fn () => $service->approve($own, $this->advanceFinance));

        $this->actingAs($this->advanceFinance)->post(route('ga.approvals.approve', $own))->assertForbidden();
        [$employeeUser] = $this->advanceEmployee('Nina Employee');
        $this->actingAs($employeeUser)->get(route('ga.approvals.show', $own))->assertForbidden();

        $approved = $service->approve($own, $this->otherGa);
        $this->assertSame(GaClaim::STATUS_READY_TO_PAY, $approved->status);
    }

    public function test_queue_detail_and_decision_endpoints_for_ga(): void
    {
        [$employeeUser] = $this->advanceEmployee('Putri Endpoint');
        $claim = $this->submit($employeeUser, GaClaim::TYPE_UPD_SALES);

        $this->actingAs($this->ga)->get(route('ga.approvals.index'))
            ->assertOk()
            ->assertSee($claim->claim_number);
        $this->actingAs($this->ga)->get(route('ga.approvals.show', $claim))
            ->assertOk()
            ->assertSee(__('ga.ga_approval.actions.approve'));

        $this->actingAs($this->ga)->postJson(route('ga.approvals.reject', $claim), ['reason' => ''])
            ->assertStatus(422);
        $this->assertSame(GaClaim::STATUS_PENDING_GA, $claim->fresh()->status);

        $this->actingAs($this->ga)->post(route('ga.approvals.approve', $claim), ['notes' => 'Sesuai surat tugas'])
            ->assertRedirect(route('ga.approvals.show', $claim));
        $this->assertSame(GaClaim::STATUS_READY_TO_PAY, $claim->fresh()->status);
        $this->assertTrue($claim->fresh()->paymentVoucher->isFinal());

        $this->actingAs($this->ga)->get(route('ga.approvals.index', ['tab' => 'history']))
            ->assertOk()
            ->assertSee($claim->claim_number);
    }

    public function test_finance_can_cancel_a_claim_waiting_for_ga(): void
    {
        [$employeeUser] = $this->advanceEmployee('Wawan Cancel');
        $claim = $this->submit($employeeUser, GaClaim::TYPE_ENTERTAINMENT_SALES, '1500000.00');

        $cancelled = app(GaClaimCancellationService::class)->cancel($claim, $this->advanceFinance, 'Pengajuan ganda');

        $this->assertSame(GaClaim::STATUS_CANCELLED, $cancelled->status);
        $this->assertSame(PaymentVoucher::STATUS_CANCELLED, $cancelled->fresh()->paymentVoucher->status);
    }

    public function test_pending_ga_is_shown_on_claim_pages_and_marked_on_voucher_pdfs(): void
    {
        [$employeeUser] = $this->advanceEmployee('Fitri Tampilan');
        $claim = $this->submit($employeeUser, GaClaim::TYPE_ENTERTAINMENT_SALES, '1800000.00');
        $voucher = $claim->paymentVoucher;

        $this->actingAs($employeeUser)->get(route('employee.claims.show', $claim))
            ->assertOk()
            ->assertSee(__('ga.ga_approval.banners.pending_title'))
            ->assertSee($voucher->voucher_number);
        $this->actingAs($this->advanceFinance)->get(route('finance.ga-claims.show', $claim))
            ->assertOk()
            ->assertSee(__('ga.ga_approval.banners.finance_locked_body'));

        $pendingStatus = trans('documents.voucher.pending_ga_status', [], 'en');
        $this->assertStringNotContainsString($pendingStatus, view('pdf.entertainment-nominative-voucher', ['voucher' => $voucher->fresh()])->render());
        $this->assertStringNotContainsString(
            trans('documents.voucher.pending_ga_notice', [], 'en'),
            view('pdf.manual-payment-voucher', ['voucher' => $voucher->fresh()])->render()
        );

        app(GaApprovalService::class)->approve($claim, $this->ga);
        $finalHtml = view('pdf.manual-payment-voucher', ['voucher' => $voucher->fresh()])->render();
        $this->assertStringNotContainsString($pendingStatus, $finalHtml);
        $this->assertStringContainsString(trans('documents.voucher.ga_approved', [], 'en'), $finalHtml);

        [$settleUser] = $this->advanceEmployee('Hadi Settlement View');
        $advance = $this->disbursedAdvance($settleUser, GaClaim::ADVANCE_ENTERTAINMENT);
        $this->submitSettlement($settleUser, $advance, '1000000.00', $this->nominativePayload());
        $this->actingAs($this->ga)->get(route('ga.approvals.show', $advance))
            ->assertOk()
            ->assertSee(__('ga.ga_approval.banners.settlement_pending_title'))
            ->assertSee(__('ga.ga_approval.actions.return_settlement'));
        $this->actingAs($settleUser)->get(route('employee.claims.show', $advance))
            ->assertOk()
            ->assertSee(__('ga.ga_approval.banners.settlement_waiting_body'));
    }

    public function test_resubmission_after_finance_revision_returns_to_ga(): void
    {
        [$employeeUser] = $this->advanceEmployee('Yanti Resubmit');
        $claim = $this->submit($employeeUser, GaClaim::TYPE_BUSINESS_TRAVEL);
        $approved = app(GaApprovalService::class)->approve($claim, $this->ga);
        $revision = app(GaVerificationService::class)->financeVerify($approved, $this->advanceFinance, false, 'Lampirkan tiket kembali');
        $this->assertSame(GaClaim::STATUS_NEED_REVISION, $revision->status);

        $resubmitted = app(GaClaimService::class)->resubmitClaim($employeeUser, $revision->fresh(), [
            'claim_type' => GaClaim::TYPE_BUSINESS_TRAVEL,
            'claim_date' => '2026-11-20',
            'amount' => '450000.00',
            'description' => 'Perjalanan dinas customer Cikarang (tiket kembali dilampirkan)',
        ]);

        $this->assertSame(GaClaim::STATUS_PENDING_GA, $resubmitted->status);
        $this->assertNull($resubmitted->ga_approved_at);
        $this->assertNull($resubmitted->ga_approved_by);
    }

    public function test_disabled_flag_keeps_the_previous_flow(): void
    {
        config(['ga_claims.ga_approval.enabled' => false]);
        [$employeeUser] = $this->advanceEmployee('Zaki Rollback');

        $entertainment = $this->submit($employeeUser, GaClaim::TYPE_ENTERTAINMENT_SALES, '1000000.00');
        $this->assertSame(GaClaim::STATUS_READY_TO_PAY, $entertainment->status);
        $this->assertTrue($entertainment->paymentVoucher->isFinal());

        $travel = $this->submit($employeeUser, GaClaim::TYPE_BUSINESS_TRAVEL);
        $this->assertSame(GaClaim::STATUS_SUBMITTED, $travel->status);
    }
}
