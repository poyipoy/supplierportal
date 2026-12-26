<?php

namespace App\Services\Scorecard\Evaluators;

use App\Data\Scorecard\KpiScoreResult;
use App\Models\ExchangeRate;
use App\Models\PrItem;
use App\Models\PurchaseOrder;
use App\Services\Scorecard\ScorecardMath;
use App\Services\Scorecard\ScorecardSupplierDataset;
use App\Support\BusinessTime;
use App\Support\Procurement\OrderedLine;
use Illuminate\Support\Collection;

/**
 * KPI 3 — Harga (Weight: 25%).
 * Date filter: PO creation date (WIB) inside rolling period, with cross-period lookback across
 * all valid historical POs of the same supplier. Multi-item POs aggregate item scores (100/80/60/40)
 * weighted by ordered kg (fallback qty). Cross-currency pairs convert both prices to IDR using each
 * PO/quotation's snapshot exchange rate.
 */
class PriceKpiEvaluator
{
    public const KEY = 'price';

    public const WEIGHT = 25;

    public function evaluate(ScorecardSupplierDataset $dataset): KpiScoreResult
    {
        $period = $dataset->period;
        /** @var array<string, array{po_number: string, currency: string, price_native: string, price_idr: ?string}> $historyByKey */
        $historyByKey = [];
        $poScores = [];
        $excludedCount = 0;
        $breakdown = [];

        foreach ($dataset->allPriceHistoryPos as $po) {
            /** @var PurchaseOrder $po */
            $isInPeriod = $period->containsTimestamp($po->created_at);
            $validLines = $this->extractValidLines($po, $dataset->orderedLines($po));

            if ($isInPeriod) {
                $poEval = $this->scorePo($po, $validLines, $historyByKey);
                if ($poEval['score_exact'] !== null) {
                    $poScores[] = $poEval['score_exact'];
                } else {
                    $excludedCount++;
                }
                $breakdown[] = $poEval;
            }

            // Update historical comparator map AFTER scoring this PO so lines on the same PO never compare against each other.
            foreach ($this->aggregatePoMaterialSnapshots($po, $validLines) as $materialKey => $snapshot) {
                $historyByKey[$materialKey] = $snapshot;
            }
        }

        $avg = ScorecardMath::avg($poScores);
        if ($avg === null) {
            return KpiScoreResult::unavailable(self::KEY, self::WEIGHT, $excludedCount, $breakdown);
        }

        return KpiScoreResult::available(self::KEY, self::WEIGHT, $avg, count($poScores), $excludedCount, $breakdown);
    }

    /**
     * Materials this PO can be the "previous price" for, by the same rule that scores a line.
     *
     * @param  Collection<int, OrderedLine>  $orderedLines
     * @return list<string>
     */
    public function pricedMaterialKeys(PurchaseOrder $po, Collection $orderedLines): array
    {
        return array_values(array_unique(array_column($this->extractValidLines($po, $orderedLines), 'material_key')));
    }

    /**
     * @param  Collection<int, OrderedLine>  $orderedLines
     * @return list<array{
     *     material_key: string,
     *     material_name: string,
     *     shape: string,
     *     currency: string,
     *     price_native: string,
     *     price_idr: ?string,
     *     kg: string,
     *     qty: int
     * }>
     */
    private function extractValidLines(PurchaseOrder $po, Collection $orderedLines): array
    {
        $lines = [];
        foreach ($orderedLines as $orderedLine) {
            $qItem = $orderedLine->quotationItem;
            $prItem = $qItem->prItem;
            if ($prItem === null) {
                continue;
            }

            $rawPrice = $orderedLine->pricePerKg ?? ($qItem->price_per_kg !== null ? (string) $qItem->price_per_kg : null);
            if ($rawPrice === null || ScorecardMath::compare($rawPrice, '0') <= 0) {
                continue;
            }

            $currency = strtoupper((string) ($qItem->quotation?->currency ?: $po->currency ?: ExchangeRate::CURRENCY_IDR));
            $rateToIdr = $currency === ExchangeRate::CURRENCY_IDR
                ? '1'
                : ($qItem->quotation?->exchange_rate?->rate_to_idr ?? $po->exchangeRate?->rate_to_idr);

            $priceIdr = ($rateToIdr !== null && ScorecardMath::compare((string) $rateToIdr, '0') > 0)
                ? ScorecardMath::mul($rawPrice, (string) $rateToIdr)
                : null;

            $shape = PrItem::canonicalShape($prItem->shape) ?? trim((string) ($prItem->shape ?? ''));

            $lines[] = [
                'material_key' => self::materialKey($prItem->material_master_id, $prItem->material_name, $prItem->shape),
                'material_name' => (string) $prItem->material_name,
                'shape' => $shape,
                'currency' => $currency,
                'price_native' => ScorecardMath::normalize($rawPrice),
                'price_idr' => $priceIdr,
                'kg' => ScorecardMath::normalize($orderedLine->kg),
                'qty' => max(0, (int) $orderedLine->qty),
            ];
        }

        return $lines;
    }

