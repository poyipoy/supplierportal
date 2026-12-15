<?php

namespace App\Services\Pricing;

use App\Models\ExchangeRate;
use App\Models\HistoricalBenchmarkLine;
use App\Models\MaterialReferencePrice;
use App\Models\PrItem;
use App\Models\ReferencePriceRule;
use App\Models\User;
use App\Support\BusinessTime;
use App\Support\Grid\GridQueryApplier;
use App\Support\Money;
use App\Support\Pricing\EvaluationContext;
use App\Support\Pricing\HistoricalSupplierFilter;
use Carbon\Carbon;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Purchase history analytics (plan section 12.3, decisions 15-19, Q4, Q9).
 *
 * Eligible lines are PO lines: an award linked to a PO, or, for a legacy PO
 * without awards, its quotation items. The PO is not soft-deleted and not
 * cancelled, the quotation is not soft-deleted, the line is available, and
 * both price per KG and ordered KG are positive. KG and price follow the
 * single ordered-line precedence (frozen, selected, legacy), mirrored in SQL.
 *
 * SQL returns per (period, currency) S = sum(price x kg), K = sum(kg),
 * N = lines, MIN/MAX price. Because the benchmark rate is constant per
 * currency at the single evaluation date, the weighted average in the target
 * currency is exactly sum(convert(S_c)) / sum(K_c) over currencies with a
 * rate. Currencies without a rate are excluded and reported, never 1 or 0.
 * BCMath throughout; rounding only on the final value.
 */
class PurchaseHistoryPriceService
{
    private const SCALE = 4;

    private const WORK = 16;

    /**
     * Ordered price per KG: the frozen price when the line was frozen,
     * otherwise the offer price (I-15 precedence).
     */
    public const PRICE = 'CASE WHEN a.ordered_amount IS NOT NULL THEN a.ordered_price_per_kg ELSE qi.price_per_kg END';

    /** Ordered KG, mirroring OrderedLine::frozen/selected/legacy. */
    public const KG = <<<'SQL'
        CASE
            WHEN a.ordered_amount IS NOT NULL THEN a.ordered_total_weight_kg
            WHEN a.ordered_qty IS NOT NULL THEN ROUND(a.ordered_qty * COALESCE(qi.offered_weight_per_unit, pi.weight_needed, 0), 4)
            WHEN qi.available_qty IS NOT NULL AND qi.offered_weight_per_unit IS NOT NULL THEN ROUND(qi.available_qty * qi.offered_weight_per_unit, 4)
            WHEN qi.available_qty IS NOT NULL THEN ROUND(qi.available_qty * COALESCE(pi.weight_needed, 0), 4)
            ELSE ROUND(COALESCE(pi.weight_needed, 0) * (CASE WHEN pi.quantity IS NULL OR pi.quantity < 1 THEN 1 ELSE pi.quantity END), 4)
        END
        SQL;

    public function __construct(private readonly ExchangeRateResolver $rates) {}

    /**
     * @param  array{material_master_id?: ?int, material_name?: ?string, shape?: ?string, shape_is_null?: bool, key_min?: string|float|null, key_max?: string|float|null, supplier_id?: ?int, date_from?: ?\DateTimeInterface}  $filter
     * @param  'none'|'month'|'year'  $period
     * @return array{currency: string, evaluation_date: string, periods: list<array<string, mixed>>, total: array<string, mixed>, rates: array<string, array{rate: ?string, valid_from: ?string}>}
     */
    public function summarize(array $filter, string $currency, EvaluationContext $context, string $period = 'none', bool $annualRates = false): array
    {
        $currency = $this->currency($currency);
        [$priceMin, $priceMax] = $this->priceBounds($filter);

        if ($priceMin !== null || $priceMax !== null) {
            return $this->summarizeWithPriceBounds($filter, $currency, $context, $period, $annualRates, $priceMin, $priceMax);
        }

        $supplierFilter = $this->resolveSupplierFilter($filter);

        $portalRows = $supplierFilter?->isExternal()
            ? collect()
            : $this->aggregateSummaryRows(
                $this->eligibleLines($filter),
                period: $period,
                annualRates: $annualRates,
                timestampColumn: 'po.created_at',
                currencyColumn: 'q.currency',
                priceExpression: self::PRICE,
                kgExpression: self::KG,
                poKeyExpression: 'po.id',
            );

        $benchmarkRows = $this->aggregateSummaryRows(
            $this->eligibleBenchmarkLines($filter),
            period: $period,
            annualRates: $annualRates,
            timestampColumn: 'hbl.po_datetime_utc',
            currencyColumn: 'hbl.currency',
            priceExpression: 'hbl.price_per_kg',
            kgExpression: 'hbl.ordered_weight_kg',
            poKeyExpression: 'hbl.po_number_normalized',
        );

        $rows = $portalRows->concat($benchmarkRows);

        $periods = [];
        foreach ($rows->groupBy('period_key')->sortKeys() as $key => $group) {
            $periods[] = ['period' => (string) $key, ...$this->combine($group->all(), $currency, $context)];
        }

        return [
            'currency' => $currency,
            'evaluation_date' => $context->dateString(),
            'periods' => $periods,
            'total' => $this->combine($this->totals($rows->all()), $currency, $context),
            'rates' => $annualRates ? app(AnnualExchangeRateResolver::class)->metadata() : $this->ratesUsed($rows->pluck('currency')->unique()->push($currency)->all(), $context),
        ];
    }

    /**
     * Aggregate eligible purchase lines per (period, currency[, rate_year]) without duplicating
     * date expressions or grouping by constant literals, keeping strict ONLY_FULL_GROUP_BY valid
     * on both MariaDB 11.4 and MySQL 8.0.
     *
     * @param  'none'|'month'|'year'  $period
     * @return Collection<int, object>
     */
    private function aggregateSummaryRows(
        Builder $query,
        string $period,
        bool $annualRates,
        string $timestampColumn,
        string $currencyColumn,
        string $priceExpression,
        string $kgExpression,
        string $poKeyExpression,
    ): Collection {
        $periodExpr = $this->periodExpression($period, $timestampColumn);
        $groupExpressions = [];

        if ($period !== 'none') {
            $query->selectRaw("{$periodExpr} as period_key");
            $groupExpressions[] = $periodExpr;
        }

        $query->selectRaw("{$currencyColumn} as currency");
        $groupExpressions[] = $currencyColumn;

        // Only query rate_year in SQL when period='none' requires annual rate bucketing;
        // for 'year' and 'month', the year is already uniquely determined by period_key.
        if ($annualRates && $period === 'none') {
            $rateYearExpr = $this->periodExpression('year', $timestampColumn);
            $query->selectRaw("{$rateYearExpr} as rate_year");
            $groupExpressions[] = $rateYearExpr;
        }

        $rows = $query
            ->selectRaw("SUM(({$priceExpression}) * ({$kgExpression})) as s")
            ->selectRaw("SUM({$kgExpression}) as k")
            ->selectRaw('COUNT(*) as n')
            ->selectRaw("COUNT(DISTINCT {$poKeyExpression}) as pos")
            ->selectRaw("MIN({$priceExpression}) as mn")
            ->selectRaw("MAX({$priceExpression}) as mx")
            ->groupByRaw(implode(', ', $groupExpressions))
            ->get();

        return $rows->map(static function (object $row) use ($period, $annualRates): object {
            $mapped = clone $row;

            if ($period === 'none') {
                $mapped->period_key = 'all';
            }

            if (! $annualRates) {
                $mapped->rate_year = null;
            } elseif ($period === 'year') {
                $periodKey = $mapped->period_key;
                $mapped->rate_year = ($periodKey !== null && $periodKey !== '') ? (string) $periodKey : null;
            } elseif ($period === 'month') {
                $periodKey = $mapped->period_key;
                $mapped->rate_year = ($periodKey !== null && strlen((string) $periodKey) >= 4)
                    ? substr((string) $periodKey, 0, 4)
                    : null;
            }

            return $mapped;
        });
    }

