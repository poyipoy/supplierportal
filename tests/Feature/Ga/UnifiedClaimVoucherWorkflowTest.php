<?php

namespace Tests\Feature\Ga;

use App\Exports\PaymentBatchTransferSheetRenderer;
use App\Models\Employee;
use App\Models\GaClaim;
use App\Models\LocalInvoice;
use App\Models\PaymentBatch;
use App\Models\PaymentVoucher;
use App\Models\Supplier;
use App\Models\SupplierBankAccount;
use App\Models\SupplierScope;
use App\Models\User;
use App\Services\Ga\EmployeeBankAccountService;
use App\Services\Ga\GaClaimService;
use App\Services\Payment\PaymentBatchService;
use App\Services\Payment\PaymentExecutionService;
use App\Support\BankTransferMapping;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Tests\Support\GaNominativeFixtures;
use Tests\Support\NativeFileFixtures;
use Tests\TestCase;

class UnifiedClaimVoucherWorkflowTest extends TestCase
{
    use GaNominativeFixtures;
    use RefreshDatabase;

    private User $gaUser;

    private User $finance;

    private User $purchasing;

    private User $qc;

    private User $employeeUser;

    private User $otherEmployeeUser;

    private Employee $employeeProfile;

    private Employee $otherEmployeeProfile;

    private Employee $qcProfile;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('private');

        $this->gaUser = User::factory()->create(['name' => 'GA Admin', 'role' => 'ga', 'is_active' => true, 'account_status' => User::ACCOUNT_STATUS_ACTIVE]);
        $this->finance = User::factory()->create(['name' => 'Finance Approver', 'role' => 'finance', 'is_active' => true, 'account_status' => User::ACCOUNT_STATUS_ACTIVE]);
        $this->purchasing = User::factory()->create(['name' => 'Purchasing Staff', 'role' => 'purchasing', 'is_active' => true, 'account_status' => User::ACCOUNT_STATUS_ACTIVE]);
        $this->qc = User::factory()->create(['name' => 'QC Inspector', 'role' => 'qc', 'is_active' => true, 'account_status' => User::ACCOUNT_STATUS_ACTIVE]);

        $this->employeeUser = User::factory()->create([
            'name' => 'Sari Utami',
            'email' => 'sari.utami@adasi.co.id',
            'role' => 'employee',
            'is_active' => true,
            'account_status' => User::ACCOUNT_STATUS_ACTIVE,
            'must_change_password' => false,
        ]);
        $this->otherEmployeeUser = User::factory()->create([
            'name' => 'Budi Hartono',
            'email' => 'budi.hartono@adasi.co.id',
            'role' => 'employee',
            'is_active' => true,
            'account_status' => User::ACCOUNT_STATUS_ACTIVE,
            'must_change_password' => false,
        ]);

        $this->employeeProfile = Employee::create([
            'user_id' => $this->employeeUser->id,
            'name' => 'Sari Utami',
            'department' => 'HR & Legal',
            'bank_name' => 'BANK BCA',
            'account_number' => '8765432109',
            'account_holder_name' => 'Sari Utami',
            'is_active' => true,
        ]);

        $this->otherEmployeeProfile = Employee::create([
            'user_id' => $this->otherEmployeeUser->id,
            'name' => 'Budi Hartono',
            'department' => 'Maintenance',
            'bank_name' => 'BANK MANDIRI',
            'account_number' => '1300012345678',
            'account_holder_name' => 'Budi Hartono',
            'is_active' => true,
        ]);

