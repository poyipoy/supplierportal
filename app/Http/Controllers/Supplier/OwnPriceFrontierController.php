<?php

namespace App\Http\Controllers\Supplier;

use App\Http\Controllers\Controller;
use App\Models\ExchangeRate;
use App\Models\User;
use App\Services\Analytics\PriceComparisonAnalyticsService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class OwnPriceFrontierController extends Controller
{
    public function __construct(
        private readonly PriceComparisonAnalyticsService $analytics,
    ) {}

    /**
     * C7 (External Import Supplier): Own PO historical best-price step-line frontier.
     * Strictly scoped to $request->user(); ignores any client supplier parameter and never returns benchmarks.
     */
    public function show(Request $request): JsonResponse
    {
        /** @var User $supplier */
        $supplier = $request->user();
        abort_unless($supplier->isImportEligible(), 403);

        $materialName = trim((string) $request->query('material_name', ''));
        $shape = trim((string) $request->query('shape', '')) ?: null;
        $currency = strtoupper(trim((string) $request->query('currency', ExchangeRate::CURRENCY_IDR)));

        return response()->json(
            $this->analytics->historicalBestFrontier(
                materialName: $materialName,
                shape: $shape,
                currency: $currency,
                supplierId: (int) $supplier->id,
                isExternal: true,
            ),
        );
    }
}