    /**
     * @param  list<array<string, mixed>>  $validLines
     * @param  array<string, array{po_number: string, currency: string, price_native: string, price_idr: ?string}>  $historyByKey
     * @return array<string, mixed>
     */
    private function scorePo(PurchaseOrder $po, array $validLines, array $historyByKey): array
    {
        $poDate = $po->created_at ? BusinessTime::toBusiness($po->created_at)->toDateString() : null;
        $scoredItems = [];

        foreach ($validLines as $line) {
            $prev = $historyByKey[$line['material_key']] ?? null;

            if ($prev === null) {
                $scoredItems[] = [
                    'material_name' => $line['material_name'],
                    'shape' => $line['shape'],
                    'currency' => $line['currency'],
                    'price_now_display' => ScorecardMath::roundDisplay($line['price_native']),
                    'price_prev_display' => null,
                    'prev_po_number' => null,
                    'comparison_currency' => $line['currency'],
                    'delta_percent_display' => null,
                    'is_first_purchase' => true,
                    'kg' => $line['kg'],
                    'qty' => $line['qty'],
                    'score' => 100,
                ];

                continue;
            }

            if ($prev['currency'] === $line['currency']) {
                $nowVal = $line['price_native'];
                $prevVal = $prev['price_native'];
                $comparisonCurrency = $line['currency'];
            } else {
                // Cross-currency comparison: requires snapshot IDR rate on both POs.
                if ($line['price_idr'] === null || $prev['price_idr'] === null) {
                    continue;
                }
                $nowVal = $line['price_idr'];
                $prevVal = $prev['price_idr'];
                $comparisonCurrency = ExchangeRate::CURRENCY_IDR;
            }

            if (ScorecardMath::compare($prevVal, '0') <= 0) {
                continue;
            }

            $deltaExact = ScorecardMath::div(
                ScorecardMath::mul(ScorecardMath::sub($nowVal, $prevVal), '100'),
                $prevVal,
            );
            $itemScore = ScorecardMath::priceItemScore($deltaExact);

            $scoredItems[] = [
                'material_name' => $line['material_name'],
                'shape' => $line['shape'],
                'currency' => $line['currency'],
                'price_now_display' => ScorecardMath::roundDisplay($nowVal),
                'price_prev_display' => ScorecardMath::roundDisplay($prevVal),
                'prev_po_number' => $prev['po_number'],
                'comparison_currency' => $comparisonCurrency,
                'delta_percent_exact' => $deltaExact,
                'delta_percent_display' => ScorecardMath::roundDisplay($deltaExact),
                'is_first_purchase' => false,
                'kg' => $line['kg'],
                'qty' => $line['qty'],
                'score' => $itemScore,
            ];
        }

        if ($scoredItems === []) {
            return [
                'po_id' => $po->id,
                'po_hash' => $po->hash,
                'po_number' => $po->po_number,
                'po_date' => $poDate,
                'currency' => $po->currency,
                'items' => [],
                'score_exact' => null,
                'score_display' => null,
                'excluded' => true,
                'exclusion_reason' => 'no_comparable_price_lines',
            ];
        }

        $scoreExact = $this->aggregateItemScores($scoredItems);

        return [
            'po_id' => $po->id,
            'po_hash' => $po->hash,
            'po_number' => $po->po_number,
            'po_date' => $poDate,
            'currency' => $po->currency,
            'items' => $scoredItems,
            'score_exact' => $scoreExact,
            'score_display' => ScorecardMath::roundDisplay($scoreExact),
            'excluded' => false,
            'exclusion_reason' => null,
        ];
    }

