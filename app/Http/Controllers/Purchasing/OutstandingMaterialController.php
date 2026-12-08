<?php

namespace App\Http\Controllers\Purchasing;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\Procurement\OutstandingMaterialQueryService;
use App\Support\Grid\GridResponse;
use App\Support\Grid\OutstandingMaterialGridBuilder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class OutstandingMaterialController extends Controller
{
    public function index(
        Request $request,
        OutstandingMaterialQueryService $service,
        OutstandingMaterialGridBuilder $gridBuilder,
    ) {
        $filters = $request->validate([
            'search' => ['nullable', 'string', 'max:150'],
            'status' => ['nullable', 'string', 'max:50'],
            'supplier_id' => ['nullable', 'string', 'max:255'],
        ]);

        $ssr = $gridBuilder->ssrPayload($request, isSupplier: false);

        $suppliers = User::importEligible()
            ->orWhereIn('id', DB::table('purchase_orders')->distinct()->pluck('supplier_id'))
            ->orderBy('name')
            ->get();

        $statusOptions = $service->statusOptions();

        return view('purchasing.outstanding-materials.index', array_merge($ssr, compact('suppliers', 'statusOptions', 'filters')));
    }

    public function gridData(Request $request, OutstandingMaterialGridBuilder $gridBuilder): GridResponse
    {
        return $gridBuilder->gridResponse($request, isSupplier: false);
    }
}
