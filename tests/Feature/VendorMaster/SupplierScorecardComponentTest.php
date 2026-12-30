<?php

namespace Tests\Feature\VendorMaster;

use App\Data\Scorecard\ImportSupplierScorecardData;
use App\Data\Scorecard\KpiScoreResult;
use App\Data\Scorecard\ScorecardPeriod;
use Carbon\CarbonImmutable;
use Tests\TestCase;

class SupplierScorecardComponentTest extends TestCase
{
    public function test_v2_scorecard_component_renders_6_kpis_grade_accessibility_and_detail_link(): void
    {
        $period = ScorecardPeriod::rolling(12, CarbonImmutable::parse('2026-12-24 10:00:00', 'Asia/Jakarta'));
        $scorecard = new ImportSupplierScorecardData(
            supplierId: 101,
            supplierHash: 'abc123xy',
            supplierName: 'PT Steel Import',
            companyName: 'PT Steel Import Co.',
            email: 'import@example.test',
            period: $period,
            evaluatedPoCount: 4,
            kpis: [
                'quality' => KpiScoreResult::available('quality', 20, '90', 2),
                'quantity' => KpiScoreResult::available('quantity', 15, '100', 2),
                'price' => KpiScoreResult::available('price', 25, '85', 4),
                'delivery' => KpiScoreResult::available('delivery', 20, '95', 4),
                'after_sales' => KpiScoreResult::available('after_sales', 15, '95.5', 4),
                'legality' => KpiScoreResult::available('legality', 5, '90', 2),
            ],
            activeWeightSum: 100,
            isNormalized: false,
            rawWeightedSumExact: '92.075000000000',
            rawWeightedSumDisplay: '92.08',
            totalScoreExact: '92.075000000000',
            totalScoreDisplay: '92.08',
            grade: 'A',
            hasSufficientData: true,
            evaluatedAt: CarbonImmutable::parse('2026-12-24 10:00:00', 'Asia/Jakarta'),
        );

        $view = $this->blade('<x-ui.supplier-scorecard :scorecard="$scorecard" detail-url="/detail-url" period-base-url="/base" />', [
            'scorecard' => $scorecard,
        ]);

        $view->assertSee('data-supplier-scorecard="import"', false);
        $view->assertSee('data-scorecard-grade="A"', false);
        $view->assertSee('aria-labelledby="scorecard-title-import-101"', false);
        $view->assertSee('92.08');
        $view->assertSee('18.00');
        $view->assertSee('14.33');
        $view->assertSee('4.50');
        $view->assertSee('/detail-url', false);
        $view->assertSee('/base?period=3', false);
        $view->assertSee('/base?period=6', false);
        $view->assertSee('/base?period=12', false);
        $view->assertSee('<progress', false);
        $view->assertSee('aria-label="'.__('scorecard.kpis.quality').'"', false);
    }

