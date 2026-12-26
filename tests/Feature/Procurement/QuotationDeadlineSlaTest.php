<?php

namespace Tests\Feature\Procurement;

use App\Models\PurchaseRequisition;
use App\Models\Quotation;
use App\Models\User;
use App\Services\NotificationUrlResolver;
use App\Services\Procurement\SlaWatchdogService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Two reminders (2 working days and 1 working day before the deadline) to the
 * invited suppliers who have not answered, one notice to the creator once it
 * passed. A new deadline starts a new cycle.
 */
class QuotationDeadlineSlaTest extends TestCase
{
    use QuotationDeadlineFixtures;
    use RefreshDatabase;

    private const RULE = 'pr_quotation_deadline';

    protected function setUp(): void
    {
        parent::setUp();
        $this->freezeClock();
        $this->setUpProcurementActors();
    }

    /** @return array{reminder: int, escalation: int} */
    private function runWatchdogAt(string $utc): array
    {
        $this->freezeClock($utc);

        return app(SlaWatchdogService::class)->evaluateAll()['by_rule'][self::RULE];
    }

    private function received(User $user, string $event): int
    {
        return $user->notifications()->where('data->event', $event)->count();
    }

    public function test_the_two_reminders_go_once_each_to_invited_suppliers_who_have_not_answered(): void
    {
        $answered = User::factory()->create(['role' => 'supplier', 'is_active' => true]);
        $inactive = User::factory()->create(['role' => 'supplier', 'is_active' => false]);
        $removed = User::factory()->create(['role' => 'supplier', 'is_active' => true]);
        $uninvited = User::factory()->create(['role' => 'supplier', 'is_active' => true]);
        $pr = $this->openRequisition('2026-11-09 10:00:00');
        $pr->allInvitedSuppliers()->attach($answered->id, ['invited_at' => now()]);
        $pr->allInvitedSuppliers()->attach($inactive->id, ['invited_at' => now()]);
        $pr->allInvitedSuppliers()->attach($removed->id, ['invited_at' => now(), 'cancelled_at' => now()]);
        $this->createQuotation($pr, supplier: $answered);
        $this->createQuotation($pr, status: Quotation::STATUS_DRAFT); // a draft is not an answer
        $event = 'sla.pr_quotation_deadline.reminder';

        $this->assertSame(0, $this->runWatchdogAt('2026-11-07 09:59:59')['reminder']);
        $this->assertSame(1, $this->runWatchdogAt('2026-11-07 10:00:00')['reminder']);
        $this->assertSame(0, $this->runWatchdogAt('2026-11-07 11:00:00')['reminder']);
        $this->assertSame(1, $this->received($this->supplier, $event));
        $this->assertSame(1, $this->runWatchdogAt('2026-11-08 10:00:00')['reminder']);
        $this->assertSame(0, $this->runWatchdogAt('2026-11-08 11:00:00')['reminder']);

        $this->assertSame(2, $this->received($this->supplier, $event));
        foreach ([$answered, $inactive, $removed, $uninvited, $this->purchasing] as $other) {
            $this->assertSame(0, $this->received($other, $event));
        }
        $notification = $this->supplier->notifications()->where('data->event', $event)->first();
        $this->assertSame(
            route('supplier.quotations.create', ['pr_id' => $pr->hashid], false),
            app(NotificationUrlResolver::class)->resolve($notification, $this->supplier),
        );
    }

    public function test_a_requisition_open_to_all_suppliers_reminds_every_eligible_supplier_without_an_answer(): void
    {
        $answered = User::factory()->create(['role' => 'supplier', 'is_active' => true]);
        $local = User::factory()->create(['role' => 'supplier', 'is_active' => true]);
        $local->supplierScopes()->delete();
        $pr = $this->openRequisition('2026-11-02 09:00:00', invite: false);
        $this->createQuotation($pr, supplier: $answered);

        $this->assertSame(1, $this->runWatchdogAt('2026-11-02 03:00:00')['reminder']);

        $event = 'sla.pr_quotation_deadline.reminder';
        $this->assertSame(1, $this->received($this->supplier, $event));
        $this->assertSame(0, $this->received($answered, $event));
        $this->assertSame(0, $this->received($local, $event));
    }

    public function test_requisitions_closed_long_ago_are_not_read_again(): void
    {
        $this->openRequisition('2026-09-20 09:00:00');

        $this->assertSame(['reminder' => 0, 'escalation' => 0], $this->runWatchdogAt('2026-11-02 03:00:00'));
    }

    public function test_a_first_run_inside_the_last_day_sends_one_reminder_not_two(): void
    {
        $this->openRequisition('2026-11-02 09:00:00');

        $this->assertSame(1, $this->runWatchdogAt('2026-11-02 03:00:00')['reminder']);
        $this->assertSame(0, $this->runWatchdogAt('2026-11-02 04:00:00')['reminder']);
        $this->assertSame(1, $this->received($this->supplier, 'sla.pr_quotation_deadline.reminder'));
    }

