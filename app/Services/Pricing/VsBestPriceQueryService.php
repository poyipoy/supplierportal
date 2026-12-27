<?php

namespace App\Services\Pricing;

use App\Http\Controllers\Purchasing\Concerns\PriceComparisonSharedTrait;
use App\Models\HistoricalBenchmarkLine;
use App\Models\PrItem;
use App\Models\PurchaseOrder;
use App\Models\PurchaseRequisition;
use App\Support\BusinessTime;
use App\Support\Grid\GridQueryApplier;
use App\Support\Pricing\EvaluationContext;
use App\Support\Procurement\SealedOffers;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

class VsBestPriceQueryService
{
    use PriceComparisonSharedTrait;

    private const BEST_HISTORY_WINNERS_TTL_MINUTES = 5;

    public function buildVsBestQuery(
        ?Carbon $dateFrom = null,
        ?Carbon $dateTo = null,
        string $currency = 'IDR',
        ?EvaluationContext $context = null,
        ?array $material = null,
        bool $applyDefaultOrder = true,
    ) {
        $currentStatuses = ['submitted', 'accepted'];
        $context ??= EvaluationContext::current();

        $currentPriceIdr = '(current_items.price_per_kg * '.$this->benchmarkFactorSql('current_quotes.currency', $currency, $context).')';
        $bestPriceIdr = 'best_choice.best_price_idr';
        $diffIdrPerKg = "($currentPriceIdr - $bestPriceIdr)";
        $diffPercent = "CASE WHEN $bestPriceIdr > 0 AND $currentPriceIdr IS NOT NULL THEN (($diffIdrPerKg / $bestPriceIdr) * 100) ELSE NULL END";
        $currentTotalWeight = '(current_pr_items.weight_needed * CASE WHEN current_pr_items.quantity IS NULL OR current_pr_items.quantity < 1 THEN 1 ELSE current_pr_items.quantity END)';
        $potentialDifference = "CASE WHEN $currentPriceIdr IS NOT NULL AND $bestPriceIdr IS NOT NULL THEN GREATEST(0, $diffIdrPerKg) * $currentTotalWeight ELSE NULL END";

        $bestItemByMaterial = $this->buildBestItemByMaterialSubquery($currency, $context, priceOnly: false);

        $query = DB::table('quotation_items as current_items')
            ->join('quotations as current_quotes', 'current_items.quotation_id', '=', 'current_quotes.id')
            ->join('pr_items as current_pr_items', 'current_items.pr_item_id', '=', 'current_pr_items.id')
            ->join('purchase_requisitions as current_pr', 'current_pr_items.pr_id', '=', 'current_pr.id')
            ->leftJoin('users as current_supplier', 'current_quotes.supplier_id', '=', 'current_supplier.id')
            ->leftJoin('suppliers as current_supplier_profile', 'current_supplier_profile.user_id', '=', 'current_supplier.id')
            ->leftJoinSub($bestItemByMaterial, 'best_choice', function ($join) {
                $join->on('best_choice.material_name', '=', 'current_pr_items.material_name')
                    ->whereRaw("best_choice.shape_key = COALESCE(current_pr_items.shape, '')");
            })
            ->whereIn('current_quotes.status', $currentStatuses)
            ->whereColumn('current_quotes.pr_id', 'current_pr.id')
            ->tap(fn (Builder $query) => SealedOffers::whereUnsealedOnJoinedRequisition($query, 'current_pr'))
            ->whereNull('current_quotes.deleted_at')
            ->whereNull('current_pr.deleted_at')
            ->where(function ($query) {
                $query->whereNull('current_items.is_available')
                    ->orWhere('current_items.is_available', true);
            })
            ->select([
                'current_items.id as current_item_id',
                'current_items.quotation_id as current_quotation_id',
                'current_items.price_per_kg as current_price',
                'current_items.amount as current_amount',
                'current_quotes.currency as current_currency',
                'current_quotes.submitted_at as current_submitted_at',
                'current_pr_items.material_name',
                'current_pr_items.shape',
                'current_pr_items.thickness',
                'current_pr_items.width',
                'current_pr_items.length',
                'current_pr_items.d_outer',
                'current_pr_items.d_inner',
                'current_pr_items.quantity',
                'current_pr_items.weight_needed',
                'current_items.available_thickness',
                'current_items.available_width',
                'current_items.available_length',
                'current_items.available_length_min',
                'current_items.available_length_max',
                'current_items.available_d_outer',
                'current_items.available_d_inner',
                'current_pr.id as current_pr_id',
                'current_pr.pr_number as current_pr_number',
                'best_choice.best_item_id as best_item_id',
                'best_choice.best_quotation_id as best_quotation_id',
                'best_choice.best_price as best_price',
                'best_choice.best_currency as best_currency',
                'best_choice.best_submitted_at as best_submitted_at',
                'best_choice.best_pr_id as best_pr_id',
                'best_choice.best_pr_number as best_pr_number',
                'best_choice.best_po_number as best_po_number',
                'best_choice.best_source_type as best_source_type',
                'best_choice.best_supplier as best_supplier',
            ])
            ->selectRaw(self::supplierNameSql('current_supplier', 'current_supplier_profile').' as current_supplier')
            ->selectRaw($currentPriceIdr.' as current_price_idr')
            ->selectRaw('('.$currentPriceIdr.' * '.$currentTotalWeight.') as current_total_idr')
            ->selectRaw($currentTotalWeight.' as total_weight')
            ->selectRaw($bestPriceIdr.' as best_price_idr')
            ->selectRaw($diffIdrPerKg.' as diff_idr_per_kg')
            ->selectRaw($diffPercent.' as diff_percent')
            ->selectRaw($potentialDifference.' as potential_difference_idr');

        if ($dateFrom && $dateTo) {
            $query->whereBetween('current_quotes.submitted_at', [$dateFrom, $dateTo]);
        }

        if ($material !== null) {
            $query->where('current_pr_items.material_name', $material['name']);
            $material['shape'] === null
                ? $query->whereNull('current_pr_items.shape')
                : $query->where('current_pr_items.shape', $material['shape']);
        }

        if ($applyDefaultOrder) {
            $this->applyDefaultVsBestOrder($query);
        }

        return $query;
    }

