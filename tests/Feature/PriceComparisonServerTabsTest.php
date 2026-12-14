<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\HistoricalBenchmarkLine;
use App\Models\MaterialMaster;
use App\Models\PrItem;
use App\Models\PurchaseOrder;
use App\Models\User;
use App\Services\Pricing\HistoricalPriceQueryService;
use App\Support\BusinessTime;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

class PriceComparisonServerTabsTest extends TestCase
{
    use RefreshDatabase;

    private User $purchasing;

    protected function setUp(): void
    {
        parent::setUp();

        $this->purchasing = User::factory()->create([
            'role' => 'purchasing',
            'is_active' => true,
        ]);
    }

    public function test_inter_supplier_full_page_renders_server_tabs_container(): void
    {
        $response = $this->actingAs($this->purchasing)
            ->get(route('purchasing.comparison.inter-supplier'));

        $response->assertOk();
        $response->assertSee('id="purchasingComparisonContainer"', false);
        $response->assertSee('id="purchasingComparisonContent"', false);
        // #purchasingComparisonContent is a CSS Grid item of #purchasingComparisonContainer
        // (tw:grid); without tw:min-w-0 the grid item's default min-width: auto lets the wide
        // comparison-matrix-table (width: max-content) blow out the whole page horizontally
        // instead of scrolling inside its own <x-ui.data-table> wrapper.
        $response->assertSee('id="purchasingComparisonContent" class="tw:min-w-0 tw:max-w-full"', false);
        $response->assertSee('data-server-tab', false);
        $response->assertSee('data-tab-name="inter-supplier"', false);
        $response->assertSee('data-tab-name="historical"', false);
        $response->assertSee('data-tab-name="vs-best"', false);
    }

    public function test_inter_supplier_ajax_returns_json_fragment(): void
    {
        $response = $this->actingAs($this->purchasing)
            ->withHeaders(['X-Requested-With' => 'XMLHttpRequest'])
            ->get(route('purchasing.comparison.inter-supplier'));

        $response->assertOk();
        $response->assertJsonStructure(['html', 'tab', 'url']);
        $this->assertSame('inter-supplier', $response->json('tab'));
        $this->assertStringContainsString('interSupplierFilterForm', $response->json('html'));
        $this->assertStringContainsString('id="comparisonPrSearch"', $response->json('html'));
        $this->assertStringContainsString('aria-describedby="comparisonPrHelp"', $response->json('html'));
        $this->assertStringContainsString('tw:pointer-events-none tw:absolute tw:start-3', $response->json('html'));
        $this->assertStringContainsString('id="interSupplierConfig"', $response->json('html'));
        // Flush (default): the PR picker sits in the 360 workbench filter column with its zoom button.
        $this->assertStringContainsString('ui-workbench360__filter-grid', $response->json('html'));
        $this->assertStringContainsString('ui-comparison-pr-picker', $response->json('html'));

        // Card surface keeps its previous two-column filter row.
        config(['ui.flush_layout.enabled' => false]);
        $card = $this->actingAs($this->purchasing)
            ->withHeaders(['X-Requested-With' => 'XMLHttpRequest'])
            ->get(route('purchasing.comparison.inter-supplier'));
        $card->assertOk();
        $this->assertStringContainsString('aria-describedby="comparisonPrHelp"', $card->json('html'));
        $this->assertStringContainsString('tw:md:grid-cols-[minmax(0,1fr)_auto] tw:md:items-center', $card->json('html'));
        $this->assertStringNotContainsString('ui-workbench360__filter-grid', $card->json('html'));
    }

    public function test_historical_full_page_renders_server_tabs_container(): void
    {
        $response = $this->actingAs($this->purchasing)
            ->get(route('purchasing.comparison.historical'));

        $response->assertOk();
        $response->assertSee('id="purchasingComparisonContainer"', false);
        $response->assertSee('id="purchasingComparisonContent" class="tw:min-w-0 tw:max-w-full"', false);
        $response->assertSee('data-server-tab', false);
    }

    public function test_historical_ajax_returns_json_fragment(): void
    {
        $response = $this->actingAs($this->purchasing)
            ->withHeaders(['X-Requested-With' => 'XMLHttpRequest'])
            ->get(route('purchasing.comparison.historical'));

        $response->assertOk();
        $response->assertJsonStructure(['html', 'tab', 'url']);
        $this->assertSame('historical', $response->json('tab'));
        $this->assertStringContainsString('historicalFilterForm', $response->json('html'));
        $this->assertStringContainsString('id="historicalConfig"', $response->json('html'));
    }

