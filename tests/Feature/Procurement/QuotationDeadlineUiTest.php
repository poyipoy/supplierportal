<?php

namespace Tests\Feature\Procurement;

use App\Models\PrBiddingEvent;
use App\Models\PurchaseRequisition;
use App\Models\Quotation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The deadline is readable without JavaScript on every screen that lists or
 * answers a requisition; the closed state is said in words.
 */
class QuotationDeadlineUiTest extends TestCase
{
    use QuotationDeadlineFixtures;
    use RefreshDatabase;

    /** 9 November 2026 17:00 WIB. */
    private const DEADLINE = '2026-11-09 10:00:00';

    protected function setUp(): void
    {
        parent::setUp();
        $this->freezeClock();
        $this->setUpProcurementActors();
        $this->seedMaterials();
    }

    public function test_the_pr_forms_have_the_fields_and_prefill_only_the_edited_draft(): void
    {
        $draft = $this->openRequisition(self::DEADLINE, 'draft', invite: false);
        $draft->forceFill(['created_by' => $this->purchasing->id])->save();

        foreach ([true, false] as $flush) {
            config(['ui.flush_layout.enabled' => $flush]);

            $create = $this->actingAs($this->purchasing)->get(route('purchasing.requisitions.create'))->assertOk()->getContent();
            $this->assertStringContainsString('name="quotation_deadline_date"', $create);
            $this->assertStringContainsString('name="quotation_deadline_time"', $create);

            $edit = $this->get(route('purchasing.requisitions.edit', $draft))->assertOk()->getContent();
            $this->assertStringContainsString('value="2026-11-09"', $edit, 'flush: '.(int) $flush);
            $this->assertStringContainsString('value="17:00"', $edit);

            $copy = $this->get(route('purchasing.requisitions.create', ['duplicate' => $draft->getRouteKey()]))->assertOk()->getContent();
            $this->assertStringNotContainsString('value="2026-11-09"', $copy, 'A copy starts without a deadline.');
        }
    }

    public function test_purchasing_sees_the_deadline_history_and_can_open_the_extend_dialog(): void
    {
        $pr = $this->openRequisition(self::DEADLINE);
        PrBiddingEvent::create([
            'pr_id' => $pr->id, 'event' => PrBiddingEvent::DEADLINE_EXTENDED, 'actor_id' => $this->purchasing->id,
            'reason' => 'Holiday <script>alert(1)</script>',
            'payload' => ['deadline' => '2026-11-09T10:00:00Z', 'previous' => '2026-11-05T10:00:00Z'],
        ]);

        $html = $this->actingAs($this->purchasing)->get(route('purchasing.requisitions.show', $pr))->assertOk()->getContent();

        $this->assertStringContainsString('datetime="2026-11-09T10:00:00Z"', $html);
        $this->assertStringContainsString('data-ui-modal-open="#extendDeadlineDialog"', $html);
        $this->assertStringContainsString('ui-native-dialog ui-infor-dialog', $html);
        $this->assertStringContainsString('ui-infor-dialog__commands', $html);
        $this->assertStringContainsString('ui-infor-dialog__statusbar', $html);
        $this->assertStringContainsString(route('purchasing.requisitions.deadline.extend', $pr), $html);
        $this->assertStringContainsString('name="seen_deadline" value="'.$pr->quotation_deadline_at->getTimestamp().'"', $html);
        $this->assertStringContainsString('Holiday &lt;script&gt;', $html);
        $this->assertStringNotContainsString('<script>alert(1)</script>', $html);
    }

    public function test_the_extend_action_is_offered_only_where_it_works(): void
    {
        $draft = $this->openRequisition(self::DEADLINE, 'draft');
        $this->actingAs($this->purchasing)->get(route('purchasing.requisitions.show', $draft))
            ->assertOk()->assertDontSee('extendDeadlineDialog', false);

        $pr = $this->openRequisition(self::DEADLINE);
        $this->actingAs($this->adminUser())->get(route('admin.requisitions.show', $pr))
            ->assertOk()->assertDontSee('extendDeadlineDialog', false);
    }

