<?php

namespace App\Support\Grid;

use App\Models\ExchangeRate;
use App\Models\HistoricalBenchmarkLine;
use App\Models\MaterialReferencePrice;
use App\Models\PrItem;
use App\Models\ReferencePriceRule;
use App\Services\Pricing\HistoricalReferencePriceService;
use App\Services\RegionalDisplayFormatter;
use App\Services\UserPreferenceService;
use App\Support\BusinessTime;
use App\Support\HashidCodec;
use App\Support\Money;
use App\Support\PortalPath;
use App\Support\Procurement\ProcurementFeatures;
use App\Support\StatusHelper;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;

/**
 * Server-side AG Grid builder for Master Data -> Reference Prices (all 3 server tabs):
 * - Tab `rules`: `purchasing.reference_prices`
 * - Tab `benchmark`: `purchasing.reference_prices.benchmark`
 * - Tab `legacy`: `purchasing.reference_prices.legacy`
 *
 * Mounted under both `admin.reference-prices.*` and `purchasing.master-data.reference-prices.*`.
 */
final class ReferencePriceGridBuilder
{
    public const TABLE_KEY_RULES = 'purchasing.reference_prices';

    public const TABLE_KEY_BENCHMARK = 'purchasing.reference_prices.benchmark';

    public const TABLE_KEY_LEGACY = 'purchasing.reference_prices.legacy';

    private const LEGACY_MATERIAL_CODE_SQL = "COALESCE((SELECT mm.material_code FROM material_masters AS mm WHERE mm.id = material_reference_prices.material_master_id LIMIT 1), '')";

    private const SHAPES = [PrItem::SHAPE_FLAT, PrItem::SHAPE_ROUND, PrItem::SHAPE_HOLLOW];

    public function __construct(
        private readonly RegionalDisplayFormatter $formatter,
        private readonly UserPreferenceService $preferences,
        private readonly HistoricalReferencePriceService $benchmarkService,
    ) {}

    public static function normalizeTab(?string $rawTab): string
    {
        $tab = strtolower(trim((string) $rawTab));
        if ($tab === 'historical') {
            return 'benchmark';
        }

        return in_array($tab, ['rules', 'benchmark', 'legacy'], true) ? $tab : 'rules';
    }

    public function gridResponse(Request $request, string $routePrefix): GridResponse
    {
        $tab = self::normalizeTab($request->query('tab'));

        return match ($tab) {
            'benchmark' => $this->benchmarkGridResponse($request, $routePrefix),
            'legacy' => $this->legacyGridResponse($request, $routePrefix),
            default => $this->rulesGridResponse($request, $routePrefix),
        };
    }

    // ---------------------------------------------------------------------
    // Tab 1: Dimension Classification Rules (`purchasing.reference_prices`)
    // ---------------------------------------------------------------------

    /**
     * @return list<array<string, mixed>>
     */
    public function rulesColumnDefinitions(): array
    {
        $rp = 'materials.reference_prices';
        $statusOptions = [
            ['value' => ReferencePriceRule::STATUS_ACTIVE, 'label' => __($rp.'.rules.status_active')],
            ['value' => ReferencePriceRule::STATUS_INACTIVE, 'label' => __($rp.'.rules.status_inactive')],
        ];

        return [
            ['field' => 'sort_order', 'headerName' => '#', 'type' => 'number', 'filter' => 'number', 'sortable' => true, 'pinned' => 'left', 'lockPinned' => true, 'lockVisible' => true, 'align' => 'right', 'width' => 75, 'minWidth' => 65],
            ['field' => 'category_key', 'headerName' => __($rp.'.rules.category_key'), 'type' => 'text', 'filter' => 'text', 'sortable' => true, 'width' => 170, 'minWidth' => 135],
            ['field' => 'category_name', 'headerName' => __($rp.'.rules.category_name'), 'type' => 'text', 'filter' => 'text', 'sortable' => true, 'width' => 230, 'minWidth' => 170],
            ['field' => 'dimension_min', 'headerName' => __($rp.'.rules.dimension_min'), 'type' => 'number', 'filter' => 'number', 'sortable' => true, 'align' => 'right', 'width' => 145, 'minWidth' => 120],
            ['field' => 'dimension_max', 'headerName' => __($rp.'.rules.dimension_max'), 'type' => 'number', 'filter' => 'number', 'sortable' => true, 'align' => 'right', 'width' => 145, 'minWidth' => 120],
            ['field' => 'status', 'headerName' => __($rp.'.rules.status'), 'type' => 'status', 'filter' => 'select', 'filterOptions' => $statusOptions, 'sortable' => true, 'width' => 135, 'minWidth' => 115],
            ['field' => 'actions', 'headerName' => __($rp.'.rules.actions'), 'type' => 'actions', 'sortable' => false, 'filter' => false, 'pinned' => 'right', 'lockPinned' => true, 'lockVisible' => true, 'width' => 185, 'minWidth' => 160, 'align' => 'right'],
        ];
    }

