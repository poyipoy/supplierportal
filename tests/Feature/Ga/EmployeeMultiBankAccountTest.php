<?php

namespace Tests\Feature\Ga;

use App\Models\Department;
use App\Models\Employee;
use App\Models\EmployeeBankAccount;
use App\Models\GaClaim;
use App\Models\LocalFinanceAuditLog;
use App\Models\PaymentBatch;
use App\Models\PaymentVoucher;
use App\Models\User;
use App\Services\Employee\EmployeeExcelImportService;
use App\Services\Ga\EmployeeBankAccountService;
use App\Services\Ga\GaClaimService;
use App\Services\Ga\GaVerificationService;
use App\Services\Payment\PaymentBatchService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Tests\Support\NativeFileFixtures;
use Tests\TestCase;

class EmployeeMultiBankAccountTest extends TestCase
{
    use RefreshDatabase;

    private User $ga;

    private User $finance;

    private User $employeeUser;

    private Employee $employee;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('private');

        $this->ga = User::factory()->create(['role' => 'ga', 'is_active' => true, 'account_status' => User::ACCOUNT_STATUS_ACTIVE]);
        $this->finance = User::factory()->create(['role' => 'finance', 'is_active' => true, 'account_status' => User::ACCOUNT_STATUS_ACTIVE]);
        $this->employeeUser = User::factory()->create(['role' => 'employee', 'is_active' => true, 'account_status' => User::ACCOUNT_STATUS_ACTIVE]);

        $engineeringDept = Department::create([
            'name' => 'Engineering',
            'is_active' => true,
        ]);