    public function test_suppliers_read_the_deadline_and_the_time_left_without_javascript(): void
    {
        $pr = $this->openRequisition(self::DEADLINE);

        foreach (['supplier.requests.show', 'supplier.quotations.create'] as $route) {
            $html = $this->actingAs($this->supplier)->get(route($route, $pr))->assertOk()->getContent();
            $this->assertStringContainsString('data-quotation-deadline', $html, $route);
            $this->assertStringContainsString('datetime="2026-11-09T10:00:00Z"', $html);
            $this->assertStringContainsString('WIB', $html);
            $this->assertStringContainsString('7 days 7 hours', $html);
        }
    }

    public function test_a_closed_requisition_says_so_and_offers_no_late_submit_copy_to_revisions(): void
    {
        $pr = $this->openRequisition('2026-11-02 02:00:00');

        $html = $this->actingAs($this->supplier)->get(route('supplier.quotations.create', $pr))->assertOk()->getContent();
        $this->assertMatchesRegularExpression('/data-deadline-remaining>'.preg_quote(__('procurement.deadline.closed'), '/').'</', $html);
        $this->assertMatchesRegularExpression('/id="quotationDeadlineReason"[^>]*>'.preg_quote(__('procurement.deadline.closed_reason'), '/').'</', $html);
        $this->assertStringContainsString('data-deadline-lock="#btnSubmitQuotation"', $html);

        $open = $this->get(route('supplier.quotations.create', $this->openRequisition(self::DEADLINE)))->assertOk()->getContent();
        $this->assertMatchesRegularExpression('/id="quotationDeadlineReason"[^>]*><\/p>/', $open);

        $this->createQuotation($pr, status: Quotation::STATUS_REVISION_REQUESTED);
        $this->get(route('supplier.quotations.create', $pr))
            ->assertOk()->assertDontSee('data-deadline-lock', false);
    }

    public function test_the_default_regional_preference_shows_business_time_with_its_zone(): void
    {
        $pr = $this->openRequisition(self::DEADLINE);
        PrBiddingEvent::create([
            'pr_id' => $pr->id, 'event' => PrBiddingEvent::DEADLINE_SET, 'actor_id' => $this->purchasing->id,
            'payload' => ['deadline' => '2026-11-09T10:00:00Z', 'previous' => null],
        ]);
        $shown = '09 Nov 2026 17:00 WIB';

        foreach (['supplier.requests.show', 'supplier.quotations.create', 'supplier.dashboard'] as $route) {
            $this->actingAs($this->supplier)
                ->get(route($route, $route === 'supplier.dashboard' ? [] : $pr))
                ->assertOk()->assertSee($shown);
        }
        $this->assertSame($shown, $this->getJson(route('supplier.quotations.availability', $pr))->assertOk()->json('deadline_label'));
        $this->assertSame($shown, $this->getJson(route('supplier.requests.grid-data'))->json('data.0.cells.quotation_deadline_at.formatted'));

        $html = $this->actingAs($this->purchasing)->get(route('purchasing.requisitions.show', $pr))->assertOk()->getContent();
        $this->assertStringContainsString($shown, $html);
        $this->assertStringContainsString('09 Nov 2026, 17:00 WIB', $html, 'history');
        $this->assertSame($shown, $this->getJson(route('purchasing.requisitions.grid-data'))->json('data.0.cells.quotation_deadline_at.formatted'));
    }

    public function test_both_languages_render_the_time_left(): void
    {
        $pr = $this->openRequisition(self::DEADLINE);
        $this->supplier->preference()->create([...config('user_preferences.defaults'), 'locale' => 'id']);

        $this->actingAs($this->supplier)->get(route('supplier.requests.show', $pr))
            ->assertOk()->assertSee('7 hari 7 jam');
    }

    public function test_the_supplier_dashboard_lists_open_requests_by_nearest_deadline(): void
    {
        $later = $this->openRequisition('2026-11-20 10:00:00');
        $sooner = $this->openRequisition('2026-11-04 10:00:00');
        $legacy = $this->openRequisition(null);
        $closed = $this->openRequisition('2026-11-02 02:00:00');

        $response = $this->actingAs($this->supplier)->get(route('supplier.dashboard'))->assertOk();

        $this->assertSame(
            [$sooner->id, $later->id, $legacy->id],
            $response->viewData('prBelumRespons')->pluck('id')->all(),
        );
        $this->assertSame(3, $response->viewData('belumDirespons'));
        $response->assertSee('datetime="2026-11-04T10:00:00Z"', false)->assertDontSee($closed->pr_number);
    }