    public static function prItemSummaryMemoKey(
        PrItem $item,
        string $currency,
        EvaluationContext $context,
        ?int $year = null,
        ?int $month = null,
    ): string {
        $field = MaterialReferencePrice::DIMENSION_FIELD_BY_SHAPE[$item->shape] ?? null;
        $key = $field !== null && $item->{$field} !== null ? Money::normalize((string) $item->{$field}, self::SCALE) : null;

        return json_encode([
            $item->material_master_id,
            $item->material_name,
            $item->shape,
            $key,
            strtoupper(trim($currency)),
            $context->dateString(),
            $year,
            $month,
        ], JSON_THROW_ON_ERROR);
    }

    /**
     * Batch-compute the `summarize(...)['total']` history indicator for every PR item in a single SQL pass,
     * preserving exact BCMath parity and distinct PO counts while eliminating N+1 queries on Inter-Supplier.
     *
     * @param  Collection<int, PrItem>  $prItems
     * @return array<string, array<string, mixed>>
     */
    public function summarizeForPrItems(
        Collection $prItems,
        string $currency,
        EvaluationContext $context,
        ?int $year = null,
        ?int $month = null,
        ?HistoricalReferencePriceService $shareBenchmarkWith = null,
    ): array {
        $currency = $this->currency($currency);
        if ($prItems->isEmpty()) {
            return [];
        }

        $specs = [];
        foreach ($prItems as $item) {
            if (! $item instanceof PrItem) {
                continue;
            }
            $memoKey = self::prItemSummaryMemoKey($item, $currency, $context, $year, $month);
            if (isset($specs[$memoKey])) {
                continue;
            }
            $field = MaterialReferencePrice::DIMENSION_FIELD_BY_SHAPE[$item->shape] ?? null;
            $key = $field !== null && $item->{$field} !== null ? Money::normalize((string) $item->{$field}, self::SCALE) : null;
            $specs[$memoKey] = [
                'master_id' => $item->material_master_id ? (int) $item->material_master_id : null,
                'name' => (string) ($item->material_name ?? ''),
                'shape' => $item->shape !== null && $item->shape !== '' ? (string) $item->shape : null,
                'field' => $field,
                'key' => $key,
            ];
        }

        if ($specs === []) {
            return [];
        }

        $query = $this->eligibleLines([
            'year' => $year,
            'month' => $month,
        ]);

        $hasUnrestrictedSpec = false;
        foreach ($specs as $spec) {
            if ($spec['master_id'] === null && $spec['name'] === '' && $spec['shape'] === null) {
                $hasUnrestrictedSpec = true;
                break;
            }
        }

        if (! $hasUnrestrictedSpec) {
            $query->where(function ($outer) use ($specs): void {
                foreach ($specs as $spec) {
                    $outer->orWhere(function ($branch) use ($spec): void {
                        if ($spec['master_id'] !== null || $spec['name'] !== '') {
                            $branch->where(function ($material) use ($spec): void {
                                if ($spec['master_id'] !== null) {
                                    $material->orWhere('pi.material_master_id', $spec['master_id']);
                                }
                                if ($spec['name'] !== '') {
                                    $material->orWhere('pi.material_name', $spec['name']);
                                }
                            });
                        }
                        if ($spec['shape'] !== null) {
                            $branch->where('pi.shape', $spec['shape']);
                            if ($spec['field'] !== null && $spec['key'] !== null) {
                                $specSql = "COALESCE(qi.available_{$spec['field']}, pi.{$spec['field']})";
                                $branch->whereRaw("{$specSql} >= ?", [$spec['key']])
                                    ->whereRaw("{$specSql} <= ?", [$spec['key']]);
                            }
                        }
                    });
                }
            });
        }

        $rows = $query
            ->select([
                'pi.material_master_id',
                'pi.material_name',
                'pi.shape',
                'q.currency',
                'po.id as po_id',
            ])
            ->selectRaw('COALESCE(qi.available_thickness, pi.thickness) as spec_thickness')
            ->selectRaw('COALESCE(qi.available_d_outer, pi.d_outer) as spec_d_outer')
            ->selectRaw(self::PRICE.' as price_per_kg')
            ->selectRaw(self::KG.' as kg')
            ->get()
            ->map(static function (object $row): object {
                $row->source_type = 'portal_po';
                $row->po_key = 'portal:'.(int) $row->po_id;

                return $row;
            });

        $benchDateFilter = $shareBenchmarkWith === null
            ? ['year' => $year, 'month' => $month]
            : [];
        $benchQuery = $this->eligibleBenchmarkLines($benchDateFilter);

        $masterIds = array_values(array_unique(array_filter(array_column($specs, 'master_id'))));
        $lowerNames = array_values(array_unique(array_filter(array_map(
            static fn (array $s): string => mb_strtolower($s['name']),
            $specs
        ))));
        if (! $hasUnrestrictedSpec) {
            $benchQuery->where(function (Builder $outer) use ($masterIds, $lowerNames): void {
                if ($masterIds !== []) {
                    $outer->orWhereIn('hbl.material_master_id', $masterIds);
                }
                if ($lowerNames !== []) {
                    $outer->orWhereIn(DB::raw('LOWER(mm.material_code)'), $lowerNames);
                }
            });
        }

        $benchRows = $benchQuery
            ->selectRaw("'imported' as source_type")
            ->addSelect([
                'hbl.id as benchmark_line_id',
                'hbl.po_number_normalized',
                'hbl.po_number',
                'hbl.po_datetime_utc as po_created_at',
                'hbl.po_year',
                'hbl.currency',
                'hbl.pr_number',
                'hbl.material_master_id',
                'mm.material_code as material_name',
                'hbl.shape',
                'hbl.price_per_kg',
                'hbl.ordered_weight_kg as kg',
                'hbl.key_dimension as raw_dimension',
                'hbl.rounded_dimension',
            ])
            ->selectRaw('NULL as quotation_item_id')
            ->selectRaw('NULL as po_id')
            ->selectRaw('NULL as pr_id')
            ->selectRaw("COALESCE(NULLIF(TRIM(supplier_profile.company_name), ''), supplier.name, hbl.supplier_name) as supplier_name")
            ->selectRaw("CASE WHEN hbl.shape = 'Flat' THEN hbl.key_dimension ELSE NULL END as spec_thickness")
            ->selectRaw("CASE WHEN hbl.shape IN ('Round', 'Hollow') THEN hbl.key_dimension ELSE NULL END as spec_d_outer")
            ->get()
            ->map(static function (object $row): object {
                $row->po_key = 'import:'.(string) $row->po_number_normalized;

                return $row;
            });

        if ($shareBenchmarkWith !== null) {
            $shareBenchmarkWith->seedSharedImportedBenchmarkLines($benchRows, $masterIds);
        }

        if ($shareBenchmarkWith !== null && ($year !== null || $month !== null)) {
            $benchRows = $benchRows->filter(static function (object $row) use ($year, $month): bool {
                $localAt = $row->po_created_at
                    ? BusinessTime::toBusiness(Carbon::parse((string) $row->po_created_at, 'UTC'))
                    : null;
                if ($localAt === null) {
                    return false;
                }
                if ($year !== null && (int) $localAt->year !== $year) {
                    return false;
                }
                if ($month !== null && (int) $localAt->month !== $month) {
                    return false;
                }

                return true;
            })->values();
        }

        $allRows = $rows->concat($benchRows);

        $results = [];
        foreach ($specs as $memoKey => $spec) {
            $byCurrency = [];
            foreach ($allRows as $row) {
                if ($spec['master_id'] !== null || $spec['name'] !== '') {
                    $matchedMaterial = ($spec['master_id'] !== null && (int) ($row->material_master_id ?? 0) === $spec['master_id'])
                        || ($spec['name'] !== '' && mb_strtolower((string) ($row->material_name ?? '')) === mb_strtolower($spec['name']));
                    if (! $matchedMaterial) {
                        continue;
                    }
                }
                if ($spec['shape'] !== null) {
                    if (mb_strtolower((string) ($row->shape ?? '')) !== mb_strtolower($spec['shape'])) {
                        continue;
                    }
                    if ($spec['field'] !== null && $spec['key'] !== null) {
                        $rawSpec = $spec['field'] === 'thickness' ? $row->spec_thickness : $row->spec_d_outer;
                        if ($rawSpec === null || bccomp(Money::normalize((string) $rawSpec, self::SCALE), $spec['key'], self::SCALE) !== 0) {
                            continue;
                        }
                    }
                }

                $curr = (string) $row->currency;
                $price = Money::normalize((string) $row->price_per_kg, self::WORK);
                $kg = Money::normalize((string) $row->kg, self::WORK);
                $lineSum = bcmul($price, $kg, self::WORK);

                if (! isset($byCurrency[$curr])) {
                    $byCurrency[$curr] = [
                        'currency' => $curr,
                        'rate_year' => 0,
                        's' => '0',
                        'k' => '0',
                        'n' => 0,
                        'po_ids' => [],
                        'mn' => null,
                        'mx' => null,
                    ];
                }

                $byCurrency[$curr]['s'] = bcadd($byCurrency[$curr]['s'], $lineSum, self::WORK);
                $byCurrency[$curr]['k'] = bcadd($byCurrency[$curr]['k'], $kg, self::WORK);
                $byCurrency[$curr]['n']++;
                $byCurrency[$curr]['po_ids'][(string) $row->po_key] = true;
                $byCurrency[$curr]['mn'] = $byCurrency[$curr]['mn'] === null || bccomp($price, $byCurrency[$curr]['mn'], self::WORK) < 0
                    ? $price
                    : $byCurrency[$curr]['mn'];
                $byCurrency[$curr]['mx'] = $byCurrency[$curr]['mx'] === null || bccomp($price, $byCurrency[$curr]['mx'], self::WORK) > 0
                    ? $price
                    : $byCurrency[$curr]['mx'];
            }

            $currencyRows = [];
            foreach ($byCurrency as $bucket) {
                $currencyRows[] = (object) [
                    'currency' => $bucket['currency'],
                    'rate_year' => 0,
                    's' => $bucket['s'],
                    'k' => $bucket['k'],
                    'n' => $bucket['n'],
                    'pos' => count($bucket['po_ids']),
                    'mn' => $bucket['mn'],
                    'mx' => $bucket['mx'],
                ];
            }

            $results[$memoKey] = $this->combine($currencyRows, $currency, $context);
        }

        return $results;
    }