    /**
     * Deferred-join page ID resolver for default-sorted Vs Best requests without search or QBE filters.
     * Ranks only the minimal 4-table core + price-only historical winners (omitting supplier profile joins
     * and non-sorting columns across all rows), then the caller hydrates only the selected page IDs.
     *
     * @return list<int>
     */
    public function resolveDefaultOrderedPageIds(
        ?Carbon $dateFrom,
        ?Carbon $dateTo,
        string $currency,
        EvaluationContext $context,
        ?array $material,
        int $offset,
        int $limit,
    ): array {
        $currentStatuses = ['submitted', 'accepted'];
        $currentPriceIdr = '(current_items.price_per_kg * '.$this->benchmarkFactorSql('current_quotes.currency', $currency, $context).')';

        $cacheKey = 'purchasing:vs_best_default_page_ids:v1:'.sha1(json_encode([
            'date' => $context->dateString(),
            'currency' => $currency,
            'price_sql' => $currentPriceIdr,
            'date_from' => $dateFrom?->toIso8601String(),
            'date_to' => $dateTo?->toIso8601String(),
            'material' => $material,
            'offset' => $offset,
            'limit' => $limit,
            'po_v' => PurchaseOrder::totalsCacheVersion(),
            'pr_v' => PurchaseRequisition::totalsCacheVersion(),
            'bench_v' => HistoricalBenchmarkLine::cacheVersion(),
        ], JSON_THROW_ON_ERROR));

        return Cache::remember($cacheKey, now()->addSeconds(60), function () use (
            $currentStatuses,
            $currentPriceIdr,
            $dateFrom,
            $dateTo,
            $currency,
            $context,
            $material,
            $offset,
            $limit,
        ): array {
            $bestPriceIdr = 'best_choice.best_price_idr';
            $currentTotalWeight = '(current_pr_items.weight_needed * CASE WHEN current_pr_items.quantity IS NULL OR current_pr_items.quantity < 1 THEN 1 ELSE current_pr_items.quantity END)';
            $potentialDifference = "CASE WHEN $currentPriceIdr IS NOT NULL AND $bestPriceIdr IS NOT NULL THEN GREATEST(0, ($currentPriceIdr - $bestPriceIdr)) * $currentTotalWeight ELSE NULL END";

            $bestItemByMaterial = $this->buildBestItemByMaterialSubquery($currency, $context, priceOnly: true);

            $selectLead = DB::getDriverName() === 'mysql'
                ? 'STRAIGHT_JOIN current_items.id as current_item_id'
                : 'current_items.id as current_item_id';

            $query = DB::table('quotations as current_quotes')
                ->join('quotation_items as current_items', 'current_items.quotation_id', '=', 'current_quotes.id')
                ->join('pr_items as current_pr_items', 'current_items.pr_item_id', '=', 'current_pr_items.id')
                ->join('purchase_requisitions as current_pr', 'current_pr_items.pr_id', '=', 'current_pr.id')
                ->leftJoinSub($bestItemByMaterial, 'best_choice', function ($join): void {
                    $join->on('best_choice.material_name', '=', 'current_pr_items.material_name')
                        ->whereRaw("best_choice.shape_key = COALESCE(current_pr_items.shape, '')");
                })
                ->whereIn('current_quotes.status', $currentStatuses)
                ->whereColumn('current_quotes.pr_id', 'current_pr.id')
                ->tap(fn (Builder $q) => SealedOffers::whereUnsealedOnJoinedRequisition($q, 'current_pr'))
                ->whereNull('current_quotes.deleted_at')
                ->whereNull('current_pr.deleted_at')
                ->where(function ($q): void {
                    $q->whereNull('current_items.is_available')
                        ->orWhere('current_items.is_available', true);
                })
                ->selectRaw($selectLead)
                ->selectRaw($potentialDifference.' as potential_difference_idr');

            if ($dateFrom && $dateTo) {
                $query->whereBetween('current_quotes.submitted_at', [$dateFrom, $dateTo]);
            }

            if ($material !== null) {
                $query->where('current_pr_items.material_name', $material['name']);
                $material['shape'] === null
                    ? $query->whereNull('current_pr_items.shape')
                    : $query->where('current_pr_items.shape', $material['shape']);
            }

            return $query
                ->orderByRaw('potential_difference_idr DESC')
                ->orderBy('current_pr_items.material_name', 'asc')
                ->orderBy('current_items.id', 'asc')
                ->skip($offset)
                ->take($limit)
                ->pluck('current_item_id')
                ->map(static fn ($id): int => (int) $id)
                ->values()
                ->all();
        });
    }

