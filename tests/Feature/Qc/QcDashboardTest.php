<?php

namespace Tests\Feature\Qc;

use App\Http\Controllers\Qc\QcInspectionController;
use App\Models\QcInspection;
use App\Models\Shipment;
use App\Models\ShipmentItem;
use App\Support\PortalContextCodec;
use DOMDocument;
use DOMElement;
use DOMXPath;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\QcInspectionFixtures;
use Tests\TestCase;

/**
 * The QC dashboard after the Infor LN role dashboards: figure tiles that open the list behind the
 * number, above the same inspection grids the QC Inspections page uses.
 */
class QcDashboardTest extends TestCase
{
    use QcInspectionFixtures;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-10-15 03:00:00');
        $this->setUpQcUsers();
    }

    public function test_tiles_count_the_queue_and_the_results_and_open_the_list_behind_the_number(): void
    {
        // Three of the four quoted materials were shipped: the inspector receives three.
        $materials = $this->qcMaterials(4);
        $materials[3]['shipped'] = false;
        $this->arrivedPurchaseOrder('PO/10/2026/002', $materials, ['actual_arrival' => '2026-10-13']);
        [$oldest] = $this->arrivedPurchaseOrder('PO/10/2026/001', $this->qcMaterials(2), ['actual_arrival' => '2026-10-12']);
        // A claimed PO is back in the queue once its replacement shipment has arrived.
        [$claimed, $shipment, $items] = $this->arrivedPurchaseOrder('PO/10/2026/003', $this->qcMaterials(1), ['status' => 'claim_needed', 'actual_arrival' => '2026-10-14']);
        $this->inspectionFor($claimed, $shipment, $items, [['status' => 'ng']]);
        $replacement = Shipment::create([...$shipment->only(['supplier_id', 'status', 'created_by']), 'shipment_number' => 'SHP/10/2026/900', 'actual_arrival_date' => '2026-10-14']);
        ShipmentItem::query()->where('shipment_id', $shipment->id)->first()->replicate()->fill(['shipment_id' => $replacement->id])->save();
        foreach (range(1, 3) as $ignored) {
            QcInspection::create(['po_id' => $claimed->id, 'inspected_by' => $this->qc->id, 'status' => 'ok', 'inspected_at' => '2026-10-10 02:00:00']);
        }

        $tiles = $this->tiles($this->dashboardHtml());

        $this->assertSame([
            'Waiting for Inspection' => ['3', '', route('qc.inspections.index')],
            'Materials to Inspect' => ['6', '', ''],
            'Inspect Next' => ['PO/10/2026/001', 'Nippon Steel Trading, arrived 12 Oct 2026', route('qc.inspections.create', $oldest)],
            'Total Inspections' => ['4', '', route('qc.inspections.index', ['tab' => 'history'])],
            'Inspections OK' => ['3', '', route('qc.inspections.index', ['status' => 'ok'])],
            'Inspections NG' => ['1', '', route('qc.inspections.index', ['status' => 'ng'])],
            'Pass Rate' => ['75%', '3 of 4 inspections passed QC.', ''],
        ], $tiles);
        foreach (array_filter(array_column($tiles, 2)) as $url) {
            $this->get($url)->assertOk();
        }
    }

    public function test_inspect_next_is_the_first_row_of_the_waiting_list(): void
    {
        $this->arrivedPurchaseOrder('PO/10/2026/011', $this->qcMaterials(1), ['actual_arrival' => '2026-10-14']);
        $this->arrivedPurchaseOrder('PO/10/2026/012', $this->qcMaterials(1), ['actual_arrival' => '2026-10-11']);
        $this->arrivedPurchaseOrder('PO/10/2026/013', $this->qcMaterials(1), ['actual_arrival' => '2026-10-11']);

        $html = $this->dashboardHtml();
        $config = $this->gridConfig($html, 'qcDashboardWaitingGrid');

        $this->assertSame(route('qc.inspections.waiting.grid-data'), $config['dataUrl']);
        $this->assertSame('start_inspection', $config['drillAction']);
        $this->assertSame(array_column(QcInspectionController::waitingGridColumnDefinitions(), 'field'), array_column($config['columns'], 'field'));
        $first = $this->getJson($config['dataUrl'])->assertOk()->json('data.0');
        $this->assertSame('PO/10/2026/012', $first['cells']['po_number']['raw']);
        $this->assertSame('PO/10/2026/012', $this->tiles($html)['Inspect Next'][0]);
    }

    public function test_recent_list_shows_the_ten_latest_inspections_and_opens_their_report(): void
    {
        [$po, $shipment, $items] = $this->arrivedPurchaseOrder('PO/10/2026/021', $this->qcMaterials(1), ['status' => 'completed']);
        $latest = $this->inspectionFor($po, $shipment, $items, [], ['inspected_at' => '2026-10-14 02:00:00']);
        foreach (range(1, 11) as $day) {
            QcInspection::create(['po_id' => $po->id, 'inspected_by' => $this->qc->id, 'status' => 'ng', 'inspected_at' => sprintf('2026-10-%02d 02:00:00', $day)]);
        }

        $html = $this->dashboardHtml();
        $config = $this->gridConfig($html, 'qcDashboardRecentGrid');

        $this->assertCount(10, $config['initialRows']);
        $this->assertTrue($config['localTruncated'], 'the footer says this is not the whole history');
        $row = $config['initialRows'][0];
        $this->assertSame(['PO/10/2026/021', 'Nippon Steel Trading', '14 Oct 2026, 02:00', 'OK', 'QC Inspector One'], array_column($row['cells'], 'formatted'));
        $action = collect($row['actions'])->firstWhere('key', $config['drillAction']);
        $this->get($action['url'])->assertOk()->assertViewHas('inspection', fn (QcInspection $shown): bool => $shown->is($latest));
        $this->assertStringContainsString('href="'.route('qc.inspections.index', ['tab' => 'history']).'"', $html, 'View Full History opens the History tab');
    }

    public function test_tab_parameter_opens_the_history_tab_without_a_filter(): void
    {
        $this->actingAs($this->qc);
        foreach ([[['tab' => 'history'], 'history'], [['tab' => 'waiting'], 'waiting'], [['tab' => 'unknown'], 'waiting'], [['tab' => ['history']], 'waiting'], [[], 'waiting']] as [$query, $tab]) {
            $response = $this->get(route('qc.inspections.index', $query))->assertOk()->assertViewHas('activeTab', $tab);
            $this->assertSame([], $this->gridConfig($response->getContent(), 'historyTable')['initialFilters'] ?? []);
        }

        // Context URLs refuse every query key a session does not list.
        $session = collect(PortalContextCodec::sessionIndex($this->qc))->firstWhere('action', 'qcinsps000m000');
        $this->assertSame(['tab' => 'history'], PortalContextCodec::parseAndValidateArgument('tab=history', $session)['query']);
    }

    public function test_an_empty_queue_and_history_say_so_instead_of_showing_zero_charts(): void
    {
        $html = $this->dashboardHtml();

        $this->assertSame(['0', '', route('qc.inspections.index')], $this->tiles($html)['Waiting for Inspection']);
        $this->assertSame(['-', '', ''], $this->tiles($html)['Pass Rate']);
        $this->assertArrayNotHasKey('Inspect Next', $this->tiles($html));
        $this->assertStringContainsString('Nothing is waiting for inspection', $html);
        $this->assertStringNotContainsString('id="trendChart"', $html);
    }

    public function test_queries_do_not_grow_with_the_number_of_orders_and_inspections(): void
    {
        $count = function (): int {
            $queries = 0;
            DB::listen(function () use (&$queries): void {
                $queries++;
            });
            $this->dashboardHtml();

            return $queries;
        };
        [$po] = $this->arrivedPurchaseOrder('PO/10/2026/031', $this->qcMaterials(1));
        QcInspection::create(['po_id' => $po->id, 'inspected_by' => $this->qc->id, 'status' => 'ok', 'inspected_at' => '2026-10-01 02:00:00']);
        $this->dashboardHtml();
        $few = $count();

        foreach (range(32, 37) as $number) {
            [$po] = $this->arrivedPurchaseOrder('PO/10/2026/0'.$number, $this->qcMaterials(3));
            foreach (range(1, 4) as $day) {
                QcInspection::create(['po_id' => $po->id, 'inspected_by' => $this->qc->id, 'status' => 'ok', 'inspected_at' => "2026-10-0{$day} 02:00:00"]);
            }
        }

        $this->assertSame($few, $count());
    }

    public function test_layout_saved_before_the_redesign_still_applies(): void
    {
        $this->qc->preference()->create([
            ...array_diff_key(config('user_preferences.defaults'), ['sidebar_revision' => true]),
            'dashboard_preferences' => ['qc' => ['order' => ['qc.queue', 'qc.metrics', 'qc.waiting', 'qc.charts'], 'hidden' => ['qc.queue', 'qc.charts']]],
        ]);

        $html = $this->dashboardHtml();

        preg_match_all('/data-dashboard-widget="([\w.]+)"/', $html, $widgets);
        $this->assertSame(['qc.metrics', 'qc.waiting'], $widgets[1]);
        $this->assertStringContainsString('data-dashboard-placeholder="qc.charts"', $html, 'the owner can show it again');
        // The lists are part of the page, not a panel that can be hidden.
        $this->gridConfig($html, 'qcDashboardWaitingGrid');
        $this->gridConfig($html, 'qcDashboardRecentGrid');
    }

    public function test_both_layouts_show_the_same_figures_and_lists(): void
    {
        $this->arrivedPurchaseOrder('PO/10/2026/041', $this->qcMaterials(2));
        $flush = $this->dashboardHtml();
        config(['ui.flush_layout.enabled' => false]);
        $card = $this->dashboardHtml();

        $this->assertStringContainsString('data-workbench-splitter', $flush);
        $this->assertStringNotContainsString('data-workbench-splitter', $card);
        $this->assertSame($this->tiles($flush), $this->tiles($card));
        foreach (['qcDashboardWaitingGrid', 'qcDashboardRecentGrid'] as $grid) {
            $this->assertSame($this->gridConfig($flush, $grid)['columns'], $this->gridConfig($card, $grid)['columns']);
        }
    }

    private function dashboardHtml(): string
    {
        return $this->actingAs($this->qc)->get(route('qc.dashboard'))->assertOk()->getContent();
    }

    /** @return array<string, array{0: string, 1: string, 2: string}> value, detail and link by tile label */
    private function tiles(string $html): array
    {
        $document = new DOMDocument;
        libxml_use_internal_errors(true);
        $document->loadHTML('<?xml encoding="utf-8"?>'.$html);
        libxml_clear_errors();
        $xpath = new DOMXPath($document);
        $byClass = static fn (string $class): string => "*[contains(concat(' ', normalize-space(@class), ' '), ' {$class} ')]";
        $text = static fn (DOMElement $tile, string $part): string => trim(preg_replace('/\s+/', ' ', (string) $xpath->evaluate('string(.//'.$byClass("ui-qc-tile__{$part}").')', $tile)));

        $tiles = [];
        foreach ($xpath->query('//'.$byClass('ui-qc-tile')) as $tile) {
            $tiles[$text($tile, 'label')] = [$text($tile, 'value'), $text($tile, 'detail'), $tile->getAttribute('href')];
        }

        return $tiles;
    }
}