    public function test_historical_data_payload_request_preserves_json_contract(): void
    {
        $response = $this->actingAs($this->purchasing)
            ->withHeaders(['X-Requested-With' => 'XMLHttpRequest'])
            ->get(route('purchasing.comparison.historical', ['view' => 'json']));

        $response->assertOk();
        $response->assertJsonStructure([
            'chartData',
            'tableData',
            'summary',
            'pagination',
            'periodView',
            'range',
            'rangeOptions',
            'materialName',
            'supplierName',
        ]);
        $this->assertNull($response->json('html'));
    }

    public function test_vs_best_full_page_renders_server_tabs_container(): void
    {
        $response = $this->actingAs($this->purchasing)
            ->get(route('purchasing.comparison.vs-best'));

        $response->assertOk();
        $response->assertSee('id="purchasingComparisonContainer"', false);
        $response->assertSee('id="purchasingComparisonContent" class="tw:min-w-0 tw:max-w-full"', false);
        $response->assertSee('id="vsBestTable"', false);
        $response->assertSee('id="vsBestMonthRange"', false);
    }

    public function test_vs_best_ajax_returns_json_fragment(): void
    {
        $response = $this->actingAs($this->purchasing)
            ->withHeaders(['X-Requested-With' => 'XMLHttpRequest'])
            ->get(route('purchasing.comparison.vs-best'));

        $response->assertOk();
        $response->assertJsonStructure(['html', 'tab', 'url']);
        $this->assertSame('vs-best', $response->json('tab'));
        $this->assertStringContainsString('id="vsBestTable"', $response->json('html'));
        $this->assertStringContainsString('id="vsBestConfig"', $response->json('html'));
        $this->assertStringContainsString('id="vsBestMonthRange"', $response->json('html'));
        // Flush: the period range is picked through the Quotation Periods zoom, not a date-range picker.
        $this->assertStringContainsString('data-vs-best-period', $response->json('html'));
        $this->assertStringContainsString('name="date_from" id="vsBestDateFrom"', $response->json('html'));
        $this->assertStringContainsString('name="date_to" id="vsBestDateTo"', $response->json('html'));
        $this->assertStringNotContainsString('data-adasi-date-range', $response->json('html'));
    }

    public function test_vs_best_grid_data_endpoint_supports_unfiltered_date_range(): void
    {
        $response = $this->actingAs($this->purchasing)
            ->getJson(route('purchasing.comparison.vs-best.grid-data', [
                'page' => 1,
                'per_page' => 10,
            ]));

        $response->assertOk();
        $response->assertJsonStructure([
            'meta' => [
                'version',
                'mode',
                'summary' => [
                    'total_rows',
                    'competitive_count',
                    'above_count',
                    'total_potential_difference_idr',
                    'average_diff_idr_per_kg',
                ],
            ],
            'pagination' => ['page', 'per_page', 'total', 'last_page'],
            'data',
        ]);
        $this->assertSame(1, $response->json('meta.version'));
        $this->assertIsInt($response->json('pagination.total'));
    }

    public function test_vs_best_caches_unfiltered_summary_and_prepopulates_view(): void
    {
        Cache::flush();

        // 1. Initial full page load with cold cache gets empty summary fallback
        $coldResponse = $this->actingAs($this->purchasing)
            ->get(route('purchasing.comparison.vs-best'));
        $coldResponse->assertOk();
        $this->assertSame(0, $coldResponse->viewData('summary')['total_rows']);

        // 2. Grid endpoint warms the cache for unfiltered default view
        $dataResponse = $this->actingAs($this->purchasing)
            ->getJson(route('purchasing.comparison.vs-best.grid-data', [
                'page' => 1,
                'per_page' => 10,
            ]));
        $dataResponse->assertOk();

        // Mission 07: the cached summary is keyed by evaluation date, currency (Q9), and benchmark version.
        // Gate 2 §3-C bumped v2 → v3, Historical Benchmark integration bumped v3 → v4, and the procurement
        // data version (PurchaseOrder::totalsCacheVersion()) joined the key in v5.
        $cacheKey = 'purchasing:vs_best_summary_unfiltered:v5:'.BusinessTime::today()->toDateString().':IDR:'.HistoricalBenchmarkLine::cacheVersion()
            .':'.PurchaseOrder::totalsCacheVersion();
        $this->assertTrue(Cache::has($cacheKey));
        $cachedSummary = Cache::get($cacheKey);
        $this->assertIsArray($cachedSummary);
        $this->assertArrayHasKey('total_rows', $cachedSummary);
        $this->assertArrayHasKey('competitive_count', $cachedSummary);

        // 3. Subsequent full page load pre-populates with cached summary (eliminates zero-flicker)
        $this->flushHeaders();
        $warmResponse = $this->actingAs($this->purchasing)
            ->get(route('purchasing.comparison.vs-best'));
        $warmResponse->assertOk();
        $this->assertSame($cachedSummary, $warmResponse->viewData('summary'));
    }

