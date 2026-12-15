<?php

namespace Tests\Feature\Procurement;

use App\Models\AnnualExchangeRate;
use App\Models\ExchangeRate;
use App\Models\HistoricalBenchmarkLine;
use App\Models\MaterialMaster;
use App\Models\Period;
use App\Models\PrItem;
use App\Models\PurchaseOrder;
use App\Models\PurchaseRequisition;
use App\Models\Quotation;
use App\Models\ReferencePriceRule;
use App\Models\User;
use App\Services\Pricing\HistoricalReferencePriceService;
use App\Support\PageRegistry;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\Support\ReloadsPortalRoutes;
use Tests\TestCase;

class PriceComparisonResilienceTest extends TestCase
{
    use RefreshDatabase;
    use ReloadsPortalRoutes;

    private User $purchasing;

    private User $supplier;

    protected function setUp(): void
    {
        parent::setUp();

        $this->purchasing = User::factory()->create([
            'role' => 'purchasing',
            'is_active' => true,
        ]);
        $this->supplier = User::factory()->create([
            'role' => 'supplier',
            'is_active' => true,
            'name' => 'Resilience Test Supplier',
        ]);
    }

    public function test_portal_page_redirects_server_tabs_requests_to_resolved_internal_url_and_blocks_unauthorized_actors(): void
    {
        $this->reloadPortalRoutes([
            'portal_urls.context_urls.enabled' => true,
            'portal_urls.link_projection.enabled' => true,
            'portal_urls.long_hashids.enabled' => true,
            'portal_urls.long_hashids.length' => 40,
            'portal_urls.prefix.enabled' => true,
            'portal_urls.prefix.value' => 'v1/ADSI_DEV',
            'ui.workspace_shell.enabled' => true,
        ]);

        $routes = [
            'inter-supplier' => 'purchasing.comparison.inter-supplier',
            'historical' => 'purchasing.comparison.historical',
            'vs-best' => 'purchasing.comparison.vs-best',
        ];

        $headers = [
            'X-Adasi-Server-Tabs' => '1',
            'X-Requested-With' => 'XMLHttpRequest',
            'Accept' => 'application/json',
        ];

        foreach ($routes as $tab => $routeName) {
            $contextUrl = PageRegistry::contextUrl($routeName);
            $this->assertNotNull($contextUrl, "Missing projected context URL for {$routeName}");
            $expectedInternal = route($routeName);

            $response = $this->actingAs($this->purchasing)
                ->withHeaders($headers)
                ->get($contextUrl);

            $response->assertStatus(302)
                ->assertRedirect($expectedInternal);
            $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));

            $targetResponse = $this->actingAs($this->purchasing)
                ->withHeaders($headers)
                ->get((string) $response->headers->get('Location'));

            $targetResponse->assertOk()
                ->assertJsonStructure(['html', 'tab', 'url'])
                ->assertJsonPath('tab', $tab);

