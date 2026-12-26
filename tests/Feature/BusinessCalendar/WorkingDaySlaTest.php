<?php

namespace Tests\Feature\BusinessCalendar;

use App\Enums\PoAcknowledgementStatus;
use App\Models\BusinessHoliday;
use App\Models\Conversation;
use App\Models\GaClaim;
use App\Models\LocalInvoice;
use App\Models\LocalPurchaseOrder;
use App\Models\Message;
use App\Models\NegotiationThread;
use App\Models\Period;
use App\Models\PurchaseOrder;
use App\Models\PurchaseRequisition;
use App\Models\SlaEscalationLog;
use App\Models\User;
use App\Services\Procurement\SlaWatchdogService;
use App\Support\ConversationPresenter;
use Carbon\CarbonImmutable;
use Database\Seeders\BusinessHolidaySeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Negotiation\OpensNegotiationThreads;
use Tests\Feature\Procurement\ProcurementFixtures;
use Tests\Support\GaAdvanceFixtures;
use Tests\TestCase;

/** SLA thresholds counted in working days, and sending held to office hours. */
class WorkingDaySlaTest extends TestCase
{
    use GaAdvanceFixtures;
    use OpensNegotiationThreads;
    use ProcurementFixtures;
    use RefreshDatabase;

    private const NEGOTIATION = 'negotiation_turn_overdue';

    private int $sequence = 0;

    protected function setUp(): void
    {
        parent::setUp();
        // Truncating suites can empty the rows the migration loaded.
        BusinessHoliday::query()->delete();
        $this->seed(BusinessHolidaySeeder::class);
        config(['business_calendar.sla_enabled' => true, 'negotiation.workspace_enabled' => true]);
    }

    /** @return array<string, array{string, int, int}> rule, reminder hours, escalation hours */
    public static function procurementRules(): array
    {
        return [
            'import PO' => ['import_po_unacknowledged', 48, 96],
            'PR bidding' => ['pr_bidding_stale', 72, 120],
            'QC waiting' => ['qc_waiting_inspection', 48, 96],
            'local invoice' => ['local_invoice_verification_pending', 72, 120],
        ];
    }

    #[DataProvider('procurementRules')]
    public function test_calendar_hours_count_from_the_stored_utc_instant(string $rule, int $reminder, int $escalation): void
    {
        config(['business_calendar.sla_enabled' => false]);
        $this->actors();
        // Thursday, so the 48 hour thresholds fall on a Saturday: no office hours with the flag off.
        $started = $this->wib('2027-04-08 10:00:00');
        $this->travelToWib($started);
        $this->subject($rule, $started);

        $this->travelToWib($started->addHours($reminder)->subSecond());
        $this->assertSame(['reminder' => 0, 'escalation' => 0], $this->run_($rule));

        $this->travelToWib($started->addHours($reminder));
        $this->assertSame(['reminder' => 1, 'escalation' => 0], $this->run_($rule));

        $this->travelToWib($started->addHours($escalation)->subSecond());
        $this->assertSame(['reminder' => 0, 'escalation' => 0], $this->run_($rule));

        $this->travelToWib($started->addHours($escalation));
        $this->assertSame(['reminder' => 0, 'escalation' => 1], $this->run_($rule));
    }

    /**
     * Started Thursday 8 April 10:00: the weekend of 10 and 11 April does not count.
     *
     * @return array<string, array{string, string, string}> rule, reminder due, escalation due
     */
    public static function weekendThresholds(): array
    {
        return [
            'import PO' => ['import_po_unacknowledged', '2027-04-12 10:00:00', '2027-04-14 10:00:00'],
            'PR bidding' => ['pr_bidding_stale', '2027-04-13 10:00:00', '2027-04-15 10:00:00'],
            'QC waiting' => ['qc_waiting_inspection', '2027-04-12 10:00:00', '2027-04-14 10:00:00'],
            'local invoice' => ['local_invoice_verification_pending', '2027-04-13 10:00:00', '2027-04-15 10:00:00'],
        ];
    }

    #[DataProvider('weekendThresholds')]
    public function test_a_weekend_does_not_count(string $rule, string $reminderDue, string $escalationDue): void
    {
        $this->assertDueAt($rule, '2027-04-08 10:00:00', $reminderDue, $escalationDue);
    }

    /**
     * Started Thursday 4 March 10:00: 6 to 15 March are closed.
     *
     * @return array<string, array{string, string, string}>
     */
    public static function eidThresholds(): array
    {
        return [
            'import PO' => ['import_po_unacknowledged', '2027-03-16 10:00:00', '2027-03-18 10:00:00'],
            'PR bidding' => ['pr_bidding_stale', '2027-03-17 10:00:00', '2027-03-19 10:00:00'],
            'QC waiting' => ['qc_waiting_inspection', '2027-03-16 10:00:00', '2027-03-18 10:00:00'],
            'local invoice' => ['local_invoice_verification_pending', '2027-03-17 10:00:00', '2027-03-19 10:00:00'],
        ];
    }