    private function buildBestItemByMaterialSubquery(string $currency, EvaluationContext $context, bool $priceOnly): Builder
    {
        $historyService = app(PurchaseHistoryPriceService::class);
        $historyPrice = '('.PurchaseHistoryPriceService::PRICE.')';
        $portalPriceIdr = '('.$historyPrice.' * '.$this->benchmarkFactorSql('q.currency', $currency, $context).')';
        $importedPriceIdr = '(hbl.price_per_kg * '.$this->benchmarkFactorSql('hbl.currency', $currency, $context).')';

        $portalHistory = $historyService->eligibleLines([])
            ->whereRaw($portalPriceIdr.' IS NOT NULL')
            ->selectRaw('pi.material_name as material_name')
            ->selectRaw("COALESCE(pi.shape, '') as shape_key")
            ->selectRaw('qi.id as best_item_id')
            ->selectRaw('po.id as best_po_id')
            ->selectRaw("{$portalPriceIdr} as best_price_idr")
            ->selectRaw("'portal_po' as best_source_type")
            ->selectRaw('1 as source_rank')
            ->selectRaw('qi.id as tie_id');

        $importedHistory = $historyService->eligibleBenchmarkLines([])
            ->whereRaw($importedPriceIdr.' IS NOT NULL')
            ->selectRaw('mm.material_code as material_name')
            ->selectRaw("COALESCE(hbl.shape, '') as shape_key")
            ->selectRaw('NULL as best_item_id')
            ->selectRaw('NULL as best_po_id')
            ->selectRaw("{$importedPriceIdr} as best_price_idr")
            ->selectRaw("'imported' as best_source_type")
            ->selectRaw('2 as source_rank')
            ->selectRaw('hbl.id as tie_id');

        if (! $priceOnly) {
            $portalHistory
                ->leftJoin('users as best_hist_supplier', 'po.supplier_id', '=', 'best_hist_supplier.id')
                ->leftJoin('suppliers as best_hist_profile', 'best_hist_profile.user_id', '=', 'best_hist_supplier.id')
                ->leftJoin('purchase_requisitions as best_hist_pr', function ($join): void {
                    $join->on('pi.pr_id', '=', 'best_hist_pr.id')
                        ->whereNull('best_hist_pr.deleted_at');
                })
                ->selectRaw('q.id as best_quotation_id')
                ->selectRaw('po.po_number as best_po_number')
                ->selectRaw('best_hist_pr.id as best_pr_id')
                ->selectRaw('best_hist_pr.pr_number as best_pr_number')
                ->selectRaw("{$historyPrice} as best_price")
                ->selectRaw('q.currency as best_currency')
                ->selectRaw('po.created_at as best_submitted_at')
                ->selectRaw(self::supplierNameSql('best_hist_supplier', 'best_hist_profile').' as best_supplier');

            $importedHistory
                ->selectRaw('NULL as best_quotation_id')
                ->selectRaw('hbl.po_number as best_po_number')
                ->selectRaw('NULL as best_pr_id')
                ->selectRaw('hbl.pr_number as best_pr_number')
                ->selectRaw('hbl.price_per_kg as best_price')
                ->selectRaw('hbl.currency as best_currency')
                ->selectRaw('hbl.po_datetime_utc as best_submitted_at')
                ->selectRaw("COALESCE(NULLIF(TRIM(supplier_profile.company_name), ''), supplier.name, hbl.supplier_name) as best_supplier");
        }

        // Ranking the whole purchase history is the most expensive part of every vs-best statement, and the
        // winners do not depend on the request's filters. Rank once per procurement data version, then
        // re-rank only the cached winners: values (price, rates, supplier, links) stay live and exact.
        $winners = $this->bestHistoryWinners(
            $this->rankedBestHistory(clone $portalHistory, clone $importedHistory, priceOnly: $priceOnly),
            $portalPriceIdr.'|'.$importedPriceIdr,
        );
        $portalHistory->whereIntegerInRaw('qi.id', $winners['items'])
            ->whereIntegerInRaw('po.id', $winners['purchase_orders']);
        $importedHistory->whereIntegerInRaw('hbl.id', $winners['benchmark_lines']);
        $rankedHistory = $this->rankedBestHistory($portalHistory, $importedHistory, priceOnly: $priceOnly);

        $columns = $priceOnly
            ? ['material_name', 'shape_key', 'best_price_idr']
            : [
                'material_name',
                'shape_key',
                'best_item_id',
                'best_quotation_id',
                'best_po_id',
                'best_po_number',
                'best_pr_id',
                'best_pr_number',
                'best_price',
                'best_currency',
                'best_price_idr',
                'best_submitted_at',
                'best_supplier',
                'best_source_type',
            ];

        return DB::query()
            ->fromSub($rankedHistory, 'ranked_best')
            ->where('rn', 1)
            ->select($columns);
    }

