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
        config(['ui.flush_layout.enabled' => true]);
        $detailUrl = route('finance.ga-claims.show', $this->claim);
        $indexUrl = route('finance.payment-vouchers.index', ['tab' => 'claims']);
        $receiptUrl = route('ga.claims.receipt', $this->claim);

        $detailResponse = $this->actingAs($this->finance)
            ->get($detailUrl);

        $detailResponse->assertOk();
        $detailResponse->assertSee($receiptUrl);

        $receiptResponse = $this->get($receiptUrl);
        $receiptResponse->assertOk()
            ->assertSee('data-record-variant="single"', false)
            ->assertSee('data-record-toolbar', false)
            ->assertSee('class="ui-record-line-context"', false)
            ->assertSee('href="'.$detailUrl.'" role="menuitem"', false)
            ->assertSee('href="'.$indexUrl.'" role="menuitem"', false)
            ->assertSee('class="ui-receipt-qr__frame"', false)
            ->assertSee('class="ui-receipt-qr__img" width="160" height="160"', false);

        config(['ui.flush_layout.enabled' => false]);
        $this->get($receiptUrl)->assertOk()
            ->assertSee('data-surface="card"', false)
            ->assertSee('<nav aria-label="'.__('common.navigation.breadcrumb').'"', false)
            ->assertSee('href="'.$detailUrl.'"', false)
            ->assertSee('href="'.$indexUrl.'"', false)
            ->assertDontSee('id="ga-receipt-menu-references"', false);
    }

    public function test_claim_receipt_renders_standalone_without_qr_or_navigation_view_data(): void
    {
        $this->actingAs($this->finance);
        $this->claim->setRelation('receipt', null);

        $html = view('ga.claims.receipt', ['claim' => $this->claim])->render();

        $this->assertStringContainsString('href="'.route('finance.ga-claims.show', $this->claim).'"', $html);
        $this->assertStringContainsString('href="'.route('finance.payment-vouchers.index', ['tab' => 'claims']).'"', $html);
        $this->assertStringNotContainsString('ui-receipt-qr__frame', $html);
        $this->assertSame(1, preg_match('/<dl\b[^>]*>.*?<\/dl>/s', $html, $firstList));
        $this->assertSame(8, preg_match_all('/<dt\b/', $firstList[0]));
        $this->assertStringContainsString('20 Sep 2026', $firstList[0]);
        $this->assertStringContainsString('Rp 500.000', $firstList[0]);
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
