<?php

namespace Tests\Feature;

use App\Models\Period;
use App\Models\PrItem;
use App\Models\PurchaseOrder;
use App\Models\PurchaseRequisition;
use App\Models\QcInspection;
use App\Models\QcItem;
use App\Models\User;
use App\Support\Analytics\AnalyticsCacheVersion;
use App\Support\StatusHelper;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Chart text alternatives (docs/audits/CHART-A11Y-BASELINE-20261102.md): every dashboard chart is a
 * <figure> with a named canvas, a summary/hint description, and an accessible data table.
 */
class ChartAccessibilityTest extends TestCase
{
    use RefreshDatabase;

    public function test_qc_analytics_covers_six_continuous_business_months_and_counts_by_business_month(): void
    {
        $this->travelTo('2026-10-15 03:00:00');
        AnalyticsCacheVersion::bump('qc');
        $qc = User::factory()->create(['role' => 'qc', 'is_active' => true, 'account_status' => 'ACTIVE']);
        $po = $this->purchaseOrder();
        $prItem = $this->prItem($qc);

        // 2026-08-31 18:00 UTC is 2026-09-01 01:00 in Asia/Jakarta: a September inspection.
        $sepInspection = QcInspection::create(['po_id' => $po->id, 'inspected_by' => $qc->id, 'status' => 'ng', 'inspected_at' => '2026-08-31 18:00:00']);
        QcItem::create(['inspection_id' => $sepInspection->id, 'pr_item_id' => $prItem->id, 'good_qty' => 8, 'ng_qty' => 2, 'status' => 'ng']);

        $octInspection = QcInspection::create(['po_id' => $po->id, 'inspected_by' => $qc->id, 'status' => 'ok', 'inspected_at' => '2026-10-01 05:00:00']);
        QcItem::create(['inspection_id' => $octInspection->id, 'pr_item_id' => $prItem->id, 'good_qty' => 10, 'ng_qty' => 0, 'status' => 'ok']);

        $response = $this->actingAs($qc)->getJson(route('qc.analytics.defect-overview'))->assertOk();
        $monthly = $response->json('data.monthly_defect');

        $this->assertSame(['May 2026', 'Jun 2026', 'Jul 2026', 'Aug 2026', 'Sep 2026', 'Oct 2026'], array_column($monthly, 'label'));
        $this->assertSame([0, 0, 0, 0, 2, 0], array_column($monthly, 'ng_qty'), 'empty months are 0, never skipped; the UTC-August inspection is September in WIB');
        $this->assertSame([0, 0, 0, 0, 8, 10], array_column($monthly, 'good_qty'));
    }

    public function test_qc_dashboard_mounts_aa_charts_and_retires_legacy_trend_chart(): void
    {
        $this->travelTo('2026-10-15 03:00:00');
        $qc = User::factory()->create(['role' => 'qc', 'is_active' => true, 'account_status' => 'ACTIVE']);
        $po = $this->purchaseOrder();
        foreach (['ok', 'ok', 'ok', 'ng'] as $status) {
            QcInspection::create(['po_id' => $po->id, 'inspected_by' => $qc->id, 'status' => $status, 'inspected_at' => '2026-10-02 03:00:00']);
        }

        $html = $this->actingAs($qc)->get(route('qc.dashboard'))->assertOk()->getContent();

        $this->assertStringNotContainsString('id="qualityChart"', $html, 'two values are a stat, not a two-slice donut');
        $this->assertStringNotContainsString('id="trendChart"', $html, 'legacy trendChart has been retired');
        $this->assertStringContainsString('75%', $html, 'pass rate is written as text');
        $this->assertStringContainsString('3 of 4 inspections passed QC.', $html);
        $this->assertChartFrame($html, 'qcDefectRateChart');
        $this->assertChartFrame($html, 'qcTopNgSuppliersChart');
        $this->assertChartFrame($html, 'qcDefectTypesChart');
        $this->assertStringContainsString('Show data as a table', $html);
        $this->assertSame(1, substr_count($html, 'data-adasi-chart-i18n'), 'chart copy is delivered once per page');
    }

