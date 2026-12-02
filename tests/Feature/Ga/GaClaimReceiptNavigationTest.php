<?php

namespace Tests\Feature\Ga;

use App\Models\Employee;
use App\Models\GaClaim;
use App\Models\User;
use App\Services\Ga\GaClaimService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\Support\NativeFileFixtures;
use Tests\TestCase;

class GaClaimReceiptNavigationTest extends TestCase
{
    use RefreshDatabase;

    private User $ga;

    private User $finance;

    private User $supplier;

    private GaClaim $claim;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('private');

        $this->ga = User::factory()->create(['role' => 'ga', 'is_active' => true]);
        $this->finance = User::factory()->create(['role' => 'finance', 'is_active' => true]);
        $this->supplier = User::factory()->create(['role' => 'supplier', 'is_active' => true]);

        $employee = Employee::create([
            'name' => 'Budi Karyawan',
            'department' => 'Operations',
            'bank_name' => 'BCA',
            'account_number' => '1234567890',
            'account_holder_name' => 'Budi Karyawan',
            'is_active' => true,
        ]);

        $service = app(GaClaimService::class);
        $this->claim = $service->submitClaim(
            $this->finance,
            [
                'employee_id' => $employee->id,
                'claim_type' => GaClaim::TYPE_REIMBURSE_CLAIM,
                'claim_date' => '2026-09-20',
                'amount' => 500000,
                'description' => 'Operasional Test',
            ],
            [
                'supporting' => NativeFileFixtures::upload('note.pdf', 100),
            ],
            directToDrp: true
        );
    }

    public function test_finance_can_open_claim_receipt_without_403_and_return_to_detail(): void
    {
        $detailResponse = $this->actingAs($this->finance)
            ->get(route('finance.ga-claims.show', $this->claim));

        $detailResponse->assertOk();
        $detailResponse->assertSee(route('ga.claims.receipt', $this->claim));

        $receiptResponse = $this->actingAs($this->finance)
            ->get(route('ga.claims.receipt', $this->claim));

        $receiptResponse->assertOk();
        $receiptResponse->assertSee(route('finance.ga-claims.show', $this->claim));
    }

    public function test_ga_and_supplier_cannot_access_claim_receipt_after_ga_claim_removal(): void
    {
        $this->actingAs($this->ga)
            ->get(route('ga.claims.receipt', $this->claim))
            ->assertForbidden();

        $this->actingAs($this->supplier)
            ->get(route('ga.claims.receipt', $this->claim))
            ->assertForbidden();
    }
}
