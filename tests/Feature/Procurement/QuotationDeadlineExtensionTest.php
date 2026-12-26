<?php

namespace Tests\Feature\Procurement;

use App\Models\PrBiddingEvent;
use App\Models\PurchaseRequisition;
use App\Models\Quotation;
use App\Models\User;
use App\Services\NotificationUrlResolver;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * K6 and K7: Purchasing may extend a deadline with a reason, also after it
 * passed, never shorten it, and every change is recorded and announced.
 */
class QuotationDeadlineExtensionTest extends TestCase
{
    use QuotationDeadlineFixtures;
    use RefreshDatabase;

    private const CURRENT = '2026-11-09 10:00:00'; // 17:00 WIB

    protected function setUp(): void
    {
        parent::setUp();
        $this->freezeClock();
        $this->setUpProcurementActors();
        config(['procurement.require_quotation_deadline' => true]);
    }

    /** @return array<string, mixed> */
    private function extension(PurchaseRequisition $pr, array $extra = []): array
    {
        return array_merge([
            'deadline_date' => '2026-11-12',
            'deadline_reason' => 'Two suppliers asked for more time.',
            'seen_deadline' => (string) ($pr->quotation_deadline_at?->getTimestamp() ?? ''),
        ], $extra);
    }

    private function extend(PurchaseRequisition $pr, array $extra = [], ?User $actor = null)
    {
        return $this->actingAs($actor ?? $this->purchasing)
            ->from(route('purchasing.requisitions.show', $pr))
            ->post(route('purchasing.requisitions.deadline.extend', $pr), $this->extension($pr, $extra));
    }

    public function test_an_extension_is_stored_recorded_and_announced_to_active_invited_suppliers(): void
    {
        $inactive = User::factory()->create(['role' => 'supplier', 'is_active' => false]);
        $removed = User::factory()->create(['role' => 'supplier', 'is_active' => true]);
        $outsider = User::factory()->create(['role' => 'supplier', 'is_active' => true]);
        $pr = $this->openRequisition(self::CURRENT, 'bidding');
        $pr->allInvitedSuppliers()->attach($inactive->id, ['invited_at' => now()]);
        $pr->allInvitedSuppliers()->attach($removed->id, ['invited_at' => now(), 'cancelled_at' => now()]);

        $this->extend($pr)->assertRedirect(route('purchasing.requisitions.show', $pr))->assertSessionHas('success');

        $this->assertSame('2026-11-12 10:00:00', $pr->fresh()->getRawOriginal('quotation_deadline_at'));
        $event = PrBiddingEvent::sole();
        $this->assertSame(PrBiddingEvent::DEADLINE_EXTENDED, $event->event);
        $this->assertSame($this->purchasing->id, $event->actor_id);
        $this->assertSame('Two suppliers asked for more time.', $event->reason);
        $this->assertSame(['deadline' => '2026-11-12T10:00:00Z', 'previous' => '2026-11-09T10:00:00Z'], $event->payload);

        $notification = $this->supplier->notifications()->sole();
        $this->assertSame('pr.deadline_extended', $notification->data['event']);
        $this->assertSame(
            route('supplier.requests.show', $pr, false),
            app(NotificationUrlResolver::class)->resolve($notification, $this->supplier),
        );
        foreach ([$inactive, $removed, $outsider] as $other) {
            $this->assertSame(0, $other->notifications()->count());
        }
    }

    public function test_a_requisition_open_to_all_suppliers_announces_to_every_eligible_supplier(): void
    {
        $other = User::factory()->create(['role' => 'supplier', 'is_active' => true]);
        $pr = $this->openRequisition(self::CURRENT, invite: false);

        $this->extend($pr)->assertSessionHas('success');

        $this->assertSame(1, $this->supplier->notifications()->count());
        $this->assertSame(1, $other->notifications()->count());
        $this->assertSame(0, $this->purchasing->notifications()->count());
    }

    public function test_only_purchasing_may_extend(): void
    {
        $pr = $this->openRequisition(self::CURRENT);

        foreach (['admin', 'finance', 'qc', 'ga'] as $role) {
            $this->extend($pr, actor: User::factory()->create(['role' => $role, 'is_active' => true]))->assertForbidden();
        }
        $this->extend($pr, actor: $this->supplier)->assertForbidden();
        auth()->logout();
        $this->post(route('purchasing.requisitions.deadline.extend', $pr), $this->extension($pr))->assertRedirect(route('login'));

        $this->assertSame(self::CURRENT, $pr->fresh()->getRawOriginal('quotation_deadline_at'));
        $this->assertDatabaseCount('pr_bidding_events', 0);
    }

