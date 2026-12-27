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