    /**
     * Weighted average of item scores by ordered kg (fallback qty, fallback equal).
     *
     * @param  list<array<string, mixed>>  $scoredItems
     */
    private function aggregateItemScores(array $scoredItems): string
    {
        $totalKg = ScorecardMath::normalize('0');
        $allPositiveKg = true;
        foreach ($scoredItems as $item) {
            if (ScorecardMath::compare($item['kg'], '0') <= 0) {
                $allPositiveKg = false;
                break;
            }
            $totalKg = ScorecardMath::add($totalKg, $item['kg']);
        }

        if ($allPositiveKg && ScorecardMath::compare($totalKg, '0') > 0) {
            $weightedSum = ScorecardMath::normalize('0');
            foreach ($scoredItems as $item) {
                $weightedSum = ScorecardMath::add(
                    $weightedSum,
                    ScorecardMath::mul((string) $item['score'], $item['kg']),
                );
            }

            return ScorecardMath::div($weightedSum, $totalKg);
        }

        $totalQty = 0;
        foreach ($scoredItems as $item) {
            $totalQty += (int) $item['qty'];
        }
        if ($totalQty > 0) {
            $weightedSum = ScorecardMath::normalize('0');
            foreach ($scoredItems as $item) {
                $weightedSum = ScorecardMath::add(
                    $weightedSum,
                    ScorecardMath::mul((string) $item['score'], (string) $item['qty']),
                );
            }

            return ScorecardMath::div($weightedSum, (string) $totalQty);
        }

        return (string) ScorecardMath::avg(array_map(static fn (array $item): string => (string) $item['score'], $scoredItems));
    }

    /**
     * When a previous PO has multiple lines of the same material+shape, compute kg-weighted avg price/kg.
     *
     * @param  list<array<string, mixed>>  $validLines
     * @return array<string, array{po_number: string, currency: string, price_native: string, price_idr: ?string}>
     */
    private function aggregatePoMaterialSnapshots(PurchaseOrder $po, array $validLines): array
    {
        $grouped = [];
        foreach ($validLines as $line) {
            $grouped[$line['material_key']][] = $line;
        }

        $snapshots = [];
        foreach ($grouped as $key => $group) {
            $currency = (string) $group[0]['currency'];
            $priceNative = $this->weightedAvgPrice($group, 'price_native');
            $allHaveIdr = ! in_array(null, array_column($group, 'price_idr'), true);
            $priceIdr = $allHaveIdr ? $this->weightedAvgPrice($group, 'price_idr') : null;

            $snapshots[$key] = [
                'po_number' => (string) $po->po_number,
                'currency' => $currency,
                'price_native' => $priceNative,
                'price_idr' => $priceIdr,
            ];
        }

        return $snapshots;
    }

    /**
     * @param  list<array<string, mixed>>  $group
     */
    private function weightedAvgPrice(array $group, string $field): string
    {
        $totalKg = ScorecardMath::normalize('0');
        $allPositiveKg = true;
        foreach ($group as $row) {
            if (ScorecardMath::compare($row['kg'], '0') <= 0) {
                $allPositiveKg = false;
                break;
            }
            $totalKg = ScorecardMath::add($totalKg, $row['kg']);
        }

        if ($allPositiveKg && ScorecardMath::compare($totalKg, '0') > 0) {
            $weighted = ScorecardMath::normalize('0');
            foreach ($group as $row) {
                $weighted = ScorecardMath::add($weighted, ScorecardMath::mul((string) $row[$field], $row['kg']));
            }

            return ScorecardMath::div($weighted, $totalKg);
        }

        $totalQty = 0;
        foreach ($group as $row) {
            $totalQty += (int) ($row['qty'] ?? 0);
        }
        if ($totalQty > 0) {
            $weighted = ScorecardMath::normalize('0');
            foreach ($group as $row) {
                $weighted = ScorecardMath::add($weighted, ScorecardMath::mul((string) $row[$field], (string) ($row['qty'] ?? 0)));
            }

            return ScorecardMath::div($weighted, (string) $totalQty);
        }

        return (string) ScorecardMath::avg(array_map(static fn (array $row): string => (string) $row[$field], $group));
    }

    /** Identity of a material + shape across POs: its master, or its normalized name when it has none. */
    public static function materialKey(int|string|null $materialMasterId, ?string $materialName, ?string $shape): string
    {
        static $keys = [];

        return $keys[$materialMasterId."\0".$materialName."\0".$shape] ??= self::buildMaterialKey($materialMasterId, $materialName, $shape);
    }

    private static function buildMaterialKey(int|string|null $materialMasterId, ?string $materialName, ?string $shape): string
    {
        $shapeKey = mb_strtolower(PrItem::canonicalShape($shape) ?? trim((string) $shape), 'UTF-8');
        if ($materialMasterId !== null) {
            return 'm:'.$materialMasterId.':'.$shapeKey;
        }

        $normalizedName = mb_strtolower(trim((string) preg_replace('/\s+/u', ' ', (string) $materialName)), 'UTF-8');

        return 'n:'.$normalizedName.':'.$shapeKey;
    }
}