    public function test_qc_dashboard_without_inspections_shows_an_empty_state_instead_of_zero_charts(): void
    {
        $qc = User::factory()->create(['role' => 'qc', 'is_active' => true, 'account_status' => 'ACTIVE']);

        $html = $this->actingAs($qc)->get(route('qc.dashboard'))->assertOk()->getContent();

        $this->assertStringNotContainsString('id="trendChart"', $html);
        $this->assertStringNotContainsString('id="qcDefectRateChart"', $html);
        $this->assertStringContainsString(__('dashboard.infor.qc.empty_analytics'), $html);
    }

    public function test_purchasing_dashboard_mounts_aa_charts_retires_legacy_charts_and_keeps_po_statuses_apart(): void
    {
        $this->travelTo('2026-10-15 03:00:00');
        AnalyticsCacheVersion::bump('purchasing');
        $purchasing = User::factory()->create(['role' => 'purchasing', 'is_active' => true, 'account_status' => 'ACTIVE']);
        $period = Period::create(['name' => 'Oct 2026', 'month' => 10, 'year' => 2026, 'status' => 'open', 'created_by' => $purchasing->id]);
        $pr = PurchaseRequisition::create(['period_id' => $period->id, 'created_by' => $purchasing->id, 'pr_number' => 'PR/10/2026/001', 'status' => 'submitted']);
        DB::table('purchase_requisitions')->where('id', $pr->id)->update(['created_at' => '2026-10-02 03:00:00']);

        $this->purchaseOrder('overdue', 'PO/10/2026/001');
        $this->purchaseOrder('claim_needed', 'PO/10/2026/002');
        $this->purchaseOrder('claim_needed', 'PO/10/2026/003');

        $html = $this->actingAs($purchasing)->get(route('purchasing.dashboard'))->assertOk()->getContent();

        $this->assertStringNotContainsString('id="prChart"', $html, 'legacy prChart has been retired');
        $this->assertStringNotContainsString('id="poStatusChart"', $html, 'legacy poStatusChart has been retired');
        $this->assertStringNotContainsString('id="poDonut"', $html);
        $this->assertChartFrame($html, 'purchasingPrInflowChart');
        $this->assertChartFrame($html, 'purchasingPoWorkloadChart');

        $ops = $this->actingAs($purchasing)->getJson(route('purchasing.analytics.dashboard-ops'))->assertOk();
        $workload = collect($ops->json('data.po_workload'))->keyBy('status');
        $this->assertSame(StatusHelper::poLabel('claim_needed'), $workload['claim_needed']['label']);
        $this->assertSame(2, $workload['claim_needed']['count']);
        $this->assertSame(66.7, $workload['claim_needed']['share_pct']);
        $this->assertSame(StatusHelper::poLabel('overdue'), $workload['overdue']['label']);
        $this->assertSame(1, $workload['overdue']['count']);
        $this->assertSame(33.3, $workload['overdue']['share_pct']);
    }

    public function test_finance_forecast_chart_is_described_and_points_to_the_period_table(): void
    {
        $finance = User::factory()->create(['role' => 'finance', 'is_active' => true, 'account_status' => 'ACTIVE']);

        $html = $this->actingAs($finance)->get(route('finance.dashboard'))->assertOk()->getContent();

        $this->assertChartFrame($html, 'paymentForecastChart');
        $this->assertChartFrame($html, 'financeDppPpnChart');
        $this->assertChartFrame($html, 'financeVerificationLeadtimeChart');
        $this->assertStringNotContainsString('#0D9488', $html, 'series colors come from tokens');
    }

