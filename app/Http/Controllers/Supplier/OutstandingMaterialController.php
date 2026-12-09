<?php

namespace App\Http\Controllers\Supplier;

use App\Http\Controllers\Controller;
use App\Support\Grid\GridResponse;
use App\Support\Grid\OutstandingMaterialGridBuilder;
use Illuminate\Http\Request;

class OutstandingMaterialController extends Controller
{
    public function index(
        Request $request,
        OutstandingMaterialGridBuilder $gridBuilder,
    ) {
        $filters = $request->validate([
            'search' => ['nullable', 'string', 'max:150'],
            'q' => ['nullable', 'string', 'max:150'],
            'status' => ['nullable', 'string', 'max:50'],
        ]);

        $ssr = $gridBuilder->ssrPayload($request, isSupplier: true);

        $initialSearch = trim((string) ($filters['search'] ?? $filters['q'] ?? ''));
        $rawStatus = trim((string) ($filters['status'] ?? ''));
        $initialFilters = ($rawStatus !== '' && in_array($rawStatus, OutstandingMaterialGridBuilder::ALLOWED_STATUSES, true))
            ? ['status' => ['op' => 'eq', 'val' => $rawStatus]]
            : [];
        $scopeChips = [];

        return view('supplier.outstanding-materials.index', array_merge(
            $ssr,
            compact('initialSearch', 'initialFilters', 'scopeChips')
        ));
    }

    public function gridData(Request $request, OutstandingMaterialGridBuilder $gridBuilder): GridResponse
    {
        return $gridBuilder->gridResponse($request, isSupplier: true);
    }
}