    public function test_historical_view_exposes_accessible_live_status_region_and_prevents_synthetic_submit(): void
    {
        config(['ui.flush_layout.enabled' => true]);

        $response = $this->actingAs($this->purchasing)
            ->get(route('purchasing.comparison.historical'));

        $response->assertOk();
        $response->assertSee('id="historicalResultsStatus" class="tw:sr-only" aria-live="polite"', false);
        $response->assertSee('id="historicalResults" class="tw:grid tw:gap-4" aria-busy="false"', false);
        $response->assertSee('id="historicalChartDialog"', false);
        $response->assertSee('data-comparison-open-chart', false);
        $response->assertDontSee('id="historicalChart"', false);
        $response->assertDontSee('id="historicalChartAxisSwitch"', false);
        $response->assertDontSee('id="historicalResults" class="tw:grid tw:gap-4" aria-live="polite"', false);

        config(['ui.flush_layout.enabled' => false]);
        $cardResponse = $this->actingAs($this->purchasing)
            ->get(route('purchasing.comparison.historical'));
        $cardResponse->assertOk();
        $cardResponse->assertSee('id="historicalChartAxisSwitch"', false);
        $cardResponse->assertSee('data-historical-axis-mode="period"', false);
        $cardResponse->assertSee('data-historical-axis-mode="material"', false);
        $cardResponse->assertSee('id="historicalChartAxisCapNote"', false);

        config(['ui.flush_layout.enabled' => true]);

        $fragment = $this->actingAs($this->purchasing)
            ->withHeaders(['X-Requested-With' => 'XMLHttpRequest'])
            ->get(route('purchasing.comparison.historical'));

        $fragment->assertOk();
        $this->assertStringContainsString('id="historicalResultsStatus" class="tw:sr-only" aria-live="polite"', $fragment->json('html'));
        $this->assertStringContainsString('aria-describedby="historicalKeyHint"', $fragment->json('html'));
        $this->assertStringContainsString('id="historicalKeyHint"', $fragment->json('html'));

        $scripts = file_get_contents(resource_path('views/purchasing/comparison/_scripts.blade.php'));
        $this->assertIsString($scripts);
        $this->assertStringNotContainsString(
            "filterForm.dispatchEvent(new Event('submit'",
            $scripts,
            'Historical filters without a selected material must sync URL state instead of dispatching an unhandled synthetic submit that triggers AdasiLoader'
        );
    }

    public function test_comparison_tabs_include_embed_param_when_rendered_inside_workspace_shell(): void
    {
        config(['ui.workspace_shell.enabled' => true]);

        $response = $this->actingAs($this->purchasing)
            ->get(route('purchasing.comparison.inter-supplier', [
                '_embed' => '1',
                'currency' => 'USD',
            ]));

        $response->assertOk();
        $response->assertSee('data-server-tabs-prefetch="false"', false);

        $html = $response->getContent();
        $this->assertIsString($html);
        $this->assertSame(1, preg_match_all('/<a\b(?=[^>]*\bdata-server-tab\b)(?=[^>]*\bdata-tab-name="historical")(?=[^>]*\bhref="([^"]+)")[^>]*>/', $html, $matches));
        $historicalHref = html_entity_decode($matches[1][0], ENT_QUOTES);
        $query = [];
        parse_str((string) parse_url($historicalHref, PHP_URL_QUERY), $query);

        $this->assertSame('1', $query['_embed'] ?? null, 'SSR comparison tab href inside _embed=1 frame must keep _embed=1 before JS/CDN boot');
        $this->assertSame('USD', $query['currency'] ?? null);
    }