    public function rulesGridResponse(Request $request, string $routePrefix): GridResponse
    {
        $resolved = $this->executeRules($request, $routePrefix);

        return new GridResponse(page: $resolved['page'], rows: $resolved['rows']);
    }

    /**
     * @return array<string, mixed>
     */
    public function rulesSsr(Request $request, string $routePrefix): array
    {
        $pageSize = $this->resolvedPageSize($request);
        $resolved = $this->executeRules($request, $routePrefix, $pageSize);

        /** @var GridPageResult $page */
        $page = $resolved['page'];

        return [
            'rulesGridColumns' => $this->rulesColumnDefinitions(),
            'rulesGridInitialRows' => $resolved['rows'],
            'rulesGridInitialPagination' => $page->pagination(),
            'rulesGridPageSize' => $pageSize,
            'rulesTableViewPayload' => TableViewRegistry::ssrPayload($request->user(), self::TABLE_KEY_RULES, $request),
        ];
    }

    /**
     * @return array{page: GridPageResult, rows: list<array<string, mixed>>}
     */
    private function executeRules(Request $request, string $routePrefix, ?int $defaultPerPage = null): array
    {
        $gridRequest = GridRequest::fromHttpRequest($request, $defaultPerPage);
        $query = ReferencePriceRule::query();

        $columns = new GridColumnMap([
            GridColumn::number('sort_order', dbColumn: 'reference_price_rules.sort_order', sortable: true, filterable: true),
            GridColumn::text('category_key', dbColumn: 'reference_price_rules.category_key', sortable: true, filterable: true, searchable: true),
            GridColumn::text('category_name', dbColumn: 'reference_price_rules.category_name', sortable: true, filterable: true, searchable: true),
            GridColumn::number('dimension_min', dbColumn: 'reference_price_rules.dimension_min', sortable: true, filterable: true),
            GridColumn::number('dimension_max', dbColumn: 'reference_price_rules.dimension_max', sortable: true, filterable: true),
            GridColumn::enum(
                key: 'status',
                dbColumn: 'reference_price_rules.status',
                allowedValues: [ReferencePriceRule::STATUS_ACTIVE, ReferencePriceRule::STATUS_INACTIVE],
                sortable: true,
                filterable: true,
            ),
        ]);

        $page = GridQueryApplier::apply(
            query: $query,
            request: $gridRequest,
            columns: $columns,
            defaultOrder: static fn (EloquentBuilder $q) => $q->orderBy('reference_price_rules.sort_order')->orderBy('reference_price_rules.dimension_min'),
            tieBreaker: static fn (EloquentBuilder $q) => $q->orderBy('reference_price_rules.id'),
        );

        $rp = 'materials.reference_prices';
        $actor = $request->user();
        $rows = [];

        /** @var ReferencePriceRule $rule */
        foreach ($page->rows as $rule) {
            $isActive = $rule->status === ReferencePriceRule::STATUS_ACTIVE;
            $toggleUrl = PortalPath::routePath($routePrefix.'.rules.category.toggle', $rule, $request);
            $deleteUrl = PortalPath::routePath($routePrefix.'.rules.category.destroy', $rule, $request);

            $actions = [
                GridAction::make(
                    key: 'edit_rule',
                    label: __($rp.'.rules.action_edit', ['key' => $rule->category_key]),
                    url: PortalPath::routePath($routePrefix.'.rules.category.save', [], $request),
                    method: 'POST',
                    primary: true,
                    tone: 'default',
                    icon: 'pencil',
                ),
                GridAction::make(
                    key: 'toggle_rule',
                    label: $isActive
                        ? __($rp.'.rules.action_deactivate', ['key' => $rule->category_key])
                        : __($rp.'.rules.action_activate', ['key' => $rule->category_key]),
                    url: $toggleUrl,
                    method: 'PATCH',
                    tone: $isActive ? 'warning' : 'success',
                    icon: $isActive ? 'eye-off' : 'eye',
                    confirm: true,
                    confirmTitle: $isActive
                        ? __($rp.'.rules.action_deactivate', ['key' => $rule->category_key])
                        : __($rp.'.rules.action_activate', ['key' => $rule->category_key]),
                    confirmMessage: $isActive
                        ? __($rp.'.rules.toggle_confirm_deactivate', ['key' => $rule->category_key])
                        : __($rp.'.rules.toggle_confirm_activate', ['key' => $rule->category_key]),
                ),
            ];

            if ($actor && $actor->can('delete', $rule)) {
                $actions[] = GridAction::make(
                    key: 'delete_rule',
                    label: __($rp.'.rules.action_delete', ['key' => $rule->category_key]),
                    url: $deleteUrl,
                    method: 'DELETE',
                    tone: 'danger',
                    icon: 'trash-2',
                    confirm: true,
                    confirmTitle: __($rp.'.rules.delete_confirm_title', ['key' => $rule->category_key]),
                    confirmMessage: __($rp.'.rules.delete_confirm_text', ['key' => $rule->category_key, 'name' => $rule->category_name]),
                );
            }

            $rows[] = GridResponse::row(
                id: HashidCodec::encode((int) $rule->id),
                cells: [
                    'sort_order' => GridCells::number((int) $rule->sort_order, (string) $rule->sort_order, maxDecimals: 0),
                    'category_key' => GridCells::text((string) $rule->category_key, (string) $rule->category_key),
                    'category_name' => GridCells::text((string) $rule->category_name, (string) $rule->category_name),
                    'dimension_min' => GridCells::number((int) $rule->dimension_min, $rule->dimension_min.' mm', maxDecimals: 0, unit: 'mm'),
                    'dimension_max' => GridCells::number((int) $rule->dimension_max, $rule->dimension_max.' mm', maxDecimals: 0, unit: 'mm'),
                    'status' => GridCells::status(
                        raw: (string) $rule->status,
                        label: $isActive ? __($rp.'.rules.status_active') : __($rp.'.rules.status_inactive'),
                        tone: $isActive ? 'success' : 'neutral',
                    ),
                ],
                actions: $actions,
                extraMeta: [
                    'rule_id' => (int) $rule->id,
                    'category_key' => (string) $rule->category_key,
                    'category_name' => (string) $rule->category_name,
                    'dimension_min' => (int) $rule->dimension_min,
                    'dimension_max' => (int) $rule->dimension_max,
                ],
            );
        }

        return ['page' => $page, 'rows' => $rows];
    }