        $this->employee = Employee::create([
            'user_id' => $this->employeeUser->id,
            'name' => 'Raka Pratama',
            'department_id' => $engineeringDept->id,
            'department' => $engineeringDept->name,
            'bank_name' => 'BCA',
            'account_number' => '1110002221',
            'account_holder_name' => 'Raka Pratama',
            'is_active' => true,
        ]);
    }

    private function fakePdf(string $name = 'receipt.pdf'): UploadedFile
    {
        return NativeFileFixtures::upload($name);
    }

    public function test_ga_and_finance_can_manage_multiple_bank_accounts_with_primary_mirror_and_audit_logs(): void
    {
        $primary = $this->employee->primaryBankAccount()->firstOrFail();
        $this->assertTrue($primary->is_primary);
        $this->assertSame(1, $primary->primary_slot);

        // GA adds a second active bank account with label
        $this->actingAs($this->ga)
            ->post(route('ga.employees.bank-accounts.store', $this->employee), [
                'bank_name' => 'MANDIRI',
                'account_number' => '9001122334',
                'account_holder_name' => 'Raka Pratama',
                'label' => 'Operasional',
            ])
            ->assertRedirect(route('ga.employees.show', $this->employee))
            ->assertSessionHasNoErrors();

        $mandiri = EmployeeBankAccount::where('employee_id', $this->employee->id)
            ->where('bank_name', 'MANDIRI')
            ->firstOrFail();
        $this->assertFalse($mandiri->is_primary);
        $this->assertNull($mandiri->primary_slot);
        $this->assertTrue($mandiri->is_active);
        $this->assertSame('Operasional', $mandiri->label);

        // Finance views detail page and promotes Mandiri to Primary
        $this->actingAs($this->finance)
            ->get(route('finance.employees.show', $this->employee))
            ->assertOk()
            ->assertSee('1110002221')
            ->assertSee('9001122334')
            ->assertSee('Operasional');

        $this->actingAs($this->finance)
            ->post(route('finance.employees.bank-accounts.set-primary', [$this->employee, $mandiri]))
            ->assertRedirect(route('finance.employees.show', $this->employee))
            ->assertSessionHasNoErrors();

        $this->assertFalse($primary->fresh()->is_primary);
        $this->assertNull($primary->fresh()->primary_slot);
        $this->assertTrue($mandiri->fresh()->is_primary);
        $this->assertSame(1, $mandiri->fresh()->primary_slot);

        // Employees mirror columns stay synchronized with new Primary
        $refreshedEmployee = $this->employee->fresh();
        $this->assertSame('MANDIRI', $refreshedEmployee->bank_name);
        $this->assertSame('9001122334', $refreshedEmployee->account_number);

        // Secondary account can be edited and deactivated, then reactivated
        $this->actingAs($this->ga)
            ->put(route('ga.employees.bank-accounts.update', [$this->employee, $primary]), [
                'bank_name' => 'BCA',
                'account_number' => '1110002299',
                'account_holder_name' => 'Raka Pratama Updated',
                'label' => 'Pribadi',
            ])
            ->assertRedirect(route('ga.employees.show', $this->employee))
            ->assertSessionHasNoErrors();

        $this->assertSame('1110002299', $primary->fresh()->account_number);
        $this->assertSame('Pribadi', $primary->fresh()->label);

        $this->actingAs($this->ga)
            ->post(route('ga.employees.bank-accounts.toggle-status', [$this->employee, $primary]), ['target_active' => '0'])
            ->assertRedirect(route('ga.employees.show', $this->employee))
            ->assertSessionHasNoErrors();
        $this->assertFalse($primary->fresh()->is_active);

        // Cannot deactivate Primary account
        $this->actingAs($this->ga)
            ->from(route('ga.employees.show', $this->employee))
            ->post(route('ga.employees.bank-accounts.toggle-status', [$this->employee, $mandiri]), ['target_active' => '0'])
            ->assertSessionHasErrors('bank_account');
        $this->assertTrue($mandiri->fresh()->is_active);

        // Cannot set inactive account as Primary
        $this->actingAs($this->ga)
            ->from(route('ga.employees.show', $this->employee))
            ->post(route('ga.employees.bank-accounts.set-primary', [$this->employee, $primary]))
            ->assertSessionHasErrors('bank_account');

        // Audit logs recorded
        $this->assertTrue(LocalFinanceAuditLog::where('action', 'employee_bank_account_created')->exists());
        $this->assertTrue(LocalFinanceAuditLog::where('action', 'employee_primary_bank_changed')->exists());
        $this->assertTrue(LocalFinanceAuditLog::where('action', 'employee_bank_changed')->exists());
        $this->assertTrue(LocalFinanceAuditLog::where('action', 'employee_bank_account_status_changed')->exists());
    }

    public function test_role_authorization_hashid_and_cross_employee_idor_are_enforced(): void
    {
        $otherEmployee = Employee::create([
            'name' => 'Dewi Lestari',
            'department' => 'Finance',
            'bank_name' => 'BNI',
            'account_number' => '8887776661',
            'account_holder_name' => 'Dewi Lestari',
            'is_active' => true,
        ]);
        $otherBank = $otherEmployee->primaryBankAccount()->firstOrFail();
        $ownBank = $this->employee->primaryBankAccount()->firstOrFail();

        $qc = User::factory()->create(['role' => 'qc', 'is_active' => true, 'account_status' => User::ACCOUNT_STATUS_ACTIVE]);
        $purchasing = User::factory()->create(['role' => 'purchasing', 'is_active' => true, 'account_status' => User::ACCOUNT_STATUS_ACTIVE]);
        $supplier = User::factory()->create(['role' => 'supplier', 'is_active' => true, 'account_status' => User::ACCOUNT_STATUS_ACTIVE]);

        foreach ([$this->employeeUser, $qc, $purchasing, $supplier] as $unauthorized) {
            $this->actingAs($unauthorized)->get(route('ga.employees.show', $this->employee))->assertForbidden();
            $this->actingAs($unauthorized)->post(route('ga.employees.bank-accounts.store', $this->employee), [
                'bank_name' => 'BRI',
                'account_number' => '3334445556',
                'account_holder_name' => 'Nope',
            ])->assertForbidden();
        }

        // Raw numeric employee ID is rejected by HasHashids
        $this->actingAs($this->ga)->get("/ga/employees/{$this->employee->id}")->assertNotFound();

        // Cross-employee bank account IDOR in URL is rejected with 404
        $this->actingAs($this->ga)
            ->put(route('ga.employees.bank-accounts.update', [$this->employee, $otherBank]), [
                'bank_name' => 'BNI',
                'account_number' => '9999999999',
                'account_holder_name' => 'Tampered',
            ])
            ->assertNotFound();

        $this->actingAs($this->ga)
            ->post(route('ga.employees.bank-accounts.set-primary', [$this->employee, $otherBank]))
            ->assertNotFound();

        // Self-service claimant cannot submit a claim referencing another employee's bank account
        $this->actingAs($this->employeeUser)
            ->post(route('employee.claims.store'), [
                'employee_bank_account_id' => $otherBank->id,
                'claim_type' => GaClaim::TYPE_REIMBURSE_CLAIM,
                'claim_date' => '2026-11-30',
                'amount' => '150000.00',
                'description' => 'IDOR attempt',
                'supporting' => $this->fakePdf(),
            ])
            ->assertSessionHasErrors('employee_bank_account_id');
        $this->assertSame(0, GaClaim::count());

        // Inactive bank account cannot be picked for claim
        $secondary = app(EmployeeBankAccountService::class)->create($this->employee, [
            'bank_name' => 'BRI',
            'account_number' => '5554443332',
            'account_holder_name' => 'Raka Pratama',
        ], $this->ga);
        app(EmployeeBankAccountService::class)->toggleActive($this->employee, $secondary, false, $this->ga);

        $this->actingAs($this->employeeUser)
            ->post(route('employee.claims.store'), [
                'employee_bank_account_id' => $secondary->id,
                'claim_type' => GaClaim::TYPE_REIMBURSE_CLAIM,
                'claim_date' => '2026-11-30',
                'amount' => '150000.00',
                'supporting' => $this->fakePdf(),
            ])
            ->assertSessionHasErrors('employee_bank_account_id');
        $this->assertSame(0, GaClaim::count());
        $this->assertTrue($ownBank->fresh()->is_active);
    }

    public function test_uniqueness_is_enforced_per_employee_while_cross_employee_duplicate_shows_warning(): void
    {
        // Duplicate (bank_name, account_number) on the SAME employee is rejected
        $this->actingAs($this->ga)
            ->from(route('ga.employees.show', $this->employee))
            ->post(route('ga.employees.bank-accounts.store', $this->employee), [
                'bank_name' => 'bca',
                'account_number' => '1110002221',
                'account_holder_name' => 'Raka Duplicate',
            ])
            ->assertSessionHasErrors('account_number');

        // Same (bank_name, account_number) on a DIFFERENT employee is allowed with visual warning
        $otherEmployee = Employee::create([
            'name' => 'Siti Aminah',
            'department' => 'HR',
            'bank_name' => 'MANDIRI',
            'account_number' => '7776665554',
            'account_holder_name' => 'Siti Aminah',
            'is_active' => true,
        ]);

        $this->actingAs($this->ga)
            ->post(route('ga.employees.bank-accounts.store', $otherEmployee), [
                'bank_name' => 'BCA',
                'account_number' => '1110002221',
                'account_holder_name' => 'Rekening Bersama',
            ])
            ->assertRedirect(route('ga.employees.show', $otherEmployee))
            ->assertSessionHasNoErrors();

        $this->actingAs($this->ga)
            ->get(route('ga.employees.show', $otherEmployee))
            ->assertOk()
            ->assertSee('Raka Pratama');
    }

    public function test_bank_freeze_is_isolated_per_bank_account_and_allows_parallel_claims_and_revision_switch(): void
    {
        $bankService = app(EmployeeBankAccountService::class);
        $claimService = app(GaClaimService::class);
        $verifyService = app(GaVerificationService::class);

        $bankA = $this->employee->primaryBankAccount()->firstOrFail();
        $bankB = $bankService->create($this->employee, [
            'bank_name' => 'MANDIRI',
            'account_number' => '9001122334',
            'account_holder_name' => 'Raka Pratama',
            'label' => 'Operasional',
        ], $this->ga);

        // Claim 1 targets Bank A and passes Finance Verify -> freezes Bank A (READY_TO_PAY)
        $claimA = $claimService->submitClaim($this->employeeUser, [
            'employee_bank_account_id' => $bankA->id,
            'claim_type' => GaClaim::TYPE_REIMBURSE_CLAIM,
            'claim_date' => '2026-11-30',
            'amount' => '250000.00',
            'description' => 'Claim to BCA',
        ], ['supporting' => $this->fakePdf('a.pdf')]);
        $claimA = $verifyService->financeVerify($claimA, $this->finance, true);

        // Editing Bank A is blocked by per-account freeze
        $this->actingAs($this->ga)
            ->from(route('ga.employees.show', $this->employee))
            ->put(route('ga.employees.bank-accounts.update', [$this->employee, $bankA]), [
                'bank_name' => 'BCA',
                'account_number' => '9999999999',
                'account_holder_name' => 'Raka Pratama',
            ])
            ->assertSessionHasErrors('bank_name');
        $this->assertSame('1110002221', $bankA->fresh()->account_number);

        // Meanwhile Bank B can STILL be edited, promoted to primary, and used for Claim 2!
        $this->actingAs($this->ga)
            ->put(route('ga.employees.bank-accounts.update', [$this->employee, $bankB]), [
                'bank_name' => 'MANDIRI',
                'account_number' => '9001122999',
                'account_holder_name' => 'Raka Pratama',
                'label' => 'Operasional Baru',
            ])
            ->assertRedirect(route('ga.employees.show', $this->employee))
            ->assertSessionHasNoErrors();
        $this->assertSame('9001122999', $bankB->fresh()->account_number);

        // Switching primary to Bank B succeeds even while Bank A has an active verified claim
        $bankService->setPrimary($this->employee, $bankB, $this->ga);
        $this->assertTrue($bankB->fresh()->is_primary);
        $this->assertFalse($bankA->fresh()->is_primary);

        // Claim 1 kept Bank A snapshot & voucher locked even after primary changed to Bank B!
        $this->assertSame('BCA', $claimA->approved_bank_snapshot['bank_name']);
        $this->assertSame('1110002221', $claimA->approved_bank_snapshot['account_number']);
        $voucherA = PaymentVoucher::where('ga_claim_id', $claimA->id)->firstOrFail();
        $this->assertSame('BCA', $voucherA->bank_name_snapshot);
        $this->assertSame('1110002221', $voucherA->bank_account_snapshot);

        // Claim 2 starts on Bank A, gets sent to NEED_REVISION by Finance, then switches to Bank B on resubmit!
        $claimB = $claimService->submitClaim($this->employeeUser, [
            'employee_bank_account_id' => $bankA->id,
            'claim_type' => GaClaim::TYPE_BUSINESS_TRAVEL,
            'claim_date' => '2026-11-30',
            'amount' => '400000.00',
            'description' => 'Travel claim',
        ], ['supporting' => $this->fakePdf('b.pdf')]);

        $verifyService->financeVerify($claimB, $this->finance, false, 'Ganti ke rekening operasional Mandiri');

        $this->actingAs($this->employeeUser)
            ->post(route('employee.claims.resubmit', $claimB), [
                'employee_bank_account_id' => $bankB->id,
                'claim_type' => GaClaim::TYPE_BUSINESS_TRAVEL,
                'claim_date' => '2026-11-30',
                'amount' => '400000.00',
                'description' => 'Travel claim revised to Mandiri',
            ])
            ->assertRedirect(route('employee.claims.show', $claimB))
            ->assertSessionHasNoErrors();

        $claimB = $claimB->fresh();
        $this->assertSame($bankB->id, $claimB->employee_bank_account_id);
        $claimB = $verifyService->financeVerify($claimB, $this->finance, true);

        $this->assertSame('MANDIRI', $claimB->approved_bank_snapshot['bank_name']);
        $this->assertSame('9001122999', $claimB->approved_bank_snapshot['account_number']);
        $voucherB = PaymentVoucher::where('ga_claim_id', $claimB->id)->firstOrFail();
        $this->assertSame('MANDIRI', $voucherB->bank_name_snapshot);
        $this->assertSame('9001122999', $voucherB->bank_account_snapshot);
    }

    public function test_drp_ga_groups_by_employee_and_bank_account_and_detects_out_of_band_tampering(): void
    {
        $bankService = app(EmployeeBankAccountService::class);
        $claimService = app(GaClaimService::class);
        $verifyService = app(GaVerificationService::class);
        $batchService = app(PaymentBatchService::class);

        $bankA = $this->employee->primaryBankAccount()->firstOrFail();
        $bankB = $bankService->create($this->employee, [
            'bank_name' => 'MANDIRI',
            'account_number' => '9008887776',
            'account_holder_name' => 'Raka Pratama',
        ], $this->ga);

        $makeReadyClaim = function (EmployeeBankAccount $bank, string $amount) use ($claimService, $verifyService): GaClaim {
            $claim = $claimService->submitClaim($this->employeeUser, [
                'employee_bank_account_id' => $bank->id,
                'claim_type' => GaClaim::TYPE_REIMBURSE_CLAIM,
                'claim_date' => '2026-11-30',
                'amount' => $amount,
                'description' => 'DRP multi-bank test',
            ], ['supporting' => $this->fakePdf()]);

            return $verifyService->financeVerify($claim->fresh(), $this->finance, true);
        };

        $claimA1 = $makeReadyClaim($bankA, '100000.00');
        $claimA2 = $makeReadyClaim($bankA, '150000.00');
        $claimB1 = $makeReadyClaim($bankB, '300000.00');

        // One DRP Claim batch with 3 claims across 2 bank accounts -> produces 2 PaymentGroups!
        $batch = $batchService->createGaBatch($this->finance, [$claimA1->id, $claimA2->id, $claimB1->id]);
        $batch->load('groups.items');

        $this->assertStringStartsWith('DRP-CLM-', $batch->batch_number);
        $this->assertCount(2, $batch->groups);

        $bcaGroup = $batch->groups->firstWhere('bank_name', 'BCA');
        $mandiriGroup = $batch->groups->firstWhere('bank_name', 'MANDIRI');

        $this->assertNotNull($bcaGroup);
        $this->assertNotNull($mandiriGroup);
        $this->assertSame('1110002221', $bcaGroup->account_number);
        $this->assertSame('250000.00', (string) $bcaGroup->subtotal_amount);
        $this->assertCount(2, $bcaGroup->items);

        $this->assertSame('9008887776', $mandiriGroup->account_number);
        $this->assertSame('300000.00', (string) $mandiriGroup->subtotal_amount);
        $this->assertCount(1, $mandiriGroup->items);

        // Out-of-band DB tamper on secondary EmployeeBankAccount blocks batch finalization
        DB::table('employee_bank_accounts')->where('id', $bankB->id)->update(['account_number' => '9999999999']);
        try {
            $batchService->finalizeBatch($batch->fresh(), $this->finance);
            $this->fail('Out-of-band tamper on secondary bank account must block finalizeBatch.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('claim', $e->errors());
        }

        // Restoring original account number allows finalizeBatch to succeed
        DB::table('employee_bank_accounts')->where('id', $bankB->id)->update(['account_number' => '9008887776']);
        $finalized = $batchService->finalizeBatch($batch->fresh(), $this->finance);
        $this->assertSame(PaymentBatch::STATUS_FINALIZED, $finalized->status);
    }

    public function test_excel_import_adds_secondary_bank_without_clobbering_frozen_primary(): void
    {
        $claimService = app(GaClaimService::class);
        $bankA = $this->employee->primaryBankAccount()->firstOrFail();

        $claim = $claimService->submitClaim($this->employeeUser, [
            'employee_bank_account_id' => $bankA->id,
            'claim_type' => GaClaim::TYPE_REIMBURSE_CLAIM,
            'claim_date' => '2026-11-30',
            'amount' => '120000.00',
        ], ['supporting' => $this->fakePdf()]);
        app(GaVerificationService::class)->financeVerify($claim, $this->finance, true);

        // Build temporary xlsx with the same employee name and a NEW bank account
        $spreadsheet = new Spreadsheet;
        $sheet = $spreadsheet->getActiveSheet();
        $sheet->setTitle('Form Responses 1');
        $sheet->fromArray([
            ['Timestamp', 'Email', 'Name', 'Department', 'Bank', 'Holder', 'Account'],
            ['2026-11-30', '', 'Raka Pratama', 'Engineering', 'BRI', 'Raka Pratama', '4455-6677-8899'],
        ]);

        $tmpPath = storage_path('framework/testing/employee_multibank_import.xlsx');
        if (! is_dir(dirname($tmpPath))) {
            mkdir(dirname($tmpPath), 0775, true);
        }
        (new Xlsx($spreadsheet))->save($tmpPath);

        try {
            $stats = app(EmployeeExcelImportService::class)->import($tmpPath, 'Form Responses 1', $this->ga);
            $this->assertSame(1, $stats['updated']);

            $accounts = $this->employee->fresh()->bankAccounts()->get();
            $this->assertCount(2, $accounts);
            $this->assertSame('1110002221', $accounts->firstWhere('is_primary', true)->account_number);
            $this->assertSame('445566778899', $accounts->firstWhere('bank_name', 'BRI')->account_number);
        } finally {
            @unlink($tmpPath);
        }
    }

    public function test_self_service_create_page_renders_radio_picker_for_multiple_accounts_and_readonly_for_single(): void
    {
        // Single active bank -> read-only hidden input
        $singleResp = $this->actingAs($this->employeeUser)->get(route('employee.claims.create'));
        $singleResp->assertOk();
        $singleResp->assertSee('type="hidden" name="employee_bank_account_id"', false);
        $singleResp->assertDontSee('type="radio" name="employee_bank_account_id"', false);

        // Add second active bank -> accessible fieldset radio cards
        app(EmployeeBankAccountService::class)->create($this->employee, [
            'bank_name' => 'MANDIRI',
            'account_number' => '9001122334',
            'account_holder_name' => 'Raka Pratama',
            'label' => 'Operasional',
        ], $this->ga);

        $multiResp = $this->actingAs($this->employeeUser)->get(route('employee.claims.create'));
        $multiResp->assertOk();
        $multiResp->assertSee('type="radio"', false);
        $multiResp->assertSee('name="employee_bank_account_id"', false);
        $multiResp->assertSee('1110002221');
        $multiResp->assertSee('9001122334');
        $multiResp->assertSee('Operasional');
    }
}
