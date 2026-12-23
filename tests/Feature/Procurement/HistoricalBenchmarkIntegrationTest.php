<?php

namespace Tests\Feature\Procurement;

use App\Enums\PurchaseRequisitionStatus;
use App\Models\AnnualExchangeRate;
use App\Models\AwardReferencePriceSnapshot;
use App\Models\HistoricalBenchmarkLine;
use App\Models\MaterialMaster;
use App\Models\PrItem;
use App\Models\PurchaseOrder;
use App\Models\PurchaseRequisition;
use App\Models\Quotation;
use App\Models\ReferencePriceCalculationSnapshot;
use App\Models\ReferencePriceCalculationSource;
use App\Models\ReferencePriceImport;
use App\Models\ReferencePriceRule;
use App\Models\User;
use App\Services\Pricing\HistoricalReferencePriceService;
use App\Services\PrItemAwardService;
use App\Services\PurchaseOrderGenerationService;
use App\Support\BusinessTime;
use App\Support\Grid\PriceComparisonLocalGrids;
use App\Support\HashidCodec;
use App\Support\Procurement\LogisticsTerms;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Tests\TestCase;

class HistoricalBenchmarkIntegrationTest extends TestCase
{
    use ProcurementFixtures;
    use RefreshDatabase;

    private MaterialMaster $material;

    private User $secondSupplier;

    private ReferencePriceRule $mainRule;

    private ReferencePriceRule $altRule;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpProcurementActors();
        $this->secondSupplier = User::factory()->create(['role' => 'supplier', 'is_active' => true]);

        $this->material = MaterialMaster::create([
            'material_code' => 'SKD11-INT',
            'normalized_code' => 'SKD11-INT',
            'raw_category' => 'Alloy Steel',
            'hs_category' => MaterialMaster::HS_CATEGORY_ALLOY_FLAT_BAR_ROLLED,
            'density_profile' => MaterialMaster::DENSITY_STEEL,
            'manufacturer_scope' => MaterialMaster::MANUFACTURER_DAIDO,
            'is_active' => true,
            'created_by' => $this->purchasing->id,
        ]);

        $this->mainRule = ReferencePriceRule::create([
            'material_master_id' => $this->material->id,
            'shape' => PrItem::SHAPE_FLAT,
            'category_key' => '16-50',
            'category_name' => '16-50 mm',
            'dimension_min' => 16,
            'dimension_max' => 50,
            'status' => ReferencePriceRule::STATUS_ACTIVE,
            'sort_order' => 1,
            'created_by' => $this->purchasing->id,
        ]);

        $this->altRule = ReferencePriceRule::create([
            'material_master_id' => $this->material->id,
            'shape' => PrItem::SHAPE_FLAT,
            'category_key' => '51-100',
            'category_name' => '51-100 mm',
            'dimension_min' => 51,
            'dimension_max' => 100,
            'status' => ReferencePriceRule::STATUS_ACTIVE,
            'sort_order' => 2,
            'created_by' => $this->purchasing->id,
        ]);

