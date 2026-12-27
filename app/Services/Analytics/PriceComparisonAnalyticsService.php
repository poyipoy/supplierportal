<?php

namespace App\Services\Analytics;

use App\Models\ExchangeRate;
use App\Models\MaterialReferencePrice;
use App\Models\PrItem;
use App\Models\PurchaseRequisition;
use App\Models\Quotation;
use App\Models\QuotationItem;
use App\Services\Pricing\ExchangeRateResolver;
use App\Support\Analytics\AnalyticsCacheVersion;
use App\Support\Analytics\AnalyticsMath;
use App\Support\Analytics\ChartPayload;
use App\Support\BusinessTime;
use App\Support\Procurement\SealedOffers;
use Illuminate\Support\Facades\DB;

class PriceComparisonAnalyticsService
{
    public function __construct(
        private readonly ExchangeRateResolver $fxResolver,
    ) {}

    /**
     * C6: Single-PR Price/kg vs Availability % 2D Trade-Off Scatter + Pareto Frontier.
     * Enforces SealedOffers::whereUnsealed() and never mixes offers across PRs.
     *
     * @return array<string,mixed>
     */
    public function interSupplierScatter(
        PurchaseRequisition $pr,
        ?int $prItemId = null,
        string $currency = ExchangeRate::CURRENCY_IDR,
    ): array {
        $currency = in_array($currency, ExchangeRate::CURRENCIES, true) ? $currency : ExchangeRate::CURRENCY_IDR;

        if ($pr->hasSealedOffers()) {
            return ChartPayload::make(
                chartId: 'comparison-inter-supplier-scatter',
                title: __('charts.pricing.scatter_title'),
                meta: [
                    'formula_version' => 'pricing-v1.0',
                    'currency' => $currency,
                    'pr_number' => $pr->pr_number,
                    'direction' => ['x' => 'lower_is_better', 'y' => 'higher_is_better'],
                    'sealed' => true,
                ],
                data: [
                    'items' => [],
                    'points' => [],
                    'pareto_frontier' => [],
                    'quadrant_thresholds' => null,
                    'recommended_x_scale' => 'linear',
                ],
                warnings: [[
                    'code' => 'sealed_offers',
                    'message' => SealedOffers::statusText($pr),
                ]],
            );
        }

        $pr->loadMissing(['items', 'awards']);
        if ($prItemId !== null) {
            abort_unless($pr->items->contains('id', $prItemId), 404);
        }

        return AnalyticsCacheVersion::remember(
            'pricing',
            [
                'kind' => 'inter_scatter',
                'pr_id' => (int) $pr->id,
                'pr_item_id' => $prItemId,
                'currency' => $currency,
            ],
            (int) config('analytics.cache.ttl_internal_seconds', 180),
            fn (): array => $this->buildInterSupplierScatter($pr, $prItemId, $currency),
        );
    }

    /**
     * C7: Historical Best-Price Step-Line Frontier across awarded POs.
     * When $isExternal is true, strictly scopes to $supplierId's own POs and never includes
     * company-wide benchmarks or any competitor data.
     *
     * @return array<string,mixed>
     */
    public function historicalBestFrontier(
        string $materialName,
        ?string $shape = null,
        string $currency = ExchangeRate::CURRENCY_IDR,
        ?int $supplierId = null,
        bool $isExternal = false,
    ): array {
        $materialName = trim($materialName);
        $currency = in_array($currency, ExchangeRate::CURRENCIES, true) ? $currency : ExchangeRate::CURRENCY_IDR;
        if ($materialName === '' || mb_strlen($materialName) > 120) {
            return $this->buildHistoricalBestFrontier('', $shape, $currency, $supplierId, $isExternal);
        }

        $ttl = $isExternal
            ? (int) config('analytics.cache.ttl_external_seconds', 120)
            : (int) config('analytics.cache.ttl_internal_seconds', 180);

        return AnalyticsCacheVersion::rememberWhen(
            'pricing',
            [
                'kind' => $isExternal ? 'supplier_frontier' : 'internal_frontier',
                'material' => $materialName,
                'shape' => $shape,
                'currency' => $currency,
                'supplier_id' => $supplierId,
            ],
            $ttl,
            fn (): array => $this->buildHistoricalBestFrontier($materialName, $shape, $currency, $supplierId, $isExternal),
            static fn (array $payload): bool => ! empty($payload['data']['points']) || ($payload['data']['reference_price'] ?? null) !== null,
        );
    }

