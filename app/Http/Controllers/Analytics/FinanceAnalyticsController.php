<?php

namespace App\Http\Controllers\Analytics;

use App\Http\Controllers\Controller;
use App\Services\Analytics\FinanceAnalyticsService;
use Illuminate\Http\JsonResponse;

class FinanceAnalyticsController extends Controller
{
    public function __construct(
        private readonly FinanceAnalyticsService $analytics,
    ) {}

    public function dashboardOps(): JsonResponse
    {
        return response()->json($this->analytics->dashboardOps());
    }
}
