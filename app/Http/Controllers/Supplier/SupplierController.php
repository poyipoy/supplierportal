<?php

namespace App\Http\Controllers\Supplier;

use App\Data\Scorecard\ScorecardPeriod;
use App\Http\Controllers\Controller;
use App\Models\Announcement;
use App\Models\Period;
use App\Models\PurchaseOrder;
use App\Models\PurchaseRequisition;
use App\Models\Quotation;
use App\Services\Scorecard\ImportSupplierScorecardService;
use App\Support\BusinessTime;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;

class SupplierController extends Controller
{
    public function dashboard(Request $request, ImportSupplierScorecardService $scorecardService)
    {
        $sid = auth()->id();

        // ─── Cached widget counts per supplier (5 menit) ───
        $widgetData = Cache::remember(
            'supplier_dashboard_widgets_'.$sid,
            now()->addMinutes(5),
            function () use ($sid) {
                $periodeAktif = Period::where('status', 'open')->count();
                $belumDirespons = PurchaseRequisition::whereIn('status', ['submitted', 'bidding'])
                    ->visibleToSupplier($sid)
                    ->whereHas('period', fn ($q) => $q->where('status', 'open'))
                    ->quotationOpen()
                    ->whereDoesntHave('quotations', fn ($q) => $q->where('supplier_id', $sid))->count();
                $monthStart = BusinessTime::toStorage(BusinessTime::now()->startOfMonth());
                $monthEnd = BusinessTime::toStorage(BusinessTime::now()->endOfMonth());
                $penawaranTerkirim = Quotation::where('supplier_id', $sid)->where('status', 'submitted')
                    ->whereBetween('submitted_at', [$monthStart, $monthEnd])->count();
                $poDiterima = PurchaseOrder::where('supplier_id', $sid)->count();

                return compact('periodeAktif', 'belumDirespons', 'penawaranTerkirim', 'poDiterima');
            }
        );

        extract($widgetData);

        // Quick tables remain uncached so the data is always current.
        $prBelumRespons = PurchaseRequisition::with('period', 'items')
            ->whereIn('status', ['submitted', 'bidding'])
            ->visibleToSupplier($sid)
            ->whereHas('period', fn ($q) => $q->where('status', 'open'))
            ->whereDoesntHave('quotations', fn ($q) => $q->where('supplier_id', $sid))
            ->quotationOpen()
            // Nearest deadline first; requisitions without one follow, newest first.
            ->orderByRaw('quotation_deadline_at IS NULL, quotation_deadline_at')
            ->orderByDesc('created_at')->take(5)->get();

        $poTerbaru = PurchaseOrder::with([
            'quotations.purchaseRequisition.period',
            'materialClaims' => fn ($q) => $q->where('supplier_id', $sid)->latest(),
        ])
            ->withExists('shipmentItems as has_shipment_items')
            ->where('supplier_id', $sid)
            ->orderBy('created_at', 'desc')->take(5)->get();

        $announcements = Announcement::whereNotNull('published_at')
            ->orderBy('published_at', 'desc')->take(3)->get();

        $scorecard = $scorecardService->recentSummary(
            $request->user(),
            ScorecardPeriod::fromInput($request->query('period')),
        );

        return view('supplier.dashboard', compact(
            'periodeAktif', 'belumDirespons', 'penawaranTerkirim', 'poDiterima',
            'prBelumRespons', 'poTerbaru', 'announcements', 'scorecard'
        ));
    }
}
