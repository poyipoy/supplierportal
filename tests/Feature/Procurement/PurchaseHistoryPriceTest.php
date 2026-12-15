<?php

namespace Tests\Feature\Procurement;

use App\Models\AnnualExchangeRate;
use App\Models\ExchangeRate;
use App\Models\HistoricalBenchmarkLine;
use App\Models\MaterialMaster;
use App\Models\PurchaseOrder;
use App\Models\Quotation;
use App\Services\Pricing\PurchaseHistoryPriceService;
use App\Services\PrItemAwardService;
use App\Services\PurchaseOrderGenerationService;
use App\Support\BusinessTime;
use App\Support\Pricing\EvaluationContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Mission 07 (plan section 12.3): weighted purchase history across
 * currencies at the single evaluation date (AC-19..24, AC-38, AC-39, AC-44).
 */
class PurchaseHistoryPriceTest extends TestCase
{
    use ProcurementFixtures;
    use RefreshDatabase;

    private const MATERIAL = 'M07 HISTORY STEEL';

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpProcurementActors();
    }

    public function test_ac19_weighted_average_uses_ordered_kg(): void
    {
        $this->po('IDR', 50000, 100);
        $this->po('IDR', 70000, 300);

        $total = $this->summary('IDR')['total'];

        $this->assertSame('65000.0000', $total['weighted_average']);
        $this->assertSame('50000.0000', $total['best']);
        $this->assertSame(2, $total['line_count']);
        $this->assertSame(2, $total['po_count']);
        $this->assertSame('400.0000', $total['total_kg']);
    }

    public function test_ac38_multi_currency_weighting_is_exact_and_missing_rates_are_reported(): void
    {
        $this->po('IDR', 50000, 100);
        $this->po('USD', 4, 300);
        $this->po('JPY', 500, 50);

        $summary = $this->summary('IDR');

        // (5,000,000 + 300 x 4 x 16,000) / 400 = 60,500; JPY has no rate.
        $this->assertSame('60500.0000', $summary['total']['weighted_average']);
        $this->assertSame(['lines' => 1, 'kg' => '50.0000', 'currencies' => ['JPY']], $summary['total']['excluded']);
        $this->assertNull($summary['rates']['JPY']['rate']);
        $this->assertSame('1.0000', $summary['rates']['IDR']['rate']);

        // Per-line computation gives the same value.
        $lines = app(PurchaseHistoryPriceService::class)->lines(['material_name' => self::MATERIAL], 'IDR', EvaluationContext::current())['rows'];
        $available = collect($lines)->whereNotNull('converted_total');
        $this->assertSame('60500.0000', bcdiv((string) $available->reduce(fn ($carry, $row) => bcadd($carry, $row['converted_total'], 8), '0'), (string) $available->reduce(fn ($carry, $row) => bcadd($carry, $row['kg'], 8), '0'), 4));
        $this->assertNull(collect($lines)->firstWhere('currency', 'JPY')['converted_price_per_kg']);
    }

    public function test_ac21_target_currency_conversion_keeps_original_values(): void
    {
        ExchangeRate::create(['currency' => 'JPY', 'rate_to_idr' => 100, 'valid_from' => now()->subDays(2)->toDateString(), 'created_by' => $this->purchasing->id]);
        $this->po('USD', 4, 100);
        $this->po('JPY', 640, 100);

        $usd = $this->summary('USD')['total'];
        // 4 USD and 640 JPY = 64,000 IDR = 4 USD.
        $this->assertSame('4.0000', $usd['weighted_average']);
        $lines = app(PurchaseHistoryPriceService::class)->lines(['material_name' => self::MATERIAL], 'IDR', EvaluationContext::current())['rows'];
        $this->assertSame(['USD', 'JPY'], array_column($lines, 'currency'));
        $this->assertSame(['4.0000', '640.0000'], array_column($lines, 'price_per_kg'));
        $this->assertSame(['64000.0000', '64000.0000'], array_column($lines, 'converted_price_per_kg'));
    }

    public function test_ac22_a_future_dated_benchmark_is_never_used(): void
    {
        $this->po('USD', 4, 100);
        ExchangeRate::create(['currency' => 'USD', 'rate_to_idr' => 20000, 'valid_from' => BusinessTime::today()->addDay()->toDateString(), 'created_by' => $this->purchasing->id]);

        $this->assertSame('64000.0000', $this->summary('IDR')['total']['weighted_average']);
    }

    public function test_ac23_and_ac24_new_benchmark_never_changes_document_snapshots(): void
    {
        $po = $this->po('USD', 4, 100);
        $snapshotTotal = PurchaseOrder::query()->whereKey($po->id)->withResolvedTotalIdr()->value('resolved_total_idr');

        ExchangeRate::create(['currency' => 'USD', 'rate_to_idr' => 17000, 'valid_from' => BusinessTime::today()->toDateString(), 'created_by' => $this->purchasing->id]);
        app()->forgetScopedInstances();

        $this->assertSame('68000.0000', $this->summary('IDR')['total']['weighted_average'], 'Analytics follow the evaluation-date benchmark.');
        $this->assertEquals($snapshotTotal, PurchaseOrder::query()->whereKey($po->id)->withResolvedTotalIdr()->value('resolved_total_idr'), 'Snapshot totals never move.');
        $this->assertEquals(6400000, (float) $snapshotTotal);
    }

    public function test_ac20_hollow_filters_on_outer_diameter_only_and_ranges_are_inclusive(): void
    {
        $this->po('IDR', 100, 10, shape: 'Hollow', dims: ['d_outer' => 50, 'd_inner' => 20]);
        $this->po('IDR', 200, 10, shape: 'Hollow', dims: ['d_outer' => 50, 'd_inner' => 30]);
        $this->po('IDR', 300, 10, shape: 'Hollow', dims: ['d_outer' => 60, 'd_inner' => 20]);

        $exact = $this->summary('IDR', ['shape' => 'Hollow', 'key_min' => 50, 'key_max' => 50])['total'];
        $this->assertSame(2, $exact['line_count']);
        $range = $this->summary('IDR', ['shape' => 'Hollow', 'key_min' => 50, 'key_max' => 60])['total'];
        $this->assertSame(3, $range['line_count'], 'Both bounds are inclusive.');
        $this->assertSame(0, $this->summary('IDR', ['shape' => 'Hollow', 'key_min' => 50.0001, 'key_max' => 59.9999])['total']['line_count']);
    }

    public function test_only_po_lines_count_and_cancelled_deleted_or_unawarded_lines_never_do(): void
    {
        $kept = $this->po('IDR', 1000, 10);
        $cancelled = $this->po('IDR', 2000, 10);
        $cancelled->forceFill(['status' => 'cancelled'])->save();
        $deleted = $this->po('IDR', 3000, 10);
        $deleted->delete();

        // A submitted quotation without a PO never enters history.
        $pr = $this->createRequisition([['quantity' => 10, 'weight_needed' => 1]]);
        $pr->items[0]->forceFill(['material_name' => self::MATERIAL])->save();
        $this->createQuotation($pr, [['price_per_kg' => 1, 'available_qty' => 10, 'offered_weight_per_unit' => 1]]);

        // A second, unawarded line of an awarded quotation is excluded.
        $twoLines = $this->createRequisition([['quantity' => 10, 'weight_needed' => 1], ['quantity' => 10, 'weight_needed' => 1]]);
        $twoLines->items->each(fn ($item) => $item->forceFill(['material_name' => self::MATERIAL])->save());
        $quotation = $this->createQuotation($twoLines, [['price_per_kg' => 4000, 'available_qty' => 10, 'offered_weight_per_unit' => 1], ['price_per_kg' => 9, 'available_qty' => 10, 'offered_weight_per_unit' => 1]]);
        $quotation->forceFill(['currency' => 'IDR', 'exchange_rate_id' => null])->save();
        $this->generate($twoLines, $quotation, [$twoLines->items[0]->id => $quotation->items[0]->id]);

        $total = $this->summary('IDR')['total'];
        $this->assertSame(2, $total['line_count']);
        $this->assertSame('2500.0000', $total['weighted_average']);
        $this->assertSame(1, DB::table('po_quotations')->where('po_id', $kept->id)->count(), 'One pivot row per quotation (no double counting).');
    }

    public function test_frozen_ordered_kg_is_used_and_the_write_flag_does_not_change_analytics(): void
    {
        $this->po('IDR', 200, 6); // legacy-path PO, created before the write path is enabled
        config(['procurement.ordered_quantity_write_enabled' => true, 'procurement.allow_offer_surplus' => true]);
        $pr = $this->createRequisition([['quantity' => 10, 'weight_needed' => 1]]);
        $pr->items[0]->forceFill(['material_name' => self::MATERIAL])->save();
        $quotation = $this->createQuotation($pr, [['price_per_kg' => 100, 'available_qty' => 15, 'offered_weight_per_unit' => 2]]);
        $quotation->forceFill(['currency' => 'IDR', 'exchange_rate_id' => null])->save();
        app(PrItemAwardService::class)->awardBatch($pr, [$pr->items[0]->id => $quotation->items[0]->id], $this->purchasing, [$pr->items[0]->id => ['order_qty' => 12]]);
        app(PurchaseOrderGenerationService::class)->generateFromAwards($pr->fresh()->awards->pluck('id')->all(), $this->purchasing);
        $on = $this->summary('IDR')['total'];
        $this->assertSame('30.0000', $on['total_kg'], 'Frozen 12 x 2 kg plus 6 kg, not the offered 30 kg.');
        config(['procurement.ordered_quantity_write_enabled' => false, 'procurement.allow_offer_surplus' => false]);
        $this->assertSame($on, $this->summary('IDR')['total']);
    }

    public function test_ac39_one_evaluation_date_per_request_for_two_frozen_dates(): void
    {
        $this->po('USD', 4, 100);
        foreach (['2026-11-03' => 18000, '2026-11-10' => 19000] as $date => $rate) {
            ExchangeRate::create(['currency' => 'USD', 'rate_to_idr' => $rate, 'valid_from' => $date, 'created_by' => $this->purchasing->id]);
        }

        foreach (['2026-11-05 23:59:00' => '72000.0000', '2026-11-12 08:00:00' => '76000.0000'] as $jakarta => $expected) {
            $this->travelTo(BusinessTime::parseDate(substr($jakarta, 0, 10))->setTimeFromTimeString(substr($jakarta, 11))->utc());
            app()->forgetScopedInstances();
            $context = EvaluationContext::current();
            $this->assertSame(BusinessTime::today()->toDateString(), $context->dateString());

            // The clock crosses midnight mid-request: the context does not move.
            $this->travel(2)->minutes();
            $summary = app(PurchaseHistoryPriceService::class)->summarize(['material_name' => self::MATERIAL], 'IDR', $context);
            $this->assertSame($expected, $summary['total']['weighted_average']);
            $this->assertSame(substr($jakarta, 0, 10), $summary['evaluation_date']);
            $this->travelBack();
        }
    }

    public function test_summarize_avoids_duplicate_date_expressions_and_constants_in_group_by_for_strict_sql_modes(): void
    {
        if (in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
            DB::statement("SET SESSION sql_mode = CONCAT_WS(',', @@SESSION.sql_mode, 'ONLY_FULL_GROUP_BY')");
        }

        AnnualExchangeRate::create(['year' => 2025, 'revision' => 1, 'currency' => 'USD', 'rate_to_idr' => '15000.0000', 'created_by' => $this->purchasing->id]);
        AnnualExchangeRate::create(['year' => 2026, 'revision' => 1, 'currency' => 'USD', 'rate_to_idr' => '16500.0000', 'created_by' => $this->purchasing->id]);

        $material = MaterialMaster::create([
            'material_code' => self::MATERIAL,
            'normalized_code' => self::MATERIAL,
            'raw_category' => 'Alloy Steel',
            'hs_category' => MaterialMaster::HS_CATEGORY_ALLOY_FLAT_BAR_ROLLED,
            'density_profile' => MaterialMaster::DENSITY_STEEL,
            'manufacturer_scope' => MaterialMaster::MANUFACTURER_DAIDO,
            'is_active' => true,
            'created_by' => $this->purchasing->id,
        ]);

        // 2025-06-15 WIB and 2026-03-20 WIB portal POs + imported benchmark lines.
        $po2025 = $this->po('USD', 4, 100);
        DB::table('purchase_orders')->where('id', $po2025->id)->update(['created_at' => '2025-06-15 03:00:00']);

        $po2026 = $this->po('USD', 5, 100);
        DB::table('purchase_orders')->where('id', $po2026->id)->update(['created_at' => '2026-03-20 03:00:00']);

        HistoricalBenchmarkLine::create([
            'po_number' => 'IMP-2025-001',
            'po_number_normalized' => 'IMP-2025-001',
            'line_no' => 1,
            'po_date' => '2025-06-18',
            'po_datetime_utc' => '2025-06-18 03:00:00',
            'po_year' => 2025,
            'supplier_name' => 'Legacy Benchmark Mill',
            'material_master_id' => $material->id,
            'material_code_snapshot' => self::MATERIAL,
            'shape' => 'Flat',
            'key_dimension' => '20.0000',
            'rounded_dimension' => 20,
            'ordered_weight_kg' => '50.0000',
            'currency' => 'USD',
            'price_per_kg' => '6.0000',
            'created_by' => $this->purchasing->id,
        ]);

        HistoricalBenchmarkLine::create([
            'po_number' => 'IMP-2026-001',
            'po_number_normalized' => 'IMP-2026-001',
            'line_no' => 1,
            'po_date' => '2026-03-25',
            'po_datetime_utc' => '2026-03-25 03:00:00',
            'po_year' => 2026,
            'supplier_name' => 'Legacy Benchmark Mill',
            'material_master_id' => $material->id,
            'material_code_snapshot' => self::MATERIAL,
            'shape' => 'Flat',
            'key_dimension' => '20.0000',
            'rounded_dimension' => 20,
            'ordered_weight_kg' => '50.0000',
            'currency' => 'IDR',
            'price_per_kg' => '90000.0000',
            'created_by' => $this->purchasing->id,
        ]);

        $service = app(PurchaseHistoryPriceService::class);
        $context = EvaluationContext::current();
        $filter = ['material_name' => self::MATERIAL, 'material_master_id' => $material->id, 'shape' => 'Flat'];

        foreach (['none', 'month', 'year'] as $period) {
            foreach ([false, true] as $annualRates) {
                DB::flushQueryLog();
                DB::enableQueryLog();

                $result = $service->summarize($filter, 'IDR', $context, $period, $annualRates);

                $queries = DB::getQueryLog();
                DB::disableQueryLog();

                // Annual rates: (400*15000 + 300*15000 + 500*16500 + 50*90000) / 300 = 23,250,000 / 300 = 77500.0000.
                // Effective rate (USD=16000): (1200*16000 + 4,500,000) / 300 = 23,700,000 / 300 = 79000.0000.
                $this->assertSame(
                    $annualRates ? '77500.0000' : '79000.0000',
                    $result['total']['weighted_average'],
                    "Parity mismatch for period={$period}, annualRates=".($annualRates ? 'true' : 'false'),
                );
                $this->assertSame('300.0000', $result['total']['total_kg']);
                $this->assertSame(4, $result['total']['line_count']);
                $this->assertSame(4, $result['total']['po_count']);

                if ($period === 'year' && $annualRates) {
                    $this->assertSame(['2025', '2026'], array_column($result['periods'], 'period'));
                    $this->assertSame(['70000.0000', '85000.0000'], array_column($result['periods'], 'weighted_average'));
                }

                $aggregateQueries = array_values(array_filter(
                    $queries,
                    static fn (array $entry): bool => stripos($entry['query'], ' group by ') !== false,
                ));
                $this->assertCount(2, $aggregateQueries, "Expected portal + benchmark aggregate queries for period={$period}");

                foreach ($aggregateQueries as $entry) {
                    $sql = $entry['query'];
                    $this->assertSame(1, preg_match('/^select\s+(.*?)\s+from\s+/is', $sql, $selectMatch));
                    $this->assertSame(1, preg_match('/\s+group by\s+(.*)$/is', $sql, $groupMatch));

                    $selectClause = $selectMatch[1];
                    $groupClause = trim($groupMatch[1]);

                    // Regression guard for MariaDB 11.4 ONLY_FULL_GROUP_BY (Error 1055):
                    // never duplicate DATE_FORMAT/strftime expressions, never group by NULL/'all', and never sort in SQL.
                    $dateFuncMatches = preg_match_all('/\b(?:DATE_FORMAT|strftime)\s*\(/i', $selectClause);
                    $this->assertLessThanOrEqual(1, $dateFuncMatches, "Duplicate date expression in SELECT: {$selectClause}");
                    $this->assertDoesNotMatchRegularExpression('/\border by\b/i', $groupClause);
                    $this->assertDoesNotMatchRegularExpression('/\bNULL\b|\'all\'/i', $groupClause);

                    $groupExprs = array_map(
                        static fn (string $expr): string => preg_replace('/\s+/', ' ', trim($expr)) ?? trim($expr),
                        preg_split('/,(?![^()]*\))/', $groupClause) ?: [],
                    );
                    $this->assertSame(
                        array_values(array_unique($groupExprs)),
                        $groupExprs,
                        "Duplicate expression in GROUP BY: {$groupClause}",
                    );
                }
            }
        }

        $this->actingAs($this->purchasing)
            ->getJson(route('purchasing.comparison.historical', [
                'view' => 'json',
                'include_grid' => '1',
                'period_view' => 'yearly',
                'range' => 'all',
                'material_name' => self::MATERIAL,
                'shape' => 'Flat',
                'currency' => 'IDR',
            ]))
            ->assertOk()
            ->assertJsonPath('periodView', 'yearly')
            ->assertJsonPath('chartData.labels', ['2025', '2026'])
            ->assertJsonPath('summary.weighted_average', '77500.0000')
            ->assertJsonPath('tableGrid.periodView', 'yearly');
    }

    private function summary(string $currency, array $filter = []): array
    {
        return app(PurchaseHistoryPriceService::class)->summarize(['material_name' => self::MATERIAL, ...$filter], $currency, EvaluationContext::current());
    }

    /**
     * One PO line of $qty units at 1 kg/unit (so KG = qty) and $price per KG.
     */
    private function po(string $currency, float $price, int $qty, string $shape = 'Flat', array $dims = []): PurchaseOrder
    {
        $pr = $this->createRequisition([['quantity' => $qty, 'weight_needed' => 1]]);
        $pr->items[0]->forceFill(['material_name' => self::MATERIAL, 'shape' => $shape, ...$dims])->save();
        $quotation = $this->createQuotation($pr, [['price_per_kg' => $price, 'available_qty' => $qty, 'offered_weight_per_unit' => 1]]);
        if ($currency !== 'USD') {
            $quotation->forceFill(['currency' => $currency, 'exchange_rate_id' => null])->save();
        }
        if ($dims !== []) {
            $quotation->items[0]->forceFill(collect($dims)->mapWithKeys(fn ($value, $field) => ['available_'.$field => $value])->all())->save();
        }

        return $this->generate($pr, $quotation, [$pr->items[0]->id => $quotation->items[0]->id]);
    }

    private function generate($pr, Quotation $quotation, array $selections): PurchaseOrder
    {
        $awards = app(PrItemAwardService::class)->awardBatch($pr, $selections, $this->purchasing);

        return app(PurchaseOrderGenerationService::class)->generateFromAwards($awards->pluck('id')->all(), $this->purchasing)->sole();
    }
}
