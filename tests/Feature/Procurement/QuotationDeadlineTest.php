<?php

namespace Tests\Feature\Procurement;

use App\Exceptions\BusinessRuleException;
use App\Exceptions\ProcurementAvailabilityException;
use App\Models\MaterialMaster;
use App\Models\PrBiddingEvent;
use App\Models\PurchaseRequisition;
use App\Models\Quotation;
use App\Services\Procurement\PurchaseRequisitionSubmissionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use LogicException;
use Tests\TestCase;

/**
 * K5: a deadline is mandatory on PR submit (default 17:00 WIB, stored UTC), a
 * draft may leave it empty, old requisitions without one stay open. The deadline
 * second itself is closed. A first submission after it is refused; drafts and
 * requested revisions still save.
 */
class QuotationDeadlineTest extends TestCase
{
    use QuotationDeadlineFixtures;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->freezeClock();
        $this->setUpProcurementActors();
        $this->seedMaterials();
        config(['procurement.require_quotation_deadline' => true]);
    }

    // --- the predicate ---------------------------------------------------

    public function test_the_deadline_second_is_already_closed(): void
    {
        $pr = $this->openRequisition('2026-11-02 04:00:00');

        $this->assertFalse($pr->isQuotationClosed($this->utc('2026-11-02 03:59:59')));
        $this->assertTrue($pr->isQuotationClosed($this->utc('2026-11-02 04:00:00')));
        $this->assertTrue($pr->isQuotationClosed($this->utc('2026-11-02 04:00:01')));
    }

    public function test_a_requisition_without_a_deadline_never_closes(): void
    {
        $this->assertFalse($this->openRequisition(null)->isQuotationClosed($this->utc('2036-01-01 00:00:00')));
    }

    public function test_the_query_scopes_agree_with_the_predicate(): void
    {
        $open = $this->openRequisition('2026-11-02 04:00:00');
        $legacy = $this->openRequisition(null);
        $closed = $this->openRequisition('2026-11-02 03:00:00'); // the frozen "now"

        $this->assertEqualsCanonicalizing([$open->id, $legacy->id], PurchaseRequisition::query()->quotationOpen()->pluck('id')->all());
        $this->assertSame([$closed->id], PurchaseRequisition::query()->quotationClosed()->pluck('id')->all());
    }

    // --- submit paths ----------------------------------------------------

    public function test_every_submit_path_requires_a_deadline(): void
    {
        $this->actingAs($this->purchasing)
            ->post(route('purchasing.requisitions.store'), $this->prPayload('submitted'))
            ->assertSessionHasErrors('quotation_deadline_date');
        $this->assertDatabaseCount('purchase_requisitions', 0);

        $draft = $this->createRequisition([[]], 'draft');
        $draft->forceFill(['port_of_discharge' => 'TANJUNG_PRIOK', 'incoterm' => 'CIF', 'created_by' => $this->purchasing->id])->save();

        $this->actingAs($this->purchasing)
            ->put(route('purchasing.requisitions.update', $draft), $this->prPayload('submitted'))
            ->assertSessionHasErrors('quotation_deadline_date');

        $this->actingAs($this->purchasing)
            ->putJson(route('purchasing.requisitions.submit', $draft))
            ->assertUnprocessable()
            ->assertJsonValidationErrors('quotation_deadline_date');

        $this->assertSame('draft', $draft->fresh()->status);
    }

    public function test_a_draft_may_leave_the_deadline_empty_or_keep_a_date_with_the_default_time(): void
    {
        $this->actingAs($this->purchasing)
            ->post(route('purchasing.requisitions.store'), $this->prPayload('draft'))
            ->assertSessionHasNoErrors();
        $this->assertNull(PurchaseRequisition::sole()->quotation_deadline_at);

        PurchaseRequisition::query()->delete();
        $this->actingAs($this->purchasing)
            ->post(route('purchasing.requisitions.store'), $this->prPayload('draft', ['quotation_deadline_date' => '2026-11-09']))
            ->assertSessionHasNoErrors();

        // 17:00 WIB is 10:00 UTC.
        $this->assertSame('2026-11-09 10:00:00', PurchaseRequisition::sole()->getRawOriginal('quotation_deadline_at'));
        $this->assertSame(0, PrBiddingEvent::count(), 'A draft deadline is not history yet.');
    }

    public function test_submitting_stores_the_business_time_in_utc_and_records_it(): void
    {
        $this->actingAs($this->purchasing)
            ->post(route('purchasing.requisitions.store'), $this->prPayload('submitted', [
                'quotation_deadline_date' => '2026-11-09',
                'quotation_deadline_time' => '09:30',
            ]))
            ->assertSessionHasNoErrors();

        $pr = PurchaseRequisition::sole();
        $this->assertSame('2026-11-09 02:30:00', $pr->getRawOriginal('quotation_deadline_at'));
        $event = PrBiddingEvent::sole();
        $this->assertSame([PrBiddingEvent::DEADLINE_SET, $pr->id, $this->purchasing->id], [$event->event, $event->pr_id, $event->actor_id]);
        $this->assertSame('2026-11-09T02:30:00Z', $event->payload['deadline']);
        $this->assertNull($event->payload['previous']);
    }

    public function test_quick_submit_of_a_draft_with_a_deadline_records_it(): void
    {
        $draft = $this->createRequisition([[]], 'draft');
        $draft->forceFill([
            'port_of_discharge' => 'TANJUNG_PRIOK', 'incoterm' => 'CIF', 'created_by' => $this->purchasing->id,
            'quotation_deadline_at' => $this->utc('2026-11-09 10:00:00'),
        ])->save();
        $draft->items()->update(['material_master_id' => MaterialMaster::query()->value('id')]);

        $this->actingAs($this->purchasing)->putJson(route('purchasing.requisitions.submit', $draft))->assertOk();

        $this->assertSame('submitted', $draft->fresh()->status);
        $this->assertSame([PrBiddingEvent::DEADLINE_SET], $this->eventsOf($draft));
    }

    public function test_a_past_or_present_deadline_is_refused_on_submit(): void
    {
        foreach ([['2026-11-01', '17:00'], ['2026-11-02', '10:00'], ['2026-11-02', '09:59']] as [$date, $time]) {
            $this->actingAs($this->purchasing)
                ->post(route('purchasing.requisitions.store'), $this->prPayload('submitted', [
                    'quotation_deadline_date' => $date,
                    'quotation_deadline_time' => $time,
                ]))
                ->assertSessionHasErrors('quotation_deadline_date');
        }

        $this->assertDatabaseCount('purchase_requisitions', 0);
    }

    public function test_quick_submit_of_a_stale_draft_deadline_is_refused(): void
    {
        $draft = $this->createRequisition([[]], 'draft');
        $draft->forceFill([
            'port_of_discharge' => 'TANJUNG_PRIOK', 'incoterm' => 'CIF', 'created_by' => $this->purchasing->id,
            'quotation_deadline_at' => $this->utc('2026-11-02 02:00:00'),
        ])->save();

        $this->actingAs($this->purchasing)->putJson(route('purchasing.requisitions.submit', $draft))
            ->assertUnprocessable()->assertJsonValidationErrors('quotation_deadline_date');
        $this->assertSame('draft', $draft->fresh()->status);
    }

    public function test_a_time_without_a_date_and_a_malformed_value_are_refused(): void
    {
        $this->actingAs($this->purchasing)
            ->post(route('purchasing.requisitions.store'), $this->prPayload('draft', ['quotation_deadline_time' => '09:00']))
            ->assertSessionHasErrors('quotation_deadline_date');

        $this->actingAs($this->purchasing)
            ->post(route('purchasing.requisitions.store'), $this->prPayload('draft', [
                'quotation_deadline_date' => ['2026-11-09'],
                'quotation_deadline_time' => '25:00',
            ]))
            ->assertSessionHasErrors(['quotation_deadline_date', 'quotation_deadline_time']);
    }

    public function test_with_the_flag_off_no_deadline_is_needed_but_a_past_one_is_still_refused(): void
    {
        config(['procurement.require_quotation_deadline' => false]);

        $this->actingAs($this->purchasing)
            ->post(route('purchasing.requisitions.store'), $this->prPayload('submitted', ['quotation_deadline_date' => '2026-11-01']))
            ->assertSessionHasErrors('quotation_deadline_date');

        $this->actingAs($this->purchasing)
            ->post(route('purchasing.requisitions.store'), $this->prPayload('submitted'))
            ->assertSessionHasNoErrors();

        $this->assertNull(PurchaseRequisition::sole()->quotation_deadline_at);
    }

    public function test_editing_an_already_submitted_requisition_never_moves_its_deadline(): void
    {
        $pr = $this->openRequisition('2026-11-09 10:00:00');

        $this->actingAs($this->purchasing)
            ->put(route('purchasing.requisitions.update', $pr), $this->prPayload('submitted', [
                'quotation_deadline_date' => '2026-11-03',
            ]));

        $this->assertSame('2026-11-09 10:00:00', $pr->fresh()->getRawOriginal('quotation_deadline_at'));
    }

    public function test_a_stale_draft_page_cannot_rewrite_a_requisition_submitted_meanwhile(): void
    {
        $draft = $this->openRequisition('2026-11-09 10:00:00', 'draft', invite: false);
        $stale = PurchaseRequisition::findOrFail($draft->id);
        $draft->forceFill(['status' => 'submitted'])->save();

        try {
            app(PurchaseRequisitionSubmissionService::class)
                ->update($stale, $this->prPayload('draft', ['quotation_deadline_date' => '2026-11-03']), new Request, $this->purchasing);
            $this->fail('The stale draft was saved.');
        } catch (BusinessRuleException $exception) {
            $this->assertSame(__('purchasing.copy.you_cannot_edit_this_requisition'), $exception->getMessage());
        }

        $fresh = $draft->fresh();
        $this->assertSame('submitted', $fresh->status);
        $this->assertSame('2026-11-09 10:00:00', $fresh->getRawOriginal('quotation_deadline_at'));
        $this->assertSame(1, $fresh->items()->count());
    }

    public function test_bidding_events_are_append_only(): void
    {
        $event = PrBiddingEvent::create([
            'pr_id' => $this->openRequisition(null)->id, 'event' => PrBiddingEvent::DEADLINE_SET, 'payload' => [],
        ]);

        $this->assertThrows(fn () => $event->update(['reason' => 'x']), LogicException::class);
        $this->assertThrows(fn () => $event->delete(), LogicException::class);
    }

    // --- supplier side ---------------------------------------------------

    public function test_a_first_submission_after_the_deadline_is_refused_and_writes_nothing(): void
    {
        $pr = $this->openRequisition('2026-11-02 03:00:00'); // exactly now

        $this->actingAs($this->supplier)
            ->postJson(route('supplier.quotations.store', $pr), $this->offerPayload($pr, 'submitted'))
            ->assertUnprocessable()
            ->assertJsonPath('success', false)
            ->assertJsonPath('code', ProcurementAvailabilityException::CODE_DEADLINE_PASSED)
            ->assertJsonPath('message', __('supplier.errors.deadline_passed'));

        $this->assertDatabaseCount('quotations', 0);
        $this->assertSame('submitted', $pr->fresh()->status);
    }

    public function test_the_refused_form_post_keeps_the_typed_values(): void
    {
        $pr = $this->openRequisition('2026-11-02 02:00:00');

        $this->actingAs($this->supplier)
            ->from(route('supplier.quotations.create', $pr))
            ->post(route('supplier.quotations.store', $pr), $this->offerPayload($pr, 'submitted'))
            ->assertRedirect(route('supplier.quotations.create', $pr))
            ->assertSessionHas('error', __('supplier.errors.deadline_passed'))
            ->assertSessionHasInput('payment_terms', 'TT 30 Days');
    }

    public function test_one_second_before_the_deadline_is_accepted(): void
    {
        $pr = $this->openRequisition('2026-11-02 03:00:01');

        $this->actingAs($this->supplier)
            ->postJson(route('supplier.quotations.store', $pr), $this->offerPayload($pr, 'submitted'))
            ->assertOk();

        $this->assertSame(Quotation::STATUS_SUBMITTED, Quotation::sole()->status);
    }

    public function test_a_draft_can_still_be_saved_after_the_deadline_but_not_submitted(): void
    {
        $pr = $this->openRequisition('2026-11-02 02:00:00');

        $this->actingAs($this->supplier)
            ->postJson(route('supplier.quotations.store', $pr), $this->offerPayload($pr, 'draft'))
            ->assertOk();
        $this->assertSame(Quotation::STATUS_DRAFT, Quotation::sole()->status);

        $this->actingAs($this->supplier)
            ->postJson(route('supplier.quotations.store', $pr), $this->offerPayload($pr, 'submitted'))
            ->assertJsonPath('code', ProcurementAvailabilityException::CODE_DEADLINE_PASSED);
        $this->assertSame(Quotation::STATUS_DRAFT, Quotation::sole()->status);
    }

    public function test_a_late_all_unavailable_answer_is_refused_too(): void
    {
        $pr = $this->openRequisition('2026-11-02 02:00:00');
        $payload = $this->offerPayload($pr, 'submitted');
        $payload['items'][0]['is_available'] = '0';

        $this->actingAs($this->supplier)
            ->postJson(route('supplier.quotations.store', $pr), $payload)
            ->assertJsonPath('code', ProcurementAvailabilityException::CODE_DEADLINE_PASSED);
        $this->assertDatabaseCount('quotations', 0);
    }

    public function test_a_requested_revision_is_still_accepted_after_the_deadline(): void
    {
        $pr = $this->openRequisition('2026-11-02 02:00:00', 'bidding');
        $quotation = $this->createQuotation($pr, status: Quotation::STATUS_REVISION_REQUESTED);

        $this->actingAs($this->supplier)
            ->postJson(route('supplier.quotations.store', $pr), $this->offerPayload($pr, 'submitted'))
            ->assertOk();

        $this->assertSame(Quotation::STATUS_SUBMITTED, $quotation->fresh()->status);
    }

    public function test_the_availability_endpoint_reports_the_deadline_and_the_server_clock(): void
    {
        $pr = $this->openRequisition('2026-11-02 04:00:00');

        $this->actingAs($this->supplier)
            ->getJson(route('supplier.quotations.availability', $pr))
            ->assertOk()
            ->assertJsonPath('available', true)
            ->assertJsonPath('deadline_at', '2026-11-02T04:00:00Z')
            ->assertJsonPath('server_now', '2026-11-02T03:00:00Z');
    }
}