    public function test_a_reason_is_required_and_limited(): void
    {
        $pr = $this->openRequisition(self::CURRENT);

        $this->extend($pr, ['deadline_reason' => '   '])->assertSessionHasErrors('deadline_reason');
        $this->extend($pr, ['deadline_reason' => str_repeat('a', 501)])->assertSessionHasErrors('deadline_reason');
        $this->extend($pr, ['deadline_date' => ''])->assertSessionHasErrors('deadline_date');

        $this->assertDatabaseCount('pr_bidding_events', 0);
    }

    public function test_the_deadline_can_never_be_shortened_or_repeated(): void
    {
        $pr = $this->openRequisition(self::CURRENT);

        foreach (['16:59', '17:00'] as $time) {
            $this->extend($pr, ['deadline_date' => '2026-11-09', 'deadline_time' => $time])->assertSessionHasErrors('deadline_date');
        }
        $this->extend($pr, ['deadline_date' => '2026-11-05'])->assertSessionHasErrors('deadline_date');

        $this->assertSame(self::CURRENT, $pr->fresh()->getRawOriginal('quotation_deadline_at'));
        $this->assertDatabaseCount('pr_bidding_events', 0);
    }

    public function test_a_passed_deadline_can_be_reopened_but_only_into_the_future(): void
    {
        $pr = $this->openRequisition('2026-10-28 10:00:00', 'bidding');

        $this->extend($pr, ['deadline_date' => '2026-11-02', 'deadline_time' => '10:00'])->assertSessionHasErrors('deadline_date');
        $this->extend($pr, ['deadline_date' => '2026-11-02', 'deadline_time' => '10:01'])->assertSessionHas('success');

        $this->actingAs($this->supplier)
            ->postJson(route('supplier.quotations.store', $pr), $this->offerPayload($pr->fresh(['items']), 'submitted'))
            ->assertOk();
        $this->assertSame(Quotation::STATUS_SUBMITTED, Quotation::sole()->status);
    }

    public function test_only_submitted_or_bidding_requisitions_can_be_extended(): void
    {
        foreach (['draft', 'rejected', 'completed', 'cancelled'] as $status) {
            $pr = $this->openRequisition(self::CURRENT, $status);
            $this->extend($pr)->assertSessionHas('error');
            $this->assertSame(self::CURRENT, $pr->fresh()->getRawOriginal('quotation_deadline_at'), $status);
        }

        $this->assertDatabaseCount('pr_bidding_events', 0);
    }

    public function test_a_stale_page_or_a_double_submit_is_refused(): void
    {
        $pr = $this->openRequisition(self::CURRENT);
        $payload = $this->extension($pr);
        $url = route('purchasing.requisitions.deadline.extend', $pr);

        $this->actingAs($this->purchasing)->post($url, $payload)->assertSessionHas('success');
        $this->post($url, $payload)->assertSessionHas('error', __('purchasing.deadline.changed_meanwhile'));
        $this->post($url, [...$payload, 'seen_deadline' => '', 'deadline_date' => '2026-11-20'])
            ->assertSessionHas('error', __('purchasing.deadline.changed_meanwhile'));

        $this->assertSame(1, PrBiddingEvent::count());
        $this->assertSame('2026-11-12 10:00:00', $pr->fresh()->getRawOriginal('quotation_deadline_at'));
    }

    public function test_an_old_requisition_without_a_deadline_can_get_its_first_one(): void
    {
        $pr = $this->openRequisition(null, 'bidding');

        $this->extend($pr)->assertSessionHas('success');

        $event = PrBiddingEvent::sole();
        $this->assertSame(PrBiddingEvent::DEADLINE_SET, $event->event);
        $this->assertNull($event->payload['previous']);
        $this->assertSame('2026-11-12 10:00:00', $pr->fresh()->getRawOriginal('quotation_deadline_at'));
    }

    public function test_an_async_post_answers_json_with_the_way_back(): void
    {
        $pr = $this->openRequisition(self::CURRENT);

        $this->actingAs($this->purchasing)
            ->postJson(route('purchasing.requisitions.deadline.extend', $pr), $this->extension($pr))
            ->assertOk()
            ->assertJsonPath('redirect', route('purchasing.requisitions.show', $pr));
    }
}