    /**
     * Exact BCMath line-level aggregation when an analysis-currency price/kg bound is active.
     *
     * @return array{currency: string, evaluation_date: string, periods: list<array<string, mixed>>, total: array<string, mixed>, rates: array<string, array{rate: ?string, valid_from: ?string}>}
     */
    private function summarizeWithPriceBounds(
        array $filter,
        string $currency,
        EvaluationContext $context,
        string $period,
        bool $annualRates,
        ?string $priceMin,
        ?string $priceMax
    ): array {
        $supplierFilter = $this->resolveSupplierFilter($filter);
        $portalPeriodExpr = $this->periodExpression($period, 'po.created_at');
        $portalRateYearExpr = $annualRates ? $this->periodExpression('year', 'po.created_at') : 'NULL';

        $portalRows = $supplierFilter?->isExternal()
            ? collect()
            : $this->eligibleLines($filter)
                ->selectRaw("{$portalPeriodExpr} as period_key")
                ->selectRaw('q.currency as currency')
                ->selectRaw($portalRateYearExpr.' as rate_year')
                ->selectRaw('po.id as po_key')
                ->selectRaw("'portal' as po_source")
                ->selectRaw(self::PRICE.' as price_per_kg')
                ->selectRaw(self::KG.' as kg')
                ->orderByRaw($portalPeriodExpr)
                ->get();

        $benchPeriodExpr = $this->periodExpression($period, 'hbl.po_datetime_utc');
        $benchRateYearExpr = $annualRates ? $this->periodExpression('year', 'hbl.po_datetime_utc') : 'NULL';

        $benchmarkRows = $this->eligibleBenchmarkLines($filter)
            ->selectRaw("{$benchPeriodExpr} as period_key")
            ->selectRaw('hbl.currency as currency')
            ->selectRaw($benchRateYearExpr.' as rate_year')
            ->selectRaw('hbl.po_number_normalized as po_key')
            ->selectRaw("'import' as po_source")
            ->selectRaw('hbl.price_per_kg as price_per_kg')
            ->selectRaw('hbl.ordered_weight_kg as kg')
            ->orderByRaw($benchPeriodExpr)
            ->get();

        $rows = $portalRows->concat($benchmarkRows);

        $newBucket = static fn (): array => [
            'sum' => '0',
            'kg' => '0',
            'lines' => 0,
            'po_ids' => [],
            'best' => null,
            'highest' => null,
            'excluded' => ['lines' => 0, 'kg' => '0.0000', 'currencies' => []],
        ];
        $finalizeBucket = static function (array $bucket): array {
            $hasHistory = bccomp($bucket['kg'], '0', self::WORK) > 0;

            return [
                'weighted_average' => $hasHistory ? Money::normalize(bcdiv($bucket['sum'], $bucket['kg'], self::WORK), self::SCALE) : null,
                'best' => $bucket['best'] === null ? null : Money::normalize($bucket['best'], self::SCALE),
                'highest' => $bucket['highest'] === null ? null : Money::normalize($bucket['highest'], self::SCALE),
                'line_count' => $bucket['lines'],
                'po_count' => count($bucket['po_ids']),
                'total_kg' => Money::normalize($bucket['kg'], self::SCALE),
                'excluded' => [
                    'lines' => $bucket['excluded']['lines'],
                    'kg' => Money::normalize($bucket['excluded']['kg'], self::SCALE),
                    'currencies' => array_values(array_unique($bucket['excluded']['currencies'])),
                ],
            ];
        };

        $periodBuckets = [];
        $totalBucket = $newBucket();
        $seenCurrencies = [];

        foreach ($rows as $row) {
            $pKey = (string) $row->period_key;
            $seenCurrencies[] = (string) $row->currency;
            $year = ($row->rate_year ?? 0) ? (int) $row->rate_year : null;
            $price = Money::normalize((string) $row->price_per_kg, self::SCALE);
            $kg = Money::normalize((string) $row->kg, self::SCALE);
            $converted = $this->convert($price, (string) $row->currency, $currency, $context, $year);

            if ($converted === null) {
                $periodBuckets[$pKey] ??= $newBucket();
                $periodBuckets[$pKey]['excluded']['lines']++;
                $periodBuckets[$pKey]['excluded']['kg'] = bcadd($periodBuckets[$pKey]['excluded']['kg'], $kg, self::WORK);
                $periodBuckets[$pKey]['excluded']['currencies'][] = (string) $row->currency;

                $totalBucket['excluded']['lines']++;
                $totalBucket['excluded']['kg'] = bcadd($totalBucket['excluded']['kg'], $kg, self::WORK);
                $totalBucket['excluded']['currencies'][] = (string) $row->currency;

                continue;
            }

            if (! $this->convertedPriceMatchesBounds($converted, $priceMin, $priceMax)) {
                continue;
            }

            $lineSum = bcmul($converted, $kg, self::WORK);
            $poKey = ((string) $row->po_source).':'.((string) $row->po_key);

            $periodBuckets[$pKey] ??= $newBucket();
            foreach ([&$periodBuckets[$pKey], &$totalBucket] as &$bucket) {
                $bucket['sum'] = bcadd($bucket['sum'], $lineSum, self::WORK);
                $bucket['kg'] = bcadd($bucket['kg'], $kg, self::WORK);
                $bucket['lines']++;
                $bucket['po_ids'][$poKey] = true;
                $bucket['best'] = $bucket['best'] === null || bccomp($converted, $bucket['best'], self::WORK) < 0 ? $converted : $bucket['best'];
                $bucket['highest'] = $bucket['highest'] === null || bccomp($converted, $bucket['highest'], self::WORK) > 0 ? $converted : $bucket['highest'];
            }
            unset($bucket);
        }

        ksort($periodBuckets);
        $periods = [];
        foreach ($periodBuckets as $pKey => $bucket) {
            if ($bucket['lines'] === 0 && $bucket['excluded']['lines'] === 0) {
                continue;
            }
            $periods[] = ['period' => (string) $pKey, ...$finalizeBucket($bucket)];
        }

        return [
            'currency' => $currency,
            'evaluation_date' => $context->dateString(),
            'periods' => $periods,
            'total' => $finalizeBucket($totalBucket),
            'rates' => $annualRates ? app(AnnualExchangeRateResolver::class)->metadata() : $this->ratesUsed(array_merge($seenCurrencies, [$currency]), $context),
        ];
    }

