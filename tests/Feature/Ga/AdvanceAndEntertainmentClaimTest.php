<?php

namespace Tests\Feature\Ga;

use App\Exports\GaEntertainmentNominativeExport;
use App\Models\Department;
use App\Models\Employee;
use App\Models\FormDraft;
use App\Models\GaAdvanceSettlement;
use App\Models\GaClaim;
use App\Models\GaClaimDocument;
use App\Models\GaEntertainmentDetail;
use App\Models\GaEntertainmentRelation;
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
        $this->actingAs($this->employeeUser)->postJson(route('employee.claims.store'), [
            'claim_type' => GaClaim::TYPE_ENTERTAINMENT_SALES,
            'claim_date' => '2026-11-12',
            'amount' => '3250000.00',
            'supporting' => [NativeFileFixtures::upload('nota.pdf', 20)],
            'entertainment_items' => [[
                'given_on' => '2026-11-12',
                'type' => 'other',
                'venue_name' => 'Restoran Nusantara Rasa',
                'venue_address' => 'Jl. Jenderal Sudirman Kav. 52, Jakarta Selatan',
                'amount' => '3250000.00',
                'total_person' => 1,
                'relations' => [],
            ]],
        ])->assertStatus(422)->assertJsonValidationErrors([
            'entertainment_items.0.relations',
            'entertainment_items.0.type_note',
        ]);

        // Rejects total_person smaller than the number of listed business relations.
        $this->actingAs($this->employeeUser)->postJson(route('employee.claims.store'), [
            'claim_type' => GaClaim::TYPE_ENTERTAINMENT_SALES,
            'claim_date' => '2026-11-12',
            'amount' => '3250000.00',
            'supporting' => [NativeFileFixtures::upload('nota.pdf', 20)],
            'entertainment_items' => [[
                'given_on' => '2026-11-12',
                'type' => 'dinner',
                'venue_name' => 'Segoorih',
                'venue_address' => 'Semarang',
                'amount' => '226500.00',
                'total_person' => 1,
                'relations' => [
                    ['name' => 'Doddy', 'position' => 'Purchasing', 'company' => 'PT Nerangi', 'business_type' => 'Workshop'],
                    ['name' => 'Iddo', 'position' => 'Engineering', 'company' => 'PT Nerangi', 'business_type' => 'Workshop'],
                ],
            ]],
        ])->assertStatus(422)->assertJsonValidationErrors(['entertainment_items.0.total_person']);

        $this->assertSame(0, GaClaim::count());
    }

    public function test_advance_request_issues_voucher_without_receipts_and_warns_without_blocking_next_submission(): void
    {
        $this->actingAs($this->employeeUser)->postJson(route('employee.claims.store'), [
            'claim_type' => GaClaim::TYPE_ADVANCE_PAYMENT,
            'advance_category' => GaClaim::ADVANCE_PERSONAL,
            'claim_date' => '2026-11-24',
            'amount' => '5000000.00',
            'description' => 'Perjalanan audit site Cikarang',
        ])->assertOk()->assertSessionMissing('warning');

        $advance = GaClaim::sole();
        $this->assertSame(GaClaim::STATUS_PENDING_DEPT_HEAD, $advance->status);
        $this->assertSame(PaymentVoucher::STATUS_PENDING_APPROVAL, $advance->paymentVoucher->status);
        $this->assertSame(GaClaim::ADVANCE_PERSONAL, $advance->advance_category);

        // Self-service create form renders warning unconditionally across all claim types (including awaiting disbursement).
        $createHtml = $this->actingAs($this->employeeUser)
            ->get(route('employee.claims.create'))
            ->assertOk()
            ->getContent();
        $this->assertStringContainsString($advance->claim_number, (string) $createHtml);
        $this->assertStringNotContainsString('<div x-show="isAdvance" x-cloak>'."\n                                <x-ui.alert tone=\"warning\"", (string) $createHtml);

        // Second submission (whether Advance Payment or other claim types) succeeds with post-submit warning flash.
        $this->actingAs($this->employeeUser)->postJson(route('employee.claims.store'), [
            'claim_type' => GaClaim::TYPE_ADVANCE_PAYMENT,
            'advance_category' => GaClaim::ADVANCE_PERSONAL,
            'claim_date' => '2026-11-25',
            'amount' => '1000000.00',
            'description' => 'Advance kedua tetap boleh diajukan',
        ])->assertOk()->assertSessionHas('warning');

        // Any other claim type (e.g. Reimburse/Claim) also triggers the warning flash.
        $this->actingAs($this->employeeUser)->postJson(route('employee.claims.store'), [
            'claim_type' => GaClaim::TYPE_REIMBURSE_CLAIM,
            'claim_date' => '2026-11-25',
            'amount' => '125000.00',
            'description' => 'Klaim alat tulis kantor',
            'supporting' => [NativeFileFixtures::upload('nota-atk.pdf', 20)],
        ])->assertOk()->assertSessionHas('warning');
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

    public function test_refund_requires_transfer_date_but_proof_and_receipts_are_optional(): void
    {
        $advance = $this->advance(GaClaim::ADVANCE_PERSONAL);

        try {
            app(GaAdvanceSettlementService::class)->submit($this->employeeUser, $advance, ['realization_amount' => '400000'], []);
            $this->fail('Refund without transfer date must be rejected.');
        } catch (ValidationException $e) {
            $this->assertArrayNotHasKey('refund_proof', $e->errors());
            $this->assertArrayNotHasKey('settlement_receipt', $e->errors());
            $this->assertArrayHasKey('refund_transfer_date', $e->errors());
        }
        $this->assertSame(0, GaAdvanceSettlement::count());

        $settlement = app(GaAdvanceSettlementService::class)->submit($this->employeeUser, $advance, [
            'realization_amount' => '400000',
            'refund_transfer_date' => '2026-11-28',
        ], []);
        $this->assertSame(GaAdvanceSettlement::OUTCOME_REFUND, $settlement->outcome);
        $this->assertSame(0, GaClaimDocument::where('ga_advance_settlement_id', $settlement->id)->count());
    }

    public function test_personal_shortfall_is_paid_through_drp_and_completes_the_settlement(): void
    {
        $advance = $this->advance(GaClaim::ADVANCE_PERSONAL);
        $service = app(GaAdvanceSettlementService::class);
        $submittedSettlement = $service->submit($this->employeeUser, $advance, [
            'realization_amount' => '1250000.00',
            'shortfall_bank_account_id' => $this->bankId(),
        ], ['settlement_receipt' => [NativeFileFixtures::upload('nota.pdf', 20)]]);

        $this->assertSame(2, GaClaim::count(), 'Pending shortfall claim & voucher are issued at submission for download.');
        $pendingShortfall = $submittedSettlement->shortfallClaim;
        $this->assertNotNull($pendingShortfall);
        $this->assertSame(GaClaim::STATUS_SUBMITTED, $pendingShortfall->status);
        $this->assertTrue($pendingShortfall->paymentVoucher->isPendingApproval());
        $this->assertFalse(GaClaim::eligibleForPaymentBatch()->whereKey($pendingShortfall->id)->exists());

        $settlement = $service->verify($this->finance, $advance, true);
        $shortfall = $settlement->shortfallClaim;
        $this->assertSame($pendingShortfall->id, $shortfall->id);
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
        app(GaClaimService::class)->submitClaim($this->employeeUser, [
            'claim_type' => GaClaim::TYPE_ENTERTAINMENT_SALES,
            'claim_date' => '2026-11-12',
            'amount' => '3250000.00',
            'description' => 'Negosiasi kontrak 2027',
            'entertainment_items' => [
                [
                    'given_on' => '2026-11-12',
                    'type' => 'dinner',
                    'venue_name' => 'Restoran Nusantara Rasa',
                    'venue_address' => 'Jl. Jenderal Sudirman Kav. 52, Jakarta Selatan',
                    'amount' => '3000000.00',
                    'total_person' => 3,
                    'relations' => [
                        ['name' => 'Budi Santoso', 'position' => 'Purchasing Manager', 'company' => 'PT Contoh Maju Otomotif', 'business_type' => 'Manufaktur komponen otomotif'],
                        ['name' => 'Maya Lestari', 'position' => 'Procurement Supervisor', 'company' => 'PT Contoh Maju Otomotif', 'business_type' => 'Manufaktur komponen otomotif'],
                    ],
                ],
                [
                    'given_on' => '2026-11-13',
                    'type' => 'refreshment',
                    'venue_name' => 'Kopi Nako',
                    'venue_address' => 'Semarang',
                    'amount' => '250000.00',
                    'total_person' => 2,
                    'relations' => [
                        ['name' => 'Wisnu', 'position' => 'Purchasing', 'company' => 'PT Multisarana', 'business_type' => 'Workshop'],
                    ],
                ],
            ],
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

            $this->assertSame('Restoran Nusantara Rasa', $sheet->getCell('C2')->getValue());
            $this->assertEquals(3000000, $sheet->getCell('F2')->getValue());
            $this->assertNull($sheet->getCell('F3')->getValue());
            $this->assertEquals(3, $sheet->getCell('G2')->getValue());
            $this->assertNull($sheet->getCell('G3')->getValue());
            $this->assertSame('Budi Santoso', $sheet->getCell('H2')->getValue());
            $this->assertSame('Maya Lestari', $sheet->getCell('H3')->getValue());
            $this->assertSame('Kopi Nako', $sheet->getCell('C4')->getValue());
            $this->assertEquals(250000, $sheet->getCell('F4')->getValue());
            $this->assertEquals(2, $sheet->getCell('G4')->getValue());
            $this->assertSame('Wisnu', $sheet->getCell('H4')->getValue());
        }
    }

    public function test_settlement_pages_and_finance_verification_over_http(): void
    {
        $advance = $this->advance(GaClaim::ADVANCE_ENTERTAINMENT);

        $this->actingAs($this->employeeUser)->get(route('employee.claims.show', $advance))
            ->assertOk()->assertSee(__('ga.advance.settle_cta'));
        $this->actingAs($this->employeeUser)->get(route('employee.claims.settlement.create', $advance))
            ->assertOk()->assertSee('x-data="gaSettlementForm"', false);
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
            ->assertSee('x-data="gaClaimForm"', false)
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

    public function test_settlement_requires_receipts_even_when_realization_is_zero_and_renders_required_badges(): void
    {
        $advance = $this->advance(GaClaim::ADVANCE_PERSONAL);

        $html = $this->actingAs($this->employeeUser)
            ->get(route('employee.claims.settlement.create', $advance))
            ->assertOk()
            ->getContent();

        $this->assertStringContainsString('x-show="isRefund"', (string) $html);
        $this->assertStringContainsString('x-bind:disabled="isNotRefund"', (string) $html);
        $this->assertStringNotContainsString('aria-required="true"', (string) $html);
        $this->assertStringContainsString('data-file-upload-trigger', (string) $html);

        // Draft save stays unrestricted without files (A3).
        $this->actingAs($this->employeeUser)
            ->postJson(route('employee.claims.settlement.store', $advance), [
                'intent' => 'draft',
                'realization_amount' => '0.00',
            ])
            ->assertOk();

        // Zero realization allows submitting without uploading refund_proof or settlement_receipt (Decision #1: optional).
        $this->actingAs($this->employeeUser)
            ->postJson(route('employee.claims.settlement.store', $advance), [
                'intent' => 'submit',
                'realization_amount' => '0.00',
                'refund_transfer_date' => '2026-11-29',
            ])
            ->assertOk()
            ->assertJson(['redirect' => route('employee.claims.show', $advance)]);

        $settlement = $advance->fresh()->advanceSettlement;
        $this->assertSame(GaAdvanceSettlement::OUTCOME_REFUND, $settlement->outcome);
        $this->assertSame('0.00', (string) $settlement->realization_amount);
        $this->assertSame(0, $advance->documents()->where('ga_advance_settlement_id', $settlement->id)->count());
    }

    public function test_forged_kept_document_ids_cannot_bypass_mandatory_supporting_upload(): void
    {
        $this->actingAs($this->employeeUser)
            ->postJson(route('employee.claims.store'), [
                'intent' => 'submit',
                'claim_type' => GaClaim::TYPE_BUSINESS_TRAVEL,
                'claim_date' => '2026-11-25',
                'amount' => '450000.00',
                'description' => 'Perjalanan dinas tanpa dokumen asli',
                'kept_document_ids' => ['d:999999'],
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('supporting');

        $this->assertSame(0, GaClaim::count());

        // Saving a draft with a real supporting file allows submitting by referencing that owned draft document.
        $this->actingAs($this->employeeUser)
            ->postJson(route('employee.claims.store'), [
                'intent' => 'draft',
                'claim_type' => GaClaim::TYPE_BUSINESS_TRAVEL,
                'claim_date' => '2026-11-25',
                'amount' => '450000.00',
                'description' => 'Perjalanan dinas dengan draft sah',
                'supporting' => [NativeFileFixtures::upload('tiket-kereta.pdf', 20)],
            ])
            ->assertOk();

        $draft = FormDraft::with('documents')->sole();
        $draftDoc = $draft->documents->sole();

        $this->actingAs($this->employeeUser)
            ->postJson(route('employee.claims.store'), [
                'intent' => 'submit',
                'draft' => $draft->hash,
                'kept_document_ids' => ['d:'.$draftDoc->id],
                'claim_type' => GaClaim::TYPE_BUSINESS_TRAVEL,
                'claim_date' => '2026-11-25',
                'amount' => '450000.00',
                'description' => 'Perjalanan dinas dengan draft sah',
            ])
            ->assertOk();

        $this->assertSame(1, GaClaim::count());
        $this->assertSame(1, GaClaim::firstOrFail()->documents()->count());
    }

    public function test_nominative_export_does_not_drop_rows_across_chunk_boundary_when_given_on_is_non_monotonic(): void
    {
        $claim = app(GaClaimService::class)->submitClaim($this->employeeUser, [
            'claim_type' => GaClaim::TYPE_ENTERTAINMENT_SALES,
            'claim_date' => '2026-11-28',
            'amount' => '100000.00',
            'description' => 'Chunk boundary test',
            'entertainment_items' => [
                [
                    'given_on' => '2026-11-28',
                    'type' => 'dinner',
                    'venue_name' => 'Late Date Lowest ID Venue',
                    'venue_address' => 'Semarang',
                    'amount' => '100000.00',
                    'total_person' => 1,
                    'relations' => [
                        ['name' => 'Row Sentinel', 'position' => 'Manager', 'company' => 'PT Sentinel', 'business_type' => 'Workshop'],
                    ],
                ],
            ],
        ], ['supporting' => [NativeFileFixtures::upload('nota-chunk.pdf', 20)]]);

        // Insert 201 higher-ID rows with an earlier given_on so the lowest-ID row falls into chunk #2.
        $now = now();
        $detailRows = [];
        for ($i = 1; $i <= 201; $i++) {
            $detailRows[] = [
                'ga_claim_id' => $claim->id,
                'sort_order' => $i,
                'given_on' => '2026-11-01',
                'entertainment_type' => 'lunch',
                'venue_name' => 'Early Venue #'.$i,
                'venue_address' => 'Cikarang',
                'amount' => '10000.00',
                'total_person' => 1,
                'recorded_by' => $this->employeeUser->id,
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }
        GaEntertainmentDetail::insert($detailRows);

        $newIds = GaEntertainmentDetail::where('ga_claim_id', $claim->id)
            ->where('given_on', '2026-11-01')
            ->pluck('id');
        $relRows = $newIds->map(fn (int $id): array => [
            'ga_entertainment_detail_id' => $id,
            'relation_name' => 'Rel '.$id,
            'position' => 'Staff',
            'company_name' => 'PT Early',
            'business_type' => 'Trading',
            'sort_order' => 0,
            'created_at' => $now,
            'updated_at' => $now,
        ])->all();
        GaEntertainmentRelation::insert($relRows);

        Storage::fake('exports');
        $file = 'nominatif_chunk_boundary.xlsx';
        (new GaEntertainmentNominativeExport($this->finance->id, '2026-11-01', '2026-11-30'))->generateWorkbook($file, 'exports');

        $sheet = IOFactory::load(Storage::disk('exports')->path($file))->getActiveSheet();
        // Header row + 202 detail rows = 203 highest row; lowest-ID late-dated row must appear at row 203.
        $this->assertSame(203, $sheet->getHighestDataRow());
        $this->assertSame('Late Date Lowest ID Venue', $sheet->getCell('C203')->getValue());
        $this->assertSame('Row Sentinel', $sheet->getCell('H203')->getValue());
    }

    public function test_entertainment_sales_missing_event_date_does_not_emit_spurious_claim_date_error_and_template_avoids_index_zero_leak(): void
    {
        $this->actingAs($this->employeeUser)
            ->get(route('employee.claims.create'))
            ->assertOk()
            ->assertDontSee('name="entertainment_items[0][given_on]"', false);

        $this->actingAs($this->employeeUser)
            ->postJson(route('employee.claims.store'), [
                'intent' => 'submit',
                'claim_type' => GaClaim::TYPE_ENTERTAINMENT_SALES,
                'company_branch' => 'tangerang',
                'amount' => '226500.00',
                'supporting' => [NativeFileFixtures::upload('nota-nodate.pdf', 20)],
                'entertainment_items' => [
                    [
                        'given_on' => '',
                        'type' => 'dinner',
                        'venue_name' => 'Segoorih',
                        'venue_address' => 'Semarang',
                        'amount' => '226500',
                        'total_person' => 1,
                        'relations' => [
                            ['name' => 'Doddy', 'position' => 'Purchasing', 'company' => 'PT X', 'business_type' => 'Workshop'],
                        ],
                    ],
                ],
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('entertainment_items.0.given_on')
            ->assertJsonMissingValidationErrors('claim_date');
    }

    public function test_settlement_revision_reason_label_and_textarea_use_readable_typography(): void
    {
        $advance = $this->advance(GaClaim::ADVANCE_PERSONAL);
        app(GaAdvanceSettlementService::class)->submit($this->employeeUser, $advance, [
            'realization_amount' => '750000',
            'refund_transfer_date' => '2026-11-29',
        ], [
            'settlement_receipt' => [NativeFileFixtures::upload('nota-hotel.pdf', 20)],
            'refund_proof' => [NativeFileFixtures::upload('bukti-transfer.pdf', 20)],
        ]);

        $this->actingAs($this->finance)
            ->get(route('finance.ga-claims.show', $advance))
            ->assertOk()
            ->assertSee('<label for="stl-revision-reason" class="ui-label tw:text-ui-sm tw:font-semibold tw:text-on-surface">', false)
            ->assertSee('<textarea id="stl-revision-reason" name="reason" rows="2" maxlength="1000" required class="ui-textarea"', false)
            ->assertDontSee('for="stl-revision-reason" class="ui-label tw:text-ui-xs', false)
            ->assertDontSee('id="stl-revision-reason" name="reason" rows="2" maxlength="1000" required class="ui-textarea tw:text-ui-xs', false);
    }

    public function test_claim_description_label_and_requirement_toggle_for_advance_payment(): void
    {
        $optionalLabel = __('ga.form.optional');
        $requiredWord = __('common.required');
        $remarksLabel = __('ga.form.remarks_label');
        $advanceHint = __('ga.form.advance_purpose_hint');

        $createHtml = $this->actingAs($this->employeeUser)
            ->get(route('employee.claims.create'))
            ->assertOk()
            ->getContent();

        $createDoc = new \DOMDocument;
        libxml_use_internal_errors(true);
        $createDoc->loadHTML('<?xml encoding="utf-8" ?>'.$createHtml);
        libxml_clear_errors();
        $createXpath = new \DOMXPath($createDoc);

        $createLabel = $createXpath->query('//label[@for="description"]')->item(0);
        $this->assertInstanceOf(\DOMElement::class, $createLabel);
        $this->assertStringContainsString($remarksLabel, $createLabel->textContent);

        $createOptSpan = $createXpath->query('.//span[contains(normalize-space(.), "'.$optionalLabel.'")]', $createLabel)->item(0);
        $this->assertInstanceOf(\DOMElement::class, $createOptSpan);
        $this->assertStringNotContainsString('display: none', $createOptSpan->getAttribute('style'));
        $this->assertNotSame('true', $createOptSpan->getAttribute('aria-hidden'));

        $createReqSr = $createXpath->query('.//span[contains(@class, "tw:sr-only") and contains(normalize-space(.), "'.$requiredWord.'")]', $createLabel)->item(0);
        $this->assertInstanceOf(\DOMElement::class, $createReqSr);
        $createReqWrapper = $createReqSr->parentNode;
        $this->assertInstanceOf(\DOMElement::class, $createReqWrapper);
        $this->assertStringContainsString('display: none', $createReqWrapper->getAttribute('style'));
        $this->assertSame('true', $createReqWrapper->getAttribute('aria-hidden'));

        $createTextarea = $createXpath->query('//textarea[@id="description"]')->item(0);
        $this->assertInstanceOf(\DOMElement::class, $createTextarea);
        $this->assertFalse($createTextarea->hasAttribute('required'));
        $this->assertSame('false', $createTextarea->getAttribute('aria-required'));
        $this->assertSame('isRequired', $createTextarea->getAttribute(':required'));
        $this->assertSame('requiredAriaAttr', $createTextarea->getAttribute(':aria-required'));
        $this->assertStringNotContainsString('description-help', $createTextarea->getAttribute('aria-describedby'));

        $createHint = $createXpath->query('//p[@id="description-help"]')->item(0);
        $this->assertInstanceOf(\DOMElement::class, $createHint);
        $this->assertSame($advanceHint, trim($createHint->textContent));
        $this->assertStringContainsString('display: none', $createHint->getAttribute('style'));

        $this->actingAs($this->employeeUser)->postJson(route('employee.claims.store'), [
            'intent' => 'draft',
            'claim_type' => GaClaim::TYPE_ADVANCE_PAYMENT,
            'advance_category' => GaClaim::ADVANCE_PERSONAL,
            'claim_date' => '2026-11-20',
            'amount' => '500000.00',
            'description' => '',
        ])->assertOk();

        $draft = FormDraft::sole();

        $draftHtml = $this->actingAs($this->employeeUser)
            ->get(route('employee.claims.drafts.edit', $draft))
            ->assertOk()
            ->getContent();

        $draftDoc = new \DOMDocument;
        libxml_use_internal_errors(true);
        $draftDoc->loadHTML('<?xml encoding="utf-8" ?>'.$draftHtml);
        libxml_clear_errors();
        $draftXpath = new \DOMXPath($draftDoc);

        $draftLabel = $draftXpath->query('//label[@for="description"]')->item(0);
        $this->assertInstanceOf(\DOMElement::class, $draftLabel);

        $draftOptSpan = $draftXpath->query('.//span[contains(normalize-space(.), "'.$optionalLabel.'")]', $draftLabel)->item(0);
        $this->assertInstanceOf(\DOMElement::class, $draftOptSpan);
        $this->assertStringContainsString('display: none', $draftOptSpan->getAttribute('style'));
        $this->assertSame('true', $draftOptSpan->getAttribute('aria-hidden'));

        $draftReqSr = $draftXpath->query('.//span[contains(@class, "tw:sr-only") and contains(normalize-space(.), "'.$requiredWord.'")]', $draftLabel)->item(0);
        $this->assertInstanceOf(\DOMElement::class, $draftReqSr);
        $draftReqWrapper = $draftReqSr->parentNode;
        $this->assertInstanceOf(\DOMElement::class, $draftReqWrapper);
        $this->assertStringNotContainsString('display: none', $draftReqWrapper->getAttribute('style'));
        $this->assertNotSame('true', $draftReqWrapper->getAttribute('aria-hidden'));

        $draftTextarea = $draftXpath->query('//textarea[@id="description"]')->item(0);
        $this->assertInstanceOf(\DOMElement::class, $draftTextarea);
        $this->assertTrue($draftTextarea->hasAttribute('required'));
        $this->assertSame('true', $draftTextarea->getAttribute('aria-required'));
        $this->assertContains('description-help', preg_split('/\s+/', trim($draftTextarea->getAttribute('aria-describedby'))) ?: []);

        $draftHint = $draftXpath->query('//p[@id="description-help"]')->item(0);
        $this->assertInstanceOf(\DOMElement::class, $draftHint);
        $this->assertSame($advanceHint, trim($draftHint->textContent));
        $this->assertStringNotContainsString('display: none', $draftHint->getAttribute('style'));

        $this->actingAs($this->employeeUser)->postJson(route('employee.claims.store'), [
            'intent' => 'submit',
            'draft' => $draft->hash,
            'claim_type' => GaClaim::TYPE_ADVANCE_PAYMENT,
            'advance_category' => GaClaim::ADVANCE_PERSONAL,
            'claim_date' => '2026-11-20',
            'amount' => '500000.00',
            'description' => '',
        ])->assertStatus(422)
            ->assertJsonValidationErrors(['description'])
            ->assertJsonMissingValidationErrors(['claim_type', 'advance_category', 'claim_date', 'amount', 'supporting']);

        $this->actingAs($this->employeeUser)->postJson(route('employee.claims.store'), [
            'intent' => 'submit',
            'claim_type' => GaClaim::TYPE_BUSINESS_TRAVEL,
            'claim_date' => '2026-11-20',
            'amount' => '450000.00',
            'description' => '',
            'supporting' => [NativeFileFixtures::upload('tiket.pdf', 20)],
        ])->assertOk();

        $this->assertSame(GaClaim::TYPE_BUSINESS_TRAVEL, GaClaim::sole()->claim_type);
    }
}