    /**
     * @return array<string,mixed>
     */
    private function buildInterSupplierScatter(
        PurchaseRequisition $pr,
        ?int $prItemId,
        string $currency,
    ): array {
        $query = Quotation::query()
            ->with(['supplier.supplier', 'items', 'exchange_rate'])
            ->where('quotations.pr_id', $pr->id)
            ->whereIn('quotations.status', ['submitted', 'accepted', 'rejected']);
        SealedOffers::whereUnsealed($query, 'quotations.pr_id');
        $quotations = $query->get();

        $targetItems = $prItemId !== null
            ? $pr->items->where('id', $prItemId)->values()
            : $pr->items->values();
        $targetItemIds = $targetItems->pluck('id')->all();
        $awardsByItem = $pr->awards->keyBy('pr_item_id');

        $targetRate = $this->resolveCurrencyToIdr($currency);
        $points = [];
        $prices = [];

        foreach ($quotations as $quotation) {
            $qRateToIdr = $quotation->exchange_rate !== null
                ? (float) $quotation->exchange_rate->rate_to_idr
                : $this->resolveCurrencyToIdr((string) $quotation->currency);

            if ($qRateToIdr === null || $qRateToIdr <= 0 || $targetRate === null || $targetRate <= 0) {
                continue;
            }

            $qItems = $quotation->items->whereIn('pr_item_id', $targetItemIds);
            $availableItems = $qItems->filter(fn (QuotationItem $qi): bool => (bool) $qi->is_available && $qi->price_per_kg !== null && (float) $qi->price_per_kg > 0);
            if ($availableItems->isEmpty()) {
                continue;
            }

            // Compute weighted average unit price/kg converted into target analysis currency.
            $weightedPriceSum = 0.0;
            $weightTotal = 0.0;
            $requestedQtyTotal = 0.0;
            $availableQtyTotal = 0.0;
            $isAwarded = false;

            foreach ($targetItems as $prItem) {
                $reqQty = max(1.0, (float) ($prItem->quantity ?? 1));
                $requestedQtyTotal += $reqQty;
                /** @var QuotationItem|null $qi */
                $qi = $availableItems->firstWhere('pr_item_id', $prItem->id);
                if ($qi === null) {
                    continue;
                }
                $availQty = min($reqQty, max(0.0, (float) ($qi->available_qty ?? $reqQty)));
                $availableQtyTotal += $availQty;

                $lineWeight = max(1.0, (float) ($qi->offered_total_weight ?? ($availQty * max(1.0, (float) ($prItem->weight_needed ?? 1)))));
                $priceInTarget = ((float) $qi->price_per_kg * $qRateToIdr) / $targetRate;
                $weightedPriceSum += $priceInTarget * $lineWeight;
                $weightTotal += $lineWeight;

                $award = $awardsByItem->get($prItem->id);
                if ($award !== null && (int) $award->quotation_item_id === (int) $qi->id) {
                    $isAwarded = true;
                }
            }

            if ($weightTotal <= 0) {
                continue;
            }

            $avgPrice = round($weightedPriceSum / $weightTotal, $currency === 'IDR' ? 2 : 4);
            $availabilityPct = $requestedQtyTotal > 0
                ? round(min(100.0, ($availableQtyTotal / $requestedQtyTotal) * 100.0), 1)
                : 0.0;

            $prices[] = $avgPrice;
            $supplierName = trim((string) ($quotation->supplier?->supplier?->company_name ?: $quotation->supplier?->name ?: 'Supplier'));

            $points[] = [
                'quotation_hashid' => $quotation->getRouteKey(),
                'supplier_name' => $supplierName,
                'x' => $avgPrice,
                'y' => $availabilityPct,
                'currency' => $currency,
                'source_currency' => (string) $quotation->currency,
                'available_items' => $availableItems->count(),
                'requested_items' => $targetItems->count(),
                'estimated_delivery' => $quotation->estimated_delivery?->toDateString(),
                'is_awarded' => $isAwarded,
                'is_low_sample' => false,
            ];
        }

        $frontier = AnalyticsMath::paretoFrontier($points, 'lower_is_better', 'higher_is_better');
        $frontierIds = array_flip(array_column($frontier, 'quotation_hashid'));
        foreach ($points as &$pt) {
            $pt['is_pareto'] = isset($frontierIds[$pt['quotation_hashid']]);
        }
        unset($pt);

        $pct = AnalyticsMath::percentiles($prices);
        $medianPrice = $pct['p50'] ?? null;
        $recommendedScale = AnalyticsMath::shouldUseLogScale($prices, (float) config('analytics.scorecard.log_scale_ratio_threshold', 5.0))
            ? 'log'
            : 'linear';

        $itemOptions = $pr->items->map(static fn (PrItem $item): array => [
            'id' => $item->getRouteKey(),
            'label' => trim($item->material_name.($item->shape ? ' ('.$item->shape.')' : '')),
        ])->values()->all();
        $selectedItemHash = $prItemId !== null
            ? $pr->items->firstWhere('id', $prItemId)?->getRouteKey()
            : null;

        return ChartPayload::make(
            chartId: 'comparison-inter-supplier-scatter',
            title: __('charts.pricing.scatter_title'),
            meta: [
                'formula_version' => 'pricing-v1.0',
                'currency' => $currency,
                'pr_number' => $pr->pr_number,
                'pr_item_id' => $selectedItemHash,
                'direction' => ['x' => 'lower_is_better', 'y' => 'higher_is_better'],
                'sealed' => false,
                'scope' => [
                    'offer_count' => count($points),
                    'pareto_count' => count($frontier),
                ],
            ],
            data: [
                'items' => $itemOptions,
                'points' => $points,
                'pareto_frontier' => array_map(static fn (array $pt): array => [
                    'quotation_hashid' => $pt['quotation_hashid'],
                    'supplier_name' => $pt['supplier_name'],
                    'x' => $pt['x'],
                    'y' => $pt['y'],
                ], $frontier),
                'quadrant_thresholds' => $medianPrice !== null ? ['x' => $medianPrice, 'y' => 100.0] : null,
                'recommended_x_scale' => $recommendedScale,
            ],
        );
    }

