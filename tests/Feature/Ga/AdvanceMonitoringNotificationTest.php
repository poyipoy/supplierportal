<?php

namespace Tests\Feature\Ga;

use App\Models\GaClaim;
use App\Models\SlaEscalationLog;
use App\Models\User;
use App\Services\Ga\GaAdvanceSettlementService;
use App\Services\Payment\PaymentBatchService;
use App\Services\Payment\PaymentExecutionService;
use App\Services\Procurement\SlaWatchdogService;
use App\Services\UserPreferenceService;
use App\Support\BusinessTime;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Tests\Support\GaAdvanceFixtures;
use Tests\TestCase;

/** Advance monitoring notices: disbursement (DRP paid) and the one-time overdue settlement reminder. */
class AdvanceMonitoringNotificationTest extends TestCase
{
    use GaAdvanceFixtures;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('private');
        $this->bootAdvanceFixtures();
    }

    private function noticeCount(User $user, string $event): int
    {
        return $user->notifications()->get()->filter(fn ($notification) => ($notification->data['event'] ?? null) === $event)->count();
    }

    public function test_disbursement_notifies_the_advance_holder_once(): void
    {
        [$user] = $this->advanceEmployee('Citra Open');
        $advance = $this->disbursedAdvance($user, transferDate: '2026-11-28');

        $this->assertSame(1, $this->noticeCount($user, 'ga_claim.advance_disbursed'));
        $notice = $user->notifications()->get()->first(fn ($notification) => ($notification->data['event'] ?? null) === 'ga_claim.advance_disbursed');
        $this->assertStringContainsString((string) $advance->claim_number, (string) $notice->data['title']);
        $this->assertStringContainsString('28/11/2026', (string) $notice->data['message']);
        $this->assertStringContainsString('/employee/claims/', (string) $notice->data['url']);
    }

    public function test_paying_the_shortfall_claim_does_not_repeat_the_disbursed_notice(): void
    {
        [$user] = $this->advanceEmployee('Fajar Shortfall');
        $advance = $this->disbursedAdvance($user);
        $this->submitSettlement($user, $advance, '1250000.00');
        $settlement = app(GaAdvanceSettlementService::class)->verify($this->advanceFinance, $advance, true);

        $this->disburseThroughDrp($settlement->shortfallClaim);

        $this->assertSame('COMPLETED', $settlement->fresh()->status);
        $this->assertSame(1, $this->noticeCount($user, 'ga_claim.advance_disbursed'));
    }

    public function test_no_notice_when_the_payment_transaction_rolls_back(): void
    {
        [$user] = $this->advanceEmployee('Rollback Case');
        $claim = $this->approveAdvance($this->requestAdvance($user));
        $batches = app(PaymentBatchService::class);
        $batch = $batches->finalizeBatch($batches->createGaBatch($this->advanceFinance, [$claim->id]), $this->advanceFinance);

        try {
            DB::transaction(function () use ($batch): void {
                app(PaymentExecutionService::class)->markGroupPaid($batch->groups->firstOrFail(), [
                    'transfer_reference' => 'TRF-ROLLBACK',
                    'transfer_date' => '2026-11-28',
                ], $this->advanceFinance);
                throw new RuntimeException('Bank file rejected');
            });
        } catch (RuntimeException) {
        }

        $this->assertNotSame(GaClaim::STATUS_PAID, $claim->fresh()->status);
        $this->assertSame(0, $this->noticeCount($user, 'ga_claim.advance_disbursed'));
    }

    public function test_disbursed_notice_respects_the_users_preference(): void
    {
        [$user] = $this->advanceEmployee('Muted Notice');
        app(UserPreferenceService::class)->saveNotificationPreferences($user, ['ga_advance_disbursed' => false]);

        $this->disbursedAdvance($user);

        $this->assertSame(0, $this->noticeCount($user, 'ga_claim.advance_disbursed'));
    }

    public function test_overdue_reminder_is_sent_once_and_only_for_open_advances(): void
    {
        [$openUser] = $this->advanceEmployee('Kiki Open');
        $open = $this->disbursedAdvance($openUser, transferDate: '2026-11-28');
        [$submittedUser] = $this->advanceEmployee('Lina Submitted');
        $submitted = $this->disbursedAdvance($submittedUser, transferDate: '2026-11-01');
        $this->submitSettlement($submittedUser, $submitted, '1000000.00');
        $watchdog = app(SlaWatchdogService::class);

        $this->travelTo(BusinessTime::parseDate('2026-12-12')->setTime(9, 0));
        $this->assertSame(0, $watchdog->evaluateAll()['by_rule']['ga_advance_settlement_overdue']['reminder']);

        $this->travelTo(BusinessTime::parseDate('2026-12-13')->setTime(9, 0));
        $this->assertSame(1, $watchdog->evaluateAll()['by_rule']['ga_advance_settlement_overdue']['reminder']);
        $this->assertSame(0, $watchdog->evaluateAll()['by_rule']['ga_advance_settlement_overdue']['reminder'], 'The reminder is sent once.');

        $this->assertSame(1, $this->noticeCount($openUser, 'ga_claim.advance_settlement_reminder'));
        $this->assertSame(0, $this->noticeCount($submittedUser, 'ga_claim.advance_settlement_reminder'));
        $this->assertSame(1, SlaEscalationLog::where('rule_key', 'ga_advance_settlement_overdue')->where('subject_id', $open->id)->count());
    }

    public function test_overdue_reminder_can_be_switched_off(): void
    {
        [$user] = $this->advanceEmployee('Switch Off');
        $this->disbursedAdvance($user, transferDate: '2026-11-01');
        config(['sla_monitors.rules.ga_advance_settlement_overdue.enabled' => false]);

        $this->travelTo(BusinessTime::parseDate('2026-12-13')->setTime(9, 0));
        app(SlaWatchdogService::class)->evaluateAll();

        $this->assertSame(0, $this->noticeCount($user, 'ga_claim.advance_settlement_reminder'));
    }
}