    // ---------------------------------------------------------------------
    // Tab 2: Historical Benchmark (`purchasing.reference_prices.benchmark`)
    // ---------------------------------------------------------------------

    /**
     * @return list<array<string, mixed>>
     */
    public function benchmarkColumnDefinitions(string $targetCurrency = ExchangeRate::CURRENCY_IDR): array
    {
        $rp = 'materials.reference_prices';
        $statusOptions = [
            ['value' => 'completed', 'label' => __('purchasing.copy.completed')],
            ['value' => 'active', 'label' => __('purchasing.copy.active')],
            ['value' => 'waiting_qc', 'label' => __('purchasing.copy.waiting_qc')],
            ['value' => 'overdue', 'label' => StatusHelper::poLabel('overdue')],
            ['value' => 'imported', 'label' => __($rp.'.historical_import.badge_imported')],
        ];

        return [
            ['field' => 'po_number', 'headerName' => __('purchasing.copy.po_number'), 'type' => 'link', 'filter' => 'text', 'sortable' => true, 'pinned' => 'left', 'lockPinned' => true, 'lockVisible' => true, 'width' => 175, 'minWidth' => 145],
            ['field' => 'material_name', 'headerName' => __('purchasing.copy.material'), 'type' => 'text', 'filter' => 'text', 'sortable' => true, 'width' => 210, 'minWidth' => 165],
            ['field' => 'dimension_display', 'headerName' => __('purchasing.copy.dimensions'), 'type' => 'text', 'filter' => false, 'sortable' => false, 'width' => 130, 'minWidth' => 110],
            ['field' => 'range_classification', 'headerName' => __($rp.'.rules.category_name'), 'type' => 'status', 'filter' => false, 'sortable' => false, 'width' => 145, 'minWidth' => 120],
            ['field' => 'supplier', 'headerName' => __('purchasing.copy.supplier'), 'type' => 'text', 'filter' => 'text', 'sortable' => true, 'width' => 195, 'minWidth' => 150],
            ['field' => 'price_per_kg', 'headerName' => __('purchasing.copy.price_kg'), 'type' => 'money', 'filter' => 'number', 'sortable' => true, 'align' => 'right', 'width' => 160, 'minWidth' => 130],
            ['field' => 'converted_price_per_kg', 'headerName' => __('purchasing.comparison_analytics.average_per_kg', ['currency' => $targetCurrency]), 'type' => 'money', 'filter' => false, 'sortable' => false, 'align' => 'right', 'width' => 175, 'minWidth' => 140],
            ['field' => 'po_created_at', 'headerName' => __('purchasing.copy.po_date'), 'type' => 'date', 'filter' => 'date', 'sortable' => true, 'width' => 135, 'minWidth' => 115],
            ['field' => 'po_status', 'headerName' => __('purchasing.copy.status'), 'type' => 'status', 'filter' => 'select', 'filterOptions' => $statusOptions, 'sortable' => true, 'width' => 145, 'minWidth' => 120],
            ['field' => 'actions', 'headerName' => __($rp.'.actions'), 'type' => 'actions', 'sortable' => false, 'filter' => false, 'pinned' => 'right', 'lockPinned' => true, 'lockVisible' => true, 'width' => 105, 'minWidth' => 90, 'align' => 'right'],
        ];
    }

    public function benchmarkGridResponse(Request $request, string $routePrefix): GridResponse
    {
        $resolved = $this->executeBenchmark($request, $routePrefix, isSsr: false);

        return new GridResponse(page: $resolved['page'], rows: $resolved['rows']);
    }

