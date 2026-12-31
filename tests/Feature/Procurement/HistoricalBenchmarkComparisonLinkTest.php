<?php

declare(strict_types=1);

namespace Tests\Feature\Procurement;

use App\Enums\PurchaseOrderStatus;
use App\Exports\Advanced\Definitions\PurchasingPriceHistoryDefinition;
use App\Exports\PurchasingHistoricalPriceExport;
use App\Http\Requests\Export\Filters\PurchasingPriceHistoryExportFilters;
use App\Models\AnnualExchangeRate;
use App\Models\HistoricalBenchmarkLine;
use App\Models\MaterialMaster;
use App\Models\Period;
use App\Models\PrItem;
use App\Models\PurchaseOrder;
use App\Models\PurchaseRequisition;
use App\Models\Quotation;
use App\Models\ReferencePriceRule;
use App\Models\Supplier;
use App\Models\User;
use App\Services\Pricing\HistoricalPriceQueryService;
use App\Support\BusinessTime;
use App\Support\Pricing\HistoricalSupplierFilter;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class HistoricalBenchmarkComparisonLinkTest extends TestCase
{
    use ProcurementFixtures;
    use RefreshDatabase;

    private MaterialMaster $nak80;

    private MaterialMaster $h13;

    private Period $period;

    private User $secondSupplier;

    private int $sequence = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(BusinessTime::parseDate('2026-06-15')->setTime(10, 0)->utc());
        $this->setUpProcurementActors();

        Supplier::create([
            'user_id' => $this->supplier->id,
            'company_name' => 'PT Portal Jaya',
        ]);

        $this->secondSupplier = User::factory()->create([
            'role' => 'supplier',
            'is_active' => true,
        ]);
        Supplier::create([
            'user_id' => $this->secondSupplier->id,
            'company_name' => 'PT Partner Dua',
        ]);

        $this->period = Period::create([
            'name' => 'HBM Link Period',
            'month' => 6,
            'year' => 2026,
            'status' => 'open',
            'created_by' => $this->purchasing->id,
        ]);

        AnnualExchangeRate::create([
            'year' => 2026,
            'revision' => 1,
            'currency' => 'USD',
            'rate_to_idr' => '16000.0000',
            'created_by' => $this->purchasing->id,
        ]);

        $this->nak80 = MaterialMaster::create([
            'material_code' => 'NAK80',
            'normalized_code' => 'NAK80',
            'raw_category' => 'Alloy Steel',
            'hs_category' => MaterialMaster::HS_CATEGORY_ALLOY_FLAT_BAR_ROLLED,
            'density_profile' => MaterialMaster::DENSITY_STEEL,
            'manufacturer_scope' => MaterialMaster::MANUFACTURER_DAIDO,
            'is_active' => true,
            'created_by' => $this->purchasing->id,
        ]);

        $this->h13 = MaterialMaster::create([
            'material_code' => 'H13',
            'normalized_code' => 'H13',
            'raw_category' => 'Tool Steel',
            'hs_category' => MaterialMaster::HS_CATEGORY_ALLOY_FLAT_BAR_ROLLED,
            'density_profile' => MaterialMaster::DENSITY_STEEL,
            'manufacturer_scope' => MaterialMaster::MANUFACTURER_DAIDO,
            'is_active' => true,
            'created_by' => $this->purchasing->id,
        ]);
    }

    public function test_historical_supplier_and_material_filters_include_external_benchmark_vendors_and_deduplicate_by_normalized_name(): void
    {
        $this->createBenchmarkLine(
            poNumber: 'PO-EXT-PORTAL-MATCH',
            supplierName: '  PT   PORTAL  JAYA ',
            supplierId: null,
            material: $this->nak80,
            shape: PrItem::SHAPE_FLAT,
            keyDimension: '25.0000',
            weightKg: '100.0000',
            pricePerKg: '110000.0000',
            currency: 'IDR',
            poDate: '2026-04-10',
        );

        $this->createBenchmarkLine(
            poNumber: 'PO-EXT-ONLY-01',
            supplierName: 'Nihon Tokushu Kou',
            supplierId: null,
            material: $this->h13,
            shape: PrItem::SHAPE_ROUND,
            keyDimension: '40.0000',
            weightKg: '80.0000',
            pricePerKg: '95000.0000',
            currency: 'IDR',
            poDate: '2026-05-15',
        );

        $extToken = HistoricalSupplierFilter::externalTokenFor('Nihon Tokushu Kou');
        $suppliers = app(HistoricalPriceQueryService::class)->historicalSuppliers();

        $portalMatches = $suppliers->filter(
            fn (array $row): bool => HistoricalBenchmarkLine::normalizeSupplierName($row['label']) === 'pt portal jaya'
        );
        $this->assertCount(1, $portalMatches, 'Unlinked benchmark vendor matching a portal company name must roll up without a duplicate entry.');
        $this->assertSame($this->supplier->getRouteKey(), $portalMatches->first()['value']);

        $externalEntry = $suppliers->firstWhere('value', $extToken);
        $this->assertNotNull($externalEntry);
        $this->assertSame('Nihon Tokushu Kou', $externalEntry['label']);
        $this->assertSame(__('purchasing.comparison_analytics.supplier_source_benchmark'), $externalEntry['sublabel']);

        // Flush Historical page exposes both supplier options and compact modal bar without inline chart canvas.
        config(['ui.flush_layout.enabled' => true]);
        $html = $this->actingAs($this->purchasing)
            ->get(route('purchasing.comparison.historical'))
            ->assertOk()
            ->getContent();
        $this->assertStringContainsString($extToken, $html);
        $this->assertStringContainsString('Nihon Tokushu Kou', $html);

        // Selecting portal supplier resolves unlinked benchmark material via normalized supplier name match.
        $portalMaterials = $this->actingAs($this->purchasing)
            ->getJson(route('purchasing.comparison.historical.materials', ['supplier_id' => $this->supplier->getRouteKey()]))
            ->assertOk()
            ->json('materials');
        $this->assertSame(['NAK80|Flat'], collect($portalMaterials)->pluck('key')->all());

        // Selecting external benchmark token scopes materials strictly to that vendor.
        $externalMaterials = $this->actingAs($this->purchasing)
            ->getJson(route('purchasing.comparison.historical.materials', ['supplier_id' => $extToken]))
            ->assertOk()
            ->json('materials');
        $this->assertSame(['H13|Round'], collect($externalMaterials)->pluck('key')->all());

        // Lookup endpoints support historical_suppliers & ext_ token, reject malformed with 422, unknown with 404.
        $lookupSuppliers = $this->actingAs($this->purchasing)
            ->getJson(route('ui.lookups.index', ['entity' => 'historical_suppliers']))
            ->assertOk();
        $this->assertContains($extToken, collect($lookupSuppliers->json('rows'))->pluck('value')->all());
        $this->assertStringNotContainsString('<', json_encode($lookupSuppliers->json('rows')));

        $lookupMaterials = $this->actingAs($this->purchasing)
            ->getJson(route('ui.lookups.index', ['entity' => 'historical_materials', 'supplier' => $extToken]))
            ->assertOk();
        $this->assertSame(['H13|Round'], collect($lookupMaterials->json('rows'))->pluck('value')->all());

        $this->actingAs($this->purchasing)
            ->getJson(route('ui.lookups.index', ['entity' => 'historical_materials', 'supplier' => 'ext_notvalid']))
            ->assertUnprocessable();

        $this->actingAs($this->purchasing)
            ->getJson(route('ui.lookups.index', ['entity' => 'historical_materials', 'supplier' => 'ext_00000000000000000000']))
            ->assertNotFound();
    }

    public function test_historical_comparison_returns_analytics_and_supporting_grid_for_imported_only_data_and_deduplicates_portal_pos(): void
    {
        $vendor = 'External Tool Steel Co';
        $extToken = HistoricalSupplierFilter::externalTokenFor($vendor);

        $this->createBenchmarkLine(
            poNumber: 'PO-IMP-001',
            supplierName: $vendor,
            supplierId: null,
            material: $this->nak80,
            shape: PrItem::SHAPE_FLAT,
            keyDimension: '25.0000',
            weightKg: '100.0000',
            pricePerKg: '90000.0000',
            currency: 'IDR',
            poDate: '2026-02-10',
        );

        $this->createBenchmarkLine(
            poNumber: 'PO-IMP-002',
            supplierName: $vendor,
            supplierId: null,
            material: $this->nak80,
            shape: PrItem::SHAPE_FLAT,
            keyDimension: '25.0000',
            weightKg: '100.0000',
            pricePerKg: '110000.0000',
            currency: 'IDR',
            poDate: '2026-04-12',
        );

        // Active portal PO colliding on normalized PO number must suppress the imported duplicate.
        $this->createPortalPo(
            supplier: $this->supplier,
            poNumber: 'PO-SHARED-10',
            status: PurchaseOrderStatus::COMPLETED->value,
            material: $this->nak80,
            shape: PrItem::SHAPE_FLAT,
            dimensionValue: 25.0,
            weightKg: 50.0,
            pricePerKg: '80000.0000',
            currency: 'IDR',
            createdAt: '2026-03-05 09:00:00',
        );
        $this->createBenchmarkLine(
            poNumber: '  po-shared-10 ',
            supplierName: $vendor,
            supplierId: null,
            material: $this->nak80,
            shape: PrItem::SHAPE_FLAT,
            keyDimension: '25.0000',
            weightKg: '100.0000',
            pricePerKg: '999000.0000',
            currency: 'IDR',
            poDate: '2026-03-06',
        );

        // Cancelled portal PO does NOT suppress an imported benchmark line with the same PO number.
        $this->createPortalPo(
            supplier: $this->supplier,
            poNumber: 'PO-CANCELLED-99',
            status: PurchaseOrderStatus::CANCELLED->value,
            material: $this->nak80,
            shape: PrItem::SHAPE_FLAT,
            dimensionValue: 25.0,
            weightKg: 50.0,
            pricePerKg: '500000.0000',
            currency: 'IDR',
            createdAt: '2026-05-04 09:00:00',
        );
        $this->createBenchmarkLine(
            poNumber: 'PO-CANCELLED-99',
            supplierName: $vendor,
            supplierId: null,
            material: $this->nak80,
            shape: PrItem::SHAPE_FLAT,
            keyDimension: '25.0000',
            weightKg: '50.0000',
            pricePerKg: '100000.0000',
            currency: 'IDR',
            poDate: '2026-05-05',
        );

        // External vendor view omits active portal PO duplicate and preserves non-colliding + cancelled-PO lines.
        $externalJson = $this->actingAs($this->purchasing)
            ->getJson(route('purchasing.comparison.historical', [
                'view' => 'json',
                'include_grid' => '1',
                'supplier_id' => $extToken,
                'materials' => ['NAK80|Flat'],
                'period_view' => 'monthly',
            ]))
            ->assertOk()
            ->json();

        $this->assertEqualsWithDelta(90000.0, (float) $externalJson['summary']['best'], 0.01);
        $this->assertEqualsWithDelta(110000.0, (float) $externalJson['summary']['highest'], 0.01);
        $this->assertSame(3, (int) $externalJson['summary']['po_count']);

        $externalRows = collect($externalJson['tableGrid']['rows']);
        $this->assertEqualsCanonicalizing(['PO-IMP-001', 'PO-IMP-002', 'PO-CANCELLED-99'], $externalRows->pluck('cells.po_number.formatted')->all());
        $this->assertStringNotContainsString('<', json_encode($externalJson['tableGrid']['rows']));

        // Unfiltered view combines portal PO and imported benchmark lines with distinct source badges and without 999,000 duplicate.
        $combinedJson = $this->actingAs($this->purchasing)
            ->getJson(route('purchasing.comparison.historical', [
                'view' => 'json',
                'include_grid' => '1',
                'materials' => ['NAK80|Flat'],
                'period_view' => 'monthly',
            ]))
            ->assertOk()
            ->json();

        $combinedRows = collect($combinedJson['tableGrid']['rows']);
        $this->assertCount(4, $combinedRows);
        $this->assertSame(
            __('purchasing.comparison_analytics.source_portal_po'),
            $combinedRows->firstWhere('cells.po_number.formatted', 'PO-SHARED-10')['cells']['source']['formatted'] ?? null
        );
        $this->assertSame(
            __('purchasing.comparison_analytics.source_imported_benchmark'),
            $combinedRows->firstWhere('cells.po_number.formatted', 'PO-IMP-001')['cells']['source']['formatted'] ?? null
        );

        // Yearly aggregation also aggregates imported-only vendor lines cleanly.
        $yearlyJson = $this->actingAs($this->purchasing)
            ->getJson(route('purchasing.comparison.historical', [
                'view' => 'json',
                'include_grid' => '1',
                'supplier_id' => $extToken,
                'materials' => ['NAK80|Flat'],
                'period_view' => 'yearly',
            ]))
            ->assertOk()
            ->json();

        $this->assertSame(['2026'], $yearlyJson['chartData']['labels']);
        $this->assertCount(1, $yearlyJson['tableGrid']['rows']);
    }

    public function test_price_history_export_supports_external_benchmark_supplier_and_outputs_source_column(): void
    {
        $vendor = 'Daido Partner Co';
        $extToken = HistoricalSupplierFilter::externalTokenFor($vendor);

        $this->createPortalPo(
            supplier: $this->supplier,
            poNumber: 'PO-EXP-PORTAL-1',
            status: PurchaseOrderStatus::COMPLETED->value,
            material: $this->nak80,
            shape: PrItem::SHAPE_FLAT,
            dimensionValue: 25.0,
            weightKg: 40.0,
            pricePerKg: '85000.0000',
            currency: 'IDR',
            createdAt: '2026-04-01 09:00:00',
        );

        $this->createBenchmarkLine(
            poNumber: 'PO-EXP-IMP-1',
            supplierName: $vendor,
            supplierId: null,
            material: $this->nak80,
            shape: PrItem::SHAPE_FLAT,
            keyDimension: '25.0000',
            weightKg: '60.0000',
            pricePerKg: '92000.0000',
            currency: 'IDR',
            poDate: '2026-04-15',
        );

        $validatedExternal = PurchasingPriceHistoryExportFilters::validated(
            Request::create('/exports/preview-count', 'GET', [
                'supplier_id' => $extToken,
                'period_view' => 'monthly',
                'currency' => 'IDR',
            ])
        );
        $this->assertSame($extToken, $validatedExternal['supplier_external_token']);
        $this->assertSame($vendor, $validatedExternal['supplier_external_name']);

        $externalExport = new PurchasingHistoricalPriceExport($validatedExternal);
        $this->assertSame(1, $externalExport->progressTotalRows());
        $externalRows = $externalExport->collection();
        $this->assertCount(1, $externalRows);

        $columnKeys = collect(PurchasingPriceHistoryDefinition::columns())->pluck('key')->all();
        $sourceIndex = array_search('source', $columnKeys, true);
        $poIndex = array_search('po_number', $columnKeys, true);
        $this->assertNotFalse($sourceIndex);
        $this->assertSame('PO-EXP-IMP-1', $externalRows->first()[$poIndex]);
        $this->assertSame(__('purchasing.comparison_analytics.source_imported_benchmark'), $externalRows->first()[$sourceIndex]);

        // Unfiltered export contains both Portal PO and Imported Benchmark source labels.
        $validatedAll = PurchasingPriceHistoryExportFilters::validated(
            Request::create('/exports/preview-count', 'GET', [
                'period_view' => 'monthly',
                'currency' => 'IDR',
            ])
        );
        $allRows = (new PurchasingHistoricalPriceExport($validatedAll))->collection();
        $this->assertEqualsCanonicalizing([
            __('purchasing.comparison_analytics.source_portal_po'),
            __('purchasing.comparison_analytics.source_imported_benchmark'),
        ], $allRows->pluck($sourceIndex)->all());

        // Unknown ext_ token aborts with 404.
        try {
            PurchasingPriceHistoryExportFilters::validated(
                Request::create('/exports/preview-count', 'GET', [
                    'supplier_id' => 'ext_11111111111111111111',
                ])
            );
            $this->fail('Expected 404 HttpException for unknown external supplier token.');
        } catch (HttpException $exception) {
            $this->assertSame(404, $exception->getStatusCode());
        }
    }

    public function test_inter_supplier_comparison_incorporates_imported_benchmark_history_within_query_budget(): void
    {
        ReferencePriceRule::create([
            'material_master_id' => $this->nak80->id,
            'shape' => PrItem::SHAPE_FLAT,
            'category_key' => '16-50',
            'category_name' => '16-50 mm',
            'dimension_min' => 16,
            'dimension_max' => 50,
            'status' => ReferencePriceRule::STATUS_ACTIVE,
            'sort_order' => 1,
            'created_by' => $this->purchasing->id,
        ]);

        // Imported benchmark line at IDR 80,000/kg; zero portal PO history exists.
        $this->createBenchmarkLine(
            poNumber: 'PO-IMP-INTER-1',
            supplierName: 'External History Partner',
            supplierId: null,
            material: $this->nak80,
            shape: PrItem::SHAPE_FLAT,
            keyDimension: '25.0000',
            weightKg: '120.0000',
            pricePerKg: '80000.0000',
            currency: 'IDR',
            poDate: '2026-03-01',
        );

        $pr = PurchaseRequisition::create([
            'period_id' => $this->period->id,
            'created_by' => $this->purchasing->id,
            'pr_number' => 'REQ/HBM/INTER-01',
            'status' => 'bidding',
        ]);
        $item = $pr->items()->create([
            'material_name' => 'NAK80',
            'shape' => PrItem::SHAPE_FLAT,
            'quantity' => 2,
            'thickness' => 25,
            'width' => 100,
            'length' => 200,
            'weight_needed' => 10,
        ]);
        $item->forceFill(['material_master_id' => $this->nak80->id])->save();

        $this->createQuotation($pr->fresh(['items']), [['price_per_kg' => 6.0]], Quotation::STATUS_SUBMITTED, $this->supplier);
        $this->createQuotation($pr->fresh(['items']), [['price_per_kg' => 6.5]], Quotation::STATUS_SUBMITTED, $this->secondSupplier);

        DB::flushQueryLog();
        DB::enableQueryLog();
        $response = $this->actingAs($this->purchasing)
            ->get(route('purchasing.comparison.inter-supplier', ['pr_id' => $pr->getRouteKey()]))
            ->assertOk();
        $queries = DB::getQueryLog();
        DB::disableQueryLog();

        $benchmarkQueries = array_filter(
            $queries,
            static fn (array $entry): bool => str_contains((string) ($entry['query'] ?? ''), 'historical_benchmark_lines')
        );
        $this->assertLessThanOrEqual(1, count($benchmarkQueries), 'Inter-Supplier must query historical_benchmark_lines at most once per request.');

        $comparison = $response->viewData('comparison');
        $matrix = $comparison['matrix'] ?? [];
        $this->assertNotEmpty($matrix);
        $indicators = $matrix[0]['indicators'] ?? [];
        $this->assertSame(1, (int) ($indicators['history']['po_count'] ?? 0));
        $this->assertEqualsWithDelta(80000.0, (float) ($indicators['history']['best'] ?? 0), 0.01);
        $this->assertSame(1, (int) ($indicators['reference']['po_count'] ?? 0));
        $this->assertSame('PO-IMP-INTER-1', $indicators['reference']['source_lines'][0]['po_number'] ?? null);
    }

    public function test_vs_best_grid_and_summary_include_imported_benchmark_lines_and_invalidate_cache_on_benchmark_changes(): void
    {
        $line = $this->createBenchmarkLine(
            poNumber: 'PO-IMP-BEST-1',
            supplierName: 'Tokushu Imported',
            supplierId: null,
            material: $this->nak80,
            shape: PrItem::SHAPE_FLAT,
            keyDimension: '25.0000',
            weightKg: '150.0000',
            pricePerKg: '70000.0000',
            currency: 'IDR',
            poDate: '2026-04-01',
        );

        $pr = PurchaseRequisition::create([
            'period_id' => $this->period->id,
            'created_by' => $this->purchasing->id,
            'pr_number' => 'REQ/HBM/BEST-01',
            'status' => 'bidding',
        ]);
        $item = $pr->items()->create([
            'material_name' => 'NAK80',
            'shape' => PrItem::SHAPE_FLAT,
            'quantity' => 2,
            'thickness' => 25,
            'width' => 100,
            'length' => 200,
            'weight_needed' => 10,
        ]);
        $item->forceFill(['material_master_id' => $this->nak80->id])->save();

        // Offered price USD 5.25/kg * 16,000 = IDR 84,000/kg (+20.0% above imported IDR 70,000/kg).
        $quote = $this->createQuotation($pr->fresh(['items']), [['price_per_kg' => 5.25]], Quotation::STATUS_SUBMITTED, $this->supplier);
        $itemId = (string) $quote->items[0]->id;

        $firstGrid = $this->actingAs($this->purchasing)
            ->getJson(route('purchasing.comparison.vs-best.grid-data', [
                'start_row' => 0,
                'end_row' => 25,
                'currency' => 'IDR',
            ]))
            ->assertOk()
            ->json();

        $row = collect($firstGrid['data'])->firstWhere('id', $itemId);
        $this->assertNotNull($row);
        $this->assertEqualsWithDelta(70000.0, (float) $row['cells']['best_price']['raw'], 0.01);
        $this->assertSame('above_history', $row['cells']['status']['raw']);
        $this->assertSame('Tokushu Imported', $row['cells']['best_supplier']['formatted']);
        $this->assertStringContainsString('PO-IMP-BEST-1', (string) ($row['cells']['best_supplier']['subtitle'] ?? ''));
        $this->assertStringContainsString(
            __('purchasing.comparison_analytics.source_imported_benchmark'),
            (string) ($row['cells']['best_supplier']['subtitle'] ?? '')
        );
        $this->assertSame(1, (int) ($firstGrid['meta']['summary']['above_count'] ?? 0));

        // Saving a cheaper imported benchmark line bumps HistoricalBenchmarkLine::cacheVersion() and updates grid + summary.
        $versionBefore = HistoricalBenchmarkLine::cacheVersion();
        $cheaper = $this->createBenchmarkLine(
            poNumber: 'PO-IMP-BEST-2',
            supplierName: 'Tokushu Imported',
            supplierId: null,
            material: $this->nak80,
            shape: PrItem::SHAPE_FLAT,
            keyDimension: '25.0000',
            weightKg: '150.0000',
            pricePerKg: '50000.0000',
            currency: 'IDR',
            poDate: '2026-05-01',
        );
        $this->assertGreaterThan($versionBefore, HistoricalBenchmarkLine::cacheVersion());

        $secondGrid = $this->actingAs($this->purchasing)
            ->getJson(route('purchasing.comparison.vs-best.grid-data', [
                'start_row' => 0,
                'end_row' => 25,
                'currency' => 'IDR',
            ]))
            ->assertOk()
            ->json();

        $updatedRow = collect($secondGrid['data'])->firstWhere('id', $itemId);
        $this->assertEqualsWithDelta(50000.0, (float) $updatedRow['cells']['best_price']['raw'], 0.01);
        $this->assertStringContainsString('PO-IMP-BEST-2', (string) ($updatedRow['cells']['best_supplier']['subtitle'] ?? ''));

        // Deleting a benchmark line also bumps the cache version cleanly.
        $versionBeforeDelete = HistoricalBenchmarkLine::cacheVersion();
        $cheaper->delete();
        $this->assertGreaterThan($versionBeforeDelete, HistoricalBenchmarkLine::cacheVersion());
        $this->assertTrue($line->exists);
    }

    private function createBenchmarkLine(
        string $poNumber,
        string $supplierName,
        ?int $supplierId,
        MaterialMaster $material,
        string $shape,
        string $keyDimension,
        string $weightKg,
        string $pricePerKg,
        string $currency,
        string $poDate,
    ): HistoricalBenchmarkLine {
        $this->sequence++;

        return HistoricalBenchmarkLine::create([
            'po_number' => $poNumber,
            'po_number_normalized' => HistoricalBenchmarkLine::normalizePoNumber($poNumber),
            'line_no' => $this->sequence,
            'po_date' => $poDate,
            'po_datetime_utc' => Carbon::parse($poDate.' 09:00:00', 'UTC'),
            'po_year' => (int) substr($poDate, 0, 4),
            'supplier_name' => $supplierName,
            'supplier_id' => $supplierId,
            'material_master_id' => $material->id,
            'material_code_snapshot' => $material->material_code,
            'shape' => $shape,
            'key_dimension' => $keyDimension,
            'rounded_dimension' => (int) ceil((float) $keyDimension),
            'ordered_weight_kg' => $weightKg,
            'currency' => $currency,
            'price_per_kg' => $pricePerKg,
            'created_by' => $this->purchasing->id,
        ]);
    }

    private function createPortalPo(
        User $supplier,
        string $poNumber,
        string $status,
        MaterialMaster $material,
        string $shape,
        float $dimensionValue,
        float $weightKg,
        string $pricePerKg,
        string $currency,
        string $createdAt,
    ): PurchaseOrder {
        $this->sequence++;

        $pr = PurchaseRequisition::create([
            'period_id' => $this->period->id,
            'created_by' => $this->purchasing->id,
            'pr_number' => 'REQ/PORTAL/'.$this->sequence,
            'status' => 'completed',
        ]);

        $dimension = match ($shape) {
            PrItem::SHAPE_FLAT => ['thickness' => $dimensionValue],
            PrItem::SHAPE_ROUND => ['d_outer' => $dimensionValue],
            default => ['d_outer' => $dimensionValue, 'd_inner' => max(1.0, $dimensionValue / 2)],
        };

        $item = $pr->items()->create([
            'material_name' => $material->material_code,
            'shape' => $shape,
            'quantity' => 1,
            'width' => 100,
            'length' => 200,
            'weight_needed' => $weightKg,
            ...$dimension,
        ]);
        $item->forceFill(['material_master_id' => $material->id])->save();

        $rate = $currency === 'USD' ? $this->usdRate : null;
        $quotation = Quotation::create([
            'pr_id' => $pr->id,
            'supplier_id' => $supplier->id,
            'currency' => $currency,
            'exchange_rate_id' => $rate?->id,
            'status' => Quotation::STATUS_ACCEPTED,
            'submitted_at' => $createdAt,
        ]);

        $quotation->items()->create([
            'pr_item_id' => $item->id,
            'is_available' => true,
            'available_qty' => 1,
            'offered_weight_per_unit' => $weightKg,
            'price_per_kg' => $pricePerKg,
            'amount' => round((float) $pricePerKg * $weightKg, 4),
        ]);

        $po = PurchaseOrder::create([
            'supplier_id' => $supplier->id,
            'currency' => $currency,
            'exchange_rate_id' => $rate?->id,
            'po_number' => $poNumber,
            'status' => $status,
            'created_by' => $this->purchasing->id,
        ]);
        $po->forceFill(['created_at' => Carbon::parse($createdAt, 'UTC'), 'updated_at' => Carbon::parse($createdAt, 'UTC')])->save();
        $po->quotations()->attach($quotation->id);

        return $po;
    }
}