    public function test_the_requisition_grids_sort_and_filter_by_deadline_on_the_server(): void
    {
        $later = $this->openRequisition('2026-11-20 10:00:00');
        $sooner = $this->openRequisition('2026-11-04 10:00:00');
        $none = $this->openRequisition(null);

        foreach ([['purchasing.requisitions.grid-data', $this->purchasing], ['supplier.requests.grid-data', $this->supplier]] as [$route, $actor]) {
            $ids = fn (array $query) => collect($this->actingAs($actor)->getJson(route($route, $query))->assertOk()->json('data'))->pluck('id')->all();

            $this->assertSame(
                [$sooner->getRouteKey(), $later->getRouteKey(), $none->getRouteKey()],
                $ids(['sort' => [['col' => 'quotation_deadline_at', 'dir' => 'asc']]]),
                $route,
            );
            $this->assertSame(
                [$later->getRouteKey(), $sooner->getRouteKey(), $none->getRouteKey()],
                $ids(['sort' => [['col' => 'quotation_deadline_at', 'dir' => 'desc']]]),
            );
            $this->assertSame(
                [$sooner->getRouteKey()],
                $ids(['filters' => ['quotation_deadline_at' => ['op' => 'eq', 'val' => '2026-11-04']]]),
            );
        }
    }

    public function test_a_removed_supplier_cannot_learn_the_deadline_by_polling_sorting_or_filtering(): void
    {
        $removed = $this->openRequisition('2026-11-04 10:00:00');
        $removed->allInvitedSuppliers()->updateExistingPivot($this->supplier->id, ['cancelled_at' => now()]);
        $open = $this->openRequisition('2026-11-20 10:00:00');
        $removed->forceFill(['period_id' => $open->period_id])->save();
        $this->actingAs($this->supplier);

        $this->getJson(route('supplier.quotations.availability', $removed))
            ->assertOk()->assertJsonPath('deadline_at', null)->assertJsonPath('deadline_label', null);

        $feeds = [
            route('supplier.requests.grid-data'),
            route('supplier.quotations.period.grid-data', $open->period_id),
        ];
        foreach ($feeds as $url) {
            $ids = fn (array $query) => collect($this->getJson($url.'?'.http_build_query($query))->assertOk()->json('data'))->pluck('id')->all();

            $this->assertSame([], $ids(['filters' => ['quotation_deadline_at' => ['op' => 'eq', 'val' => '2026-11-04']]]), $url);
            $this->assertSame(
                [$open->getRouteKey(), $removed->getRouteKey()],
                $ids(['sort' => [['col' => 'quotation_deadline_at', 'dir' => 'asc']]]),
                'A hidden deadline sorts with the empty ones.',
            );
        }
    }

    public function test_an_old_draft_deadline_does_not_block_saving_the_draft_in_the_browser(): void
    {
        $draft = $this->openRequisition('2026-10-20 10:00:00', 'draft', invite: false);
        $draft->forceFill(['created_by' => $this->purchasing->id])->save();

        $html = $this->actingAs($this->purchasing)->get(route('purchasing.requisitions.edit', $draft))->assertOk()->getContent();

        // The stored day stays inside the picker's range; submitting it is still refused by the server.
        $this->assertStringContainsString('min="2026-10-20"', $html);
    }

    public function test_a_copy_of_a_requisition_never_inherits_its_deadline(): void
    {
        $source = $this->openRequisition('2026-11-02 02:00:00');

        $this->actingAs($this->purchasing)
            ->get(route('purchasing.requisitions.create', ['duplicate' => $source->getRouteKey()]))
            ->assertOk()->assertDontSee('value="2026-11-02"', false);
        $this->assertSame(1, PurchaseRequisition::count());
    }
}
