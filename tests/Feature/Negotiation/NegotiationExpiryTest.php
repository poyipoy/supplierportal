<?php

namespace Tests\Feature\Negotiation;

use App\Enums\NegotiationStatus;
use App\Enums\NegotiationTurn;
use App\Models\NegotiationThread;
use App\Models\PurchaseRequisition;
use App\Models\SlaEscalationLog;
use App\Models\User;
use App\Services\Negotiation\NegotiationExpiryService;
use App\Services\Procurement\SlaWatchdogService;
use App\Support\BusinessTime;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Tests\Feature\Procurement\ProcurementFixtures;
use Tests\TestCase;

class NegotiationExpiryTest extends TestCase
{
    use OpensNegotiationThreads;
    use ProcurementFixtures;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['negotiation.workspace_enabled' => true]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_the_deadline_day_is_still_valid_and_expiry_starts_at_wib_midnight(): void
    {
        ['thread' => $thread, 'conversation' => $conversation] = $this->openThread();
        $deadline = '2026-12-20';
        NegotiationThread::whereKey($thread->id)->update(['validity_until' => $deadline]);

        foreach (['2026-12-19 12:00', '2026-12-20 23:59:59'] as $wib) {
            $this->travelToWib($wib);
            $this->assertSame(NegotiationStatus::SUBMITTED, $thread->fresh()->effectiveStatus(), $wib);
            $this->assertSame(0, $this->expireDue());
        }

        $this->travelToWib('2026-12-21 00:00:00');
        $this->assertSame(NegotiationStatus::EXPIRED, $thread->fresh()->effectiveStatus());
        $this->assertSame(1, $this->expireDue());
        $this->assertSame(0, $this->expireDue(), 'A second run changes nothing.');

        $fresh = $thread->fresh();
        $this->assertSame(NegotiationStatus::EXPIRED, $fresh->status);
        $this->assertSame(NegotiationTurn::BUYER, $fresh->turn);
        $audit = $fresh->auditEvents()->where('event', 'offer_expired')->sole();
        $this->assertSame(['SYSTEM', null], [$audit->actor_side, $audit->actor_id]);
        $this->assertSame($deadline, $audit->payload['deadline']);
        $message = $conversation->messages()->where('type', 'system')->sole();
        $this->assertSame((int) $conversation->purchasing_user_id, (int) $message->sender_id);
        $this->assertSame($message->id, $audit->payload['message_id']);
    }

    public function test_the_command_persists_expiry_and_is_idempotent(): void
    {
        ['thread' => $thread] = $this->openThread();
        NegotiationThread::whereKey($thread->id)->update(['validity_until' => BusinessTime::today()->subDay()->toDateString()]);

        $this->artisan('negotiations:expire-due')->assertSuccessful();
        $this->artisan('negotiations:expire-due')->assertSuccessful();

        $this->assertSame(NegotiationStatus::EXPIRED, $thread->fresh()->status);
        $this->assertSame(1, $thread->auditEvents()->where('event', 'offer_expired')->count());
    }

    public function test_accept_is_refused_before_the_command_runs(): void
    {
        ['thread' => $thread, 'quotation' => $quotation] = $this->openThread();
        NegotiationThread::whereKey($thread->id)->update(['validity_until' => BusinessTime::today()->subDay()->toDateString()]);
        $quotation->forceFill(['validity_period' => BusinessTime::today()->subDay()->toDateString()])->save();

        $this->actingAs($this->purchasing)->withHeader('Idempotency-Key', (string) Str::uuid())
            ->postJson(route('negotiations.decisions.store', $thread), ['decision' => 'accept', 'expected_offer_version' => 1])
            ->assertUnprocessable();
        $this->assertSame(NegotiationStatus::SUBMITTED, $thread->fresh()->status);
        $this->assertSame(0, $thread->auditEvents()->where('event', 'deal_agreed')->count());
    }

    public function test_an_unanswered_counter_expires_and_keeps_the_suppliers_turn(): void
    {
        ['thread' => $thread] = $this->openThread();
        NegotiationThread::whereKey($thread->id)->update([
            'status' => 'COUNTERED', 'turn' => 'SUPPLIER',
            'response_due_date' => BusinessTime::today()->subDay()->toDateString(),
        ]);

        $this->assertSame(1, $this->expireDue());

        $fresh = $thread->fresh();
        $this->assertSame([NegotiationStatus::EXPIRED, NegotiationTurn::SUPPLIER], [$fresh->status, $fresh->turn]);
    }

