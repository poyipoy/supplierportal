<?php

namespace Tests\Feature\Ga;

use App\Models\Employee;
use App\Models\GaAdvanceSettlement;
use App\Models\GaClaim;
use App\Models\LocalFinanceAuditLog;
use App\Models\PaymentVoucher;
use App\Models\User;
use App\Services\Ga\GaClaimService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\Support\GaAdvanceFixtures;
use Tests\Support\GaNominativeFixtures;
use Tests\Support\NativeFileFixtures;
use Tests\TestCase;

class GaApprovalEditTest extends TestCase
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

    public function test_ga_edit_on_entertainment_claim_syncs_voucher_records_audit_and_prints_edited_by_ga_italic(): void
    {
        [$employeeUser] = $this->advanceEmployee('Rina Edit Ent');
        $claim = app(GaClaimService::class)->submitClaim($employeeUser, [
            'claim_type' => GaClaim::TYPE_ENTERTAINMENT_SALES,
            'claim_date' => '2026-11-20',
            'amount' => '1000000.00',
            'description' => 'Jamuan klien awal',
            ...$this->nominativePayload(),
        ], ['supporting' => [NativeFileFixtures::upload('nota.pdf', 20)]]);

        $voucher = $claim->paymentVoucher;
        $this->assertNotNull($voucher);
        $this->assertNull($claim->ga_edited_at);

        // Before edit, neither standard nor nominative PDF prints "edited by GA".
        $this->assertStringNotContainsString('edited by GA', view('pdf.entertainment-nominative-voucher', ['voucher' => $voucher])->render());
        $this->assertStringNotContainsString('edited by GA', view('pdf.manual-payment-voucher', ['voucher' => $voucher])->render());

        // No-op save with identical payload must NOT mark as edited by GA.
        $sameItems = $claim->entertainmentDetails->map(fn ($d): array => [
            'given_on' => $d->given_on->toDateString(),
            'type' => $d->entertainment_type,
            'type_note' => (string) ($d->entertainment_type_note ?? ''),
            'venue_name' => $d->venue_name,
            'venue_address' => $d->venue_address,
            'amount' => (string) $d->amount,
            'total_person' => (string) $d->total_person,
            'relations' => $d->relations->map(fn ($r): array => [
                'name' => $r->relation_name,
                'position' => $r->position,
                'company' => $r->company_name,
                'business_type' => $r->business_type,
            ])->all(),
        ])->all();

        $this->actingAs($this->ga)
            ->putJson(route('ga.approvals.update', $claim), [
                'save_action' => 'save',
                'company_branch' => $claim->resolvedCompanyBranch(),
                'description' => 'Jamuan klien awal',
                'entertainment_items' => $sameItems,
            ])
            ->assertOk();

        $this->assertNull($claim->fresh()->ga_edited_at, 'Unchanged save must not set ga_edited_at.');

        // Actual edit adjusts amount from 1,000,000 -> 850,000 and saves + approves in one step.
        $editedItems = $sameItems;
        $editedItems[0]['amount'] = '850000.00';
        $editedItems[0]['venue_name'] = 'Restoran Nusantara Koreksi';

        $this->actingAs($this->ga)
            ->putJson(route('ga.approvals.update', $claim), [
                'save_action' => 'save_and_approve',
                'company_branch' => $claim->resolvedCompanyBranch(),
                'description' => 'Jamuan klien dikoreksi GA',
                'entertainment_items' => $editedItems,
                'notes' => 'Nominal disesuaikan dengan struk',
            ])
            ->assertOk();

        $claim->refresh()->load(['paymentVoucher', 'entertainmentDetails']);
        $voucher->refresh();

        $this->assertSame(GaClaim::STATUS_READY_TO_PAY, $claim->status);
        $this->assertSame('850000.00', (string) $claim->amount);
        $this->assertSame('850000.00', (string) $voucher->dpp_amount);
        $this->assertSame('850000.00', (string) $voucher->net_amount);
        $this->assertTrue($voucher->isFinal());
        $this->assertSame($this->ga->id, (int) $claim->ga_edited_by);
        $this->assertNotNull($claim->ga_edited_at);
        $this->assertTrue($claim->statusHistories()->where('event', 'ga_edited')->exists());
        $this->assertTrue(LocalFinanceAuditLog::where('action', 'ga_claim_edited_by_ga')->where('auditable_id', $claim->id)->exists());

        // Both Nominative PDF and Standard PDF now print italic "edited by GA" above top-left of the table.
        $nomHtml = view('pdf.entertainment-nominative-voucher', ['voucher' => $voucher])->render();
        $stdHtml = view('pdf.manual-payment-voucher', ['voucher' => $voucher])->render();
        $this->assertStringContainsString('edited by GA', $nomHtml);
        $this->assertStringContainsString('ga-edited-note', $nomHtml);
        $this->assertStringContainsString('edited by GA', $stdHtml);
        $this->assertStringContainsString('ga-edited-note', $stdHtml);
    }

    public function test_ga_edit_on_upd_claim_syncs_voucher_and_prints_edited_by_ga_on_upd_landscape_pdf(): void
    {
        [$employeeUser] = $this->advanceEmployee('Sony Edit UPD');
        $claim = app(GaClaimService::class)->submitClaim($employeeUser, [
            'claim_type' => GaClaim::TYPE_UPD_EMPLOYEE,
            'upd_period' => '2026-12',
            'upd_npk' => '5391',
            'amount' => '427010.00',
            'upd_items' => [
                [
                    'item_date' => '2026-11-24',
                    'claim_description' => 'BENSIN',
                    'destination' => 'SPBU LIPPO',
                    'eligibility_code' => 'E',
                    'km_over_60' => '',
                    'amount' => '400010.00',
                ],
                [
                    'item_date' => '2026-11-25',
                    'claim_description' => 'TOL KARAWANG TIMUR 2',
                    'destination' => '',
                    'eligibility_code' => 'E',
                    'km_over_60' => '',
                    'amount' => '27000.00',
                ],
            ],
        ], ['supporting' => [NativeFileFixtures::upload('struk.pdf', 20)]]);

        $this->actingAs($this->ga)
            ->putJson(route('ga.approvals.update', $claim), [
                'save_action' => 'save',
                'company_branch' => 'deltamas',
                'upd_period' => '2026-12',
                'upd_npk' => '5391',
                'upd_items' => [
                    [
                        'item_date' => '2026-11-24',
                        'claim_description' => 'BENSIN',
                        'destination' => 'SPBU LIPPO',
                        'eligibility_code' => 'E',
                        'km_over_60' => '',
                        'amount' => '350000.00',
                    ],
                ],
            ])
            ->assertOk();

        $claim->refresh()->load(['updItems', 'paymentVoucher']);
        $this->assertSame(GaClaim::STATUS_PENDING_GA, $claim->status);
        $this->assertSame('350000.00', (string) $claim->amount);
        $this->assertSame('350000.00', (string) $claim->paymentVoucher->net_amount);
        $this->assertTrue($claim->isEditedByGa());

        $updHtml = view('pdf.upd-claim-voucher', ['voucher' => $claim->paymentVoucher])->render();
        $this->assertStringContainsString('edited by GA', $updHtml);
        $this->assertStringContainsString('ga-edited-note', $updHtml);
        $this->assertStringContainsString('350,000', $updHtml);
    }

    public function test_ga_edit_on_settlement_handles_shortfall_sync_outcome_shift_and_refund_without_proof_guard(): void
    {
        [$employeeUser, $employee] = $this->advanceEmployee('Budi Settlement Edit');
        $advance = $this->disbursedAdvance($employeeUser, GaClaim::ADVANCE_ENTERTAINMENT, '1000000.00');
        $settlement = $this->submitSettlement($employeeUser, $advance, '1250000.00', $this->nominativePayload());

        $this->assertSame(GaAdvanceSettlement::OUTCOME_SHORTFALL, $settlement->outcome);
        $initialShortfall = $settlement->shortfallClaim;
        $this->assertNotNull($initialShortfall);
        $this->assertSame('250000.00', (string) $initialShortfall->amount);
        $this->assertTrue($initialShortfall->paymentVoucher->isPendingApproval());

        $baseItem = [
            'given_on' => '2026-11-29',
            'type' => 'dinner',
            'type_note' => '',
            'venue_name' => 'Restoran Nusantara',
            'venue_address' => 'Cikarang',
            'total_person' => '2',
            'relations' => [[
                'name' => 'Pak Hendro',
                'position' => 'Manager',
                'company' => 'PT Klien',
                'business_type' => 'Manufaktur',
            ]],
        ];

        // 1. Edit shortfall realization from 1,250,000 -> 1,150,000 (still SHORTFALL, diff 150,000) -> syncs existing shortfall voucher!
        $this->actingAs($this->ga)
            ->putJson(route('ga.approvals.update', $advance), [
                'save_action' => 'save',
                'entertainment_items' => [[...$baseItem, 'amount' => '1150000.00']],
                'shortfall_bank_account_id' => $employee->activeBankAccounts()->value('id'),
                'remarks' => 'Koreksi bon restoran',
            ])
            ->assertOk();

        $settlement->refresh();
        $initialShortfall->refresh();
        $this->assertSame('1150000.00', (string) $settlement->realization_amount);
        $this->assertSame('150000.00', (string) $settlement->difference_amount);
        $this->assertSame('150000.00', (string) $initialShortfall->amount);
        $this->assertSame('150000.00', (string) $initialShortfall->paymentVoucher->fresh()->net_amount);
        $this->assertTrue($settlement->isEditedByGa());
        $this->assertTrue($initialShortfall->paymentVoucher->fresh()->isEditedByGa());

        // Shortfall voucher PDF and parent advance Nominative PDF both show italic "edited by GA".
        $this->assertStringContainsString('edited by GA', view('pdf.manual-payment-voucher', ['voucher' => $initialShortfall->paymentVoucher->fresh()])->render());
        $this->assertStringContainsString('edited by GA', view('pdf.entertainment-nominative-voucher', ['voucher' => $advance->paymentVoucher->fresh()])->render());

        // 2. Edit realization down to 800,000 (shifts SHORTFALL -> REFUND without refund proof):
        //    save_and_approve MUST be blocked (422) because refund proof is missing.
        $this->actingAs($this->ga)
            ->putJson(route('ga.approvals.update', $advance), [
                'save_action' => 'save_and_approve',
                'entertainment_items' => [[...$baseItem, 'amount' => '800000.00']],
                'remarks' => 'Realisasi lebih rendah dari uang muka',
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['save_action']);

        // 3. save_and_return saves GA's corrected 800,000, voids the old shortfall voucher, and returns settlement to NEED_REVISION!
        $this->actingAs($this->ga)
            ->putJson(route('ga.approvals.update', $advance), [
                'save_action' => 'save_and_return',
                'entertainment_items' => [[...$baseItem, 'amount' => '800000.00']],
                'remarks' => 'Realisasi dikoreksi menjadi 800.000',
                'reason' => 'Mohon upload bukti transfer pengembalian sisa Rp 200.000',
            ])
            ->assertOk();

        $settlement->refresh();
        $initialShortfall->refresh();
        $this->assertSame('NEED_REVISION', $settlement->status);
        $this->assertSame(GaAdvanceSettlement::OUTCOME_REFUND, $settlement->outcome);
        $this->assertSame('800000.00', (string) $settlement->realization_amount);
        $this->assertNull($settlement->shortfall_claim_id);
        $this->assertSame(GaClaim::STATUS_CANCELLED, $initialShortfall->status);
        $this->assertSame(PaymentVoucher::STATUS_CANCELLED, $initialShortfall->paymentVoucher->fresh()->status);
    }

    public function test_sod_blocks_ga_from_editing_own_claim_and_non_ga_gets_403(): void
    {
        $gaEmployee = Employee::create([
            'user_id' => $this->ga->id,
            'name' => 'Galih GA Self',
            'department' => $this->advanceDepartment->name,
            'department_id' => $this->advanceDepartment->id,
            'bank_name' => 'BANK BCA',
            'account_number' => '5270777888',
            'account_holder_name' => 'Galih GA Self',
            'is_active' => true,
        ]);

        $ownClaim = app(GaClaimService::class)->submitClaim($this->ga, [
            'employee_id' => $gaEmployee->id,
            'claim_type' => GaClaim::TYPE_BUSINESS_TRAVEL,
            'claim_date' => '2026-11-20',
            'amount' => '500000.00',
            'description' => 'Dinas pribadi GA',
        ], ['supporting' => [NativeFileFixtures::upload('tiket.pdf', 20)]]);

        $this->actingAs($this->ga)
            ->putJson(route('ga.approvals.update', $ownClaim), [
                'save_action' => 'save',
                'claim_date' => '2026-11-20',
                'amount' => '600000.00',
                'description' => 'Self edit attempt',
            ])
            ->assertForbidden();

        $this->actingAs($this->advanceFinance)
            ->putJson(route('ga.approvals.update', $ownClaim), [
                'save_action' => 'save',
                'claim_date' => '2026-11-20',
                'amount' => '600000.00',
            ])
            ->assertForbidden();

        // Another GA user CAN edit and approve it.
        $this->actingAs($this->otherGa)
            ->putJson(route('ga.approvals.update', $ownClaim), [
                'save_action' => 'save_and_approve',
                'claim_date' => '2026-11-20',
                'amount' => '475000.00',
                'description' => 'Disesuaikan GA lain',
            ])
            ->assertOk();

        $ownClaim->refresh();
        $this->assertSame(GaClaim::STATUS_BASIC_VERIFIED, $ownClaim->status);
        $this->assertSame('475000.00', (string) $ownClaim->amount);
        $this->assertSame($this->otherGa->id, (int) $ownClaim->ga_edited_by);
    }
}