    public function test_the_creator_learns_once_how_many_offers_arrived(): void
    {
        $silent = User::factory()->create(['role' => 'supplier', 'is_active' => true]);
        $unavailable = User::factory()->create(['role' => 'supplier', 'is_active' => true]);
        $pr = $this->openRequisition('2026-11-02 09:00:00', 'bidding');
        $pr->allInvitedSuppliers()->attach([$silent->id => ['invited_at' => now()]]);
        $this->createQuotation($pr);
        $this->createQuotation($pr, status: Quotation::STATUS_ALL_UNAVAILABLE, supplier: $unavailable);
        $event = 'sla.pr_quotation_deadline.closed';

        $this->assertSame(0, $this->runWatchdogAt('2026-11-02 08:59:59')['escalation']);
        $remindedBeforeClosing = $this->received($silent, 'sla.pr_quotation_deadline.reminder');
        $this->assertSame(1, $this->runWatchdogAt('2026-11-02 09:00:00')['escalation']);
        $this->assertSame(0, $this->runWatchdogAt('2026-11-02 10:00:00')['escalation']);

        $notification = $this->purchasing->notifications()->where('data->event', $event)->sole();
        $this->assertSame(__('sla.notifications.pr_deadline_closed_body', ['number' => $pr->pr_number, 'count' => 1]), $notification->data['message']);
        $this->assertSame($remindedBeforeClosing, $this->received($silent, 'sla.pr_quotation_deadline.reminder'), 'Nothing is reminded after closing.');
        $this->assertSame(
            route('purchasing.requisitions.show', $pr, false),
            app(NotificationUrlResolver::class)->resolve($notification, $this->purchasing),
        );
    }

    public function test_an_admin_creator_gets_a_link_admins_can_open(): void
    {
        $admin = $this->adminUser();
        $pr = $this->openRequisition('2026-11-02 02:00:00');
        $pr->forceFill(['created_by' => $admin->id])->save();

        app(SlaWatchdogService::class)->evaluateAll();

        $notification = $admin->notifications()->where('data->event', 'sla.pr_quotation_deadline.closed')->sole();
        $this->assertSame(route('admin.requisitions.show', $pr, false), app(NotificationUrlResolver::class)->resolve($notification, $admin));
    }

    public function test_an_extension_starts_a_new_cycle(): void
    {
        $pr = $this->openRequisition('2026-11-02 09:00:00');
        $this->assertSame(1, $this->runWatchdogAt('2026-11-02 03:00:00')['reminder']);
        $this->assertSame(1, $this->runWatchdogAt('2026-11-02 09:00:00')['escalation']);

        $pr->forceFill(['quotation_deadline_at' => $this->utc('2026-11-09 10:00:00')])->save();

        $this->assertSame(1, $this->runWatchdogAt('2026-11-07 10:00:00')['reminder']);
        $this->assertSame(1, $this->runWatchdogAt('2026-11-09 10:00:00')['escalation']);
    }

    public function test_closed_completed_and_cancelled_requisitions_are_left_alone(): void
    {
        $this->openRequisition('2026-11-02 09:00:00', 'draft');
        $this->openRequisition('2026-11-02 09:00:00', 'completed');
        $this->openRequisition('2026-11-02 02:00:00', 'cancelled');

        $this->assertSame(['reminder' => 0, 'escalation' => 0], $this->runWatchdogAt('2026-11-02 03:00:00'));
    }

    public function test_requisitions_with_a_deadline_leave_the_stale_bidding_rule(): void
    {
        $with = $this->openRequisition('2026-12-30 10:00:00', 'bidding');
        $without = $this->openRequisition(null, 'bidding');
        PurchaseRequisition::query()->update(['created_at' => now()->subDays(30)]);

        $summary = app(SlaWatchdogService::class)->evaluateAll();

        $this->assertSame(['reminder' => 1, 'escalation' => 1], $summary['by_rule']['pr_bidding_stale']);
        $this->assertDatabaseHas('sla_escalation_logs', ['rule_key' => 'pr_bidding_stale', 'subject_id' => $without->id]);
        $this->assertDatabaseMissing('sla_escalation_logs', ['rule_key' => 'pr_bidding_stale', 'subject_id' => $with->id]);
    }

    public function test_working_days_and_office_hours_are_respected(): void
    {
        config(['business_calendar.sla_enabled' => true]);
        // Monday 9 November 17:00 WIB. Two working days earlier is Thursday 17:00 WIB.
        $this->openRequisition('2026-11-09 10:00:00');

        $this->assertSame(0, $this->runWatchdogAt('2026-11-05 09:00:00')['reminder']); // Thu 16:00 WIB
        $this->assertSame(1, $this->runWatchdogAt('2026-11-06 01:00:00')['reminder']); // Fri 08:00 WIB
        $this->assertSame(0, $this->runWatchdogAt('2026-11-07 03:00:00')['reminder']); // Saturday
        $this->assertSame(1, $this->runWatchdogAt('2026-11-09 01:00:00')['reminder']); // Mon 08:00 WIB
        $this->assertSame(0, $this->runWatchdogAt('2026-11-09 11:00:00')['escalation']); // Mon 18:00 WIB
        $this->assertSame(1, $this->runWatchdogAt('2026-11-10 01:00:00')['escalation']); // Tue 08:00 WIB
    }

    public function test_the_rule_can_be_switched_off(): void
    {
        config(['sla_monitors.rules.pr_quotation_deadline.enabled' => false]);
        $this->openRequisition('2026-11-02 09:00:00');

        $this->assertSame(['reminder' => 0, 'escalation' => 0], $this->runWatchdogAt('2026-11-02 09:00:00'));
    }

    public function test_the_new_events_can_be_found_in_the_notification_preferences(): void
    {
        $sources = collect(config('notification_preferences'))->pluck('source_event');

        foreach (['pr.deadline_extended', 'sla.pr_quotation_deadline.reminder', 'sla.pr_quotation_deadline.closed'] as $event) {
            $this->assertContains($event, $sources->all());
        }
    }
}