        $this->qcProfile = Employee::create([
            'user_id' => $this->qc->id,
            'name' => 'QC Inspector',
            'department' => 'Quality Control',
            'bank_name' => 'BANK BCA',
            'account_number' => '5556667778',
            'account_holder_name' => 'QC Inspector',
            'is_active' => true,
        ]);
    }

    public function test_digital_supporting_attachment_is_mandatory_for_all_claim_types(): void
    {
        // Mandatory supporting types: Business Travel & Reimburse/Claim (plus Manual/Supplier vouchers).
        foreach ([GaClaim::TYPE_BUSINESS_TRAVEL, GaClaim::TYPE_REIMBURSE_CLAIM] as $claimType) {
            $this->actingAs($this->employeeUser)
                ->postJson(route('employee.claims.store'), [
                    'claim_type' => $claimType,
                    'claim_date' => '2026-11-20',
                    'amount' => '350000.00',
                    'description' => 'Pengajuan tanpa bukti lampiran',
                ])
                ->assertStatus(422)
                ->assertJsonValidationErrors('supporting');
        }

        $this->assertSame(0, GaClaim::count());

        // Optional supporting types succeed without files on create: Entertainment Sales, UPD Employee, UPD Sales, Advance Payment.
        $this->actingAs($this->employeeUser)
            ->postJson(route('employee.claims.store'), [
                'claim_type' => GaClaim::TYPE_UPD_EMPLOYEE,
                'upd_period' => '2026-11',
                'upd_items' => [[
                    'item_date' => '2026-11-20',
                    'claim_description' => 'BENSIN',
                    'destination' => 'Cikarang',
                    'eligibility_code' => 'E',
                    'amount' => '150000.00',
                ]],
            ])
            ->assertOk();

        $this->actingAs($this->employeeUser)
            ->postJson(route('employee.claims.store'), [
                'claim_type' => GaClaim::TYPE_ENTERTAINMENT_SALES,
                'entertainment_items' => [[
                    'given_on' => '2026-11-20',
                    'type' => 'dinner',
                    'venue_name' => 'Resto Maju',
                    'venue_address' => 'Bekasi',
                    'amount' => '250000.00',
                    'total_person' => 2,
                    'relations' => [[
                        'name' => 'Pak Hendro',
                        'position' => 'Manager',
                        'company' => 'PT Klien',
                        'business_type' => 'Manufaktur',
                    ]],
                ]],
            ])
            ->assertOk();

        // Resubmit also treats UPD / Entertainment / Advance as optional and Business Travel without docs as required.
        $updClaim = GaClaim::where('claim_type', GaClaim::TYPE_UPD_EMPLOYEE)->firstOrFail();
        $updClaim->update(['status' => GaClaim::STATUS_NEED_REVISION]);
        $this->actingAs($this->employeeUser)
            ->postJson(route('employee.claims.resubmit', $updClaim), [
                'claim_type' => GaClaim::TYPE_UPD_EMPLOYEE,
                'upd_period' => '2026-11',
                'upd_items' => [[
                    'item_date' => '2026-11-20',
                    'claim_description' => 'BENSIN',
                    'destination' => 'Cikarang',
                    'eligibility_code' => 'E',
                    'amount' => '175000.00',
                ]],
            ])
            ->assertOk();

        $travelClaim = app(GaClaimService::class)->submitClaim($this->employeeUser, [
            'claim_type' => GaClaim::TYPE_BUSINESS_TRAVEL,
            'claim_date' => '2026-11-21',
            'amount' => '400000.00',
            'description' => 'Dinas luar kota',
        ]);
        $travelClaim->update(['status' => GaClaim::STATUS_NEED_REVISION]);
        $this->actingAs($this->employeeUser)
            ->postJson(route('employee.claims.resubmit', $travelClaim), [
                'claim_type' => GaClaim::TYPE_BUSINESS_TRAVEL,
                'claim_date' => '2026-11-21',
                'amount' => '400000.00',
                'description' => 'Dinas luar kota tanpa dokumen',
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('supporting');
    }

    public function test_employee_self_service_lifecycle_goes_directly_to_finance_without_ga_verification(): void
    {
        $this->actingAs($this->employeeUser)
            ->get('/dashboard')
            ->assertRedirect(route('employee.claims.index'));

        // Tampered employee_id is ignored and locked to authenticated employee
        $submitResponse = $this->actingAs($this->employeeUser)
            ->postJson(route('employee.claims.store'), [
                'employee_id' => $this->otherEmployeeProfile->id,
                'claim_type' => GaClaim::TYPE_BUSINESS_TRAVEL,
                'claim_date' => '2026-11-20',
                'amount' => '850000.00',
                'description' => 'Perjalanan dinas audit vendor Karawang',
                'supporting' => NativeFileFixtures::upload('bukti-tol-hotel.pdf', 40),
            ]);

        $claim = GaClaim::with('documents')->firstOrFail();
        $submitResponse->assertOk()
            ->assertJson(['redirect' => route('employee.claims.show', $claim)]);

        $this->assertSame($this->employeeProfile->id, $claim->employee_id);
        $this->assertSame(GaClaim::STATUS_SUBMITTED, $claim->status);
        $this->assertNull($claim->paymentVoucher);

        $doc = $claim->documents->firstOrFail();

        // IDOR check: another employee CANNOT view claim or download document; GA CAN view via Payment Voucher parity
        $this->actingAs($this->otherEmployeeUser)
            ->get(route('employee.claims.show', $claim))
            ->assertForbidden();
        $this->actingAs($this->otherEmployeeUser)
            ->get(route('ga-claim-documents.show', $doc))
            ->assertForbidden();
        $this->actingAs($this->gaUser)
            ->get(route('ga-claim-documents.show', $doc))
            ->assertOk();

        // Finance directly requests revision from SUBMITTED (no GA verification step)
        $this->actingAs($this->finance)
            ->post(route('finance.ga-claims.verify', $claim), [
                'decision' => 'revision',
                'reason' => 'Mohon sesuaikan nominal dengan plafon makan perjalanan dinas.',
            ])
            ->assertRedirect();

        $claim->refresh();
        $this->assertSame(GaClaim::STATUS_NEED_REVISION, $claim->status);
        $this->assertSame(0, PaymentVoucher::count(), 'No VC sequence wasted on revised claim');

        // Employee resubmits from their own account (NEED_REVISION -> SUBMITTED, rev 2)
        $this->actingAs($this->employeeUser)
            ->postJson(route('employee.claims.resubmit', $claim), [
                'claim_type' => GaClaim::TYPE_BUSINESS_TRAVEL,
                'claim_date' => '2026-11-20',
                'amount' => '825000.00',
                'description' => 'Perjalanan dinas sesuai plafon',
                'supporting' => NativeFileFixtures::upload('bukti-lengkap-rev2.pdf', 50),
            ])
            ->assertOk();

        $claim->refresh();
        $this->assertSame(GaClaim::STATUS_SUBMITTED, $claim->status);
        $this->assertSame(2, $claim->revision_number);

        // Finance approves directly from SUBMITTED -> READY_TO_PAY + auto-issues VC/YYMM/NNNN
        $this->actingAs($this->finance)
            ->post(route('finance.ga-claims.verify', $claim), [
                'decision' => 'approve',
            ])
            ->assertRedirect();

        $claim->refresh();
        $this->assertSame(GaClaim::STATUS_READY_TO_PAY, $claim->status);
        $this->assertNull($claim->basic_verified_by);

        $voucher = $claim->paymentVoucher()->firstOrFail();
        $this->assertMatchesRegularExpression('/^VC\/\d{4}\/\d{4}$/', $voucher->voucher_number);
        $this->assertSame(PaymentVoucher::DEPT_FINANCE, $voucher->source_department);
        $this->assertSame(PaymentVoucher::STATUS_FINAL, $voucher->status);
        $this->assertSame(PaymentVoucher::METHOD_BANK, $voucher->payment_method);
        $this->assertSame(PaymentVoucher::PAYEE_EMPLOYEE, $voucher->payee_type);
        $this->assertSame($this->employeeProfile->id, $voucher->payee_employee_id);
        $this->assertSame('825000.00', $voucher->net_amount);
        $this->assertSame('BANK BCA', $voucher->bank_name_snapshot);
        $this->assertSame('8765432109', $voucher->bank_account_snapshot);
        $this->assertSame($claim->claim_number, $voucher->reference_number);

        // Standalone void on claim-backed voucher MUST be forbidden
        $this->actingAs($this->finance)
            ->post(route('finance.payment-vouchers.void', $voucher), [
                'void_reason' => 'Attempt standalone void',
            ])
            ->assertForbidden();

        // Employee and Finance can render the official PDF
        $this->actingAs($this->employeeUser)
            ->get(route('employee.claims.voucher.print', $claim))
            ->assertOk()
            ->assertHeader('Content-Type', 'application/pdf');

        $this->actingAs($this->finance)
            ->get(route('finance.ga-claims.voucher.print', $claim))
            ->assertOk()
            ->assertHeader('Content-Type', 'application/pdf');

        // Batch into DRP Claim (DRP-CLM-*) and settle to PAID
        /** @var PaymentBatchService $batchService */
        $batchService = app(PaymentBatchService::class);
        $batch = $batchService->finalizeBatch(
            $batchService->createGaBatch($this->finance, [$claim->id]),
            $this->finance
        );
        $this->assertInstanceOf(PaymentBatch::class, $batch);
        $this->assertStringStartsWith('DRP-CLM-', $batch->batch_number);

        $group = $batch->groups->firstOrFail();
        $this->assertSame($voucher->voucher_number, $group->voucher_number);
        app(PaymentExecutionService::class)->markGroupPaid($group, [
            'transfer_reference' => 'TRF-BCA-99001',
            'transfer_date' => '2026-11-20',
        ], $this->finance);

        $this->assertSame(GaClaim::STATUS_PAID, $claim->fresh()->status);
    }

    public function test_payment_voucher_active_employee_skips_ga_and_completes_drp_claim_export_transfer_and_mark_paid(): void
    {
        Queue::fake();

        // Add secondary multi-bank account for Sari (PERMATA BANK) and Budi (SEABANK)
        $bankService = app(EmployeeBankAccountService::class);
        $sariPermata = $bankService->create($this->employeeProfile, [
            'bank_name' => 'PERMATA BANK',
            'account_number' => '4100889900',
            'account_holder_name' => 'Sari Utami',
            'label' => 'Operasional',
        ], $this->gaUser);

        $budiSeabank = $bankService->create($this->otherEmployeeProfile, [
            'bank_name' => 'SEABANK',
            'account_number' => '901234567890',
            'account_holder_name' => 'Budi Hartono',
            'label' => 'Digital',
        ], $this->gaUser);

        // Cross-employee bank account IDOR via Payment Voucher form MUST be rejected
        $this->actingAs($this->finance)
            ->postJson(route('finance.payment-vouchers.store'), [
                'payee_type' => PaymentVoucher::PAYEE_EMPLOYEE,
                'payee_employee_id' => $this->employeeProfile->id,
                'employee_bank_account_id' => $budiSeabank->id,
                'claim_type' => GaClaim::TYPE_REIMBURSE_CLAIM,
                'voucher_date' => '2026-11-21',
                'dpp_amount' => '150000.00',
                'description' => 'IDOR bank test',
                'supporting' => NativeFileFixtures::upload('idor.pdf', 20),
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('employee_bank_account_id');

        // 1. Finance submits Active Employee with secondary PERMATA BANK -> immediately READY_TO_PAY + VC issued
        $financeSubmit = $this->actingAs($this->finance)
            ->postJson(route('finance.payment-vouchers.store'), [
                'payee_type' => PaymentVoucher::PAYEE_EMPLOYEE,
                'payee_employee_id' => $this->employeeProfile->id,
                'employee_bank_account_id' => $sariPermata->id,
                'claim_type' => GaClaim::TYPE_ENTERTAINMENT_SALES,
                'voucher_date' => '2026-11-21',
                'dpp_amount' => '650000.00',
                'description' => 'Jamuan operasional klien',
                'supporting' => NativeFileFixtures::upload('nota-entertain.pdf', 35),
                ...$this->nominativePayload(),
            ]);

        $claim1 = GaClaim::where('employee_id', $this->employeeProfile->id)->firstOrFail();
        $financeSubmit->assertOk()
            ->assertJson(['redirect' => route('finance.ga-claims.show', $claim1)]);

        $this->assertSame(GaClaim::STATUS_READY_TO_PAY, $claim1->status);
        $this->assertSame($sariPermata->id, $claim1->employee_bank_account_id);
        $this->assertSame('PERMATA BANK', $claim1->approved_bank_snapshot['bank_name']);
        $this->assertNotNull($claim1->approved_bank_hash);
        $this->assertNotNull($claim1->ready_to_pay_at);
        $voucher1 = $claim1->paymentVoucher()->firstOrFail();
        $this->assertSame(PaymentVoucher::DEPT_FINANCE, $voucher1->source_department);
        $this->assertSame('PERMATA BANK', $voucher1->bank_name_snapshot);

        // 2. Purchasing submits Active Employee with SEABANK -> immediately READY_TO_PAY + VC issued
        $purchasingSubmit = $this->actingAs($this->purchasing)
            ->postJson(route('purchasing.payment-vouchers.store'), [
                'payee_type' => PaymentVoucher::PAYEE_EMPLOYEE,
                'payee_employee_id' => $this->otherEmployeeProfile->id,
                'employee_bank_account_id' => $budiSeabank->id,
                'claim_type' => GaClaim::TYPE_REIMBURSE_CLAIM,
                'voucher_date' => '2026-11-21',
                'dpp_amount' => '420000.00',
                'description' => 'Reimburse parkir & kurir dokumen bea cukai',
                'supporting' => NativeFileFixtures::upload('struk-parkir.pdf', 30),
            ]);

        $claim2 = GaClaim::where('employee_id', $this->otherEmployeeProfile->id)->firstOrFail();
        $purchasingSubmit->assertOk()
            ->assertJson(['redirect' => route('purchasing.payment-vouchers.claims.show', $claim2)]);

        $this->assertSame(GaClaim::STATUS_READY_TO_PAY, $claim2->status);
        $voucher2 = $claim2->paymentVoucher()->firstOrFail();
        $this->assertSame(PaymentVoucher::DEPT_PURCHASING, $voucher2->source_department);
        $this->assertSame('SEABANK', $voucher2->bank_name_snapshot);

        // 3. Both claims immediately appear in DRP Claim candidates (finance.drp.ga)
        $this->actingAs($this->finance)
            ->get(route('finance.drp.ga'))
            ->assertOk()
            ->assertSee('DRP Claim')
            ->assertSee($claim1->claim_number)
            ->assertSee($voucher1->voucher_number)
            ->assertSee($claim2->claim_number)
            ->assertSee($voucher2->voucher_number);

        // 4. Create DRP Claim batch via HTTP
        $this->actingAs($this->finance)
            ->post(route('finance.drp.ga.create'), [
                'claim_ids' => [$claim1->id, $claim2->id],
                'notes' => 'Batch DRP Claim Mingguan',
            ])
            ->assertRedirect();

        $claimBatch = PaymentBatch::where('batch_type', PaymentBatch::TYPE_GA)->latest('id')->firstOrFail();
        $this->assertStringStartsWith('DRP-CLM-', $claimBatch->batch_number);
        $this->assertSame(PaymentBatch::STATUS_DRAFT, $claimBatch->status);
        $this->assertSame('0.00', (string) $claimBatch->total_bank_fee);
        $this->assertSame('1070000.00', (string) $claimBatch->total_net_amount);

        // 5. DRAFT DRP Claim batch CANNOT be exported (HTTP 422) and checkbox is disabled in DRP Claim UI
        $this->actingAs($this->finance)
            ->postJson(route('finance.drp.export-transfer'), [
                'batch_ids' => [$claimBatch->hash],
            ])
            ->assertStatus(422);

        $this->actingAs($this->finance)
            ->get(route('finance.drp.ga'))
            ->assertOk()
            ->assertSee('data-adasi-ag-grid', false);

        $draftBatchRow = collect($this->actingAs($this->finance)
            ->getJson(route('finance.drp.ga.batches.grid-data'))
            ->assertOk()
            ->json('data'))->firstWhere('id', $claimBatch->hash);
        $this->assertNotNull($draftBatchRow);
        $this->assertFalse((bool) ($draftBatchRow['meta']['selectable'] ?? false));

        // 6. Finalize DRP Claim batch
        $this->actingAs($this->finance)
            ->post(route('finance.drp.finalize', $claimBatch))
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        $claimBatch->refresh();
        $this->assertSame(PaymentBatch::STATUS_FINALIZED, $claimBatch->status);

        // Selection now enabled on DRP Claim, DRP Paid, and single export button visible on DRP Show
        $this->actingAs($this->finance)
            ->get(route('finance.drp.ga'))
            ->assertOk()
            ->assertSee('data-adasi-ag-grid', false);
        $finalizedGaRow = collect($this->actingAs($this->finance)
            ->getJson(route('finance.drp.ga.batches.grid-data'))
            ->assertOk()
            ->json('data'))->firstWhere('id', $claimBatch->hash);
        $this->assertNotNull($finalizedGaRow);
        $this->assertTrue((bool) ($finalizedGaRow['meta']['selectable'] ?? false));

        $this->actingAs($this->finance)
            ->get(route('finance.drp.paid.index'))
            ->assertOk()
            ->assertSee('data-adasi-ag-grid', false);
        $finalizedPaidRow = collect($this->actingAs($this->finance)
            ->getJson(route('finance.drp.paid.grid-data'))
            ->assertOk()
            ->json('data'))->firstWhere('id', $claimBatch->hash);
        $this->assertNotNull($finalizedPaidRow);
        $this->assertTrue((bool) ($finalizedPaidRow['meta']['selectable'] ?? false));

        $this->actingAs($this->finance)
            ->get(route('finance.drp.show', $claimBatch))
            ->assertOk()
            ->assertSee('id="btnExportTransferSingle"', false)
            ->assertSee($voucher1->voucher_number)
            ->assertSee($voucher2->voucher_number);

        // 7. Out-of-band DB tamper on employee bank account blocks Export Transfer (HTTP 422)
        DB::table('employee_bank_accounts')->where('id', $sariPermata->id)->update(['account_number' => '9999999999']);
        $this->actingAs($this->finance)
            ->postJson(route('finance.drp.export-transfer'), [
                'batch_ids' => [$claimBatch->hash],
            ])
            ->assertStatus(422);
        DB::table('employee_bank_accounts')->where('id', $sariPermata->id)->update(['account_number' => '4100889900']);

        // 8. Also prepare a finalized DRP Supplier batch to test MIXED Export Transfer (Supplier + DRP Claim)
        $supplierUser = User::factory()->create(['role' => 'supplier', 'is_active' => true]);
        SupplierScope::create(['supplier_id' => $supplierUser->id, 'scope' => 'local']);
        Supplier::create([
            'user_id' => $supplierUser->id,
            'company_name' => 'PT Mitra Logam',
            'pic_email' => 'ap@mitralogam.co.id',
        ]);
        $supplierBank = SupplierBankAccount::create([
            'supplier_id' => $supplierUser->id,
            'bank_name' => 'BANK BCA',
            'account_number' => '5220001122',
            'account_holder_name' => 'PT MITRA LOGAM',
            'status' => 'VERIFIED',
            'is_active' => true,
        ]);
        $invoice = LocalInvoice::create([
            'supplier_id' => $supplierUser->id,
            'submission_number' => 'SUB-MIX-2026-0001',
            'invoice_number' => 'INV-MIX-2026-01',
            'po_number' => 'PO-MIX-01',
            'invoice_date' => '2026-11-20',
            'due_date' => '2026-12-20',
            'invoice_amount' => '1000000.00',
            'tax_amount' => '0.00',
            'total_amount' => '1000000.00',
            'payment_term_days_snapshot' => 30,
            'status' => LocalInvoice::STATUS_READY_TO_PAY,
            'submitted_at' => now(),
            'ready_to_pay_at' => now(),
            'approved_bank_snapshot' => $supplierBank->only(['bank_name', 'account_number', 'account_holder_name']),
            'approved_bank_hash' => hash('sha256', json_encode($supplierBank->only(['bank_name', 'account_number', 'account_holder_name']), JSON_THROW_ON_ERROR)),
        ]);
        $batchService = app(PaymentBatchService::class);
        $supplierBatch = $batchService->finalizeBatch(
            $batchService->createSupplierBatch($this->finance, [$invoice->id]),
            $this->finance
        );

        // Bulk mixed Export Transfer (DRP Supplier + DRP Claim) succeeds with 202 and locks transfer_exported_at
        $exportResponse = $this->actingAs($this->finance)
            ->postJson(route('finance.drp.export-transfer'), [
                'batch_ids' => [$supplierBatch->hash, $claimBatch->hash],
            ]);

        $exportResponse->assertStatus(202)
            ->assertJsonStructure(['message', 'export_job_id', 'status_url']);

        $this->assertNotNull($claimBatch->fresh()->transfer_exported_at);
        $this->assertNotNull($supplierBatch->fresh()->transfer_exported_at);

        // 9. Programmatically render TARIKAN TRANSFER spreadsheet and verify exact cell contents
        $loadedBatches = PaymentBatch::whereIn('id', [$claimBatch->id, $supplierBatch->id])
            ->with([
                'groups' => fn ($q) => $q->orderBy('id')->with([
                    'items' => fn ($iq) => $iq->orderBy('id')->with('payable'),
                ]),
            ])
            ->orderBy('created_at')
            ->orderBy('id')
            ->get();

        $spreadsheet = app(PaymentBatchTransferSheetRenderer::class)->render($loadedBatches);
        $dataSheet = $spreadsheet->getSheetByName('Data');
        $this->assertNotNull($dataSheet);

        // Collect rendered rows (data rows start at row 2)
        $renderedByAcc = [];
        for ($row = 2; $row <= $dataSheet->getHighestRow(); $row++) {
            $acc = trim((string) $dataSheet->getCell('F'.$row)->getValue());
            if ($acc !== '') {
                $renderedByAcc[$acc] = [
                    'transaction_id' => (string) $dataSheet->getCell('B'.$row)->getValue(),
                    'transfer_type' => (string) $dataSheet->getCell('C'.$row)->getValue(),
                    'amount' => (string) $dataSheet->getCell('G'.$row)->getValue(),
                    'remark_1' => (string) $dataSheet->getCell('M'.$row)->getValue(),
                    'bic' => (string) $dataSheet->getCell('O'.$row)->getValue(),
                    'email' => (string) $dataSheet->getCell('U'.$row)->getValue(),
                ];
            }
        }

        $this->assertArrayHasKey('4100889900', $renderedByAcc);
        $this->assertStringStartsWith('CLM-', $renderedByAcc['4100889900']['transaction_id']);
        $this->assertSame('LLG', $renderedByAcc['4100889900']['transfer_type']);
        $this->assertSame('650000.00', $renderedByAcc['4100889900']['amount']);
        $this->assertSame($voucher1->voucher_number, $renderedByAcc['4100889900']['remark_1']);
        $this->assertSame('BBBAIDJA', $renderedByAcc['4100889900']['bic']);
        $this->assertSame('sari.utami@adasi.co.id', $renderedByAcc['4100889900']['email']);

        $this->assertArrayHasKey('901234567890', $renderedByAcc);
        $this->assertSame('LLG', $renderedByAcc['901234567890']['transfer_type']);
        $this->assertSame('420000.00', $renderedByAcc['901234567890']['amount']);
        $this->assertSame($voucher2->voucher_number, $renderedByAcc['901234567890']['remark_1']);
        $this->assertSame('SSPIIDJA', $renderedByAcc['901234567890']['bic']);
        $this->assertSame('budi.hartono@adasi.co.id', $renderedByAcc['901234567890']['email']);

        $this->assertArrayHasKey('5220001122', $renderedByAcc);
        $this->assertSame('BCA', $renderedByAcc['5220001122']['transfer_type']);
        $this->assertSame('INV-MIX-2026-01', $renderedByAcc['5220001122']['remark_1']);
        $this->assertSame('CENAIDJA', $renderedByAcc['5220001122']['bic']);
        $this->assertSame('ap@mitralogam.co.id', $renderedByAcc['5220001122']['email']);

        // 10. Mark Paid on DRP Claim batch transitions batch & claims to PAID
        $this->actingAs($this->finance)
            ->post(route('finance.drp.paid.mark-paid', $claimBatch), [
                'transfer_date' => '2026-11-22',
                'transfer_reference' => 'KBB-CLM-20261122',
                'payment_notes' => 'Transfer batch DRP Claim selesai',
            ])
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        $this->assertSame(PaymentBatch::STATUS_PAID, $claimBatch->fresh()->status);
        $this->assertSame(GaClaim::STATUS_PAID, $claim1->fresh()->status);
        $this->assertSame(GaClaim::STATUS_PAID, $claim2->fresh()->status);

        // Verify official synced BIC codes from TARIKAN TRANSFER.xlsx
        $this->assertSame('JAGBIDJA', BankTransferMapping::resolve('BANK JAGO')['sandi_bic'] ?? null);
        $this->assertSame('IBBKIDJA', BankTransferMapping::resolve('MAYBANK INDONESIA')['sandi_bic'] ?? null);
        $this->assertSame('SBJKIDJA', BankTransferMapping::resolve('BANK SINARMAS')['sandi_bic'] ?? null);
        $this->assertSame('PDJBIDJA', BankTransferMapping::resolve('BANK BJB')['sandi_bic'] ?? null);
    }

    public function test_qc_uses_self_service_and_finance_submitter_can_resubmit_revised_self_service_claim(): void
    {
        $otherFinance = User::factory()->create([
            'name' => 'Other Finance',
            'role' => 'finance',
            'is_active' => true,
            'account_status' => User::ACCOUNT_STATUS_ACTIVE,
        ]);

        // QC staff submits via self-service (stays SUBMITTED awaiting Finance)
        $qcSubmit = $this->actingAs($this->qc)
            ->postJson(route('qc.claims.store'), [
                'claim_type' => GaClaim::TYPE_REIMBURSE_CLAIM,
                'claim_date' => '2026-11-22',
                'amount' => '310000.00',
                'description' => 'Jamuan audit kualitas pelanggan',
                'supporting' => NativeFileFixtures::upload('nota-jamuan.pdf', 35),
            ]);

        $qcClaim = GaClaim::where('employee_id', $this->qcProfile->id)->firstOrFail();
        $qcSubmit->assertOk()
            ->assertJson(['redirect' => route('qc.claims.show', $qcClaim)]);
        $this->assertSame(GaClaim::STATUS_SUBMITTED, $qcClaim->status);

        // Service-created Finance-submitted claim in SUBMITTED can be sent to NEED_REVISION and resubmitted ONLY by submitter
        $claim = app(GaClaimService::class)->submitClaim(
            $this->finance,
            [
                'employee_id' => $this->otherEmployeeProfile->id,
                'claim_type' => GaClaim::TYPE_REIMBURSE_CLAIM,
                'claim_date' => '2026-11-24',
                'amount' => '250000.00',
                'description' => 'Pembelian ATK ruang rapat',
            ],
            ['supporting' => NativeFileFixtures::upload('nota-atk.pdf', 30)],
            directToDrp: false
        );

        $this->actingAs($this->finance)
            ->post(route('finance.ga-claims.verify', $claim), [
                'decision' => 'revision',
                'reason' => 'Mohon lampirkan struk dengan stempel toko.',
            ])
            ->assertRedirect();

        $this->assertSame(GaClaim::STATUS_NEED_REVISION, $claim->fresh()->status);

        // Other Finance user who did not submit cannot resubmit
        $this->actingAs($otherFinance)
            ->postJson(route('finance.ga-claims.resubmit', $claim), [
                'claim_type' => GaClaim::TYPE_REIMBURSE_CLAIM,
                'claim_date' => '2026-11-24',
                'amount' => '250000.00',
                'description' => 'Upaya resubmit pihak lain',
            ])
            ->assertForbidden();

        // Original submitter sees resubmit form and can resubmit
        $this->actingAs($this->finance)
            ->get(route('finance.ga-claims.show', $claim))
            ->assertOk()
            ->assertSee(route('finance.ga-claims.resubmit', $claim), false);

        $this->actingAs($this->finance)
            ->postJson(route('finance.ga-claims.resubmit', $claim), [
                'claim_type' => GaClaim::TYPE_REIMBURSE_CLAIM,
                'claim_date' => '2026-11-24',
                'amount' => '245000.00',
                'description' => 'Pembelian ATK ruang rapat (struk berstempel)',
                'supporting' => NativeFileFixtures::upload('nota-atk-rev2.pdf', 35),
            ])
            ->assertOk()
            ->assertJson(['redirect' => route('finance.ga-claims.show', $claim)]);

        $claim->refresh();
        $this->assertSame(GaClaim::STATUS_SUBMITTED, $claim->status);
        $this->assertSame(2, $claim->revision_number);
        $this->assertSame('245000.00', $claim->amount);
    }

    public function test_inactive_linked_employee_sees_inactive_notice_and_status_filters_reject_invalid_values(): void
    {
        $this->qcProfile->update(['is_active' => false]);

        $this->actingAs($this->qc)
            ->get(route('qc.claims.create'))
            ->assertOk()
            ->assertSeeText(__('ga.self_service.inactive_title'))
            ->assertDontSeeText(__('ga.self_service.unlinked_title'));

        $this->actingAs($this->employeeUser)
            ->getJson(route('employee.claims.index', ['status' => 'INVALID_STATUS']))
            ->assertStatus(422)
            ->assertJsonValidationErrors('status');

        $this->actingAs($this->finance)
            ->getJson(route('finance.payment-vouchers.index', ['tab' => 'claims', 'status' => 'INVALID_STATUS']))
            ->assertStatus(422)
            ->assertJsonValidationErrors('status');
    }

    public function test_purchasing_can_view_all_employee_claims_and_vouchers_like_finance_without_mutation_escalation(): void
    {
        // Employee submits Claim #1 -> Finance approves directly (no GA verification)
        $this->actingAs($this->employeeUser)
            ->postJson(route('employee.claims.store'), [
                'claim_type' => GaClaim::TYPE_BUSINESS_TRAVEL,
                'claim_date' => '2026-11-25',
                'amount' => '600000.00',
                'description' => 'Perjalanan dinas karyawan lain',
                'supporting' => NativeFileFixtures::upload('bukti-emp-1.pdf', 30),
            ])
            ->assertOk();

        $approvedClaim = GaClaim::with('documents')->latest('id')->firstOrFail();
        $approvedDoc = $approvedClaim->documents->firstOrFail();

        $this->actingAs($this->finance)
            ->post(route('finance.ga-claims.verify', $approvedClaim), ['approve' => 1])
            ->assertRedirect();

        $approvedClaim->refresh();
        $voucher = $approvedClaim->paymentVoucher()->firstOrFail();

        // Other Employee submits Claim #2 -> Finance requests revision (NEED_REVISION)
        $this->actingAs($this->otherEmployeeUser)
            ->postJson(route('employee.claims.store'), [
                'claim_type' => GaClaim::TYPE_REIMBURSE_CLAIM,
                'claim_date' => '2026-11-26',
                'amount' => '175000.00',
                'description' => 'Reimburse transportasi karyawan kedua',
                'supporting' => NativeFileFixtures::upload('bukti-emp-2.pdf', 25),
            ])
            ->assertOk();

        $revisedClaim = GaClaim::latest('id')->firstOrFail();

        $this->actingAs($this->finance)
            ->post(route('finance.ga-claims.verify', $revisedClaim), [
                'decision' => 'revision',
                'reason' => 'Lampirkan struk lengkap.',
            ])
            ->assertRedirect();

        // Purchasing sees ALL employee claims on Tab 2 and auto-issued voucher on Tab 1
        $this->actingAs($this->purchasing)
            ->get(route('purchasing.payment-vouchers.index', ['tab' => 'claims']))
            ->assertOk()
            ->assertSee($approvedClaim->claim_number)
            ->assertSee($revisedClaim->claim_number)
            ->assertSee($voucher->voucher_number);

        $this->actingAs($this->purchasing)
            ->get(route('purchasing.payment-vouchers.index', ['tab' => 'vouchers']))
            ->assertOk()
            ->assertSee($voucher->voucher_number);

        // Purchasing can open claim detail, download supporting doc, open voucher detail, and print PDF
        $this->actingAs($this->purchasing)
            ->get(route('purchasing.payment-vouchers.claims.show', $approvedClaim))
            ->assertOk()
            ->assertSee($approvedClaim->claim_number);

        $this->actingAs($this->purchasing)
            ->get(route('ga-claim-documents.show', $approvedDoc))
            ->assertOk();

        $this->actingAs($this->purchasing)
            ->get(route('purchasing.payment-vouchers.show', $voucher))
            ->assertOk()
            ->assertSee(route('purchasing.payment-vouchers.claims.show', $approvedClaim), false);

        $this->actingAs($this->purchasing)
            ->get(route('purchasing.payment-vouchers.claims.voucher.print', $approvedClaim))
            ->assertOk()
            ->assertHeader('Content-Type', 'application/pdf');

        $this->actingAs($this->purchasing)
            ->get(route('purchasing.payment-vouchers.print', $voucher))
            ->assertOk()
            ->assertHeader('Content-Type', 'application/pdf');

        // Least-privilege checks
        $this->actingAs($this->purchasing)
            ->get(route('purchasing.payment-vouchers.claims.show', $revisedClaim))
            ->assertOk()
            ->assertDontSee(route('purchasing.payment-vouchers.claims.resubmit', $revisedClaim), false);

        $this->actingAs($this->purchasing)
            ->postJson(route('purchasing.payment-vouchers.claims.resubmit', $revisedClaim), [
                'claim_type' => GaClaim::TYPE_REIMBURSE_CLAIM,
                'claim_date' => '2026-11-26',
                'amount' => '175000.00',
            ])
            ->assertForbidden();

        $this->actingAs($this->purchasing)
            ->post(route('finance.ga-claims.verify', $approvedClaim), ['approve' => 1])
            ->assertForbidden();

        $this->actingAs($this->purchasing)
            ->post(route('purchasing.payment-vouchers.void', $voucher), ['void_reason' => 'Not allowed'])
            ->assertForbidden();

        // GA Claim routes remain removed while GA Employee Master & GA Payment Vouchers are active
        $this->assertFalse(Route::has('ga.claims.index'));
        $this->actingAs($this->gaUser)->get('/ga/claims')->assertNotFound();
        $this->actingAs($this->gaUser)->get(route('ga.dashboard'))->assertOk();
        $this->actingAs($this->gaUser)->get(route('ga.employees.index'))->assertOk();
        $this->actingAs($this->gaUser)->get(route('ga.payment-vouchers.index'))->assertOk();
        $this->actingAs($this->gaUser)->get(route('ga.payment-vouchers.claims.show', $approvedClaim))->assertOk();
        $this->actingAs($this->gaUser)
            ->post(route('finance.ga-claims.verify', $approvedClaim), ['approve' => 1])
            ->assertForbidden();
        $this->actingAs($this->gaUser)
            ->post(route('ga.payment-vouchers.void', $voucher), ['void_reason' => 'Not allowed'])
            ->assertForbidden();

        // Employee IDOR isolation remains intact
        $this->actingAs($this->otherEmployeeUser)
            ->get(route('employee.claims.show', $approvedClaim))
            ->assertForbidden();

        $this->actingAs($this->otherEmployeeUser)
            ->get(route('ga-claim-documents.show', $approvedDoc))
            ->assertForbidden();
    }
}
