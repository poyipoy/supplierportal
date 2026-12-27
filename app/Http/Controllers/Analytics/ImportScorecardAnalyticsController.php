<?php

namespace App\Http\Controllers\Analytics;

use App\Data\Scorecard\ScorecardPeriod;
use App\Http\Controllers\Controller;
use App\Models\Supplier;
use App\Models\User;
use App\Services\Analytics\ImportScorecardAnalyticsService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

class ImportScorecardAnalyticsController extends Controller
{
    public function __construct(
        private readonly ImportScorecardAnalyticsService $analytics,
    ) {}

    public function overview(Request $request): JsonResponse
    {
        Gate::authorize('viewImportScorecard', Supplier::class);

        $period = ScorecardPeriod::fromInput($request->query('period'));
        $hsFamily = (string) $request->query('hs_family', 'all');
        $xMetric = (string) $request->query('x_metric', 'price_score');
        $rawGrade = $request->query('grade');
        $gradeFilter = is_string($rawGrade) ? strtoupper(trim($rawGrade)) : null;
        $routePrefix = $request->user()->isAdmin() ? 'admin' : 'purchasing';
        $includeTrajectory = $request->boolean('include_trajectory');

        $payload = $this->analytics->overview(
            period: $period,
            hsFamily: $hsFamily,
            xMetric: $xMetric,
            gradeFilter: $gradeFilter,
            routePrefix: $routePrefix,
            includeTrajectory: $includeTrajectory,
        );

        return response()->json($payload);
    }

    /**
     * C5: Head-to-Head comparison (2 suppliers diverging bar; up to 3 suppliers unweighted radar).
     */
    public function headToHead(Request $request): JsonResponse
    {
        Gate::authorize('viewImportScorecard', Supplier::class);

        $rawVendors = $request->query('vendors', []);
        if (is_string($rawVendors)) {
            $rawVendors = array_values(array_filter(array_map('trim', explode(',', $rawVendors))));
        }
        if (! is_array($rawVendors)) {
            $rawVendors = [];
        }
        $hashes = array_values(array_unique(array_filter(array_map(
            static fn ($v): string => is_string($v) ? trim($v) : '',
            $rawVendors,
        ))));

        if (count($hashes) < 2 || count($hashes) > 3) {
            return response()->json([
                'message' => __('charts.scorecard.h2h_vendor_bounds'),
            ], 422);
        }

        $vendors = [];
        foreach ($hashes as $hash) {
            abort_if(ctype_digit($hash), 404);
            $resolved = (new User)->resolveRouteBinding($hash);
            abort_unless($resolved instanceof User && $resolved->isImportEligible(), 404);
            $resolved->loadMissing('supplier');
            $vendors[] = $resolved;
        }

        $period = ScorecardPeriod::fromInput($request->query('period'));

        return response()->json($this->analytics->headToHead($vendors, $period));
    }

    public function supplier(Request $request, User $vendor): JsonResponse
    {
        Gate::authorize('viewImportScorecard', Supplier::class);
        abort_unless($vendor->isImportEligible(), 404);

        $vendor->loadMissing('supplier');
        $period = ScorecardPeriod::fromInput($request->query('period'));

        return response()->json(
            $this->analytics->supplierDetail($vendor, $period, isExternal: false),
        );
    }
}
