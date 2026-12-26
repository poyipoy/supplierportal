<?php

namespace Tests\Unit\Scorecard;

use App\Data\Scorecard\ScorecardPeriod;
use App\Services\Scorecard\ScorecardMath;
use Carbon\CarbonImmutable;
use Tests\TestCase;

class ScorecardMathTest extends TestCase
{
    public function test_quality_continuous_thresholds_have_no_gaps(): void
    {
        $this->assertSame(100, ScorecardMath::qualityScore('0'));
        $this->assertSame(100, ScorecardMath::qualityScore('5'));
        $this->assertSame(100, ScorecardMath::qualityScore('5.000000000000'));
        $this->assertSame(80, ScorecardMath::qualityScore('5.000000000001'));
        $this->assertSame(80, ScorecardMath::qualityScore('6.666666666667'));
        $this->assertSame(80, ScorecardMath::qualityScore('10'));
        $this->assertSame(60, ScorecardMath::qualityScore('10.000000000001'));
        $this->assertSame(60, ScorecardMath::qualityScore('15'));
        $this->assertSame(40, ScorecardMath::qualityScore('15.000000000001'));
        $this->assertSame(40, ScorecardMath::qualityScore('100'));
    }

    public function test_quantity_continuous_thresholds_have_no_gaps(): void
    {
        $this->assertSame(100, ScorecardMath::quantityScore('105'));
        $this->assertSame(100, ScorecardMath::quantityScore('100'));
        $this->assertSame(80, ScorecardMath::quantityScore('99.999999999999'));
        $this->assertSame(80, ScorecardMath::quantityScore('97.5'));
        $this->assertSame(60, ScorecardMath::quantityScore('97.499999999999'));
        $this->assertSame(60, ScorecardMath::quantityScore('95'));
        $this->assertSame(40, ScorecardMath::quantityScore('94.999999999999'));
        $this->assertSame(40, ScorecardMath::quantityScore('93.333333333333'));
    }

    public function test_price_delta_continuous_thresholds_have_no_gaps(): void
    {
        $this->assertSame(100, ScorecardMath::priceItemScore('-12.5'));
        $this->assertSame(100, ScorecardMath::priceItemScore('0'));
        $this->assertSame(80, ScorecardMath::priceItemScore('0.000000000001'));
        $this->assertSame(80, ScorecardMath::priceItemScore('1.226993865031'));
        $this->assertSame(80, ScorecardMath::priceItemScore('2.5'));
        $this->assertSame(60, ScorecardMath::priceItemScore('2.500000000001'));
        $this->assertSame(60, ScorecardMath::priceItemScore('3.030303030303'));
        $this->assertSame(60, ScorecardMath::priceItemScore('5'));
        $this->assertSame(40, ScorecardMath::priceItemScore('5.000000000001'));
    }

    public function test_delivery_continuous_thresholds_have_no_gaps(): void
    {
        $this->assertSame(100, ScorecardMath::deliveryScore('0'));
        $this->assertSame(100, ScorecardMath::deliveryScore('100'));
        $this->assertSame(80, ScorecardMath::deliveryScore('100.000000000001'));
        $this->assertSame(80, ScorecardMath::deliveryScore('130'));
        $this->assertSame(60, ScorecardMath::deliveryScore('130.000000000001'));
        $this->assertSame(60, ScorecardMath::deliveryScore('160'));
        $this->assertSame(40, ScorecardMath::deliveryScore('160.000000000001'));
    }

    public function test_after_sales_sub_variable_thresholds(): void
    {
        // Ketersediaan (max 70)
        $this->assertSame(70, ScorecardMath::afterSalesAvailabilityScore('100'));
        $this->assertSame(70, ScorecardMath::afterSalesAvailabilityScore('90'));
        $this->assertSame(60, ScorecardMath::afterSalesAvailabilityScore('89.999999999999'));
        $this->assertSame(60, ScorecardMath::afterSalesAvailabilityScore('70'));
        $this->assertSame(50, ScorecardMath::afterSalesAvailabilityScore('69.999999999999'));
        $this->assertSame(50, ScorecardMath::afterSalesAvailabilityScore('50'));
        $this->assertSame(40, ScorecardMath::afterSalesAvailabilityScore('49.999999999999'));

        // Respon Quotation (max 20)
        $this->assertSame(20, ScorecardMath::afterSalesQuotationResponseScore('0'));
        $this->assertSame(20, ScorecardMath::afterSalesQuotationResponseScore('7'));
        $this->assertSame(15, ScorecardMath::afterSalesQuotationResponseScore('7.000000000001'));
        $this->assertSame(15, ScorecardMath::afterSalesQuotationResponseScore('14'));
        $this->assertSame(10, ScorecardMath::afterSalesQuotationResponseScore('14.000000000001'));
        $this->assertSame(10, ScorecardMath::afterSalesQuotationResponseScore('21'));
        $this->assertSame(5, ScorecardMath::afterSalesQuotationResponseScore('21.000000000001'));

        // Kelengkapan Dokumen (max 10)
        $this->assertSame(10, ScorecardMath::afterSalesDocCompletenessScore(5));
        $this->assertSame(7, ScorecardMath::afterSalesDocCompletenessScore(4));
        $this->assertSame(5, ScorecardMath::afterSalesDocCompletenessScore(3));
        $this->assertSame(3, ScorecardMath::afterSalesDocCompletenessScore(2));
        $this->assertSame(3, ScorecardMath::afterSalesDocCompletenessScore(1));
        $this->assertSame(0, ScorecardMath::afterSalesDocCompletenessScore(0));
    }