    #[DataProvider('eidThresholds')]
    public function test_the_eid_block_does_not_count(string $rule, string $reminderDue, string $escalationDue): void
    {
        $this->assertDueAt($rule, '2027-03-04 10:00:00', $reminderDue, $escalationDue);
    }

    public function test_negotiation_turns_are_counted_in_working_days(): void
    {
        $thread = $this->turnStartedAt($this->wib('2027-04-09 10:00:00'));

        $this->travelToWib($this->wib('2027-04-12 09:59:59'));
        $this->assertSame(['reminder' => 0, 'escalation' => 0], $this->run_(self::NEGOTIATION));

        $this->travelToWib($this->wib('2027-04-12 10:00:00'));
        $this->assertSame(['reminder' => 1, 'escalation' => 0], $this->run_(self::NEGOTIATION));

        $this->travelToWib($this->wib('2027-04-13 09:59:59'));
        $this->assertSame(['reminder' => 0, 'escalation' => 0], $this->run_(self::NEGOTIATION));

        $this->travelToWib($this->wib('2027-04-13 10:00:00'));
        $this->assertSame(['reminder' => 0, 'escalation' => 1], $this->run_(self::NEGOTIATION));
        $this->assertSame(2, SlaEscalationLog::where('subject_type', NegotiationThread::class)->where('subject_id', $thread->id)->count());
    }

    /** @return array<string, array{string, string}> closed moment, next run in office hours */
    public static function closedMoments(): array
    {
        return [
            'Saturday' => ['2027-04-10 10:00:00', '2027-04-12 08:00:00'],
            'holiday' => ['2027-03-10 10:00:00', '2027-03-16 08:00:00'],
            'before opening' => ['2027-04-12 07:59:00', '2027-04-12 08:00:00'],
            'at closing' => ['2027-04-09 17:00:00', '2027-04-12 08:00:00'],
        ];
    }

    #[DataProvider('closedMoments')]
    public function test_nothing_is_sent_or_claimed_outside_office_hours(string $closed, string $open): void
    {
        $this->actors();
        $started = $this->wib('2027-02-01 09:00:00');
        $this->travelToWib($started);
        $subjects = [];
        foreach (array_column(self::procurementRules(), 0) as $rule) {
            $subjects[$rule] = $this->subject($rule, $started);
        }
        $thread = $this->turnStartedAt($started);
        $subjects[self::NEGOTIATION] = [NegotiationThread::class, $thread->id];
        $notices = DB::table('notifications')->count();

        $this->travelToWib($this->wib($closed));
        $zero = ['reminder' => 0, 'escalation' => 0];
        $this->assertSame([
            'dispatched' => 0,
            'by_rule' => [
                'import_po_unacknowledged' => $zero,
                'pr_bidding_stale' => $zero,
                'pr_quotation_deadline' => $zero,
                'qc_waiting_inspection' => $zero,
                'local_invoice_verification_pending' => $zero,
                'ga_advance_settlement_overdue' => $zero,
                'negotiation_turn_overdue' => $zero,
            ],
        ], app(SlaWatchdogService::class)->evaluateAll());
        $this->assertSame(0, SlaEscalationLog::count());
        $this->assertSame($notices, DB::table('notifications')->count());

        $this->travelToWib($this->wib($open));
        app(SlaWatchdogService::class)->evaluateAll();
        foreach ($subjects as $rule => [$type, $id]) {
            $this->assertSame(2, SlaEscalationLog::where('rule_key', $rule)->where('subject_type', $type)->where('subject_id', $id)->count(), $rule);
        }
        $logs = SlaEscalationLog::count();
        $sent = DB::table('notifications')->count();

        $this->assertSame(0, app(SlaWatchdogService::class)->evaluateAll()['dispatched']);
        $this->assertSame($logs, SlaEscalationLog::count());
        $this->assertSame($sent, DB::table('notifications')->count());
    }

    public function test_the_advance_reminder_counts_calendar_days(): void
    {
        $advance = $this->advanceDisbursedOn('2027-03-01');

        // 15 calendar days later, though only two of them were working days.
        $this->travelToWib($this->wib('2027-03-16 09:00:00'));
        $this->assertSame(1, $this->run_('ga_advance_settlement_overdue')['reminder']);
        $this->assertSame(1, SlaEscalationLog::where('subject_id', $advance->id)->where('rule_key', 'ga_advance_settlement_overdue')->count());
    }

