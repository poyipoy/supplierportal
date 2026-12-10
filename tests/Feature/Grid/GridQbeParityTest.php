<?php

namespace Tests\Feature\Grid;

use App\Support\Grid\GridColumn;
use App\Support\Grid\GridColumnMap;
use App\Support\Grid\GridQueryApplier;
use App\Support\Grid\GridRequest;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Symfony\Component\Process\Process;
use Tests\TestCase;

/**
 * Verifies exact parity (zero allowed differences) between MySQL `GridQueryApplier`
 * and client-side `resources/js/grid/adasi-ag-local-match.js` across the shared fixture
 * `tests/fixtures/grid/qbe-parity-cases.json`.
 */
class GridQbeParityTest extends TestCase
{
    private const TEMP_TABLE = 'tmp_grid_qbe_parity_test';

    protected function setUp(): void
    {
        parent::setUp();

        Schema::dropIfExists(self::TEMP_TABLE);
        Schema::create(self::TEMP_TABLE, function (Blueprint $table): void {
            $table->increments('seq');
            $table->string('row_id', 16);
            $table->string('name', 120)->nullable();
            $table->string('code', 120)->nullable();
            $table->decimal('qty', 14, 4)->nullable();
            $table->date('due_date')->nullable();
            $table->dateTime('created_at')->nullable();
            $table->string('status', 32)->nullable();
            $table->boolean('is_active')->nullable();
        });
    }

    protected function tearDown(): void
    {
        Schema::dropIfExists(self::TEMP_TABLE);
        parent::tearDown();
    }

    public function test_mysql_grid_query_applier_and_local_js_matcher_produce_zero_differences(): void
    {
        $fixturePath = base_path('tests/fixtures/grid/qbe-parity-cases.json');
        $fixture = json_decode((string) file_get_contents($fixturePath), true, 512, JSON_THROW_ON_ERROR);

        foreach ($fixture['rows'] as $row) {
            DB::table(self::TEMP_TABLE)->insert([
                'row_id' => $row['id'],
                'name' => $row['name'],
                'code' => $row['code'],
                'qty' => $row['qty'],
                'due_date' => $row['due_date'],
                'created_at' => $row['created_at'] !== null
                    ? str_replace(['T', 'Z'], [' ', ''], $row['created_at'])
                    : null,
                'status' => $row['status'],
                'is_active' => $row['is_active'],
            ]);
        }

        $columnMap = GridColumnMap::make([
            GridColumn::text('name', dbColumn: 'name', sortable: true, filterable: true, searchable: true),
            GridColumn::text('code', dbColumn: 'code', sortable: true, filterable: true, searchable: true),
            GridColumn::number('qty', dbColumn: 'qty', sortable: true, filterable: true),
            GridColumn::date('due_date', dbColumn: 'due_date', sortable: true, filterable: true),
            GridColumn::datetime('created_at', dbColumn: 'created_at', sortable: true, filterable: true),
            GridColumn::enum('status', dbColumn: 'status', allowedValues: ['open', 'closed', 'draft'], sortable: true, filterable: true),
            GridColumn::boolean('is_active', dbColumn: 'is_active', sortable: true, filterable: true),
        ]);

        // Run every case through real MySQL GridQueryApplier.
        $mysqlResults = [];
        foreach ($fixture['cases'] as $case) {
            $queryParams = [
                'per_page' => 100,
                'search' => $case['search'] ?? '',
                'filters' => $case['filters'] ?? [],
                'sort' => $case['sort'] ?? [],
            ];
            $gridRequest = GridRequest::fromHttpRequest(Request::create('/grid-parity', 'GET', $queryParams));
            $page = GridQueryApplier::apply(
                query: DB::table(self::TEMP_TABLE),
                request: $gridRequest,
                columns: $columnMap,
                defaultOrder: static fn ($q) => $q->orderBy('seq'),
                tieBreaker: static fn ($q) => $q->orderBy('seq'),
            );

            $mysqlIds = $page->rows->pluck('row_id')->values()->all();
            $this->assertSame($case['expected'], $mysqlIds, "MySQL mismatch on case [{$case['name']}]");
            $mysqlResults[$case['name']] = $mysqlIds;
        }

        // Run the exact same fixture through the Node local matcher and compare case-by-case.
        $nodeScript = <<<'JS'
import { readFileSync } from 'node:fs';
import { filterAndSortLocalRows } from './resources/js/grid/adasi-ag-local-match.js';

const fixture = JSON.parse(readFileSync('./tests/fixtures/grid/qbe-parity-cases.json', 'utf8'));
const columns = [
  { field: 'name', type: 'text', searchable: true, filter: true },
  { field: 'code', type: 'text', searchable: true, filter: true },
  { field: 'qty', type: 'number', filter: true },
  { field: 'due_date', type: 'date', filter: true },
  { field: 'created_at', type: 'datetime', filter: true },
  { field: 'status', type: 'status', filter: true, allowedValues: ['open', 'closed', 'draft'] },
  { field: 'is_active', type: 'boolean', filter: true },
];
const columnMetaMap = Object.fromEntries(columns.map((c) => [c.field, c]));
const rows = fixture.rows.map((r) => ({
  id: r.id,
  cells: {
    name: { type: 'text', raw: r.name },
    code: { type: 'text', raw: r.code },
    qty: { type: 'number', raw: r.qty },
    due_date: { type: 'date', raw: r.due_date },
    created_at: { type: 'datetime', raw: r.created_at },
    status: { type: 'status', raw: r.status },
    is_active: { type: 'boolean', raw: r.is_active },
  },
}));
const out = {};
for (const tc of fixture.cases) {
  out[tc.name] = filterAndSortLocalRows(rows, {
    search: tc.search || '',
    filters: tc.filters || {},
    sort: tc.sort || [],
    columns,
    columnMetaMap,
    locale: 'en',
    businessTimezone: fixture.business_timezone,
  }).map((r) => r.id);
}
process.stdout.write(JSON.stringify(out));
JS;

        $process = new Process(['node', '--input-type=module', '-e', $nodeScript], base_path());
        $process->mustRun();
        $jsResults = json_decode($process->getOutput(), true, 512, JSON_THROW_ON_ERROR);

        $diffs = [];
        foreach ($mysqlResults as $caseName => $mysqlIds) {
            if (($jsResults[$caseName] ?? null) !== $mysqlIds) {
                $diffs[$caseName] = [
                    'mysql' => $mysqlIds,
                    'local_js' => $jsResults[$caseName] ?? null,
                ];
            }
        }

        $this->assertSame([], $diffs, 'QBE parity differences between MySQL and local JS matcher must be empty.');
    }
}
