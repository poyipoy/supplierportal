<?php

namespace App\Http\Controllers\Analytics;

use App\Http\Controllers\Controller;
use App\Models\SupplierAudit;
use App\Services\Analytics\SupplierAuditAnalyticsService;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Gate;

class SupplierAuditAnalyticsController extends Controller
{
    public function __construct(
        private readonly SupplierAuditAnalyticsService $analytics,
    ) {}

    public function show(SupplierAudit $supplierAudit): JsonResponse
    {
        Gate::authorize('view', $supplierAudit);

        return response()->json(
            $this->analytics->sectionAchievement($supplierAudit, isExternal: false),
        );
    }
}