    public function test_the_locked_recheck_skips_a_thread_the_supplier_renewed_meanwhile(): void
    {
        ['thread' => $thread] = $this->openThread();
        NegotiationThread::whereKey($thread->id)->update(['validity_until' => BusinessTime::today()->addDays(10)->toDateString()]);

        $this->assertFalse(app(NegotiationExpiryService::class)->expireThread($thread->id));
        $this->assertSame(NegotiationStatus::SUBMITTED, $thread->fresh()->status);
        $this->assertSame(0, $thread->auditEvents()->where('event', 'offer_expired')->count());
    }

    public function test_turn_reminders_go_once_per_stage_to_the_turn_holder_and_escalate_to_the_buyer_owner(): void
    {
        ['thread' => $thread] = $this->openThread();
        $watchdog = app(SlaWatchdogService::class);
        NegotiationThread::whereKey($thread->id)->update(['turn_started_at' => now()->subHours(25)]);

        $this->assertSame(1, $watchdog->evaluateAll()['by_rule']['negotiation_turn_overdue']['reminder']);
        $this->assertSame(0, $watchdog->evaluateAll()['by_rule']['negotiation_turn_overdue']['reminder'], 'Sent once.');
        $this->assertSame(1, $this->noticeCount($this->purchasing, 'sla.negotiation_turn_overdue.reminder'));
        $this->assertSame(0, $this->noticeCount($this->supplier, 'sla.negotiation_turn_overdue.reminder'));

        Carbon::setTestNow(now()->addHours(24));
        $result = $watchdog->evaluateAll()['by_rule']['negotiation_turn_overdue'];
        $this->assertSame(['reminder' => 0, 'escalation' => 1], $result);
        $this->assertSame(1, $this->noticeCount($this->purchasing, 'sla.negotiation_turn_overdue.escalation'));

        // A new supplier turn starts a new stage set.
        NegotiationThread::whereKey($thread->id)->update(['status' => 'COUNTERED', 'turn' => 'SUPPLIER', 'turn_started_at' => now()->subHours(30),
            'response_due_date' => BusinessTime::today()->addDays(2)->toDateString()]);
        $this->assertSame(1, $watchdog->evaluateAll()['by_rule']['negotiation_turn_overdue']['reminder']);
        $this->assertSame(1, $this->noticeCount($this->supplier, 'sla.negotiation_turn_overdue.reminder'));
    }

    public function test_no_reminders_for_finished_expired_or_locked_threads(): void
    {
        $watchdog = app(SlaWatchdogService::class);
        ['thread' => $agreed] = $this->openThread();
        NegotiationThread::whereKey($agreed->id)->update(['status' => 'AGREED', 'turn' => 'NONE', 'agreed_offer_version' => 1, 'turn_started_at' => now()->subDays(5)]);

        ['thread' => $expired] = $this->openThread();
        NegotiationThread::whereKey($expired->id)->update(['validity_until' => BusinessTime::today()->subDay()->toDateString(), 'turn_started_at' => now()->subDays(5)]);

        ['thread' => $cancelled] = $this->openThread();
        NegotiationThread::whereKey($cancelled->id)->update(['turn_started_at' => now()->subDays(5)]);
        PurchaseRequisition::whereKey($cancelled->pr_id)->update(['status' => 'cancelled']);

        $result = $watchdog->evaluateAll()['by_rule']['negotiation_turn_overdue'];
        $this->assertSame(['reminder' => 0, 'escalation' => 0], $result);
        $this->assertSame(0, SlaEscalationLog::where('rule_key', 'negotiation_turn_overdue')->count());
    }

    private function expireDue(): int
    {
        return app(NegotiationExpiryService::class)->expireDue();
    }

    private function travelToWib(string $wib): void
    {
        Carbon::setTestNow(CarbonImmutable::parse($wib, 'Asia/Jakarta')->utc());
    }

    private function noticeCount(User $user, string $event): int
    {
        return $user->notifications()->get()->filter(fn ($notification) => ($notification->data['event'] ?? null) === $event)->count();
    }
}