    /**
     * Individual eligible lines (oldest PO first by default, or newest PO first
     * when $filter['sort_direction'] === 'desc') with the price converted to
     * the target currency at the evaluation date (null when unavailable).
     *
     * @return array{rows: list<array<string, mixed>>, total: int}
     */
    public function lines(array $filter, string $currency, EvaluationContext $context, int $page = 1, int $perPage = 50, bool $annualRates = false, ?int $offsetOverride = null): array
    {
        $currency = $this->currency($currency);
        [$priceMin, $priceMax] = $this->priceBounds($filter);
        $direction = self::normalizeChangeDirection($filter['change_direction'] ?? null);
        $sortDirection = strtolower(trim((string) ($filter['sort_direction'] ?? 'asc'))) === 'desc' ? 'desc' : 'asc';
        $requiresFullScan = $priceMin !== null || $priceMax !== null || $direction !== null || $sortDirection === 'desc';

        $supplierFilter = $this->resolveSupplierFilter($filter);

        $portalQuery = $this->eligibleLines($filter)
            ->leftJoin('users as supplier', 'supplier.id', '=', 'po.supplier_id')
            ->leftJoin('suppliers as supplier_profile', 'supplier_profile.user_id', '=', 'supplier.id')
            ->leftJoin('purchase_requisitions as pr', 'pr.id', '=', 'pi.pr_id')
            ->selectRaw("'portal_po' as source_type")
            ->selectRaw('qi.id as quotation_item_id')
            ->selectRaw('NULL as benchmark_line_id')
            ->selectRaw('po.id as po_id')
            ->addSelect([
                'po.po_number',
                'po.status as po_status',
                'po.created_at as po_created_at',
                'q.currency',
                'pr.id as pr_id',
                'pr.pr_number',
                'pi.material_name',
                'pi.shape',
            ])
            ->selectRaw('COALESCE(qi.available_thickness, pi.thickness) as effective_thickness')
            ->selectRaw('COALESCE(qi.available_d_outer, pi.d_outer) as effective_d_outer')
            // PUR-03: company name, login name as fallback.
            ->selectRaw("COALESCE(NULLIF(TRIM(supplier_profile.company_name), ''), supplier.name) as supplier_name")
            ->selectRaw(self::PRICE.' as price_per_kg')
            ->selectRaw(self::KG.' as kg')
            ->selectRaw('qi.id as tie_id');

        $benchmarkQuery = $this->eligibleBenchmarkLines($filter)
            ->selectRaw("'imported' as source_type")
            ->selectRaw('NULL as quotation_item_id')
            ->selectRaw('hbl.id as benchmark_line_id')
            ->selectRaw('NULL as po_id')
            ->selectRaw('hbl.po_number as po_number')
            ->selectRaw('NULL as po_status')
            ->selectRaw('hbl.po_datetime_utc as po_created_at')
            ->selectRaw('hbl.currency as currency')
            ->selectRaw('NULL as pr_id')
            ->selectRaw('hbl.pr_number as pr_number')
            ->selectRaw('mm.material_code as material_name')
            ->selectRaw('hbl.shape as shape')
            ->selectRaw("CASE WHEN hbl.shape = 'Flat' THEN hbl.key_dimension ELSE NULL END as effective_thickness")
            ->selectRaw("CASE WHEN hbl.shape IN ('Round', 'Hollow') THEN hbl.key_dimension ELSE NULL END as effective_d_outer")
            ->selectRaw("COALESCE(NULLIF(TRIM(supplier_profile.company_name), ''), supplier.name, hbl.supplier_name) as supplier_name")
            ->selectRaw('hbl.price_per_kg as price_per_kg')
            ->selectRaw('hbl.ordered_weight_kg as kg')
            ->selectRaw('hbl.id as tie_id');

        $sourceUnion = $supplierFilter?->isExternal()
            ? $benchmarkQuery
            : $portalQuery->unionAll($benchmarkQuery);

        $baseUnion = DB::query()->fromSub($sourceUnion, 'combined_history_lines');
        $orderedQuery = (clone $baseUnion)
            ->orderBy('po_created_at')
            ->orderByRaw("CASE WHEN source_type = 'portal_po' THEN 0 ELSE 1 END")
            ->orderBy('po_id')
            ->orderBy('tie_id');

        $offset = $offsetOverride !== null ? max(0, $offsetOverride) : (max(1, $page) - 1) * $perPage;
        $activeRules = ReferencePriceRule::query()
            ->active()
            ->orderBy('sort_order')
            ->orderBy('dimension_min')
            ->get();

        if ($requiresFullScan) {
            $rows = $orderedQuery->get();
            $previousByMaterial = [];
            $mapped = [];

            foreach ($rows as $row) {
                $line = $this->mapLine($row, $currency, $context, $annualRates, $activeRules);
                if (! $this->convertedPriceMatchesBounds($line['converted_price_per_kg'], $priceMin, $priceMax)) {
                    continue;
                }
                $materialKey = ($line['material_name'] ?? '').'|'.($line['shape'] ?? '');
                $previous = $previousByMaterial[$materialKey] ?? null;
                $current = $line['converted_price_per_kg'];
                $line['change_pct'] = $previous !== null && $current !== null && bccomp($previous, '0', self::SCALE) > 0
                    ? (float) Money::normalize(bcmul(bcdiv(bcsub($current, $previous, self::WORK), $previous, self::WORK), '100', self::WORK), 2)
                    : null;
                if ($current !== null) {
                    $previousByMaterial[$materialKey] = $current;
                }

                if (self::matchesChangeDirection($line['change_pct'], $direction)) {
                    $mapped[] = $line;
                }
            }

            if ($sortDirection === 'desc') {
                $mapped = array_reverse($mapped);
            }

            return [
                'total' => count($mapped),
                'rows' => array_slice($mapped, $offset, $perPage),
            ];
        }

        $total = (clone $baseUnion)->count();
        if ($offset >= $total) {
            return [
                'total' => $total,
                'rows' => [],
            ];
        }
        // One extra preceding row lets the first row of a page report its
        // change against the previous line across the page boundary.
        $start = max(0, $offset - 1);
        $rows = $orderedQuery
            ->offset($start)
            ->limit($perPage + ($offset - $start))
            ->get();

        $previousByMaterial = [];
        $mapped = $rows->map(function ($row) use ($currency, $context, $annualRates, $activeRules, &$previousByMaterial): array {
            $line = $this->mapLine($row, $currency, $context, $annualRates, $activeRules);
            $materialKey = ($line['material_name'] ?? '').'|'.($line['shape'] ?? '');
            $previous = $previousByMaterial[$materialKey] ?? null;
            $current = $line['converted_price_per_kg'];
            $line['change_pct'] = $previous !== null && $current !== null && bccomp($previous, '0', self::SCALE) > 0
                ? (float) Money::normalize(bcmul(bcdiv(bcsub($current, $previous, self::WORK), $previous, self::WORK), '100', self::WORK), 2)
                : null;
            if ($current !== null) {
                $previousByMaterial[$materialKey] = $current;
            }

            return $line;
        })->all();

        return [
            'total' => $total,
            'rows' => array_slice($mapped, $offset - $start),
        ];
    }