        foreach ([2025 => '15000.0000', 2026 => '16000.0000'] as $yr => $rate) {
            AnnualExchangeRate::create([
                'year' => $yr,
                'revision' => 1,
                'currency' => 'USD',
                'rate_to_idr' => $rate,
                'created_by' => $this->purchasing->id,
            ]);
        }
    }

    public function test_review_quotation_shows_historical_benchmark_alternative_sources_and_stays_constant_query_count(): void
    {
        $this->travelTo(BusinessTime::parseDate('2026-10-15')->setTime(10, 0)->utc());

        // Historical 2026 YTD PO in 16-50 (USD 4.2500/kg) and 51-100 (USD 6.7500/kg)
        $this->createHistoryPo(thickness: 25, pricePerKg: '4.2500', createdAt: '2026-03-01 09:00:00', supplier: $this->supplier, poNumber: 'PO-REV-MAIN');
        $this->createHistoryPo(thickness: 65, pricePerKg: '6.7500', createdAt: '2026-04-01 09:00:00', supplier: $this->secondSupplier, poNumber: 'PO-REV-ALT');
        // 2025 PO should NOT alter Current Year YTD (2026) on Review Quotation
        $this->createHistoryPo(thickness: 25, pricePerKg: '1.0000', createdAt: '2025-05-01 09:00:00', supplier: $this->supplier, poNumber: 'PO-REV-2025');

        $pr = $this->createMappedPr(thickness: 20, count: 1);
        $quotation = $this->createQuotation($pr, [['price_per_kg' => 5.0]]);
        $quotation->items[0]->forceFill([
            'available_thickness' => 60, // Offered falls into 51-100 alternative category
            'available_width' => 100,
            'available_length' => 200,
        ])->save();

        $response = $this->actingAs($this->purchasing)
            ->get(route('purchasing.quotations.show', $quotation))
            ->assertOk();

        $response->assertSee('data-reference-price', false)
            ->assertSee('data-reference-alternative', false)
            ->assertSee('data-reference-sources', false)
            ->assertSee('4.25')
            ->assertSee('6.75')
            ->assertSee('PO-REV-MAIN')
            ->assertSee('PO-REV-ALT')
            ->assertDontSee('PO-REV-2025');

        // PO sources open via the toolbar Actions menu into a 2-level zoom dialog (materials -> PO sources),
        // never as buttons inside table cells or nested <dialog> inside <table>.
        $response->assertSee('data-ui-modal-open="#quotationReferenceSourcesModal"', false)
            ->assertSee('id="quotationReferenceSourcesModal"', false)
            ->assertSee('data-ui-modal-open="#refSources-', false)
            ->assertSee('data-reference-sources-dialog', false)
            ->assertSee('Back to Materials')
            ->assertDontSee('<details class="tw:mt-1 tw:text-start" data-reference-sources>', false);

        // Zero inputs/selects/forms or PO-source modal buttons inside detail table
        $html = $response->getContent();
        $this->assertDoesNotMatchRegularExpression('/data-quotation-readonly(?:(?!<\/table>)[\s\S])*<dialog\b/i', $html, 'A <dialog> must not be nested inside the detail table.');
        $this->assertDoesNotMatchRegularExpression('/data-quotation-readonly(?:(?!<\/table>)[\s\S])*data-ui-modal-open="#refSources-/i', $html, 'PO source modal buttons must not be rendered inside table cells.');
        $this->assertDoesNotMatchRegularExpression('/data-quotation-readonly(?:(?!<\/table>)[\s\S])*<(input|select|textarea|form)\b/i', $html);
        $this->assertDoesNotMatchRegularExpression('/id="quotationReferenceSourcesModal"(?:(?!<\/dialog>)[\s\S])*data-reference-sources-dialog/i', $html, 'Level-2 PO source dialogs must be siblings after Level-1 dialog.');

        // Supplier view remains strictly isolated
        $this->actingAs($this->supplier)
            ->get(route('supplier.quotations.show', $quotation))
            ->assertOk()
            ->assertDontSee('data-reference-price', false)
            ->assertDontSee('data-reference-alternative', false)
            ->assertDontSee('PO-REV-MAIN');

        // O(1) query count scaling across 1 vs 4 items
        $oneItemPr = $this->createMappedPr(thickness: 20, count: 1);
        $oneItemQuote = $this->createQuotation($oneItemPr, [['price_per_kg' => 5.0]]);
        $oneItemQuote->items[0]->forceFill(['available_thickness' => 60])->save();

        $fourItemPr = $this->createMappedPr(thickness: 20, count: 4);
        $fourItemQuote = $this->createQuotation($fourItemPr, array_fill(0, 4, ['price_per_kg' => 5.0]));
        $fourItemQuote->items->each(fn ($item) => $item->forceFill(['available_thickness' => 60])->save());

        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->actingAs($this->purchasing)->get(route('purchasing.quotations.show', $oneItemQuote))->assertOk();
        $oneCount = count(DB::getQueryLog());

        DB::flushQueryLog();
        $this->actingAs($this->purchasing)->get(route('purchasing.quotations.show', $fourItemQuote))->assertOk();
        $fourCount = count(DB::getQueryLog());
        DB::disableQueryLog();

        $this->assertSame($oneCount, $fourCount, 'Purchasing Review Quotation query count must be O(1) across item counts.');
    }

    public function test_inter_supplier_shows_offer_deltas_alternative_benchmark_and_source_drilldown(): void
    {
        // Matrix/indicator markup is the card surface; Flush carries the same cells in the offer and benchmark grids.
        config(['ui.flush_layout.enabled' => false]);
        $this->travelTo(BusinessTime::parseDate('2026-10-15')->setTime(10, 0)->utc());

        $this->createHistoryPo(thickness: 25, pricePerKg: '5.0000', createdAt: '2026-03-10 10:00:00', supplier: $this->supplier, poNumber: 'PO-IND-MAIN');
        $this->createHistoryPo(thickness: 65, pricePerKg: '6.0000', createdAt: '2026-04-10 10:00:00', supplier: $this->secondSupplier, poNumber: 'PO-IND-ALT');

        $pr = $this->createMappedPr(thickness: 25, count: 1);
        $q1 = $this->createQuotation($pr, [['price_per_kg' => 5.5]], Quotation::STATUS_SUBMITTED, $this->supplier);
        $q2 = $this->createQuotation($pr, [['price_per_kg' => 6.0]], Quotation::STATUS_SUBMITTED, $this->secondSupplier);
        $q2->items[0]->forceFill(['available_thickness' => 65])->save();

        $html = $this->actingAs($this->purchasing)
            ->get(route('purchasing.comparison.inter-supplier', ['pr_id' => $pr->getRouteKey()]))
            ->assertOk()
            ->getContent();

        $this->assertStringContainsString('data-offer-ref-delta', $html);
        $this->assertStringContainsString('data-offer-ref-alternative', $html);
        $this->assertStringContainsString('51-100 mm', $html);
        $this->assertStringContainsString('PO-IND-MAIN', $html);
        $this->assertStringContainsString('data-reference-sources', $html);
    }

    public function test_vs_best_grid_compares_current_offers_with_the_historical_benchmark_reference(): void
    {
        $this->travelTo(BusinessTime::parseDate('2026-10-15')->setTime(10, 0)->utc());

        // Benchmark: one 2026 PO at USD 5/kg (IDR 80,000 at the 2026 annual rate), all suppliers.
        $this->createHistoryPo(thickness: 25, pricePerKg: '5.0000', createdAt: '2026-03-10 10:00:00', supplier: $this->secondSupplier, poNumber: 'PO-VSB-REF');

        $pr = $this->createMappedPr(thickness: 25, count: 1);
        $quote = $this->createQuotation($pr, [['price_per_kg' => 5.5]], Quotation::STATUS_SUBMITTED, $this->supplier);
        $itemId = (string) $quote->items[0]->id;

        $grid = $this->actingAs($this->purchasing)
            ->getJson(route('purchasing.comparison.vs-best.grid-data', ['start_row' => 0, 'end_row' => 25]))
            ->assertOk()
            ->json();

        $row = collect($grid['data'])->firstWhere('id', $itemId);
        $this->assertNotNull($row, 'The current offer must be listed on the vs-best grid.');
        $this->assertEqualsWithDelta(80000.0, (float) $row['cells']['reference_price']['raw'], 0.0001);
        $this->assertSame('16-50 mm', $row['cells']['reference_price']['subtitle']);
        // USD 5.5 at the same annual rate is 10% above the company reference.
        $this->assertSame('status', $row['cells']['ref_delta']['type']);
        $this->assertEqualsWithDelta(10.0, (float) $row['cells']['ref_delta']['raw'], 0.0001);
        $this->assertSame('error', $row['cells']['ref_delta']['tone']);
    }

    public function test_historical_page_renders_company_wide_reference_independent_of_supplier_filter(): void
    {
        $this->travelTo(BusinessTime::parseDate('2026-10-15')->setTime(10, 0)->utc());

        // Supplier 1 supplied in 2025 only, Supplier 2 supplied in 2026 (USD 5 -> IDR 80,000)
        $this->createHistoryPo(thickness: 25, pricePerKg: '4.0000', createdAt: '2025-05-01 09:00:00', supplier: $this->supplier, poNumber: 'PO-HIST-SUP1');
        $this->createHistoryPo(thickness: 25, pricePerKg: '5.0000', createdAt: '2026-06-01 09:00:00', supplier: $this->secondSupplier, poNumber: 'PO-HIST-SUP2');

        $materialKey = $this->material->material_code.'|Flat';

        // Filtered strictly to Supplier 1 -> Company-Wide panel MUST still include Supplier 2's 2026 PO!
        $html = $this->actingAs($this->purchasing)
            ->get(route('purchasing.comparison.historical', [
                'supplier_id' => $this->supplier->getRouteKey(),
                'materials' => [$materialKey],
            ]))
            ->assertOk()
            ->getContent();

        $this->assertStringContainsString('data-company-reference-panel', $html);

        // Bare view=json keeps 14 keys; include_reference=1 adds companyReferenceBenchmarks
        $bare = $this->actingAs($this->purchasing)
            ->getJson(route('purchasing.comparison.historical', [
                'view' => 'json',
                'supplier_id' => $this->supplier->getRouteKey(),
                'materials' => [$materialKey],
            ]))
            ->assertOk()
            ->json();
        $this->assertArrayNotHasKey('companyReferenceBenchmarks', $bare);

        $withRef = $this->actingAs($this->purchasing)
            ->getJson(route('purchasing.comparison.historical', [
                'view' => 'json',
                'include_reference' => '1',
                'supplier_id' => $this->supplier->getRouteKey(),
                'materials' => [$materialKey],
            ]))
            ->assertOk()
            ->json();
        $this->assertArrayHasKey('companyReferenceBenchmarks', $withRef);
        $this->assertSame('16-50', $withRef['companyReferenceBenchmarks']['items'][0]['category_key']);
        $this->assertSame('80000.0000', $withRef['companyReferenceBenchmarks']['items'][0]['ytd_summary']['weighted_average']);
        // The References dialog is a summary (Infor "References" zoom): one category × year grid per material,
        // no rule switch, KPI block or PO source list; the lines stay on the Historical Benchmark page.
        $refHtml = $withRef['companyReferenceHtml'];
        $this->assertStringContainsString('id="historicalCompanyRefCategories_0"', $refHtml);
        $this->assertStringNotContainsString('historicalCompanyRefSources_0', $refHtml);
        $this->assertStringNotContainsString('historicalCompanyRefYearly_0', $refHtml);
        $this->assertStringNotContainsString('data-company-ref-rule-select', $refHtml);
        $this->assertStringNotContainsString('PO-HIST-SUP2', $refHtml);
        $this->assertStringNotContainsString('<details', $refHtml);
        $this->assertStringNotContainsString('<table', $refHtml);
        $this->assertStringContainsString('data-company-ref-benchmark-link', $refHtml);
        $this->assertStringContainsString('tab=benchmark', html_entity_decode($refHtml));
        $this->assertStringContainsString('id="historicalCompanyRefCategories_0"', $html);
        $this->assertStringNotContainsString('id="companyReferenceI18n"', $html);

        // Each item lists every rule category that has benchmark lines, newest year first, with its basis.
        $categories = $withRef['companyReferenceBenchmarks']['items'][0]['categories'];
        $this->assertSame(['16-50'], array_column($categories, 'category_key'));
        $this->assertSame(2026, $categories[0]['years'][0]['year']);
        $this->assertTrue($categories[0]['years'][0]['is_ytd']);
        $this->assertSame('80000.0000', $categories[0]['years'][0]['weighted_average']);

        // Category selection via ref_rule hashid picks alternative rule (51-100)
        $withAltRule = $this->actingAs($this->purchasing)
            ->getJson(route('purchasing.comparison.historical', [
                'view' => 'json',
                'include_reference' => '1',
                'materials' => [$materialKey],
                'ref_rule' => HashidCodec::encode((int) $this->altRule->id),
            ]))
            ->assertOk()
            ->json();
        $this->assertSame('51-100', $withAltRule['companyReferenceBenchmarks']['items'][0]['category_key']);

        // PR mode exposes companyReferenceBenchmark
        $pr = $this->createMappedPr(thickness: 25, count: 1);
        $this->createQuotation($pr, [['price_per_kg' => 5.5]], Quotation::STATUS_SUBMITTED, $this->supplier);
        $this->actingAs($this->purchasing)
            ->get(route('purchasing.comparison.historical', ['pr_id' => $pr->getRouteKey()]))
            ->assertOk()
            ->assertSee('data-company-reference-panel', false)
            ->assertSee('id="historicalPrCompanyRefCategories_0"', false);
    }

    public function test_historical_grid_rows_compare_each_line_with_the_company_reference_of_its_year(): void
    {
        $this->travelTo(BusinessTime::parseDate('2026-10-15')->setTime(10, 0)->utc());

        // 2025, same KG: Supplier 1 USD 4 (IDR 60,000), Supplier 2 USD 6 -> company 2025 average USD 5 = IDR 75,000.
        $this->createHistoryPo(thickness: 25, pricePerKg: '4.0000', createdAt: '2025-05-01 09:00:00', supplier: $this->supplier, poNumber: 'PO-GRID-SUP1');
        $this->createHistoryPo(thickness: 25, pricePerKg: '6.0000', createdAt: '2025-07-01 09:00:00', supplier: $this->secondSupplier, poNumber: 'PO-GRID-SUP2');

        $params = [
            'view' => 'json',
            'supplier_id' => $this->supplier->getRouteKey(),
            'materials' => [$this->material->material_code.'|Flat'],
            'currency' => 'IDR',
        ];

        // The bare JSON contract is untouched: no grid keys and no reference fields on tableData rows.
        $bare = $this->actingAs($this->purchasing)
            ->getJson(route('purchasing.comparison.historical', $params))
            ->assertOk()
            ->json();
        $this->assertArrayNotHasKey('tableGrid', $bare);
        $this->assertArrayNotHasKey('summaryGrid', $bare);
        $this->assertCount(1, $bare['tableData']);
        $this->assertArrayNotHasKey('company_ref_price', $bare['tableData'][0]);

        $grid = $this->actingAs($this->purchasing)
            ->getJson(route('purchasing.comparison.historical', $params + ['include_grid' => '1']))
            ->assertOk()
            ->json();

        $this->assertSame('monthly', $grid['tableGrid']['periodView']);
        $this->assertCount(1, $grid['tableGrid']['rows']);
        $cells = $grid['tableGrid']['rows'][0]['cells'];

        // The supplier filter keeps only Supplier 1's line, but its reference is the all-supplier 2025 average.
        $this->assertEqualsWithDelta(75000.0, (float) $cells['company_ref_price']['raw'], 0.0001);
        $this->assertStringContainsString('2025', (string) $cells['company_ref_price']['subtitle']);
        $this->assertSame('status', $cells['company_ref_delta']['type']);
        $this->assertEqualsWithDelta(-20.0, (float) $cells['company_ref_delta']['raw'], 0.0001);
        $this->assertSame('success', $cells['company_ref_delta']['tone']);

        // Zero-HTML grid contract: PR links are root-relative and no cell carries markup.
        $this->assertStringStartsWith('/', (string) $cells['pr_number']['href']);
        $this->assertStringNotContainsString('<', json_encode($grid['tableGrid']['rows'], JSON_THROW_ON_ERROR));
        $this->assertArrayHasKey('summaryGrid', $grid);

        // The page renders the reference as hidden grid columns plus a References-menu dialog, not a second table.
        $page = $this->actingAs($this->purchasing)
            ->get(route('purchasing.comparison.historical', array_diff_key($params, ['view' => true])))
            ->assertOk()
            ->assertSee('id="historicalCompanyRefToggle"', false)
            ->assertSee('id="historicalCompanyReferenceDialog"', false)
            ->assertSee('data-company-reference-panel', false)
            ->getContent();

        // The toggle and the monthly/yearly switch read their column lists from this attribute, so it must
        // render as JSON (Blade directives such as @json are not compiled inside component attributes).
        $this->assertMatchesRegularExpression('/data-period-fields="([^"]*)"/', $page);
        preg_match('/data-period-fields="([^"]*)"/', $page, $attribute);
        $periodFields = json_decode(html_entity_decode($attribute[1], ENT_QUOTES | ENT_HTML5), true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame(PriceComparisonLocalGrids::COMPANY_REFERENCE_FIELDS, $periodFields['reference']);
        $this->assertSame(PriceComparisonLocalGrids::SUPPORTING_MONTHLY_FIELDS, $periodFields['monthly']);
        $this->assertSame(PriceComparisonLocalGrids::SUPPORTING_YEARLY_FIELDS, $periodFields['yearly']);
    }

    public function test_company_reference_columns_compare_each_line_with_its_own_rule_category(): void
    {
        $this->travelTo(BusinessTime::parseDate('2026-10-15')->setTime(10, 0)->utc());

        // 16-50 mm and 51-100 mm lines in the same year: prices differ by category, so each line is compared
        // with the benchmark of its own category (USD 5 and USD 9 at the 2025 rate of IDR 15,000).
        $this->createHistoryPo(thickness: 25, pricePerKg: '5.0000', createdAt: '2025-05-01 09:00:00', supplier: $this->supplier, poNumber: 'PO-CAT-MAIN');
        $this->createHistoryPo(thickness: 65, pricePerKg: '9.0000', createdAt: '2025-06-01 09:00:00', supplier: $this->supplier, poNumber: 'PO-CAT-ALT');

        $params = [
            'view' => 'json',
            'materials' => [$this->material->material_code.'|Flat'],
            'currency' => 'IDR',
            'include_grid' => '1',
        ];

        $monthly = $this->actingAs($this->purchasing)
            ->getJson(route('purchasing.comparison.historical', $params))
            ->assertOk()
            ->json();
        $byCategory = collect($monthly['tableGrid']['rows'])
            ->keyBy(fn (array $row) => (string) $row['cells']['category']['formatted']);
        $this->assertCount(2, $byCategory);

        $main = $byCategory->first(fn (array $row) => str_starts_with((string) $row['cells']['category']['formatted'], '16-50 mm'));
        $alt = $byCategory->first(fn (array $row) => str_starts_with((string) $row['cells']['category']['formatted'], '51-100 mm'));
        $this->assertNotNull($main);
        $this->assertNotNull($alt);

        $this->assertEqualsWithDelta(75000.0, (float) $main['cells']['company_ref_price']['raw'], 0.0001);
        $this->assertSame('2025 · 16-50 mm', $main['cells']['company_ref_price']['subtitle']);
        $this->assertSame('status', $main['cells']['company_ref_delta']['type']);

        // The 51-100 mm line is no longer "outside" the benchmark: it gets its own category's reference.
        $this->assertEqualsWithDelta(135000.0, (float) $alt['cells']['company_ref_price']['raw'], 0.0001);
        $this->assertSame('2025 · 51-100 mm', $alt['cells']['company_ref_price']['subtitle']);
        $this->assertSame('status', $alt['cells']['company_ref_delta']['type']);
        $this->assertEqualsWithDelta(0.0, (float) $alt['cells']['company_ref_delta']['raw'], 0.0001);

        // The References dialog lists both categories for the material.
        $withRef = $this->actingAs($this->purchasing)
            ->getJson(route('purchasing.comparison.historical', $params + ['include_reference' => '1']))
            ->assertOk()
            ->json();
        $categories = $withRef['companyReferenceBenchmarks']['items'][0]['categories'];
        $this->assertSame(['16-50', '51-100'], array_column($categories, 'category_key'));
        $this->assertSame('135000.0000', $categories[1]['years'][0]['weighted_average']);
        $this->assertSame(1, $categories[1]['years'][0]['po_count']);

        // Yearly rows aggregate every category of the material, so they are never compared with one category.
        $yearly = $this->actingAs($this->purchasing)
            ->getJson(route('purchasing.comparison.historical', $params + ['period_view' => 'yearly']))
            ->assertOk()
            ->json();
        $this->assertSame('yearly', $yearly['tableGrid']['periodView']);
        $this->assertNotEmpty($yearly['tableGrid']['rows']);
        foreach ($yearly['tableGrid']['rows'] as $row) {
            $this->assertNull($row['cells']['company_ref_price']['raw']);
            $this->assertSame(
                __('purchasing.comparison_analytics.company_ref_mixed_categories'),
                $row['cells']['company_ref_price']['formatted'],
            );
        }
    }

    public function test_supporting_data_grid_feed_serves_records_windows_with_the_page_filters(): void
    {
        $this->travelTo(BusinessTime::parseDate('2026-10-15')->setTime(10, 0)->utc());

        $this->createHistoryPo(thickness: 25, pricePerKg: '5.0000', createdAt: '2025-05-01 09:00:00', supplier: $this->supplier, poNumber: 'PO-WIN-1');
        $this->createHistoryPo(thickness: 30, pricePerKg: '6.0000', createdAt: '2025-06-01 09:00:00', supplier: $this->secondSupplier, poNumber: 'PO-WIN-2');

        $filters = [
            'materials' => [$this->material->material_code.'|Flat'],
            'currency' => 'IDR',
        ];
        $window = ['mode' => 'infinite', 'start_row' => 0, 'end_row' => 50, 'per_page' => 50];

        $all = $this->actingAs($this->purchasing)
            ->getJson(route('purchasing.comparison.historical.grid-data', $filters + $window))
            ->assertOk()
            ->assertHeader('Cache-Control', 'no-store, private')
            ->json();
        $this->assertCount(2, $all['data']);
        $this->assertSame(2, $all['pagination']['total']);
        $this->assertSame(['hist-r-0', 'hist-r-1'], array_column($all['data'], 'id'));
        $this->assertArrayHasKey('company_ref_price', $all['data'][0]['cells']);

        // The supplier filter rides along as an extra param, exactly like the page.
        $scoped = $this->actingAs($this->purchasing)
            ->getJson(route('purchasing.comparison.historical.grid-data', $filters + $window + ['supplier_id' => $this->supplier->getRouteKey()]))
            ->assertOk()
            ->json();
        $this->assertCount(1, $scoped['data']);

        // A window past the first server page is an empty, still-valid response.
        $this->actingAs($this->purchasing)
            ->getJson(route('purchasing.comparison.historical.grid-data', $filters + ['mode' => 'infinite', 'start_row' => 50, 'end_row' => 100, 'per_page' => 50]))
            ->assertOk()
            ->assertJsonCount(0, 'data');

        // Suppliers cannot reach the Purchasing feed.
        $this->actingAs($this->supplier)
            ->getJson(route('purchasing.comparison.historical.grid-data', $filters + $window))
            ->assertForbidden();
    }

    public function test_supporting_data_filter_row_narrows_grid_rows_only_for_monthly_and_yearly_views(): void
    {
        $this->travelTo(BusinessTime::parseDate('2026-10-15')->setTime(10, 0)->utc());

        // 2025-02: 16-50 mm, USD 5/kg (= IDR 75,000)
        $po1 = $this->createHistoryPo(thickness: 25, pricePerKg: '5.0000', createdAt: '2025-02-10 09:00:00', supplier: $this->supplier, poNumber: 'PO-QBE-1');
        // 2026-03: 16-50 mm, USD 6/kg (= IDR 96,000 -> +28.00% vs PO1)
        $po2 = $this->createHistoryPo(thickness: 30, pricePerKg: '6.0000', createdAt: '2026-03-10 09:00:00', supplier: $this->supplier, poNumber: 'PO-QBE-2');
        // 2026-08: 51-100 mm, IDR 80,000/kg (-> -16.67% vs PO2)
        $pr3 = $this->createMappedPr(65, 1);
        $pr3->forceFill(['status' => PurchaseRequisitionStatus::COMPLETED->value, 'pr_number' => 'REQ-QBE-SPECIAL'])->save();
        $q3 = $this->createQuotation($pr3, [['price_per_kg' => 80000.0, 'available_qty' => 10]], Quotation::STATUS_ACCEPTED, $this->supplier);
        $q3->forceFill(['currency' => 'IDR'])->save();
        $q3->items[0]->forceFill(['available_thickness' => 65])->save();
        $po3 = PurchaseOrder::create([
            'supplier_id' => $this->supplier->id,
            'currency' => 'IDR',
            'exchange_rate_id' => $this->usdRate->id,
            'po_number' => 'PO-QBE-3',
            'status' => 'active',
            'created_by' => $this->purchasing->id,
        ]);
        $po3->forceFill(['created_at' => '2026-08-10 09:00:00'])->save();
        $po3->quotations()->attach($q3->id);

        $base = [
            'materials' => [$this->material->material_code.'|Flat'],
            'currency' => 'IDR',
        ];
        $window = ['mode' => 'infinite', 'start_row' => 0, 'end_row' => 50, 'per_page' => 50];
        $fetchGrid = fn (array $extra) => $this->actingAs($this->purchasing)
            ->getJson(route('purchasing.comparison.historical.grid-data', $base + $window + $extra))
            ->assertOk()
            ->json();

        // Monthly: PR number contains + wildcard escaping
        $byPr = $fetchGrid(['filters' => ['pr_number' => ['op' => 'contains', 'val' => 'QBE-SPECIAL']]]);
        $this->assertSame(['PO-QBE-3'], array_map(fn ($r) => $r['cells']['po_number']['raw'], $byPr['data']));
        $wildcard = $fetchGrid(['filters' => ['po_number' => ['op' => 'contains', 'val' => '%']]]);
        $this->assertCount(0, $wildcard['data']);

        // Monthly: Category select (eq), Source Currency select (eq), and Change % select (eq)
        $byCategory = $fetchGrid(['filters' => ['category' => ['op' => 'eq', 'val' => '51-100']]]);
        $this->assertSame(['PO-QBE-3'], array_map(fn ($r) => $r['cells']['po_number']['raw'], $byCategory['data']));

        $byCurrency = $fetchGrid(['filters' => ['source_currency' => ['op' => 'eq', 'val' => 'IDR']]]);
        $this->assertSame(['PO-QBE-3'], array_map(fn ($r) => $r['cells']['po_number']['raw'], $byCurrency['data']));
        $this->assertSame('IDR', $byCurrency['data'][0]['cells']['source_currency']['raw']);

        $byChange = $fetchGrid(['filters' => ['change_pct' => ['op' => 'eq', 'val' => 'decreased']]]);
        $this->assertSame(['PO-QBE-3'], array_map(fn ($r) => $r['cells']['po_number']['raw'], $byChange['data']));

        // Monthly: Price/kg between (IDR 76,000..90,000 -> PO3 80,000) and PO Date gt/between
        $byPrice = $fetchGrid(['filters' => ['price_kg' => ['op' => 'between', 'val' => '76000', 'val_to' => '90000']]]);
        $this->assertSame(['PO-QBE-3'], array_map(fn ($r) => $r['cells']['po_number']['raw'], $byPrice['data']));

        $byDate = $fetchGrid(['filters' => ['po_date' => ['op' => 'between', 'val' => '2026-01-01', 'val_to' => '2026-05-01']]]);
        $this->assertSame(['PO-QBE-2'], array_map(fn ($r) => $r['cells']['po_number']['raw'], $byDate['data']));

        // Disallowed operators (e.g. pr_number neq, price_kg lt) and non-filterable columns (supplier) are ignored
        $ignoredDisallowed = $fetchGrid(['filters' => [
            'pr_number' => ['op' => 'neq', 'val' => 'REQ-QBE-SPECIAL'],
            'price_kg' => ['op' => 'lt', 'val' => '1'],
            'supplier' => ['op' => 'contains', 'val' => 'NO_SUCH_SUPPLIER'],
        ]]);
        $this->assertCount(3, $ignoredDisallowed['data']);

        // Yearly: only year filter applies (supports inverted between bounds); monthly filters are ignored in yearly view
        $yearlyByYear = $fetchGrid([
            'period_view' => 'yearly',
            'filters' => [
                'year' => ['op' => 'between', 'val' => '2026', 'val_to' => '2026'],
                'source_currency' => ['op' => 'eq', 'val' => 'CNY'],
            ],
        ]);
        $this->assertSame(['2026'], array_map(fn ($r) => $r['cells']['year']['raw'], $yearlyByYear['data']));

        $yearlyInverted = $fetchGrid([
            'period_view' => 'yearly',
            'filters' => ['year' => ['op' => 'between', 'val' => '2026', 'val_to' => '2025']],
        ]);
        $this->assertSame(['2025', '2026'], array_map(fn ($r) => $r['cells']['year']['raw'], $yearlyInverted['data']));

        // Page chart & KPI endpoint stays unfiltered when grid Filter Row is used
        $pageJson = $this->actingAs($this->purchasing)
            ->getJson(route('purchasing.comparison.historical', $base + ['view' => 'json']))
            ->assertOk()
            ->json();
        $this->assertSame(3, $pageJson['summary']['line_count']);
    }

    public function test_po_generation_precomputes_snapshots_avoids_self_inclusion_deduplicates_and_survives_rule_or_import_delete(): void
    {
        $this->travelTo(BusinessTime::parseDate('2026-10-15')->setTime(10, 0)->utc());

        // 1 Portal PO + 1 Imported line in 2026 (USD 4.00 & USD 6.00, 10kg each -> avg USD 5.00)
        $this->createHistoryPo(thickness: 25, pricePerKg: '4.0000', createdAt: '2026-03-01 09:00:00', supplier: $this->supplier, poNumber: 'PO-BASE-01');
        $importBatch = ReferencePriceImport::create([
            'import_type' => ReferencePriceImport::TYPE_HISTORICAL_BENCHMARK,
            'source_file_name' => 'hist.xlsx',
            'private_storage_path' => 'imports/hist.xlsx',
            'source_file_hash' => hash('sha256', 'hist'),
            'source_sheet' => 'Sheet1',
            'import_mode' => ReferencePriceImport::MODE_MERGE,
            'status' => ReferencePriceImport::STATUS_CONFIRMED,
            'parsed_count' => 1,
            'uploaded_by' => $this->purchasing->id,
        ]);
        $importedLine = HistoricalBenchmarkLine::create([
            'import_id' => $importBatch->id,
            'po_number' => 'PO-IMP-01',
            'po_number_normalized' => 'poimp01',
            'line_no' => 1,
            'po_date' => '2026-04-01',
            'po_datetime_utc' => '2026-04-01 09:00:00',
            'po_year' => 2026,
            'supplier_name' => 'Legacy Vendor Ltd',
            'material_master_id' => $this->material->id,
            'material_code_snapshot' => $this->material->material_code,
            'shape' => PrItem::SHAPE_FLAT,
            'key_dimension' => '30.0000',
            'rounded_dimension' => 30,
            'ordered_weight_kg' => '100.0000',
            'currency' => 'USD',
            'price_per_kg' => '6.0000',
        ]);

        // 2 items in same PR & same category (thickness 20 & 22) awarded to 2 DIFFERENT suppliers -> 2 POs in 1 batch!
        $pr = $this->createMappedPr(thickness: 20, count: 2);
        $pr->items[1]->forceFill(['thickness' => 22])->save();
        $q1 = $this->createQuotation($pr, [
            ['price_per_kg' => 5.5, 'available_qty' => 10],
            ['price_per_kg' => 9.0, 'is_available' => false],
        ], Quotation::STATUS_SUBMITTED, $this->supplier);
        $q2 = $this->createQuotation($pr, [
            ['price_per_kg' => 9.0, 'is_available' => false],
            ['price_per_kg' => 6.0, 'available_qty' => 10],
        ], Quotation::STATUS_SUBMITTED, $this->secondSupplier);
        $q1->items[0]->forceFill(['available_thickness' => 20])->save();
        $q2->items[1]->forceFill(['available_thickness' => 65])->save(); // Triggers 51-100 alternative

        $awards = app(PrItemAwardService::class)->awardBatch($pr, [
            $pr->items[0]->id => $q1->items[0]->id,
            $pr->items[1]->id => $q2->items[1]->id,
        ], $this->purchasing);

        $pos = app(PurchaseOrderGenerationService::class)->generateFromAwards($awards->pluck('id')->all(), $this->purchasing);
        $this->assertCount(2, $pos);

        // Dedup: both awards point to the SAME main calculation snapshot (neither PO included itself or its batch peer!)
        $snapshots = AwardReferencePriceSnapshot::whereIn('purchase_order_id', $pos->pluck('id'))->get()->keyBy('pr_item_award_id');
        $snap1 = $snapshots->get($awards[0]->id);
        $snap2 = $snapshots->get($awards[1]->id);

        $this->assertNotNull($snap1->main_calculation_snapshot_id);
        $this->assertSame($snap1->main_calculation_snapshot_id, $snap2->main_calculation_snapshot_id);
        $this->assertNull($snap1->alternative_calculation_snapshot_id);
        $this->assertNotNull($snap2->alternative_calculation_snapshot_id);

        $mainCalc = $snap1->mainCalculationSnapshot()->with('sources')->first();
        $this->assertSame('5.0000', (string) $mainCalc->weighted_average_price_per_kg);
        $this->assertSame(2, $mainCalc->po_count);
        $this->assertCount(2, $mainCalc->sources);
        $this->assertSame(['2026', '2026'], $mainCalc->sources->pluck('annual_rate_year')->map(fn ($y) => (string) $y)->all());
        $portalSource = $mainCalc->sources->firstWhere('source_type', 'portal_po');
        $this->assertSame('16000.0000', number_format((float) $portalSource->source_rate_value, 4, '.', ''));
        $this->assertSame(1, $portalSource->source_rate_revision);
        $this->assertSame('16000.0000', number_format((float) $portalSource->target_rate_value, 4, '.', ''));

        // Live calculation NOW includes the 2 newly finalized POs, yet old snapshots stay immutable!
        $liveService = app(HistoricalReferencePriceService::class);
        $liveService->clearMemo();
        $liveAfter = $liveService->calculateForPrItem($pr->items[0], 'USD', allYears: false);
        $this->assertGreaterThan(2, $liveAfter->poCount);
        $this->assertSame(2, $mainCalc->fresh()->po_count);

        // Deleting rule + deleting imported line succeeds with nullOnDelete() and preserves snapshot display on PO Show!
        $this->mainRule->delete();
        $importedLine->delete();

        $poForShow = $pos->firstWhere('supplier_id', $this->secondSupplier->id);
        $this->actingAs($this->purchasing)
            ->get(route('purchasing.purchase-orders.show', $poForShow))
            ->assertOk()
            ->assertSee('data-reference-snapshot-panel', false)
            ->assertSee('16-50 mm')
            ->assertSee('51-100 mm')
            ->assertSee('PO-BASE-01')
            ->assertSee('PO-IMP-01');

        // Supplier PO view must NEVER show snapshot panel
        $this->actingAs($this->secondSupplier)
            ->get(route('supplier.purchase-orders.show', $poForShow))
            ->assertOk()
            ->assertDontSee('data-reference-snapshot-panel', false)
            ->assertDontSee('PO-IMP-01');
    }

    public function test_failed_po_generation_rolls_back_calculation_snapshots_and_sources(): void
    {
        $this->travelTo(BusinessTime::parseDate('2026-10-15')->setTime(10, 0)->utc());
        $this->createHistoryPo(thickness: 25, pricePerKg: '4.0000', createdAt: '2026-03-01 09:00:00', supplier: $this->supplier, poNumber: 'PO-RB-01');

        $pr = $this->createMappedPr(thickness: 20, count: 1);
        $pr2 = $this->createRequisition([['quantity' => 5]]);
        $pr2->forceFill(['incoterm' => LogisticsTerms::incoterms()[1]])->save();
        $pr2->items[0]->forceFill(['material_master_id' => $this->material->id, 'material_name' => $this->material->material_code, 'thickness' => 25])->save();

        $q1 = $this->createQuotation($pr, [['price_per_kg' => 5.0]], Quotation::STATUS_SUBMITTED, $this->supplier);
        $q2 = $this->createQuotation($pr2, [['price_per_kg' => 5.0]], Quotation::STATUS_SUBMITTED, $this->supplier);

        $a1 = app(PrItemAwardService::class)->awardBatch($pr, [$pr->items[0]->id => $q1->items[0]->id], $this->purchasing);
        $a2 = app(PrItemAwardService::class)->awardBatch($pr2, [$pr2->items[0]->id => $q2->items[0]->id], $this->purchasing);

        $beforeCalc = ReferencePriceCalculationSnapshot::count();
        $beforeSrc = ReferencePriceCalculationSource::count();
        $beforeAwardSnap = AwardReferencePriceSnapshot::count();

        try {
            app(PurchaseOrderGenerationService::class)->generateFromAwards(
                [$a1[0]->id, $a2[0]->id],
                $this->purchasing
            );
            $this->fail('Mixed incoterms must abort PO generation before saving any snapshot.');
        } catch (InvalidArgumentException) {
            // expected
        }

        $this->assertSame($beforeCalc, ReferencePriceCalculationSnapshot::count());
        $this->assertSame($beforeSrc, ReferencePriceCalculationSource::count());
        $this->assertSame($beforeAwardSnap, AwardReferencePriceSnapshot::count());
    }

    private function createMappedPr(float $thickness, int $count = 1): PurchaseRequisition
    {
        $rows = array_fill(0, $count, [
            'quantity' => 10,
            'shape' => PrItem::SHAPE_FLAT,
            'thickness' => $thickness,
            'width' => 100,
            'length' => 200,
            'weight_needed' => 10,
        ]);
        $pr = $this->createRequisition($rows);
        $pr->items->each(fn (PrItem $item) => $item->forceFill([
            'material_master_id' => $this->material->id,
            'material_name' => $this->material->material_code,
            'shape' => PrItem::SHAPE_FLAT,
            'thickness' => $thickness,
            'width' => 100,
            'length' => 200,
        ])->save());

        return $pr->fresh('items');
    }

    private function createHistoryPo(float $thickness, string $pricePerKg, string $createdAt, User $supplier, string $poNumber): PurchaseOrder
    {
        $pr = $this->createMappedPr($thickness, 1);
        $pr->forceFill(['status' => PurchaseRequisitionStatus::COMPLETED->value])->save();
        $quote = $this->createQuotation($pr, [['price_per_kg' => (float) $pricePerKg, 'available_qty' => 10]], Quotation::STATUS_ACCEPTED, $supplier);
        $quote->items[0]->forceFill(['available_thickness' => $thickness])->save();

        $po = PurchaseOrder::create([
            'supplier_id' => $supplier->id,
            'currency' => 'USD',
            'exchange_rate_id' => $this->usdRate->id,
            'po_number' => $poNumber,
            'status' => 'active',
            'created_by' => $this->purchasing->id,
        ]);
        $po->forceFill(['created_at' => $createdAt])->save();
        $po->quotations()->attach($quote->id);

        return $po;
    }
}
