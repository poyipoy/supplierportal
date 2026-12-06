<?php

namespace Tests\Feature\Security;

use App\Models\AuthAuditLog;
use App\Models\ExchangeRate;
use App\Models\MaterialMaster;
use App\Models\Period;
use App\Models\PurchaseOrder;
use App\Models\PurchaseRequisition;
use App\Models\Quotation;
use App\Models\Shipment;
use App\Models\User;
use App\Support\DataTables\SafeQueryDataTable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;
use Yajra\DataTables\Facades\DataTables;

class DataTablesLengthCapSecurityTest extends TestCase
{
    use RefreshDatabase;

    public function test_safe_datatables_engines_cap_extreme_lengths_and_block_pagination_bypasses(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $now = now()->format('Y-m-d H:i:s');

        $rows = [];
        for ($i = 1; $i <= 115; $i++) {
            $rows[] = [
                'user_id' => $admin->id,
                'event' => 'login_success',
                'email_attempted' => sprintf('user-%03d@example.test', $i),
                'ip_address' => '127.0.0.1',
                'created_at' => $now,
            ];
        }
        AuthAuditLog::query()->insert($rows);

        $defaultPageSize = (int) config('user_preferences.defaults.page_size', 25);

        $cases = [
            'extreme length capped at 100' => [
                'params' => ['draw' => 1, 'start' => 0, 'length' => 100000],
                'expectedCount' => SafeQueryDataTable::MAX_PAGE_LENGTH,
            ],
            'length 101 capped at 100' => [
                'params' => ['draw' => 1, 'start' => 0, 'length' => 101],
                'expectedCount' => SafeQueryDataTable::MAX_PAGE_LENGTH,
            ],
            'valid max length 100 preserved' => [
                'params' => ['draw' => 1, 'start' => 0, 'length' => 100],
                'expectedCount' => 100,
            ],
            'valid min length 1 preserved' => [
                'params' => ['draw' => 1, 'start' => 0, 'length' => 1],
                'expectedCount' => 1,
            ],
            'valid intermediate length 17 preserved' => [
                'params' => ['draw' => 1, 'start' => 5, 'length' => 17],
                'expectedCount' => 17,
            ],
            'negative one show-all bypass falls back to default' => [
                'params' => ['draw' => 1, 'start' => 0, 'length' => -1],
                'expectedCount' => $defaultPageSize,
            ],
            'zero length falls back to default' => [
                'params' => ['draw' => 1, 'start' => 0, 'length' => 0],
                'expectedCount' => $defaultPageSize,
            ],
            'large negative length falls back to default' => [
                'params' => ['draw' => 1, 'start' => 0, 'length' => -999],
                'expectedCount' => $defaultPageSize,
            ],
            'non-numeric length falls back to default' => [
                'params' => ['draw' => 1, 'start' => 0, 'length' => 'abc'],
                'expectedCount' => $defaultPageSize,
            ],
            'array length payload falls back to default' => [
                'params' => ['draw' => 1, 'start' => 0, 'length' => ['100000']],
                'expectedCount' => $defaultPageSize,
            ],
            'scientific notation length 1e6 capped at 100' => [
                'params' => ['draw' => 1, 'start' => 0, 'length' => '1e6'],
                'expectedCount' => SafeQueryDataTable::MAX_PAGE_LENGTH,
            ],
            'overflow float length 1e309 falls back to default' => [
                'params' => ['draw' => 1, 'start' => 0, 'length' => '1e309'],
                'expectedCount' => $defaultPageSize,
            ],
            'omitted start and length still enforces bounded pagination' => [
                'params' => ['draw' => 1],
                'expectedCount' => $defaultPageSize,
            ],
            'negative start offset clamped to zero without SQL error' => [
                'params' => ['draw' => 1, 'start' => -50, 'length' => 10],
                'expectedCount' => 10,
            ],
        ];

        foreach ($cases as $label => $case) {
            foreach (['eloquent', 'query'] as $engine) {
                $craftRequest = Request::create('/test-dt', 'GET', $case['params']);
                app()->instance('request', $craftRequest);
                app()->forgetInstance('datatables.request');

                $dt = $engine === 'eloquent'
                    ? DataTables::eloquent(AuthAuditLog::query())->addIndexColumn()
                    : DataTables::query(DB::table('auth_audit_logs'))->addIndexColumn();

                $json = $dt->toJson()->getData(true);

                $this->assertSame(115, $json['recordsTotal'], "[$engine] $label recordsTotal");
                $this->assertCount($case['expectedCount'], $json['data'], "[$engine] $label data count");
                if (($case['params']['start'] ?? 0) < 0) {
                    $this->assertSame(1, $json['data'][0]['DT_RowIndex'], "[$engine] negative start must clamp DT_RowIndex to 1");
                }
            }
        }

        // Misconfigured default page size above 100 must still clamp to MAX_PAGE_LENGTH.
        config()->set('user_preferences.defaults.page_size', 500);
        $craftRequest = Request::create('/test-dt', 'GET', ['draw' => 1]);
        app()->instance('request', $craftRequest);
        app()->forgetInstance('datatables.request');

        $clampedDefault = DataTables::eloquent(AuthAuditLog::query())->toJson()->getData(true);
        $this->assertCount(SafeQueryDataTable::MAX_PAGE_LENGTH, $clampedDefault['data']);

        // Extreme start offsets (PHP_INT_MAX / 1e308) must clamp safely below PHP_INT_MAX so
        // DataProcessor::$start (++$this->start) never throws a TypeError under limit() or skipPaging().
        foreach ([(string) PHP_INT_MAX, '1e308'] as $extremeStart) {
            foreach (['eloquent', 'query'] as $engine) {
                $craftRequest = Request::create('/test-dt', 'GET', [
                    'draw' => 1,
                    'start' => $extremeStart,
                    'length' => 5,
                ]);
                app()->instance('request', $craftRequest);
                app()->forgetInstance('datatables.request');

                $dt = $engine === 'eloquent'
                    ? DataTables::eloquent(AuthAuditLog::query())->limit(fn ($q) => $q->limit(5))->addIndexColumn()
                    : DataTables::query(DB::table('auth_audit_logs'))->limit(fn ($q) => $q->limit(5))->addIndexColumn();

                $json = $dt->toJson()->getData(true);
                $this->assertCount(5, $json['data'], "[$engine] start=$extremeStart with limitCallback");
                $this->assertIsInt($json['data'][0]['DT_RowIndex']);
            }
        }
    }