    /**
     * @return array<string, mixed>
     */
    public function benchmarkSsr(Request $request, string $routePrefix, string $targetCurrency): array
    {
        $pageSize = $this->resolvedPageSize($request);
        $ssrRequest = $this->cloneRequestWithPageParam($request, 'history_page');
        $resolved = $this->executeBenchmark($ssrRequest, $routePrefix, $pageSize, isSsr: true);

        /** @var GridPageResult $page */
        $page = $resolved['page'];
        $paginator = new LengthAwarePaginator(
            items: $resolved['enriched'],
            total: $page->total,
            perPage: $page->request->perPage,
            currentPage: $page->request->page,
            options: [
                'path' => $request->url(),
                'pageName' => 'history_page',
                'query' => array_merge($request->query(), ['tab' => 'benchmark']),
            ],
        );

        return [
            'historicalLines' => $paginator,
            'benchmarkGridColumns' => $this->benchmarkColumnDefinitions($targetCurrency),
            'benchmarkGridInitialRows' => $resolved['rows'],
            'benchmarkGridInitialPagination' => $page->pagination(),
            'benchmarkGridPageSize' => $pageSize,
            'benchmarkTableViewPayload' => TableViewRegistry::ssrPayload($request->user(), self::TABLE_KEY_BENCHMARK, $request),
        ];
    }