    public function applyDefaultVsBestOrder($query)
    {
        return $query->orderByRaw('potential_difference_idr DESC')
            ->orderBy('current_pr_items.material_name');
    }

    /**
     * Portal PO lines and imported benchmark lines ranked per (material, shape): rn = 1 is the best price.
     */
    private function rankedBestHistory(Builder $portalHistory, Builder $importedHistory, bool $priceOnly = false): Builder
    {
        $columns = $priceOnly
            ? [
                'material_name',
                'shape_key',
                'best_item_id',
                'best_po_id',
                'best_price_idr',
                'best_source_type',
                'tie_id',
            ]
            : [
                'material_name',
                'shape_key',
                'best_item_id',
                'best_quotation_id',
                'best_po_id',
                'best_po_number',
                'best_pr_id',
                'best_pr_number',
                'best_price',
                'best_currency',
                'best_price_idr',
                'best_submitted_at',
                'best_supplier',
                'best_source_type',
                'tie_id',
            ];

        return DB::query()
            ->fromSub($portalHistory->unionAll($importedHistory), 'combined_vs_best_history')
            ->select($columns)
            ->selectRaw('ROW_NUMBER() OVER (PARTITION BY material_name, shape_key ORDER BY best_price_idr ASC, source_rank ASC, tie_id ASC) as rn');
    }