    public function test_live_http_datatables_endpoints_enforce_length_cap_under_extreme_and_malformed_inputs(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $purchasing = User::factory()->create(['role' => 'purchasing']);
        $supplier = User::factory()->create(['role' => 'supplier']);
        $supplier->supplierScopes()->firstOrCreate(['scope' => 'import']);
        $now = now()->format('Y-m-d H:i:s');

        $auditRows = [];
        $materialRows = [];
        for ($i = 1; $i <= 108; $i++) {
            $auditRows[] = [
                'user_id' => $admin->id,
                'event' => 'login_success',
                'email_attempted' => sprintf('cap-%03d@example.test', $i),
                'ip_address' => '127.0.0.1',
                'created_at' => $now,
            ];
            $materialRows[] = [
                'material_code' => sprintf('CAP-MAT-%03d', $i),
                'normalized_code' => sprintf('CAPMAT%03d', $i),
                'raw_category' => 'Alloy Steel',
                'hs_category' => MaterialMaster::HS_CATEGORY_ALLOY_ROUND_BAR_ROLLED,
                'density_profile' => MaterialMaster::DENSITY_STEEL,
                'manufacturer_scope' => MaterialMaster::MANUFACTURER_DAIDO,
                'is_active' => true,
                'created_by' => $admin->id,
                'updated_by' => $admin->id,
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }
        AuthAuditLog::query()->insert($auditRows);
        MaterialMaster::query()->insert($materialRows);

        $defaultPageSize = (int) config('user_preferences.defaults.page_size', 25);

        $populatedRoutes = [
            [$admin, route('admin.auth-audit-logs.data'), 108],
            [$admin, route('admin.material-masters.data'), 108],
            [$purchasing, route('purchasing.master-data.material-masters.data'), 108],
        ];

        foreach ($populatedRoutes as [$actor, $url, $minTotal]) {
            $this->actingAs($actor)
                ->withHeaders(['X-Requested-With' => 'XMLHttpRequest'])
                ->getJson($url.'?draw=1&start=0&length=100000')
                ->assertOk()
                ->assertJsonCount(SafeQueryDataTable::MAX_PAGE_LENGTH, 'data');

            $this->actingAs($actor)
                ->withHeaders(['X-Requested-With' => 'XMLHttpRequest'])
                ->getJson($url.'?draw=2&start=0&length=-1')
                ->assertOk()
                ->assertJsonCount($defaultPageSize, 'data');

            $this->actingAs($actor)
                ->withHeaders(['X-Requested-With' => 'XMLHttpRequest'])
                ->getJson($url.'?draw=3&start=0&length=0')
                ->assertOk()
                ->assertJsonCount($defaultPageSize, 'data');

            $this->actingAs($actor)
                ->withHeaders(['X-Requested-With' => 'XMLHttpRequest'])
                ->getJson($url.'?draw=4&start=0&length=notanumber')
                ->assertOk()
                ->assertJsonCount($defaultPageSize, 'data');

            $this->actingAs($actor)
                ->withHeaders(['X-Requested-With' => 'XMLHttpRequest'])
                ->getJson($url.'?draw=5')
                ->assertOk()
                ->assertJsonCount($defaultPageSize, 'data');

            $validRes = $this->actingAs($actor)
                ->withHeaders(['X-Requested-With' => 'XMLHttpRequest'])
                ->getJson($url.'?draw=6&start=0&length=10')
                ->assertOk()
                ->assertJsonCount(10, 'data');

            $this->assertGreaterThanOrEqual($minTotal, $validRes->json('recordsTotal'));
        }

        // Verify SQL LIMIT clause is clamped <= 100 on operational & query-builder endpoints too.
        $rate = ExchangeRate::create([
            'currency' => 'USD',
            'rate_to_idr' => 16000,
            'valid_from' => '2026-08-01',
            'created_by' => $purchasing->id,
        ]);
        $period = Period::create([
            'name' => 'Cap Period',
            'month' => 8,
            'year' => 2026,
            'status' => 'open',
            'created_by' => $purchasing->id,
        ]);
        $pr = PurchaseRequisition::create([
            'period_id' => $period->id,
            'created_by' => $purchasing->id,
            'pr_number' => 'REQ/08/2026/777',
            'status' => 'bidding',
        ]);
        $prItem = $pr->items()->create([
            'hs_code' => '7209.16.00',
            'material_name' => 'CAP_ALLOY',
            'quantity' => 2,
            'shape' => 'Flat',
            'thickness' => 2.5,
            'width' => 1000,
            'length' => 2000,
            'weight_needed' => 50,
        ]);
        $quotation = Quotation::create([
            'pr_id' => $pr->id,
            'supplier_id' => $supplier->id,
            'exchange_rate_id' => $rate->id,
            'currency' => 'USD',
            'status' => 'submitted',
            'submitted_at' => now(),
        ]);
        $quotation->items()->create([
            'pr_item_id' => $prItem->id,
            'price_per_kg' => 10,
            'amount' => 1000,
            'is_available' => true,
        ]);
        PurchaseOrder::create([
            'supplier_id' => $supplier->id,
            'currency' => 'USD',
            'exchange_rate_id' => $rate->id,
            'po_number' => 'PO/08/2026/777',
            'status' => 'active',
            'created_by' => $purchasing->id,
        ]);
        Shipment::create([
            'shipment_number' => 'SHP/08/2026/777',
            'supplier_id' => $supplier->id,
            'created_by' => $supplier->id,
            'status' => Shipment::STATUS_SUBMITTED,
            'shipment_date' => '2026-08-15',
        ]);

        $operationalRoutes = [
            [$purchasing, route('purchasing.purchase-orders.index')],
            [$purchasing, route('purchasing.requisitions.index')],
            [$purchasing, route('purchasing.shipments.index')],
            [$purchasing, route('purchasing.comparison.vs-best.data')],
            [$supplier, route('supplier.shipments.index')],
            [$supplier, route('supplier.purchase-orders.index')],
        ];

        foreach ($operationalRoutes as [$actor, $url]) {
            foreach ([
                ['length' => '100000', 'expectedLimit' => 100],
                ['length' => '-1', 'expectedLimit' => $defaultPageSize],
                ['length' => '0', 'expectedLimit' => $defaultPageSize],
                ['length' => 'abc', 'expectedLimit' => $defaultPageSize],
            ] as $payload) {
                DB::flushQueryLog();
                DB::enableQueryLog();
                $this->actingAs($actor)
                    ->withHeaders(['X-Requested-With' => 'XMLHttpRequest'])
                    ->getJson($url.'?'.http_build_query([
                        'draw' => 1,
                        'start' => 0,
                        'length' => $payload['length'],
                    ]))
                    ->assertOk();
                $sql = strtolower(collect(DB::getQueryLog())->pluck('query')->implode("\n"));
                DB::disableQueryLog();

                $this->assertStringContainsString(
                    'limit '.$payload['expectedLimit'].' offset 0',
                    $sql,
                    "Expected clamped SQL LIMIT {$payload['expectedLimit']} on [$url] for length={$payload['length']}"
                );
                $this->assertStringNotContainsString('limit 100000', $sql);
            }
        }
    }
}