    /**
     * @return array{page: GridPageResult, rows: list<array<string, mixed>>, enriched: list<array<string, mixed>>}
     */
    private function executeBenchmark(Request $request, string $routePrefix, ?int $defaultPerPage = null, bool $isSsr = true): array
    {
        $gridRequest = GridRequest::fromHttpRequest($request, $defaultPerPage);

        $rawShape = $request->query('shape');
        $shape = is_string($rawShape) && in_array($rawShape, self::SHAPES, true) ? $rawShape : null;
        $rawSource = GridRequest::queryString($request, 'source', 'all');
        $source = in_array($rawSource, ['all', 'portal_po', 'imported'], true) ? $rawSource : 'all';
        $hasExplicitPoStatus = $request->filled('po_status');
        $hasQbePoStatus = array_key_exists('po_status', $gridRequest->filters);
        $rawPoStatus = $hasExplicitPoStatus
            ? GridRequest::queryString($request, 'po_status', 'completed')
            : ($isSsr ? 'completed' : 'all');
        if (! $isSsr && $hasQbePoStatus) {
            $rawPoStatus = 'all';
        }
        $poStatus = in_array($rawPoStatus, ['completed', 'active', 'waiting_qc', 'overdue', 'all'], true) ? $rawPoStatus : ($isSsr ? 'completed' : 'all');
        $rawCurrency = strtoupper(GridRequest::queryString($request, 'currency', ExchangeRate::CURRENCY_IDR));
        $targetCurrency = in_array($rawCurrency, ExchangeRate::CURRENCIES, true) ? $rawCurrency : ExchangeRate::CURRENCY_IDR;

        $unionQuery = $this->benchmarkService->buildBenchmarkUnionQuery([
            'search' => null,
            'shape' => $shape,
            'po_status' => $poStatus,
            'source' => $source,
        ]);

        if ($unionQuery === null) {
            $emptyPage = new GridPageResult(new Collection, 0, $gridRequest, [], []);

            return ['page' => $emptyPage, 'rows' => [], 'enriched' => []];
        }

        $columns = new GridColumnMap([
            GridColumn::text('po_number', dbColumn: 'po_number', sortable: true, filterable: true, searchable: true),
            GridColumn::text('material_name', dbColumn: 'material_name', sortable: true, filterable: true, searchable: true),
            GridColumn::text('supplier', dbColumn: 'supplier_name', sortable: true, filterable: true, searchable: true),
            GridColumn::number('price_per_kg', dbColumn: 'price_per_kg', sortable: true, filterable: true),
            GridColumn::datetime('po_created_at', dbColumn: 'po_created_at', sortable: true, filterable: true),
            GridColumn::enum(
                key: 'po_status',
                allowedValues: ['completed', 'active', 'waiting_qc', 'overdue', 'imported'],
                sortable: true,
                sortUsing: static fn (QueryBuilder $q, string $dir) => $q->orderByRaw("COALESCE(po_status, 'imported') ".($dir === 'desc' ? 'DESC' : 'ASC')),
                filterable: true,
                filterUsing: static function (QueryBuilder $q, GridFilterCriterion $c): void {
                    $values = $c->op === GridFilterCriterion::OP_IN
                        ? $c->values
                        : ($c->val !== null ? [$c->val] : []);
                    if ($values === []) {
                        return;
                    }
                    $hasImported = in_array('imported', $values, true);
                    $poStatuses = array_values(array_filter($values, static fn (string $v) => $v !== 'imported'));

                    if ($c->op === GridFilterCriterion::OP_NEQ) {
                        if ($hasImported) {
                            $q->where('source_type', '<>', 'imported');
                        }
                        if ($poStatuses !== []) {
                            $q->where(static fn (QueryBuilder $sub) => $sub->whereNull('po_status')->orWhereNotIn('po_status', $poStatuses));
                        }

                        return;
                    }

                    $q->where(static function (QueryBuilder $sub) use ($hasImported, $poStatuses): void {
                        if ($hasImported) {
                            $sub->orWhere('source_type', 'imported');
                        }
                        if ($poStatuses !== []) {
                            $sub->orWhereIn('po_status', $poStatuses);
                        }
                    });
                },
            ),
        ]);

        $page = GridQueryApplier::apply(
            query: $unionQuery,
            request: $gridRequest,
            columns: $columns,
            defaultOrder: static fn (QueryBuilder $q) => $q
                ->orderByDesc('po_created_at')
                ->orderByDesc('source_rank')
                ->orderByDesc('po_id_sort')
                ->orderByDesc('line_id_sort'),
            tieBreaker: static fn (QueryBuilder $q) => $q->orderByDesc('source_rank')->orderByDesc('line_id_sort'),
        );

        $enriched = $this->benchmarkService->enrichBenchmarkRows($page->rows, $targetCurrency);
        $rp = 'materials.reference_prices';
        $canDelete = $request->user()?->can('delete', new HistoricalBenchmarkLine) ?? false;
        $rows = [];

        foreach ($enriched as $index => $hRow) {
            $isImported = ($hRow['source_type'] ?? 'portal_po') === 'imported';
            $rowId = $isImported && ! empty($hRow['benchmark_line_hash'])
                ? 'imp:'.$hRow['benchmark_line_hash']
                : 'po:'.HashidCodec::encode((int) ($hRow['po_id'] ?? 0)).':'.(int) ($hRow['quotation_item_id'] ?? $index);

            $poUrl = (! $isImported && ! empty($hRow['po_id']))
                ? PortalPath::routePath('purchasing.purchase-orders.show', HashidCodec::encode((int) $hRow['po_id']), $request)
                : null;

            $poCell = $poUrl !== null
                ? GridCells::link(
                    raw: (string) $hRow['po_number'],
                    href: $poUrl,
                    formatted: (string) $hRow['po_number'],
                )
                : GridCells::text((string) $hRow['po_number'], (string) $hRow['po_number']);

            $priceExact = Money::normalize($hRow['price_per_kg'] ?? '0', 4);
            $priceFormatted = $this->formatter->groupedDecimal((float) $priceExact, 4).' '.$hRow['currency'];

            $convertedCell = $hRow['converted_price_per_kg'] !== null
                ? GridCells::money(
                    raw: Money::normalize($hRow['converted_price_per_kg'], 4),
                    formatted: $targetCurrency.' '.$this->formatter->groupedDecimal((float) $hRow['converted_price_per_kg'], 4),
                    currency: $targetCurrency,
                    scale: 4,
                )
                : GridCells::money(null, '—', $targetCurrency, 4);

            $poDate = ! empty($hRow['po_created_at']) ? Carbon::parse((string) $hRow['po_created_at'], 'UTC') : null;
            $statusCell = $isImported
                ? GridCells::status('imported', __($rp.'.historical_import.badge_imported'), tone: 'info')
                : (! empty($hRow['po_status'])
                    ? GridCells::status((string) $hRow['po_status'], StatusHelper::poLabel((string) $hRow['po_status']), tone: StatusHelper::poTone((string) $hRow['po_status']))
                    : GridCells::text(null, '—'));

            $actions = [];
            if ($poUrl !== null) {
                $actions[] = GridAction::make(
                    key: 'detail',
                    label: __('common.actions.details'),
                    url: $poUrl,
                    primary: true,
                    icon: 'eye',
                );
            }
            if ($isImported && ! empty($hRow['benchmark_line_hash']) && $canDelete) {
                $actions[] = GridAction::make(
                    key: 'delete_benchmark',
                    label: __($rp.'.historical_import.delete_action_label', ['po' => $hRow['po_number'], 'material' => $hRow['material_name']]),
                    url: PortalPath::routePath($routePrefix.'.benchmark.lines.destroy', (string) $hRow['benchmark_line_hash'], $request),
                    method: 'DELETE',
                    primary: true,
                    tone: 'danger',
                    icon: 'trash-2',
                    confirm: true,
                    confirmTitle: __($rp.'.historical_import.delete_confirm_title', ['po' => $hRow['po_number']]),
                    confirmMessage: __($rp.'.historical_import.delete_confirm_text', ['po' => $hRow['po_number'], 'material' => $hRow['material_name']]),
                );
            }

            $rangeClass = (string) ($hRow['range_classification'] ?? '-');
            $rows[] = GridResponse::row(
                id: $rowId,
                cells: [
                    'po_number' => $poCell,
                    'material_name' => GridCells::text(
                        raw: (string) $hRow['material_name'],
                        formatted: (string) $hRow['material_name'],
                        subtitle: ! empty($hRow['shape']) ? (string) $hRow['shape'] : null,
                    ),
                    'dimension_display' => GridCells::text((string) ($hRow['dimension_display'] ?? '-'), (string) ($hRow['dimension_display'] ?? '-')),
                    'range_classification' => GridCells::status(
                        raw: $rangeClass,
                        label: $rangeClass,
                        tone: $rangeClass !== '-' ? 'info' : 'neutral',
                    ),
                    'supplier' => GridCells::text((string) ($hRow['supplier'] ?? '-'), (string) ($hRow['supplier'] ?? '-')),
                    'price_per_kg' => GridCells::money($priceExact, $priceFormatted, (string) $hRow['currency'], 4),
                    'converted_price_per_kg' => $convertedCell,
                    'po_created_at' => GridCells::date(
                        raw: $poDate ? BusinessTime::toBusiness($poDate)->toDateString() : null,
                        formatted: $poDate ? $this->formatter->timestamp($poDate, 'date') : '—',
                    ),
                    'po_status' => $statusCell,
                ],
                actions: $actions,
            );
        }

        return ['page' => $page, 'rows' => $rows, 'enriched' => $enriched];
    }

