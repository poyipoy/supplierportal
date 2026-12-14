<?php

namespace Tests\Feature;

use App\Models\AnnualExchangeRate;
use App\Models\ExchangeRate;
use App\Models\Period;
use App\Models\PrItem;
use App\Models\PurchaseOrder;
use App\Models\PurchaseRequisition;
use App\Models\Quotation;
use App\Models\QuotationItem;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class PriceComparisonPerformanceRegressionTest extends TestCase
{
    use RefreshDatabase;

    private User $purchasing;

    private User $supplierA;

    private User $supplierB;

    private Period $period;

    private ExchangeRate $quotationRate;

    private ExchangeRate $historicalPoRate;

    private int $requisitionSequence = 0;

    private int $purchaseOrderSequence = 0;

    protected function setUp(): void
    {
        parent::setUp();

        $this->purchasing = User::factory()->create([
            'role' => 'purchasing',
            'is_active' => true,
        ]);
        $this->supplierA = User::factory()->create([
            'role' => 'supplier',
            'is_active' => true,
            'name' => 'Performance Supplier A',
        ]);
        $this->supplierB = User::factory()->create([
            'role' => 'supplier',
            'is_active' => true,
            'name' => 'Performance Supplier B',
        ]);
        $this->period = Period::create([
            'name' => 'Performance Period',
            'month' => 8,
            'year' => 2026,
            'status' => 'open',
            'created_by' => $this->purchasing->id,
        ]);
        $this->quotationRate = $this->createRate(16000, '2025-01-01');
        $this->historicalPoRate = $this->createRate(15000, '2024-01-01');
    }

    public function test_inter_supplier_preserves_options_matrix_snapshot_rates_and_authoritative_amounts(): void
    {
        $requisition = $this->createRequisition('Inter Supplier Material');
        $items = collect(range(1, 4))->map(fn (int $sequence): PrItem => $this->createItem(
            $requisition,
            "Inter Supplier Material {$sequence}",
            $sequence === 1 ? 3 : 1,
            $sequence === 1 ? 2.5 : 10,
        ));

        $submitted = $this->createQuotation(
            $requisition,
            $this->supplierA,
            'submitted',
            $this->quotationRate,
            '2026-06-15 09:00:00',
        );
        $rejected = $this->createQuotation(
            $requisition,
            $this->supplierB,
            'rejected',
            $this->historicalPoRate,
            '2026-06-16 09:00:00',
        );
        $this->createQuotation(
            $requisition,
            $this->supplierB,
            'draft',
            $this->quotationRate,
            null,
        );

        foreach ($items as $index => $item) {
            $submitted->items()->create([
                'pr_item_id' => $item->id,
                'price_per_kg' => 10.125 + $index,
                'amount' => $index === 0 ? 1 : 999,
            ]);
            $rejected->items()->create([
                'pr_item_id' => $item->id,
                'price_per_kg' => 9.5 + $index,
                'amount' => 1,
            ]);
        }

        // A newer rate must not change either quotation's stored snapshot.
        $this->createRate(20000, '2026-08-01');

        $response = $this->actingAs($this->purchasing)
            ->get(route('purchasing.comparison.inter-supplier', [
                'pr_id' => $requisition,
            ]))
            ->assertOk();

        $options = $response->viewData('eligiblePrOptions');
        $option = $options->firstWhere('id', $requisition->getRouteKey());
        $this->assertNotNull($option);
        $this->assertSame($requisition->getRouteKey(), $option['id']);
        $this->assertSame(2, $option['quotationCount']);
        $this->assertStringContainsString('('.trans_choice('purchasing.copy.comparison_quotation_count', 2, ['count' => 2], 'en').')', $option['label']);
        $this->assertSame(
            'Inter Supplier Material 1, Inter Supplier Material 2, Inter Supplier Material 3 ('.__('purchasing.copy.more_materials_count', ['count' => 1], 'en').')',
            $option['previewMaterials'],
        );

        $comparison = $response->viewData('comparison');
        $this->assertCount(2, $comparison['suppliers']);
        $this->assertSame(
            [$submitted->id, $rejected->id],
            $comparison['suppliers']->pluck('quotation_id')->all(),
        );
        $this->assertCount(4, $comparison['matrix']);

        $submittedPrice = $comparison['matrix'][0]['prices'][$submitted->id];
        $rejectedPrice = $comparison['matrix'][0]['prices'][$rejected->id];
        $this->assertEqualsWithDelta(162000, (float) $submittedPrice['price_idr'], 0.0001);
        $this->assertEqualsWithDelta(142500, (float) $rejectedPrice['price_idr'], 0.0001);
        $this->assertEqualsWithDelta(
            QuotationItem::calculateAmount($items->first(), 10.125),
            (float) $submittedPrice['amount'],
            0.0001,
        );
        $this->assertNotSame(1.0, (float) $submittedPrice['amount']);
        $this->assertStringStartsWith(
            route('purchasing.quotations.show', $submitted),
            $submittedPrice['detail_url'],
        );

        // Mission 07 (decision 34, AGENTS.md A-1): matrix cells keep the document
        // snapshot, while the analytics chart uses the evaluation-date benchmark (20,000).
        $chartData = $response->viewData('chartData');
        $submittedDataset = collect($chartData['datasets'])->firstWhere('label', $this->supplierA->name);
        $rejectedDataset = collect($chartData['datasets'])->firstWhere('label', $this->supplierB->name);
        $this->assertSame(202500.0, (float) $submittedDataset['data'][0]);
        $this->assertSame(190000.0, (float) $rejectedDataset['data'][0]);
    }

    public function test_inter_supplier_query_growth_does_not_scale_with_eligible_requisition_count(): void
    {
        foreach (range(1, 2) as $sequence) {
            $this->createEligibleRequisition("Small Query Material {$sequence}");
        }

        $this->actingAs($this->purchasing)
            ->get(route('purchasing.comparison.inter-supplier'))
            ->assertOk();

        [$smallResponse, $smallQueries] = $this->captureQueries(
            fn () => $this->get(route('purchasing.comparison.inter-supplier')),
        );
        $smallResponse->assertOk();

        foreach (range(3, 10) as $sequence) {
            $this->createEligibleRequisition("Large Query Material {$sequence}");
        }

        [$largeResponse, $largeQueries] = $this->captureQueries(
            fn () => $this->get(route('purchasing.comparison.inter-supplier')),
        );
        $largeResponse->assertOk();
        $this->assertCount(10, $largeResponse->viewData('eligiblePrOptions'));

        $this->assertLessThanOrEqual(
            count($smallQueries) + 1,
            count($largeQueries),
            'Inter-supplier query count grew with the number of eligible requisitions.',
        );
        $this->assertSame(1, $this->countQueriesContaining($smallQueries, 'from `pr_items`'));
        $this->assertSame(1, $this->countQueriesContaining($largeQueries, 'from `pr_items`'));
    }

    public function test_monthly_history_paginates_details_without_truncating_chart_or_summary(): void
    {
        foreach (['USD' => 16000, 'JPY' => 100, 'CNY' => 2250] as $currency => $rate) {
            AnnualExchangeRate::create(['year' => 2024, 'revision' => 1, 'currency' => $currency, 'rate_to_idr' => $rate, 'created_by' => $this->purchasing->id]);
        }
        $materialName = 'Paginated Historical Alloy';
        $requisitions = collect();

        foreach (range(1, 51) as $sequence) {
            $requisition = $this->createRequisition("Historical page {$sequence}");
            $requisitions->push($requisition);
            $item = $this->createItem($requisition, $materialName, 2, 5);
            $price = 10 + $sequence;
            $quotation = $this->createQuotation(
                $requisition,
                $this->supplierA,
                'accepted',
                $this->quotationRate,
                Carbon::parse('2024-01-01')->addDays($sequence)->toDateTimeString(),
            );
            $quotation->items()->create([
                'pr_item_id' => $item->id,
                'price_per_kg' => $price,
                'amount' => 1,
            ]);

            $purchaseAt = Carbon::parse('2024-01-01')->addDays($sequence);
            $purchaseOrder = PurchaseOrder::create([
                'supplier_id' => $this->supplierA->id,
                'currency' => 'USD',
                'exchange_rate_id' => $this->historicalPoRate->id,
                'po_number' => $this->nextPurchaseOrderNumber(),
                'status' => 'completed',
                'created_by' => $this->purchasing->id,
            ]);
            $purchaseOrder->forceFill([
                'created_at' => $purchaseAt,
                'updated_at' => $purchaseAt,
            ])->saveQuietly();
            $purchaseOrder->quotations()->attach($quotation->id);
        }

        $parameters = [
            'supplier_id' => $this->supplierA->getRouteKey(),
            'material_name' => $materialName,
            'period_view' => 'monthly',
            'range' => 'all',
            'view' => 'json',
        ];
        $this->actingAs($this->purchasing);
        $requestPage = fn (int $page) => $this
            ->withHeader('X-Requested-With', 'XMLHttpRequest')
            ->getJson(route('purchasing.comparison.historical', [
                ...$parameters,
                'history_page' => $page,
            ]));

        $firstPage = $requestPage(1)
            ->assertOk()
            // Mission 07 (12.3): one weighted-average point per month (Jan and Feb 2024).
            ->assertJsonCount(2, 'chartData.labels')
            ->assertJsonCount(2, 'chartData.pricesIdr')
            ->assertJsonCount(50, 'tableData')
            ->assertJsonPath('pagination.current_page', 1)
            ->assertJsonPath('pagination.last_page', 2)
            ->assertJsonPath('pagination.total', 51)
            ->assertJsonPath('pagination.from', 1)
            ->assertJsonPath('pagination.to', 50);

        // Historical uses the annual 2024 rate (16,000), independent of the PO snapshot (15,000),
        // and Monthly Supporting Data defaults to newest PO first while preserving chronological % change.
        $this->assertEqualsWithDelta(976000, (float) $firstPage->json('tableData.0.price_idr'), 0.0001);
        $this->assertEqualsWithDelta(9760000, (float) $firstPage->json('tableData.0.total_idr'), 0.0001);
        $this->assertSame(61.0, (float) $firstPage->json('tableData.0.price_per_kg'));
        $this->assertSame('USD', $firstPage->json('tableData.0.currency'));
        $this->assertEqualsWithDelta(1.67, (float) $firstPage->json('tableData.0.change_pct'), 0.0001);
        $this->assertStringStartsWith(
            route('purchasing.requisitions.show', $requisitions->last()),
            (string) $firstPage->json('tableData.0.pr_url'),
        );
        // Bottom row of page 1 (sequence 2, 12 USD) still computes +9.09% against sequence 1 (11 USD) on page 2.
        $this->assertSame(12.0, (float) $firstPage->json('tableData.49.price_per_kg'));
        $this->assertEqualsWithDelta(9.09, (float) $firstPage->json('tableData.49.change_pct'), 0.0001);

        $secondPage = $requestPage(2)
            ->assertOk()
            ->assertJsonCount(2, 'chartData.labels')
            ->assertJsonCount(1, 'tableData')
            ->assertJsonPath('pagination.current_page', 2)
            ->assertJsonPath('pagination.from', 51)
            ->assertJsonPath('pagination.to', 51);

        $this->assertSame(
            hash('sha256', json_encode($firstPage->json('chartData'), JSON_THROW_ON_ERROR)),
            hash('sha256', json_encode($secondPage->json('chartData'), JSON_THROW_ON_ERROR)),
        );
        $this->assertSame($firstPage->json('summary'), $secondPage->json('summary'));
        $this->assertEqualsWithDelta(176000, (float) $secondPage->json('tableData.0.price_idr'), 0.0001);
        $this->assertEqualsWithDelta(1760000, (float) $secondPage->json('tableData.0.total_idr'), 0.0001);
        $this->assertSame(11.0, (float) $secondPage->json('tableData.0.price_per_kg'));
        $this->assertNull($secondPage->json('tableData.0.change_pct'));
        $this->assertStringStartsWith(
            route('purchasing.requisitions.show', $requisitions->first()),
            (string) $secondPage->json('tableData.0.pr_url'),
        );

        $requestPage(999)
            ->assertOk()
            ->assertJsonPath('pagination.current_page', 2)
            ->assertJsonCount(1, 'tableData');

        $yearly = $this
            ->withHeader('X-Requested-With', 'XMLHttpRequest')
            ->getJson(route('purchasing.comparison.historical', [
                ...$parameters,
                'period_view' => 'yearly',
                'history_page' => 2,
            ]))
            ->assertOk()
            ->assertJsonPath('pagination', null)
            ->assertJsonCount(1, 'chartData.labels')
            ->assertJsonCount(1, 'tableData');

        $this->assertSame('yearly', $yearly->json('periodView'));
    }

    public function test_vs_best_preserves_financial_summary_search_and_hash_link_contracts(): void
    {
        $pair = $this->createVsBestPair(
            'Precision Alloy Alpha',
            historicalPrice: 8,
            currentPrice: 10,
            quantity: 3,
            weightNeeded: 2.5,
            currentAmount: 1,
        );

        // Mission 07 (decision 34, AGENTS.md A-1): analytics use the benchmark effective
        // on the evaluation date (this newer rate), not the document snapshots.
        $this->createRate(20000, '2026-08-01');

        $response = $this->actingAs($this->purchasing);
        $response = $this->vsBestRequest(length: 25)->assertOk();

        $response
            ->assertJsonStructure([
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
            ])
            ->assertJsonPath('pagination.total', 1)
            ->assertJsonPath('meta.summary.total_rows', 1)
            ->assertJsonPath('meta.summary.competitive_count', 0)
            ->assertJsonPath('meta.summary.above_count', 1)
            ->assertJsonPath('meta.summary.total_potential_difference_idr', 300000)
            ->assertJsonPath('meta.summary.average_diff_idr_per_kg', 40000);

        $row = $response->json('data.0');
        $cells = $row['cells'];
        $this->assertSame(160000.0, (float) $cells['best_price']['raw']);
        $this->assertEmpty(array_diff([
            'material_name',
            'dimensions',
            'current_price',
            'best_price',
            'diff_per_kg',
            'potential_difference',
            'status',
        ], array_keys($cells)));
        $this->assertStringContainsString('Qty: 3', (string) ($cells['material_name']['tooltip'] ?? ''));
        $this->assertStringContainsString('Total: 7.5 kg', (string) ($cells['material_name']['tooltip'] ?? ''));
        $this->assertStringContainsString('Rp 200.000', (string) ($cells['current_price']['formatted'] ?? ''));
        $this->assertStringContainsString('10 USD/kg', (string) ($cells['current_price']['subtitle'] ?? ''));
        $this->assertStringContainsString('Rp 160.000', (string) ($cells['best_price']['formatted'] ?? ''));
        $this->assertStringContainsString('8 USD/kg', (string) ($cells['best_price']['subtitle'] ?? ''));
        $this->assertStringContainsString('+Rp 40.000', (string) ($cells['diff_per_kg']['formatted'] ?? ''));
        $this->assertStringContainsString('+25%', (string) ($cells['diff_per_kg']['subtitle'] ?? ''));
        $this->assertStringContainsString('Rp 300.000', (string) ($cells['potential_difference']['formatted'] ?? ''));
        $this->assertSame('Above History', $cells['status']['label'] ?? null);

        $actionsJson = json_encode($row['actions'], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
        $this->assertStringContainsString(
            route('purchasing.requisitions.show', $pair['current_pr'], false),
            (string) ($cells['material_name']['href'] ?? ''),
        );
        $this->assertStringContainsString(
            $pair['historical_pr']->pr_number,
            (string) ($cells['best_price']['subtitle'] ?? ''),
        );
        $this->assertStringContainsString(
            route('purchasing.quotations.show', $pair['current_quotation'], false),
            $actionsJson,
        );
        $this->assertStringContainsString(
            route('purchasing.quotations.show', $pair['historical_quotation'], false),
            $actionsJson,
        );
        $this->assertFalse(ctype_digit($pair['current_pr']->getRouteKey()));
        $this->assertFalse(ctype_digit($pair['current_quotation']->getRouteKey()));

        $this->createVsBestPair(
            'Precision Alloy Beta',
            historicalPrice: 9,
            currentPrice: 9.1,
            quantity: 1,
            weightNeeded: 5,
        );

        $filtered = $this->vsBestRequest(length: 25, search: 'Precision Alloy Alpha')
            ->assertOk()
            ->assertJsonPath('pagination.total', 1)
            ->assertJsonPath('meta.summary.total_rows', 1)
            ->assertJsonCount(1, 'data');
        $this->assertStringContainsString(
            'Precision Alloy Alpha',
            (string) ($filtered->json('data.0.cells.material_name.raw') ?? ''),
        );
    }

    public function test_vs_best_link_generation_query_count_does_not_scale_with_page_length(): void
    {
        foreach (range(1, 6) as $sequence) {
            $this->createVsBestPair(
                'Query Growth Material '.str_pad((string) $sequence, 2, '0', STR_PAD_LEFT),
                historicalPrice: 8 + ($sequence / 10),
                currentPrice: 10 + ($sequence / 10),
                quantity: 2,
                weightNeeded: 10,
            );
        }

        $this->actingAs($this->purchasing);
        $this->vsBestRequest(length: 6)->assertOk();

        [$oneRowResponse, $oneRowQueries] = $this->captureQueries(
            fn () => $this->vsBestRequest(length: 1),
        );
        $oneRowResponse->assertOk()->assertJsonCount(1, 'data');

        [$sixRowResponse, $sixRowQueries] = $this->captureQueries(
            fn () => $this->vsBestRequest(length: 6),
        );
        $sixRowResponse
            ->assertOk()
            ->assertJsonPath('pagination.total', 6)
            ->assertJsonCount(6, 'data');

        $this->assertLessThanOrEqual(
            count($oneRowQueries) + 1,
            count($sixRowQueries),
            'vs-best query count grew with rendered AG Grid rows; check route-link model lookups.',
        );
        $this->assertLessThanOrEqual(
            $this->routeModelLookupCount($oneRowQueries) + 1,
            $this->routeModelLookupCount($sixRowQueries),
            'vs-best generated per-row PurchaseRequisition or Quotation lookup queries.',
        );
    }

    public function test_vs_best_excludes_current_rows_from_soft_deleted_requisitions(): void
    {
        $pair = $this->createVsBestPair(
            'Soft Deleted Current Material',
            historicalPrice: 8,
            currentPrice: 10,
            quantity: 1,
            weightNeeded: 10,
        );
        $pair['current_pr']->delete();

        $this->actingAs($this->purchasing);
        $this->vsBestRequest(length: 25)
            ->assertOk()
            ->assertJsonPath('pagination.total', 0)
            ->assertJsonPath('meta.summary.total_rows', 0)
            ->assertJsonCount(0, 'data');
    }

    public function test_vs_best_does_not_link_to_a_soft_deleted_historical_requisition(): void
    {
        $pair = $this->createVsBestPair(
            'Soft Deleted Historical Material',
            historicalPrice: 8,
            currentPrice: 10,
            quantity: 1,
            weightNeeded: 10,
        );
        $historicalUrl = route('purchasing.requisitions.show', $pair['historical_pr'], false);
        $historicalPrNumber = $pair['historical_pr']->pr_number;
        $pair['historical_pr']->delete();

        $this->actingAs($this->purchasing);
        $response = $this->vsBestRequest(length: 25)
            ->assertOk()
            ->assertJsonPath('pagination.total', 1)
            ->assertJsonPath('meta.summary.total_rows', 1)
            ->assertJsonCount(1, 'data');

        $this->assertStringNotContainsString($historicalPrNumber, (string) ($response->json('data.0.cells.best_price.subtitle') ?? ''));
        $this->assertStringNotContainsString($historicalUrl, $response->getContent());
    }

    public function test_vs_best_reuses_the_best_history_winners_until_procurement_data_changes(): void
    {
        $this->createVsBestPair('Cached Best Material', historicalPrice: 8, currentPrice: 10, quantity: 1, weightNeeded: 10);
        $this->actingAs($this->purchasing);

        [$first, $firstQueries] = $this->captureQueries(fn () => $this->vsBestRequest(length: 25));
        [$second, $secondQueries] = $this->captureQueries(fn () => $this->vsBestRequest(length: 25));

        // 8 USD/kg at the 16,000 benchmark rate.
        $this->assertSame(128000.0, (float) $first->assertOk()->json('data.0.cells.best_price.raw'));
        $this->assertSame(128000.0, (float) $second->assertOk()->json('data.0.cells.best_price.raw'));
        $this->assertSame(
            1,
            $this->unrestrictedBestHistoryWindowCount(array_merge($firstQueries, $secondQueries)),
            'vs-best ranked the whole purchase history again; the best-history winners must be reused across statements and requests.',
        );

        // A cheaper purchase of the same material wins immediately (creating the PO bumps the procurement cache version).
        $this->createVsBestPair('Cached Best Material', historicalPrice: 6, currentPrice: 10, quantity: 1, weightNeeded: 10);
        $cheaper = $this->vsBestRequest(length: 25)->assertOk()->assertJsonCount(2, 'data');
        $this->assertSame([96000.0, 96000.0], array_map(
            static fn (array $row): float => (float) $row['cells']['best_price']['raw'],
            $cheaper->json('data'),
        ));

        // Cancelling the winning purchase order restores the previous best price.
        PurchaseOrder::query()->latest('id')->firstOrFail()->update(['status' => 'cancelled']);
        $restored = $this->vsBestRequest(length: 25)->assertOk()->assertJsonCount(2, 'data');
        $this->assertSame([128000.0, 128000.0], array_map(
            static fn (array $row): float => (float) $row['cells']['best_price']['raw'],
            $restored->json('data'),
        ));
    }

    public function test_historical_material_options_are_reused_until_procurement_data_changes(): void
    {
        $this->createVsBestPair('Cached Option Material', historicalPrice: 8, currentPrice: 10, quantity: 1, weightNeeded: 10);
        $this->actingAs($this->purchasing);
        $materialNames = static fn ($response): array => array_column($response->json('materials'), 'name');

        [$first] = $this->captureQueries(fn () => $this->getJson(route('purchasing.comparison.historical.materials')));
        [$second, $secondQueries] = $this->captureQueries(fn () => $this->getJson(route('purchasing.comparison.historical.materials')));

        $this->assertContains('Cached Option Material', $materialNames($first->assertOk()));
        $this->assertSame($first->json('materials'), $second->assertOk()->json('materials'));
        $this->assertSame(
            0,
            $this->countQueriesContaining($secondQueries, 'from `po_quotations` as `pq`'),
            'Historical material options re-read the purchase history on every request.',
        );

        $this->createVsBestPair('Newly Purchased Material', historicalPrice: 9, currentPrice: 10, quantity: 1, weightNeeded: 10);

        $this->assertContains(
            'Newly Purchased Material',
            $materialNames($this->getJson(route('purchasing.comparison.historical.materials'))->assertOk()),
        );
    }

    private function unrestrictedBestHistoryWindowCount(array $queries): int
    {
        return collect($queries)->filter(function (array $query): bool {
            $sql = strtolower($query['query']);

            return str_contains($sql, 'row_number() over') && ! str_contains($sql, '`qi`.`id` in (');
        })->count();
    }

    private function createEligibleRequisition(string $materialName): PurchaseRequisition
    {
        $requisition = $this->createRequisition($materialName);
        $this->createItem($requisition, $materialName, 1, 10);
        $this->createQuotation(
            $requisition,
            $this->supplierA,
            'submitted',
            $this->quotationRate,
            '2026-06-15 09:00:00',
        );
        $this->createQuotation(
            $requisition,
            $this->supplierB,
            'accepted',
            $this->quotationRate,
            '2026-06-16 09:00:00',
        );

        return $requisition;
    }

    /**
     * @return array{
     *     historical_pr: PurchaseRequisition,
     *     historical_quotation: Quotation,
     *     current_pr: PurchaseRequisition,
     *     current_quotation: Quotation
     * }
     */
    private function createVsBestPair(
        string $materialName,
        float $historicalPrice,
        float $currentPrice,
        int $quantity,
        float $weightNeeded,
        ?float $currentAmount = null,
    ): array {
        $historicalPr = $this->createRequisition($materialName.' History');
        $historicalItem = $this->createItem(
            $historicalPr,
            $materialName,
            $quantity,
            $weightNeeded,
        );
        $historicalQuotation = $this->createQuotation(
            $historicalPr,
            $this->supplierA,
            'accepted',
            $this->quotationRate,
            '2025-06-15 09:00:00',
        );
        $historicalQuotation->items()->create([
            'pr_item_id' => $historicalItem->id,
            'price_per_kg' => $historicalPrice,
            'amount' => QuotationItem::calculateAmount($historicalItem, $historicalPrice),
        ]);

        $purchaseOrder = PurchaseOrder::create([
            'supplier_id' => $this->supplierA->id,
            'currency' => 'USD',
            'exchange_rate_id' => $this->historicalPoRate->id,
            'po_number' => $this->nextPurchaseOrderNumber(),
            'status' => 'completed',
            'created_by' => $this->purchasing->id,
        ]);
        $purchaseOrder->forceFill([
            'created_at' => '2025-06-20 10:00:00',
            'updated_at' => '2025-06-20 10:00:00',
        ])->saveQuietly();
        $purchaseOrder->quotations()->attach($historicalQuotation->id);

        $currentPr = $this->createRequisition($materialName.' Current');
        $currentItem = $this->createItem(
            $currentPr,
            $materialName,
            $quantity,
            $weightNeeded,
        );
        $currentQuotation = $this->createQuotation(
            $currentPr,
            $this->supplierB,
            'submitted',
            $this->quotationRate,
            '2026-06-15 09:00:00',
        );
        $currentQuotation->items()->create([
            'pr_item_id' => $currentItem->id,
            'price_per_kg' => $currentPrice,
            'amount' => $currentAmount ?? QuotationItem::calculateAmount($currentItem, $currentPrice),
        ]);

        return [
            'historical_pr' => $historicalPr,
            'historical_quotation' => $historicalQuotation,
            'current_pr' => $currentPr,
            'current_quotation' => $currentQuotation,
        ];
    }

    private function createRequisition(string $label): PurchaseRequisition
    {
        $this->requisitionSequence++;

        return PurchaseRequisition::create([
            'period_id' => $this->period->id,
            'created_by' => $this->purchasing->id,
            'pr_number' => 'REQ/PERF/'.str_pad((string) $this->requisitionSequence, 3, '0', STR_PAD_LEFT),
            'notes' => $label,
            'status' => 'bidding',
        ]);
    }

    private function createItem(
        PurchaseRequisition $requisition,
        string $materialName,
        int $quantity,
        float $weightNeeded,
    ): PrItem {
        return $requisition->items()->create([
            'hs_code' => '7209.16.00',
            'material_name' => $materialName,
            'quantity' => $quantity,
            'shape' => 'Flat',
            'thickness' => 2.5,
            'width' => 1000,
            'length' => 2000,
            'weight_needed' => $weightNeeded,
        ]);
    }

    private function createQuotation(
        PurchaseRequisition $requisition,
        User $supplier,
        string $status,
        ExchangeRate $exchangeRate,
        ?string $submittedAt,
    ): Quotation {
        return Quotation::create([
            'pr_id' => $requisition->id,
            'supplier_id' => $supplier->id,
            'exchange_rate_id' => $exchangeRate->id,
            'currency' => 'USD',
            'status' => $status,
            'submitted_at' => $submittedAt,
        ]);
    }

    private function createRate(float $rate, string $validFrom): ExchangeRate
    {
        return ExchangeRate::create([
            'currency' => 'USD',
            'rate_to_idr' => $rate,
            'valid_from' => $validFrom,
            'created_by' => $this->purchasing->id,
        ]);
    }

    private function nextPurchaseOrderNumber(): string
    {
        $this->purchaseOrderSequence++;

        return 'PO/PERF/'.str_pad((string) $this->purchaseOrderSequence, 3, '0', STR_PAD_LEFT);
    }

    private function vsBestRequest(int $length, string $search = '')
    {
        $parameters = [
            'date_from' => '2026-01',
            'date_to' => '2026-12',
            'mode' => 'infinite',
            'start_row' => 0,
            'end_row' => $length,
            'search' => $search,
        ];

        return $this->getJson(route('purchasing.comparison.vs-best.grid-data').'?'.http_build_query($parameters));
    }

    private function captureQueries(callable $callback): array
    {
        DB::flushQueryLog();
        DB::enableQueryLog();

        try {
            $response = $callback();
            $queries = DB::getQueryLog();
        } finally {
            DB::disableQueryLog();
        }

        return [$response, $queries];
    }

    private function countQueriesContaining(array $queries, string $needle): int
    {
        return collect($queries)->filter(
            fn (array $query): bool => str_contains(strtolower($query['query']), strtolower($needle)),
        )->count();
    }

    private function routeModelLookupCount(array $queries): int
    {
        return collect($queries)->filter(function (array $query): bool {
            $sql = strtolower($query['query']);
            $isRouteModelTable = str_contains($sql, 'from `purchase_requisitions`')
                || str_contains($sql, 'from `quotations`');
            $isPrimaryKeyLookup = str_contains($sql, '`.`id` = ?')
                && str_contains($sql, 'limit 1');

            return $isRouteModelTable && $isPrimaryKeyLookup;
        })->count();
    }
}
