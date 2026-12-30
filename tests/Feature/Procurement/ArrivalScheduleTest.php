<?php

namespace Tests\Feature\Procurement;

use App\Models\BusinessHoliday;
use App\Models\ExchangeRate;
use App\Models\Menu;
use App\Models\Period;
use App\Models\PrItem;
use App\Models\PurchaseOrder;
use App\Models\PurchaseRequisition;
use App\Models\Quotation;
use App\Models\QuotationItem;
use App\Models\Shipment;
use App\Models\ShipmentItem;
use App\Models\Supplier;
use App\Models\User;
use App\Models\UserMenuOverride;
use App\Services\MenuAccess\MenuAccessService;
use App\Support\Grid\TableViewRegistry;
use DOMDocument;
use DOMXPath;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/** UX-03: read-only Infor LN 360 KPI strip + server-mode AG Grid + arrival calendar for both Import portals. */
class ArrivalScheduleTest extends TestCase
{
    use RefreshDatabase;

    private const TODAY = '2026-10-28';

    private User $purchasing;

    private User $supplier;

    private User $otherSupplier;

    private QuotationItem $line;

    private int $sequence = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(self::TODAY.' 03:00:00');
        $this->purchasing = User::factory()->create(['role' => 'purchasing']);
        $this->supplier = User::factory()->create(['role' => 'supplier', 'name' => 'Alpha Contact']);
        $this->otherSupplier = User::factory()->create(['role' => 'supplier', 'name' => 'Beta Contact']);
        Supplier::create(['user_id' => $this->supplier->id, 'company_name' => 'Alpha Steel Works']);
        $rate = ExchangeRate::create(['currency' => 'USD', 'rate_to_idr' => 16000, 'valid_from' => '2025-01-01', 'created_by' => $this->purchasing->id]);
        $period = Period::create(['name' => 'Arrivals', 'month' => 10, 'year' => 2026, 'status' => 'open', 'created_by' => $this->purchasing->id]);
        $pr = PurchaseRequisition::create(['period_id' => $period->id, 'created_by' => $this->purchasing->id, 'pr_number' => 'REQ/ARR/1', 'status' => 'bidding']);
        $item = PrItem::create(['pr_id' => $pr->id, 'material_name' => 'SCM440', 'quantity' => 10, 'shape' => 'Flat', 'thickness' => 10, 'width' => 100, 'length' => 200, 'weight_needed' => 5]);
        $quotation = Quotation::create(['pr_id' => $pr->id, 'supplier_id' => $this->supplier->id, 'currency' => 'USD', 'exchange_rate_id' => $rate->id, 'status' => 'accepted', 'submitted_at' => now()]);
        $this->line = $quotation->items()->create(['pr_item_id' => $item->id, 'is_available' => true, 'price_per_kg' => 7319.73, 'amount' => 98765.43, 'available_qty' => 10]);
    }

    public function test_only_purchasing_and_import_suppliers_reach_their_own_page_and_grid_endpoints(): void
    {
        $purchasingRoutes = [
            'purchasing.arrival-schedule.index',
            'purchasing.arrival-schedule.po.grid-data',
            'purchasing.arrival-schedule.shipment.grid-data',
        ];
        $supplierRoutes = [
            'supplier.arrival-schedule.index',
            'supplier.arrival-schedule.po.grid-data',
            'supplier.arrival-schedule.shipment.grid-data',
        ];

        $this->get(route('purchasing.arrival-schedule.index'))->assertRedirect(route('login'));
        $this->getJson(route('purchasing.arrival-schedule.po.grid-data'))->assertUnauthorized();
        $this->getJson(route('supplier.arrival-schedule.shipment.grid-data'))->assertUnauthorized();

        foreach ($purchasingRoutes as $r) {
            $this->actingAs($this->purchasing)->get(route($r))->assertOk();
            $this->actingAs($this->supplier)->get(route($r))->assertForbidden();
        }
        foreach ($supplierRoutes as $r) {
            $this->actingAs($this->supplier)->get(route($r))->assertOk();
            $this->actingAs($this->purchasing)->get(route($r))->assertForbidden();
        }

        $localOnly = User::factory()->create(['role' => 'supplier']);
        $localOnly->supplierScopes()->delete();
        $localOnly->supplierScopes()->create(['scope' => 'local']);
        foreach ($supplierRoutes as $r) {
            $this->actingAs($localOnly)->get(route($r))->assertForbidden();
        }

        foreach (['finance', 'qc', 'ga', 'admin', 'employee'] as $role) {
            $user = User::factory()->create(['role' => $role]);
            foreach ([...$purchasingRoutes, ...$supplierRoutes] as $r) {
                $this->actingAs($user)->get(route($r))->assertForbidden();
            }
        }
    }

    public function test_po_360_kpis_and_grid_group_open_orders_and_support_due_days_sort_and_filter(): void
    {
        $past = '2026-10-20';
        $dueLate = $this->po(['estimated_arrival' => $past]);
        $partial = $this->po(['estimated_arrival' => $past, 'actual_arrival' => $past], shipment: ['status' => 'arrived', 'actual_arrival_date' => $past]);
        $flagged = $this->po(['status' => 'overdue', 'estimated_arrival' => null]);
        $legacyArrived = $this->po(['estimated_arrival' => $past, 'actual_arrival' => $past]);
        $future = $this->po(['estimated_arrival' => '2026-11-10']);
        $dueSoon = $this->po(['estimated_arrival' => '2026-11-02']);
        $today = $this->po(['estimated_arrival' => self::TODAY]);
        $noEstimate = $this->po(['estimated_arrival' => null]);
        $qc = $this->po(['status' => 'waiting_qc', 'estimated_arrival' => $past, 'actual_arrival' => $past]);
        $claim = $this->po(['status' => 'claim_needed', 'estimated_arrival' => $past, 'actual_arrival' => $past]);
        $this->po(['status' => 'completed', 'estimated_arrival' => $past, 'actual_arrival' => $past]);
        $cancelled = $this->po(['status' => 'cancelled', 'estimated_arrival' => $past]);
        $deleted = $this->po(['estimated_arrival' => $past]);
        $deleted->delete();

        $page = $this->page($this->purchasing);
        $this->assertSame(10, $this->kpiCount($page, 'all_open'));
        $this->assertSame(3, $this->kpiCount($page, 'overdue'));
        $this->assertSame(2, $this->kpiCount($page, 'due_7_days'));
        $this->assertSame(5, $this->kpiCount($page, 'active'));
        $this->assertSame(1, $this->kpiCount($page, 'waiting_qc'));
        $this->assertSame(1, $this->kpiCount($page, 'claim_needed'));
        $this->assertSame(1, $this->completedTotal($page));

        $overdueRows = $this->gridRows($this->purchasing, 'po', ['bucket' => 'overdue']);
        $this->assertEqualsCanonicalizing(
            PurchaseOrder::whereOverdue(PurchaseOrder::query())->pluck('po_number')->all(),
            $this->rowNumbers($overdueRows, 'po_number'),
        );
        $this->assertEqualsCanonicalizing([$dueLate->po_number, $partial->po_number, $flagged->po_number], $this->rowNumbers($overdueRows, 'po_number'));

        $activeRows = $this->gridRows($this->purchasing, 'po', ['bucket' => 'active']);
        $this->assertSame(
            [$legacyArrived->po_number, $today->po_number, $dueSoon->po_number, $future->po_number, $noEstimate->po_number],
            $this->rowNumbers($activeRows, 'po_number'),
            'Earliest estimate first, no estimate last, and no overdue order repeats here.',
        );
        $this->assertSame([$qc->po_number], $this->rowNumbers($this->gridRows($this->purchasing, 'po', ['bucket' => 'waiting_qc']), 'po_number'));
        $this->assertSame([$claim->po_number], $this->rowNumbers($this->gridRows($this->purchasing, 'po', ['bucket' => 'claim_needed']), 'po_number'));
        $this->assertSame([$today->po_number, $dueSoon->po_number], $this->rowNumbers($this->gridRows($this->purchasing, 'po', ['bucket' => 'due_7_days']), 'po_number'));

        $allNumbers = $this->rowNumbers($this->gridRows($this->purchasing, 'po'), 'po_number');
        $this->assertNotContains($cancelled->po_number, $allNumbers);
        $this->assertNotContains($deleted->po_number, $allNumbers);

        $byNumber = collect($overdueRows)->merge($activeRows)->keyBy(fn (array $row) => $row['cells']['po_number']['raw']);
        $this->assertSame('8 days late', $byNumber[$dueLate->po_number]['cells']['due_days']['label']);
        $this->assertSame('clock-alert', $byNumber[$dueLate->po_number]['cells']['due_days']['icon']);
        $this->assertSame('13 days left', $byNumber[$future->po_number]['cells']['due_days']['label']);
        $this->assertSame('Due today', $byNumber[$today->po_number]['cells']['due_days']['label']);
        $this->assertNull($byNumber[$legacyArrived->po_number]['cells']['due_days']['raw']);

        // Server-side due_days sort (desc puts furthest future first, untimed/NULL always last) and numeric filter.
        $sortedDesc = $this->rowNumbers($this->gridRows($this->purchasing, 'po', [
            'bucket' => 'active',
            'sort' => [['col' => 'due_days', 'dir' => 'desc']],
        ]), 'po_number');
        $this->assertSame($future->po_number, $sortedDesc[0]);
        $this->assertContains($sortedDesc[count($sortedDesc) - 1], [$noEstimate->po_number, $legacyArrived->po_number]);

        $sortedAllAsc = $this->rowNumbers($this->gridRows($this->purchasing, 'po', [
            'bucket' => 'all_open',
            'sort' => [['col' => 'due_days', 'dir' => 'asc']],
        ]), 'po_number');
        $this->assertLessThan(array_search($qc->po_number, $sortedAllAsc, true), array_search($future->po_number, $sortedAllAsc, true));
        $this->assertLessThan(array_search($legacyArrived->po_number, $sortedAllAsc, true), array_search($future->po_number, $sortedAllAsc, true));

        $lateFiltered = $this->rowNumbers($this->gridRows($this->purchasing, 'po', [
            'bucket' => 'all_open',
            'filters' => ['due_days' => ['op' => 'lt', 'val' => '0']],
        ]), 'po_number');
        $this->assertContains($dueLate->po_number, $lateFiltered);
        $this->assertNotContains($future->po_number, $lateFiltered);
        $this->assertNotContains($today->po_number, $lateFiltered);
        $this->assertNotContains($qc->po_number, $lateFiltered);
        $this->assertNotContains($claim->po_number, $lateFiltered);
        $this->assertNotContains($legacyArrived->po_number, $lateFiltered);

        $untimedFiltered = $this->rowNumbers($this->gridRows($this->purchasing, 'po', [
            'bucket' => 'all_open',
            'filters' => ['due_days' => ['op' => 'empty']],
        ]), 'po_number');
        $this->assertContains($qc->po_number, $untimedFiltered);
        $this->assertContains($legacyArrived->po_number, $untimedFiltered);
        $this->assertContains($noEstimate->po_number, $untimedFiltered);
        $this->assertNotContains($dueLate->po_number, $untimedFiltered);
        $this->assertNotContains($future->po_number, $untimedFiltered);

        $betweenFiltered = $this->rowNumbers($this->gridRows($this->purchasing, 'po', [
            'bucket' => 'all_open',
            'filters' => ['due_days' => ['op' => 'between', 'val' => '-10', 'val_to' => '5']],
        ]), 'po_number');
        $this->assertContains($dueLate->po_number, $betweenFiltered);
        $this->assertContains($today->po_number, $betweenFiltered);
        $this->assertContains($dueSoon->po_number, $betweenFiltered);
        $this->assertNotContains($future->po_number, $betweenFiltered);
        $this->assertNotContains($qc->po_number, $betweenFiltered);
        $this->assertNotContains($legacyArrived->po_number, $betweenFiltered);

        $inFiltered = $this->rowNumbers($this->gridRows($this->purchasing, 'po', [
            'bucket' => 'all_open',
            'filters' => ['due_days' => ['op' => 'in', 'values' => ['-8', '0']]],
        ]), 'po_number');
        $this->assertEqualsCanonicalizing([$dueLate->po_number, $today->po_number], $inFiltered);

        $this->assertSame('0 items', $byNumber[$dueLate->po_number]['cells']['awards_count']['formatted']);
    }

    public function test_supplier_name_column_filters_accurately_for_positive_and_negated_operators(): void
    {
        $alphaPo = $this->po(['estimated_arrival' => '2026-10-20']);
        $betaPo = $this->po(['supplier_id' => $this->otherSupplier->id, 'estimated_arrival' => '2026-10-20']);

        $containsSteel = $this->rowNumbers($this->gridRows($this->purchasing, 'po', [
            'filters' => ['supplier_name' => ['op' => 'contains', 'val' => 'Steel']],
        ]), 'po_number');
        $this->assertSame([$alphaPo->po_number], $containsSteel);

        $notContainsSteel = $this->rowNumbers($this->gridRows($this->purchasing, 'po', [
            'filters' => ['supplier_name' => ['op' => 'not_contains', 'val' => 'Steel']],
        ]), 'po_number');
        $this->assertSame([$betaPo->po_number], $notContainsSteel);

        $neqAlpha = $this->rowNumbers($this->gridRows($this->purchasing, 'po', [
            'filters' => ['supplier_name' => ['op' => 'neq', 'val' => 'Alpha Steel Works']],
        ]), 'po_number');
        $this->assertSame([$betaPo->po_number], $neqAlpha);
    }

    public function test_shipment_360_kpis_and_grid_boundaries(): void
    {
        $late = $this->shipment(['estimated_arrival_date' => '2026-10-27']);
        $dueToday = $this->shipment(['estimated_arrival_date' => self::TODAY]);
        $noEstimate = $this->shipment(['estimated_arrival_date' => null]);
        $arrivedEdge = $this->shipment(['status' => 'arrived', 'actual_arrival_date' => '2026-09-28']);
        $arrivedRecent = $this->shipment(['status' => 'arrived', 'actual_arrival_date' => self::TODAY]);
        $arrivedOld = $this->shipment(['status' => 'arrived', 'actual_arrival_date' => '2026-09-27']);
        $draft = $this->shipment(['status' => 'draft', 'estimated_arrival_date' => '2026-10-01']);
        $cancelled = $this->shipment(['status' => 'cancelled', 'estimated_arrival_date' => '2026-10-01']);
        $deleted = $this->shipment();
        $deleted->delete();

        $supplierPage = $this->page($this->supplier, ['tab' => 'shipment']);
        $this->assertSame(6, $this->kpiCount($supplierPage, 'all_open'));
        $this->assertSame(1, $this->kpiCount($supplierPage, 'drafts'));
        $this->assertSame(1, $this->kpiCount($supplierPage, 'late'));
        $this->assertSame(2, $this->kpiCount($supplierPage, 'in_transit'));
        $this->assertSame(2, $this->kpiCount($supplierPage, 'arrived'));

        $lateRows = $this->gridRows($this->supplier, 'shipment', ['bucket' => 'late']);
        $this->assertSame([$late->shipment_number], $this->rowNumbers($lateRows, 'shipment_number'));
        $this->assertSame('1 day late', $lateRows[0]['cells']['due_days']['label']);
        $this->assertArrayNotHasKey('supplier_name', $lateRows[0]['cells']);

        $this->assertSame([$dueToday->shipment_number, $noEstimate->shipment_number], $this->rowNumbers($this->gridRows($this->supplier, 'shipment', ['bucket' => 'in_transit']), 'shipment_number'));
        $this->assertSame([$arrivedRecent->shipment_number, $arrivedEdge->shipment_number], $this->rowNumbers($this->gridRows($this->supplier, 'shipment', ['bucket' => 'arrived']), 'shipment_number'));

        $draftRows = $this->gridRows($this->supplier, 'shipment', ['bucket' => 'drafts']);
        $this->assertSame([$draft->shipment_number], $this->rowNumbers($draftRows, 'shipment_number'));
        $this->assertNull($draftRows[0]['cells']['due_days']['raw']);

        $allSupplier = $this->rowNumbers($this->gridRows($this->supplier, 'shipment'), 'shipment_number');
        $this->assertNotContains($cancelled->shipment_number, $allSupplier);
        $this->assertNotContains($deleted->shipment_number, $allSupplier);
        $this->assertNotContains($arrivedOld->shipment_number, $allSupplier);

        $purchasingPage = $this->page($this->purchasing, ['tab' => 'shipment']);
        $this->assertNull($this->xpathNode($purchasingPage, '//*[@data-kpi-bucket="drafts"]'));
        $this->assertSame(5, $this->kpiCount($purchasingPage, 'all_open'));
        $purchasingAll = $this->gridRows($this->purchasing, 'shipment');
        $this->assertNotContains($draft->shipment_number, $this->rowNumbers($purchasingAll, 'shipment_number'));
        $this->assertNotContains($draft->shipment_number, $this->rowNumbers($this->gridRows($this->purchasing, 'shipment', ['bucket' => 'drafts']), 'shipment_number'));
        $purchasingLate = $this->gridRows($this->purchasing, 'shipment', ['bucket' => 'late']);
        $this->assertSame('Alpha Steel Works', $purchasingLate[0]['cells']['supplier_name']['raw']);

        // Untimed shipments (drafts and arrived) never match due_days < 0 and always sort after timed rows.
        $lateShipFiltered = $this->rowNumbers($this->gridRows($this->supplier, 'shipment', [
            'bucket' => 'all_open',
            'filters' => ['due_days' => ['op' => 'lt', 'val' => '0']],
        ]), 'shipment_number');
        $this->assertSame([$late->shipment_number], $lateShipFiltered);

        $shipSortedAsc = $this->rowNumbers($this->gridRows($this->supplier, 'shipment', [
            'bucket' => 'all_open',
            'sort' => [['col' => 'due_days', 'dir' => 'asc']],
        ]), 'shipment_number');
        $this->assertSame($late->shipment_number, $shipSortedAsc[0]);
        $this->assertLessThan(array_search($draft->shipment_number, $shipSortedAsc, true), array_search($dueToday->shipment_number, $shipSortedAsc, true));
    }

    public function test_a_supplier_sees_nothing_of_another_supplier(): void
    {
        $mine = $this->po(['estimated_arrival' => '2026-10-10']);
        $theirs = $this->po(['supplier_id' => $this->otherSupplier->id, 'estimated_arrival' => '2026-10-10'], shipment: [
            'supplier_id' => $this->otherSupplier->id, 'status' => 'submitted', 'estimated_arrival_date' => '2026-10-12',
        ]);
        $theirShipment = $theirs->shipmentItems()->first()->shipment;
        $theirDraft = $this->shipment(['supplier_id' => $this->otherSupplier->id, 'status' => 'draft']);
        $this->po(['supplier_id' => $this->otherSupplier->id, 'status' => 'completed']);
        $theirOpenNoEstimate = $this->po(['supplier_id' => $this->otherSupplier->id, 'estimated_arrival' => null]);

        foreach (['po', 'shipment', 'calendar'] as $tab) {
            $page = $this->page($this->supplier, ['tab' => $tab]);
            foreach ([$theirs->po_number, $theirShipment->shipment_number, $theirDraft->shipment_number, $theirOpenNoEstimate->po_number] as $number) {
                $page->assertDontSee($number);
            }
        }

        $board = $this->page($this->supplier);
        $this->assertSame(1, $this->kpiCount($board, 'overdue'));
        $this->assertSame(0, $this->completedTotal($board));
        $this->assertSame([$mine->po_number], $this->rowNumbers($this->gridRows($this->supplier, 'po', ['bucket' => 'overdue']), 'po_number'));
        $this->assertSame([], $this->gridRows($this->supplier, 'shipment'));

        foreach ([$theirs->po_number, $theirShipment->shipment_number] as $number) {
            $this->assertSame([], $this->gridRows($this->supplier, 'po', ['arrival_search' => $number]));
            $this->assertSame([], $this->gridRows($this->supplier, 'shipment', ['arrival_search' => $number]));
            $this->assertSame([], $this->allNumbers($this->page($this->supplier, ['tab' => 'calendar', 'search' => $number])));
        }
        $this->assertSame([], $this->gridRows($this->supplier, 'po', ['supplier' => $this->otherSupplier->hash, 'arrival_search' => $theirs->po_number]));
        $this->assertSame([$mine->po_number], $this->rowNumbers($this->gridRows($this->supplier, 'po', ['supplier' => $this->otherSupplier->hash, 'bucket' => 'overdue']), 'po_number'));

        $allPurchasing = $this->gridRows($this->purchasing, 'po', ['bucket' => 'overdue']);
        $this->assertEqualsCanonicalizing([$mine->po_number, $theirs->po_number], $this->rowNumbers($allPurchasing, 'po_number'));
        $byNumber = collect($allPurchasing)->keyBy(fn (array $row) => $row['cells']['po_number']['raw']);
        $this->assertSame('Beta Contact', $byNumber[$theirs->po_number]['cells']['supplier_name']['raw'], 'No company profile: the account name.');
    }

    public function test_purchasing_supplier_filter_takes_only_a_supplier_hashid(): void
    {
        $mine = $this->po(['estimated_arrival' => '2026-10-10']);
        $theirs = $this->po(['supplier_id' => $this->otherSupplier->id, 'estimated_arrival' => '2026-10-10']);

        $rows = $this->gridRows($this->purchasing, 'po', ['supplier' => $this->otherSupplier->hash, 'bucket' => 'overdue']);
        $this->assertSame([$theirs->po_number], $this->rowNumbers($rows, 'po_number'));
        $this->assertNotContains($mine->po_number, $this->rowNumbers($rows, 'po_number'));

        foreach (['purchasing.arrival-schedule.index', 'purchasing.arrival-schedule.po.grid-data', 'purchasing.arrival-schedule.shipment.grid-data'] as $routeName) {
            foreach ([(string) $this->supplier->id, $this->purchasing->hash, 'not-a-hash'] as $value) {
                $this->actingAs($this->purchasing)->get(route($routeName, ['supplier' => $value]))->assertNotFound();
            }
            $this->actingAs($this->purchasing)->get(route($routeName).'?supplier[]='.$this->supplier->hash)->assertNotFound();
        }
    }

    public function test_number_search_matches_po_or_shipment_and_treats_wildcards_as_text(): void
    {
        $po = $this->po(['estimated_arrival' => '2026-10-10'], shipment: ['status' => 'submitted', 'estimated_arrival_date' => '2026-10-12']);
        $shipmentNumber = $po->shipmentItems()->first()->shipment->shipment_number;
        $other = $this->po(['estimated_arrival' => '2026-10-10']);

        $this->assertSame([$po->po_number], $this->rowNumbers($this->gridRows($this->purchasing, 'po', ['arrival_search' => $shipmentNumber, 'bucket' => 'overdue']), 'po_number'));
        $this->assertSame([$other->po_number], $this->rowNumbers($this->gridRows($this->purchasing, 'po', ['arrival_search' => $other->po_number, 'bucket' => 'overdue']), 'po_number'));
        $this->assertSame([$shipmentNumber], $this->rowNumbers($this->gridRows($this->purchasing, 'shipment', ['arrival_search' => $po->po_number, 'bucket' => 'late']), 'shipment_number'));

        foreach (['%', '_', '\\'] as $wildcard) {
            $this->assertSame([], $this->gridRows($this->purchasing, 'po', ['arrival_search' => $wildcard]), 'Wildcard '.$wildcard);
            $this->assertSame([], $this->gridRows($this->purchasing, 'shipment', ['arrival_search' => $wildcard]), 'Wildcard '.$wildcard);
        }
    }

    public function test_server_grid_paginates_more_than_fifty_records_without_truncation(): void
    {
        for ($day = 1; $day <= 52; $day++) {
            $this->po(['estimated_arrival' => now()->addDays($day)->toDateString()]);
        }
        $earliest = $this->po(['estimated_arrival' => self::TODAY]);

        $page = $this->page($this->purchasing);
        $this->assertSame(53, $this->kpiCount($page, 'active'));

        $page1 = $this->actingAs($this->purchasing)
            ->getJson(route('purchasing.arrival-schedule.po.grid-data', ['bucket' => 'active', 'page' => 1, 'per_page' => 25]))
            ->assertOk();
        $this->assertSame(53, $page1->json('pagination.total'));
        $this->assertCount(25, $page1->json('data'));
        $this->assertSame($earliest->po_number, $page1->json('data.0.cells.po_number.raw'));

        $page3 = $this->actingAs($this->purchasing)
            ->getJson(route('purchasing.arrival-schedule.po.grid-data', ['bucket' => 'active', 'page' => 3, 'per_page' => 25]))
            ->assertOk();
        $this->assertSame(53, $page3->json('pagination.total'));
        $this->assertCount(3, $page3->json('data'));
    }

    public function test_table_view_registry_registers_arrival_schedule_and_forbids_supplier_team_views(): void
    {
        foreach (['purchasing.arrival_schedule.purchase_orders', 'purchasing.arrival_schedule.shipments'] as $key) {
            $this->assertTrue(TableViewRegistry::canAccess($this->purchasing, $key));
            $this->assertTrue(TableViewRegistry::canShareTeam($this->purchasing, $key));
            $this->assertFalse(TableViewRegistry::canAccess($this->supplier, $key));
        }

        $localOnly = User::factory()->create(['role' => 'supplier']);
        $localOnly->supplierScopes()->delete();
        $localOnly->supplierScopes()->create(['scope' => 'local']);

        foreach (['supplier.arrival_schedule.purchase_orders', 'supplier.arrival_schedule.shipments'] as $key) {
            $this->assertTrue(TableViewRegistry::canAccess($this->supplier, $key));
            $this->assertFalse(TableViewRegistry::canShareTeam($this->supplier, $key));
            $this->assertFalse(TableViewRegistry::canAccess($this->purchasing, $key));
            $this->assertFalse(TableViewRegistry::canAccess($localOnly, $key));
        }
    }

    public function test_calendar_places_entries_on_their_calendar_date_and_uses_ajax_month_controls(): void
    {
        $first = $this->po(['estimated_arrival' => '2026-10-01']);
        $last = $this->po(['estimated_arrival' => '2026-10-31']);
        $before = $this->po(['estimated_arrival' => '2026-09-30']);
        $after = $this->po(['estimated_arrival' => '2026-11-01']);

        $page = $this->page($this->purchasing, ['tab' => 'calendar']);

        $this->assertSame([$first->po_number], $this->dayNumbers($page, '2026-10-01'));
        $this->assertSame([$last->po_number], $this->dayNumbers($page, '2026-10-31'));
        $page->assertDontSee($before->po_number)->assertDontSee($after->po_number);
        $this->assertSame('date', $this->xpathNode($page, '//td[@data-day="'.self::TODAY.'"]')->getAttribute('aria-current'));
        $this->assertSame(7, $this->xpath($page)->query('//table[@data-arrival-calendar]/thead//th[@scope="col"]')->length);
        $this->assertStringStartsWith('Mon', trim($this->xpathNode($page, '//table[@data-arrival-calendar]/thead//th[1]')->textContent));
        $this->assertSame(3, $this->xpath($page)->query('//a[@data-arrival-month-link]')->length);
        $this->assertSame(1, $this->xpath($page)->query('//form[contains(@class,"ui-arrival-calendar__jump")][@data-server-tabs-form]')->length);

        foreach (['2026-13', '2026-00', 'abc', '2024-09', '2027-11', '2026-10-05'] as $invalid) {
            $this->assertSame('2026-10', $this->shownMonth($this->page($this->purchasing, ['tab' => 'calendar', 'month' => $invalid])), $invalid);
        }
        $this->actingAs($this->purchasing)->get(route('purchasing.arrival-schedule.index').'?tab=calendar&month[]=2026-11')->assertOk();
        $this->assertSame('2024-10', $this->shownMonth($this->page($this->purchasing, ['tab' => 'calendar', 'month' => '2024-10'])));
        $this->assertSame('2027-10', $this->shownMonth($this->page($this->purchasing, ['tab' => 'calendar', 'month' => '2027-10'])));
    }

    public function test_calendar_handles_leap_day_and_year_end_in_business_time(): void
    {
        // 31 Dec 20:00 UTC is already 1 Jan in Jakarta.
        $this->travelTo('2027-12-31 20:00:00');
        $newYear = $this->po(['estimated_arrival' => '2028-01-01']);
        $leap = $this->po(['estimated_arrival' => '2028-02-29']);
        $yearEnd = $this->po(['estimated_arrival' => '2027-12-31']);

        $january = $this->page($this->purchasing, ['tab' => 'calendar']);
        $this->assertSame('2028-01', $this->shownMonth($january));
        $this->assertSame([$newYear->po_number], $this->dayNumbers($january, '2028-01-01'));
        $this->assertSame([$yearEnd->po_number], $this->dayNumbers($this->page($this->purchasing, ['tab' => 'calendar', 'month' => '2027-12']), '2027-12-31'));
        $this->assertSame([$leap->po_number], $this->dayNumbers($this->page($this->purchasing, ['tab' => 'calendar', 'month' => '2028-02']), '2028-02-29'));
    }

    public function test_calendar_names_entry_types_and_does_not_repeat_one_arrival(): void
    {
        $covered = $this->po(['estimated_arrival' => '2026-10-05'], shipment: ['status' => 'submitted', 'estimated_arrival_date' => '2026-10-09']);
        $arrived = $this->po(['estimated_arrival' => '2026-10-06', 'actual_arrival' => '2026-10-08'], shipment: [
            'status' => 'arrived', 'estimated_arrival_date' => '2026-10-07', 'actual_arrival_date' => '2026-10-08',
        ]);
        $legacy = $this->po(['estimated_arrival' => '2026-10-12', 'actual_arrival' => '2026-10-13']);
        $cancelledCover = $this->po(['estimated_arrival' => '2026-10-15'], shipment: ['status' => 'cancelled', 'estimated_arrival_date' => '2026-10-16']);

        $page = $this->page($this->purchasing, ['tab' => 'calendar']);
        $coveredShipment = $covered->shipmentItems()->first()->shipment->shipment_number;
        $arrivedShipment = $arrived->shipmentItems()->first()->shipment->shipment_number;

        $this->assertSame(['po_estimate'], $this->dayKinds($page, '2026-10-05'));
        $this->assertStringContainsString('Shipment has its own date', $this->dayText($page, '2026-10-05'));
        $this->assertSame(['shipment_estimate'], $this->dayKinds($page, '2026-10-09'));
        $this->assertSame([$coveredShipment], $this->dayNumbers($page, '2026-10-09'));
        $this->assertSame(['shipment_arrival'], $this->dayKinds($page, '2026-10-08'));
        $this->assertSame([$arrivedShipment], $this->dayNumbers($page, '2026-10-08'));
        $this->assertSame(['po_estimate'], $this->dayKinds($page, '2026-10-12'));
        $this->assertSame(['po_arrival'], $this->dayKinds($page, '2026-10-13'));
        $this->assertSame([$legacy->po_number], $this->dayNumbers($page, '2026-10-13'));
        $this->assertStringNotContainsString('Shipment has its own date', $this->dayText($page, '2026-10-15'));
        $this->assertSame([], $this->dayNumbers($page, '2026-10-16'));
        $this->assertStringContainsString('PO estimate', $this->dayText($page, '2026-10-15'));
        $this->assertSame([$cancelledCover->po_number], $this->dayNumbers($page, '2026-10-15'));
    }

    public function test_calendar_shows_holidays_folds_long_days_and_lists_orders_without_estimate(): void
    {
        BusinessHoliday::create(['date' => '2026-10-19', 'name' => 'Founding Day', 'type' => 'company', 'is_closed' => true]);
        BusinessHoliday::create(['date' => '2026-10-21', 'name' => 'Observance Day', 'type' => 'national', 'is_closed' => false]);
        for ($index = 0; $index < 6; $index++) {
            $this->po(['estimated_arrival' => '2026-10-22']);
        }
        $open = $this->po(['estimated_arrival' => null]);
        $done = $this->po(['status' => 'completed', 'estimated_arrival' => null]);

        $page = $this->page($this->purchasing, ['tab' => 'calendar']);

        $this->assertStringContainsString('Office closed: Founding Day', $this->dayText($page, '2026-10-19'));
        $this->assertStringContainsString('Holiday: Observance Day', $this->dayText($page, '2026-10-21'));
        $this->assertSame(2, $this->xpath($page)->query('//td[@data-day="2026-10-22"]/ul/li')->length);
        $this->assertSame('6', trim((string) $this->xpathNode($page, '//td[@data-day="2026-10-22"]//*[@data-arrival-day-count]')?->textContent));
        $this->assertStringContainsString('+4 more', (string) $this->xpathNode($page, '//td[@data-day="2026-10-22"]//button[@data-arrival-day-more="2026-10-22"]')?->textContent);

        $payloadNode = $this->xpathNode($page, '//script[@data-arrival-calendar-data]');
        $this->assertNotNull($payloadNode);
        $payload = json_decode((string) $payloadNode->textContent, true, 512, JSON_THROW_ON_ERROR);
        $this->assertCount(6, $payload['days']['2026-10-22'] ?? []);
        $this->assertSame(self::TODAY, $payload['initialSelectedDay']);
        $this->assertSame([$open->po_number], $this->numbersIn($page, '//*[@data-without-estimate]'));
        $page->assertDontSee($done->po_number);
    }

    public function test_calendar_day_inspector_ssr_groups_entries_and_defaults_to_today_or_first_active_day(): void
    {
        $todayArrived = $this->po(['estimated_arrival' => '2026-10-25', 'actual_arrival' => self::TODAY], shipment: [
            'status' => 'arrived', 'estimated_arrival_date' => '2026-10-26', 'actual_arrival_date' => self::TODAY,
        ]);
        $todayShipmentEst = $this->shipment(['estimated_arrival_date' => self::TODAY]);
        $todayPoEst = $this->po(['estimated_arrival' => self::TODAY]);

        $currentMonth = $this->page($this->purchasing, ['tab' => 'calendar']);
        $this->assertSame(
            '2026-10-28',
            $this->xpathNode($currentMonth, '//td[contains(concat(" ", normalize-space(@class), " "), " is-selected ")]')?->getAttribute('data-day'),
        );
        $this->assertNotNull($this->xpathNode($currentMonth, '//*[@data-arrival-inspector]//*[@data-inspector-group="arrived"]'));
        $this->assertNotNull($this->xpathNode($currentMonth, '//*[@data-arrival-inspector]//*[@data-inspector-group="shipment_estimate"]'));
        $this->assertNotNull($this->xpathNode($currentMonth, '//*[@data-arrival-inspector]//*[@data-inspector-group="po_estimate"]'));
        $this->assertSame(
            $todayArrived->shipmentItems()->first()->shipment->shipment_number,
            $this->xpathNode($currentMonth, '//*[@data-arrival-inspector]//*[@data-inspector-group="arrived"]//*[@data-inspector-number]')?->getAttribute('data-inspector-number'),
        );
        $this->assertSame(
            $todayShipmentEst->shipment_number,
            $this->xpathNode($currentMonth, '//*[@data-arrival-inspector]//*[@data-inspector-group="shipment_estimate"]//*[@data-inspector-number]')?->getAttribute('data-inspector-number'),
        );
        $this->assertSame(
            $todayPoEst->po_number,
            $this->xpathNode($currentMonth, '//*[@data-arrival-inspector]//*[@data-inspector-group="po_estimate"]//*[@data-inspector-number]')?->getAttribute('data-inspector-number'),
        );

        // Browsing a non-current month auto-selects the first day that has arrivals.
        $futurePo = $this->po(['estimated_arrival' => '2026-11-14']);
        $nextMonth = $this->page($this->purchasing, ['tab' => 'calendar', 'month' => '2026-11']);
        $this->assertSame(
            '2026-11-14',
            $this->xpathNode($nextMonth, '//td[contains(concat(" ", normalize-space(@class), " "), " is-selected ")]')?->getAttribute('data-day'),
        );
        $this->assertSame(
            $futurePo->po_number,
            $this->xpathNode($nextMonth, '//*[@data-arrival-inspector]//*[@data-inspector-number]')?->getAttribute('data-inspector-number'),
        );
    }

    public function test_calendar_escapes_xss_payloads_sets_security_headers_and_isolates_supplier_json_island(): void
    {
        $xssSupplier = 'PT </script><img src=x onerror=alert(1)> "quote"';
        $xssHoliday = 'Holiday </script><svg onload=alert(2)>';

        $this->supplier->supplier()->update(['company_name' => $xssSupplier]);
        BusinessHoliday::create([
            'date' => self::TODAY,
            'name' => $xssHoliday,
            'type' => 'company',
            'is_closed' => true,
        ]);

        $mine = $this->po(['estimated_arrival' => self::TODAY]);
        $theirs = $this->po(['supplier_id' => $this->otherSupplier->id, 'estimated_arrival' => self::TODAY], shipment: [
            'supplier_id' => $this->otherSupplier->id,
            'status' => 'submitted',
            'estimated_arrival_date' => self::TODAY,
        ]);
        $theirDraft = $this->shipment([
            'supplier_id' => $this->otherSupplier->id,
            'status' => 'draft',
            'estimated_arrival_date' => self::TODAY,
        ]);

        $purchasingPage = $this->page($this->purchasing, ['tab' => 'calendar']);
        $html = $purchasingPage->getContent();

        // Security headers on full HTML response
        $this->assertStringContainsString('no-store', (string) $purchasingPage->headers->get('Cache-Control'));
        $this->assertSame('nosniff', $purchasingPage->headers->get('X-Content-Type-Options'));
        $this->assertSame('same-origin', $purchasingPage->headers->get('Cross-Origin-Resource-Policy'));
        $csp = (string) ($purchasingPage->headers->get('Content-Security-Policy')
            ?: $purchasingPage->headers->get('Content-Security-Policy-Report-Only'));
        $this->assertStringContainsString("script-src-attr 'none'", $csp);
        $this->assertStringContainsString("object-src 'none'", $csp);

        // Raw XSS tags must never appear unescaped in HTML or break out of <script type="application/json">
        $this->assertStringNotContainsString('<img src=x onerror=alert(1)>', $html);
        $this->assertStringNotContainsString('<svg onload=alert(2)>', $html);
        $this->assertStringNotContainsString('</script><img', $html);
        $this->assertStringNotContainsString('</script><svg', $html);

        // JSON data island parses cleanly and preserves literal strings
        $payloadNode = $this->xpathNode($purchasingPage, '//script[@data-arrival-calendar-data]');
        $this->assertNotNull($payloadNode);
        $purchasingPayload = json_decode((string) $payloadNode->textContent, true, 512, JSON_THROW_ON_ERROR);
        $todayItems = $purchasingPayload['days'][self::TODAY] ?? [];
        $mineItem = collect($todayItems)->firstWhere('number', $mine->po_number);
        $this->assertNotNull($mineItem);
        $this->assertSame($xssSupplier, $mineItem['supplier']);
        $this->assertSame($xssHoliday, $purchasingPayload['holidays'][self::TODAY][0]['name']);
        $this->assertStringNotContainsString('/purchase-orders/'.$mine->id, $mineItem['url'], 'Calendar JSON must use hashids, never raw DB IDs');
        $this->assertStringContainsString($mine->hash, $mineItem['url']);

        // Supplier JSON island isolates strictly to auth()->id(), omits supplier names, and sets private no-store on ServerTabs fragment
        $supplierFragment = $this->actingAs($this->supplier)
            ->withHeaders(['X-Adasi-Server-Tabs' => '1'])
            ->get(route('supplier.arrival-schedule.index', ['tab' => 'calendar', 'supplier' => $this->otherSupplier->hash]))
            ->assertOk();
        $this->assertStringContainsString('no-store', (string) $supplierFragment->headers->get('Cache-Control'));
        $this->assertStringContainsString('private', (string) $supplierFragment->headers->get('Cache-Control'));

        $fragHtml = (string) $supplierFragment->json('html');
        $this->assertStringNotContainsString($theirs->po_number, $fragHtml);
        $this->assertStringNotContainsString($theirDraft->shipment_number, $fragHtml);
        $this->assertStringNotContainsString('<svg onload=alert(2)>', $fragHtml);

        $doc = new DOMDocument;
        @$doc->loadHTML('<?xml encoding="UTF-8">'.$fragHtml);
        $supplierScript = (new DOMXPath($doc))->query('//script[@data-arrival-calendar-data]')->item(0);
        $this->assertNotNull($supplierScript);
        $supplierPayload = json_decode((string) $supplierScript->textContent, true, 512, JSON_THROW_ON_ERROR);
        $this->assertTrue($supplierPayload['isSupplier']);
        $supplierToday = $supplierPayload['days'][self::TODAY] ?? [];
        $this->assertSame([$mine->po_number], array_column($supplierToday, 'number'));
        $this->assertNull($supplierToday[0]['supplier']);
        $this->assertStringContainsString($mine->hash, $supplierToday[0]['url']);
        $this->assertStringNotContainsString('/purchase-orders/'.$mine->id, $supplierToday[0]['url']);
    }

    public function test_no_amount_or_price_reaches_the_page_or_grid_json(): void
    {
        $this->po(['estimated_arrival' => '2026-10-10'], shipment: ['status' => 'submitted', 'estimated_arrival_date' => '2026-10-12']);

        foreach ([$this->purchasing, $this->supplier] as $user) {
            $portal = $user->role === 'supplier' ? 'supplier' : 'purchasing';
            foreach (['po', 'shipment', 'calendar'] as $tab) {
                $html = $this->page($user, ['tab' => $tab])->getContent();
                foreach (['98765', '98,765', '98.765', '7319', '7,319', '7.319', 'USD'] as $secret) {
                    $this->assertStringNotContainsString($secret, $this->mainContent($html), $tab.' '.$secret);
                }
            }
            foreach (['po', 'shipment'] as $kind) {
                $json = $this->actingAs($user)->getJson(route("{$portal}.arrival-schedule.{$kind}.grid-data"))->assertOk()->getContent();
                foreach (['98765', '98,765', '98.765', '7319', '7,319', '7.319', 'USD'] as $secret) {
                    $this->assertStringNotContainsString($secret, $json, "{$portal}.{$kind} {$secret}");
                }
            }
        }
    }

    public function test_query_count_does_not_grow_with_the_data(): void
    {
        $counts = [];
        foreach ([3, 27] as $batch) {
            for ($index = 0; $index < $batch; $index++) {
                $this->po(['estimated_arrival' => '2026-10-10'], shipment: ['status' => 'submitted', 'estimated_arrival_date' => '2026-10-12']);
                $this->po(['estimated_arrival' => '2026-11-10']);
                $this->po(['status' => 'waiting_qc', 'actual_arrival' => '2026-10-10'], shipment: ['status' => 'arrived', 'actual_arrival_date' => '2026-10-10']);
                $this->po(['estimated_arrival' => null]);
            }
            foreach (['po', 'shipment', 'calendar'] as $tab) {
                $this->page($this->purchasing, ['tab' => $tab]);
                DB::flushQueryLog();
                DB::enableQueryLog();
                $this->page($this->purchasing, ['tab' => $tab]);
                $counts[$tab][] = count(DB::getQueryLog());
                DB::disableQueryLog();
            }
            foreach (['po', 'shipment'] as $kind) {
                $this->actingAs($this->purchasing)->getJson(route("purchasing.arrival-schedule.{$kind}.grid-data"))->assertOk();
                DB::flushQueryLog();
                DB::enableQueryLog();
                $this->actingAs($this->purchasing)->getJson(route("purchasing.arrival-schedule.{$kind}.grid-data"))->assertOk();
                $counts["grid_{$kind}"][] = count(DB::getQueryLog());
                DB::disableQueryLog();
            }
        }

        foreach ($counts as $tab => [$small, $large]) {
            $this->assertSame($small, $large, $tab);
        }
    }

    public function test_tab_switch_returns_private_fragment_strips_bucket_cross_tab_and_falls_back_to_po(): void
    {
        $this->po(['estimated_arrival' => '2026-10-10'], shipment: ['estimated_arrival_date' => '2026-10-12']);

        $response = $this->actingAs($this->purchasing)
            ->withHeaders(['X-Adasi-Server-Tabs' => '1'])
            ->get(route('purchasing.arrival-schedule.index', ['tab' => 'shipment', 'search' => 'PO/', 'bucket' => 'waiting_qc']));

        $response->assertOk()
            ->assertJsonPath('tab', 'shipment')
            ->assertJsonPath('hasFilters', true)
            ->assertJsonStructure(['html', 'tab', 'url', 'nav', 'hasFilters', 'resetUrl', 'month']);
        $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
        $this->assertStringContainsString('private', (string) $response->headers->get('Cache-Control'));
        $this->assertStringContainsString('data-kpi-bucket="late"', $response->json('html'));
        $this->assertStringContainsString('arrivalScheduleShipmentGrid', $response->json('html'));
        $this->assertStringContainsString('search=PO', $response->json('nav'));
        $this->assertStringNotContainsString('bucket=', $response->json('nav'));
        $this->flushHeaders();

        $this->assertNotNull($this->xpathNode($this->page($this->purchasing, ['tab' => 'nope']), '//*[@data-kpi-bucket="overdue"]'));
        $this->actingAs($this->purchasing)->get(route('purchasing.arrival-schedule.index').'?tab[]=calendar&search[]=x')->assertOk();
    }

    public function test_reset_is_hidden_without_filters_and_keeps_the_tab_and_month_when_active(): void
    {
        $clean = $this->page($this->purchasing);
        $this->assertNotNull($this->xpathNode($clean, '//a[@data-filter-bar-reset][@hidden]'));

        $filtered = $this->page($this->purchasing, ['tab' => 'calendar', 'month' => '2026-12', 'search' => 'PO/NONE']);
        $resetNode = $this->xpathNode($filtered, '//a[@data-filter-bar-reset]');
        $this->assertNotNull($resetNode);
        $this->assertFalse($resetNode->hasAttribute('hidden'));
        $this->assertSame(
            route('purchasing.arrival-schedule.index', ['tab' => 'calendar', 'month' => '2026-12']),
            $resetNode->getAttribute('href'),
        );
    }

    public function test_losing_the_order_or_shipment_menu_also_closes_the_page_and_grid_endpoints(): void
    {
        $this->artisan('menu:sync')->assertSuccessful();
        $admin = User::factory()->create(['role' => 'admin']);
        $cases = [
            [$this->purchasing, 'purchasing', ['purchasing.purchase-orders', 'purchasing.shipments']],
            [$this->supplier, 'supplier', ['supplier-import.purchase-orders', 'supplier-import.shipments']],
        ];

        foreach ($cases as [$user, $portal, $slugs]) {
            foreach ($slugs as $slug) {
                $menu = Menu::query()->where('slug', $slug)->firstOrFail();
                $access = app(MenuAccessService::class);
                $access->updateUserOverrides($user, [$menu->id => UserMenuOverride::EFFECT_DENY], $admin);
                $this->actingAs($user)->get(route($portal.'.arrival-schedule.index'))->assertForbidden();
                $this->actingAs($user)->getJson(route($portal.'.arrival-schedule.po.grid-data'))->assertForbidden();
                $this->actingAs($user)->getJson(route($portal.'.arrival-schedule.shipment.grid-data'))->assertForbidden();
                $access->resetUserOverrides($user, $admin);
                $this->actingAs($user)->get(route($portal.'.arrival-schedule.index'))->assertOk();
                $this->actingAs($user)->getJson(route($portal.'.arrival-schedule.po.grid-data'))->assertOk();
            }
        }
    }

    public function test_empty_states_say_what_is_missing_and_what_to_do(): void
    {
        $this->page($this->purchasing)->assertSee('No open or completed purchase orders yet.');
        $this->page($this->purchasing, ['search' => 'PO/NONE'])->assertSee('No purchase orders match these filters.');
        $this->page($this->supplier, ['tab' => 'shipment'])->assertSee('No shipments in transit, late or recently arrived.');
        $this->page($this->supplier, ['tab' => 'shipment', 'search' => 'SHP/NONE'])->assertSee('No shipments match these filters.');
        $this->page($this->purchasing, ['tab' => 'calendar'])->assertSee('No arrivals are scheduled or recorded in October 2026.');
        $this->page($this->purchasing, ['tab' => 'calendar', 'search' => 'PO/NONE'])->assertSee('No arrivals in October 2026 match these filters.');
    }

    public function test_page_and_grid_are_translated_in_both_locales(): void
    {
        $this->po(['estimated_arrival' => '2026-10-20']);
        $this->page($this->purchasing)
            ->assertSee('Arrival Schedule')
            ->assertSee('Purchase Orders')
            ->assertSee('Shipments')
            ->assertSee('Calendar');
        $this->assertSame('8 days late', $this->gridRows($this->purchasing, 'po')[0]['cells']['due_days']['label']);

        $this->purchasing->preference()->create([...config('user_preferences.defaults'), 'locale' => 'id']);
        $idUser = $this->purchasing->fresh();
        $this->page($idUser)
            ->assertSee('Jadwal Kedatangan')
            ->assertSee('Purchase Order')
            ->assertSee('Pengiriman')
            ->assertSee('Kalender');
        $this->assertSame('Terlambat 8 hari', $this->gridRows($idUser, 'po')[0]['cells']['due_days']['label']);
    }

    public function test_the_menu_of_both_portals_links_to_the_page(): void
    {
        $this->artisan('menu:sync')->assertSuccessful();

        $this->actingAs($this->purchasing)->get(route('purchasing.dashboard'))
            ->assertOk()->assertSee('href="'.route('purchasing.arrival-schedule.index').'"', false);
        $this->actingAs($this->supplier)->get(route('supplier.dashboard'))
            ->assertOk()->assertSee('href="'.route('supplier.arrival-schedule.index').'"', false);
    }

    private function page(User $user, array $query = []): TestResponse
    {
        $route = $user->role === 'supplier' ? 'supplier.arrival-schedule.index' : 'purchasing.arrival-schedule.index';

        return $this->actingAs($user)->get(route($route, $query))->assertOk();
    }

    /** @return list<array<string, mixed>> */
    private function gridRows(User $user, string $kind, array $query = []): array
    {
        $portal = $user->role === 'supplier' ? 'supplier' : 'purchasing';
        $response = $this->actingAs($user)
            ->getJson(route("{$portal}.arrival-schedule.{$kind}.grid-data", $query))
            ->assertOk();
        $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));

        return (array) $response->json('data');
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     * @return list<string>
     */
    private function rowNumbers(array $rows, string $field): array
    {
        return array_values(array_map(static fn (array $row): string => (string) ($row['cells'][$field]['raw'] ?? ''), $rows));
    }

    private function po(array $attributes = [], ?array $shipment = null): PurchaseOrder
    {
        $this->sequence++;
        $po = PurchaseOrder::create([
            'supplier_id' => $this->supplier->id, 'currency' => 'USD', 'po_number' => sprintf('PO/ARR/%04d', $this->sequence),
            'status' => 'active', 'created_by' => $this->purchasing->id, ...$attributes,
        ]);
        if ($shipment !== null) {
            $record = $this->shipment(['supplier_id' => $po->supplier_id, 'status' => 'submitted', ...$shipment]);
            ShipmentItem::create(['shipment_id' => $record->id, 'purchase_order_id' => $po->id, 'quotation_item_id' => $this->line->id, 'shipped_qty' => 4, 'actual_weight_kg' => 20]);
        }

        return $po;
    }

    private function shipment(array $attributes = []): Shipment
    {
        $this->sequence++;

        return Shipment::create([
            'shipment_number' => sprintf('SHP/ARR/%04d', $this->sequence), 'supplier_id' => $this->supplier->id,
            'status' => 'submitted', 'created_by' => $this->supplier->id, ...$attributes,
        ]);
    }

    private function xpath(TestResponse $response): DOMXPath
    {
        $document = new DOMDocument;
        @$document->loadHTML('<?xml encoding="UTF-8">'.$response->getContent());

        return new DOMXPath($document);
    }

    private function xpathNode(TestResponse $response, string $query): ?\DOMElement
    {
        return $this->xpath($response)->query($query)->item(0);
    }

    /** @return list<string> */
    private function numbersIn(TestResponse $response, string $scope): array
    {
        $numbers = [];
        foreach ($this->xpath($response)->query($scope.'//*[@data-number]') as $node) {
            $numbers[] = $node->getAttribute('data-number');
        }

        return $numbers;
    }

    private function allNumbers(TestResponse $response): array
    {
        return $this->numbersIn($response, '//*[@data-arrival-content]');
    }

    private function kpiCount(TestResponse $response, string $bucket): int
    {
        return (int) $this->xpathNode($response, '//*[@data-kpi-count="'.$bucket.'"]')?->textContent;
    }

    private function completedTotal(TestResponse $response): int
    {
        return (int) $this->xpathNode($response, '//*[@data-completed-total]')?->getAttribute('data-completed-total');
    }

    private function shownMonth(TestResponse $response): ?string
    {
        return $this->xpathNode($response, '//table[@data-arrival-calendar]')?->getAttribute('data-arrival-calendar');
    }

    private function dayNumbers(TestResponse $response, string $day): array
    {
        return $this->numbersIn($response, '//td[@data-day="'.$day.'"]');
    }

    private function dayKinds(TestResponse $response, string $day): array
    {
        $kinds = [];
        foreach ($this->xpath($response)->query('//td[@data-day="'.$day.'"]//*[@data-entry]') as $node) {
            $kinds[] = $node->getAttribute('data-entry');
        }

        return $kinds;
    }

    private function dayText(TestResponse $response, string $day): string
    {
        return $this->squish((string) $this->xpathNode($response, '//td[@data-day="'.$day.'"]')?->textContent);
    }

    private function squish(string $text): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', $text));
    }

    private function mainContent(string $html): string
    {
        $start = strpos($html, 'id="arrivalScheduleContainer"');
        $end = strpos($html, '</main>', (int) $start);
        $this->assertNotFalse($start);

        return substr($html, $start, $end - $start);
    }
}