    public static function normalizeChangeDirection(mixed $value): ?string
    {
        if (! is_string($value)) {
            return null;
        }
        $clean = strtolower(trim($value));

        return in_array($clean, ['increased', 'decreased', 'unchanged'], true) ? $clean : null;
    }

    public static function matchesChangeDirection(?float $changePct, ?string $direction): bool
    {
        return match ($direction) {
            'increased' => $changePct !== null && $changePct > 0.0,
            'decreased' => $changePct !== null && $changePct < 0.0,
            'unchanged' => $changePct !== null && abs($changePct) < 0.000001,
            default => true,
        };
    }

    /**
     * @return array{0: ?string, 1: ?string}
     */
    private function priceBounds(array $filter): array
    {
        $min = isset($filter['price_min']) && $filter['price_min'] !== '' && $filter['price_min'] !== null && is_numeric($filter['price_min']) && (float) $filter['price_min'] >= 0
            ? Money::normalize((string) $filter['price_min'], self::SCALE)
            : null;
        $max = isset($filter['price_max']) && $filter['price_max'] !== '' && $filter['price_max'] !== null && is_numeric($filter['price_max']) && (float) $filter['price_max'] >= 0
            ? Money::normalize((string) $filter['price_max'], self::SCALE)
            : null;
        if ($min !== null && $max !== null && bccomp($min, $max, self::SCALE) > 0) {
            [$min, $max] = [$max, $min];
        }

        return [$min, $max];
    }

    private function convertedPriceMatchesBounds(?string $converted, ?string $min, ?string $max): bool
    {
        if ($min === null && $max === null) {
            return true;
        }
        if ($converted === null) {
            return false;
        }
        $normalized = Money::normalize($converted, self::SCALE);
        if ($min !== null && bccomp($normalized, $min, self::SCALE) < 0) {
            return false;
        }
        if ($max !== null && bccomp($normalized, $max, self::SCALE) > 0) {
            return false;
        }

        return true;
    }

    /**
     * @param  iterable<int, ReferencePriceRule>|null  $activeRules
     * @return array<string, mixed>
     */
    private function mapLine(object $row, string $currency, EvaluationContext $context, bool $annualRates = false, ?iterable $activeRules = null): array
    {
        $price = Money::normalize((string) $row->price_per_kg, self::SCALE);
        $kg = Money::normalize((string) $row->kg, self::SCALE);
        $year = $annualRates ? app(AnnualExchangeRateResolver::class)->year($row->po_created_at) : null;
        $converted = $this->convert($price, $row->currency, $currency, $context, $year);
        $classification = ReferencePriceRule::resolveDimensionClassification(
            $row->shape ?? null,
            $row->effective_thickness ?? null,
            $row->effective_d_outer ?? null,
            $activeRules
        );

        $sourceType = (string) ($row->source_type ?? 'portal_po');
        $isImported = $sourceType === 'imported';
        $poId = $row->po_id === null ? null : (int) $row->po_id;
        $quotationItemId = $row->quotation_item_id === null ? null : (int) $row->quotation_item_id;
        $benchmarkLineId = ($row->benchmark_line_id ?? null) === null ? null : (int) $row->benchmark_line_id;

        return [
            'source_type' => $sourceType,
            'row_key' => $isImported ? 'imp-'.((int) $benchmarkLineId) : 'po-'.((int) $poId).'-'.((int) $quotationItemId),
            'quotation_item_id' => $quotationItemId,
            'benchmark_line_id' => $benchmarkLineId,
            'po_id' => $poId,
            'po_number' => $row->po_number,
            'po_status' => $row->po_status ?? null,
            'po_created_at' => $row->po_created_at,
            'currency' => $row->currency,
            'supplier' => $row->supplier_name,
            'pr_id' => $row->pr_id === null ? null : (int) $row->pr_id,
            'pr_number' => $row->pr_number,
            'material_name' => $row->material_name ?? '-',
            'shape' => $classification['shape'] ?? ($row->shape ?? null),
            'key_dimension' => $classification['key_dimension'],
            'dimension_display' => $classification['dimension_display'],
            'range_classification' => $classification['range_classification'],
            'category_key' => $classification['category_key'],
            'category_name' => $classification['category_name'],
            'price_per_kg' => $price,
            'kg' => $kg,
            'converted_price_per_kg' => $converted === null ? null : Money::normalize($converted, self::SCALE),
            'converted_total' => $converted === null ? null : Money::normalize(bcmul($converted, $kg, self::WORK), self::SCALE),
            ...($annualRates ? ['rate_year' => $year] : []),
        ];
    }

    /**
     * amount (in $from) expressed in $to at the evaluation date, unrounded at
     * working scale; null when either benchmark rate is unavailable.
     */
    public function convert(string $amount, string $from, string $to, EvaluationContext $context, ?int $annualYear = null): ?string
    {
        if ($annualYear !== null) {
            return app(AnnualExchangeRateResolver::class)->convert($amount, $from, $to, $annualYear, self::WORK);
        }
        // Same currency is the identity: no benchmark rate is needed.
        if (strtoupper($from) === strtoupper($to)) {
            return Money::normalize($amount, self::WORK);
        }

        $fromRate = $this->rates->rateAsOf($from, $context->dateString());
        $toRate = $this->rates->rateAsOf($to, $context->dateString());
        if ($fromRate === null || $toRate === null) {
            return null;
        }

        return bcdiv(bcmul(Money::normalize($amount, self::WORK), $fromRate->rate, self::WORK), $toRate->rate, self::WORK);
    }