    // ---------------------------------------------------------------------
    // Tab 3: Legacy Archive (`purchasing.reference_prices.legacy`)
    // ---------------------------------------------------------------------

    /**
     * @return list<array<string, mixed>>
     */
    public function legacyColumnDefinitions(): array
    {
        $rp = 'materials.reference_prices';
        $shapeOptions = array_map(static fn (string $s): array => ['value' => $s, 'label' => $s], self::SHAPES);
        $statusOptions = [
            ['value' => MaterialReferencePrice::STATUS_ACTIVE, 'label' => __($rp.'.status_active')],
            ['value' => MaterialReferencePrice::STATUS_VOID, 'label' => __($rp.'.status_void')],
        ];

        $columns = [
            ['field' => 'material_code', 'headerName' => __($rp.'.material_code'), 'type' => 'text', 'filter' => 'text', 'sortable' => true, 'pinned' => 'left', 'lockPinned' => true, 'lockVisible' => true, 'width' => 170, 'minWidth' => 140],
            ['field' => 'shape', 'headerName' => __($rp.'.shape'), 'type' => 'text', 'filter' => 'select', 'filterOptions' => $shapeOptions, 'sortable' => true, 'width' => 115, 'minWidth' => 95],
            ['field' => 'dimension_range', 'headerName' => __($rp.'.key_dimension'), 'type' => 'text', 'filter' => false, 'sortable' => true, 'width' => 165, 'minWidth' => 135],
            ['field' => 'price_per_kg', 'headerName' => __($rp.'.price_per_kg'), 'type' => 'money', 'filter' => 'number', 'sortable' => true, 'align' => 'right', 'width' => 165, 'minWidth' => 135],
            ['field' => 'valid_from', 'headerName' => __($rp.'.valid_from'), 'type' => 'date', 'filter' => 'date', 'sortable' => true, 'width' => 130, 'minWidth' => 115],
            ['field' => 'valid_until', 'headerName' => __($rp.'.valid_until'), 'type' => 'date', 'filter' => 'date', 'sortable' => true, 'width' => 135, 'minWidth' => 115],
            ['field' => 'version_no', 'headerName' => __($rp.'.version'), 'type' => 'number', 'filter' => 'number', 'sortable' => true, 'align' => 'right', 'width' => 100, 'minWidth' => 85],
            ['field' => 'status', 'headerName' => __($rp.'.status'), 'type' => 'status', 'filter' => 'select', 'filterOptions' => $statusOptions, 'sortable' => true, 'width' => 125, 'minWidth' => 105],
        ];

        if (ProcurementFeatures::legacyReferencePriceWritesEnabled()) {
            $columns[] = ['field' => 'actions', 'headerName' => __($rp.'.actions'), 'type' => 'actions', 'sortable' => false, 'filter' => false, 'pinned' => 'right', 'lockPinned' => true, 'lockVisible' => true, 'width' => 165, 'minWidth' => 140, 'align' => 'right'];
        }

        return $columns;
    }

    public function legacyGridResponse(Request $request, string $routePrefix): GridResponse
    {
        $resolved = $this->executeLegacy($request, $routePrefix, isSsr: false);

        return new GridResponse(page: $resolved['page'], rows: $resolved['rows']);
    }

    /**
     * @return array<string, mixed>
     */
    public function legacySsr(Request $request, string $routePrefix): array
    {
        $pageSize = $this->resolvedPageSize($request);
        $resolved = $this->executeLegacy($request, $routePrefix, $pageSize, isSsr: true);

        /** @var GridPageResult $page */
        $page = $resolved['page'];
        $paginator = new LengthAwarePaginator(
            items: $page->rows,
            total: $page->total,
            perPage: $page->request->perPage,
            currentPage: $page->request->page,
            options: [
                'path' => $request->url(),
                'query' => $request->query(),
            ],
        );

        return [
            'legacyPrices' => $paginator,
            'legacyGridColumns' => $this->legacyColumnDefinitions(),
            'legacyGridInitialRows' => $resolved['rows'],
            'legacyGridInitialPagination' => $page->pagination(),
            'legacyGridPageSize' => $pageSize,
            'legacyTableViewPayload' => TableViewRegistry::ssrPayload($request->user(), self::TABLE_KEY_LEGACY, $request),
        ];
    }

