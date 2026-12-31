<?php

namespace Tests\Feature\Procurement;

use App\Exceptions\BusinessRuleException;
use App\Models\Conversation;
use App\Models\NegotiationThread;
use App\Models\PrBiddingEvent;
use App\Models\PrItemAward;
use App\Models\PurchaseOrder;
use App\Models\PurchaseRequisition;
use App\Models\Quotation;
use App\Models\User;
use App\Services\PrItemAwardService;
use App\Services\Procurement\PurchaseRequisitionSubmissionService;
use App\Services\PurchaseOrderGenerationService;
use App\Support\BusinessTime;
use App\Support\ConversationPresenter;
use App\Support\Procurement\SealedOffers;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * T3 (HRG-02): the sealed predicate, the choice made on the PR form, opening,
 * and every decision being refused while offers are sealed.
 */
class SealedBiddingTest extends TestCase
{
    use RefreshDatabase;
    use SealedBiddingFixtures;

    private User $competitor;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpProcurementActors();
        $this->seedMaterials();
        $this->freezeClock();
        $this->competitor = $this->markedSupplier('Competitor Steel');
        config([
            'procurement.sealed_bidding_enabled' => true,
            'negotiation.workspace_enabled' => true,
            'negotiation.counter_offer_enabled' => true,
        ]);
    }

    // ─── The one predicate ───

    public function test_the_php_predicate_and_the_sql_twin_agree_in_every_state(): void
    {
        $admin = $this->adminUser();
        $cases = 0;

        foreach ([false, true] as $sealed) {
            foreach ([false, true] as $opened) {
                foreach (['draft', 'submitted', 'bidding', 'completed', 'rejected', 'cancelled'] as $status) {
                    foreach ([null, '2026-11-01 10:00:00', self::SEAL_DEADLINE] as $deadline) {
                        // The database refuses these two shapes (see the constraint test).
                        if (($opened && ! $sealed) || ($sealed && $deadline === null && ! in_array($status, ['draft', 'rejected'], true))) {
                            continue;
                        }

                        $pr = $this->createRequisition([[]], 'draft');
                        $pr->forceFill([
                            'status' => $status,
                            'is_sealed' => $sealed,
                            'quotation_deadline_at' => $deadline === null ? null : $this->utc($deadline),
                            'offers_opened_at' => $opened ? now() : null,
                            'offers_opened_by' => $opened ? $this->purchasing->id : null,
                        ])->save();
                        $quotation = $this->createQuotation($pr->fresh(['items']));
                        $expected = $sealed && ! $opened;
                        $label = json_encode(compact('sealed', 'opened', 'status', 'deadline'));

                        $this->assertSame($expected, $pr->fresh()->hasSealedOffers(), $label);
                        foreach ([$this->purchasing, $admin, $this->competitor, null] as $viewer) {
                            $this->assertSame($expected, $quotation->fresh()->isSealedFor($viewer), $label);
                        }
                        $this->assertFalse($quotation->fresh()->isSealedFor($this->supplier), $label);
                        $this->assertSame($expected, ! Quotation::unsealed()->whereKey($quotation->id)->exists(), $label);

                        $query = DB::table('quotations')->where('quotations.id', $quotation->id);
                        SealedOffers::whereUnsealed($query);
                        $this->assertSame($expected, ! $query->exists(), $label);
                        $cases++;
                    }
                }
            }
        }

        $this->assertGreaterThan(40, $cases);
    }

    public function test_a_requisition_loaded_without_the_seal_columns_does_not_read_as_open(): void
    {
        $pr = $this->sealedRequisition();
        $quotation = $this->markedQuotation($pr, $this->supplier);

        $partial = Quotation::with('purchaseRequisition:id,pr_number')->findOrFail($quotation->id);

        $this->assertTrue($partial->isSealedFor($this->purchasing));
    }

    /** @return array<string, array{array<string, mixed>}> */
    public static function refusedShapes(): array
    {
        return [
            'sealed and submitted without a deadline' => [['is_sealed' => 1, 'status' => 'submitted']],
            'sealed and cancelled without a deadline' => [['is_sealed' => 1, 'status' => 'cancelled']],
            'opened but never sealed' => [['offers_opened_at' => '2026-11-02 00:00:00', 'offers_opened_by' => 1]],
            'opened without the actor' => [['is_sealed' => 1, 'offers_opened_at' => '2026-11-02 00:00:00']],
        ];
    }

    /** @param  array<string, mixed>  $values */
    #[DataProvider('refusedShapes')]
    public function test_the_database_refuses_impossible_seal_states(array $values): void
    {
        $pr = $this->createRequisition([[]], 'draft');

        $this->expectException(QueryException::class);
        DB::table('purchase_requisitions')->where('id', $pr->id)->update($values);
    }

    // ─── Choosing to seal ───

    public function test_the_flag_off_refuses_a_new_seal(): void
    {
        config(['procurement.sealed_bidding_enabled' => false]);

        $this->actingAs($this->purchasing)
            ->post(route('purchasing.requisitions.store'), $this->sealedPayload('submitted'))
            ->assertSessionHasErrors('is_sealed');

        $this->assertSame(0, PurchaseRequisition::query()->count());
    }

    public function test_a_sealed_requisition_is_stored_with_its_seal(): void
    {
        $this->actingAs($this->purchasing)
            ->post(route('purchasing.requisitions.store'), $this->sealedPayload('submitted'))
            ->assertSessionHasNoErrors();

        $pr = PurchaseRequisition::query()->sole();
        $this->assertTrue($pr->is_sealed);
        $this->assertNull($pr->offers_opened_at);
    }

    public function test_a_sealed_submission_needs_a_deadline_even_when_none_is_required_otherwise(): void
    {
        config(['procurement.require_quotation_deadline' => false]);

        $this->actingAs($this->purchasing)
            ->post(route('purchasing.requisitions.store'), $this->sealedPayload('submitted', withDeadline: false))
            ->assertSessionHasErrors('quotation_deadline_date');
        $this->assertSame(0, PurchaseRequisition::query()->count());

        $this->actingAs($this->purchasing)
            ->post(route('purchasing.requisitions.store'), $this->sealedPayload('draft', withDeadline: false))
            ->assertSessionHasNoErrors();
        $draft = PurchaseRequisition::query()->sole();
        $this->assertTrue($draft->is_sealed);

        $this->actingAs($this->purchasing)
            ->put(route('purchasing.requisitions.submit', $draft))
            ->assertSessionHasErrors('quotation_deadline_date');
        $this->assertSame('draft', $draft->fresh()->status);
    }

    public function test_quick_submit_reads_the_seal_stored_by_another_tab(): void
    {
        config(['procurement.require_quotation_deadline' => false]);
        $pr = $this->createRequisition([[]], 'draft');
        $pr->forceFill(['port_of_discharge' => 'TANJUNG_PRIOK', 'incoterm' => 'CIF'])->save();
        $stale = PurchaseRequisition::query()->findOrFail($pr->id);
        DB::table('purchase_requisitions')->where('id', $pr->id)->update(['is_sealed' => 1]);

        try {
            app(PurchaseRequisitionSubmissionService::class)->submitDraft($stale, $this->purchasing);
            $this->fail('A sealed requisition must not be submitted without a deadline.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('quotation_deadline_date', $exception->errors());
        }

        $this->assertSame('draft', $pr->fresh()->status);
    }

    public function test_a_draft_that_was_never_submitted_can_still_change_its_seal(): void
    {
        $pr = $this->sealedDraftWithItems();

        $this->actingAs($this->purchasing)
            ->put(route('purchasing.requisitions.update', $pr), $this->sealedPayload('draft', extra: ['is_sealed' => '0']))
            ->assertSessionHasNoErrors();

        $this->assertFalse($pr->fresh()->is_sealed);
    }

    /** @return array<string, array{bool, string}> */
    public static function sealFlips(): array
    {
        return ['a sealed one cannot be unsealed' => [true, '0'], 'an unsealed one cannot be sealed' => [false, '1']];
    }

    #[DataProvider('sealFlips')]
    public function test_the_seal_is_fixed_once_submitted_even_after_rejection(bool $sealed, string $requested): void
    {
        $pr = $this->createRequisition([[]], 'rejected');
        $pr->forceFill(['is_sealed' => $sealed, 'quotation_deadline_at' => $this->utc(self::SEAL_DEADLINE)])->save();

        $this->actingAs($this->purchasing)
            ->put(route('purchasing.requisitions.update', $pr), $this->sealedPayload('submitted', extra: ['is_sealed' => $requested]))
            ->assertSessionHas('error', __('purchasing.sealed.locked'));

        $this->assertSame($sealed, $pr->fresh()->is_sealed);
        $this->assertSame('rejected', $pr->fresh()->status);
    }

    public function test_an_existing_sealed_draft_keeps_its_seal_while_the_flag_is_off(): void
    {
        $pr = $this->sealedDraftWithItems();
        config(['procurement.sealed_bidding_enabled' => false]);

        $this->actingAs($this->purchasing)
            ->put(route('purchasing.requisitions.update', $pr), $this->sealedPayload('submitted', extra: ['is_sealed' => null]))
            ->assertSessionHasNoErrors();

        $this->assertTrue($pr->fresh()->is_sealed);
        $this->assertSame('submitted', $pr->fresh()->status);
    }

    // ─── Opening ───

    public function test_any_active_purchasing_user_opens_after_the_deadline_and_it_is_recorded(): void
    {
        $pr = $this->sealedRequisition();
        $this->markedQuotation($pr, $this->supplier);
        $this->markedQuotation($pr, $this->competitor, 2);
        $colleague = User::factory()->create(['role' => 'purchasing', 'is_active' => true]);
        $version = PurchaseOrder::totalsCacheVersion();
        $this->freezeClock(self::SEAL_DEADLINE);

        $this->actingAs($colleague)
            ->post(route('purchasing.requisitions.open-offers', $pr))
            ->assertRedirect()
            ->assertSessionHas('success');

        $pr->refresh();
        $this->assertFalse($pr->hasSealedOffers());
        $this->assertSame($colleague->id, $pr->offers_opened_by);
        $this->assertSame(now()->toDateTimeString(), $pr->offers_opened_at->toDateTimeString());
        $event = PrBiddingEvent::query()->where('pr_id', $pr->id)->sole();
        $this->assertSame([PrBiddingEvent::OFFERS_OPENED, $colleague->id, ['quotations' => 2]], [$event->event, $event->actor_id, $event->payload]);
        $this->assertNotSame($version, PurchaseOrder::totalsCacheVersion());
    }

    public function test_opening_twice_records_one_event(): void
    {
        $pr = $this->sealedRequisition();
        $this->markedQuotation($pr, $this->supplier);
        $this->freezeClock(self::AFTER_DEADLINE);
        $colleague = User::factory()->create(['role' => 'purchasing', 'is_active' => true]);

        $this->actingAs($this->purchasing)->post(route('purchasing.requisitions.open-offers', $pr))->assertSessionHas('success');
        $this->actingAs($colleague)->post(route('purchasing.requisitions.open-offers', $pr))->assertSessionHas('success');

        $this->assertSame(['offers_opened'], $this->eventsOf($pr));
        $this->assertSame($this->purchasing->id, $pr->fresh()->offers_opened_by);
    }

    /** @return array<string, array{string, ?string, string}> */
    public static function refusedOpenings(): array
    {
        return [
            'before the deadline' => ['submitted', self::SEAL_DEADLINE, '2026-11-05 09:59:59'],
            'cancelled' => ['cancelled', self::SEAL_DEADLINE, self::AFTER_DEADLINE],
            'rejected' => ['rejected', self::SEAL_DEADLINE, self::AFTER_DEADLINE],
            'draft' => ['draft', self::SEAL_DEADLINE, self::AFTER_DEADLINE],
        ];
    }

    #[DataProvider('refusedOpenings')]
    public function test_offers_stay_sealed_when_opening_is_not_allowed(string $status, ?string $deadline, string $now): void
    {
        $pr = $this->sealedRequisition($deadline, $status);
        $this->freezeClock($now);

        $this->actingAs($this->purchasing)
            ->post(route('purchasing.requisitions.open-offers', $pr))
            ->assertSessionHas('error');

        $this->assertTrue($pr->fresh()->hasSealedOffers());
        $this->assertSame([], $this->eventsOf($pr));
    }

    public function test_an_unsealed_requisition_cannot_be_opened(): void
    {
        $pr = $this->openRequisition('2026-11-01 10:00:00');

        $this->actingAs($this->purchasing)
            ->post(route('purchasing.requisitions.open-offers', $pr))
            ->assertSessionHas('error');

        $this->assertNull($pr->fresh()->offers_opened_at);
    }

    /** @return array<string, array{string}> */
    public static function otherRoles(): array
    {
        return ['admin' => ['admin'], 'finance' => ['finance'], 'qc' => ['qc'], 'ga' => ['ga'], 'supplier' => ['supplier']];
    }

    #[DataProvider('otherRoles')]
    public function test_only_purchasing_opens_offers(string $role): void
    {
        $pr = $this->sealedRequisition();
        $this->freezeClock(self::AFTER_DEADLINE);
        $actor = $role === 'supplier' ? $this->supplier : User::factory()->create(['role' => $role, 'is_active' => true]);

        $this->actingAs($actor)->post(route('purchasing.requisitions.open-offers', $pr))->assertForbidden();

        $this->assertTrue($pr->fresh()->hasSealedOffers());
    }

    public function test_a_deactivated_purchasing_user_cannot_open(): void
    {
        $pr = $this->sealedRequisition();
        $this->freezeClock(self::AFTER_DEADLINE);
        $gone = User::factory()->create(['role' => 'purchasing', 'is_active' => false]);

        $this->actingAs($gone)->post(route('purchasing.requisitions.open-offers', $pr));

        $this->assertTrue($pr->fresh()->hasSealedOffers());
    }

    public function test_no_link_can_open_offers(): void
    {
        $pr = $this->sealedRequisition();
        $this->freezeClock(self::AFTER_DEADLINE);

        $this->actingAs($this->purchasing)->get('/purchasing/requisitions/'.$pr->getRouteKey().'/open-offers')->assertStatus(405);

        $this->assertTrue($pr->fresh()->hasSealedOffers());
    }

    public function test_the_deadline_can_be_extended_until_the_offers_are_opened(): void
    {
        $pr = $this->sealedRequisition();
        $this->freezeClock(self::AFTER_DEADLINE);
        $seen = $pr->quotation_deadline_at->getTimestamp();

        $this->actingAs($this->purchasing)
            ->post(route('purchasing.requisitions.deadline.extend', $pr), [
                'deadline_date' => '2026-11-10', 'deadline_time' => '17:00', 'deadline_reason' => 'Waiting for one more', 'seen_deadline' => $seen,
            ])->assertSessionHas('success');
        $this->assertTrue($pr->fresh()->hasSealedOffers());

        $this->freezeClock('2026-11-11 03:00:00');
        $this->flushSession(); // days later: the first session would have idled out
        $this->actingAs($this->purchasing)->post(route('purchasing.requisitions.open-offers', $pr))->assertSessionHas('success');

        $this->actingAs($this->purchasing)
            ->post(route('purchasing.requisitions.deadline.extend', $pr), [
                'deadline_date' => '2026-11-20', 'deadline_time' => '17:00', 'deadline_reason' => 'Too late',
                'seen_deadline' => $pr->fresh()->quotation_deadline_at->getTimestamp(),
            ])->assertSessionHas('error', __('purchasing.sealed.extend_after_opening'));
        $this->assertSame('2026-11-10 10:00:00', $pr->fresh()->quotation_deadline_at->toDateTimeString());
    }

    // ─── Decisions ───

    /** @return array<string, array{string}> */
    public static function decisions(): array
    {
        return collect([
            'accept', 'reject', 'request revision', 'generate PO', 'save award', 'award and PO',
            'negotiation accept', 'negotiation reject', 'negotiation revision', 'counter offer', 'approval',
            'chat accept', 'chat reject', 'start chat',
        ])->mapWithKeys(fn (string $name) => [$name => [$name]])->all();
    }

    #[DataProvider('decisions')]
    public function test_every_decision_is_refused_while_sealed(string $decision): void
    {
        $pr = $this->sealedRequisition(self::SEAL_DEADLINE, 'bidding');
        ['quotation' => $quotation, 'thread' => $thread, 'conversation' => $conversation] = $this->negotiable($pr);
        // A passed deadline does not open anything.
        $this->freezeClock(self::AFTER_DEADLINE);
        $before = $this->decisionState($quotation);

        $response = $this->decide($decision, $pr, $quotation, $thread, $conversation);

        $message = str_contains((string) $response->headers->get('content-type'), 'json') ? $response->json('message') : session('error');
        $this->assertSame(__('purchasing.sealed.decision_blocked'), $message, $decision);
        $this->assertSame($before, $this->decisionState($quotation), $decision);
    }

    public function test_consolidating_and_generating_from_an_award_is_refused_while_sealed(): void
    {
        $pr = $this->sealedRequisition(self::SEAL_DEADLINE, 'bidding');
        $quotation = $this->markedQuotation($pr, $this->supplier);
        $line = $quotation->items->first();
        $award = PrItemAward::create([
            'pr_id' => $pr->id, 'pr_item_id' => $line->pr_item_id, 'quotation_id' => $quotation->id,
            'quotation_item_id' => $line->id, 'supplier_id' => $this->supplier->id, 'awarded_by' => $this->purchasing->id, 'awarded_at' => now(),
        ]);

        $this->actingAs($this->purchasing)->post(route('purchasing.purchase-orders.consolidate-awards.store'), [
            'award_ids' => [$award->getRouteKey()],
            'estimated_arrival' => '2026-12-31',
            'port_of_discharge' => 'TANJUNG_PRIOK',
            'confirm_port_of_discharge' => '1',
        ]);
        $this->assertSame(0, PurchaseOrder::query()->count());

        foreach ([
            fn () => app(PurchaseOrderGenerationService::class)->generateFromAwards([$award->id], $this->purchasing, ['port_of_discharge' => 'TANJUNG_PRIOK']),
            fn () => app(PrItemAwardService::class)->awardItem($pr->items->first(), $line, $this->purchasing),
        ] as $call) {
            try {
                $call();
                $this->fail('Sealed offers must not be awarded.');
            } catch (BusinessRuleException $exception) {
                $this->assertSame(__('purchasing.sealed.decision_blocked'), $exception->getMessage());
            }
        }
    }

    public function test_offers_can_be_accepted_once_opened(): void
    {
        $pr = $this->sealedRequisition(self::SEAL_DEADLINE, 'bidding');
        ['quotation' => $quotation] = $this->negotiable($pr);
        $this->freezeClock(self::AFTER_DEADLINE);
        $this->actingAs($this->purchasing)->post(route('purchasing.requisitions.open-offers', $pr))->assertSessionHas('success');

        $this->actingAs($this->purchasing)
            ->post(route('purchasing.quotations.accept', $quotation), ['expected_offer_version' => 1])
            ->assertSessionHasNoErrors()
            ->assertSessionMissing('error');

        $this->assertSame(Quotation::STATUS_ACCEPTED, $quotation->fresh()->status);
    }

    public function test_the_supplier_still_sees_their_own_offer(): void
    {
        $pr = $this->sealedRequisition();
        $pr->invitedSuppliers()->attach([$this->supplier->id => ['invited_at' => now()]]);
        $quotation = $this->markedQuotation($pr, $this->supplier);

        $this->actingAs($this->supplier)->get(route('supplier.quotations.show', $quotation))
            ->assertOk()
            ->assertSee(self::MARKERS[1]['terms']);
    }

    private function decide(string $decision, PurchaseRequisition $pr, Quotation $quotation, NegotiationThread $thread, Conversation $conversation): TestResponse
    {
        $this->actingAs($this->purchasing)->withHeader('Idempotency-Key', (string) Str::uuid());
        $version = ['expected_offer_version' => 1];
        $line = $quotation->items->first();
        $award = ['pr_id' => $pr->hash, 'awards' => [$line->pr_item_id => $line->id]];

        return match ($decision) {
            'accept' => $this->post(route('purchasing.quotations.accept', $quotation), $version),
            'reject' => $this->post(route('purchasing.quotations.reject', $quotation), $version + ['reviewer_notes' => 'No']),
            'request revision' => $this->post(route('purchasing.quotations.request-revision', $quotation), $version + ['revision_note' => 'Again']),
            'generate PO' => $this->post(route('purchasing.quotations.generate-po', $quotation), $version + ['port_of_discharge' => 'TANJUNG_PRIOK', 'confirm_port_of_discharge' => '1']),
            'save award' => $this->post(route('purchasing.comparison.save-awards'), $award + ['action' => 'save']),
            'award and PO' => $this->post(route('purchasing.comparison.save-awards'), $award + ['action' => 'generate_pos', 'port_of_discharge' => 'TANJUNG_PRIOK', 'confirm_port_of_discharge' => '1']),
            'negotiation accept' => $this->postJson(route('negotiations.decisions.store', $thread), $version + ['decision' => 'accept']),
            'negotiation reject' => $this->postJson(route('negotiations.decisions.store', $thread), $version + ['decision' => 'reject', 'note' => 'No']),
            'negotiation revision' => $this->postJson(route('negotiations.revision-requests.store', $thread), $version + ['note' => 'Again']),
            'counter offer' => $this->postJson(route('negotiations.counter-offers.store', $thread), $version + [
                'response_due_date' => BusinessTime::today()->addDays(2)->toDateString(),
                'note' => 'Counter', 'lines' => [['pr_item_id' => $line->pr_item_id, 'price_per_kg' => '2.0000']],
            ]),
            'approval' => $this->postJson(route('negotiations.approvals.store', $thread), $version + ['decision' => 'approve']),
            'chat accept' => $this->postJson(route('conversations.quick-action', $conversation), $version + ['action' => 'accept_quotation']),
            'chat reject' => $this->postJson(route('conversations.quick-action', $conversation), $version + ['action' => 'reject_quotation', 'note' => 'No']),
            'start chat' => $this->post(route('purchasing.conversations.start.pr', ['pr_id' => $pr, 'supplier_id' => $this->supplier])),
        };
    }

    // ─── Probing and background work ───

    public function test_grid_filters_cannot_probe_a_sealed_offer(): void
    {
        $pr = $this->sealedRequisition();
        $this->negotiable($pr);
        $this->markedQuotation($pr, $this->competitor, 2, Quotation::STATUS_ALL_UNAVAILABLE);
        $rows = fn (string $route, string $column, string $op, ?string $value): int => count($this->actingAs($this->purchasing)
            ->getJson(route($route, ['filters' => [$column => ['op' => $op, 'val' => $value]]]))
            ->assertOk()->json('data'));

        $this->assertSame(2, $rows('purchasing.quotations.grid-data', 'status', 'eq', 'submitted'));
        $this->assertSame(0, $rows('purchasing.quotations.grid-data', 'status', 'eq', 'all_unavailable'));
        $this->assertSame(0, $rows('purchasing.quotations.grid-data', 'currency', 'eq', 'USD'));
        $this->assertSame(0, $rows('purchasing.quotations.grid-data', 'items_count', 'gt', '0'));
        $this->assertSame(0, $rows('purchasing.quotations.grid-data', 'validity_period', 'eq', self::MARKERS[1]['validity']));
        $this->assertSame(0, $rows('purchasing.conversations.grid-data', 'total_amount', 'gt', '0'));
        $this->assertCount(0, $this->getJson(route('purchasing.quotations.grid-data', ['currency' => 'USD']))->assertOk()->json('data'));
    }

    public function test_the_material_zoom_counts_only_opened_or_unsealed_offers(): void
    {
        $pr = $this->sealedRequisition();
        $this->markedQuotation($pr, $this->supplier);
        $zoom = fn (User $viewer): int => count($this->actingAs($viewer)
            ->getJson(route('ui.lookups.index', ['entity' => 'supplier_materials']))
            ->assertOk()->json('rows'));

        $this->assertSame(0, $zoom($this->purchasing));
        $this->assertGreaterThan(0, $zoom($this->supplier));
    }

    public function test_the_document_chain_shows_a_sealed_quotation_without_state_or_link(): void
    {
        $pr = $this->sealedRequisition();
        $this->markedQuotation($pr, $this->supplier, 1, Quotation::STATUS_ALL_UNAVAILABLE);
        $node = fn (): array => collect($this->actingAs($this->purchasing)
            ->getJson(route('context-panel.show', ['import-pr', $pr->hash]))->assertOk()->json('nodes'))
            ->firstWhere('type', 'QUOTATION');

        $sealed = $node();
        $this->assertSame(__('status.quotation.submitted'), $sealed['status']);
        $this->assertNull($sealed['url']);

        $pr->forceFill(['offers_opened_at' => now(), 'offers_opened_by' => $this->purchasing->id])->save();
        $this->assertSame(__('status.quotation.all_unavailable'), $node()['status']);
    }

    public function test_the_expiry_job_posts_nothing_about_a_sealed_offer(): void
    {
        $negotiable = $this->negotiable($this->sealedRequisition());
        $this->freezeClock('2027-05-10 03:00:00');

        $this->artisan('negotiations:expire-due')->assertSuccessful();

        $this->assertSame('SUBMITTED', $negotiable['thread']->fresh()->status->value);
        $this->assertSame(0, $negotiable['conversation']->messages()->count());
    }

    public function test_no_turn_reminder_is_sent_for_a_sealed_offer(): void
    {
        $negotiable = $this->negotiable($this->sealedRequisition());
        NegotiationThread::whereKey($negotiable['thread']->id)->update(['turn_started_at' => now()->subDays(10)]);

        $this->artisan('sla:watchdog')->assertSuccessful();

        $this->assertDatabaseMissing('sla_escalation_logs', ['rule_key' => 'negotiation_turn_overdue']);
    }

    public function test_the_deadline_notice_says_the_sealed_offers_can_be_opened(): void
    {
        $pr = $this->sealedRequisition();
        $this->markedQuotation($pr, $this->supplier);
        // Counted like the others: a smaller number would tell that this one offers nothing.
        $this->markedQuotation($pr, $this->competitor, 2, Quotation::STATUS_ALL_UNAVAILABLE);
        $this->freezeClock(self::AFTER_DEADLINE);

        $this->artisan('sla:watchdog')->assertSuccessful();

        $notice = $this->purchasing->notifications()->where('data->event', 'sla.pr_quotation_deadline.closed')->sole();
        $this->assertSame(__('sla.notifications.pr_deadline_closed_sealed_body', ['number' => $pr->pr_number, 'count' => 2]), $notice->data['message']);
    }

    public function test_the_chat_drawer_does_not_call_a_sealed_offer_overdue(): void
    {
        $pr = $this->sealedRequisition();
        $negotiable = $this->negotiable($pr);
        NegotiationThread::whereKey($negotiable['thread']->id)->update(['turn' => 'BUYER', 'turn_started_at' => now()->subDays(10)]);
        $overdue = fn (): bool => ConversationPresenter::slaMeta(Conversation::findOrFail($negotiable['conversation']->id), $this->purchasing)['is_overdue'];

        $this->assertFalse($overdue());

        $pr->forceFill(['offers_opened_at' => now(), 'offers_opened_by' => $this->purchasing->id])->save();
        $this->assertTrue($overdue());
    }

    public function test_admin_sees_no_version_number_of_a_sealed_offer(): void
    {
        $pr = $this->sealedRequisition();
        $this->negotiable($pr);
        $rows = fn (array $filters = []): array => $this->actingAs($this->adminUser())
            ->getJson(route('admin.negotiations.grid-data', ['filters' => $filters]))->assertOk()->json('data');
        $probe = ['offer_version' => ['op' => 'gt', 'val' => '0']];

        $this->assertCount(1, $rows());
        $this->assertStringNotContainsString('v1', json_encode($rows()));
        $this->assertCount(0, $rows($probe));

        $pr->forceFill(['offers_opened_at' => now(), 'offers_opened_by' => $this->purchasing->id])->save();
        $this->assertStringContainsString('v1', json_encode($rows($probe)));
    }

    public function test_offer_versions_cannot_be_compared_while_sealed(): void
    {
        $pr = $this->sealedRequisition();
        $thread = $this->negotiable($pr)['thread'];
        $url = route('negotiations.versions.compare', [$thread, 'from' => 1, 'to' => 1]);

        $this->actingAs($this->purchasing)->getJson($url)->assertForbidden();

        $pr->forceFill(['offers_opened_at' => now(), 'offers_opened_by' => $this->purchasing->id])->save();
        $this->getJson($url)->assertOk();
    }

    public function test_ordinary_quotations_keep_their_sort_order(): void
    {
        $pr = $this->createRequisition([[]], 'submitted');
        foreach ([['all_unavailable', 'CNY'], ['accepted', 'IDR'], ['revision_requested', 'JPY'], ['submitted', 'USD']] as [$status, $currency]) {
            Quotation::create([
                'pr_id' => $pr->id, 'supplier_id' => $this->markedSupplier("Sort $status")->id, 'currency' => $currency,
                'exchange_rate_id' => $this->usdRate->id, 'status' => $status, 'submitted_at' => now(),
            ]);
        }
        $order = fn (string $column): array => array_map(
            static fn (array $row): string => $row['cells'][$column]['raw'],
            $this->actingAs($this->purchasing)->getJson(route('purchasing.quotations.grid-data', ['sort' => [['col' => $column, 'dir' => 'asc']]]))->assertOk()->json('data'),
        );

        $this->assertSame(['submitted', 'revision_requested', 'accepted', 'all_unavailable'], $order('status'));
        $this->assertSame(['USD', 'JPY', 'IDR', 'CNY'], $order('currency'));
    }

    // ─── Screens ───

    public function test_the_form_offers_the_seal_only_while_the_flag_is_on(): void
    {
        $this->createRequisition([[]]); // an open period, or the form redirects away
        foreach ([true, false] as $enabled) {
            config(['procurement.sealed_bidding_enabled' => $enabled]);
            foreach ([true, false] as $flush) {
                config(['ui.flush_layout_enabled' => $flush]);
                $response = $this->actingAs($this->purchasing)->get(route('purchasing.requisitions.create'))->assertOk();
                $enabled
                    ? $response->assertSee('name="is_sealed" value="0"', false)->assertSee('id="is_sealed"', false)
                    : $response->assertDontSee('name="is_sealed"', false);
            }
        }
    }

    public function test_a_copy_starts_unsealed_and_a_submitted_choice_is_shown_as_fixed(): void
    {
        $pr = $this->sealedRequisition(status: 'rejected');
        $pr->forceFill(['pr_number' => 'REQ/11/2026/001'])->save();

        $edit = $this->actingAs($this->purchasing)->get(route('purchasing.requisitions.edit', $pr))->assertOk();
        $edit->assertSee(__('purchasing.sealed.chosen_locked'))->assertDontSee('name="is_sealed"', false);

        $copy = $this->get(route('purchasing.requisitions.create', ['duplicate' => $pr->hash]))->assertOk()->getContent();
        $this->assertStringContainsString('id="is_sealed"', $copy);
        $this->assertDoesNotMatchRegularExpression('/id="is_sealed"[^>]*\schecked/s', $copy);
    }

    public function test_the_requisition_page_says_when_offers_can_be_opened_and_offers_the_button_then(): void
    {
        $pr = $this->sealedRequisition();

        $beforeOffersHtml = $this->actingAs($this->purchasing)->get(route('purchasing.requisitions.show', $pr))->assertOk()->getContent();
        $cancelPos = strpos($beforeOffersHtml, 'id="btn-cancel-pr"');
        $openPos = strpos($beforeOffersHtml, 'data-ui-modal-open="#openOffersDialog"');
        $this->assertNotFalse($cancelPos);
        $this->assertNotFalse($openPos);
        $this->assertLessThan($openPos, $cancelPos, 'Destructive Cancel PR must appear before Primary Open Offers.');

        $sealedQuotation = $this->markedQuotation($pr, $this->supplier);

        $early = $this->actingAs($this->purchasing)->get(route('purchasing.requisitions.show', $pr))->assertOk();
        $early->assertSee(__('purchasing.sealed.open_button'))->assertDontSee('id="openOffersDialog"', false);
        $this->assertMatchesRegularExpression('/<button(?=[^>]*data-ui-modal-open="#openOffersDialog")[^>]*\sdisabled/s', $early->getContent());
        $early->assertSee('05 Nov 2026');

        $sealedHtml = $this->actingAs($this->purchasing)->get(route('purchasing.quotations.show', $sealedQuotation))->assertOk()->getContent();
        $this->assertStringContainsString('WIB', $sealedHtml);
        $this->assertMatchesRegularExpression('/ui-status-chip--neutral[^>]*>.*?<svg/s', $sealedHtml);

        $this->freezeClock(self::AFTER_DEADLINE);
        $this->flushSession(); // days passed: the old session would be idle
        $ready = $this->actingAs($this->purchasing)->get(route('purchasing.requisitions.show', $pr))->assertOk();
        $ready->assertSee('id="openOffersDialog"', false)->assertSee(__('purchasing.sealed.ready'))
            ->assertSee(__('purchasing.sealed.open_effect', ['count' => 1]));
        $this->assertDoesNotMatchRegularExpression('/<button(?=[^>]*data-ui-modal-open="#openOffersDialog")[^>]*\sdisabled/s', $ready->getContent());

        $this->post(route('purchasing.requisitions.open-offers', $pr))->assertSessionHas('success');
        $this->get(route('purchasing.requisitions.show', $pr))->assertOk()
            ->assertDontSee('#openOffersDialog', false)
            ->assertDontSee('extendDeadlineDialog', false)
            ->assertSee($this->purchasing->name);
    }

    public function test_an_unsealed_requisition_page_says_nothing_about_sealing(): void
    {
        $pr = $this->openRequisition(self::SEAL_DEADLINE);

        $this->actingAs($this->purchasing)->get(route('purchasing.requisitions.show', $pr))->assertOk()
            ->assertDontSee('sealedOffersState', false)->assertDontSee('openOffersDialog', false);
        $this->actingAs($this->supplier)->get(route('supplier.requests.show', $pr))->assertOk()
            ->assertDontSee(__('procurement.sealed.supplier_notice'));
    }

    public function test_the_supplier_is_told_the_offer_stays_hidden_until_opened(): void
    {
        $pr = $this->sealedRequisition();
        $pr->invitedSuppliers()->attach([$this->supplier->id => ['invited_at' => now()]]);

        foreach (['supplier.requests.show', 'supplier.quotations.create'] as $route) {
            $this->actingAs($this->supplier)->get(route($route, $pr))->assertOk()
                ->assertSee(__('procurement.sealed.supplier_notice'));
        }
    }

    /** @return array<string, mixed> */
    private function decisionState(Quotation $quotation): array
    {
        return [
            'status' => (string) $quotation->fresh()->status,
            'awards' => PrItemAward::query()->count(),
            'orders' => PurchaseOrder::query()->count(),
            'versions' => DB::table('negotiation_offer_versions')->count(),
            'messages' => DB::table('messages')->count(),
            'audit' => DB::table('negotiation_audit_events')->count(),
            'conversations' => Conversation::query()->count(),
        ];
    }

    private function sealedDraftWithItems(): PurchaseRequisition
    {
        $this->actingAs($this->purchasing)
            ->post(route('purchasing.requisitions.store'), $this->sealedPayload('draft'))
            ->assertSessionHasNoErrors();

        return PurchaseRequisition::query()->sole();
    }

    /**
     * @param  array<string, mixed>  $extra
     * @return array<string, mixed>
     */
    private function sealedPayload(string $action, bool $withDeadline = true, array $extra = []): array
    {
        $payload = $this->prPayload($action, array_merge(
            ['is_sealed' => '1'],
            $withDeadline ? ['quotation_deadline_date' => '2026-11-05', 'quotation_deadline_time' => '17:00'] : [],
            $extra,
        ));

        return array_filter($payload, static fn (mixed $value): bool => $value !== null);
    }
}