            // Unauthorized actor never learns internal target and receives 404 without Location header.
            $this->actingAs($this->supplier)
                ->withHeaders($headers)
                ->get($contextUrl)
                ->assertNotFound()
                ->assertHeaderMissing('Location');
        }
    }

    public function test_comparison_views_defer_chartjs_without_parser_blocking_script_tag(): void
    {
        $this->actingAs($this->purchasing);

        foreach ([
            'purchasing.comparison.inter-supplier',
            'purchasing.comparison.historical',
            'purchasing.comparison.vs-best',
        ] as $routeName) {
            $html = $this->get(route($routeName))
                ->assertOk()
                ->getContent();

            $this->assertStringNotContainsString(
                '<script src="https://cdn.jsdelivr.net/npm/chart.js@',
                $html,
                "{$routeName} must not block HTML parsing and app.js module boot with a synchronous Chart.js script tag."
            );
            $this->assertStringContainsString('https://cdn.jsdelivr.net/npm/chart.js@4.5.1/dist/chart.umd.min.js', $html);
            $this->assertStringContainsString('sha384-jb8JQMbMoBUzgWatfe6COACi2ljcDdZQ2OxczGA3bGNeWe+6DChMTBJemed7ZnvJ', $html);
            $this->assertStringContainsString('adasi:chartjs-ready', $html);
        }
    }

    public function test_historical_supporting_grid_data_avoids_chart_summarize_queries_across_multi_page_window(): void
    {
        ReferencePriceRule::create([
            'shape' => 'Flat',
            'category_key' => 'flat_resilience',
            'category_name' => 'Flat Resilience 1-100',
            'dimension_min' => 1,
            'dimension_max' => 100,
            'sort_order' => 1,
            'is_active' => true,
        ]);

        $master = MaterialMaster::create([
            'material_code' => 'Resilience Steel',
            'normalized_code' => 'RESILIENCE-STEEL',
            'description' => 'Resilience Test Steel',
            'is_active' => true,
        ]);

        AnnualExchangeRate::create([
            'year' => 2024,
            'revision' => 1,
            'currency' => 'USD',
            'rate_to_idr' => 16000,
            'created_by' => $this->purchasing->id,
        ]);

        $rate = ExchangeRate::create([
            'currency' => 'USD',
            'rate_to_idr' => 16000,
            'valid_from' => '2024-01-01',
            'created_by' => $this->purchasing->id,
        ]);

        $period = Period::create([
            'name' => 'Resilience Period',
            'month' => 1,
            'year' => 2024,
            'status' => 'open',
            'created_by' => $this->purchasing->id,
        ]);

        for ($i = 1; $i <= 55; $i++) {
            $pr = PurchaseRequisition::create([
                'period_id' => $period->id,
                'created_by' => $this->purchasing->id,
                'pr_number' => sprintf('REQ/RES/%03d', $i),
                'status' => 'completed',
            ]);
            $prItem = PrItem::create([
                'pr_id' => $pr->id,
                'material_master_id' => $master->id,
                'material_name' => 'Resilience Steel',
                'shape' => PrItem::SHAPE_FLAT,
                'thickness' => 10,
                'width' => 100,
                'length' => 200,
                'quantity' => 1,
                'weight_needed' => 10,
            ]);
            $poAt = Carbon::parse('2024-01-01', 'UTC')->addDays($i);
            $quotation = Quotation::create([
                'pr_id' => $pr->id,
                'supplier_id' => $this->supplier->id,
                'currency' => 'USD',
                'exchange_rate_id' => $rate->id,
                'status' => 'accepted',
                'submitted_at' => $poAt,
            ]);
            $quotation->items()->create([
                'pr_item_id' => $prItem->id,
                'is_available' => true,
                'price_per_kg' => 10 + $i,
                'amount' => (10 + $i) * 10,
            ]);
            $po = PurchaseOrder::create([
                'supplier_id' => $this->supplier->id,
                'currency' => 'USD',
                'exchange_rate_id' => $rate->id,
                'po_number' => sprintf('PO/RES/%03d', $i),
                'status' => 'completed',
                'created_by' => $this->purchasing->id,
            ]);
            $po->forceFill(['created_at' => $poAt, 'updated_at' => $poAt])->saveQuietly();
            $po->quotations()->attach($quotation->id);
        }

        $this->actingAs($this->purchasing);
        Cache::flush();

        DB::flushQueryLog();
        DB::enableQueryLog();
        try {
            $response = $this->getJson(route('purchasing.comparison.historical.grid-data', [
                'material_name' => 'Resilience Steel',
                'mode' => 'infinite',
                'start_row' => 0,
                'end_row' => 100,
            ]));
            $queries = DB::getQueryLog();
        } finally {
            DB::disableQueryLog();
        }

        $response->assertOk()
            ->assertJsonPath('pagination.total', 55)
            ->assertJsonCount(55, 'data')
            ->assertJsonPath('data.0.id', 'hist-r-0')
            ->assertJsonPath('data.54.id', 'hist-r-54');

        $this->assertNotNull($response->json('data.0.cells.change_pct.raw'));
        $this->assertNull($response->json('data.54.cells.change_pct.raw'));

        $summarizeQueries = array_filter(
            $queries,
            static fn (array $q): bool => str_contains($q['query'], 'DATE_FORMAT') || str_contains($q['query'], 'SUM((CASE')
        );
        $this->assertCount(
            0,
            $summarizeQueries,
            'historicalSupportingGridData must not execute chart summarize() queries.'
        );

        $ruleQueries = array_filter(
            $queries,
            static fn (array $q): bool => str_contains($q['query'], 'from `reference_price_rules`')
        );
        // Single-pass ceiling: activeCategoryOptions(), lines(), buildCompanyWideReferenceBenchmarks(),
        // and ReferencePriceRuleResolver::preload() each run at most once regardless of window size.
        $this->assertLessThanOrEqual(
            4,
            count($ruleQueries),
            'historicalSupportingGridData must not re-run the entire historical() pipeline once per 50-row page.'
        );

        // Out-of-range offsets must stay empty instead of clamping to the last page.
        $this->getJson(route('purchasing.comparison.historical.grid-data', [
            'material_name' => 'Resilience Steel',
            'mode' => 'infinite',
            'start_row' => 100,
            'end_row' => 150,
        ]))
            ->assertOk()
            ->assertJsonPath('pagination.total', 55)
            ->assertJsonCount(0, 'data');
    }

    public function test_historical_reference_service_caches_active_po_numbers_across_preloads_and_invalidates_on_po_bump(): void
    {
        $rule = ReferencePriceRule::create([
            'shape' => 'Flat',
            'category_key' => 'flat_cache_check',
            'category_name' => 'Flat Cache Check 1-50',
            'dimension_min' => 1,
            'dimension_max' => 50,
            'sort_order' => 1,
            'is_active' => true,
        ]);

        $master = MaterialMaster::create([
            'material_code' => 'CACHE-MAT-01',
            'normalized_code' => 'CACHE-MAT-01',
            'description' => 'Cache Test Steel',
            'is_active' => true,
        ]);

        HistoricalBenchmarkLine::create([
            'po_number' => 'PO-BM-CACHE-1',
            'po_number_normalized' => HistoricalBenchmarkLine::normalizePoNumber('PO-BM-CACHE-1'),
            'line_no' => 1,
            'po_date' => '2025-05-01',
            'po_datetime_utc' => '2025-05-01 00:00:00',
            'po_year' => 2025,
            'supplier_name' => 'PT Imported Benchmark',
            'material_master_id' => $master->id,
            'material_code_snapshot' => $master->material_code,
            'shape' => 'Flat',
            'key_dimension' => '10',
            'rounded_dimension' => 10,
            'ordered_weight_kg' => '50.000',
            'currency' => 'IDR',
            'price_per_kg' => '100000.0000',
            'created_by' => $this->purchasing->id,
            'updated_by' => $this->purchasing->id,
        ]);

        $rate = ExchangeRate::create([
            'currency' => 'USD',
            'rate_to_idr' => 16000,
            'valid_from' => '2025-01-01',
            'created_by' => $this->purchasing->id,
        ]);

        PurchaseOrder::create([
            'supplier_id' => $this->supplier->id,
            'currency' => 'USD',
            'exchange_rate_id' => $rate->id,
            'po_number' => 'PO-ACTIVE-CACHE-1',
            'status' => 'completed',
            'created_by' => $this->purchasing->id,
        ]);

        Cache::flush();
        $service = app(HistoricalReferencePriceService::class);
        $pairs = [['material_master_id' => $master->id, 'shape' => 'Flat', 'rule' => $rule]];

        $countActivePoPlucks = function (callable $fn): int {
            DB::flushQueryLog();
            DB::enableQueryLog();
            try {
                $fn();
                $queries = DB::getQueryLog();
            } finally {
                DB::disableQueryLog();
            }

            return count(array_filter(
                $queries,
                static fn (array $q): bool => str_contains($q['query'], 'from `purchase_orders`')
                    && str_contains($q['query'], 'select `po_number`')
            ));
        };

        $service->clearMemo();
        $this->assertSame(1, $countActivePoPlucks(fn () => $service->preloadForMaterialRules($pairs)));

        $service->clearMemo();
        $this->assertSame(
            0,
            $countActivePoPlucks(fn () => $service->preloadForMaterialRules($pairs)),
            'Active normalized PO numbers should be cached across requests until PO totals version bumps.'
        );

        PurchaseOrder::bumpTotalsCacheVersion();
        $service->clearMemo();
        $this->assertSame(
            1,
            $countActivePoPlucks(fn () => $service->preloadForMaterialRules($pairs)),
            'Bumping PurchaseOrder totals cache version must invalidate cached active PO numbers.'
        );
    }
}
