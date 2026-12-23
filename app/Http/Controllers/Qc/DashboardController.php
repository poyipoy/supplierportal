<?php

namespace App\Http\Controllers\Qc;

use App\Http\Controllers\Controller;
use App\Models\PurchaseOrder;
use App\Models\QcInspection;
use App\Services\RegionalDisplayFormatter;
use App\Services\UserPreferenceService;
use App\Support\BusinessTime;
use App\Support\Grid\GridRequest;
use App\Support\Grid\TableViewRegistry;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class DashboardController extends Controller
{
    private const TREND_MONTHS = 6;

    /** The whole history is one click away on the QC Inspections page. */
    private const RECENT_INSPECTIONS = 10;

    public function dashboard(Request $request, RegionalDisplayFormatter $regionalFormatter, UserPreferenceService $preferences)
    {
        $queue = PurchaseOrder::query()->awaitingQcInspection()
            ->selectRaw(PurchaseOrder::linesAwaitingQcExpression().' AS lines_awaiting_qc');
        $waiting = DB::query()->fromSub($queue->clone()->toBase(), 'qc_queue')
            ->selectRaw('COUNT(*) AS orders, COALESCE(SUM(lines_awaiting_qc), 0) AS materials')
            ->first();

        $results = QcInspection::query()->whereNotNull('inspected_at')->toBase()
            ->selectRaw('status, COUNT(*) AS total')->groupBy('status')->pluck('total', 'status');
        $totalOk = (int) ($results['ok'] ?? 0);
        $totalNg = (int) ($results['ng'] ?? 0);

        return view('qc.dashboard', [
            'waitingInspections' => (int) $waiting->orders,
            'waitingMaterials' => (int) $waiting->materials,
            // Same order as the waiting list, so the tile always names its first row.
            'firstWaitingPo' => $queue->addSelect('purchase_orders.*')->with('supplier:id,name')
                ->orderBy('purchase_orders.actual_arrival')->orderBy('purchase_orders.id')->first(),
            'totalInspections' => $totalOk + $totalNg,
            'totalOk' => $totalOk,
            'totalNg' => $totalNg,
            'trendData' => $this->monthlyResults($regionalFormatter),
            'recentInspections' => QcInspection::query()
                ->with(['purchaseOrder:id,po_number,supplier_id', 'purchaseOrder.supplier:id,name', 'inspector:id,name'])
                ->orderByDesc('inspected_at')->orderByDesc('id')->limit(self::RECENT_INSPECTIONS)->get(),
            'waitingGridColumns' => QcInspectionController::waitingGridColumnDefinitions(),
            'waitingTableView' => TableViewRegistry::ssrPayload($request->user(), 'qc.inspections.waiting', $request),
            'pageSize' => (int) ($preferences->for($request->user())['page_size'] ?? GridRequest::DEFAULT_PAGE_SIZE),
        ]);
    }

    /**
     * OK and NG inspections per business month, ending this month. A month without inspections is 0,
     * not a missing point, and an instant belongs to its Asia/Jakarta month (Business Time Invariant).
     *
     * @return list<array{label: string, ok: int, ng: int}>
     */
    private function monthlyResults(RegionalDisplayFormatter $regionalFormatter): array
    {
        $first = BusinessTime::today()->startOfMonth()->subMonthsNoOverflow(self::TREND_MONTHS - 1);
        $starts = array_map(static fn (int $offset) => $first->addMonthsNoOverflow($offset), range(0, self::TREND_MONTHS));
        $bounds = array_map(BusinessTime::toStorage(...), $starts);

        $monthIndex = 'CASE '.implode(' ', array_map(static fn (int $index): string => "WHEN inspected_at < ? THEN {$index}", range(0, self::TREND_MONTHS - 1))).' END';
        $counts = QcInspection::query()->toBase()
            ->selectRaw($monthIndex.' AS month_index, status, COUNT(*) AS total', array_slice($bounds, 1))
            ->where('inspected_at', '>=', $bounds[0])
            ->where('inspected_at', '<', $bounds[self::TREND_MONTHS])
            ->groupBy('month_index', 'status')
            ->get()
            ->groupBy('month_index');

        return array_map(static function (int $index) use ($counts, $starts, $regionalFormatter): array {
            $month = $counts->get($index, collect())->pluck('total', 'status');

            return [
                'label' => $regionalFormatter->monthYear($starts[$index]),
                'ok' => (int) ($month['ok'] ?? 0),
                'ng' => (int) ($month['ng'] ?? 0),
            ];
        }, range(0, self::TREND_MONTHS - 1));
    }
}