    public function test_the_advance_reminder_waits_for_office_hours(): void
    {
        $this->advanceDisbursedOn('2027-04-02');

        // Overdue from Saturday 17 April.
        $this->travelToWib($this->wib('2027-04-17 09:00:00'));
        $this->assertSame(0, $this->run_('ga_advance_settlement_overdue')['reminder']);
        $this->assertSame(0, SlaEscalationLog::count());

        $this->travelToWib($this->wib('2027-04-19 08:00:00'));
        $this->assertSame(1, $this->run_('ga_advance_settlement_overdue')['reminder']);
        $this->assertSame(0, $this->run_('ga_advance_settlement_overdue')['reminder']);
    }

    /** @return array<string, array{bool, string}> flag, moment the turn becomes overdue */
    public static function conversationThresholds(): array
    {
        return [
            'working days' => [true, '2027-04-12 10:00:00'],
            'calendar hours' => [false, '2027-04-10 10:00:00'],
        ];
    }

    #[DataProvider('conversationThresholds')]
    public function test_the_conversation_badge_agrees_with_the_watchdog(bool $working, string $due): void
    {
        config(['business_calendar.sla_enabled' => $working]);
        $thread = $this->turnStartedAt($this->wib('2027-04-09 10:00:00'));
        $overdue = fn (): bool => ConversationPresenter::slaMeta(
            Conversation::with('negotiationThread')->findOrFail($thread->conversation_id),
            $this->purchasing,
        )['is_overdue'];

        $this->travelToWib($this->wib($due)->subSecond());
        $this->assertFalse($overdue());

        $this->travelToWib($this->wib($due));
        $this->assertTrue($overdue());

        $this->assertSame(1, $this->run_(self::NEGOTIATION)['reminder']);
    }

    public function test_a_conversation_without_a_negotiation_uses_the_same_cutoff(): void
    {
        $viewer = $this->viewer();
        $conversation = $this->conversationWithoutThread($this->wib('2027-04-09 10:00:00'));

        $this->travelToWib($this->wib('2027-04-12 09:59:59'));
        $this->assertFalse(ConversationPresenter::slaMeta($conversation, $viewer)['is_overdue']);

        $this->travelToWib($this->wib('2027-04-12 10:00:00'));
        $this->assertTrue(ConversationPresenter::slaMeta($conversation, $viewer)['is_overdue']);
    }

    public function test_conversation_rows_read_the_holidays_once(): void
    {
        $viewer = $this->viewer();
        $conversation = $this->conversationWithoutThread($this->wib('2027-04-09 10:00:00'));
        $this->travelToWib($this->wib('2027-04-14 10:00:00'));
        app()->forgetScopedInstances();

        DB::enableQueryLog();
        foreach (range(1, 20) as $row) {
            ConversationPresenter::slaMeta($conversation, $viewer);
        }
        $queries = DB::getQueryLog();
        DB::disableQueryLog();

        $this->assertCount(1, $queries);
        $this->assertStringContainsString('business_holidays', $queries[0]['query']);
    }

    private function assertDueAt(string $rule, string $startedWib, string $reminderDue, string $escalationDue): void
    {
        $this->actors();
        $this->travelToWib($this->wib($startedWib));
        $this->subject($rule, $this->wib($startedWib));

        $this->travelToWib($this->wib($reminderDue)->subSecond());
        $this->assertSame(['reminder' => 0, 'escalation' => 0], $this->run_($rule));

        $this->travelToWib($this->wib($reminderDue));
        $this->assertSame(['reminder' => 1, 'escalation' => 0], $this->run_($rule));

        $this->travelToWib($this->wib($escalationDue)->subSecond());
        $this->assertSame(['reminder' => 0, 'escalation' => 0], $this->run_($rule));

        $this->travelToWib($this->wib($escalationDue));
        $this->assertSame(['reminder' => 0, 'escalation' => 1], $this->run_($rule));
    }

    /** @return array{reminder: int, escalation: int} */
    private function run_(string $rule): array
    {
        return app(SlaWatchdogService::class)->evaluateAll()['by_rule'][$rule];
    }

    /** Purchasing, supplier, and the QC and Finance recipients the rules need. */
    private function actors(): void
    {
        $this->setUpProcurementActors();
        foreach (['qc', 'finance'] as $role) {
            User::factory()->create(['role' => $role, 'is_active' => true, 'account_status' => 'ACTIVE']);
        }
    }