    /**
     * The rows that win the full history ranking, cached per procurement data version. Re-ranking only these
     * rows picks the same winner per (material, shape): each one is the minimum of the full set, so it stays the
     * minimum of any subset containing it. A PO or award change bumps PurchaseOrder::totalsCacheVersion(), an
     * import or reference rule change bumps HistoricalBenchmarkLine::cacheVersion(), and a benchmark rate change
     * alters $priceSql (the rates are SQL literals). A cached winner that stopped being eligible is still filtered
     * out by the live query; the TTL bounds anything the versions miss.
     *
     * @return array{items: list<int>, purchase_orders: list<int>, benchmark_lines: list<int>}
     */
    private function bestHistoryWinners(Builder $rankedHistory, string $priceSql): array
    {
        $key = 'purchasing:vs_best_history_winners:v1:'.sha1($priceSql)
            .':'.PurchaseOrder::totalsCacheVersion()
            .':'.HistoricalBenchmarkLine::cacheVersion();

        return Cache::remember($key, now()->addMinutes(self::BEST_HISTORY_WINNERS_TTL_MINUTES), static function () use ($rankedHistory): array {
            $winners = ['items' => [], 'purchase_orders' => [], 'benchmark_lines' => []];
            $rows = DB::query()
                ->fromSub($rankedHistory, 'ranked_best')
                ->where('rn', 1)
                ->get(['best_item_id', 'best_po_id', 'best_source_type', 'tie_id']);

            foreach ($rows as $row) {
                if ($row->best_source_type === 'imported') {
                    $winners['benchmark_lines'][] = (int) $row->tie_id;
                } else {
                    $winners['items'][] = (int) $row->best_item_id;
                    $winners['purchase_orders'][] = (int) $row->best_po_id;
                }
            }

            return array_map(static fn (array $ids): array => array_values(array_unique($ids)), $winners);
        });
    }

    public function vsBestMaterialOptions(): Collection
    {
        $cached = Cache::remember(
            'purchasing:vs_best_material_options:v1:'.PurchaseOrder::totalsCacheVersion(),
            now()->addMinutes(5),
            static function (): array {
                $rows = DB::table('quotation_items as current_items')
                    ->join('quotations as current_quotes', 'current_items.quotation_id', '=', 'current_quotes.id')
                    ->join('pr_items as current_pr_items', 'current_items.pr_item_id', '=', 'current_pr_items.id')
                    ->join('purchase_requisitions as current_pr', 'current_pr_items.pr_id', '=', 'current_pr.id')
                    ->whereIn('current_quotes.status', ['submitted', 'accepted'])
                    ->whereColumn('current_quotes.pr_id', 'current_pr.id')
                    ->tap(fn (Builder $query) => SealedOffers::whereUnsealedOnJoinedRequisition($query, 'current_pr'))
                    ->whereNull('current_quotes.deleted_at')
                    ->whereNull('current_pr.deleted_at')
                    ->where(fn ($query) => $query->whereNull('current_items.is_available')->orWhere('current_items.is_available', true))
                    ->whereNotNull('current_pr_items.material_name')
                    ->where('current_pr_items.material_name', '<>', '')
                    ->distinct()
                    ->orderBy('current_pr_items.material_name')
                    ->orderBy('current_pr_items.shape')
                    ->get(['current_pr_items.material_name', 'current_pr_items.shape']);

                $nameCounts = $rows->countBy('material_name');

                return $rows->map(fn ($row) => [
                    'name' => $row->material_name,
                    'shape' => $row->shape,
                    'label' => $nameCounts[$row->material_name] > 1 && $row->shape !== null ? $row->material_name.' ('.$row->shape.')' : $row->material_name,
                ])->values()->all();
            }
        );

        return collect($cached);
    }

    public function applyVsBestKeywordFilter($query, string $keyword)
    {
        if ($keyword === '') {
            return $query;
        }

        $like = '%'.GridQueryApplier::escapeLike($keyword, '!').'%';

        return $query->where(function ($q) use ($keyword, $like) {
            GridQueryApplier::applyLike($q, 'current_pr_items.material_name', $keyword);
            GridQueryApplier::applyLike($q, 'current_pr_items.shape', $keyword, boolean: 'or');
            $q->whereRaw("CAST(current_pr_items.thickness AS CHAR) LIKE ? ESCAPE '!'", [$like], 'or')
                ->whereRaw("CAST(current_pr_items.width AS CHAR) LIKE ? ESCAPE '!'", [$like], 'or')
                ->whereRaw("CAST(current_pr_items.length AS CHAR) LIKE ? ESCAPE '!'", [$like], 'or')
                ->whereRaw("CAST(current_pr_items.d_outer AS CHAR) LIKE ? ESCAPE '!'", [$like], 'or')
                ->whereRaw("CAST(current_pr_items.d_inner AS CHAR) LIKE ? ESCAPE '!'", [$like], 'or');
            GridQueryApplier::applyLike($q, 'current_pr.pr_number', $keyword, boolean: 'or');
            $q->whereRaw(self::supplierNameSql('current_supplier', 'current_supplier_profile')." LIKE ? ESCAPE '!'", [$like], 'or');
            GridQueryApplier::applyLike($q, 'best_choice.best_supplier', $keyword, boolean: 'or');
            GridQueryApplier::applyLike($q, 'best_choice.best_pr_number', $keyword, boolean: 'or');
            GridQueryApplier::applyLike($q, 'best_choice.best_po_number', $keyword, boolean: 'or');
        });
    }