    /**
     * @return array{page: GridPageResult, rows: list<array<string, mixed>>}
     */
    private function executeLegacy(Request $request, string $routePrefix, ?int $defaultPerPage = null, bool $isSsr = true): array
    {
        $gridRequest = GridRequest::fromHttpRequest($request, $defaultPerPage);

        $hasQbeStatus = array_key_exists('status', $gridRequest->filters);
        $rawStatus = $request->filled('status')
            ? GridRequest::queryString($request, 'status', MaterialReferencePrice::STATUS_ACTIVE)
            : ($isSsr ? MaterialReferencePrice::STATUS_ACTIVE : 'all');
        if (! $isSsr && $hasQbeStatus) {
            $rawStatus = 'all';
        }
        $status = in_array($rawStatus, [MaterialReferencePrice::STATUS_ACTIVE, MaterialReferencePrice::STATUS_VOID, 'all'], true)
            ? $rawStatus
            : ($isSsr ? MaterialReferencePrice::STATUS_ACTIVE : 'all');
        $rawShape = $request->query('shape');
        $shape = ($isSsr || ! array_key_exists('shape', $gridRequest->filters)) && is_string($rawShape) && in_array($rawShape, self::SHAPES, true)
            ? $rawShape
            : null;
        $rawCurrency = $request->query('currency');
        $currency = is_string($rawCurrency) && in_array($rawCurrency, ExchangeRate::CURRENCIES, true) ? $rawCurrency : null;

        $query = MaterialReferencePrice::query()
            ->with(['materialMaster:id,material_code', 'creator:id,name', 'voider:id,name'])
            ->when($status !== 'all', static fn (EloquentBuilder $q) => $q->where('material_reference_prices.status', $status))
            ->when($shape !== null, static fn (EloquentBuilder $q) => $q->where('material_reference_prices.shape', $shape))
            ->when($currency !== null, static fn (EloquentBuilder $q) => $q->where('material_reference_prices.currency', $currency));

        $columns = new GridColumnMap([
            GridColumn::text(
                key: 'material_code',
                sortable: true,
                sortUsing: static fn (EloquentBuilder $q, string $dir) => $q->orderByRaw('('.self::LEGACY_MATERIAL_CODE_SQL.') '.($dir === 'desc' ? 'DESC' : 'ASC')),
                filterable: true,
                filterUsing: static fn (EloquentBuilder $q, GridFilterCriterion $c) => self::applySubqueryText($q, self::LEGACY_MATERIAL_CODE_SQL, $c),
                searchable: true,
                searchUsing: static function (EloquentBuilder $q, string $term): void {
                    $q->whereHas('materialMaster', static function (EloquentBuilder $mm) use ($term): void {
                        GridQueryApplier::applyLike($mm, 'material_masters.material_code', $term, GridFilterCriterion::OP_CONTAINS);
                    });
                },
            ),
            GridColumn::enum('shape', dbColumn: 'material_reference_prices.shape', allowedValues: self::SHAPES, sortable: true, filterable: true),
            GridColumn::number('dimension_range', dbColumn: 'material_reference_prices.dimension_min', sortable: true),
            GridColumn::number('price_per_kg', dbColumn: 'material_reference_prices.price_per_kg', sortable: true, filterable: true),
            GridColumn::date('valid_from', dbColumn: 'material_reference_prices.valid_from', sortable: true, filterable: true),
            GridColumn::date('valid_until', dbColumn: 'material_reference_prices.valid_until', sortable: true, filterable: true),
            GridColumn::number('version_no', dbColumn: 'material_reference_prices.version_no', sortable: true, filterable: true),
            GridColumn::enum(
                key: 'status',
                dbColumn: 'material_reference_prices.status',
                allowedValues: [MaterialReferencePrice::STATUS_ACTIVE, MaterialReferencePrice::STATUS_VOID],
                sortable: true,
                filterable: true,
            ),
        ]);

        $page = GridQueryApplier::apply(
            query: $query,
            request: $gridRequest,
            columns: $columns,
            defaultOrder: static fn (EloquentBuilder $q) => $q
                ->orderBy('material_reference_prices.material_master_id')
                ->orderBy('material_reference_prices.shape')
                ->orderBy('material_reference_prices.currency')
                ->orderBy('material_reference_prices.dimension_min')
                ->orderByDesc('material_reference_prices.valid_from'),
            tieBreaker: static fn (EloquentBuilder $q) => $q->orderByDesc('material_reference_prices.id'),
        );

        $rp = 'materials.reference_prices';
        $rows = [];
        /** @var MaterialReferencePrice $price */
        $writesEnabled = ProcurementFeatures::legacyReferencePriceWritesEnabled();
        foreach ($page->rows as $price) {
            $materialCode = (string) ($price->materialMaster?->material_code ?? '—');
            $isActive = $price->status === MaterialReferencePrice::STATUS_ACTIVE;
            $priceExact = Money::normalize($price->price_per_kg ?? '0', 4);
            $versionNo = (int) ($price->version_no ?? 1);
            $actions = [];
            if ($writesEnabled) {
                $notesUrl = PortalPath::routePath($routePrefix.'.notes', $price, $request);
                $supersedeUrl = PortalPath::routePath($routePrefix.'.supersede', $price, $request);
                $voidUrl = PortalPath::routePath($routePrefix.'.void', $price, $request);

                $actions = [
                    GridAction::make(
                        key: 'edit_notes',
                        label: __($rp.'.edit_notes'),
                        url: $notesUrl,
                        method: 'PATCH',
                        primary: true,
                        tone: 'default',
                        icon: 'pencil',
                    ),
                ];
                if ($isActive) {
                    $actions[] = GridAction::make(
                        key: 'supersede_price',
                        label: __($rp.'.supersede'),
                        url: $supersedeUrl,
                        method: 'POST',
                        tone: 'default',
                        icon: 'refresh-cw',
                    );
                    $actions[] = GridAction::make(
                        key: 'void_price',
                        label: __($rp.'.rules.action_void', ['material' => $materialCode]),
                        url: $voidUrl,
                        method: 'POST',
                        tone: 'danger',
                        icon: 'trash-2',
                    );
                }
            }

            $rows[] = GridResponse::row(
                id: (string) $price->getRouteKey(),
                cells: [
                    'material_code' => GridCells::text($materialCode, $materialCode),
                    'shape' => GridCells::text((string) $price->shape, (string) $price->shape),
                    'dimension_range' => GridCells::text(
                        raw: (string) $price->dimension_min,
                        formatted: $price->dimension_min.'–'.$price->dimension_max.' mm',
                    ),
                    'price_per_kg' => GridCells::money(
                        raw: $priceExact,
                        formatted: $price->currency.' '.number_format((float) $priceExact, 4),
                        currency: (string) $price->currency,
                        scale: 4,
                    ),
                    'valid_from' => GridCells::date(
                        raw: $price->valid_from,
                        formatted: $price->valid_from?->format('d/m/Y') ?? '—',
                    ),
                    'valid_until' => GridCells::date(
                        raw: $price->valid_until,
                        formatted: $price->valid_until ? $price->valid_until->format('d/m/Y') : __($rp.'.open_ended'),
                    ),
                    'version_no' => GridCells::number($versionNo, 'v'.$versionNo, maxDecimals: 0),
                    'status' => GridCells::status(
                        raw: (string) $price->status,
                        label: $isActive ? __($rp.'.status_active') : __($rp.'.status_void'),
                        tone: $isActive ? 'success' : 'neutral',
                    ),
                ],
                actions: $actions,
                extraMeta: array_filter([
                    'material_code' => $materialCode,
                    'notes' => (string) ($price->notes ?? ''),
                    'notes_url' => $writesEnabled ? PortalPath::routePath($routePrefix.'.notes', $price, $request) : null,
                    'supersede_url' => $writesEnabled ? PortalPath::routePath($routePrefix.'.supersede', $price, $request) : null,
                    'void_url' => $writesEnabled ? PortalPath::routePath($routePrefix.'.void', $price, $request) : null,
                ], static fn ($value): bool => $value !== null),
            );
        }

        return ['page' => $page, 'rows' => $rows];
    }

