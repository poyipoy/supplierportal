<?php

namespace App\Http\Controllers\Analytics;

use App\Http\Controllers\Controller;
use App\Models\ExchangeRate;
use App\Models\PurchaseRequisition;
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
     * C6: Single-PR Inter-Supplier Price vs Availability 2D Pareto Scatter (Purchasing only).
     */
    public function interSupplierScatter(Request $request): JsonResponse
    {
        $rawPr = trim((string) $request->query('pr_id', ''));
        abort_if($rawPr === '' || ctype_digit($rawPr), 404);

        $pr = (new PurchaseRequisition)->resolveRouteBinding($rawPr);
        abort_unless($pr instanceof PurchaseRequisition, 404);

        $rawItem = trim((string) $request->query('pr_item_id', ''));
        $prItemId = null;
        if ($rawItem !== '') {
            abort_if(ctype_digit($rawItem), 404);
            $decodedItem = HashidCodec::decode($rawItem);
            abort_if($decodedItem === null, 404);
            $prItemId = $decodedItem;
        }
        $currency = strtoupper(trim((string) $request->query('currency', ExchangeRate::CURRENCY_IDR)));

        return response()->json(
            $this->analytics->interSupplierScatter($pr, $prItemId, $currency),
        );
    }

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
