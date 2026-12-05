<?php

namespace Tests\Feature\Ga;

use App\Http\Requests\Export\Filters\AdvanceMonitoringFilters;
use App\Models\Department;
use App\Models\GaClaim;
use App\Services\Ga\GaAdvanceSettlementService;
use App\Support\BusinessTime;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\Support\GaAdvanceFixtures;
use Tests\TestCase;

/** Finance Advance Payment monitoring page: access, queues, filters, totals and query shape. */
class AdvanceMonitoringPageTest extends TestCase
{
    use GaAdvanceFixtures;
    use RefreshDatabase;

    private const ROUTE = 'finance.ga-claims.advances.index';

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('private');
        $this->bootAdvanceFixtures();
    }

    public function test_only_finance_and_admin_can_open_the_monitoring_page(): void
    {
        $this->actingAs($this->advanceFinance)->get(route(self::ROUTE))->assertOk()->assertSee(__('ga.monitoring.title'));
        $this->actingAs($this->advanceUser('admin'))->get(route(self::ROUTE))->assertOk();

        foreach (['purchasing', 'ga', 'qc', 'employee', 'supplier'] as $role) {
            $this->actingAs($this->advanceUser($role))->get(route(self::ROUTE))->assertForbidden();
        }
    }

    public function test_each_queue_lists_the_advances_in_its_settlement_state_with_counts(): void
    {
        $settlements = app(GaAdvanceSettlementService::class);
        [$openUser] = $this->advanceEmployee('Citra Open');
        $open = $this->disbursedAdvance($openUser);
        [$submittedUser] = $this->advanceEmployee('Eka Submitted');
        $submitted = $this->disbursedAdvance($submittedUser);
        $this->submitSettlement($submittedUser, $submitted, '750000');
        [$settledUser] = $this->advanceEmployee('Gita Settled');
        $settled = $this->disbursedAdvance($settledUser);
        $this->submitSettlement($settledUser, $settled, '1000000.00');
        $settlements->verify($this->advanceFinance, $settled, true);
        [$pendingUser] = $this->advanceEmployee('Ani Pending');
        $pending = $this->requestAdvance($pendingUser);

        $response = $this->actingAs($this->advanceFinance)->get(route(self::ROUTE));
        $response->assertOk()
            ->assertSee($open->claim_number)
            ->assertSee($open->paymentVoucher->voucher_number)
            ->assertDontSee($submitted->claim_number)
            ->assertDontSee($settled->claim_number)
            ->assertDontSee($pending->claim_number)
            ->assertViewHas('queue', AdvanceMonitoringFilters::QUEUE_NEEDS_SETTLEMENT)
            ->assertViewHas('queueCounts', [
                AdvanceMonitoringFilters::QUEUE_NEEDS_SETTLEMENT => 1,
                AdvanceMonitoringFilters::QUEUE_AWAITING_FINANCE => 1,
                AdvanceMonitoringFilters::QUEUE_AWAITING_SHORTFALL_PAYMENT => 0,
                AdvanceMonitoringFilters::QUEUE_NOT_DISBURSED => 1,
                AdvanceMonitoringFilters::QUEUE_SETTLED => 1,
                AdvanceMonitoringFilters::QUEUE_ALL => 4,
            ])
            ->assertViewHas('totalAmount', '1000000.00');

        $this->actingAs($this->advanceFinance)->get(route(self::ROUTE, ['queue' => AdvanceMonitoringFilters::QUEUE_SETTLED]))
            ->assertOk()
            ->assertSee($settled->claim_number)
            ->assertSee(__('ga.monitoring.difference.balanced'))
            ->assertDontSee($open->claim_number);

        $this->actingAs($this->advanceFinance)->get(route(self::ROUTE, ['queue' => AdvanceMonitoringFilters::QUEUE_ALL]))
            ->assertOk()
            ->assertSee($pending->claim_number)
            ->assertSee($submitted->claim_number);
    }

    public function test_department_category_search_and_overdue_filters_narrow_the_queue(): void
    {
        // Travel before signing in: moving the clock mid-session trips the idle-session timeout.
        $this->travelTo(BusinessTime::parseDate('2026-12-10')->setTime(9, 0));
        $finance = Department::create(['name' => 'Finance Ops', 'is_active' => true]);
        $finance->update(['head_employee_id' => $this->advanceDepartment->head_employee_id]);
        [$salesUser] = $this->advanceEmployee('Rina Sales');
        $sales = $this->disbursedAdvance($salesUser, GaClaim::ADVANCE_PERSONAL, transferDate: '2026-11-01');
        [$opsUser] = $this->advanceEmployee('Bayu Ops', $finance);
        $ops = $this->disbursedAdvance($opsUser, GaClaim::ADVANCE_ENTERTAINMENT, transferDate: '2026-11-28');

        $this->actingAs($this->advanceFinance);
        $this->get(route(self::ROUTE, ['department' => $finance->hash]))->assertOk()->assertSee($ops->claim_number)->assertDontSee($sales->claim_number);
        $this->get(route(self::ROUTE, ['category' => GaClaim::ADVANCE_PERSONAL]))->assertOk()->assertSee($sales->claim_number)->assertDontSee($ops->claim_number);
        $this->get(route(self::ROUTE, ['q' => 'Bayu']))->assertOk()->assertSee($ops->claim_number)->assertDontSee($sales->claim_number);
        $this->get(route(self::ROUTE, ['disbursed_from' => '2026-11-20']))->assertOk()->assertSee($ops->claim_number)->assertDontSee($sales->claim_number);

        $this->get(route(self::ROUTE, ['overdue' => 1]))->assertOk()->assertSee($sales->claim_number)->assertDontSee($ops->claim_number)
            ->assertSee(__('ga.advance.overdue_badge', ['days' => 14]));
    }

    public function test_department_filter_rejects_raw_ids_and_unknown_hashes(): void
    {
        $this->actingAs($this->advanceFinance);
        $this->get(route(self::ROUTE, ['department' => (string) $this->advanceDepartment->id]))->assertNotFound();
        $this->get(route(self::ROUTE, ['department' => 'not-a-hash']))->assertNotFound();
        $this->get(route(self::ROUTE, ['queue' => 'bogus']))->assertSessionHasErrors('queue');
    }

    public function test_server_tabs_fragment_swaps_the_table_and_refreshes_the_nav(): void
    {
        [$user] = $this->advanceEmployee('Citra Open');
        $open = $this->disbursedAdvance($user);

        $this->actingAs($this->advanceFinance)
            ->get(route(self::ROUTE, ['queue' => AdvanceMonitoringFilters::QUEUE_NEEDS_SETTLEMENT]), ['X-Adasi-Server-Tabs' => '1'])
            ->assertOk()
            ->assertHeader('Cache-Control', 'no-store, private')
            ->assertJsonPath('tab', AdvanceMonitoringFilters::QUEUE_NEEDS_SETTLEMENT)
            ->assertJson(fn ($json) => $json->where('html', fn ($html) => str_contains($html, $open->claim_number))
                ->where('nav', fn ($nav) => str_contains($nav, 'data-server-tab'))
                ->etc());
    }

    public function test_claim_lists_show_the_advance_state_so_a_disbursed_advance_is_not_read_as_finished(): void
    {
        $this->travelTo(BusinessTime::parseDate('2026-12-01')->setTime(9, 0));
        [$employeeUser] = $this->advanceEmployee('Citra Open');
        $this->disbursedAdvance($employeeUser, transferDate: '2026-11-28');
        $note = __('ga.advance.state.open').' · '.__('ga.advance.days_open', ['days' => 3]);

        $this->actingAs($this->advanceFinance)->get(route('finance.payment-vouchers.index', ['tab' => 'claims']))
            ->assertOk()->assertSee($note);
        $this->actingAs($employeeUser)->get(route('employee.claims.index'))
            ->assertOk()->assertSee($note);
    }

    public function test_query_count_does_not_grow_with_the_number_of_rows(): void
    {
        foreach (['Ani', 'Budi'] as $name) {
            [$user] = $this->advanceEmployee($name);
            $this->disbursedAdvance($user);
        }
        $this->actingAs($this->advanceFinance)->get(route(self::ROUTE))->assertOk();
        $before = $this->countQueries(fn () => $this->get(route(self::ROUTE))->assertOk());

        foreach (['Citra', 'Dedi', 'Eka'] as $name) {
            [$user] = $this->advanceEmployee($name);
            $this->disbursedAdvance($user);
        }
        $after = $this->countQueries(fn () => $this->get(route(self::ROUTE))->assertOk());

        $this->assertSame($before, $after, 'Rendering more advances must not add queries (N+1).');
    }

    private function countQueries(callable $request): int
    {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $request();
        $count = count(DB::getQueryLog());
        DB::disableQueryLog();

        return $count;
    }
}
