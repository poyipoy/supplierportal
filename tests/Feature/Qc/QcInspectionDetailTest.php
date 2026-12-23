<?php

namespace Tests\Feature\Qc;

use App\Models\QcInspection;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\QcInspectionFixtures;
use Tests\TestCase;

class QcInspectionDetailTest extends TestCase
{
    use QcInspectionFixtures;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpQcUsers();
    }

    public function test_every_material_is_one_row_of_a_single_grid(): void
    {
        [$po, $shipment, $items] = $this->arrivedPurchaseOrder('PO/10/2026/030', $this->qcMaterials(40));
        $inspection = $this->inspectionFor($po, $shipment, $items, [7 => ['status' => 'ng', 'notes' => 'Surface crack on one end']]);

        $html = $this->detail($inspection);
        $config = $this->gridConfig($html, 'qcInspectionItemsGrid');

        $this->assertSame('local', $config['mode']);
        $this->assertCount(40, $config['initialRows']);
        $this->assertSame(range(1, 40), array_map(fn (array $row): int => (int) $row['cells']['line_no']['raw'], $config['initialRows']));
        // The grid scrolls inside the pane; the page no longer grows with one card per material.
        $this->assertSame(0, preg_match_all('/id="qc-item-heading-/', $html));

        $ng = $config['initialRows'][7]['cells'];
        $this->assertSame('S45C-8', $ng['material_name']['raw']);
        $this->assertSame('S45C-8', $config['initialRows'][7]['meta']['mmt_ref'], 'names the open arrow and the record tab it opens');
        $this->assertSame(['ng', 'NG', 'error'], [$ng['result']['raw'], $ng['result']['label'], $ng['result']['tone']]);
        $this->assertSame('Surface crack on one end', $ng['notes']['raw']);
        $this->assertSame('ok', $config['initialRows'][0]['cells']['result']['raw']);
        $this->assertSame('2', $ng['quantity']['raw']);
    }

    public function test_each_measurement_shows_the_ordered_value_and_names_what_differs(): void
    {
        [$po, $shipment, $items] = $this->arrivedPurchaseOrder('PO/10/2026/031', [
            // Supplier offered 12 mm against a 10 mm request: the PO buys 12 mm.
            ['material_name' => 'S45C', 'shape' => 'Flat', 'thickness' => 10, 'width' => 100, 'length' => 200, 'weight_needed' => 8, 'quantity' => 2, 'offer' => ['available_thickness' => 12]],
            ['material_name' => 'SKD11', 'shape' => 'Round', 'd_outer' => 50, 'length' => 300, 'weight_needed' => 12.5, 'quantity' => 4],
            ['material_name' => 'SCM440', 'shape' => 'Hollow', 'd_outer' => 80, 'd_inner' => 40, 'length' => 3000, 'weight_needed' => 8, 'offer' => ['available_length_min' => 2900, 'available_length_max' => 3100]],
        ]);
        $inspection = $this->inspectionFor($po, $shipment, $items, [
            0 => ['actual_thickness' => 12, 'actual_weight' => 8],
            1 => ['actual_d_outer' => 53, 'actual_length' => 300, 'actual_weight' => 75, 'status' => 'ng'],
            // 8.4 against 8 is exactly 5%: at the limit, not over it.
            2 => ['actual_length' => 3050, 'actual_weight' => 8.4],
        ]);

        $rows = array_column($this->gridConfig($this->detail($inspection), 'qcInspectionItemsGrid')['initialRows'], 'cells');

        $this->assertSame('12', $rows[0]['thickness']['formatted']);
        $this->assertSame(__('qc.record.ordered', ['value' => '12']).' · '.__('qc.copy.requested_value', ['value' => '10']), $rows[0]['thickness']['subtitle']);
        $this->assertArrayNotHasKey('subtitle_tone', $rows[0]['thickness']);
        $this->assertSame('within', $rows[0]['difference']['raw']);

        $this->assertSame('53', $rows[1]['d_outer']['formatted']);
        $this->assertSame(__('qc.record.ordered_difference', ['value' => '50', 'percent' => '+6']), $rows[1]['d_outer']['subtitle']);
        $this->assertSame('warning', $rows[1]['d_outer']['subtitle_tone']);
        $this->assertSame('over', $rows[1]['difference']['raw']);
        $this->assertSame(
            __('qc.record.difference_over', ['percent' => 5, 'measurements' => __('materials.dimensions.d_outer').', '.__('qc.copy.weight_unit')]),
            $rows[1]['difference']['label'],
        );
        // A dimension the shape does not use stays empty instead of looking unmeasured.
        $this->assertNull($rows[1]['thickness']['raw']);
        $this->assertArrayNotHasKey('subtitle', $rows[1]['thickness']);

        // An ordered length range is shown, not compared.
        $this->assertSame('3050', $rows[2]['length']['formatted']);
        $this->assertStringContainsString('2900', $rows[2]['length']['subtitle']);
        $this->assertArrayNotHasKey('subtitle_tone', $rows[2]['length']);
        $this->assertSame('within', $rows[2]['difference']['raw']);
    }

    public function test_dimension_columns_follow_the_shapes_in_the_shipment(): void
    {
        [$po, $shipment, $items] = $this->arrivedPurchaseOrder('PO/10/2026/032', [
            ['material_name' => 'SKD11', 'shape' => 'Round', 'd_outer' => 50, 'length' => 300, 'weight_needed' => 12.5],
        ]);
        $inspection = $this->inspectionFor($po, $shipment, $items);

        $fields = array_column($this->gridConfig($this->detail($inspection), 'qcInspectionItemsGrid')['columns'], 'field');

        $this->assertContains('d_outer', $fields);
        $this->assertContains('length', $fields);
        foreach (['thickness', 'd_inner', 'width'] as $unused) {
            $this->assertNotContains($unused, $fields, "a round-bar shipment has no $unused column");
        }
    }

    public function test_an_inspection_saved_without_a_shipment_compares_with_the_request(): void
    {
        [$po, $lines] = $this->quotedPurchaseOrder('PO/10/2026/033', [
            ['material_name' => 'S45C', 'shape' => 'flat', 'thickness' => 10, 'width' => 100, 'length' => 200, 'weight_needed' => 8, 'quantity' => 3],
            ['material_name' => 'Unshaped legacy bar', 'shape' => null, 'weight_needed' => 8],
        ]);
        $inspection = $this->inspectionFor($po, null, collect($lines)->pluck(0), [0 => ['actual_thickness' => 11]]);

        $rows = array_column($this->gridConfig($this->detail($inspection), 'qcInspectionItemsGrid')['initialRows'], 'cells');

        $this->assertSame(__('qc.record.ordered_difference', ['value' => '10', 'percent' => '+10']), $rows[0]['thickness']['subtitle']);
        $this->assertSame('over', $rows[0]['difference']['raw']);
        $this->assertSame('3', $rows[0]['quantity']['raw']);
        $this->assertNull($rows[0]['consignment_weight']['raw']);
        $this->assertSame('Unshaped legacy bar', $rows[1]['material_name']['raw']);
        $this->assertSame('within', $rows[1]['difference']['raw'], 'weight per unit is still compared');
    }

    public function test_the_query_count_does_not_grow_with_the_number_of_materials(): void
    {
        [$few, $fewShipment, $fewItems] = $this->arrivedPurchaseOrder('PO/10/2026/034', $this->qcMaterials(2));
        [$many, $manyShipment, $manyItems] = $this->arrivedPurchaseOrder('PO/10/2026/035', $this->qcMaterials(25));
        $small = $this->inspectionFor($few, $fewShipment, $fewItems);
        $large = $this->inspectionFor($many, $manyShipment, $manyItems);

        $this->detail($small);
        $this->assertSame($this->queriesFor($small), $this->queriesFor($large));
    }

    public function test_numbers_follow_the_reader_and_prices_never_reach_the_payload(): void
    {
        [$po, $shipment, $items] = $this->arrivedPurchaseOrder('PO/10/2026/036', [
            ['material_name' => 'SKD11', 'shape' => 'Round', 'd_outer' => 50.5, 'length' => 300, 'weight_needed' => 12.5, 'quantity' => 1200],
        ]);
        $inspection = $this->inspectionFor($po, $shipment, $items);
        $preferences = collect(config('user_preferences.defaults'))->except('sidebar_revision')->all();
        $this->purchasing->preference()->create([...$preferences, 'number_format' => 'indonesian']);

        $html = $this->actingAs($this->purchasing)->get(route('qc.inspections.show', $inspection))->assertOk()->getContent();
        $row = $this->gridConfig($html, 'qcInspectionItemsGrid')['initialRows'][0];

        $this->assertSame('50,5', $row['cells']['d_outer']['formatted']);
        $this->assertSame('50.5', $row['cells']['d_outer']['raw']);
        $this->assertSame('1.200 pcs', $row['cells']['quantity']['formatted']);
        $this->assertSame([], $row['actions']);
        foreach (array_keys($row['cells']) as $key) {
            $this->assertDoesNotMatchRegularExpression('/price|amount|currency|rate/', $key);
        }
    }

    public function test_the_row_number_heading_is_not_translated_as_the_answer_no(): void
    {
        [$po, $shipment, $items] = $this->arrivedPurchaseOrder('PO/10/2026/037', $this->qcMaterials(1));
        $inspection = $this->inspectionFor($po, $shipment, $items);
        $preferences = collect(config('user_preferences.defaults'))->except('sidebar_revision')->all();
        $this->qc->preference()->create([...$preferences, 'locale' => 'id']);

        $columns = $this->gridConfig($this->detail($inspection), 'qcInspectionItemsGrid')['columns'];

        $this->assertSame('No.', array_column($columns, 'headerName', 'field')['line_no']);
    }

    private function detail(QcInspection $inspection): string
    {
        return $this->actingAs($this->qc)->get(route('qc.inspections.show', $inspection))->assertOk()->getContent();
    }

    private function queriesFor(QcInspection $inspection): int
    {
        $count = 0;
        $counting = true;
        DB::listen(function () use (&$count, &$counting): void {
            $count += $counting ? 1 : 0;
        });
        $this->detail($inspection);
        $counting = false;

        return $count;
    }
}