    public function test_chart_table_slot_renders_infor_modal_dialog_with_single_toolbar_trigger_and_hides_formula_slug(): void
    {
        $html = (string) $this->blade(<<<'BLADE'
            <x-ui.chart
                id="sampleAnalyticsChart"
                label="Sample Analytics"
                title="Sample Analytics"
                subtitle="Clean business subtitle"
                formula-version="sample-v2.0"
                :show-toolbar="true"
                :show-csv-export="true"
            >
                <x-slot:scope>6M</x-slot:scope>
                <x-slot:table>
                    <table class="ui-table tw:w-full tw:m-0">
                        <thead><tr><th scope="col">Period</th><th scope="col">Value</th></tr></thead>
                        <tbody data-adasi-chart-table-body></tbody>
                    </table>
                </x-slot:table>
            </x-ui.chart>
        BLADE);

        $this->assertStringContainsString('data-chart-formula-version="sample-v2.0"', $html);
        $this->assertMatchesRegularExpression('/<p class="ui-chart-aa__subtitle">\s*Clean business subtitle\s*<\/p>/', $html);
        $this->assertDoesNotMatchRegularExpression('/<p class="ui-chart-aa__subtitle">[^<]*sample-v2\.0/s', $html);

        $this->assertSame(1, substr_count($html, 'data-chart-action="open-table"'), 'toolbar chart must render exactly one table trigger');
        $this->assertSame(1, substr_count($html, 'data-ui-modal-open="#sampleAnalyticsChart-table-dialog"'));
        $this->assertStringContainsString('aria-haspopup="dialog"', $html);
        $this->assertStringContainsString('aria-controls="sampleAnalyticsChart-table-dialog"', $html);
        $this->assertStringContainsString('id="sampleAnalyticsChart-table-dialog"', $html);
        $this->assertStringContainsString('class="ui-native-dialog ui-infor-dialog ui-infor-dialog--xl ui-chart-table-dialog"', $html);
        $this->assertStringContainsString('closedby="any"', $html);
        $this->assertStringContainsString('ui-infor-dialog__commands', $html);
        $this->assertStringContainsString('ui-infor-dialog__statusbar', $html);
        $this->assertStringContainsString('data-chart-action="copy-table"', $html);
        $this->assertStringContainsString('data-chart-action="print-table"', $html);
        $this->assertStringContainsString('data-chart-table-count', $html);
        $this->assertStringContainsString('data-chart-table-scope', $html);
        $this->assertStringNotContainsString('data-adasi-chart-table-disclosure', $html);
        $this->assertStringNotContainsString('<details', $html);
        $this->assertStringNotContainsString('modal-footer', $html);
        $this->assertStringNotContainsString('ui-chart__table', $html);
    }

    public function test_non_toolbar_chart_with_table_slot_renders_bottom_modal_trigger_button(): void
    {
        $html = (string) $this->blade(<<<'BLADE'
            <x-ui.chart
                id="plainTableChart"
                label="Monthly Summary"
            >
                <x-slot:table>
                    <table class="ui-table tw:w-full tw:m-0">
                        <thead><tr><th scope="col">Month</th><th scope="col">Total</th></tr></thead>
                        <tbody data-adasi-chart-table-body><tr><th scope="row">Oct</th><td>12</td></tr></tbody>
                    </table>
                </x-slot:table>
            </x-ui.chart>
        BLADE);

        $this->assertStringContainsString('data-adasi-analytics-chart', $html, 'non-analytical chart with table slot still boots toolbar runtime');
        $this->assertSame(1, substr_count($html, 'data-chart-action="open-table"'));
        $this->assertStringContainsString('data-ui-modal-open="#plainTableChart-table-dialog"', $html);
        $this->assertStringContainsString('id="plainTableChart-table-dialog"', $html);
        $this->assertStringNotContainsString('data-adasi-chart-table-disclosure', $html);
        $this->assertStringNotContainsString('<details', $html);
    }

