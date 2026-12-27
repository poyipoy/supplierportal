<?php

namespace App\Http\Controllers\Supplier;

use App\Data\Scorecard\ScorecardPeriod;
use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\Analytics\ImportScorecardAnalyticsService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class OwnScorecardAnalyticsController extends Controller
{
    public function __construct(
        private readonly ImportScorecardAnalyticsService $analytics,
    ) {}

    /**
     * External Import Supplier own-only scorecard analytics.
     * Always resolves the authenticated session user; ignores any client supplier parameter.
     */
    public function show(Request $request): JsonResponse
    {
        /** @var User $supplier */
        $supplier = $request->user();
        abort_unless($supplier->isImportEligible(), 403);

        $supplier->loadMissing('supplier');
        $period = ScorecardPeriod::fromInput($request->query('period'));

        return response()->json(
            $this->analytics->supplierDetail($supplier, $period, isExternal: true),
        );
    }
}