    private function resolvedPageSize(Request $request): int
    {
        $user = $request->user();
        $prefs = $user ? $this->preferences->for($user) : [];
        $pageSize = (int) ($prefs['page_size'] ?? GridRequest::DEFAULT_PAGE_SIZE);

        return in_array($pageSize, GridRequest::ALLOWED_PAGE_SIZES, true)
            ? $pageSize
            : GridRequest::DEFAULT_PAGE_SIZE;
    }

    private function cloneRequestWithPageParam(Request $request, string $legacyPageParam): Request
    {
        if ($request->query->has('page') || ! $request->query->has($legacyPageParam)) {
            return $request;
        }
        $cloned = $request->duplicate();
        $cloned->query->set('page', $request->query($legacyPageParam));

        return $cloned;
    }

    private static function applySubqueryText(EloquentBuilder $query, string $subSql, GridFilterCriterion $criterion): void
    {
        $op = $criterion->op;
        if ($op === GridFilterCriterion::OP_EMPTY) {
            $query->whereRaw("({$subSql}) = ''");

            return;
        }
        if ($op === GridFilterCriterion::OP_NOT_EMPTY) {
            $query->whereRaw("({$subSql}) != ''");

            return;
        }
        $val = $criterion->val;
        if ($val === null || $val === '') {
            return;
        }
        if ($op === GridFilterCriterion::OP_EQ) {
            $query->whereRaw("({$subSql}) = ?", [$val]);

            return;
        }
        if ($op === GridFilterCriterion::OP_NEQ) {
            $query->whereRaw("({$subSql}) != ?", [$val]);

            return;
        }
        $escaped = GridQueryApplier::escapeLike((string) $val, '!');
        $pattern = match ($op) {
            GridFilterCriterion::OP_STARTS => $escaped.'%',
            GridFilterCriterion::OP_ENDS => '%'.$escaped,
            default => '%'.$escaped.'%',
        };
        $operator = $op === GridFilterCriterion::OP_NOT_CONTAINS ? 'NOT LIKE' : 'LIKE';
        $query->whereRaw("({$subSql}) {$operator} ? ESCAPE '!'", [$pattern]);
    }
}