    public function test_half_up_rounding_grading_and_proportional_normalization_match_pdf_v2_spec(): void
    {
        // Exact PDF v2 rounding cases
        $this->assertSame('14.33', ScorecardMath::roundDisplay('14.325000000000'));
        $this->assertSame('87.58', ScorecardMath::roundDisplay('87.575000000000'));
        $this->assertSame('92.08', ScorecardMath::roundDisplay('92.075000000000'));

        // Grade determined from 2-decimal rounded display score
        $this->assertSame('80.00', ScorecardMath::roundDisplay('79.995000000000'));
        $this->assertSame('A', ScorecardMath::gradeFromDisplayScore('80.00', true));
        $this->assertSame('B', ScorecardMath::gradeFromDisplayScore(ScorecardMath::roundDisplay('79.994999999999'), true));
        $this->assertSame('B', ScorecardMath::gradeFromDisplayScore(ScorecardMath::roundDisplay('49.995000000000'), true));
        $this->assertSame('C', ScorecardMath::gradeFromDisplayScore(ScorecardMath::roundDisplay('49.994999999999'), true));
        $this->assertSame('N/A', ScorecardMath::gradeFromDisplayScore('5.00', false));
        $this->assertSame('N/A', ScorecardMath::gradeFromDisplayScore(null, true));

        // Proportional normalization PDF v2 golden example: 70.825 / 75 * 100 = 94.433333... -> 94.43 (Grade A)
        $normalized = ScorecardMath::normalizeTotalExact('70.825000000000', 75);
        $this->assertNotNull($normalized);
        $this->assertSame('94.43', ScorecardMath::roundDisplay($normalized));
        $this->assertSame('A', ScorecardMath::gradeFromDisplayScore(ScorecardMath::roundDisplay($normalized), true));
    }

    public function test_rolling_period_uses_sub_months_no_overflow_and_wib_calendar_days(): void
    {
        // May 31 - 3 months = Feb 28 (non-leap) and Feb 29 (leap)
        $nonLeap = ScorecardPeriod::rolling(3, CarbonImmutable::parse('2026-05-31 12:00:00', 'Asia/Jakarta'));
        $this->assertSame('2026-02-28', $nonLeap->startDateWib->toDateString());
        $this->assertSame('2026-05-31', $nonLeap->endDateWib->toDateString());

        $leap = ScorecardPeriod::rolling(3, CarbonImmutable::parse('2024-05-31 12:00:00', 'Asia/Jakarta'));
        $this->assertSame('2024-02-29', $leap->startDateWib->toDateString());
        $this->assertSame('2024-05-31', $leap->endDateWib->toDateString());

        // Invalid month falls back to default 12 months
        $fallback = ScorecardPeriod::fromInput(99, CarbonImmutable::parse('2026-12-24 09:00:00', 'Asia/Jakarta'));
        $this->assertSame(12, $fallback->months);
        $this->assertSame('2025-12-24', $fallback->startDateWib->toDateString());
        $this->assertSame('2026-12-24', $fallback->endDateWib->toDateString());

        // Calendar day diff in WIB across UTC midnight boundary:
        // 2026-01-01 18:00 UTC = 2026-01-02 01:00 WIB
        // 2026-01-02 16:00 UTC = 2026-01-02 23:00 WIB -> same WIB calendar date => 0 days
        $startUtc = CarbonImmutable::parse('2026-01-01 18:00:00', 'UTC');
        $endUtc = CarbonImmutable::parse('2026-01-02 16:00:00', 'UTC');
        $this->assertSame(0, ScorecardMath::calendarDaysWib($startUtc, $endUtc));

        // 2026-01-02 17:00 UTC = 2026-01-03 00:00 WIB -> 1 WIB calendar day later
        $nextDayUtc = CarbonImmutable::parse('2026-01-02 17:00:00', 'UTC');
        $this->assertSame(1, ScorecardMath::calendarDaysWib($startUtc, $nextDayUtc));

        // Inverted timestamps (end WIB calendar date before start WIB calendar date) must return null for strict evaluators.
        $this->assertNull(ScorecardMath::calendarDaysWibNullable($nextDayUtc, $startUtc));
        $this->assertSame(0, ScorecardMath::calendarDaysWibNullable($startUtc, $endUtc));

        // Exclusion reasons must always format to localized human-readable copy (never raw machine keys).
        $formatted = ScorecardMath::formatExclusionReason('missing_sub_variables:availability,document_completeness');
        $this->assertStringNotContainsString('missing_sub_variables:', $formatted);
        $this->assertStringContainsString(__('scorecard.detail.sub_variable_names.availability'), $formatted);
        $this->assertStringContainsString(__('scorecard.detail.sub_variable_names.document_completeness'), $formatted);
        $this->assertSame(
            __('scorecard.detail.exclusion_reasons.invalid_timestamp_order'),
            ScorecardMath::formatExclusionReason('invalid_timestamp_order'),
        );
    }
}
