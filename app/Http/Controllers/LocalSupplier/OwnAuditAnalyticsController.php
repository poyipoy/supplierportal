<?php

namespace App\Http\Controllers\LocalSupplier;

use App\Http\Controllers\Controller;
use App\Models\SupplierAudit;
use App\Services\Analytics\SupplierAuditAnalyticsService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

class OwnAuditAnalyticsController extends Controller
{
    public function __construct(
        private readonly SupplierAuditAnalyticsService $analytics,
    ) {}

    /**
     * External Local Supplier own-audit section achievement endpoint.
     * Enforces both policy Gate and strict supplier_id === auth user check.
     */
    public function show(Request $request, SupplierAudit $supplierAudit): JsonResponse
    {
        Gate::authorize('view', $supplierAudit);
        abort_unless((int) $supplierAudit->supplier_id === (int) $request->user()->id, 403);

        return response()->json(
            $this->analytics->sectionAchievement($supplierAudit, isExternal: true),
        );
    }
}
