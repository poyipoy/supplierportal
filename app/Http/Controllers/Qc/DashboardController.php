<?php

namespace App\Http\Controllers\Qc;

use App\Http\Controllers\Controller;
use App\Models\PurchaseOrder;
use App\Models\QcInspection;
use App\Services\UserPreferenceService;
use App\Support\Grid\GridRequest;
use App\Support\Grid\TableViewRegistry;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class DashboardController extends Controller
{
    /** The whole history is one click away on the QC Inspections page. */
    private const RECENT_INSPECTIONS = 10;

    public function dashboard(Request $request, UserPreferenceService $preferences)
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
            'recentInspections' => QcInspection::query()
                ->with(['purchaseOrder:id,po_number,supplier_id', 'purchaseOrder.supplier:id,name', 'inspector:id,name'])
                ->orderByDesc('inspected_at')->orderByDesc('id')->limit(self::RECENT_INSPECTIONS)->get(),
            'waitingGridColumns' => QcInspectionController::waitingGridColumnDefinitions(),
            'waitingTableView' => TableViewRegistry::ssrPayload($request->user(), 'qc.inspections.waiting', $request),
            'pageSize' => (int) ($preferences->for($request->user())['page_size'] ?? GridRequest::DEFAULT_PAGE_SIZE),
        ]);
    }
}
