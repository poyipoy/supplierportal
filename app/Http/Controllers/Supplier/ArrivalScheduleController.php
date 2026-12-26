<?php

namespace App\Http\Controllers\Supplier;

use App\Http\Controllers\Concerns\ShowsArrivalSchedule;
use App\Http\Controllers\Controller;
use App\Services\Procurement\ArrivalScheduleService;
use App\Services\Procurement\ArrivalScheduleViewer;
use App\Services\RegionalDisplayFormatter;
use Illuminate\Http\Request;

class ArrivalScheduleController extends Controller
{
    use ShowsArrivalSchedule;

    public function index(Request $request, ArrivalScheduleService $schedule, RegionalDisplayFormatter $formatter)
    {
        return $this->arrivalSchedule($request, ArrivalScheduleViewer::supplier((int) $request->user()->id), $schedule, $formatter);
    }

    public function poGridData(Request $request, ArrivalScheduleService $schedule, RegionalDisplayFormatter $formatter)
    {
        return $this->arrivalPurchaseOrderGridData($request, ArrivalScheduleViewer::supplier((int) $request->user()->id), $schedule, $formatter);
    }

    public function shipmentGridData(Request $request, ArrivalScheduleService $schedule, RegionalDisplayFormatter $formatter)
    {
        return $this->arrivalShipmentGridData($request, ArrivalScheduleViewer::supplier((int) $request->user()->id), $schedule, $formatter);
    }
}
