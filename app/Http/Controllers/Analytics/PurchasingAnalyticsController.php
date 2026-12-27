<?php

namespace App\Http\Controllers\Analytics;

use App\Http\Controllers\Controller;
use App\Services\Analytics\PurchasingAnalyticsService;
use Illuminate\Http\JsonResponse;

class PurchasingAnalyticsController extends Controller
{
    public function __construct(
        private readonly PurchasingAnalyticsService $analytics,
    ) {}

    public function dashboardOps(): JsonResponse
    {
        return response()->json($this->analytics->dashboardOps());
    }
}
