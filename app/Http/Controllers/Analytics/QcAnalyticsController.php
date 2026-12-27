<?php

namespace App\Http\Controllers\Analytics;

use App\Http\Controllers\Controller;
use App\Services\Analytics\QcAnalyticsService;
use Illuminate\Http\JsonResponse;

class QcAnalyticsController extends Controller
{
    public function __construct(
        private readonly QcAnalyticsService $analytics,
    ) {}

    public function defectOverview(): JsonResponse
    {
        return response()->json($this->analytics->defectOverview());
    }
}
