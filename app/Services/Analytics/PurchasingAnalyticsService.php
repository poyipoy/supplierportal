<?php

namespace App\Services\Analytics;

use App\Models\PurchaseOrder;
use App\Models\PurchaseRequisition;
use App\Support\Analytics\AnalyticsCacheVersion;
use App\Support\Analytics\ChartPayload;
use App\Support\BusinessTime;
use App\Support\StatusHelper;
use Illuminate\Support\Facades\DB;

class PurchasingAnalyticsService
{
    private const WINDOW_MONTHS = 6;

    /**
     * Purchasing dashboard analytics:
     * 1) 6-month PR inflow & PO conversion rate (WIB calendar months)
     * 2) Active/historical PO workload ranked by status count
     * Strictly Purchasing internal scope.
     *
     * @return array<string, mixed>
     */
    public function dashboardOps(): array
    {
        return AnalyticsCacheVersion::remember(
            'purchasing',
            [
                'kind' => 'dashboard_ops',
                'today' => BusinessTime::today()->toDateString(),
                'locale' => app()->getLocale(),
            ],
            (int) config('analytics.cache.ttl_internal_seconds', 180),
            fn (): array => $this->buildDashboardOps(),
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function buildDashboardOps(): array
    {
        $todayWib = BusinessTime::today();
        $firstMonth = $todayWib->startOfMonth()->subMonthsNoOverflow(self::WINDOW_MONTHS - 1);
        $endWindow = $todayWib->endOfMonth()->endOfDay();

        $storageStart = BusinessTime::toStorage($firstMonth);
        $storageEnd = BusinessTime::toStorage($endWindow);

        $buckets = [];
        for ($i = 0; $i < self::WINDOW_MONTHS; $i++) {
            $monthCarbon = $firstMonth->addMonthsNoOverflow($i);
            $key = $monthCarbon->format('Y-m');
            $buckets[$key] = [
                'month' => $key,
                'label' => $monthCarbon->translatedFormat('M Y'),
                'pr_count' => 0,
                'converted_po_count' => 0,
                'conversion_rate_pct' => 0.0,
            ];
        }

        // Single query fetching 6M active/completed PR timestamps plus an EXISTS flag for linked active POs.
        $requisitions = PurchaseRequisition::query()
            ->whereBetween('created_at', [$storageStart, $storageEnd])
            ->whereNotIn('purchase_requisitions.status', [
                PurchaseRequisition::STATUS_CANCELLED,
                PurchaseRequisition::STATUS_REJECTED,
            ])
            ->select(['purchase_requisitions.id', 'purchase_requisitions.created_at'])
            ->selectSub(
                DB::table('quotations')
                    ->join('po_quotations', 'po_quotations.quotation_id', '=', 'quotations.id')
                    ->join('purchase_orders', 'purchase_orders.id', '=', 'po_quotations.po_id')
                    ->whereColumn('quotations.pr_id', 'purchase_requisitions.id')
                    ->whereNull('quotations.deleted_at')
                    ->whereNull('purchase_orders.deleted_at')
                    ->selectRaw('1')
                    ->limit(1),
                'has_po'
            )
            ->get();

        $prTotal = 0;
        $convertedTotal = 0;

        foreach ($requisitions as $pr) {
            if ($pr->created_at === null) {
                continue;
            }
            $ym = BusinessTime::toBusiness($pr->created_at)->format('Y-m');
            if (! isset($buckets[$ym])) {
                continue;
            }
            $buckets[$ym]['pr_count']++;
            $prTotal++;

            if ((int) ($pr->has_po ?? 0) === 1) {
                $buckets[$ym]['converted_po_count']++;
                $convertedTotal++;
            }
        }

        $prInflow = array_values(array_map(static function (array $row): array {
            $row['conversion_rate_pct'] = $row['pr_count'] > 0
                ? round(($row['converted_po_count'] / $row['pr_count']) * 100, 1)
                : 0.0;

            return $row;
        }, $buckets));

        $overallConversion = $prTotal > 0 ? round(($convertedTotal / $prTotal) * 100, 1) : 0.0;

        // Second query: grouped PO workload by status (excludes soft-deleted rows).
        $rawStatusCounts = PurchaseOrder::query()
            ->selectRaw('status, COUNT(*) AS total')
            ->groupBy('status')
            ->pluck('total', 'status')
            ->all();

        $poTotal = array_sum(array_map('intval', $rawStatusCounts));
        arsort($rawStatusCounts, SORT_NUMERIC);

        $poWorkload = [];
        foreach ($rawStatusCounts as $status => $count) {
            $intCount = (int) $count;
            if ($intCount <= 0) {
                continue;
            }
            $statusKey = (string) $status;
            $poWorkload[] = [
                'status' => $statusKey,
                'label' => StatusHelper::poLabel($statusKey),
                'count' => $intCount,
                'share_pct' => $poTotal > 0 ? round(($intCount / $poTotal) * 100, 1) : 0.0,
                'severity' => in_array($statusKey, ['overdue', 'claim_needed'], true) ? 'alert' : 'normal',
                'filter_url' => route('purchasing.purchase-orders.index', ['status' => $statusKey]),
            ];
        }

        return ChartPayload::make(
            chartId: 'purchasing-dashboard-ops',
            title: __('charts.operations.purchasing_pr_inflow_title'),
            meta: [
                'formula_version' => 'purchasing-ops-v1.0',
                'direction' => [
                    'conversion' => 'higher_is_better',
                ],
                'window' => [
                    'start_date' => $firstMonth->toDateString(),
                    'end_date' => $todayWib->toDateString(),
                ],
                'scope' => [
                    'pr_total' => $prTotal,
                    'converted_pr_total' => $convertedTotal,
                    'conversion_rate_pct' => $overallConversion,
                    'po_total' => $poTotal,
                ],
            ],
            data: [
                'pr_inflow' => $prInflow,
                'po_workload' => $poWorkload,
            ],
        );
    }
}
