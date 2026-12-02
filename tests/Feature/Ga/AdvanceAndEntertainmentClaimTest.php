<?php

namespace Tests\Feature\Ga;

use App\Exceptions\BusinessRuleException;
use App\Exports\GaEntertainmentNominativeExport;
use App\Models\Department;
use App\Models\Employee;
use App\Models\FormDraft;
use App\Models\GaAdvanceSettlement;
use App\Models\GaClaim;
use App\Models\GaClaimDocument;
use App\Models\PaymentVoucher;
use App\Models\User;
use App\Services\FileSecurity\FileAccessGuard;
use App\Services\Ga\GaAdvanceSettlementService;
use App\Services\Ga\GaClaimCancellationService;
use App\Services\Ga\GaClaimService;
use App\Services\Ga\GaDeptHeadApprovalService;
use App\Services\Payment\PaymentBatchService;
use App\Services\Payment\PaymentExecutionService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Tests\Support\GaNominativeFixtures;
use Tests\Support\NativeFileFixtures;
use Tests\TestCase;

class AdvanceAndEntertainmentClaimTest extends TestCase
{
    use GaNominativeFixtures;
    use RefreshDatabase;

    private User $finance;

    private User $deptHeadUser;

    private User $employeeUser;

    private User $otherEmployeeUser;

    private Employee $employee;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('private');

        $this->finance = $this->user('finance');
        $this->deptHeadUser = $this->user('employee');
        $this->employeeUser = $this->user('employee');
        $this->otherEmployeeUser = $this->user('employee');
        $salesDept = Department::create(['name' => 'Sales', 'is_active' => true]);
        $deptHead = Employee::create([
            'user_id' => $this->deptHeadUser->id, 'name' => 'Hendra Dept Head', 'department' => 'Sales', 'department_id' => $salesDept->id,
            'bank_name' => 'BANK BCA', 'account_number' => '5270884400', 'account_holder_name' => 'Hendra Dept Head', 'is_active' => true,
        ]);
        $salesDept->update(['head_employee_id' => $deptHead->id]);