    /**
     * @return array<string,mixed>
     */
    private function buildHistoricalBestFrontier(
        string $materialName,
        ?string $shape,
        string $currency,
        ?int $supplierId,
        bool $isExternal,
    ): array {
        if ($materialName === '') {
            return ChartPayload::make(
                chartId: $isExternal ? 'supplier-price-frontier' : 'purchasing-price-frontier',
                title: __('charts.pricing.frontier_title'),
                meta: [
                    'formula_version' => 'pricing-v1.0',
                    'audience' => $isExternal ? 'supplier_own' : 'internal',
                    'currency' => $currency,
                    'direction' => 'lower_is_better',
                ],
                data: ['points' => [], 'reference_price' => null],
            );
        }

        $targetRate = $this->resolveCurrencyToIdr($currency);
        if ($targetRate === null || $targetRate <= 0) {
            return ChartPayload::make(
                chartId: $isExternal ? 'supplier-price-frontier' : 'purchasing-price-frontier',
                title: __('charts.pricing.frontier_title'),
                meta: [
                    'formula_version' => 'pricing-v1.0',
                    'audience' => $isExternal ? 'supplier_own' : 'internal',
                    'currency' => $currency,
                    'direction' => 'lower_is_better',
                ],
                data: ['points' => [], 'reference_price' => null],
            );
        }

        // Read strictly from awarded Purchase Orders (post-award only; never exposes sealed quotations).
        $query = DB::table('pr_item_awards as a')
            ->join('purchase_orders as po', 'po.id', '=', 'a.purchase_order_id')
            ->join('pr_items as pi', 'pi.id', '=', 'a.pr_item_id')
            ->leftJoin('exchange_rates as er', 'er.id', '=', 'po.exchange_rate_id')
            ->leftJoin('suppliers as sup', 'sup.user_id', '=', 'po.supplier_id')
            ->leftJoin('users as u', 'u.id', '=', 'po.supplier_id')
            ->whereNull('po.deleted_at')
            ->whereNotIn('po.status', ['draft', 'cancelled'])
            ->where('pi.material_name', $materialName)
            ->whereNotNull('a.ordered_price_per_kg')
            ->where('a.ordered_price_per_kg', '>', 0);

        if ($shape !== null && $shape !== '') {
            $query->where('pi.shape', $shape);
        }

        if ($isExternal) {
            // Mandatory strict own-PO isolation for external suppliers.
            $query->where('po.supplier_id', (int) $supplierId);
        } elseif ($supplierId !== null) {
            $query->where('po.supplier_id', $supplierId);
        }

        $rows = $query
            ->orderBy('po.created_at', 'asc')
            ->select([
                'po.po_number',
                'po.created_at',
                'po.currency as po_currency',
                'er.rate_to_idr as po_rate_to_idr',
                'a.ordered_price_per_kg',
                'sup.company_name',
                'u.name as user_name',
            ])
            ->get();

        $points = [];
        $runningBest = null;

        foreach ($rows as $row) {
            $srcCurrency = strtoupper((string) ($row->po_currency ?: 'IDR'));
            $srcRate = $row->po_rate_to_idr !== null
                ? (float) $row->po_rate_to_idr
                : $this->resolveCurrencyToIdr($srcCurrency);
            if ($srcRate === null || $srcRate <= 0) {
                continue;
            }

            $converted = round(((float) $row->ordered_price_per_kg * $srcRate) / $targetRate, $currency === 'IDR' ? 2 : 4);
            $isNewBest = $runningBest === null || $converted < $runningBest;
            $runningBest = $isNewBest ? $converted : $runningBest;
            $dateWib = BusinessTime::toBusiness((string) $row->created_at)->toDateString();

            $entry = [
                'date' => $dateWib,
                'po_number' => (string) $row->po_number,
                'observed_price' => $converted,
                'frontier_best_price' => $runningBest,
                'is_new_best' => $isNewBest,
                'source_currency' => $srcCurrency,
            ];
            if (! $isExternal) {
                $entry['supplier_name'] = trim((string) ($row->company_name ?: $row->user_name ?: '-'));
            }
            $points[] = $entry;
        }

        // Reference benchmark is strictly internal-only (never exposed to external supplier accounts).
        $referencePrice = null;
        if (! $isExternal) {
            $refRow = MaterialReferencePrice::query()
                ->whereHas('materialMaster', fn ($q) => $q->where('material_code', $materialName))
                ->when($shape !== null && $shape !== '', fn ($q) => $q->where('shape', $shape))
                ->where('status', MaterialReferencePrice::STATUS_ACTIVE)
                ->latest('valid_from')
                ->first();

            if ($refRow !== null && is_numeric($refRow->price_per_kg)) {
                $refRate = $this->resolveCurrencyToIdr((string) ($refRow->currency ?: 'IDR'));
                if ($refRate !== null && $refRate > 0) {
                    $referencePrice = round(((float) $refRow->price_per_kg * $refRate) / $targetRate, $currency === 'IDR' ? 2 : 4);
                }
            }
        }

        return ChartPayload::make(
            chartId: $isExternal ? 'supplier-price-frontier' : 'purchasing-price-frontier',
            title: __('charts.pricing.frontier_title'),
            meta: [
                'formula_version' => 'pricing-v1.0',
                'audience' => $isExternal ? 'supplier_own' : 'internal',
                'material_name' => $materialName,
                'shape' => $shape,
                'currency' => $currency,
                'direction' => 'lower_is_better',
                'scope' => [
                    'po_line_count' => count($points),
                    'best_price' => $runningBest,
                ],
            ],
            data: [
                'points' => $points,
                'reference_price' => $referencePrice,
            ],
        );
    }

    private function resolveCurrencyToIdr(string $currency): ?float
    {
        $code = strtoupper(trim($currency));
        if ($code === ExchangeRate::CURRENCY_IDR) {
            return 1.0;
        }

        $rate = $this->fxResolver->rateAsOf($code, BusinessTime::today()->toDateString());

        return $rate !== null && (float) $rate->rate > 0 ? (float) $rate->rate : null;
    }
}
