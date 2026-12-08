<?php

namespace Tests\Feature;

use App\Models\Department;
use App\Models\Employee;
use App\Models\GaClaim;
use App\Models\User;
use App\Services\Ga\GaClaimService;
use App\Services\Ga\GaVerificationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use InvalidArgumentException;
use Tests\Support\NativeFileFixtures;
use Tests\TestCase;

class GaClaimWorkflowTest extends TestCase
{
    use RefreshDatabase;

    protected GaClaimService $claimService;

    protected GaVerificationService $verificationService;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('private');
        $this->claimService = app(GaClaimService::class);
        $this->verificationService = app(GaVerificationService::class);
    }

    private function createEmployee(array $attributes = []): Employee
    {
        return Employee::create(array_merge([
            'name' => 'Budi Santoso',
            'department' => 'Sales',
            'bank_name' => 'BCA',
            'account_number' => '1112223334',
            'account_holder_name' => 'Budi Santoso',
            'is_active' => true,
        ], $attributes));
    }

    public function test_employee_claim_submission_generates_claim_and_tt_ga(): void
    {
        app()->setLocale('id');
        $employeeUser = User::factory()->create(['role' => 'employee', 'is_active' => true]);
        $employee = $this->createEmployee(['user_id' => $employeeUser->id]);

        $claim = $this->claimService->submitClaim(
            $employeeUser,
            [
                'claim_type' => GaClaim::TYPE_BUSINESS_TRAVEL,
                'claim_date' => '2026-09-10',
                'amount' => 1500000,
                'description' => 'Dinner with client PT Krakatau',
            ],
            [
                'supporting' => NativeFileFixtures::upload('receipts.pdf', 150),
            ]
        );

        $this->assertNotNull($claim);
        $this->assertSame(GaClaim::STATUS_SUBMITTED, $claim->status);
        $this->assertStringStartsWith('CLM-', $claim->claim_number);
        $this->assertSame('1500000.00', $claim->amount);
        $this->assertSame(
            __('ga.history.submitted', ['employee' => $employee->name], 'id'),
            $claim->statusHistories()->where('event', 'submitted')->firstOrFail()->notes,
        );
        $this->assertSame('Dinner with client PT Krakatau', $claim->description);

        $this->assertNotNull($claim->receipt);
        $this->assertStringStartsWith('TT-GA-', $claim->receipt->receipt_number);
        $this->assertCount(1, $claim->documents);
        $this->assertSame('supporting', $claim->documents->first()->document_type);
    }

    public function test_finance_verifies_submitted_claim_directly_to_ready_to_pay(): void
    {
        $employeeUser = User::factory()->create(['role' => 'employee', 'is_active' => true]);
        $financeUser = User::factory()->create(['role' => 'finance', 'is_active' => true]);
        $this->createEmployee(['user_id' => $employeeUser->id]);

        $claim = $this->claimService->submitClaim(
            $employeeUser,
            [
                'claim_type' => GaClaim::TYPE_BUSINESS_TRAVEL,
                'claim_date' => '2026-09-10',
                'amount' => 750000,
            ],
            [
                'supporting' => NativeFileFixtures::upload('upd_evidence.pdf', 150),
            ]
        );

        $readyToPay = $this->verificationService->financeVerify($claim, $financeUser, approve: true);
        $this->assertSame(GaClaim::STATUS_READY_TO_PAY, $readyToPay->status);
        $this->assertNotNull($readyToPay->ready_to_pay_at);
        $this->assertSame($financeUser->id, $readyToPay->finance_verified_by);
        $this->assertNotNull($readyToPay->paymentVoucher);
    }

    public function test_finance_rejects_claim_without_reason_fails(): void
    {
        $employeeUser = User::factory()->create(['role' => 'employee', 'is_active' => true]);
        $financeUser = User::factory()->create(['role' => 'finance', 'is_active' => true]);
        $this->createEmployee(['user_id' => $employeeUser->id]);

        $claim = $this->claimService->submitClaim(
            $employeeUser,
            [
                'claim_type' => GaClaim::TYPE_REIMBURSE_CLAIM,
                'claim_date' => '2026-09-10',
                'amount' => 500000,
            ],
            [
                'supporting' => NativeFileFixtures::upload('receipts.pdf', 150),
            ]
        );

        $this->expectException(InvalidArgumentException::class);
        $this->verificationService->financeVerify($claim, $financeUser, approve: false, reason: '');
    }

    public function test_finance_cannot_verify_claim_in_need_revision_status(): void
    {
        $employeeUser = User::factory()->create(['role' => 'employee', 'is_active' => true]);
        $financeUser = User::factory()->create(['role' => 'finance', 'is_active' => true]);
        $this->createEmployee(['user_id' => $employeeUser->id]);

        $claim = $this->claimService->submitClaim(
            $employeeUser,
            [
                'claim_type' => GaClaim::TYPE_REIMBURSE_CLAIM,
                'claim_date' => '2026-09-10',
                'amount' => 500000,
            ]
        );
        $this->verificationService->financeVerify($claim, $financeUser, approve: false, reason: 'Incomplete receipt');

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage(__('ga.validation.basic_required'));
        $this->verificationService->financeVerify($claim->fresh(), $financeUser, approve: true);
    }

    public function test_submit_claim_without_supporting_document_succeeds_for_non_entertainment(): void
    {
        $financeUser = User::factory()->create(['role' => 'finance', 'is_active' => true]);
        $employee = $this->createEmployee();

        $claim = $this->claimService->submitClaim(
            $financeUser,
            [
                'employee_id' => $employee->id,
                'claim_type' => GaClaim::TYPE_BUSINESS_TRAVEL,
                'claim_date' => '2026-09-12',
                'amount' => 250000,
            ],
            []
        );

        $this->assertSame(GaClaim::STATUS_SUBMITTED, $claim->status);
        $this->assertCount(0, $claim->documents);
        $this->assertNotNull($claim->receipt);
    }

    public function test_claim_resubmit_increments_revision_and_resets_status(): void
    {
        $employeeUser = User::factory()->create(['role' => 'employee', 'is_active' => true]);
        $financeUser = User::factory()->create(['role' => 'finance', 'is_active' => true]);
        $this->createEmployee(['user_id' => $employeeUser->id]);

        $claim = $this->claimService->submitClaim(
            $employeeUser,
            [
                'claim_type' => GaClaim::TYPE_REIMBURSE_CLAIM,
                'claim_date' => '2026-09-10',
                'amount' => 500000,
            ]
        );

        $this->verificationService->financeVerify($claim, $financeUser, approve: false, reason: 'Kwitansi buram, mohon unggah ulang.');
        $claim->refresh();
        $this->assertSame(GaClaim::STATUS_NEED_REVISION, $claim->status);
        $this->assertSame(1, $claim->revision_number);

        $resubmitted = $this->claimService->resubmitClaim(
            $employeeUser,
            $claim,
            [
                'claim_type' => GaClaim::TYPE_REIMBURSE_CLAIM,
                'claim_date' => '2026-09-11',
                'amount' => 450000,
                'description' => 'Revisi nominal setelah potong diskon',
            ],
            [
                'supporting' => NativeFileFixtures::upload('revisi_kwitansi.pdf', 100),
            ]
        );

        $this->assertSame(GaClaim::STATUS_SUBMITTED, $resubmitted->status);
        $this->assertSame(2, $resubmitted->revision_number);
        $this->assertEquals(450000, $resubmitted->amount);
        $this->assertCount(1, $resubmitted->documents);
        $this->assertSame(2, $resubmitted->documents->first()->revision_number);
    }

    public function test_employee_master_management_via_controller(): void
    {
        $ga = User::factory()->create(['role' => 'ga', 'is_active' => true]);

        for ($i = 1; $i <= 25; $i++) {
            $this->createEmployee(['name' => sprintf('Employee %02d', $i)]);
        }

        $response = $this->actingAs($ga)->get(route('ga.employees.index'));
        $response->assertOk();
        $response->assertSee('id="gaEmployeesGrid"', false);
        $response->assertSee('data-adasi-ag-grid', false);
        $response->assertSee('data-adasi-grid-footer', false);
        $response->assertSee('Showing');
        $response->assertSee('"total":25', false);
        $response->assertDontSee('&laquo;');
        $response->assertDontSee('&raquo;');
        $response->assertSee('Previous');
        $response->assertSee('Next');

        $gridPageTwo = $this->actingAs($ga)
            ->getJson(route('ga.employees.grid-data', ['per_page' => 10, 'page' => 2]))
            ->assertOk();
        $this->assertSame(25, $gridPageTwo->json('pagination.total'));
        $this->assertSame(2, $gridPageTwo->json('pagination.page'));
        $this->assertCount(10, $gridPageTwo->json('data'));

        $maintenance = Department::create(['name' => 'Maintenance', 'is_active' => true]);

        $responseStore = $this->actingAs($ga)->post(route('ga.employees.store'), [
            'name' => 'Bambang Sudirman',
            'department_id' => $maintenance->hash,
            'bank_name' => 'BCA',
            'account_number' => '888777666',
            'account_holder_name' => 'Bambang Sudirman',
        ]);
        $responseStore->assertRedirect();
        $this->assertDatabaseHas('employees', [
            'name' => 'Bambang Sudirman',
            'department_id' => $maintenance->id,
            'department' => 'Maintenance',
            'is_active' => true,
        ]);

        $employee = Employee::where('name', 'Bambang Sudirman')->first();

        $responseUpdate = $this->actingAs($ga)->put(route('ga.employees.update', $employee), [
            'name' => 'Bambang Sudirman SH',
            'bank_name' => 'Mandiri',
            'account_number' => '888777666',
            'account_holder_name' => 'Bambang Sudirman',
            'is_active' => 1,
        ]);
        $responseUpdate->assertRedirect();
        $this->assertSame('Bambang Sudirman SH', $employee->fresh()->name);
        $this->assertSame($maintenance->id, $employee->fresh()->department_id);

        $this->actingAs($ga)->post(route('ga.employees.toggle-status', $employee));
        $this->assertFalse($employee->fresh()->is_active);
    }

    public function test_employee_status_and_action_labels_follow_the_account_locale(): void
    {
        $activeEmployee = $this->createEmployee(['name' => 'Active Employee']);
        $inactiveEmployee = $this->createEmployee(['name' => 'Inactive Employee', 'is_active' => false]);

        foreach (['en', 'id'] as $locale) {
            $ga = User::factory()->create(['role' => 'ga', 'is_active' => true]);
            $ga->preference()->create([...config('user_preferences.defaults'), 'locale' => $locale]);

            $response = $this->actingAs($ga)->get(route('ga.employees.index'))->assertOk();
            $response->assertSeeText(__('ga.labels.employee_status', [], $locale));
            $response->assertSeeText(__('ga.employee_status.active', [], $locale));
            $response->assertSeeText(__('ga.employee_status.inactive', [], $locale));
            $response->assertSeeText(__('ga.employee_action.activate', [], $locale));
            $response->assertSeeText(__('ga.employee_action.deactivate', [], $locale));
            $response->assertSeeText($activeEmployee->name);
            $response->assertSeeText($inactiveEmployee->name);
        }
    }

    public function test_unsupported_employee_resource_routes_are_not_exposed_and_role_protection_is_enforced(): void
    {
        $ga = User::factory()->create(['role' => 'ga', 'is_active' => true]);
        $supplier = User::factory()->create(['role' => 'supplier', 'is_active' => true]);
        $employee = $this->createEmployee();

        $this->assertFalse(Route::has('ga.employees.create'));
        $this->assertTrue(Route::has('ga.employees.show'));
        $this->assertFalse(Route::has('ga.employees.edit'));
        $this->assertFalse(Route::has('ga.employees.destroy'));

        $this->actingAs($ga)->get('/ga/employees/create')->assertNotFound();
        $this->actingAs($ga)->get("/ga/employees/{$employee->id}")->assertNotFound();
        $this->actingAs($ga)->get(route('ga.employees.show', $employee))->assertOk();
        $this->actingAs($ga)->get("/ga/employees/{$employee->id}/edit")->assertNotFound();
        $this->actingAs($ga)->delete("/ga/employees/{$employee->id}")->assertStatus(405);

        $this->actingAs($supplier)->get('/ga/employees')->assertForbidden();
        $this->actingAs($supplier)->post('/ga/employees', [
            'name' => 'Test Employee',
            'department' => 'IT',
            'bank_name' => 'BCA',
            'account_number' => '123',
            'account_holder_name' => 'Test',
        ])->assertForbidden();
    }

    public function test_finance_claim_routes_and_direct_verification(): void
    {
        $finance = User::factory()->create(['role' => 'finance', 'is_active' => true]);
        $employeeUser = User::factory()->create(['role' => 'employee', 'is_active' => true]);
        $this->createEmployee(['user_id' => $employeeUser->id]);

        $claim = $this->claimService->submitClaim(
            $employeeUser,
            [
                'claim_type' => GaClaim::TYPE_BUSINESS_TRAVEL,
                'claim_date' => '2026-09-10',
                'amount' => 1200000,
            ],
            ['supporting' => NativeFileFixtures::upload('receipt.pdf', 100)]
        );

        // Legacy finance.ga-claims.index redirects to unified Payment Voucher Tab 2
        $this->actingAs($finance)
            ->get(route('finance.ga-claims.index'))
            ->assertRedirect(route('finance.payment-vouchers.index', ['tab' => 'claims']));

        // Finance Show renders verification actions directly for SUBMITTED claim
        $this->actingAs($finance)
            ->get(route('finance.ga-claims.show', $claim))
            ->assertOk()
            ->assertSee('1.200.000')
            ->assertSee('name="approve" value="1"', false);

        // Finance Approve directly from SUBMITTED -> READY_TO_PAY
        $responseVerify = $this->actingAs($finance)->post(route('finance.ga-claims.verify', $claim), [
            'approve' => 1,
        ]);
        $responseVerify->assertRedirect();
        $this->assertSame(GaClaim::STATUS_READY_TO_PAY, $claim->fresh()->status);
    }

    public function test_supplier_accounting_and_inactive_ga_cannot_submit_employee_claims(): void
    {
        $supplier = User::factory()->create(['role' => 'supplier', 'is_active' => true]);
        $accounting = User::factory()->create(['role' => 'accounting', 'is_active' => true]);
        $inactiveGa = User::factory()->create(['role' => 'ga', 'is_active' => false]);
        $activeGa = User::factory()->create(['role' => 'ga', 'is_active' => true]);
        $employee = $this->createEmployee();

        foreach ([$supplier, $accounting, $inactiveGa] as $blockedActor) {
            try {
                $this->claimService->submitClaim(
                    $blockedActor,
                    [
                        'employee_id' => $employee->id,
                        'claim_type' => GaClaim::TYPE_BUSINESS_TRAVEL,
                        'claim_date' => '2026-09-10',
                        'amount' => 500000,
                    ],
                    [
                        'supporting' => NativeFileFixtures::upload('doc.pdf', 100),
                    ]
                );
                $this->fail('Expected InvalidArgumentException for role '.$blockedActor->role);
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }

        // Active GA can submit Active Employee claims directly to DRP Claim via Payment Voucher
        $gaClaim = $this->claimService->submitClaim(
            $activeGa,
            [
                'employee_id' => $employee->id,
                'claim_type' => GaClaim::TYPE_BUSINESS_TRAVEL,
                'claim_date' => '2026-09-10',
                'amount' => 500000,
            ],
            [
                'supporting' => NativeFileFixtures::upload('doc.pdf', 100),
            ],
            directToDrp: true,
        );

        $this->assertSame(GaClaim::STATUS_READY_TO_PAY, $gaClaim->status);
        $this->assertNotNull($gaClaim->paymentVoucher);
        $this->assertSame('GA', $gaClaim->paymentVoucher->source_department);
    }

    public function test_ga_dashboard_renders_employee_master_summary_and_ga_claim_routes_are_removed(): void
    {
        $ga = User::factory()->create(['role' => 'ga', 'is_active' => true]);
        $this->createEmployee([
            'name' => 'Rina Kartika',
            'department' => 'HRGA',
            'bank_name' => 'BCA',
            'account_number' => '5220804200',
            'account_holder_name' => 'RINA KARTIKA',
        ]);

        $this->assertFalse(Route::has('ga.claims.index'));
        $this->assertFalse(Route::has('ga.claims.create'));
        $this->assertFalse(Route::has('ga.claims.store'));
        $this->assertFalse(Route::has('ga.claims.show'));
        $this->assertFalse(Route::has('ga.claims.basic-verify'));
        $this->assertFalse(Route::has('ga.claims.request-revision'));
        $this->assertFalse(Route::has('ga.drp-draft'));

        $this->actingAs($ga)->get('/ga/claims')->assertNotFound();
        $this->actingAs($ga)->get('/ga/claims/create')->assertNotFound();
        $this->actingAs($ga)->get('/ga/drp-draft')->assertNotFound();

        $dashboard = $this->actingAs($ga)->get(route('ga.dashboard'))->assertOk();
        $dashboard->assertSee('Rina Kartika');
        $dashboard->assertSee('5220804200');
        $dashboard->assertDontSee('/ga/claims');
        $dashboard->assertDontSee('/ga/drp-draft');
    }
}
