<?php

namespace App\Services\Analytics;

use App\Models\LocalInvoice;
use App\Support\Analytics\AnalyticsCacheVersion;
use App\Support\Analytics\AnalyticsMath;
use App\Support\Analytics\ChartPayload;
use App\Support\BusinessTime;
use App\Support\Money;

class FinanceAnalyticsService
{
    private const FORECAST_MONTHS = 6;

    private const LEAD_TIME_LOOKBACK_DAYS = 90;

    /**
     * C10: Finance Dashboard DPP + Verified PPN Tonal Stacked Forecast (6 rolling WIB months)
     * and Cashier->RTP / RTP->Paid Lead-Time Spread Whisker (last 90 WIB days).
     * Strictly Finance & Admin internal audience only.
     *
     * @return array<string,mixed>
     */
    public function dashboardOps(): array
    {
        return AnalyticsCacheVersion::remember(
            'finance',
            ['kind' => 'dashboard_ops', 'today' => BusinessTime::today()->toDateString()],
            (int) config('analytics.cache.ttl_internal_seconds', 180),
            fn (): array => $this->buildDashboardOps(),
        );
    }

    /**
     * @return array<string,mixed>
     */
    private function buildDashboardOps(): array
    {
        $todayWib = BusinessTime::today();
        $firstMonth = $todayWib->startOfMonth()->subMonthsNoOverflow(self::FORECAST_MONTHS - 1);
        $endWindow = $todayWib->endOfMonth()->endOfDay();

        $storageStart = BusinessTime::toStorage($firstMonth);
        $storageEnd = BusinessTime::toStorage($endWindow);

        $buckets = [];
        for ($i = 0; $i < self::FORECAST_MONTHS; $i++) {
            $m = $firstMonth->addMonthsNoOverflow($i);
            $key = $m->format('Y-m');
            $buckets[$key] = [
                'month' => $key,
                'label' => $m->translatedFormat('M Y'),
                'dpp_exact' => Money::zero(),
                'ppn_exact' => Money::zero(),
                'invoice_count' => 0,
            ];
        }

        $invoices = LocalInvoice::query()
            ->with('currentVerification')
            ->where(function ($q) use ($storageStart, $storageEnd): void {
                $q->whereBetween('ready_to_pay_at', [$storageStart, $storageEnd])
                    ->orWhere(function ($sub) use ($storageStart, $storageEnd): void {
                        $sub->whereNull('ready_to_pay_at')
                            ->whereBetween('approved_at', [$storageStart, $storageEnd]);
                    });
            })
            ->whereNotIn('status', [LocalInvoice::STATUS_REJECTED, LocalInvoice::STATUS_CANCELLED])
            ->get(['id', 'status', 'invoice_amount', 'tax_amount', 'cashier_received_at', 'ready_to_pay_at', 'approved_at', 'paid_at', 'completed_at']);

        $lookbackCutoff = $todayWib->subDays(self::LEAD_TIME_LOOKBACK_DAYS);
        $cashierToRtpDays = [];
        $rtpToPaidDays = [];

        foreach ($invoices as $inv) {
            $eventAt = $inv->ready_to_pay_at ?? $inv->approved_at;
            if ($eventAt === null) {
                continue;
            }
            $eventWib = BusinessTime::toBusiness($eventAt);
            $ym = $eventWib->format('Y-m');

            if (isset($buckets[$ym])) {
                $dpp = (string) ($inv->invoice_amount ?? Money::ZERO);
                $verifiedPpn = $inv->currentVerification?->verified_ppn;
                $ppn = $verifiedPpn !== null ? (string) $verifiedPpn : (string) ($inv->tax_amount ?? Money::ZERO);

                $buckets[$ym]['dpp_exact'] = Money::add($buckets[$ym]['dpp_exact'], $dpp);
                $buckets[$ym]['ppn_exact'] = Money::add($buckets[$ym]['ppn_exact'], $ppn);
                $buckets[$ym]['invoice_count']++;
            }

            if ($eventWib->greaterThanOrEqualTo($lookbackCutoff)) {
                if ($inv->cashier_received_at !== null) {
                    $cashierWib = BusinessTime::toBusiness($inv->cashier_received_at);
                    $days = round($cashierWib->diffInSeconds($eventWib, false) / 86400, 1);
                    if ($days >= 0) {
                        $cashierToRtpDays[] = $days;
                    }
                }
                $paidAt = $inv->paid_at ?? $inv->completed_at;
                if ($paidAt !== null) {
                    $paidWib = BusinessTime::toBusiness($paidAt);
                    $days = round($eventWib->diffInSeconds($paidWib, false) / 86400, 1);
                    if ($days >= 0) {
                        $rtpToPaidDays[] = $days;
                    }
                }
            }
        }

        $monthlyStack = array_values(array_map(static function (array $b): array {
            $totalExact = Money::add($b['dpp_exact'], $b['ppn_exact']);

            return [
                'month' => $b['month'],
                'label' => $b['label'],
                'dpp_amount' => round((float) $b['dpp_exact'], 2),
                'ppn_amount' => round((float) $b['ppn_exact'], 2),
                'total_amount' => round((float) $totalExact, 2),
                'invoice_count' => $b['invoice_count'],
            ];
        }, $buckets));

        $minWhisker = (int) config('analytics.scorecard.min_whisker_sample', 5);
        $formatSpread = static function (string $key, string $label, array $values) use ($minWhisker): array {
            $pct = AnalyticsMath::percentiles($values);
            if ($pct === null) {
                return [
                    'key' => $key,
                    'label' => $label,
                    'sample_n' => 0,
                    'mode' => 'empty',
                    'p10' => null,
                    'p25' => null,
                    'p50' => null,
                    'p75' => null,
                    'p90' => null,
                    'raw_days' => null,
                ];
            }
            $mode = $pct['sample_n'] >= $minWhisker ? 'whisker' : 'dots';

            return [
                'key' => $key,
                'label' => $label,
                'sample_n' => $pct['sample_n'],
                'mode' => $mode,
                'p10' => $mode === 'whisker' ? $pct['p10'] : null,
                'p25' => $mode === 'whisker' ? $pct['p25'] : null,
                'p50' => $pct['p50'],
                'p75' => $mode === 'whisker' ? $pct['p75'] : null,
                'p90' => $mode === 'whisker' ? $pct['p90'] : null,
                'raw_days' => $mode === 'dots' ? array_values($values) : null,
            ];
        };

        $leadTimes = [
            $formatSpread('cashier_to_rtp', __('charts.operations.stage_cashier_rtp'), $cashierToRtpDays),
            $formatSpread('rtp_to_paid', __('charts.operations.stage_rtp_paid'), $rtpToPaidDays),
        ];

        return ChartPayload::make(
            chartId: 'finance-dashboard-ops',
            title: __('charts.operations.finance_dpp_ppn_title'),
            meta: [
                'formula_version' => 'finance-ops-v1.0',
                'currency' => 'IDR',
                'direction' => [
                    'lead_time' => 'lower_is_better',
                ],
                'window' => [
                    'start_date' => $firstMonth->toDateString(),
                    'end_date' => $todayWib->toDateString(),
                    'lead_time_days' => self::LEAD_TIME_LOOKBACK_DAYS,
                ],
                'scope' => [
                    'invoice_count' => $invoices->count(),
                    'min_whisker_sample' => $minWhisker,
                ],
            ],
            data: [
                'monthly_dpp_ppn' => $monthlyStack,
                'verification_lead_time' => $leadTimes,
            ],
        );
    }
}
