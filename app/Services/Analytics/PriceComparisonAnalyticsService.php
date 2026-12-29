<?php

namespace App\Services\Analytics;

use App\Models\ExchangeRate;
use App\Models\MaterialReferencePrice;
use App\Services\Pricing\ExchangeRateResolver;
use App\Support\Analytics\AnalyticsCacheVersion;
use App\Support\Analytics\ChartPayload;
use App\Support\BusinessTime;
use Illuminate\Support\Facades\DB;

class PriceComparisonAnalyticsService
{
    public function __construct(
        private readonly ExchangeRateResolver $fxResolver,
    ) {}

    /**
     * C7: Historical Best-Price Step-Line Frontier across awarded POs (internal Purchasing view).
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

        // Read strictly from awarded Purchase Orders (post-award only; never reads quotations).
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
