<?php

namespace App\Services\Analytics;

use App\Enums\QcDefectType;
use App\Support\Analytics\AnalyticsCacheVersion;
use App\Support\Analytics\ChartPayload;
use App\Support\BusinessTime;
use Illuminate\Support\Facades\DB;

class QcAnalyticsService
{
    private const TREND_MONTHS = 6;

    /**
     * C9b: Monthly QC Defect-Rate % (WIB buckets, 0-safe) + Top-10 NG Suppliers/Materials + NG pieces per defect type.
     * Strictly internal QC role only.
     *
     * @return array<string,mixed>
     */
    public function defectOverview(): array
    {
        return AnalyticsCacheVersion::remember(
            'qc',
            ['kind' => 'defect_overview', 'today' => BusinessTime::today()->toDateString()],
            (int) config('analytics.cache.ttl_internal_seconds', 180),
            fn (): array => $this->buildDefectOverview(),
        );
    }

    /**
     * @return array<string,mixed>
     */
    private function buildDefectOverview(): array
    {
        $first = BusinessTime::today()->startOfMonth()->subMonthsNoOverflow(self::TREND_MONTHS - 1);
        $starts = array_map(static fn (int $offset) => $first->addMonthsNoOverflow($offset), range(0, self::TREND_MONTHS));
        $bounds = array_map(BusinessTime::toStorage(...), $starts);

        // Single query for 6-month WIB item-level OK vs NG quantities.
        $monthCase = 'CASE '.implode(' ', array_map(
            static fn (int $idx): string => "WHEN qi_hdr.inspected_at < ? THEN {$idx}",
            range(0, self::TREND_MONTHS - 1),
        )).' END';

        $monthlyRows = DB::table('qc_items as qci')
            ->join('qc_inspections as qi_hdr', 'qi_hdr.id', '=', 'qci.inspection_id')
            ->join('purchase_orders as po', 'po.id', '=', 'qi_hdr.po_id')
            ->selectRaw(
                $monthCase.' AS month_index, COALESCE(SUM(qci.good_qty), 0) AS good_total, COALESCE(SUM(qci.ng_qty), 0) AS ng_total',
                array_slice($bounds, 1),
            )
            ->whereNull('qi_hdr.deleted_at')
            ->whereNull('po.deleted_at')
            ->whereNotNull('qi_hdr.inspected_at')
            ->where('qi_hdr.inspected_at', '>=', $bounds[0])
            ->where('qi_hdr.inspected_at', '<', $bounds[self::TREND_MONTHS])
            ->groupBy('month_index')
            ->get()
            ->keyBy('month_index');

        $monthlyDefect = [];
        $totalGood = 0;
        $totalNg = 0;
        for ($i = 0; $i < self::TREND_MONTHS; $i++) {
            $row = $monthlyRows->get($i);
            $good = (int) ($row->good_total ?? 0);
            $ng = (int) ($row->ng_total ?? 0);
            $denom = $good + $ng;
            $totalGood += $good;
            $totalNg += $ng;

            $monthlyDefect[] = [
                'month' => $starts[$i]->format('Y-m'),
                'label' => $starts[$i]->translatedFormat('M Y'),
                'good_qty' => $good,
                'ng_qty' => $ng,
                'inspected_qty' => $denom,
                'defect_rate_pct' => $denom > 0 ? round(($ng / $denom) * 100, 2) : null,
            ];
        }

        // Single query for Top-10 NG Suppliers across the same 6-month window.
        $topSuppliers = DB::table('qc_items as qci')
            ->join('qc_inspections as qi_hdr', 'qi_hdr.id', '=', 'qci.inspection_id')
            ->join('purchase_orders as po', 'po.id', '=', 'qi_hdr.po_id')
            ->join('users as u', 'u.id', '=', 'po.supplier_id')
            ->leftJoin('suppliers as sup', 'sup.user_id', '=', 'u.id')
            ->whereNull('qi_hdr.deleted_at')
            ->whereNull('po.deleted_at')
            ->whereNotNull('qi_hdr.inspected_at')
            ->where('qi_hdr.inspected_at', '>=', $bounds[0])
            ->where('qi_hdr.inspected_at', '<', $bounds[self::TREND_MONTHS])
            ->where('qci.ng_qty', '>', 0)
            ->groupBy('po.supplier_id', 'sup.company_name', 'u.name')
            ->selectRaw('COALESCE(NULLIF(sup.company_name, ""), u.name) AS supplier_name, COALESCE(SUM(qci.good_qty), 0) AS good_total, COALESCE(SUM(qci.ng_qty), 0) AS ng_total, COUNT(DISTINCT qi_hdr.id) AS inspection_count')
            ->orderByDesc('ng_total')
            ->limit(10)
            ->get()
            ->map(static function (object $row): array {
                $good = (int) $row->good_total;
                $ng = (int) $row->ng_total;
                $denom = $good + $ng;

                return [
                    'name' => (string) $row->supplier_name,
                    'ng_qty' => $ng,
                    'good_qty' => $good,
                    'defect_rate_pct' => $denom > 0 ? round(($ng / $denom) * 100, 2) : 0.0,
                    'inspection_count' => (int) $row->inspection_count,
                ];
            })
            ->values()
            ->all();

        // NG pieces per defect type. Pieces without a recorded type stay in total_ng_qty only, so the gap is visible.
        $typeRows = DB::table('qc_items as qci')
            ->join('qc_inspections as qi_hdr', 'qi_hdr.id', '=', 'qci.inspection_id')
            ->join('purchase_orders as po', 'po.id', '=', 'qi_hdr.po_id')
            ->whereNull('qi_hdr.deleted_at')
            ->whereNull('po.deleted_at')
            ->whereNotNull('qi_hdr.inspected_at')
            ->where('qi_hdr.inspected_at', '>=', $bounds[0])
            ->where('qi_hdr.inspected_at', '<', $bounds[self::TREND_MONTHS])
            ->where('qci.ng_qty', '>', 0)
            ->whereNotNull('qci.defect_code')
            ->groupBy('qci.defect_code')
            ->selectRaw('qci.defect_code, SUM(qci.ng_qty) AS ng_total, COUNT(*) AS material_count')
            ->orderByDesc('ng_total')
            ->orderBy('qci.defect_code')
            ->get();
        $typedNg = (int) $typeRows->sum('ng_total');
        $defectTypes = $typeRows
            ->map(static fn (object $row): array => [
                'code' => (string) $row->defect_code,
                'label' => QcDefectType::labelFor((string) $row->defect_code),
                'ng_qty' => (int) $row->ng_total,
                'material_count' => (int) $row->material_count,
                'share_pct' => round(((int) $row->ng_total / $typedNg) * 100, 2),
            ])
            ->all();

        $overallDenom = $totalGood + $totalNg;

        return ChartPayload::make(
            chartId: 'qc-defect-overview',
            title: __('charts.operations.qc_defect_title'),
            meta: [
                'formula_version' => 'qc-defect-v1.0',
                'direction' => 'lower_is_better',
                'window' => [
                    'start_date' => $starts[0]->toDateString(),
                    'end_date' => BusinessTime::today()->toDateString(),
                    'months' => self::TREND_MONTHS,
                ],
                'scope' => [
                    'total_good_qty' => $totalGood,
                    'total_ng_qty' => $totalNg,
                    'typed_ng_qty' => $typedNg,
                    'overall_defect_rate_pct' => $overallDenom > 0 ? round(($totalNg / $overallDenom) * 100, 2) : null,
                    'top_ng_supplier_count' => count($topSuppliers),
                ],
            ],
            data: [
                'monthly_defect' => $monthlyDefect,
                'top_ng_suppliers' => $topSuppliers,
                'defect_types' => $defectTypes,
            ],
        );
    }
}