    public function extractDimensionFilters(Request $request): array
    {
        $filters = [];

        foreach (array_merge(['shape'], PrItem::DIMENSION_FIELDS, ['weight_needed']) as $field) {
            $value = $request->input($field);
            if ($value !== null && trim((string) $value) !== '') {
                $filters[$field] = trim((string) $value);
            }
        }

        return $filters;
    }

    public function matchesDimensionFilters(PrItem $item, array $filters): bool
    {
        foreach ($filters as $field => $value) {
            if ($field === 'shape') {
                if ((string) $item->shape !== $value) {
                    return false;
                }

                continue;
            }

            $actual = $item->{$field};
            if ($actual === null || (float) $actual !== (float) $value) {
                return false;
            }
        }

        return true;
    }

    public function vsBestDateRange(Request $request): array
    {
        $dateFrom = $request->input('date_from');
        $dateTo = $request->input('date_to');

        if (! $dateFrom || ! $dateTo) {
            return [null, null];
        }

        try {
            $tz = BusinessTime::tz();
            $startBusiness = CarbonImmutable::createFromFormat('!Y-m', (string) $dateFrom, $tz)->startOfMonth();
            $endBusiness = CarbonImmutable::createFromFormat('!Y-m', (string) $dateTo, $tz)->endOfMonth();

            if ($startBusiness->greaterThan($endBusiness)) {
                return [null, null];
            }

            return [
                Carbon::instance(BusinessTime::toStorage($startBusiness)),
                Carbon::instance(BusinessTime::toStorage($endBusiness)),
            ];
        } catch (\Exception $e) {
            return [null, null];
        }
    }

    public function buildVsBestSummary($query, float $competitiveThreshold): array
    {
        $row = DB::query()
            ->fromSub($query, 'vs_best_rows')
            ->selectRaw('COUNT(*) as total_rows')
            ->selectRaw('SUM(CASE WHEN diff_percent IS NOT NULL AND diff_percent <= ? THEN 1 ELSE 0 END) as competitive_count', [$competitiveThreshold])
            ->selectRaw('SUM(CASE WHEN diff_percent IS NOT NULL AND diff_percent > ? THEN 1 ELSE 0 END) as above_count', [$competitiveThreshold])
            ->selectRaw('SUM(COALESCE(potential_difference_idr, 0)) as total_potential_difference_idr')
            ->selectRaw('AVG(diff_idr_per_kg) as average_diff_idr_per_kg')
            ->first();

        if (! $row) {
            return $this->emptyVsBestSummary();
        }

        return [
            'total_rows' => (int) $row->total_rows,
            'competitive_count' => (int) $row->competitive_count,
            'above_count' => (int) $row->above_count,
            'total_potential_difference_idr' => round((float) $row->total_potential_difference_idr, 0),
            'average_diff_idr_per_kg' => $row->average_diff_idr_per_kg !== null
                ? round((float) $row->average_diff_idr_per_kg, 0)
                : null,
        ];
    }

    public function emptyVsBestSummary(): array
    {
        return [
            'total_rows' => 0,
            'competitive_count' => 0,
            'above_count' => 0,
            'total_potential_difference_idr' => 0,
            'average_diff_idr_per_kg' => null,
        ];
    }

    public function getCachedDefaultVsBestSummary(float $competitiveThreshold, string $currency, EvaluationContext $context): array
    {
        return Cache::get($this->vsBestSummaryCacheKey($currency, $context), $this->emptyVsBestSummary());
    }

    public function vsBestSummaryCacheKey(string $currency, EvaluationContext $context): string
    {
        return 'purchasing:vs_best_summary_unfiltered:v5:'.$context->dateString().':'.$currency.':'.HistoricalBenchmarkLine::cacheVersion()
            .':'.PurchaseOrder::totalsCacheVersion();
    }

    public function vsBestMaterialFilter(Request $request): ?array
    {
        $name = trim((string) $request->input('material_name', ''));
        if ($name === '') {
            return null;
        }
        $shape = trim((string) $request->input('shape', ''));

        return ['name' => $name, 'shape' => in_array($shape, PrItem::SHAPES, true) ? $shape : null];
    }
}