        $this->employee = Employee::create([
            'user_id' => $this->employeeUser->id, 'name' => 'Rina Wulandari', 'department' => 'Sales', 'department_id' => $salesDept->id,
            'bank_name' => 'BANK BCA', 'account_number' => '5270884410', 'account_holder_name' => 'Rina Wulandari', 'is_active' => true,
        ]);
        Employee::create([
            'user_id' => $this->otherEmployeeUser->id, 'name' => 'Agus Pratama', 'department' => 'Sales', 'department_id' => $salesDept->id,
            'bank_name' => 'BANK MANDIRI', 'account_number' => '1300012345678', 'account_holder_name' => 'Agus Pratama', 'is_active' => true,
        ]);
    }

    private function user(string $role): User
    {
        return User::factory()->create(['role' => $role, 'is_active' => true, 'account_status' => User::ACCOUNT_STATUS_ACTIVE, 'must_change_password' => false]);
    }

    private function bankId(): int
    {
        return (int) $this->employee->activeBankAccounts()->value('id');
    }

    private function advance(string $category, string $amount = '1000000.00'): GaClaim
    {
        $claim = app(GaClaimService::class)->submitClaim($this->employeeUser, [
            'claim_type' => GaClaim::TYPE_ADVANCE_PAYMENT,
            'advance_category' => $category,
            'claim_date' => '2026-11-24',
            'amount' => $amount,
            'description' => 'Uang muka kunjungan customer Karawang',
        ]);
        $claim = app(GaDeptHeadApprovalService::class)->approve($claim, $this->deptHeadUser);
        // Disbursement through DRP is covered elsewhere; settle the fixture directly.
        $claim->forceFill(['status' => GaClaim::STATUS_PAID, 'paid_at' => now()])->save();

        return $claim->fresh();
    }

    private function payThroughDrp(GaClaim $claim): void
    {
        $batchService = app(PaymentBatchService::class);
        $batch = $batchService->finalizeBatch($batchService->createGaBatch($this->finance, [$claim->id]), $this->finance);
        app(PaymentExecutionService::class)->markGroupPaid($batch->groups->firstOrFail(), [
            'transfer_reference' => 'TRF-BCA-77001',
            'transfer_date' => '2026-11-28',
        ], $this->finance);
    }

    public function test_employee_entertainment_sales_issues_voucher_at_submit_and_stores_nominative_list(): void
    {
        $this->actingAs($this->employeeUser)->postJson(route('employee.claims.store'), [
            'claim_type' => GaClaim::TYPE_ENTERTAINMENT_SALES,
            'claim_date' => '2026-11-12',
            'amount' => '3250000.00',
            'description' => 'Jamuan customer',
            'supporting' => [NativeFileFixtures::upload('nota-restoran.pdf', 30), NativeFileFixtures::upload('foto-struk.pdf', 20)],
            ...$this->nominativePayload(),
        ])->assertOk();

        $claim = GaClaim::sole();
        $this->assertSame(GaClaim::STATUS_READY_TO_PAY, $claim->status);
        $this->assertSame(PaymentVoucher::DEPT_GA, $claim->paymentVoucher->source_department);
        $this->assertCount(2, $claim->documents);
        $this->assertSame('Restoran Nusantara Rasa', $claim->entertainmentDetail->venue_name);
        $this->assertSame('PT Contoh Maju Otomotif', $claim->entertainmentDetail->relations->sole()->company_name);
        $this->assertTrue($this->finance->notifications()->get()->contains(fn ($n) => ($n->data['event'] ?? null) === 'ga_claim.drp_ready'));
    }

    public function test_entertainment_sales_requires_the_complete_nominative_list(): void
    {
        $payload = $this->nominativePayload();
        $payload['entertainment']['type'] = 'other';
        $payload['relations'] = [];

        $this->actingAs($this->employeeUser)->postJson(route('employee.claims.store'), [
            'claim_type' => GaClaim::TYPE_ENTERTAINMENT_SALES,
            'claim_date' => '2026-11-12',
            'amount' => '3250000.00',
            'supporting' => [NativeFileFixtures::upload('nota.pdf', 20)],
            ...$payload,
        ])->assertStatus(422)->assertJsonValidationErrors(['relations', 'entertainment.type_note']);

        $this->assertSame(0, GaClaim::count());
    }

    public function test_advance_request_issues_voucher_without_receipts_and_blocks_a_second_open_advance(): void
    {
        $this->actingAs($this->employeeUser)->postJson(route('employee.claims.store'), [
            'claim_type' => GaClaim::TYPE_ADVANCE_PAYMENT,
            'advance_category' => GaClaim::ADVANCE_PERSONAL,
            'claim_date' => '2026-11-24',
            'amount' => '5000000.00',
            'description' => 'Perjalanan audit site Cikarang',
        ])->assertOk();

        $advance = GaClaim::sole();
        $this->assertSame(GaClaim::STATUS_PENDING_DEPT_HEAD, $advance->status);
        $this->assertSame(PaymentVoucher::STATUS_PENDING_APPROVAL, $advance->paymentVoucher->status);
        $this->assertSame(GaClaim::ADVANCE_PERSONAL, $advance->advance_category);

        // Still open while not yet disbursed.
        $this->expectException(BusinessRuleException::class);
        app(GaClaimService::class)->submitClaim($this->employeeUser, [
            'claim_type' => GaClaim::TYPE_ADVANCE_PAYMENT,
            'advance_category' => GaClaim::ADVANCE_PERSONAL,
            'claim_date' => '2026-11-25',
            'amount' => '1000000.00',
            'description' => 'Advance kedua',
        ]);
    }

    public function test_personal_refund_settlement_completes_on_finance_approval_and_releases_the_block(): void
    {
        $advance = $this->advance(GaClaim::ADVANCE_PERSONAL);
        $service = app(GaAdvanceSettlementService::class);

        $settlement = $service->submit($this->employeeUser, $advance, [
            'realization_amount' => '750000',
            'refund_transfer_date' => '2026-11-29',
        ], [
            'settlement_receipt' => [NativeFileFixtures::upload('nota-hotel.pdf', 20)],
            'refund_proof' => [NativeFileFixtures::upload('bukti-transfer.pdf', 20)],
        ]);

        $this->assertSame(GaAdvanceSettlement::OUTCOME_REFUND, $settlement->outcome);
        $this->assertSame('250000.00', (string) $settlement->difference_amount);
        $this->assertSame('SUBMITTED', $settlement->status);
        $this->assertSame(2, GaClaimDocument::where('ga_advance_settlement_id', $settlement->id)->count());

        $verified = $service->verify($this->finance, $advance, true);
        $this->assertSame('COMPLETED', $verified->status);
        $this->assertFalse(GaClaim::openAdvanceRequestsFor($this->employee->id)->exists());
    }

    public function test_refund_requires_transfer_proof_and_date(): void
    {
        $advance = $this->advance(GaClaim::ADVANCE_PERSONAL);

        try {
            app(GaAdvanceSettlementService::class)->submit($this->employeeUser, $advance, ['realization_amount' => '400000'], [
                'settlement_receipt' => [NativeFileFixtures::upload('nota.pdf', 20)],
            ]);
            $this->fail('Refund without proof must be rejected.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('refund_proof', $e->errors());
            $this->assertArrayHasKey('refund_transfer_date', $e->errors());
        }
        $this->assertSame(0, GaAdvanceSettlement::count());
    }

    public function test_personal_shortfall_is_paid_through_drp_and_completes_the_settlement(): void
    {
        $advance = $this->advance(GaClaim::ADVANCE_PERSONAL);
        $service = app(GaAdvanceSettlementService::class);
        $service->submit($this->employeeUser, $advance, [
            'realization_amount' => '1250000.00',
            'shortfall_bank_account_id' => $this->bankId(),
        ], ['settlement_receipt' => [NativeFileFixtures::upload('nota.pdf', 20)]]);

        $this->assertSame(1, GaClaim::count(), 'No shortfall claim before Finance approval for PERSONAL.');

        $settlement = $service->verify($this->finance, $advance, true);
        $shortfall = $settlement->shortfallClaim;
        $this->assertSame('AWAITING_PAYMENT', $settlement->status);
        $this->assertSame(GaClaim::STATUS_READY_TO_PAY, $shortfall->status);
        $this->assertSame('250000.00', (string) $shortfall->amount);
        $this->assertSame($advance->id, (int) $shortfall->advance_claim_id);
        $this->assertSame($this->employeeUser->id, (int) $shortfall->submitted_by);
        $this->assertTrue($shortfall->paymentVoucher->isFinal());

        $this->payThroughDrp($shortfall);
        $this->assertSame('COMPLETED', $settlement->fresh()->status);
    }

    public function test_entertainment_shortfall_voucher_is_issued_at_submit_and_cancellation_returns_the_settlement(): void
    {
        $advance = $this->advance(GaClaim::ADVANCE_ENTERTAINMENT, '3000000.00');
        $service = app(GaAdvanceSettlementService::class);

        $settlement = $service->submit($this->employeeUser, $advance, [
            'realization_amount' => '3250000.00',
            'shortfall_bank_account_id' => $this->bankId(),
            ...$this->nominativePayload(),
        ], ['settlement_receipt' => [NativeFileFixtures::upload('nota-restoran.pdf', 20)]]);

        $this->assertSame('AWAITING_PAYMENT', $settlement->status);
        $this->assertSame(GaClaim::STATUS_READY_TO_PAY, $settlement->shortfallClaim->status);
        $this->assertSame('Restoran Nusantara Rasa', $advance->fresh()->entertainmentDetail->venue_name);

        app(GaClaimCancellationService::class)->cancel($settlement->shortfallClaim, $this->finance, 'Nota restoran tidak terbaca');
        $this->assertSame('NEED_REVISION', $settlement->fresh()->status);

        $resubmitted = $service->submit($this->employeeUser, $advance->fresh(), [
            'realization_amount' => '3000000.00',
            ...$this->nominativePayload(),
        ], ['settlement_receipt' => [NativeFileFixtures::upload('nota-jelas.pdf', 20)]]);
        $this->assertSame(GaAdvanceSettlement::OUTCOME_BALANCED, $resubmitted->outcome);
        $this->assertSame(2, $resubmitted->revision_number);
        $this->assertNull($resubmitted->shortfall_claim_id);
    }

    public function test_other_employee_cannot_settle_someone_elses_advance(): void
    {
        $advance = $this->advance(GaClaim::ADVANCE_PERSONAL);

        $this->expectException(AuthorizationException::class);
        app(GaAdvanceSettlementService::class)->submit($this->otherEmployeeUser, $advance, ['realization_amount' => '1000000.00'], [
            'settlement_receipt' => [NativeFileFixtures::upload('nota.pdf', 20)],
        ]);
    }

    public function test_draft_is_owner_only_and_its_files_are_promoted_on_submit(): void
    {
        $this->actingAs($this->employeeUser)->postJson(route('employee.claims.store'), [
            'intent' => 'draft',
            'claim_type' => GaClaim::TYPE_BUSINESS_TRAVEL,
            'amount' => '450000',
            'supporting' => [NativeFileFixtures::upload('tiket.pdf', 20)],
        ])->assertOk();

        $draft = FormDraft::sole();
        $this->assertSame(0, GaClaim::count());
        $document = $draft->documents->sole();

        $this->actingAs($this->otherEmployeeUser)
            ->get(route('employee.claims.drafts.edit', $draft))
            ->assertNotFound();

        $this->actingAs($this->employeeUser)->postJson(route('employee.claims.store'), [
            'intent' => 'submit',
            'draft' => $draft->hash,
            'kept_document_ids' => ['d:'.$document->id],
            'claim_type' => GaClaim::TYPE_BUSINESS_TRAVEL,
            'claim_date' => '2026-11-20',
            'amount' => '450000.00',
            'description' => 'Tiket kereta Bandung',
        ])->assertOk();

        $claim = GaClaim::sole();
        $promoted = $claim->documents->sole();
        $this->assertSame($document->file_path, $promoted->file_path);
        app(FileAccessGuard::class)->assertReadable($promoted);
        $this->assertSame(0, FormDraft::count());
        Storage::disk('private')->assertExists($promoted->file_path);
    }

    public function test_nominative_export_lists_one_row_per_relation_with_value_once(): void
    {
        $payload = $this->nominativePayload();
        $payload['relations'][] = ['name' => 'Maya Lestari', 'position' => 'Procurement Supervisor', 'company' => 'PT Contoh Maju Otomotif', 'business_type' => 'Manufaktur komponen otomotif'];
        app(GaClaimService::class)->submitClaim($this->employeeUser, [
            'claim_type' => GaClaim::TYPE_ENTERTAINMENT_SALES, 'claim_date' => '2026-11-12', 'amount' => '3250000.00', ...$payload,
        ], ['supporting' => [NativeFileFixtures::upload('nota.pdf', 20)]]);

        $this->actingAs($this->employeeUser)->post(route('finance.ga-claims.nominative-export'), ['date_from' => '2026-11-01', 'date_to' => '2026-11-30'])
            ->assertForbidden();

        $purchasing = User::factory()->create(['role' => 'purchasing', 'is_active' => true, 'account_status' => User::ACCOUNT_STATUS_ACTIVE]);
        $ga = User::factory()->create(['role' => 'ga', 'is_active' => true, 'account_status' => User::ACCOUNT_STATUS_ACTIVE]);

        // Purchasing & GA both see and can dispatch the Nominative Entertainment Export
        $this->actingAs($purchasing)
            ->postJson(route('purchasing.payment-vouchers.nominative-export'), ['date_from' => '2026-11-01', 'date_to' => '2026-11-30'])
            ->assertStatus(202);
        $this->actingAs($ga)
            ->postJson(route('ga.payment-vouchers.nominative-export'), ['date_from' => '2026-11-01', 'date_to' => '2026-11-30'])
            ->assertStatus(202);

        Storage::fake('exports');
        foreach ([$this->finance, $purchasing, $ga] as $idx => $actor) {
            $file = "nominatif_{$idx}.xlsx";
            (new GaEntertainmentNominativeExport($actor->id, '2026-11-01', '2026-11-30'))->generateWorkbook($file, 'exports');
            $sheet = IOFactory::load(Storage::disk('exports')->path($file))->getActiveSheet();

            $this->assertSame('Budi Santoso', $sheet->getCell('G2')->getValue());
            $this->assertSame('Maya Lestari', $sheet->getCell('G3')->getValue());
            $this->assertEquals(3250000, $sheet->getCell('F2')->getValue());
            $this->assertNull($sheet->getCell('F3')->getValue());
            $this->assertSame('Restoran Nusantara Rasa', $sheet->getCell('C2')->getValue());
        }
    }

    public function test_settlement_pages_and_finance_verification_over_http(): void
    {
        $advance = $this->advance(GaClaim::ADVANCE_ENTERTAINMENT);

        $this->actingAs($this->employeeUser)->get(route('employee.claims.show', $advance))
            ->assertOk()->assertSee(__('ga.advance.settle_cta'));
        $this->actingAs($this->employeeUser)->get(route('employee.claims.settlement.create', $advance))
            ->assertOk()->assertSee('gaSettlementForm(', false);
        $this->actingAs($this->otherEmployeeUser)->get(route('employee.claims.settlement.create', $advance))
            ->assertForbidden();

        $this->actingAs($this->employeeUser)->postJson(route('employee.claims.settlement.store', $advance), [
            'intent' => 'submit',
            'realization_amount' => '1000000.00',
            'settlement_receipt' => [NativeFileFixtures::upload('nota.pdf', 20)],
            ...$this->nominativePayload(),
        ])->assertOk()->assertJson(['redirect' => route('employee.claims.show', $advance)]);

        $this->actingAs($this->finance)->get(route('finance.ga-claims.show', $advance))
            ->assertOk()->assertSee(__('ga.settlement.approve'))->assertSee('Restoran Nusantara Rasa');
        $this->actingAs($this->finance)->post(route('finance.ga-claims.settlement.verify', $advance), ['decision' => 'approve'])
            ->assertRedirect(route('finance.ga-claims.show', $advance));
        $this->assertSame('COMPLETED', $advance->fresh()->advanceSettlement->status);
    }

    public function test_claim_form_and_draft_edit_render_for_the_owner(): void
    {
        $this->actingAs($this->employeeUser)->get(route('employee.claims.create'))
            ->assertOk()
            ->assertSee('gaClaimForm(', false)
            ->assertSee(__('ga.entertainment.completeness_title'));

        $this->actingAs($this->employeeUser)->postJson(route('employee.claims.store'), [
            'intent' => 'draft',
            'claim_type' => GaClaim::TYPE_ENTERTAINMENT_SALES,
            ...$this->nominativePayload(),
        ])->assertOk();

        $this->actingAs($this->employeeUser)->get(route('employee.claims.drafts.edit', FormDraft::sole()))
            ->assertOk()
            ->assertSee('Restoran Nusantara Rasa')
            ->assertSee('PT Contoh Maju Otomotif');
    }
}