    public function test_finance_dashboard_payment_forecast_uses_infor_table_modal_and_hides_formula_version_chip(): void
    {
        $finance = User::factory()->create(['role' => 'finance', 'is_active' => true, 'account_status' => 'ACTIVE']);

        foreach ([true, false] as $flushEnabled) {
            config(['ui.flush_layout.enabled' => $flushEnabled]);
            $surface = $flushEnabled ? 'flush' : 'card';

            $html = $this->actingAs($finance)->get(route('finance.dashboard'))->assertOk()->getContent();

            $this->assertStringContainsString('data-surface="'.$surface.'"', $html);
            $this->assertStringContainsString('data-chart-formula-version="finance-forecast-v1.0"', $html);
            $this->assertStringNotContainsString('>finance-forecast-v1.0<', $html, "visible formula slug chip must be hidden on {$surface}");
            $this->assertStringContainsString('>IDR<', $html, "currency chip stays visible on {$surface}");
            $this->assertStringContainsString('data-ui-modal-open="#paymentForecastChart-table-dialog"', $html);
            $this->assertStringContainsString('id="paymentForecastChart-table-dialog"', $html);
            $this->assertStringContainsString('class="ui-native-dialog ui-infor-dialog ui-infor-dialog--xl ui-chart-table-dialog"', $html);
            $this->assertStringContainsString('x-on:click="exportTableCsv"', $html);
            $this->assertStringContainsString('x-on:click="copyTable"', $html);
            $this->assertStringContainsString('x-on:click="printTable"', $html);
            $this->assertStringNotContainsString('ui-chart-aa__details', $html);
            $this->assertStringNotContainsString('data-adasi-chart-table-disclosure', $html);
            $this->assertStringContainsString('id="financeDppPpnChart-table-dialog"', $html);
            $this->assertStringContainsString('id="financeVerificationLeadtimeChart-table-dialog"', $html);
            $this->assertDoesNotMatchRegularExpression('/<p class="ui-chart-aa__subtitle">[^<]*finance-ops-v1\.0/s', $html);
        }
    }

    public function test_scorecard_and_qc_dashboards_convert_table_charts_while_preserving_heatmap_exclusion(): void
    {
        $this->travelTo('2026-10-15 03:00:00');
        $purchasing = User::factory()->create(['role' => 'purchasing', 'is_active' => true, 'account_status' => 'ACTIVE']);
        $scorecardHtml = $this->actingAs($purchasing)
            ->get(route('purchasing.supplier-scorecards.index', ['period' => 12]))
            ->assertOk()
            ->getContent();

        foreach ([
            'scorecardRankedChart',
            'scorecardDeliveryChart',
            'scorecardHeadToHeadChart',
        ] as $chartId) {
            $this->assertStringContainsString('id="'.$chartId.'-table-dialog"', $scorecardHtml);
            $this->assertSame(1, substr_count($scorecardHtml, 'data-ui-modal-open="#'.$chartId.'-table-dialog"'));
        }
        $this->assertStringNotContainsString('scorecardParetoChart', $scorecardHtml);
        $this->assertStringNotContainsString('scorecardWhiskerChart', $scorecardHtml);
        $this->assertStringNotContainsString('scorecardHeatmapMatrix-table-dialog', $scorecardHtml, 'heatmap matrix is excluded from table modal');
        $this->assertStringContainsString('id="scorecardHeatmapMatrix" data-adasi-chart-custom', $scorecardHtml);
        $this->assertStringNotContainsString('data-adasi-chart-table-disclosure', $scorecardHtml);
        $this->assertDoesNotMatchRegularExpression('/<p class="ui-chart-aa__subtitle">[^<]*scorecard-v2\.0/s', $scorecardHtml);

        $qc = User::factory()->create(['role' => 'qc', 'is_active' => true, 'account_status' => 'ACTIVE']);
        $po = $this->purchaseOrder();
        QcInspection::create(['po_id' => $po->id, 'inspected_by' => $qc->id, 'status' => 'ok', 'inspected_at' => '2026-10-02 03:00:00']);

        $qcHtml = $this->actingAs($qc)->get(route('qc.dashboard'))->assertOk()->getContent();
        $this->assertStringContainsString('id="qcDefectRateChart-table-dialog"', $qcHtml);
        $this->assertStringContainsString('id="qcTopNgSuppliersChart-table-dialog"', $qcHtml);
        $this->assertStringContainsString('id="qcDefectTypesChart-table-dialog"', $qcHtml);
        $this->assertStringNotContainsString('data-adasi-chart-table-disclosure', $qcHtml);
        $this->assertDoesNotMatchRegularExpression('/<p class="ui-chart-aa__subtitle">[^<]*qc-defect-v1\.0/s', $qcHtml);
    }