    /**
     * A record that has been waiting since $started under one rule.
     *
     * @return array{class-string, int}
     */
    private function subject(string $rule, CarbonImmutable $started): array
    {
        $number = ++$this->sequence;
        $stored = $started->utc()->format('Y-m-d H:i:s');

        if ($rule === 'pr_bidding_stale') {
            $period = Period::create(['name' => 'SLA '.$number, 'month' => 6, 'year' => 2027, 'status' => 'open', 'created_by' => $this->purchasing->id]);
            $pr = PurchaseRequisition::create(['period_id' => $period->id, 'created_by' => $this->purchasing->id, 'pr_number' => 'REQ/SLA/'.$number, 'status' => 'bidding']);
            $pr->invitedSuppliers()->attach([$this->supplier->id => ['invited_at' => $stored]]);
            DB::table('purchase_requisitions')->where('id', $pr->id)->update(['created_at' => $stored]);

            return [PurchaseRequisition::class, $pr->id];
        }

        if ($rule === 'local_invoice_verification_pending') {
            $po = LocalPurchaseOrder::create([
                'po_number' => 'LPO/SLA/'.$number,
                'supplier_id' => $this->supplier->id,
                'total_amount' => '10000000.00',
                'currency' => 'IDR',
                'status' => LocalPurchaseOrder::STATUS_OPEN,
                'po_date' => '2027-01-15',
                'source' => LocalPurchaseOrder::SOURCE_MANUAL,
                'created_by' => $this->purchasing->id,
            ]);
            $invoice = LocalInvoice::create([
                'submission_number' => 'SUB/SLA/'.$number,
                'supplier_id' => $this->supplier->id,
                'local_purchase_order_id' => $po->id,
                'po_number' => $po->po_number,
                'submitted_at' => $started->utc(),
                'payment_term_days_snapshot' => 30,
                'invoice_number' => 'INV-SLA-'.$number,
                'invoice_date' => '2027-01-20',
                'transaction_type' => 'BARANG',
                'invoice_amount' => '5000000.00',
                'tax_amount' => '550000.00',
                'status' => LocalInvoice::STATUS_UNDER_VERIFICATION,
                'revision_number' => 1,
            ]);
            DB::table('local_invoices')->where('id', $invoice->id)->update(['cashier_received_at' => $stored, 'updated_at' => $stored]);

            return [LocalInvoice::class, $invoice->id];
        }

        $waitingQc = $rule === 'qc_waiting_inspection';
        $po = PurchaseOrder::create([
            'supplier_id' => $this->supplier->id,
            'currency' => 'USD',
            'exchange_rate_id' => $this->usdRate->id,
            'po_number' => 'PO/SLA/'.$number,
            'status' => $waitingQc ? 'waiting_qc' : 'active',
            'acknowledgement_status' => $waitingQc ? PoAcknowledgementStatus::ACKNOWLEDGED : PoAcknowledgementStatus::PENDING,
            'created_by' => $this->purchasing->id,
            'estimated_arrival' => '2027-06-30',
        ]);
        DB::table('purchase_orders')->where('id', $po->id)->update(['created_at' => $stored, 'updated_at' => $stored]);

        return [PurchaseOrder::class, $po->id];
    }

    /** A thread waiting for the buyer since $started, far from its expiry dates. */
    private function turnStartedAt(CarbonImmutable $started): NegotiationThread
    {
        $this->travelToWib($started);
        ['thread' => $thread] = $this->openThread();
        NegotiationThread::whereKey($thread->id)->update([
            'turn_started_at' => $started->utc()->format('Y-m-d H:i:s'),
            'validity_until' => '2027-12-31',
            'response_due_date' => null,
        ]);
        // Keeps the thread's own requisition out of the bidding rule.
        DB::table('purchase_requisitions')->where('id', $thread->pr_id)->update(['created_at' => '2027-12-01 00:00:00']);

        return $thread->fresh();
    }

    private function advanceDisbursedOn(string $date): GaClaim
    {
        Storage::fake('private');
        $this->travelToWib($this->wib($date.' 09:00:00'));
        $this->bootAdvanceFixtures();
        [$user] = $this->advanceEmployee('Sari Advance');

        return $this->disbursedAdvance($user, transferDate: $date);
    }

    private function viewer(): User
    {
        return User::factory()->create(['role' => 'purchasing', 'is_active' => true]);
    }

    private function conversationWithoutThread(CarbonImmutable $lastMessageAt): Conversation
    {
        $conversation = new Conversation;
        $conversation->setRelation('negotiationThread', null);
        $conversation->setRelation('latestMessage', (new Message)->forceFill(['sender_id' => 0, 'created_at' => $lastMessageAt->utc()]));

        return $conversation;
    }

    private function wib(string $moment): CarbonImmutable
    {
        return CarbonImmutable::parse($moment, 'Asia/Jakarta');
    }

    private function travelToWib(CarbonImmutable $moment): void
    {
        $this->travelTo($moment->utc());
    }
}