    public function eligibleLines(array $filter): Builder
    {
        $query = DB::table('po_quotations as pq')
            ->join('purchase_orders as po', 'po.id', '=', 'pq.po_id')
            ->join('quotations as q', 'q.id', '=', 'pq.quotation_id')
            ->join('quotation_items as qi', 'qi.quotation_id', '=', 'q.id')
            ->join('pr_items as pi', 'pi.id', '=', 'qi.pr_item_id')
            ->leftJoin('pr_item_awards as a', function ($join): void {
                $join->on('a.quotation_item_id', '=', 'qi.id')->on('a.purchase_order_id', '=', 'po.id');
            })
            ->whereNull('po.deleted_at')
            ->where('po.status', '<>', 'cancelled')
            ->whereNull('q.deleted_at')
            ->where(fn ($available) => $available->whereNull('qi.is_available')->orWhere('qi.is_available', true))
            // The award line of this PO, or every line of a legacy PO without awards.
            ->where(fn ($line) => $line->whereNotNull('a.id')->orWhereNotExists(fn ($awards) => $awards
                ->selectRaw('1')->from('pr_item_awards as po_awards')->whereColumn('po_awards.purchase_order_id', 'po.id')))
            ->whereRaw('('.self::PRICE.') > 0')
            ->whereRaw('('.self::KG.') > 0');

        if (! empty($filter['materials']) && is_array($filter['materials'])) {
            $min = $filter['key_min'] ?? null;
            $max = $filter['key_max'] ?? null;
            $query->where(function ($outer) use ($filter, $min, $max): void {
                foreach ($filter['materials'] as $spec) {
                    $outer->orWhere(function ($branch) use ($spec, $min, $max): void {
                        $branch->where(function ($material) use ($spec): void {
                            if (! empty($spec['master_id'])) {
                                $material->orWhere('pi.material_master_id', (int) $spec['master_id']);
                            }
                            if (! empty($spec['name'])) {
                                $material->orWhere('pi.material_name', (string) $spec['name']);
                            }
                        });

                        $shape = $spec['shape'] ?? null;
                        if ($shape !== null && $shape !== '') {
                            $branch->where('pi.shape', $shape);
                            $field = MaterialReferencePrice::DIMENSION_FIELD_BY_SHAPE[$shape] ?? null;
                            if ($field !== null && ($min !== null || $max !== null)) {
                                $specSql = "COALESCE(qi.available_{$field}, pi.{$field})";
                                if ($min !== null) {
                                    $branch->whereRaw("{$specSql} >= ?", [(string) $min]);
                                }
                                if ($max !== null) {
                                    $branch->whereRaw("{$specSql} <= ?", [(string) $max]);
                                }
                            }
                        } elseif (array_key_exists('shape', $spec) && $spec['shape'] === null) {
                            $branch->whereNull('pi.shape');
                        }
                    });
                }
            });
        } else {
            if (! empty($filter['material_master_id']) || ! empty($filter['material_name'])) {
                $query->where(function ($material) use ($filter): void {
                    if (! empty($filter['material_master_id'])) {
                        $material->orWhere('pi.material_master_id', (int) $filter['material_master_id']);
                    }
                    if (! empty($filter['material_name'])) {
                        $material->orWhere('pi.material_name', (string) $filter['material_name']);
                    }
                });
            }

            if (! empty($filter['shape'])) {
                $query->where('pi.shape', $filter['shape']);
                $field = MaterialReferencePrice::DIMENSION_FIELD_BY_SHAPE[$filter['shape']] ?? null;
                $min = $filter['key_min'] ?? null;
                $max = $filter['key_max'] ?? null;
                if ($field !== null && ($min !== null || $max !== null)) {
                    // Decision 18: one key dimension per shape (Hollow ignores the
                    // inner diameter). Legacy rows without the offered value use the PR value.
                    $spec = "COALESCE(qi.available_{$field}, pi.{$field})";
                    if ($min !== null) {
                        $query->whereRaw("{$spec} >= ?", [(string) $min]);
                    }
                    if ($max !== null) {
                        $query->whereRaw("{$spec} <= ?", [(string) $max]);
                    }
                }
            }

            // Opt-in (Price Comparison history): a material recorded without a shape is its own
            // choice. Without this flag an empty shape keeps meaning "any shape".
            if (empty($filter['shape']) && ! empty($filter['shape_is_null'])) {
                $query->whereNull('pi.shape');
            }
        }

        if (! empty($filter['category_ranges']) && is_array($filter['category_ranges'])) {
            $ranges = array_values(array_filter(
                $filter['category_ranges'],
                static fn ($r): bool => is_array($r) && isset($r['min'], $r['max'])
            ));
            if ($ranges !== []) {
                $query->where(function ($catQuery) use ($ranges): void {
                    $catQuery->where(function ($flat) use ($ranges): void {
                        $flat->where('pi.shape', 'Flat')
                            ->whereRaw('COALESCE(qi.available_thickness, pi.thickness) > 0')
                            ->where(function ($bounds) use ($ranges): void {
                                foreach ($ranges as $range) {
                                    $bounds->orWhereRaw(
                                        'CEIL(COALESCE(qi.available_thickness, pi.thickness)) BETWEEN ? AND ?',
                                        [(int) $range['min'], (int) $range['max']]
                                    );
                                }
                            });
                    })->orWhere(function ($cyl) use ($ranges): void {
                        $cyl->whereIn('pi.shape', ['Round', 'Hollow'])
                            ->whereRaw('COALESCE(qi.available_d_outer, pi.d_outer) > 0')
                            ->where(function ($bounds) use ($ranges): void {
                                foreach ($ranges as $range) {
                                    $bounds->orWhereRaw(
                                        'CEIL(COALESCE(qi.available_d_outer, pi.d_outer)) BETWEEN ? AND ?',
                                        [(int) $range['min'], (int) $range['max']]
                                    );
                                }
                            });
                    });
                });
            }
        }

        if (! empty($filter['source_currencies']) && is_array($filter['source_currencies'])) {
            $currencies = array_values(array_filter(array_map(
                static fn ($c): string => strtoupper(trim((string) $c)),
                $filter['source_currencies']
            )));
            if ($currencies !== []) {
                $query->whereIn('q.currency', $currencies);
            }
        }

        if (! empty($filter['document_search'])) {
            $rawDoc = trim((string) $filter['document_search']);
            if ($rawDoc !== '') {
                $like = '%'.addcslashes($rawDoc, '\\%_').'%';
                $query->where(function ($docQuery) use ($like): void {
                    $docQuery->where('po.po_number', 'like', $like)
                        ->orWhereExists(function ($prExists) use ($like): void {
                            $prExists->selectRaw('1')
                                ->from('purchase_requisitions as pr_doc_search')
                                ->whereColumn('pr_doc_search.id', 'pi.pr_id')
                                ->where('pr_doc_search.pr_number', 'like', $like);
                        });
                });
            }
        }

        // Column-scoped document filters (Supporting Data Filter Row): PO number and PR number separately.
        $rawPoSearch = trim((string) ($filter['po_search'] ?? ''));
        if ($rawPoSearch !== '') {
            $query->where('po.po_number', 'like', '%'.addcslashes($rawPoSearch, '\\%_').'%');
        }
        $rawPrSearch = trim((string) ($filter['pr_search'] ?? ''));
        if ($rawPrSearch !== '') {
            $prLike = '%'.addcslashes($rawPrSearch, '\\%_').'%';
            $query->whereExists(function ($prExists) use ($prLike): void {
                $prExists->selectRaw('1')
                    ->from('purchase_requisitions as pr_col_search')
                    ->whereColumn('pr_col_search.id', 'pi.pr_id')
                    ->where('pr_col_search.pr_number', 'like', $prLike);
            });
        }

        $supplierFilter = $this->resolveSupplierFilter($filter);
        if ($supplierFilter?->isPortal()) {
            $query->where('po.supplier_id', $supplierFilter->userId);
        } elseif ($supplierFilter?->isExternal()) {
            $query->whereRaw('1 = 0');
        } elseif (! empty($filter['supplier_id'])) {
            $query->where('po.supplier_id', (int) $filter['supplier_id']);
        }
        if (! empty($filter['po_status']) && $filter['po_status'] !== 'all') {
            $query->where('po.status', (string) $filter['po_status']);
        }
        if (! empty($filter['search'])) {
            $term = '%'.trim((string) $filter['search']).'%';
            $query->where(function ($searchQuery) use ($term): void {
                $searchQuery->where('pi.material_name', 'like', $term)
                    ->orWhere('po.po_number', 'like', $term);
            });
        }
        $this->applyDateWindowFilters($query, $filter, 'po.created_at');

        return $query;
    }

