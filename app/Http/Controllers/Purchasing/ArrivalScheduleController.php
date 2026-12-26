<?php

namespace App\Http\Controllers\Purchasing;

use App\Http\Controllers\Concerns\ShowsArrivalSchedule;
use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\Procurement\ArrivalScheduleService;
use App\Services\Procurement\ArrivalScheduleViewer;
use App\Services\RegionalDisplayFormatter;
use Illuminate\Http\Request;

class ArrivalScheduleController extends Controller
{
    use ShowsArrivalSchedule;

    public function index(Request $request, ArrivalScheduleService $schedule, RegionalDisplayFormatter $formatter)
    {
        $supplier = $this->resolveSupplierFilter($request->query('supplier'));

        return $this->arrivalSchedule($request, ArrivalScheduleViewer::purchasing($supplier?->id), $schedule, $formatter, $supplier);
    }

    public function poGridData(Request $request, ArrivalScheduleService $schedule, RegionalDisplayFormatter $formatter)
    {
        $supplier = $this->resolveSupplierFilter($request->query('supplier'));

        return $this->arrivalPurchaseOrderGridData($request, ArrivalScheduleViewer::purchasing($supplier?->id), $schedule, $formatter);
    }

    public function shipmentGridData(Request $request, ArrivalScheduleService $schedule, RegionalDisplayFormatter $formatter)
    {
        $supplier = $this->resolveSupplierFilter($request->query('supplier'));

        return $this->arrivalShipmentGridData($request, ArrivalScheduleViewer::purchasing($supplier?->id), $schedule, $formatter);
    }

    /** A supplier hashid only; raw ids are refused. */
    private function resolveSupplierFilter(mixed $value): ?User
    {
        if ($value === null || $value === '') {
            return null;
        }
        abort_unless(is_string($value) && ! ctype_digit($value), 404);
        $supplier = (new User)->resolveRouteBinding($value);
        abort_unless($supplier instanceof User && $supplier->role === 'supplier', 404);

        return $supplier->loadMissing('supplier');
    }
}
