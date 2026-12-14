<?php

namespace Tests\Feature\Ui;

use App\Models\ExchangeRate;
use App\Models\Period;
use App\Models\PurchaseOrder;
use App\Models\PurchaseRequisition;
use App\Models\Quotation;
use App\Models\Supplier;
use App\Models\User;
use App\Support\HashidCodec;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Price Comparison zooms: `comparison_prs` (Inter-Supplier PR picker) and `historical_materials`
 * (Historical material select). Purchasing only; values match what the pages already accept.
 */
class PriceComparisonLookupTest extends TestCase
{
    use RefreshDatabase;

    private User $purchasing;

    private User $s1;

    private User $s2;

    private Period $period;

    private ExchangeRate $rate;

    private int $sequence = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-10-28 10:00:00');
        $this->purchasing = User::factory()->create(['role' => 'purchasing']);
        $this->period = Period::create(['name' => 'Oct', 'month' => 10, 'year' => 2026, 'status' => 'open', 'created_by' => $this->purchasing->id]);
        $this->rate = ExchangeRate::create(['currency' => 'USD', 'rate_to_idr' => 16000, 'valid_from' => '2025-01-01', 'created_by' => $this->purchasing->id]);
        foreach (['s1' => 'PT Satu', 's2' => 'PT Dua'] as $key => $company) {
            $this->{$key} = User::factory()->create(['role' => 'supplier']);
            Supplier::create(['user_id' => $this->{$key}->id, 'company_name' => $company]);
        }
    }

    public function test_only_purchasing_may_open_the_comparison_zooms(): void
    {
        foreach (['admin', 'finance', 'qc', 'ga'] as $role) {
            $user = User::factory()->create(['role' => $role]);
            foreach (['comparison_prs', 'historical_materials', 'comparison_pr_materials', 'vs_best_materials', 'currencies'] as $entity) {
                $this->actingAs($user)
                    ->getJson(route('ui.lookups.index', ['entity' => $entity]))
                    ->assertForbidden();
            }
        }

        $this->actingAs($this->s1)
            ->getJson(route('ui.lookups.index', ['entity' => 'comparison_prs']))
            ->assertForbidden();
    }

    public function test_comparison_prs_lists_only_prs_with_two_eligible_quotations_and_returns_the_pr_hash(): void
    {
        $eligible = $this->pr('REQ/ZOOM/001', ['submitted', 'accepted'], 'SKD11');
        $this->pr('REQ/ZOOM/002', ['submitted'], 'SKD11');
        $this->pr('REQ/ZOOM/003', ['submitted', 'draft'], 'S45C');

        $response = $this->actingAs($this->purchasing)
            ->getJson(route('ui.lookups.index', ['entity' => 'comparison_prs']))
            ->assertOk()
            ->assertJsonPath('entity', 'comparison_prs')
            ->assertJsonPath('pagination.total', 1);

        $row = $response->json('rows.0');
        $this->assertSame($eligible->getRouteKey(), $row['value']);
        $this->assertSame('REQ/ZOOM/001', $row['cells']['pr_number']);
        $this->assertStringContainsString('SKD11', $row['cells']['materials']);
        $this->assertStringNotContainsString('<', json_encode($response->json('rows')));

        $this->actingAs($this->purchasing)
            ->getJson(route('ui.lookups.index', ['entity' => 'comparison_prs', 'search' => '100%_']))
            ->assertOk()
            ->assertJsonPath('pagination.total', 0);
    }

    public function test_historical_materials_returns_material_shape_keys_scoped_by_supplier_hash(): void
    {
        $this->po($this->s1, 'SCM440', 'Flat');
        $this->po($this->s1, 'S45C', 'Round');
        $this->po($this->s2, 'SKD61', 'Hollow');

        $all = $this->actingAs($this->purchasing)
            ->getJson(route('ui.lookups.index', ['entity' => 'historical_materials']))
            ->assertOk();
        $this->assertEqualsCanonicalizing(['SCM440|Flat', 'S45C|Round', 'SKD61|Hollow'], collect($all->json('rows'))->pluck('value')->all());

        $s1 = $this->getJson(route('ui.lookups.index', ['entity' => 'historical_materials', 'supplier' => $this->s1->getRouteKey()]))
            ->assertOk();
        $this->assertEqualsCanonicalizing(['SCM440|Flat', 'S45C|Round'], collect($s1->json('rows'))->pluck('value')->all());

        $searched = $this->getJson(route('ui.lookups.index', ['entity' => 'historical_materials', 'search' => 'scm']))
            ->assertOk();
        $this->assertSame(['SCM440|Flat'], collect($searched->json('rows'))->pluck('value')->all());

        $round = $this->getJson(route('ui.lookups.index', ['entity' => 'historical_materials', 'shape' => 'Round']))
            ->assertOk();
        $this->assertSame(['S45C|Round'], collect($round->json('rows'))->pluck('value')->all());

        $this->getJson(route('ui.lookups.index', ['entity' => 'historical_materials', 'shape' => 'Square']))
            ->assertUnprocessable();
    }

    public function test_historical_materials_rejects_raw_ids_and_non_supplier_hashes(): void
    {
        $this->actingAs($this->purchasing)
            ->getJson(route('ui.lookups.index', ['entity' => 'historical_materials', 'supplier' => (string) $this->s1->id]))
            ->assertNotFound();

        $this->getJson(route('ui.lookups.index', ['entity' => 'historical_materials', 'supplier' => $this->purchasing->getRouteKey()]))
            ->assertNotFound();

        $this->getJson(route('ui.lookups.index', ['entity' => 'historical_materials', 'supplier' => 'bad-hash!']))
            ->assertUnprocessable();
    }

    public function test_comparison_pr_materials_lists_the_selected_pr_items_by_item_id(): void
    {
        $pr = $this->pr('REQ/ZOOM/010', ['submitted', 'accepted'], 'SKD11');
        $round = $pr->items()->create(['material_name' => 'SKD11', 'shape' => 'Round', 'quantity' => 3, 'length' => 300, 'weight_needed' => 6, 'd_outer' => 40]);
        $this->pr('REQ/ZOOM/011', ['submitted', 'accepted'], 'S45C');

        $response = $this->actingAs($this->purchasing)
            ->getJson(route('ui.lookups.index', ['entity' => 'comparison_pr_materials', 'pr' => $pr->getRouteKey()]))
            ->assertOk()
            ->assertJsonPath('entity', 'comparison_pr_materials')
            ->assertJsonPath('pagination.total', 2);

        // Values are the PR item ids the Material filter options carry; same-name items show their shape.
        $rows = collect($response->json('rows'));
        $this->assertSame($pr->items()->orderBy('id')->pluck('id')->map(fn ($id) => (string) $id)->all(), $rows->pluck('value')->all());
        $this->assertSame(['SKD11 (Flat)', 'SKD11 (Round)'], $rows->pluck('label')->all());
        $this->assertSame('3', $rows->firstWhere('value', (string) $round->id)['cells']['quantity']);

        $this->getJson(route('ui.lookups.index', ['entity' => 'comparison_pr_materials']))
            ->assertOk()
            ->assertJsonPath('pagination.total', 0);
        $this->getJson(route('ui.lookups.index', ['entity' => 'comparison_pr_materials', 'pr' => (string) $pr->id]))
            ->assertNotFound();
        $this->getJson(route('ui.lookups.index', ['entity' => 'comparison_pr_materials', 'pr' => 'bad-hash!']))
            ->assertUnprocessable();
    }

    public function test_vs_best_materials_lists_name_shape_keys_of_current_offers_only(): void
    {
        $this->po($this->s1, 'SCM440', 'Flat');
        $this->po($this->s2, 'S45C', 'Round');
        // Quotations without offered items and draft offers are not current offers.
        $this->pr('REQ/ZOOM/020', ['submitted', 'accepted'], 'SKD61');
        $draft = $this->pr('REQ/ZOOM/021', ['draft'], 'NAK80');
        $draft->quotations()->first()->items()->create(['pr_item_id' => $draft->items()->first()->id, 'is_available' => true, 'price_per_kg' => 9, 'amount' => 90]);

        $response = $this->actingAs($this->purchasing)
            ->getJson(route('ui.lookups.index', ['entity' => 'vs_best_materials']))
            ->assertOk()
            ->assertJsonPath('entity', 'vs_best_materials');
        $this->assertSame(['S45C|Round', 'SCM440|Flat'], collect($response->json('rows'))->pluck('value')->all());

        $searched = $this->getJson(route('ui.lookups.index', ['entity' => 'vs_best_materials', 'search' => 'scm']))
            ->assertOk();
        $this->assertSame(['SCM440|Flat'], collect($searched->json('rows'))->pluck('value')->all());
    }

    public function test_currencies_lists_the_benchmark_currencies_with_localized_names(): void
    {
        $response = $this->actingAs($this->purchasing)
            ->getJson(route('ui.lookups.index', ['entity' => 'currencies']))
            ->assertOk()
            ->assertJsonPath('entity', 'currencies')
            ->assertJsonPath('pagination.total', count(ExchangeRate::CURRENCIES));

        $rows = collect($response->json('rows'));
        $this->assertEqualsCanonicalizing(ExchangeRate::CURRENCIES, $rows->pluck('value')->all());
        $this->assertSame($rows->pluck('value')->all(), $rows->pluck('label')->all(), 'the field shows the code only');
        $usd = $rows->firstWhere('value', 'USD');
        $this->assertSame('USD', $usd['cells']['code']);
        $this->assertSame(__('terms.currency_usd'), $usd['cells']['name']);
        $this->assertSame(['code', 'name'], collect($response->json('columns'))->pluck('key')->all());
        $this->assertStringNotContainsString('<', json_encode($response->json('rows')));

        $searched = $this->getJson(route('ui.lookups.index', ['entity' => 'currencies', 'search' => __('terms.currency_jpy')]))
            ->assertOk();
        $this->assertSame(['JPY'], collect($searched->json('rows'))->pluck('value')->all());

        $filtered = $this->getJson(route('ui.lookups.index', ['entity' => 'currencies', 'filters' => ['code' => 'id']]))
            ->assertOk();
        $this->assertSame(['IDR'], collect($filtered->json('rows'))->pluck('value')->all());

        $desc = $this->getJson(route('ui.lookups.index', ['entity' => 'currencies', 'sort_col' => 'code', 'sort_dir' => 'desc']))
            ->assertOk();
        $this->assertSame(['USD', 'JPY', 'IDR', 'CNY'], collect($desc->json('rows'))->pluck('value')->all());
    }

    /** @return array<string, array{0: string, 1: bool}> */
    public static function comparisonTabSurfaces(): array
    {
        $tabs = ['purchasing.comparison.inter-supplier', 'purchasing.comparison.historical', 'purchasing.comparison.vs-best'];
        $cases = [];
        foreach ($tabs as $route) {
            $cases[$route.' flush'] = [$route, true];
            $cases[$route.' legacy'] = [$route, false];
        }

        return $cases;
    }

    #[DataProvider('comparisonTabSurfaces')]
    public function test_comparison_currency_is_a_zoom_field_instead_of_a_dropdown(string $route, bool $flush): void
    {
        config(['ui.flush_layout.enabled' => $flush]);

        $html = $this->actingAs($this->purchasing)->get(route($route, ['currency' => 'USD']))->assertOk()->getContent();

        $this->assertMatchesRegularExpression('/<label[^>]*for="(analysisCurrency[A-Za-z0-9_]*)"[^>]*>/', $html, 'the Currency label targets the zoom input');
        $this->assertMatchesRegularExpression('/<input[^>]*type="text"[^>]*name="currency"[^>]*value="USD"[^>]*readonly[^>]*>/', $html, 'the field is a read-only input that still submits currency');
        $this->assertStringContainsString('data-lookup-entity="currencies"', $html);
        $this->assertMatchesRegularExpression('/data-lookup-proxy-for="#analysisCurrency[A-Za-z0-9_]*"[^>]*data-lookup-proxy-submit/s', $html, 'a pick submits the currency form');
        $this->assertDoesNotMatchRegularExpression('/<select\b[^>]*\bname="currency"\b/', $html, 'no currency dropdown select is left behind');
        $this->assertDoesNotMatchRegularExpression('/<[^>]*\bdata-analysis-currency\b/', $html, 'no dropdown element is left behind');
    }

    public function test_historical_source_currency_is_a_multi_zoom_field_that_keeps_the_filter_select(): void
    {
        $html = $this->actingAs($this->purchasing)
            ->get(route('purchasing.comparison.historical', ['source_currencies' => ['USD', 'IDR']]))
            ->assertOk()
            ->getContent();

        $this->assertMatchesRegularExpression('/<select[^>]*id="historicalFilterSourceCurrencies"[^>]*multiple[^>]*hidden/s', $html, 'the supporting-filter script still reads and writes this native select');
        foreach (ExchangeRate::CURRENCIES as $code) {
            $selected = in_array($code, ['USD', 'IDR'], true) ? ' selected' : '';
            $this->assertMatchesRegularExpression('/<option value="'.$code.'"'.$selected.'>/', $html);
        }
        $this->assertMatchesRegularExpression('/data-lookup-entity="currencies"[^>]*data-lookup-mode="multi"[^>]*data-lookup-proxy-for="#historicalFilterSourceCurrencies"/s', $html);
        $this->assertStringContainsString('id="historicalFilterSourceCurrenciesDisplay"', $html);
    }

    public function test_historical_pr_materials_lists_selected_pr_items_with_hashids_and_metadata(): void
    {
        $pr = $this->pr('REQ/ZOOM/030', ['submitted', 'accepted'], 'SKD11');
        $first = $pr->items()->first();
        $second = $pr->items()->create(['material_name' => 'S45C', 'shape' => 'Round', 'quantity' => 4, 'length' => 300, 'weight_needed' => 7, 'd_outer' => 50]);

        $response = $this->actingAs($this->purchasing)
            ->getJson(route('ui.lookups.index', ['entity' => 'historical_pr_materials', 'pr' => $pr->getRouteKey()]))
            ->assertOk()
            ->assertJsonPath('entity', 'historical_pr_materials')
            ->assertJsonPath('pagination.total', 2);

        $rows = collect($response->json('rows'));
        $this->assertSame([HashidCodec::encode($first->id), HashidCodec::encode($second->id)], $rows->pluck('value')->all());
        $secondRow = $rows->firstWhere('value', HashidCodec::encode($second->id));
        $this->assertSame('S45C', $secondRow['cells']['material_name']);
        $this->assertSame('Round', $secondRow['cells']['shape']);
        $this->assertSame('4', $secondRow['cells']['quantity']);
        $this->assertStringContainsString('S45C (Round)', $secondRow['label']);

        $searched = $this->getJson(route('ui.lookups.index', ['entity' => 'historical_pr_materials', 'pr' => $pr->getRouteKey(), 'search' => 's45c']))
            ->assertOk();
        $this->assertSame([HashidCodec::encode($second->id)], collect($searched->json('rows'))->pluck('value')->all());

        $this->getJson(route('ui.lookups.index', ['entity' => 'historical_pr_materials']))
            ->assertOk()
            ->assertJsonPath('pagination.total', 0);
        $this->getJson(route('ui.lookups.index', ['entity' => 'historical_pr_materials', 'pr' => (string) $pr->id]))
            ->assertNotFound();
    }

    public function test_historical_pr_mode_renders_chart_material_zoom_instead_of_dropdown(): void
    {
        $pr = $this->prWithOffers('REQ/ZOOM/031', 'SKD11');
        $url = route('purchasing.comparison.historical', ['pr_id' => $pr->getRouteKey()]);

        foreach ([true, false] as $flush) {
            config(['ui.flush_layout.enabled' => $flush]);
            $html = $this->actingAs($this->purchasing)->get($url)->assertOk()->getContent();

            $this->assertStringContainsString('id="historicalPrChartItemDisplay"', $html);
            $this->assertMatchesRegularExpression('/<input[^>]*type="text"[^>]*id="historicalPrChartItemDisplay"[^>]*readonly/s', $html);
            $this->assertMatchesRegularExpression('/<input[^>]*type="hidden"[^>]*id="historicalPrChartItem"/s', $html);
            $this->assertDoesNotMatchRegularExpression('/<select\b[^>]*id="historicalPrChartItem"/', $html);
            $this->assertStringContainsString('data-lookup-entity="historical_pr_materials"', $html);
            $this->assertStringContainsString('data-lookup-proxy-for="#historicalPrChartItem"', $html);
            $this->assertStringContainsString('data-lookup-proxy-label="#historicalPrChartItemDisplay"', $html);
            $this->assertStringContainsString('data-lookup-params-from=\'{"pr":"#historicalPrHash"}\'', $html);

            if ($flush) {
                $this->assertMatchesRegularExpression('/class="ui-comparison-context-bar__pr"[^>]*>.*?REQ\/ZOOM\/031/s', $html);
            }
        }
    }

    public function test_comparison_tabs_place_tabs_above_commands_and_keep_filter_actions_in_filter_grid(): void
    {
        config(['ui.flush_layout.enabled' => true]);

        $vsBestHtml = $this->actingAs($this->purchasing)->get(route('purchasing.comparison.vs-best'))->assertOk()->getContent();
        $this->assertStringContainsString('data-tab-strip', $vsBestHtml);
        $this->assertStringNotContainsString('ui-comparison-toolbar__bar', $vsBestHtml, 'vs Best Price has no session commands and must omit empty toolbar bar');
        $this->assertMatchesRegularExpression('/class="ui-workbench360__filter-actions"[^>]*>.*?type="submit"[^>]*>.*?data-server-tabs-reset/s', $vsBestHtml);

        $historicalHtml = $this->actingAs($this->purchasing)->get(route('purchasing.comparison.historical'))->assertOk()->getContent();
        $this->assertStringContainsString('data-tab-strip', $historicalHtml);
        $this->assertMatchesRegularExpression('/class="ui-workbench360__filter-actions"[^>]*>.*?type="submit"[^>]*>.*?data-server-tabs-reset/s', $historicalHtml);
        $this->assertLessThan(strpos($historicalHtml, 'ui-comparison-toolbar__bar'), strpos($historicalHtml, 'data-tab-strip'), 'tabs sit at the top above session commands');

        $interPr = $this->prWithOffers('REQ/ZOOM/032', 'SKD11');
        $interEmptyHtml = $this->actingAs($this->purchasing)->get(route('purchasing.comparison.inter-supplier'))->assertOk()->getContent();
        $this->assertStringNotContainsString('ui-comparison-toolbar__bar', $interEmptyHtml, 'Inter-Supplier without a PR has no session commands and omits empty toolbar bar');
        $this->assertMatchesRegularExpression('/class="ui-workbench360__filter-actions"[^>]*>.*?type="submit"/s', $interEmptyHtml);

        $interHtml = $this->actingAs($this->purchasing)->get(route('purchasing.comparison.inter-supplier', ['pr_id' => $interPr->getRouteKey()]))->assertOk()->getContent();
        $this->assertStringNotContainsString('ui-comparison-toolbar__bar', $interHtml, 'Inter-Supplier commands live in the matrix toolbar and chart heading');
        $this->assertMatchesRegularExpression('/class="ui-workbench360__filter-actions"[^>]*>.*?type="submit"/s', $interHtml);

        foreach (['vs Best Price' => $vsBestHtml, 'Historical' => $historicalHtml, 'Inter-Supplier' => $interHtml] as $label => $html) {
            preg_match_all('/<a[^>]*data-server-tabs-reset[^>]*>/', $html, $resets);
            foreach ($resets[0] ?? [] as $resetTag) {
                $this->assertStringNotContainsString('data-server-tab=', $resetTag, $label.' reset link must not wear data-server-tab');
                $this->assertStringNotContainsString('data-server-tab ', $resetTag, $label.' reset link must not wear data-server-tab');
            }
        }
    }

    #[DataProvider('comparisonTabSurfaces')]
    public function test_evaluation_context_bar_and_rates_dialog_render_in_flush_and_card_modes(string $route, bool $flush): void
    {
        config(['ui.flush_layout.enabled' => $flush]);

        $html = $this->actingAs($this->purchasing)->get(route($route))->assertOk()->getContent();

        $this->assertMatchesRegularExpression('/data-ui-modal-open="#comparisonEvaluationRatesDialog"[^>]*aria-haspopup="dialog"/s', $html);
        $this->assertMatchesRegularExpression('/<dialog[^>]*id="comparisonEvaluationRatesDialog"[^>]*aria-labelledby="comparisonEvaluationRatesHeading"/s', $html);
        $this->assertStringContainsString('data-evaluation-unavailable-badge', $html);
        $this->assertStringNotContainsString('<details class="ui-comparison-context__rates"', $html);

        if ($flush) {
            $this->assertMatchesRegularExpression('/<div class="ui-workbench360__context">\s*<div class="ui-comparison-context-bar"[^>]*data-evaluation-header/s', $html);
        }
    }

    private function prWithOffers(string $number, string $material): PurchaseRequisition
    {
        $pr = $this->pr($number, ['submitted', 'accepted'], $material);
        $item = $pr->items()->first();
        foreach ($pr->quotations as $idx => $quotation) {
            $quotation->items()->create([
                'pr_item_id' => $item->id,
                'is_available' => true,
                'price_per_kg' => 10 + $idx,
                'amount' => 100 + ($idx * 10),
            ]);
        }

        return $pr;
    }

    /** @param list<string> $statuses one quotation per status, each from a different supplier */
    private function pr(string $number, array $statuses, string $material): PurchaseRequisition
    {
        $pr = PurchaseRequisition::create(['period_id' => $this->period->id, 'created_by' => $this->purchasing->id, 'pr_number' => $number, 'status' => 'bidding']);
        $pr->items()->create(['material_name' => $material, 'shape' => 'Flat', 'quantity' => 2, 'length' => 200, 'weight_needed' => 5, 'thickness' => 10]);
        foreach ($statuses as $status) {
            $supplier = User::factory()->create(['role' => 'supplier']);
            Quotation::create(['pr_id' => $pr->id, 'supplier_id' => $supplier->id, 'currency' => 'USD', 'status' => $status, 'exchange_rate_id' => $this->rate->id]);
        }

        return $pr;
    }

    private function po(User $supplier, string $material, string $shape): void
    {
        $this->sequence++;
        $pr = PurchaseRequisition::create(['period_id' => $this->period->id, 'created_by' => $this->purchasing->id, 'pr_number' => 'REQ/HM/'.$this->sequence, 'status' => 'completed']);
        $quotation = Quotation::create(['pr_id' => $pr->id, 'supplier_id' => $supplier->id, 'exchange_rate_id' => $this->rate->id, 'currency' => 'USD', 'status' => 'accepted', 'submitted_at' => '2026-03-01 09:00:00']);
        $po = PurchaseOrder::create(['supplier_id' => $supplier->id, 'currency' => 'USD', 'exchange_rate_id' => $this->rate->id, 'po_number' => 'PO/HM/'.$this->sequence, 'status' => 'completed', 'created_by' => $this->purchasing->id]);
        $po->quotations()->attach($quotation->id);
        $dimension = match ($shape) {
            'Flat' => ['thickness' => 10],
            'Round' => ['d_outer' => 50],
            default => ['d_outer' => 60, 'd_inner' => 30],
        };
        $item = $pr->items()->create(['material_name' => $material, 'shape' => $shape, 'quantity' => 2, 'length' => 200, 'weight_needed' => 5, ...$dimension]);
        $quotation->items()->create(['pr_item_id' => $item->id, 'is_available' => true, 'price_per_kg' => 10, 'amount' => 100]);
    }
}
