<?php

namespace Tests\Feature\Qc;

use App\Models\Shipment;
use App\Models\ShipmentItem;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\QcInspectionFixtures;
use Tests\TestCase;

class QcInspectionGridTest extends TestCase
{
    use QcInspectionFixtures;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpQcUsers();
    }

    public function test_every_row_of_both_tabs_carries_the_action_its_drill_arrow_opens(): void
    {
        $this->arrivedPurchaseOrder('PO/10/2026/001', $this->qcMaterials(2));
        [$inspectedPo, $inspectedShipment, $inspectedItems] = $this->arrivedPurchaseOrder('PO/10/2026/002', $this->qcMaterials(1), ['status' => 'completed']);
        $this->inspectionFor($inspectedPo, $inspectedShipment, $inspectedItems);

        $html = $this->actingAs($this->qc)->get(route('qc.inspections.index'))->assertOk()->getContent();

        foreach (['waitingTable' => 'qc.inspections.waiting.grid-data', 'historyTable' => 'qc.inspections.history.grid-data'] as $gridId => $endpoint) {
            $drillKey = $this->gridConfig($html, $gridId)['drillAction'];
            $rows = $this->getJson(route($endpoint))->assertOk()->json('data');
            $this->assertCount(1, $rows, $gridId);
            $action = collect($rows[0]['actions'])->firstWhere('key', $drillKey);
            $this->assertNotNull($action, "#$gridId asks for [$drillKey]; the row must carry it");
            $this->assertSame('GET', $action['method']);
            $this->get($action['url'])->assertOk();
        }
    }

    public function test_total_items_counts_the_lines_the_inspection_form_lists(): void
    {
        // Three quoted materials, two awarded and shipped: the inspector only receives two.
        $materials = $this->qcMaterials(3);
        $materials[2]['shipped'] = false;
        [$partial, $shipment] = $this->arrivedPurchaseOrder('PO/10/2026/010', $materials);
        // A PO received without a shipment lists every quoted line.
        [$legacy] = $this->quotedPurchaseOrder('PO/10/2026/011', $this->qcMaterials(4));

        $this->actingAs($this->qc);
        $counts = collect($this->getJson(route('qc.inspections.waiting.grid-data'))->assertOk()->json('data'))
            ->mapWithKeys(fn (array $row): array => [$row['cells']['po_number']['raw'] => $row['cells']['item_count']['raw']])->all();
        $this->assertEquals(['PO/10/2026/010' => 2, 'PO/10/2026/011' => 4], $counts);

        foreach ([[$partial, 2], [$legacy, 4]] as [$po, $expected]) {
            $html = $this->get(route('qc.inspections.create', $po))->assertOk()->getContent();
            $this->assertSame($expected, preg_match_all('/name="items\[\d+\]\[pr_item_id\]"/', $html), $po->po_number);
        }

        // The column filter uses the same number as the cell.
        $this->getJson(route('qc.inspections.waiting.grid-data', ['filters' => ['item_count' => ['op' => 'eq', 'val' => '2']]]))
            ->assertOk()->assertJsonPath('pagination.total', 1)->assertJsonPath('data.0.id', $partial->getRouteKey());

        // A second arrived shipment of the same PO adds its lines to the queue.
        $second = Shipment::create([...$shipment->only(['supplier_id', 'status', 'created_by']), 'shipment_number' => 'SHP/10/2026/900', 'actual_arrival_date' => '2026-10-14']);
        ShipmentItem::query()->where('shipment_id', $shipment->id)->first()->replicate()->fill(['shipment_id' => $second->id])->save();
        $this->getJson(route('qc.inspections.waiting.grid-data', ['filters' => ['item_count' => ['op' => 'eq', 'val' => '3']]]))
            ->assertOk()->assertJsonPath('pagination.total', 1);
    }
}
