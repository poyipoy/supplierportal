<?php

namespace Tests\Feature\Grid;

use App\Support\Grid\GridCells;
use App\Support\Grid\GridColumn;
use App\Support\Grid\GridColumnMap;
use App\Support\Grid\GridResponse;
use App\Support\Grid\LocalGridRows;
use Illuminate\Support\Facades\Blade;
use Illuminate\View\ViewException;
use InvalidArgumentException;
use Tests\TestCase;

/**
 * Verifies P2.1 backend builder `LocalGridRows` and `<x-ui.ag-grid mode="local">` Blade contracts.
 */
class LocalGridRowsTest extends TestCase
{
    public function test_make_maps_validated_rows_and_reports_exact_truncation(): void
    {
        $map = GridColumnMap::make([
            GridColumn::text('material'),
            GridColumn::number('qty'),
        ]);

        $items = [
            ['id' => '1', 'material' => 'S45C', 'qty' => '10'],
            ['id' => '2', 'material' => 'SUS304', 'qty' => '20'],
            ['id' => '3', 'material' => 'SKD11', 'qty' => '30'],
        ];

        $result = LocalGridRows::make(
            map: $map,
            models: $items,
            rowMapper: fn (array $item) => GridResponse::row(
                id: $item['id'],
                cells: [
                    'material' => GridCells::text($item['material']),
                    'qty' => GridCells::number($item['qty'], maxDecimals: 0),
                ],
            ),
            cap: 2,
        );

        $this->assertTrue($result['truncated']);
        $this->assertSame(2, $result['total']);
        $this->assertCount(2, $result['rows']);
        $this->assertSame('S45C', $result['rows'][0]['cells']['material']['raw']);
        $this->assertSame('SUS304', $result['rows'][1]['cells']['material']['raw']);
    }

    public function test_make_rejects_cap_above_hard_limit_or_below_one(): void
    {
        $map = GridColumnMap::make([GridColumn::text('name')]);

        $this->expectException(InvalidArgumentException::class);
        LocalGridRows::make($map, [], fn ($x) => $x, cap: LocalGridRows::MAX_CAP + 1);
    }

    public function test_make_rejects_sensitive_or_unmapped_cell_keys(): void
    {
        $map = GridColumnMap::make([GridColumn::text('name')]);

        $this->expectException(InvalidArgumentException::class);
        LocalGridRows::make(
            $map,
            [['id' => '1']],
            fn (array $row) => GridResponse::row(
                id: $row['id'],
                cells: [
                    'name' => GridCells::text('Safe'),
                    'password' => GridCells::text('secret'),
                ],
            ),
        );
    }

    public function test_make_rejects_unmapped_non_sensitive_cell_keys(): void
    {
        $map = GridColumnMap::make([GridColumn::text('name')]);

        $this->expectException(InvalidArgumentException::class);
        LocalGridRows::make(
            $map,
            [['id' => '1']],
            fn (array $row) => GridResponse::row(
                id: $row['id'],
                cells: [
                    'name' => GridCells::text('Safe'),
                    'extra_col' => GridCells::text('Unregistered'),
                ],
            ),
        );
    }

    public function test_blade_local_mode_sets_auto_height_for_up_to_15_rows_and_clamped_height_above(): void
    {
        $cols = [['field' => 'name', 'headerName' => 'Name', 'type' => 'text']];
        $makeRows = fn (int $n) => array_map(
            fn (int $i) => GridResponse::row((string) $i, ['name' => GridCells::text("Row {$i}")]),
            range(1, $n),
        );

        $shortHtml = Blade::render(
            '<x-ui.ag-grid id="shortLocal" variant="detail" mode="local" :columns="$cols" :initial-rows="$rows" :selectable="true" table-key="forbidden.key" aria-label="Short items" />',
            ['cols' => $cols, 'rows' => $makeRows(5)],
        );
        $this->assertStringContainsString('data-grid-mode="local"', $shortHtml);
        $this->assertStringContainsString('"height":"auto"', $shortHtml);
        $this->assertStringContainsString('"selectable":false', $shortHtml);
        $this->assertStringContainsString('"tableKey":null', $shortHtml);
        $this->assertStringNotContainsString('data-grid-table-key=', $shortHtml);
        $this->assertStringNotContainsString('data-adasi-grid-footer hidden', $shortHtml);

        $longHtml = Blade::render(
            '<x-ui.ag-grid id="longLocal" variant="detail" mode="local" :columns="$cols" :initial-rows="$rows" :local-truncated="true" local-full-list-url="/items" aria-label="Long items" />',
            ['cols' => $cols, 'rows' => $makeRows(16)],
        );
        $this->assertStringContainsString('"height":"clamp(16rem, 45dvh, 28rem)"', $longHtml);
        $this->assertStringContainsString('"localTruncated":true', $longHtml);
        $this->assertStringContainsString('"localFullListUrl":"/items"', $longHtml);
    }

    public function test_blade_local_mode_throws_in_non_production_when_data_url_is_set(): void
    {
        $this->expectException(ViewException::class);

        Blade::render(
            '<x-ui.ag-grid id="badLocal" variant="detail" mode="local" data-url="/should-not-exist" :columns="$cols" :initial-rows="$rows" aria-label="Invalid" />',
            ['cols' => [], 'rows' => []],
        );
    }
}