    public function test_comparison_controllers_use_server_tabs_response_and_strip_embed_from_json_url(): void
    {
        foreach ([
            'inter-supplier' => 'purchasing.comparison.inter-supplier',
            'historical' => 'purchasing.comparison.historical',
            'vs-best' => 'purchasing.comparison.vs-best',
        ] as $expectedTab => $routeName) {
            $response = $this->actingAs($this->purchasing)
                ->withHeaders([
                    'X-Requested-With' => 'XMLHttpRequest',
                    'X-Adasi-Server-Tabs' => '1',
                ])
                ->get(route($routeName, ['_embed' => '1', 'currency' => 'USD']));

            $response->assertOk();
            $this->assertSame($expectedTab, $response->json('tab'));
            $resolvedUrl = (string) $response->json('url');
            $this->assertStringContainsString('currency=USD', $resolvedUrl);
            $this->assertStringNotContainsString('_embed=', $resolvedUrl, "ServerTabsResponse on {$routeName} must strip _embed=1 from history url");
        }
    }

    public function test_vs_best_renders_integrated_accessible_table_toolbar_without_default_datatables_chrome(): void
    {
        $response = $this->actingAs($this->purchasing)
            ->get(route('purchasing.comparison.vs-best'));

        $response->assertOk();
        // Flush (default): the filter form is the 360 workbench filter column.
        $response->assertSee('class="ui-workbench360__filter-grid" id="vsBestFilterForm"', false);
        $response->assertSee('id="vsBestTableSearch"', false);
        $response->assertSee('id="vsBestTableSearchClear"', false);
        $response->assertSee('id="vsBestPeriodDisplay"', false);
        $response->assertSee('data-ui-browse-trigger', false);
        // Material zoom inside the field (current-offer materials, `name|shape` values).
        $this->assertMatchesRegularExpression('/id="vsBestMaterialSelect"[\s\S]*?data-lookup-entity="vs_best_materials"[\s\S]*?data-lookup-proxy-for="#vsBestMaterialSelect"/', $response->getContent());
        $response->assertSee('enterkeyhint="search"', false);
        $response->assertDontSee('id="vsBestPageLength"', false);

        $fragment = $this->actingAs($this->purchasing)
            ->withHeaders([
                'X-Requested-With' => 'XMLHttpRequest',
                'X-Adasi-Server-Tabs' => '1',
            ])
            ->get(route('purchasing.comparison.vs-best', ['search' => 'SKD11']));

        $fragment->assertOk();
        $html = (string) $fragment->json('html');
        $this->assertStringContainsString('class="ui-workbench360__filter-grid" id="vsBestFilterForm"', $html);
        $this->assertStringContainsString('id="vsBestTableSearch"', $html);
        $this->assertStringContainsString('value="SKD11"', $html);
        $this->assertStringNotContainsString('id="vsBestPageLength"', $html);

        // Array query string (?search[value]=...) must not cause Array-to-string errors.
        $malformedSearch = $this->actingAs($this->purchasing)
            ->get(route('purchasing.comparison.vs-best', ['search' => ['value' => 'SKD11']]));
        $malformedSearch->assertOk();

        $response->assertSee('data-adasi-ag-grid', false);
        $response->assertSee('data-grid-mode="records"', false);
        $response->assertDontSee('cdn.datatables.net/3.1.5', false);

        $scripts = file_get_contents(resource_path('views/purchasing/comparison/_scripts.blade.php'));
        $this->assertIsString($scripts);
        $this->assertStringNotContainsString("topStart: 'pageLength'", $scripts);
        $this->assertStringNotContainsString("topEnd: 'search'", $scripts);
        $this->assertStringContainsString('adasi:ag-grid:loaded', $scripts);
        $this->assertStringContainsString('setSearch', $scripts);

        // Card surface keeps its previous full-width search region and filter grid (a full page: the
        // server-tab headers of the fragment request above must not carry over).
        config(['ui.flush_layout.enabled' => false]);
        $card = $this->flushHeaders()->actingAs($this->purchasing)->get(route('purchasing.comparison.vs-best'));
        $card->assertOk();
        $card->assertSee('<search class="tw:block tw:w-full"', false);
        $card->assertSee('class="ui-vs-best-filter-grid"', false);
        $card->assertSee('id="vsBestTableSearch"', false);
        $card->assertDontSee('ui-workbench360__filter-grid', false);
    }

