<?php

namespace Tests\Feature\Ga;

use App\Models\Department;
use App\Models\Employee;
use App\Models\FormDraft;
use App\Models\GaClaim;
use App\Models\PaymentVoucher;
use App\Models\User;
use App\Services\Ga\GaApprovalService;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\Support\NativeFileFixtures;
use Tests\TestCase;

class UpdClaimAndPdfTest extends TestCase
{
    use RefreshDatabase;

    private User $finance;

    private User $ga;

    private User $employeeUser;

    private Department $department;

    private Employee $employee;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('private');
        config(['ga_claims.ga_approval.enabled' => true]);

        $this->finance = User::factory()->create(['role' => 'finance', 'is_active' => true, 'account_status' => User::ACCOUNT_STATUS_ACTIVE]);
        $this->ga = User::factory()->create(['role' => 'ga', 'is_active' => true, 'account_status' => User::ACCOUNT_STATUS_ACTIVE]);
        $this->employeeUser = User::factory()->create(['role' => 'employee', 'is_active' => true, 'account_status' => User::ACCOUNT_STATUS_ACTIVE]);

        $this->department = Department::create(['name' => 'Sales', 'is_active' => true]);
        $this->employee = Employee::create([
            'user_id' => $this->employeeUser->id,
            'name' => 'SONY STIAWAN',
            'npk' => '5391',
            'department' => 'Sales',
            'department_id' => $this->department->id,
            'bank_name' => 'BANK BCA',
            'account_number' => '5270884410',
            'account_holder_name' => 'SONY STIAWAN',
            'is_active' => true,
        ]);
    }

    /**
     * Sample dataset matching Image 2 (Rp 1,485,530 total).
     *
     * @return list<array<string, string>>
     */
    private function image2Items(): array
    {
        return [
            ['item_date' => '2026-11-24', 'claim_description' => 'BENSIN', 'destination' => 'SPNBU LIPPO MAJAPAHIT', 'eligibility_code' => 'E', 'km_over_60' => '', 'amount' => '400010.00'],
            ['item_date' => '2026-11-25', 'claim_description' => 'TOL KARAWANG TIMUR 2', 'destination' => '', 'eligibility_code' => 'E', 'km_over_60' => '', 'amount' => '27000.00'],
            ['item_date' => '2026-11-26', 'claim_description' => 'TOL KALIHURIP UTAMA 1', 'destination' => '', 'eligibility_code' => 'E', 'km_over_60' => '', 'amount' => '27000.00'],
            ['item_date' => '2026-11-26', 'claim_description' => 'TOL BUAH BATU', 'destination' => '', 'eligibility_code' => 'E', 'km_over_60' => '', 'amount' => '51500.00'],
            ['item_date' => '2026-11-26', 'claim_description' => 'BENSIN', 'destination' => '', 'eligibility_code' => 'E', 'km_over_60' => '', 'amount' => '400010.00'],
            ['item_date' => '2026-11-26', 'claim_description' => 'TOL KALIHURIP UTAMA 2', 'destination' => 'SPBU KM 88', 'eligibility_code' => 'E', 'km_over_60' => '', 'amount' => '78500.00'],
            ['item_date' => '2026-12-01', 'claim_description' => 'BENSIN', 'destination' => 'SPNBU LIPPO MAJAPAHIT', 'eligibility_code' => 'E', 'km_over_60' => '', 'amount' => '400010.00'],
            ['item_date' => '2026-12-02', 'claim_description' => 'TOL KARAWANG BARAT 2', 'destination' => '', 'eligibility_code' => 'E', 'km_over_60' => '', 'amount' => '16500.00'],
            ['item_date' => '2026-12-02', 'claim_description' => 'TOL KARAWANG BARAT 2', 'destination' => '', 'eligibility_code' => 'E', 'km_over_60' => '', 'amount' => '16500.00'],
            ['item_date' => '2026-12-03', 'claim_description' => 'TOL KALIHURIP UTAMA 1', 'destination' => '', 'eligibility_code' => 'E', 'km_over_60' => '', 'amount' => '27000.00'],
            ['item_date' => '2026-12-03', 'claim_description' => 'TOL SADANG', 'destination' => '', 'eligibility_code' => 'E', 'km_over_60' => '', 'amount' => '8000.00'],
            ['item_date' => '2026-12-03', 'claim_description' => 'TOL KALIHURIP 2', 'destination' => '', 'eligibility_code' => 'E', 'km_over_60' => '', 'amount' => '27000.00'],
            ['item_date' => '2026-12-03', 'claim_description' => 'TOL TELAGA ASIH', 'destination' => '', 'eligibility_code' => 'E', 'km_over_60' => '', 'amount' => '6500.00'],
        ];
    }

    public function test_employee_master_supports_optional_npk_on_create_and_update(): void
    {
        $this->actingAs($this->ga)
            ->post(route('ga.employees.store'), [
                'name' => 'Rudi Hartono',
                'npk' => '8821',
                'department_id' => $this->department->hash,
                'bank_name' => 'BANK BCA',
                'account_number' => '5270999111',
                'account_holder_name' => 'Rudi Hartono',
                'account_mode' => 'none',
            ])
            ->assertRedirect();

        $created = Employee::where('name', 'Rudi Hartono')->firstOrFail();
        $this->assertSame('8821', $created->npk);

        $this->actingAs($this->ga)
            ->put(route('ga.employees.update', $created), [
                'name' => 'Rudi Hartono',
                'npk' => '8822',
                'department_id' => $this->department->hash,
                'is_active' => '1',
                'account_mode' => 'keep',
            ])
            ->assertRedirect();

        $this->assertSame('8822', $created->fresh()->npk);
    }

    public function test_self_service_upd_claim_computes_server_total_issues_pending_voucher_and_renders_landscape_pdf(): void
    {
        $this->actingAs($this->employeeUser)
            ->postJson(route('employee.claims.store'), [
                'claim_type' => GaClaim::TYPE_UPD_EMPLOYEE,
                'company_branch' => 'deltamas',
                'upd_period' => '2026-12',
                'upd_npk' => '5391',
                'amount' => '1.00', // Tampered; server must recompute 1485530.00 from upd_items.
                'upd_items' => $this->image2Items(),
                'supporting' => [NativeFileFixtures::upload('struk-tol.pdf', 20)],
            ])
            ->assertOk();

        $claim = GaClaim::with(['updItems', 'paymentVoucher'])->sole();
        $this->assertSame(GaClaim::TYPE_UPD_EMPLOYEE, $claim->claim_type);
        $this->assertSame(GaClaim::STATUS_PENDING_GA, $claim->status);
        $this->assertSame('1485530.00', (string) $claim->amount);
        $this->assertSame('2026-12', $claim->upd_period);
        $this->assertSame('5391', $claim->upd_npk);
        $this->assertCount(13, $claim->updItems);
        $this->assertNotNull($claim->paymentVoucher);
        $this->assertTrue($claim->paymentVoucher->isPendingApproval());
        $this->assertSame('1485530.00', (string) $claim->paymentVoucher->net_amount);

        // Default print route returns PDF; HTML view matches Image 2 layout and omits pending approval box.
        $this->actingAs($this->employeeUser)
            ->get(route('employee.claims.voucher.print', $claim))
            ->assertOk()
            ->assertHeader('Content-Type', 'application/pdf');

        $updHtml = view('pdf.upd-claim-voucher', ['voucher' => $claim->paymentVoucher, 'branch' => 'deltamas'])->render();
        $this->assertStringContainsString('PERJALANAN DINAS DALAM / LUAR KOTA', $updHtml);
        $this->assertStringContainsString('PT. ASTRA DAIDO STEEL INDONESIA', $updHtml);
        $this->assertStringContainsString('PERIODE', $updHtml);
        $this->assertStringContainsString('Dec-26', $updHtml);
        $this->assertStringContainsString('(bln&amp;th)', $updHtml);
        $this->assertStringContainsString('URAIAN', $updHtml);
        $this->assertStringContainsString('CLAIM', $updHtml);
        $this->assertStringContainsString('TUJUAN', $updHtml);
        $this->assertStringContainsString('E/NE', $updHtml);
        $this->assertStringContainsString('JML CLAIM', $updHtml);
        $this->assertStringContainsString('PERSETUJUAN', $updHtml);
        $this->assertStringContainsString('ATASAN', $updHtml);
        $this->assertStringContainsString('HRGA', $updHtml);
        $this->assertStringContainsString('DIREKSI', $updHtml);
        $this->assertStringContainsString('KETERANGAN', $updHtml);
        $this->assertStringContainsString('POLICY', $updHtml);
        $this->assertStringContainsString('TOTAL &nbsp;=', $updHtml);
        $this->assertStringContainsString('1,485,530', $updHtml);
        $this->assertStringContainsString('Cikarang,', $updHtml);
        $this->assertStringContainsString('SONY STIAWAN', $updHtml);
        $this->assertStringContainsString('5391', $updHtml);
        $this->assertStringNotContainsString('PENDING DEPARTMENT HEAD APPROVAL', $updHtml);
        $this->assertStringNotContainsString('PENDING GA APPROVAL', $updHtml);
        $this->assertStringNotContainsString('edited by GA', $updHtml);

        // Tangerang branch header switches footer city to Tangerang.
        $tangerangHtml = view('pdf.upd-claim-voucher', ['voucher' => $claim->paymentVoucher, 'branch' => 'tangerang'])->render();
        $this->assertStringContainsString('Tangerang,', $tangerangHtml);

        // DomPDF renders A4 Landscape (width > height).
        $pdf = Pdf::loadView('pdf.upd-claim-voucher', ['voucher' => $claim->paymentVoucher, 'branch' => 'deltamas'])
            ->setPaper('a4', 'landscape');
        $pdf->render();
        $canvas = $pdf->getDomPDF()->getCanvas();
        $this->assertGreaterThan($canvas->get_height(), $canvas->get_width());

        // ?format=standard fallback also renders cleanly without pending notice box.
        $this->actingAs($this->employeeUser)
            ->get(route('employee.claims.voucher.print', ['claim' => $claim, 'format' => 'standard']))
            ->assertOk()
            ->assertHeader('Content-Type', 'application/pdf');
    }

    public function test_upd_sales_from_payment_voucher_and_draft_round_trip(): void
    {
        // Save UPD draft
        $this->actingAs($this->employeeUser)
            ->postJson(route('employee.claims.store'), [
                'intent' => 'draft',
                'claim_type' => GaClaim::TYPE_UPD_SALES,
                'upd_period' => '2026-12',
                'upd_npk' => '5391',
                'upd_items' => [
                    [
                        'item_date' => '2026-12-02',
                        'claim_description' => 'BENSIN',
                        'destination' => 'SPBU KM 88',
                        'eligibility_code' => 'E',
                        'km_over_60' => '75 km',
                        'amount' => '350000.00',
                    ],
                ],
                'supporting' => [NativeFileFixtures::upload('struk-bensin.pdf', 20)],
            ])
            ->assertOk();

        $draft = FormDraft::sole();
        $this->assertSame('2026-12', $draft->payload['upd_period']);
        $this->assertCount(1, $draft->payload['upd_items']);

        // Submit UPD Sales from Finance Payment Voucher form
        $this->actingAs($this->finance)
            ->postJson(route('finance.payment-vouchers.store'), [
                'payee_type' => PaymentVoucher::PAYEE_EMPLOYEE,
                'payee_employee_id' => $this->employee->id,
                'claim_type' => GaClaim::TYPE_UPD_SALES,
                'voucher_date' => '2026-12-03',
                'dpp_amount' => '999999.00', // Tampered; server sums upd_items
                'upd_period' => '2026-12',
                'upd_npk' => '5391',
                'upd_items' => [
                    [
                        'item_date' => '2026-12-02',
                        'claim_description' => 'BENSIN',
                        'destination' => 'SPBU KM 88',
                        'eligibility_code' => 'NE',
                        'km_over_60' => '75 km',
                        'amount' => '350000.00',
                    ],
                ],
                'supporting' => [NativeFileFixtures::upload('nota.pdf', 20)],
            ])
            ->assertOk();

        $claim = GaClaim::with('updItems', 'paymentVoucher')->sole();
        $this->assertSame(GaClaim::TYPE_UPD_SALES, $claim->claim_type);
        $this->assertSame('350000.00', (string) $claim->amount);
        $this->assertSame('NE', $claim->updItems->sole()->eligibility_code);
        $this->assertSame('75 km', $claim->updItems->sole()->km_over_60);

        app(GaApprovalService::class)->approve($claim, $this->ga);
        $this->assertSame(GaClaim::STATUS_READY_TO_PAY, $claim->fresh()->status);
        $this->assertTrue($claim->paymentVoucher->fresh()->isFinal());
    }

    public function test_upd_validation_rejects_missing_items_and_non_upd_rejects_upd_pdf_format(): void
    {
        $this->actingAs($this->employeeUser)
            ->postJson(route('employee.claims.store'), [
                'claim_type' => GaClaim::TYPE_UPD_EMPLOYEE,
                'upd_period' => '2026-12',
                'upd_items' => [],
                'supporting' => [NativeFileFixtures::upload('nota.pdf', 20)],
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['upd_items']);

        // Non-UPD claim with voucher cannot request ?format=upd
        $this->actingAs($this->finance)
            ->postJson(route('finance.payment-vouchers.store'), [
                'payee_type' => PaymentVoucher::PAYEE_EMPLOYEE,
                'payee_employee_id' => $this->employee->id,
                'claim_type' => GaClaim::TYPE_BUSINESS_TRAVEL,
                'voucher_date' => '2026-12-03',
                'dpp_amount' => '500000.00',
                'description' => 'Dinas luar kota',
                'supporting' => [NativeFileFixtures::upload('tiket.pdf', 20)],
            ])
            ->assertOk();

        $travel = GaClaim::sole();
        $this->actingAs($this->finance)
            ->get(route('finance.ga-claims.voucher.print', ['claim' => $travel, 'format' => 'upd']))
            ->assertStatus(422);
    }
}
