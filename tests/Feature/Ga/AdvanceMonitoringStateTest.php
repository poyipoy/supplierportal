<?php

namespace Tests\Feature\Ga;

use App\Models\GaClaim;
use App\Services\Ga\GaAdvanceSettlementService;
use App\Services\Ga\GaClaimCancellationService;
use App\Services\Payment\PaymentBatchService;
use App\Support\BusinessTime;
use App\Support\StatusHelper;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\Support\GaAdvanceFixtures;
use Tests\Support\GaNominativeFixtures;
use Tests\TestCase;

/**
 * One definition of the Advance Payment state (PHP) and its SQL twin, plus the disbursement
 * date and the display-only settlement alert used by the Finance monitoring page.
 */
class AdvanceMonitoringStateTest extends TestCase
{
    use GaAdvanceFixtures;
    use GaNominativeFixtures;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('private');
        $this->bootAdvanceFixtures();
    }

    /**
     * @return array<string, list<int>> state => advance claim ids
     */
    private function seedEveryState(): array
    {
        $settlements = app(GaAdvanceSettlementService::class);

        [$pendingUser] = $this->advanceEmployee('Ani Pending');
        $pending = $this->requestAdvance($pendingUser);

        [$approvedUser] = $this->advanceEmployee('Budi Approved');
        $approved = $this->approveAdvance($this->requestAdvance($approvedUser));

        [$openUser] = $this->advanceEmployee('Citra Open');
        $open = $this->disbursedAdvance($openUser);

        [$revisionUser] = $this->advanceEmployee('Dedi Revision');
        $revision = $this->disbursedAdvance($revisionUser);
        $this->submitSettlement($revisionUser, $revision, '1000000.00');
        $settlements->verify($this->advanceFinance, $revision, false, 'Nota kurang jelas');

        [$submittedUser] = $this->advanceEmployee('Eka Submitted');
        $submitted = $this->disbursedAdvance($submittedUser);
        $this->submitSettlement($submittedUser, $submitted, '750000');

        [$shortfallUser] = $this->advanceEmployee('Fajar Shortfall');
        $shortfall = $this->disbursedAdvance($shortfallUser);
        $this->submitSettlement($shortfallUser, $shortfall, '1250000.00');
        $settlements->verify($this->advanceFinance, $shortfall, true);

        [$settledUser] = $this->advanceEmployee('Gita Settled');
        $settled = $this->disbursedAdvance($settledUser);
        $this->submitSettlement($settledUser, $settled, '1000000.00');
        $settlements->verify($this->advanceFinance, $settled, true);

        [$cancelledUser] = $this->advanceEmployee('Hana Cancelled');
        $cancelled = $this->approveAdvance($this->requestAdvance($cancelledUser));
        app(GaClaimCancellationService::class)->cancel($cancelled, $this->advanceFinance, 'Kegiatan dibatalkan');

        // Entertainment settlements wait for GA approval before Finance (4 Dec 2026).
        [$gaUser] = $this->advanceEmployee('Indra Awaiting GA');
        $awaitingGa = $this->disbursedAdvance($gaUser, GaClaim::ADVANCE_ENTERTAINMENT);
        config(['ga_claims.ga_approval.enabled' => true]);
        $this->submitSettlement($gaUser, $awaitingGa, '1000000.00', $this->nominativePayload());
        config(['ga_claims.ga_approval.enabled' => false]);

        return [
            GaClaim::ADVANCE_STATE_AWAITING_DEPT_HEAD => [$pending->id],
            GaClaim::ADVANCE_STATE_AWAITING_GA => [$awaitingGa->id],
            GaClaim::ADVANCE_STATE_AWAITING_DISBURSEMENT => [$approved->id],
            GaClaim::ADVANCE_STATE_OPEN => [$open->id, $revision->id],
            GaClaim::ADVANCE_STATE_AWAITING_FINANCE => [$submitted->id],
            GaClaim::ADVANCE_STATE_AWAITING_SHORTFALL_PAYMENT => [$shortfall->id],
            GaClaim::ADVANCE_STATE_SETTLED => [$settled->id],
            GaClaim::ADVANCE_STATE_CANCELLED => [$cancelled->id],
        ];
    }

    public function test_php_state_and_sql_scope_agree_for_every_state(): void
    {
        $expected = $this->seedEveryState();
        $this->assertEqualsCanonicalizing(GaClaim::ADVANCE_STATES, array_keys($expected));

        foreach ($expected as $state => $ids) {
            sort($ids);
            $this->assertSame($ids, GaClaim::query()->whereAdvanceState($state)->orderBy('id')->pluck('id')->all(), "SQL scope mismatch for [{$state}].");
            foreach ($ids as $id) {
                $this->assertSame($state, GaClaim::findOrFail($id)->advanceState(), "PHP state mismatch for claim {$id}.");
            }
        }

        // The shortfall reimbursement belongs to its advance; it is never a row of its own.
        $shortfallClaim = GaClaim::whereNotNull('advance_claim_id')->sole();
        $this->assertNull($shortfallClaim->advanceState());
        $this->assertFalse(GaClaim::query()->advanceRequests()->whereKey($shortfallClaim->id)->exists());
        $this->assertSame(array_sum(array_map('count', $expected)), GaClaim::query()->advanceRequests()->count());
    }

    public function test_every_state_has_a_translated_label_and_a_tone(): void
    {
        foreach (['en', 'id'] as $locale) {
            app()->setLocale($locale);
            foreach (GaClaim::ADVANCE_STATES as $state) {
                $this->assertNotSame('ga.advance.state.'.$state, __('ga.advance.state.'.$state), "Missing {$locale} label for [{$state}].");
                $this->assertSame(__('ga.advance.state.'.$state), StatusHelper::gaAdvanceStateLabel($state));
                $this->assertContains(StatusHelper::gaAdvanceStateTone($state), ['neutral', 'info', 'success', 'warning', 'error']);
            }
        }
    }

    public function test_disbursement_date_is_the_transfer_date_of_the_paid_drp_group(): void
    {
        [$user] = $this->advanceEmployee('Indra Batch');
        $claim = $this->approveAdvance($this->requestAdvance($user));

        // A draft batch cancelled before payment must not count.
        $batches = app(PaymentBatchService::class);
        $batches->cancelBatch($batches->createGaBatch($this->advanceFinance, [$claim->id]), $this->advanceFinance, 'Salah susun batch');
        $this->disburseThroughDrp($claim->fresh(), '2026-11-27');

        $this->assertSame('2026-11-27', $claim->fresh()->disbursedOn()?->toDateString());
        $this->assertSame('2026-11-27', GaClaim::query()->withDisbursedOn()->findOrFail($claim->id)->disbursedOn()?->toDateString());
        $this->assertSame([$claim->id], GaClaim::query()->whereDisbursedOn('=', '2026-11-27')->pluck('id')->all());
    }

    public function test_disbursement_date_falls_back_to_the_business_date_of_paid_at(): void
    {
        [$user] = $this->advanceEmployee('Joko Legacy');
        $claim = $this->approveAdvance($this->requestAdvance($user));
        // 18:30 UTC on 27 Nov is 01:30 WIB on 28 Nov.
        $claim->forceFill(['status' => GaClaim::STATUS_PAID, 'paid_at' => '2026-11-27 18:30:00'])->save();

        $this->assertSame('2026-11-28', $claim->fresh()->disbursedOn()?->toDateString());
        $this->assertSame('2026-11-28', GaClaim::query()->withDisbursedOn()->findOrFail($claim->id)->disbursedOn()?->toDateString());
    }

    public function test_undisbursed_advance_has_no_disbursement_date_or_age(): void
    {
        [$user] = $this->advanceEmployee('Kurnia Waiting');
        $claim = $this->approveAdvance($this->requestAdvance($user));

        $this->assertNull($claim->disbursedOn());
        $this->assertNull($claim->daysSinceDisbursement());
        $this->assertFalse($claim->isAdvanceSettlementOverdue());
    }

    public function test_open_advance_is_overdue_only_after_the_configured_number_of_days(): void
    {
        [$openUser] = $this->advanceEmployee('Kiki Open');
        $open = $this->disbursedAdvance($openUser, transferDate: '2026-11-28');
        [$submittedUser] = $this->advanceEmployee('Lina Submitted');
        $submitted = $this->disbursedAdvance($submittedUser, transferDate: '2026-11-01');
        $this->submitSettlement($submittedUser, $submitted, '1000000.00');

        $this->travelTo(BusinessTime::parseDate('2026-12-12')->setTime(9, 0));
        $this->assertSame(14, $open->fresh()->daysSinceDisbursement());
        $this->assertFalse($open->fresh()->isAdvanceSettlementOverdue());
        $this->assertSame([], GaClaim::query()->whereAdvanceSettlementOverdue()->pluck('id')->all());

        $this->travelTo(BusinessTime::parseDate('2026-12-13')->setTime(9, 0));
        $this->assertSame(15, $open->fresh()->daysSinceDisbursement());
        $this->assertTrue($open->fresh()->isAdvanceSettlementOverdue());
        $this->assertSame([$open->id], GaClaim::query()->whereAdvanceSettlementOverdue()->pluck('id')->all());
        $this->assertFalse($submitted->fresh()->isAdvanceSettlementOverdue(), 'A settlement awaiting Finance is not the employee being late.');

        config(['ga_claims.advance_settlement_alert_days' => 30]);
        $this->assertFalse($open->fresh()->isAdvanceSettlementOverdue());
        $this->assertSame([], GaClaim::query()->whereAdvanceSettlementOverdue()->pluck('id')->all());
    }
}