    public function test_historical_flush_renders_multi_material_summary_in_modal_while_card_keeps_inline_grid(): void
    {
        $flatMat = MaterialMaster::create([
            'material_code' => '1.2316',
            'normalized_code' => '1.2316',
            'raw_category' => 'Tool Steel',
            'hs_category' => MaterialMaster::HS_CATEGORY_ALLOY_FLAT_BAR_ROLLED,
            'density_profile' => MaterialMaster::DENSITY_STEEL,
            'manufacturer_scope' => MaterialMaster::MANUFACTURER_DAIDO,
            'is_active' => true,
            'created_by' => $this->purchasing->id,
        ]);
        $roundMat = MaterialMaster::create([
            'material_code' => '1.2738',
            'normalized_code' => '1.2738',
            'raw_category' => 'Mold Steel',
            'hs_category' => MaterialMaster::HS_CATEGORY_ALLOY_FLAT_BAR_ROLLED,
            'density_profile' => MaterialMaster::DENSITY_STEEL,
            'manufacturer_scope' => MaterialMaster::MANUFACTURER_DAIDO,
            'is_active' => true,
            'created_by' => $this->purchasing->id,
        ]);

        HistoricalBenchmarkLine::create([
            'po_number' => 'PO-MODAL-1',
            'po_number_normalized' => HistoricalBenchmarkLine::normalizePoNumber('PO-MODAL-1'),
            'line_no' => 1,
            'po_date' => '2026-02-01',
            'po_datetime_utc' => Carbon::parse('2026-02-01 09:00:00', 'UTC'),
            'po_year' => 2026,
            'supplier_name' => 'PT Multi Test',
            'supplier_id' => null,
            'material_master_id' => $flatMat->id,
            'material_code_snapshot' => '1.2316',
            'shape' => PrItem::SHAPE_FLAT,
            'key_dimension' => '25.0000',
            'rounded_dimension' => 25,
            'ordered_weight_kg' => '100.0000',
            'currency' => 'IDR',
            'price_per_kg' => '80000.0000',
            'created_by' => $this->purchasing->id,
        ]);
        HistoricalBenchmarkLine::create([
            'po_number' => 'PO-MODAL-2',
            'po_number_normalized' => HistoricalBenchmarkLine::normalizePoNumber('PO-MODAL-2'),
            'line_no' => 2,
            'po_date' => '2026-02-02',
            'po_datetime_utc' => Carbon::parse('2026-02-02 09:00:00', 'UTC'),
            'po_year' => 2026,
            'supplier_name' => 'PT Multi Test',
            'supplier_id' => null,
            'material_master_id' => $roundMat->id,
            'material_code_snapshot' => '1.2738',
            'shape' => PrItem::SHAPE_ROUND,
            'key_dimension' => '50.0000',
            'rounded_dimension' => 50,
            'ordered_weight_kg' => '150.0000',
            'currency' => 'IDR',
            'price_per_kg' => '60000.0000',
            'created_by' => $this->purchasing->id,
        ]);

        $materialParams = [
            HistoricalPriceQueryService::encodeMaterialKey('1.2316', PrItem::SHAPE_FLAT, $flatMat->id),
            HistoricalPriceQueryService::encodeMaterialKey('1.2738', PrItem::SHAPE_ROUND, $roundMat->id),
        ];

        config(['ui.flush_layout.enabled' => true]);
        $flush = $this->actingAs($this->purchasing)
            ->get(route('purchasing.comparison.historical', [
                'materials' => $materialParams,
            ]));

        $flush->assertOk();
        $html = (string) $flush->getContent();
        $summaryPos = strpos($html, 'id="historicalMultiSummaryDialog"');
        $gridPos = strpos($html, 'id="historicalMultiSummaryGrid"');
        $overviewPos = strpos($html, 'id="historicalMultiOverview"');

        $this->assertNotFalse($overviewPos);
        $this->assertNotFalse($summaryPos);
        $this->assertNotFalse($gridPos);
        $this->assertLessThan($summaryPos, $overviewPos, 'Multi-material overview KPI block stays in top overview before modal dialogs');
        $this->assertGreaterThan($summaryPos, $gridPos, 'Summary by Material grid sits inside #historicalMultiSummaryDialog');
        $flush->assertSee('data-comparison-open-multi-summary', false);

        config(['ui.flush_layout.enabled' => false]);
        $card = $this->flushHeaders()->actingAs($this->purchasing)
            ->get(route('purchasing.comparison.historical', [
                'materials' => $materialParams,
            ]));

        $card->assertOk();
        $card->assertSee('id="historicalMultiSummaryGrid"', false);
        $card->assertDontSee('id="historicalMultiSummaryDialog"', false);
    }
}
