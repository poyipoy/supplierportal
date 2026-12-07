<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Admin\Concerns\ResolvesMasterDataRoutes;
use App\Http\Controllers\Controller;
use App\Models\MaterialMaster;
use App\Models\PrItem;
use App\Services\Materials\MaterialDataQualityService;
use App\Services\UserPreferenceService;
use App\Support\Grid\GridRequest;
use App\Support\Grid\TableViewRegistry;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\View\View;

class MaterialHsCodeController extends Controller
{
    use ResolvesMasterDataRoutes;

    public function index(Request $request, UserPreferenceService $preferences): View
    {
        Gate::authorize('viewAny', MaterialMaster::class);

        $userPrefs = $request->user() ? $preferences->for($request->user()) : [];
        $pageSize = (int) ($userPrefs['page_size'] ?? GridRequest::DEFAULT_PAGE_SIZE);

        return view('admin.material-hs-code.index', [
            'masterRoutePrefix' => $this->masterRoutePrefix(),
            'hsCategories' => MaterialMaster::HS_CATEGORIES,
            'densityProfiles' => MaterialMaster::DENSITY_PROFILES,
            'manufacturerScopes' => MaterialMaster::MANUFACTURER_SCOPES,
            'shapes' => PrItem::SHAPES,
            'pageSize' => $pageSize,
            'materialsTableViewPayload' => TableViewRegistry::ssrPayload($request->user(), 'admin.material_masters', $request),
            'materialsGridColumns' => MaterialMasterController::gridColumnDefinitions(),
            'rulesTableViewPayload' => TableViewRegistry::ssrPayload($request->user(), 'admin.hs_code_rules', $request),
            'rulesGridColumns' => HsCodeRuleController::gridColumnDefinitions(),
        ]);
    }

    public function quality(MaterialDataQualityService $quality): JsonResponse
    {
        Gate::authorize('viewAny', MaterialMaster::class);

        return response()->json($quality->report());
    }
}