    public function test_charts_translations_contain_zero_prose_semicolons_or_statistical_jargon(): void
    {
        $bannedPattern = '/Zero dual-axis|P10-P90|P25-P75|\bIQR\b|\(P50\)|\bmedian\b|Pareto frontier|Pareto optimal|\bquintile\b|\bkuintil\b|\(t-1\)|\bdiverging bar\b|unweighted radar|polygon overlaps|tonal stacked|\bhatched\b|\bberarsir\b|\bcohort\b|\bkohort\b|\bRFQ\b|\bn\s*[<>]=?|\(s\)/iu';

        foreach (['en', 'id'] as $locale) {
            $data = require base_path("lang/{$locale}/charts.php");
            $stack = [['', $data]];
            while ($stack !== []) {
                [$prefix, $node] = array_pop($stack);
                foreach ($node as $key => $value) {
                    $fullKey = $prefix === '' ? (string) $key : "{$prefix}.{$key}";
                    if (is_array($value)) {
                        $stack[] = [$fullKey, $value];

                        continue;
                    }
                    $text = (string) $value;
                    $this->assertStringNotContainsString(';', $text, "Prose semicolon forbidden in lang/{$locale}/charts.php [{$fullKey}]");
                    $this->assertDoesNotMatchRegularExpression($bannedPattern, $text, "Jargon or non-STE pattern found in lang/{$locale}/charts.php [{$fullKey}]: {$text}");
                    if ($locale === 'id') {
                        $this->assertDoesNotMatchRegularExpression('/\bbila\b|\bmenyaring\b|\bKlik\b|\bsupplier impor\b/u', $text, "Canonical ID glossary violation in lang/id/charts.php [{$fullKey}]: {$text}");
                    }
                }
            }
        }
    }

    private function assertChartFrame(string $html, string $id): void
    {
        $this->assertMatchesRegularExpression(
            '/<figure[^>]*data-adasi-chart[^>]*>.*?<canvas id="'.$id.'" role="img" tabindex="0" aria-label="[^"]+" aria-describedby="[^"]*'.$id.'-summary '.$id.'-hint"/s',
            $html,
            $id.' is a named, described, focusable canvas inside a figure',
        );
        $this->assertStringContainsString('id="'.$id.'-hint"', $html);
        $this->assertStringContainsString('data-adasi-chart-live', $html);
    }

    private function purchaseOrder(string $status = 'active', string $number = 'PO/10/2026/900'): PurchaseOrder
    {
        $supplier = User::factory()->create(['role' => 'supplier']);
        $purchasing = User::factory()->create(['role' => 'purchasing']);

        return PurchaseOrder::create(['supplier_id' => $supplier->id, 'created_by' => $purchasing->id, 'po_number' => $number, 'currency' => 'IDR', 'status' => $status]);
    }

    private function prItem(User $creator): PrItem
    {
        $period = Period::create(['name' => 'Oct 2026', 'month' => 10, 'year' => 2026, 'status' => 'open', 'created_by' => $creator->id]);
        $pr = PurchaseRequisition::create(['period_id' => $period->id, 'created_by' => $creator->id, 'pr_number' => 'PR/10/2026/900', 'status' => 'open']);

        return PrItem::create([
            'pr_id' => $pr->id,
            'material_name' => 'Steel A',
            'shape' => PrItem::SHAPE_ROUND,
            'quantity' => 10,
            'weight_needed' => 10.0,
        ]);
    }
}
