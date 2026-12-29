<?php

namespace App\Http\Controllers\Analytics;

use App\Http\Controllers\Controller;
use App\Models\ExchangeRate;
use App\Services\Analytics\PriceComparisonAnalyticsService;
use App\Support\HashidCodec;
use App\Support\Pricing\HistoricalSupplierFilter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class PriceComparisonAnalyticsController extends Controller
{
    public function __construct(
        private readonly PriceComparisonAnalyticsService $analytics,
    ) {}

    /**
     * C7: Historical Best-Price Step-Line Frontier (Purchasing internal view with optional company ref).
     */
    public function historicalFrontier(Request $request): JsonResponse
    {
        $materialName = trim((string) $request->query('material_name', ''));
        $shape = trim((string) $request->query('shape', '')) ?: null;
        $currency = strtoupper(trim((string) $request->query('currency', ExchangeRate::CURRENCY_IDR)));

        $rawSupplier = trim((string) $request->query('supplier_id', ''));
        $supplierId = null;
        $isExternalOnlyToken = false;
        if ($rawSupplier !== '') {
            if (HistoricalSupplierFilter::isExternalToken($rawSupplier)) {
                $isExternalOnlyToken = true;
            } else {
                abort_if(ctype_digit($rawSupplier), 404);
                $decoded = HashidCodec::decode($rawSupplier);
                abort_if($decoded === null || $decoded <= 0, 404);
                $supplierId = $decoded;
            }
        }

        return response()->json(
            $this->analytics->historicalBestFrontier(
                materialName: $isExternalOnlyToken ? '' : $materialName,
                shape: $shape,
                currency: $currency,
                supplierId: $supplierId,
                isExternal: false,
            ),
        );
    }
}