    public function eligibleBenchmarkLines(array $filter): Builder
    {
        $poNumberExpr = HistoricalBenchmarkLine::sqlNormalizedPoNumberExpression('active_po.po_number');

        $query = DB::table('historical_benchmark_lines as hbl')
            ->join('material_masters as mm', 'mm.id', '=', 'hbl.material_master_id')
            ->leftJoin('users as supplier', 'supplier.id', '=', 'hbl.supplier_id')
            ->leftJoin('suppliers as supplier_profile', 'supplier_profile.user_id', '=', 'supplier.id')
            ->where('hbl.price_per_kg', '>', 0)
            ->where('hbl.ordered_weight_kg', '>', 0)
            ->whereNotExists(function (Builder $poExists) use ($poNumberExpr): void {
                $poExists->selectRaw('1')
                    ->from('purchase_orders as active_po')
                    ->whereNull('active_po.deleted_at')
                    ->where('active_po.status', '<>', 'cancelled')
                    ->whereRaw("{$poNumberExpr} = hbl.po_number_normalized");
            });

        if (! empty($filter['materials']) && is_array($filter['materials'])) {
            $min = $filter['key_min'] ?? null;
            $max = $filter['key_max'] ?? null;
            $query->where(function (Builder $outer) use ($filter, $min, $max): void {
                foreach ($filter['materials'] as $spec) {
                    $outer->orWhere(function (Builder $branch) use ($spec, $min, $max): void {
                        $branch->where(function (Builder $material) use ($spec): void {
                            if (! empty($spec['master_id'])) {
                                $material->orWhere('hbl.material_master_id', (int) $spec['master_id']);
                            }
                            if (! empty($spec['name'])) {
                                $material->orWhere('mm.material_code', (string) $spec['name']);
                            }
                        });

                        $shape = $spec['shape'] ?? null;
                        if ($shape !== null && $shape !== '') {
                            $branch->where('hbl.shape', $shape);
                            $field = MaterialReferencePrice::DIMENSION_FIELD_BY_SHAPE[$shape] ?? null;
                            if ($field !== null && ($min !== null || $max !== null)) {
                                if ($min !== null) {
                                    $branch->where('hbl.key_dimension', '>=', (string) $min);
                                }
                                if ($max !== null) {
                                    $branch->where('hbl.key_dimension', '<=', (string) $max);
                                }
                            }
                        } elseif (array_key_exists('shape', $spec) && $spec['shape'] === null) {
                            $branch->whereNull('hbl.shape');
                        }
                    });
                }
            });
        } else {
            if (! empty($filter['material_master_id']) || ! empty($filter['material_name'])) {
                $query->where(function (Builder $material) use ($filter): void {
                    if (! empty($filter['material_master_id'])) {
                        $material->orWhere('hbl.material_master_id', (int) $filter['material_master_id']);
                    }
                    if (! empty($filter['material_name'])) {
                        $material->orWhere('mm.material_code', (string) $filter['material_name']);
                    }
                });
            }

            if (! empty($filter['shape'])) {
                $query->where('hbl.shape', $filter['shape']);
                $field = MaterialReferencePrice::DIMENSION_FIELD_BY_SHAPE[$filter['shape']] ?? null;
                $min = $filter['key_min'] ?? null;
                $max = $filter['key_max'] ?? null;
                if ($field !== null && ($min !== null || $max !== null)) {
                    if ($min !== null) {
                        $query->where('hbl.key_dimension', '>=', (string) $min);
                    }
                    if ($max !== null) {
                        $query->where('hbl.key_dimension', '<=', (string) $max);
                    }
                }
            }

            if (empty($filter['shape']) && ! empty($filter['shape_is_null'])) {
                $query->whereNull('hbl.shape');
            }
        }

        if (! empty($filter['category_ranges']) && is_array($filter['category_ranges'])) {
            $ranges = array_values(array_filter(
                $filter['category_ranges'],
                static fn ($r): bool => is_array($r) && isset($r['min'], $r['max'])
            ));
            if ($ranges !== []) {
                $query->where(function (Builder $bounds) use ($ranges): void {
                    foreach ($ranges as $range) {
                        $bounds->orWhereBetween('hbl.rounded_dimension', [(int) $range['min'], (int) $range['max']]);
                    }
                });
            }
        }

        if (! empty($filter['source_currencies']) && is_array($filter['source_currencies'])) {
            $currencies = array_values(array_filter(array_map(
                static fn ($c): string => strtoupper(trim((string) $c)),
                $filter['source_currencies']
            )));
            if ($currencies !== []) {
                $query->whereIn('hbl.currency', $currencies);
            }
        }

        if (! empty($filter['document_search'])) {
            $rawDoc = trim((string) $filter['document_search']);
            if ($rawDoc !== '') {
                $escaped = '%'.GridQueryApplier::escapeLike($rawDoc, '!').'%';
                $query->where(function (Builder $docQuery) use ($escaped): void {
                    $docQuery->whereRaw("hbl.po_number LIKE ? ESCAPE '!'", [$escaped])
                        ->orWhereRaw("hbl.pr_number LIKE ? ESCAPE '!'", [$escaped]);
                });
            }
        }

        // Column-scoped document filters (Supporting Data Filter Row): PO number and PR number separately.
        $rawPoSearch = trim((string) ($filter['po_search'] ?? ''));
        if ($rawPoSearch !== '') {
            $query->whereRaw("hbl.po_number LIKE ? ESCAPE '!'", ['%'.GridQueryApplier::escapeLike($rawPoSearch, '!').'%']);
        }
        $rawPrSearch = trim((string) ($filter['pr_search'] ?? ''));
        if ($rawPrSearch !== '') {
            $query->whereRaw("hbl.pr_number LIKE ? ESCAPE '!'", ['%'.GridQueryApplier::escapeLike($rawPrSearch, '!').'%']);
        }

        $supplierFilter = $this->resolveSupplierFilter($filter);
        $normNameExpr = HistoricalBenchmarkLine::sqlNormalizedSupplierNameExpression('hbl.supplier_name');
        if ($supplierFilter?->isExternal()) {
            $query->whereNull('hbl.supplier_id')
                ->whereRaw("{$normNameExpr} = ?", [$supplierFilter->normalizedName]);
        } elseif ($supplierFilter?->isPortal()) {
            $query->where(function (Builder $sub) use ($supplierFilter, $normNameExpr): void {
                $sub->where('hbl.supplier_id', $supplierFilter->userId);
                if ($supplierFilter->normalizedPortalNames !== []) {
                    $sub->orWhere(function (Builder $fallback) use ($supplierFilter, $normNameExpr): void {
                        $fallback->whereNull('hbl.supplier_id')
                            ->whereIn(DB::raw($normNameExpr), $supplierFilter->normalizedPortalNames);
                    });
                }
            });
        } elseif (! empty($filter['supplier_id'])) {
            $query->where('hbl.supplier_id', (int) $filter['supplier_id']);
        }

        if (! empty($filter['po_status']) && ! in_array($filter['po_status'], ['all', 'completed'], true)) {
            // Imported historical benchmarks represent historical completed POs only.
            $query->whereRaw('1 = 0');
        }

        if (! empty($filter['search'])) {
            $escaped = '%'.GridQueryApplier::escapeLike(trim((string) $filter['search']), '!').'%';
            $query->where(function (Builder $searchQuery) use ($escaped): void {
                $searchQuery->whereRaw("mm.material_code LIKE ? ESCAPE '!'", [$escaped])
                    ->orWhereRaw("hbl.material_code_snapshot LIKE ? ESCAPE '!'", [$escaped])
                    ->orWhereRaw("hbl.po_number LIKE ? ESCAPE '!'", [$escaped]);
            });
        }

        $this->applyDateWindowFilters($query, $filter, 'hbl.po_datetime_utc');

        return $query;
    }

