<?php

namespace App\Http\Controllers\Supplier;

use App\Http\Controllers\Controller;
use App\Services\Procurement\OutstandingMaterialQueryService;
use App\Support\Grid\GridResponse;
use App\Support\Grid\OutstandingMaterialGridBuilder;
use Illuminate\Http\Request;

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
        ]);

        $ssr = $gridBuilder->ssrPayload($request, isSupplier: true);
        $statusOptions = $service->statusOptions();

        return view('supplier.outstanding-materials.index', array_merge($ssr, compact('statusOptions', 'filters')));
    }

    public function gridData(Request $request, OutstandingMaterialGridBuilder $gridBuilder): GridResponse
    {
        return $gridBuilder->gridResponse($request, isSupplier: true);
    }
}