    public function test_v2_scorecard_component_shows_normalization_notice_and_na_grade_states(): void
    {
        $period = ScorecardPeriod::rolling(12, CarbonImmutable::parse('2026-12-24 10:00:00', 'Asia/Jakarta'));
        $normalized = new ImportSupplierScorecardData(
            supplierId: 202,
            supplierHash: 'norm202x',
            supplierName: 'PT Normalized',
            companyName: 'PT Normalized',
            email: 'norm@example.test',
            period: $period,
            evaluatedPoCount: 2,
            kpis: [
                'quality' => KpiScoreResult::available('quality', 20, '90', 2),
                'quantity' => KpiScoreResult::available('quantity', 15, '100', 2),
                'price' => KpiScoreResult::unavailable('price', 25),
                'delivery' => KpiScoreResult::available('delivery', 20, '95', 2),
                'after_sales' => KpiScoreResult::available('after_sales', 15, '95.5', 2),
                'legality' => KpiScoreResult::available('legality', 5, '90', 2),
            ],
            activeWeightSum: 75,
            isNormalized: true,
            rawWeightedSumExact: '70.825000000000',
            rawWeightedSumDisplay: '70.83',
            totalScoreExact: '94.433333333333',
            totalScoreDisplay: '94.43',
            grade: 'A',
            hasSufficientData: true,
            evaluatedAt: CarbonImmutable::parse('2026-12-24 10:00:00', 'Asia/Jakarta'),
        );

        $viewNorm = $this->blade('<x-ui.supplier-scorecard :scorecard="$scorecard" />', ['scorecard' => $normalized]);
        $viewNorm->assertSee('94.43');
        $viewNorm->assertSee(__('scorecard.normalized_notice', ['active' => 75, 'raw' => '70.83']));

        $na = new ImportSupplierScorecardData(
            supplierId: 303,
            supplierHash: 'na303xxx',
            supplierName: 'PT New',
            companyName: 'PT New',
            email: 'new@example.test',
            period: $period,
            evaluatedPoCount: 0,
            kpis: [
                'quality' => KpiScoreResult::unavailable('quality', 20),
                'quantity' => KpiScoreResult::unavailable('quantity', 15),
                'price' => KpiScoreResult::unavailable('price', 25),
                'delivery' => KpiScoreResult::unavailable('delivery', 20),
                'after_sales' => KpiScoreResult::unavailable('after_sales', 15),
                'legality' => KpiScoreResult::available('legality', 5, '0', 0),
            ],
            activeWeightSum: 5,
            isNormalized: false,
            rawWeightedSumExact: null,
            rawWeightedSumDisplay: null,
            totalScoreExact: null,
            totalScoreDisplay: null,
            grade: 'N/A',
            hasSufficientData: false,
            evaluatedAt: CarbonImmutable::parse('2026-12-24 10:00:00', 'Asia/Jakarta'),
        );

        $viewNa = $this->blade('<x-ui.supplier-scorecard :scorecard="$scorecard" />', ['scorecard' => $na]);
        $viewNa->assertSee('data-scorecard-grade="N/A"', false);
        $viewNa->assertSee(__('scorecard.grade_na'));
    }

    public function test_v2_scorecard_compact_mode_renders_article_horizontal_kpi_rows_and_accessible_detail_label(): void
    {
        $period = ScorecardPeriod::rolling(12, CarbonImmutable::parse('2026-12-24 10:00:00', 'Asia/Jakarta'));
        $scorecard = new ImportSupplierScorecardData(
            supplierId: 404,
            supplierHash: 'cmp404xy',
            supplierName: 'PT Krakatau Steel Intl',
            companyName: 'PT Krakatau Steel Intl',
            email: 'supplier5@test.com',
            period: $period,
            evaluatedPoCount: 64,
            kpis: [
                'quality' => KpiScoreResult::available('quality', 20, '100', 57, 7),
                'quantity' => KpiScoreResult::available('quantity', 15, '100', 57, 7),
                'price' => KpiScoreResult::available('price', 25, '76.62', 65),
                'delivery' => KpiScoreResult::available('delivery', 20, '100', 64),
                'after_sales' => KpiScoreResult::unavailable('after_sales', 15),
                'legality' => KpiScoreResult::available('legality', 5, '0', 0),
            ],
            activeWeightSum: 85,
            isNormalized: true,
            rawWeightedSumExact: '74.155000000000',
            rawWeightedSumDisplay: '74.16',
            totalScoreExact: '87.241176470588',
            totalScoreDisplay: '87.24',
            grade: 'A',
            hasSufficientData: true,
            evaluatedAt: CarbonImmutable::parse('2026-12-24 10:00:00', 'Asia/Jakarta'),
        );

        $view = $this->blade(
            '<x-ui.supplier-scorecard :scorecard="$scorecard" :compact="true" heading-tag="h3" detail-url="/detail-404" />',
            ['scorecard' => $scorecard]
        );

        $view->assertSee('<article', false);
        $view->assertSee('ui-scorecard--compact', false);
        $view->assertSee('<h3 id="scorecard-title-import-404"', false);
        $view->assertSee('ui-scorecard__notice', false);
        $view->assertSee('ui-scorecard__kpi--row', false);
        $view->assertSee('ui-scorecard__kpi--unavailable', false);
        $view->assertSee('ui-scorecard__kpi-main', false);
        $view->assertSee('ui-scorecard__kpi-meta', false);
        $view->assertSee('ui-scorecard__kpi-bar', false);
        $view->assertSee('87.24');
        $view->assertSee('19.16');
        $view->assertSee(__('scorecard.kpi_excluded_note', ['count' => 7]));
        $view->assertSee('<span class="tw:sr-only">: PT Krakatau Steel Intl</span>', false);
        $view->assertDontSee('ui-scorecard__kpi-top', false);
    }
}