    private function resolveSupplierFilter(array $filter): ?HistoricalSupplierFilter
    {
        if (($filter['supplier_filter'] ?? null) instanceof HistoricalSupplierFilter) {
            return $filter['supplier_filter'];
        }

        if (! empty($filter['supplier_id'])) {
            $user = User::query()
                ->select(['id', 'name', 'role'])
                ->with('supplier:id,user_id,company_name')
                ->find((int) $filter['supplier_id']);

            if ($user instanceof User && $user->role === 'supplier') {
                return HistoricalSupplierFilter::portal($user);
            }
        }

        return null;
    }

    private function applyDateWindowFilters(Builder $query, array $filter, string $timestampColumn): void
    {
        if (! empty($filter['date_from'])) {
            $query->where($timestampColumn, '>=', BusinessTime::toStorage($filter['date_from']));
        }
        if (! empty($filter['date_to'])) {
            $query->where($timestampColumn, '<=', BusinessTime::toStorage($filter['date_to']));
        }
        $month = (! empty($filter['month']) && is_numeric($filter['month']) && (int) $filter['month'] >= 1 && (int) $filter['month'] <= 12)
            ? (int) $filter['month']
            : null;
        if (! empty($filter['year']) && is_numeric($filter['year'])) {
            $year = (int) $filter['year'];
            $tz = BusinessTime::tz();
            $start = $month !== null
                ? Carbon::create($year, $month, 1, 0, 0, 0, $tz)->startOfMonth()
                : Carbon::create($year, 1, 1, 0, 0, 0, $tz)->startOfYear();
            $end = $month !== null
                ? Carbon::create($year, $month, 1, 0, 0, 0, $tz)->endOfMonth()
                : Carbon::create($year, 12, 31, 23, 59, 59, $tz)->endOfYear();

            $query->whereBetween($timestampColumn, [
                BusinessTime::toStorage($start),
                BusinessTime::toStorage($end),
            ]);
        } elseif ($month !== null) {
            $offset = (int) BusinessTime::now()->getOffset();
            if (DB::getDriverName() === 'sqlite') {
                $sign = $offset >= 0 ? "+{$offset} seconds" : "{$offset} seconds";
                $query->whereRaw("CAST(strftime('%m', datetime({$timestampColumn}, '{$sign}')) AS INTEGER) = ?", [$month]);
            } else {
                $query->whereRaw("MONTH(DATE_ADD({$timestampColumn}, INTERVAL {$offset} SECOND)) = ?", [$month]);
            }
        }
    }

    /**
     * @param  list<object>  $rows  per-currency aggregates (s, k, n, pos, mn, mx, currency)
     * @return array<string, mixed>
     */
    private function combine(array $rows, string $target, EvaluationContext $context): array
    {
        $sum = '0';
        $kg = '0';
        $lines = 0;
        $pos = 0;
        $best = null;
        $highest = null;
        $excluded = ['lines' => 0, 'kg' => '0.0000', 'currencies' => []];

        foreach ($rows as $row) {
            $year = ($row->rate_year ?? 0) ? (int) $row->rate_year : null;
            $convertedSum = $this->convert((string) $row->s, $row->currency, $target, $context, $year);
            if ($convertedSum === null) {
                $excluded['lines'] += (int) $row->n;
                $excluded['kg'] = Money::normalize(bcadd($excluded['kg'], (string) $row->k, self::WORK), self::SCALE);
                $excluded['currencies'][] = $row->currency;

                continue;
            }
            $sum = bcadd($sum, $convertedSum, self::WORK);
            $kg = bcadd($kg, (string) $row->k, self::WORK);
            $lines += (int) $row->n;
            $pos += (int) $row->pos;
            $low = $this->convert((string) $row->mn, $row->currency, $target, $context, $year);
            $high = $this->convert((string) $row->mx, $row->currency, $target, $context, $year);
            $best = $best === null || bccomp($low, $best, self::WORK) < 0 ? $low : $best;
            $highest = $highest === null || bccomp($high, $highest, self::WORK) > 0 ? $high : $highest;
        }

        $hasHistory = bccomp($kg, '0', self::WORK) > 0;

        return [
            'weighted_average' => $hasHistory ? Money::normalize(bcdiv($sum, $kg, self::WORK), self::SCALE) : null,
            'best' => $best === null ? null : Money::normalize($best, self::SCALE),
            'highest' => $highest === null ? null : Money::normalize($highest, self::SCALE),
            'line_count' => $lines,
            'po_count' => $pos,
            'total_kg' => Money::normalize($kg, self::SCALE),
            'excluded' => $excluded,
        ];
    }

    /**
     * Collapse period rows into one row per currency.
     *
     * @param  list<object>  $rows
     * @return list<object>
     */
    private function totals(array $rows): array
    {
        $byCurrency = [];
        foreach ($rows as $row) {
            $groupKey = $row->currency.'|'.($row->rate_year ?? 0);
            $current = $byCurrency[$groupKey] ?? (object) ['currency' => $row->currency, 'rate_year' => $row->rate_year ?? 0, 's' => '0', 'k' => '0', 'n' => 0, 'pos' => 0, 'mn' => null, 'mx' => null];
            $current->s = bcadd($current->s, (string) $row->s, self::WORK);
            $current->k = bcadd($current->k, (string) $row->k, self::WORK);
            $current->n += (int) $row->n;
            $current->pos += (int) $row->pos;
            $current->mn = $current->mn === null || bccomp((string) $row->mn, $current->mn, self::WORK) < 0 ? (string) $row->mn : $current->mn;
            $current->mx = $current->mx === null || bccomp((string) $row->mx, $current->mx, self::WORK) > 0 ? (string) $row->mx : $current->mx;
            $byCurrency[$groupKey] = $current;
        }

        return array_values($byCurrency);
    }

    /**
     * @param  list<string>  $currencies
     * @return array<string, array{rate: ?string, valid_from: ?string}>
     */
    private function ratesUsed(array $currencies, EvaluationContext $context): array
    {
        $rates = [];
        foreach (array_unique($currencies) as $currency) {
            $rate = $this->rates->rateAsOf($currency, $context->dateString());
            $rates[$currency] = ['rate' => $rate?->rate, 'valid_from' => $rate?->validFrom];
        }

        return $rates;
    }

    /**
     * Business-calendar period of the PO creation instant (UTC + business offset).
     */
    private function periodExpression(string $period, string $column = 'po.created_at'): string
    {
        $offset = (int) BusinessTime::now()->getOffset();
        if (DB::getDriverName() === 'sqlite') {
            $sign = $offset >= 0 ? "+{$offset} seconds" : "{$offset} seconds";
            $local = "datetime({$column}, '{$sign}')";

            return match ($period) {
                'month' => "strftime('%Y-%m', {$local})",
                'year' => "strftime('%Y', {$local})",
                'none' => "'all'",
                default => throw new InvalidArgumentException("Unknown period [{$period}]."),
            };
        }

        $local = "DATE_ADD({$column}, INTERVAL {$offset} SECOND)";

        return match ($period) {
            'month' => "DATE_FORMAT({$local}, '%Y-%m')",
            'year' => "DATE_FORMAT({$local}, '%Y')",
            'none' => "'all'",
            default => throw new InvalidArgumentException("Unknown period [{$period}]."),
        };
    }

    private function currency(string $currency): string
    {
        $currency = strtoupper(trim($currency));
        if (! in_array($currency, ExchangeRate::CURRENCIES, true)) {
            throw new InvalidArgumentException("Unsupported currency [{$currency}].");
        }

        return $currency;
    }
}
