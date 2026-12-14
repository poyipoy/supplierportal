<?php

namespace App\Support\Grid;

use App\Services\RegionalDisplayFormatter;
use App\Support\BusinessTime;
use App\Support\HashidCodec;
use App\Support\Money;
use App\Support\NumberFormat;
use App\Support\PortalPath;
use Carbon\Carbon;

/**
 * Local-mode AG Grid payloads for Purchasing Price Comparison (Historical tab).
 *
 * Rows come from HistoricalPriceQueryService, already converted to the analysis currency; this class only
 * presents them in the zero-HTML grid contract. The Company-Wide reference columns are always emitted and
 * start hidden: the grid toolbar toggle shows them without a second table on the page.
 */
final class PriceComparisonLocalGrids
{
    public const COMPANY_REFERENCE_FIELDS = ['company_ref_price', 'company_ref_delta'];

    /** Columns that only exist in the monthly (PO line) view of the supporting grid. */
    public const SUPPORTING_MONTHLY_FIELDS = ['pr_number', 'po_number', 'source', 'dimensions', 'category', 'supplier', 'source_currency', 'price_kg', 'converted_total', 'po_date', 'change_pct'];

    /** Columns that only exist in the yearly (weighted aggregate) view of the supporting grid. */
    public const SUPPORTING_YEARLY_FIELDS = ['year', 'volume', 'lowest', 'weighted_average', 'highest', 'yoy_change'];

    /**
     * One supporting grid serves both period views: the union of both column sets, with the inactive view
     * and the Company Ref. columns hidden. The page swaps visibility client-side when the period changes.
     * Server order is fixed (change % depends on it), so no column sorts; the Filter Row contract per column
     * comes from {@see HistoricalSupportingQbe}.
     *
     * @param  list<array{key: string, label: string}>  $categoryOptions  active reference-price categories
     * @return list<array<string, mixed>>
     */
    public static function historicalSupportingColumns(string $currency, string $periodView, RegionalDisplayFormatter $formatter, array $categoryOptions = []): array
    {
        $isYearly = $periodView === 'yearly';
        $pca = 'purchasing.comparison_analytics';
        $changeLabels = [
            'increased' => __($pca.'.change_increased'),
            'decreased' => __($pca.'.change_decreased'),
            'unchanged' => __($pca.'.change_unchanged'),
        ];
        $byField = [];
        foreach ([...self::historicalMonthly([], $currency, $formatter)['columns'], ...self::historicalYearly([], $currency, $formatter)['columns']] as $column) {
            $byField[$column['field']] ??= $column;
        }

        $order = ['pr_number', 'po_number', 'source', 'year', 'material', 'dimensions', 'category', 'supplier', 'source_currency', 'price_kg', 'converted_total', 'po_date', 'change_pct', 'volume', 'lowest', 'weighted_average', 'highest', 'yoy_change', ...self::COMPANY_REFERENCE_FIELDS];
        $columns = [];
        foreach ($order as $field) {
            $column = array_merge(
                $byField[$field],
                ['sortable' => false],
                HistoricalSupportingQbe::columnMeta($field, $categoryOptions, $changeLabels),
            );
            if (in_array($field, self::SUPPORTING_MONTHLY_FIELDS, true)) {
                $column['hide'] = $isYearly;
            } elseif (in_array($field, self::SUPPORTING_YEARLY_FIELDS, true)) {
                $column['hide'] = ! $isYearly;
            }
            $columns[] = $column;
        }

        return $columns;
    }

    /**
     * @param  iterable<array<string, mixed>>  $rows  monthly supporting lines
     * @return array{columns: list<array<string, mixed>>, rows: list<array<string, mixed>>, total: int, truncated: bool}
     */
    public static function historicalMonthly(iterable $rows, string $currency, RegionalDisplayFormatter $formatter): array
    {
        $map = new GridColumnMap([
            GridColumn::text('pr_number'),
            GridColumn::text('po_number'),
            GridColumn::text('source'),
            GridColumn::text('material'),
            GridColumn::text('dimensions'),
            GridColumn::text('category'),
            GridColumn::text('supplier'),
            GridColumn::text('source_currency'),
            GridColumn::number('price_kg'),
            GridColumn::number('converted_total'),
            GridColumn::date('po_date'),
            GridColumn::number('change_pct'),
            GridColumn::number('company_ref_price'),
            GridColumn::number('company_ref_delta'),
        ]);

        $built = LocalGridRows::make($map, $rows, static function (array $row, int $idx) use ($currency, $formatter): array {
            $prNumber = (string) ($row['pr_number'] ?? '-');
            $poNumber = (string) ($row['po_number'] ?? $row['purchase_order_number'] ?? '-');
            $isImported = (string) ($row['source_type'] ?? 'portal_po') === 'imported';
            // Root-relative like every grid link (GridUrl rejects hosts such as `adasi_portal.test`).
            $prUrl = ! empty($row['pr_id']) && ! empty($row['pr_url'])
                ? PortalPath::routePath('purchasing.requisitions.show', HashidCodec::encode((int) $row['pr_id']))
                : null;
            $poDate = ! empty($row['purchase_order_at'])
                ? BusinessTime::toBusiness(Carbon::parse((string) $row['purchase_order_at']))->format('Y-m-d')
                : null;
            $sourceCurrency = (string) ($row['currency'] ?? '');

            return GridResponse::row(
                id: 'hist-m-'.((string) ($row['row_key'] ?? $row['purchase_order_id'] ?? 'x')).'-'.$idx,
                cells: [
                    'pr_number' => $prUrl !== null
                        ? GridCells::link($prNumber, $prUrl, $prNumber)
                        : GridCells::text($prNumber),
                    'po_number' => GridCells::text($poNumber !== '' ? $poNumber : '-'),
                    'source' => $isImported
                        ? GridCells::status(raw: 'imported', label: __('purchasing.comparison_analytics.source_imported_benchmark'), tone: 'info')
                        : GridCells::status(raw: 'portal_po', label: __('purchasing.comparison_analytics.source_portal_po'), tone: 'neutral'),
                    'material' => GridCells::text((string) ($row['material_name'] ?? '-')),
                    'dimensions' => GridCells::text((string) ($row['dimension_display'] ?? '-')),
                    'category' => GridCells::text((string) ($row['range_classification'] ?? '-')),
                    'supplier' => GridCells::text((string) ($row['supplier'] ?? '-')),
                    'source_currency' => GridCells::text($sourceCurrency !== '' ? $sourceCurrency : '-'),
                    'price_kg' => GridCells::number(
                        raw: $row['price_per_kg'] ?? null,
                        formatted: self::price($row['price_per_kg'] ?? null, $sourceCurrency, $formatter),
                        maxDecimals: 4,
                        subtitle: is_string($row['annual_price_display'] ?? null) ? $row['annual_price_display'] : null,
                    ),
                    'converted_total' => GridCells::number(
                        raw: $row['total_idr'] ?? null,
                        formatted: ($row['total_idr'] ?? null) !== null
                            ? self::price($row['total_idr'], $currency, $formatter, 2)
                            : __('purchasing.comparison_analytics.rate_unavailable'),
                        maxDecimals: 2,
                    ),
                    'po_date' => GridCells::date(
                        $poDate,
                        formatted: is_string($row['purchase_order_at_display'] ?? null) && $row['purchase_order_at_display'] !== ''
                            ? $row['purchase_order_at_display']
                            : __('purchasing.copy.draft'),
                    ),
                    'change_pct' => self::changeCell($row['change_pct'] ?? null, $formatter),
                    ...self::companyReferenceCells($row, $currency, $formatter),
                ],
                actions: $prUrl !== null
                    ? [
                        GridAction::make(
                            key: 'detail',
                            label: __('common.actions.details'),
                            url: $prUrl,
                            primary: true,
                            icon: 'eye',
                        ),
                    ]
                    : [],
            );
        }, LocalGridRows::DEFAULT_CAP);

        return [
            'columns' => [
                ['field' => 'pr_number', 'headerName' => __('purchasing.copy.pr_number'), 'type' => 'link', 'width' => 155, 'minWidth' => 125, 'sortable' => true, 'filter' => 'text', 'searchable' => true, 'pinned' => 'left'],
                ['field' => 'po_number', 'headerName' => __('purchasing.comparison_analytics.po_number_column'), 'type' => 'text', 'width' => 155, 'minWidth' => 125, 'sortable' => true, 'filter' => 'text', 'searchable' => true],
                ['field' => 'source', 'headerName' => __('purchasing.comparison_analytics.source_column'), 'type' => 'status', 'width' => 115, 'minWidth' => 100, 'sortable' => true, 'filter' => 'text'],
                ['field' => 'material', 'headerName' => __('purchasing.copy.material'), 'type' => 'text', 'minWidth' => 170, 'flex' => 1.2, 'sortable' => true, 'filter' => 'text', 'searchable' => true, 'nameColumn' => true],
                ['field' => 'dimensions', 'headerName' => __('purchasing.copy.dimensions'), 'type' => 'text', 'width' => 150, 'minWidth' => 120, 'sortable' => true, 'filter' => 'text', 'searchable' => true],
                ['field' => 'category', 'headerName' => __('materials.reference_prices.rules.category_name'), 'type' => 'text', 'width' => 155, 'minWidth' => 130, 'sortable' => true, 'filter' => 'text', 'searchable' => true],
                ['field' => 'supplier', 'headerName' => __('purchasing.copy.supplier'), 'type' => 'text', 'minWidth' => 170, 'flex' => 1, 'sortable' => true, 'filter' => 'text', 'searchable' => true, 'nameColumn' => true],
                ['field' => 'source_currency', 'headerName' => __('purchasing.comparison_analytics.source_currency'), 'type' => 'text', 'width' => 115, 'minWidth' => 95, 'sortable' => true, 'filter' => 'text'],
                ['field' => 'price_kg', 'headerName' => __('purchasing.copy.price_kg'), 'type' => 'number', 'width' => 190, 'minWidth' => 160, 'sortable' => true, 'filter' => 'number', 'align' => 'right', 'stacked' => true],
                ['field' => 'converted_total', 'headerName' => __('purchasing.comparison_analytics.converted_total', ['currency' => $currency]), 'type' => 'number', 'width' => 170, 'minWidth' => 140, 'sortable' => true, 'filter' => 'number', 'align' => 'right'],
                ['field' => 'po_date', 'headerName' => __('purchasing.copy.po_date'), 'type' => 'date', 'width' => 130, 'minWidth' => 115, 'sortable' => true, 'filter' => 'date'],
                ['field' => 'change_pct', 'headerName' => __('purchasing.copy.change'), 'type' => 'number', 'width' => 130, 'minWidth' => 110, 'sortable' => true, 'filter' => 'number', 'align' => 'right'],
                ...self::companyReferenceColumns($currency),
            ],
            ...$built,
        ];
    }

    /**
     * @param  iterable<array<string, mixed>>  $rows  yearly weighted aggregates
     * @return array{columns: list<array<string, mixed>>, rows: list<array<string, mixed>>, total: int, truncated: bool}
     */
    public static function historicalYearly(iterable $rows, string $currency, RegionalDisplayFormatter $formatter): array
    {
        $map = new GridColumnMap([
            GridColumn::text('year'),
            GridColumn::text('material'),
            GridColumn::number('volume'),
            GridColumn::number('lowest'),
            GridColumn::number('weighted_average'),
            GridColumn::number('highest'),
            GridColumn::number('yoy_change'),
            GridColumn::number('company_ref_price'),
            GridColumn::number('company_ref_delta'),
        ]);

        $built = LocalGridRows::make($map, $rows, static function (array $row, int $idx) use ($currency, $formatter): array {
            return GridResponse::row(
                id: 'hist-y-'.((string) ($row['period_sort'] ?? $idx)).'-'.$idx,
                cells: [
                    'year' => GridCells::text((string) ($row['period'] ?? '-')),
                    'material' => GridCells::text((string) ($row['material_label'] ?? $row['material_name'] ?? '-')),
                    'volume' => GridCells::number(
                        raw: $row['total_kg'] ?? null,
                        formatted: self::historyBasis($row['po_count'] ?? 0, $row['total_kg'] ?? 0, $formatter),
                        maxDecimals: 4,
                    ),
                    'lowest' => self::priceCell($row['min_idr'] ?? null, $currency, $formatter),
                    'weighted_average' => self::priceCell($row['price_idr'] ?? null, $currency, $formatter),
                    'highest' => self::priceCell($row['max_idr'] ?? null, $currency, $formatter),
                    'yoy_change' => self::changeCell($row['change_pct'] ?? null, $formatter),
                    ...self::companyReferenceCells($row, $currency, $formatter),
                ],
            );
        }, LocalGridRows::DEFAULT_CAP);

        return [
            'columns' => [
                ['field' => 'year', 'headerName' => __('purchasing.copy.year'), 'type' => 'text', 'width' => 100, 'minWidth' => 85, 'sortable' => true, 'filter' => 'text', 'searchable' => true, 'pinned' => 'left'],
                ['field' => 'material', 'headerName' => __('purchasing.copy.material'), 'type' => 'text', 'minWidth' => 180, 'flex' => 1.3, 'sortable' => true, 'filter' => 'text', 'searchable' => true, 'nameColumn' => true],
                ['field' => 'volume', 'headerName' => __('purchasing.comparison_analytics.volume'), 'type' => 'number', 'width' => 170, 'minWidth' => 140, 'sortable' => true, 'filter' => 'number', 'align' => 'right'],
                ['field' => 'lowest', 'headerName' => __('purchasing.copy.lowest_price'), 'type' => 'number', 'width' => 160, 'minWidth' => 130, 'sortable' => true, 'filter' => 'number', 'align' => 'right'],
                ['field' => 'weighted_average', 'headerName' => __('purchasing.comparison_analytics.average_per_kg', ['currency' => $currency]), 'type' => 'number', 'width' => 180, 'minWidth' => 150, 'sortable' => true, 'filter' => 'number', 'align' => 'right'],
                ['field' => 'highest', 'headerName' => __('purchasing.copy.highest_price'), 'type' => 'number', 'width' => 160, 'minWidth' => 130, 'sortable' => true, 'filter' => 'number', 'align' => 'right'],
                ['field' => 'yoy_change', 'headerName' => __('purchasing.comparison_analytics.yoy_change'), 'type' => 'number', 'width' => 120, 'minWidth' => 100, 'sortable' => true, 'filter' => 'number', 'align' => 'right'],
                ...self::companyReferenceColumns($currency),
            ],
            ...$built,
        ];
    }

    /**
     * @param  iterable<array<string, mixed>>  $perMaterial  summary['per_material']
     * @return array{columns: list<array<string, mixed>>, rows: list<array<string, mixed>>, total: int, truncated: bool}
     */
    public static function historicalPerMaterialSummary(iterable $perMaterial, string $currency, RegionalDisplayFormatter $formatter): array
    {
        $map = new GridColumnMap([
            GridColumn::text('material'),
            GridColumn::number('best'),
            GridColumn::number('weighted_average'),
            GridColumn::number('average_change'),
            GridColumn::number('total_change'),
            GridColumn::number('volume'),
        ]);

        $built = LocalGridRows::make($map, $perMaterial, static function (array $row, int $idx) use ($currency, $formatter): array {
            return GridResponse::row(
                id: 'hist-s-'.((string) ($row['index'] ?? $idx)),
                cells: [
                    'material' => GridCells::text((string) ($row['label'] ?? $row['material_name'] ?? '-')),
                    'best' => self::priceCell($row['best'] ?? null, $currency, $formatter),
                    'weighted_average' => self::priceCell($row['weighted_average'] ?? null, $currency, $formatter),
                    'average_change' => self::changeCell($row['average_change_pct'] ?? null, $formatter),
                    'total_change' => self::changeCell($row['total_change_pct'] ?? null, $formatter),
                    'volume' => GridCells::number(
                        raw: $row['total_kg'] ?? null,
                        formatted: self::historyBasis($row['po_count'] ?? 0, $row['total_kg'] ?? 0, $formatter),
                        maxDecimals: 4,
                    ),
                ],
            );
        }, 50);

        return [
            'columns' => [
                ['field' => 'material', 'headerName' => __('purchasing.copy.material'), 'type' => 'text', 'minWidth' => 200, 'flex' => 1.4, 'sortable' => true, 'filter' => 'text', 'searchable' => true, 'nameColumn' => true, 'pinned' => 'left'],
                ['field' => 'best', 'headerName' => __('purchasing.comparison_analytics.best_price'), 'type' => 'number', 'width' => 160, 'minWidth' => 130, 'sortable' => true, 'filter' => 'number', 'align' => 'right'],
                ['field' => 'weighted_average', 'headerName' => __('purchasing.comparison_analytics.weighted_average'), 'type' => 'number', 'width' => 170, 'minWidth' => 140, 'sortable' => true, 'filter' => 'number', 'align' => 'right'],
                ['field' => 'average_change', 'headerName' => __('purchasing.copy.average_change_per_period'), 'type' => 'number', 'width' => 170, 'minWidth' => 130, 'sortable' => true, 'filter' => 'number', 'align' => 'right'],
                ['field' => 'total_change', 'headerName' => __('purchasing.copy.total_change_initial_to_latest'), 'type' => 'number', 'width' => 180, 'minWidth' => 140, 'sortable' => true, 'filter' => 'number', 'align' => 'right'],
                ['field' => 'volume', 'headerName' => __('purchasing.comparison_analytics.volume'), 'type' => 'number', 'width' => 170, 'minWidth' => 140, 'sortable' => true, 'filter' => 'number', 'align' => 'right'],
            ],
            ...$built,
        ];
    }

    /**
     * Inter-supplier Commercial Overview. Rows keep the supplier order of the matrix; the recommendation
     * itself is decided by the view (lowest Total Price/kg among the widest coverage) and only labelled here.
     *
     * @param  array<int|string, array{name: string, total: float|int, total_price_per_kg_idr: float|int}>  $validTotals  keyed by quotation id
     * @param  array<int|string, int>  $supplierWins  lowest-price item count keyed by quotation id
     * @return array{columns: list<array<string, mixed>>, rows: list<array<string, mixed>>, total: int, truncated: bool}
     */
    public static function commercialOverview(array $validTotals, array $supplierWins, int|string|null $recommendedId, RegionalDisplayFormatter $formatter): array
    {
        $map = new GridColumnMap([
            GridColumn::text('supplier'),
            GridColumn::number('total_price_per_kg'),
            GridColumn::number('estimated_total'),
            GridColumn::number('lowest_items'),
            GridColumn::text('position'),
        ]);

        $entries = [];
        foreach ($validTotals as $quotationId => $data) {
            $entries[] = ['quotation_id' => $quotationId, ...$data];
        }

        $rupiah = static fn (mixed $value): string => 'Rp '.$formatter->groupedDecimal($value, 2, 'indonesian');

        $built = LocalGridRows::make($map, $entries, static function (array $entry) use ($supplierWins, $recommendedId, $rupiah): array {
            $quotationId = $entry['quotation_id'];
            $isBest = $recommendedId !== null && (string) $recommendedId === (string) $quotationId;

            return GridResponse::row(
                id: 'commercial-'.$quotationId,
                cells: [
                    'supplier' => GridCells::text((string) $entry['name']),
                    'total_price_per_kg' => GridCells::number(raw: $entry['total_price_per_kg_idr'], formatted: $rupiah($entry['total_price_per_kg_idr']), maxDecimals: 4),
                    'estimated_total' => GridCells::number(raw: $entry['total'], formatted: $rupiah($entry['total']), maxDecimals: 4),
                    'lowest_items' => GridCells::number(raw: (int) ($supplierWins[$quotationId] ?? 0), maxDecimals: 0),
                    'position' => $isBest
                        ? GridCells::status(raw: 'best_total', label: __('purchasing.copy.best_total'), tone: 'success', icon: 'star')
                        : GridCells::status(raw: 'alternative', label: __('purchasing.copy.alternative'), tone: 'neutral'),
                ],
            );
        });

        return [
            'columns' => [
                ['field' => 'supplier', 'headerName' => __('purchasing.copy.supplier'), 'type' => 'text', 'minWidth' => 200, 'flex' => 1.4, 'sortable' => true, 'filter' => 'text', 'searchable' => true, 'nameColumn' => true, 'pinned' => 'left'],
                ['field' => 'total_price_per_kg', 'headerName' => __('purchasing.copy.total_price_per_kg_idr'), 'type' => 'number', 'width' => 190, 'minWidth' => 160, 'sortable' => true, 'filter' => 'number', 'align' => 'right'],
                ['field' => 'estimated_total', 'headerName' => __('purchasing.copy.estimated_total'), 'type' => 'number', 'width' => 200, 'minWidth' => 160, 'sortable' => true, 'filter' => 'number', 'align' => 'right'],
                ['field' => 'lowest_items', 'headerName' => __('purchasing.copy.lowest_price_items'), 'type' => 'number', 'width' => 160, 'minWidth' => 130, 'sortable' => true, 'filter' => 'number', 'align' => 'right'],
                ['field' => 'position', 'headerName' => __('purchasing.copy.position'), 'type' => 'status', 'width' => 160, 'minWidth' => 140, 'sortable' => true, 'filter' => 'text'],
            ],
            ...$built,
        ];
    }

    /**
     * Company-Wide Reference dialog (Infor "References" zoom): one compact row per rule category and
     * business year of a material. The individual PO lines live on the Historical Benchmark page.
     *
     * @param  iterable<array<string, mixed>>  $categories  benchmark item['categories']
     * @return array{columns: list<array<string, mixed>>, rows: list<array<string, mixed>>, total: int, truncated: bool}
     */
    public static function referenceCategories(iterable $categories, string $currency, RegionalDisplayFormatter $formatter): array
    {
        $flat = [];
        foreach ($categories as $category) {
            foreach ($category['years'] ?? [] as $year) {
                $flat[] = ['category' => $category, 'year' => $year];
            }
        }

        $map = new GridColumnMap([
            GridColumn::text('category'),
            GridColumn::text('year'),
            GridColumn::number('weighted_average'),
            GridColumn::number('best_price'),
            GridColumn::number('last_purchase'),
            GridColumn::number('volume'),
        ]);

        $built = LocalGridRows::make($map, $flat, static function (array $entry) use ($currency, $formatter): array {
            $category = $entry['category'];
            $row = $entry['year'];
            $year = (string) ($row['year'] ?? '');
            $imported = (int) ($row['imported_line_count'] ?? 0);

            return GridResponse::row(
                id: 'ref-'.((string) ($category['category_key'] ?? '')).'-'.$year,
                cells: [
                    'category' => GridCells::text(
                        (string) ($category['category_name'] ?? $category['category_key'] ?? '-'),
                        subtitle: ! empty($category['dimension_range']) ? (string) $category['dimension_range'] : null,
                    ),
                    'year' => ! empty($row['is_ytd'])
                        ? GridCells::status(raw: $year, label: $year.' · YTD', tone: 'info')
                        : GridCells::text($year !== '' ? $year : '-'),
                    'weighted_average' => self::priceCell($row['weighted_average'] ?? null, $currency, $formatter),
                    'best_price' => self::priceCell($row['lowest'] ?? null, $currency, $formatter),
                    'last_purchase' => self::priceCell($row['last_purchase'] ?? null, $currency, $formatter),
                    'volume' => GridCells::number(
                        raw: $row['total_kg'] ?? null,
                        formatted: self::historyBasis($row['po_count'] ?? 0, $row['total_kg'] ?? 0, $formatter),
                        maxDecimals: 4,
                        subtitle: $imported > 0
                            ? trans_choice('purchasing.comparison_analytics.company_ref_imported_lines', $imported, ['count' => $imported])
                            : null,
                    ),
                ],
            );
        }, LocalGridRows::DEFAULT_CAP);

        return [
            'columns' => [
                ['field' => 'category', 'headerName' => __('materials.reference_prices.rules.category_name'), 'type' => 'text', 'width' => 200, 'minWidth' => 160, 'sortable' => true, 'filter' => 'text', 'pinned' => 'left', 'nameColumn' => true, 'stacked' => true],
                ['field' => 'year', 'headerName' => __('annual_rates.year'), 'type' => 'text', 'width' => 120, 'minWidth' => 100, 'sortable' => true, 'filter' => 'text'],
                ['field' => 'weighted_average', 'headerName' => __('purchasing.comparison_analytics.weighted_average'), 'type' => 'number', 'minWidth' => 160, 'flex' => 1, 'sortable' => true, 'filter' => 'number', 'align' => 'right'],
                ['field' => 'best_price', 'headerName' => __('purchasing.comparison_analytics.best_price'), 'type' => 'number', 'minWidth' => 150, 'flex' => 1, 'sortable' => true, 'filter' => 'number', 'align' => 'right'],
                ['field' => 'last_purchase', 'headerName' => __('materials.reference_prices.historical.last_purchase_label'), 'type' => 'number', 'minWidth' => 150, 'flex' => 1, 'sortable' => true, 'filter' => 'number', 'align' => 'right'],
                ['field' => 'volume', 'headerName' => __('purchasing.comparison_analytics.volume'), 'type' => 'number', 'minWidth' => 170, 'flex' => 1, 'sortable' => true, 'filter' => 'number', 'align' => 'right', 'stacked' => true],
            ],
            ...$built,
        ];
    }

    /**
     * PR mode: "Quotation history by PR item". One row per supplier and PR item; values arrive pre-formatted
     * from HistoricalPriceComparisonController::presentHistoryRow(). Row operations (open the current or the
     * previous quotation, open the history drawer) are toolbar actions; `history` is a POST action the page
     * intercepts through `adasi:ag-grid:action` and never submits.
     *
     * @param  list<array{item: array{hash: string, label: string}, rows: list<array<string, mixed>>}>  $historyGroups
     * @param  array<string, string>  $statusMessages
     * @return array{columns: list<array<string, mixed>>, rows: list<array<string, mixed>>, total: int, truncated: bool}
     */
    public static function quotationHistory(array $historyGroups, array $statusMessages, string $historyUrl): array
    {
        $map = new GridColumnMap([
            GridColumn::text('material'),
            GridColumn::text('supplier'),
            GridColumn::text('current'),
            GridColumn::text('previous'),
            GridColumn::number('difference'),
            GridColumn::text('status'),
            GridColumn::text('history'),
        ]);

        $flat = [];
        foreach ($historyGroups as $group) {
            foreach ($group['rows'] as $row) {
                $flat[] = ['item' => $group['item'], 'row' => $row];
            }
        }

        $qh = static fn (string $key, array $replace = []): string => __('purchasing.quotation_history.'.$key, $replace);

        $built = LocalGridRows::make($map, $flat, static function (array $entry) use ($qh, $statusMessages, $historyUrl): array {
            $item = $entry['item'];
            $row = $entry['row'];
            $current = $row['current'] ?? null;
            $previous = $row['previous'] ?? null;
            $supplierName = (string) ($row['supplier']['name'] ?? '-');
            $status = (string) ($row['status'] ?? '');

            if ($status === 'ambiguous') {
                $sources = $row['sources'] ?? [];
                $currentCell = GridCells::text(
                    $qh('ambiguous_message', ['count' => count($sources)]),
                    subtitle: implode(' · ', array_map(static fn (array $source, int $index): string => $qh('view_source', ['number' => $index + 1]).' '.$source['price_display'], $sources, array_keys($sources))),
                );
            } elseif ($current !== null) {
                $currentCell = GridCells::text(
                    $current['price_display'].'/kg',
                    tooltip: $current['status'] === 'rejected' ? $current['status_label'] : null,
                    subtitle: implode(' · ', array_filter([__('annual_rates.original', ['price' => $current['original_display']]), $current['rate_display'], $current['date_display']])),
                );
            } else {
                $currentCell = GridCells::text(null);
            }

            if ($previous !== null) {
                $notes = array_filter([
                    $previous['status'] === 'rejected' ? $previous['status_label'] : null,
                    ! empty($row['reference_only']) ? $qh('reference_only') : null,
                    ...array_map(static fn (array $diff): string => $qh('spec_diff_line', ['label' => $diff['label'], 'current' => $diff['current'], 'previous' => $diff['previous']]), $row['spec_diff'] ?? []),
                    ! empty($previous['as_requested']) ? $previous['spec_display'] : null,
                ]);
                $previousCell = GridCells::text(
                    $previous['price_display'].'/kg',
                    tooltip: $notes === [] ? null : implode(' · ', $notes),
                    subtitle: implode(' · ', array_filter([
                        $previous['po_number'] ?? '-',
                        $previous['date_display'],
                        $qh('from_pr', ['pr' => $previous['pr_number'] ?? '-']),
                    ])),
                );
            } elseif ($status === 'different_spec') {
                $previousCell = GridCells::text(trans_choice('purchasing.quotation_history.different_spec_message', (int) ($row['history_count'] ?? 0), [
                    'count' => $row['history_count'],
                    'spec' => $row['key_dimension_display'] ?? '-',
                ]));
            } else {
                $previousCell = GridCells::text($statusMessages[$status] ?? null);
            }

            $direction = $row['direction'] ?? null;
            if (($row['diff_display'] ?? null) !== null) {
                $directionKey = $direction > 0 ? 'higher' : ($direction < 0 ? 'lower' : 'unchanged');
                $differenceCell = GridCells::number(
                    raw: $row['diff_pct'] ?? null,
                    formatted: $row['diff_pct_display'].' '.$qh($directionKey),
                    maxDecimals: 4,
                    subtitle: implode(' · ', array_filter([
                        $row['diff_display'].'/kg',
                        ! empty($row['fx_note']) ? $qh('incl_fx') : null,
                        ! empty($row['indicative']) ? $qh('indicative') : null,
                    ])),
                    subtitleTone: $direction > 0 ? 'error' : ($direction < 0 ? 'success' : null),
                );
            } else {
                $differenceCell = GridCells::number(null);
            }

            $statusNote = null;
            if ($status === 'ambiguous') {
                $statusNote = $qh('ambiguous_message', ['count' => count($row['sources'] ?? [])]);
            } elseif (! empty($row['indicative'])) {
                $statusNote = implode(' · ', array_filter([
                    ($row['spec_diff_display'] ?? '') !== '' ? $qh('indicative_spec', ['fields' => $row['spec_diff_display']]) : null,
                    ($row['unverified_display'] ?? '') !== '' ? $qh('indicative_basis', ['fields' => $row['unverified_display']]) : null,
                ])) ?: null;
            }

            $actions = [];
            if ($current !== null) {
                $actions[] = GridAction::make(
                    key: 'view_current',
                    label: $qh('view_detail_label', ['pr' => $current['pr_number'] ?? '-', 'supplier' => $supplierName]),
                    url: self::rootRelative($current['detail_url']),
                    primary: true,
                    icon: 'external-link',
                );
            }
            foreach ($status === 'ambiguous' ? ($row['sources'] ?? []) : [] as $index => $source) {
                $actions[] = GridAction::make(
                    key: 'view_source_'.($index + 1),
                    label: $qh('view_source', ['number' => $index + 1]),
                    url: self::rootRelative($source['detail_url']),
                    icon: 'external-link',
                );
            }
            if ($previous !== null) {
                $actions[] = GridAction::make(
                    key: 'view_previous',
                    label: $qh('view_detail_label', ['pr' => $previous['pr_number'] ?? '-', 'supplier' => $supplierName]),
                    url: self::rootRelative($previous['detail_url']),
                    icon: 'file-text',
                );
            }
            if ($current !== null && (int) ($row['history_count'] ?? 0) > 0) {
                $actions[] = GridAction::make(
                    key: 'history',
                    label: $qh('history_action_label', ['supplier' => $supplierName, 'material' => $item['label']]),
                    url: $historyUrl,
                    method: 'POST',
                    icon: 'history',
                );
            }

            return GridResponse::row(
                id: 'qh-'.$item['hash'].'-'.($row['supplier']['hash'] ?? ''),
                cells: [
                    'material' => GridCells::text((string) $item['label']),
                    'supplier' => GridCells::text($supplierName),
                    'current' => $currentCell,
                    'previous' => $previousCell,
                    'difference' => $differenceCell,
                    'status' => GridCells::status(
                        raw: $status,
                        label: (string) ($row['status_label'] ?? $status),
                        tone: (string) ($row['status_tone'] ?? 'neutral'),
                        subtitle: $statusNote,
                    ),
                    'history' => GridCells::text(($row['history_count'] ?? null) === null
                        ? null
                        : $qh('history_counts', ['comparable' => $row['comparable_count'], 'total' => $row['history_count']])),
                ],
                actions: $actions,
                extraMeta: [
                    'history_drawer' => [
                        'pr_item' => (string) ($row['pr_item_hash'] ?? $item['hash']),
                        'supplier' => (string) ($row['supplier']['hash'] ?? ''),
                        'title' => $qh('drawer_subtitle', ['supplier' => $supplierName, 'material' => $item['label']]),
                    ],
                ],
            );
        }, LocalGridRows::DEFAULT_CAP);

        return [
            'columns' => [
                ['field' => 'material', 'headerName' => __('purchasing.copy.material'), 'type' => 'text', 'width' => 240, 'minWidth' => 180, 'sortable' => true, 'filter' => 'text', 'searchable' => true, 'pinned' => 'left'],
                ['field' => 'supplier', 'headerName' => $qh('col_supplier'), 'type' => 'text', 'width' => 220, 'minWidth' => 170, 'sortable' => true, 'filter' => 'text', 'searchable' => true, 'pinned' => 'left', 'nameColumn' => true],
                ['field' => 'current', 'headerName' => $qh('col_current'), 'type' => 'text', 'minWidth' => 240, 'flex' => 1.2, 'sortable' => true, 'filter' => 'text', 'stacked' => true],
                ['field' => 'previous', 'headerName' => $qh('col_previous'), 'type' => 'text', 'minWidth' => 260, 'flex' => 1.3, 'sortable' => true, 'filter' => 'text', 'stacked' => true],
                ['field' => 'difference', 'headerName' => $qh('col_difference'), 'type' => 'number', 'width' => 190, 'minWidth' => 160, 'sortable' => true, 'filter' => 'number', 'align' => 'right', 'stacked' => true],
                ['field' => 'status', 'headerName' => $qh('col_status'), 'type' => 'status', 'width' => 200, 'minWidth' => 160, 'sortable' => true, 'filter' => 'text', 'stacked' => true],
                ['field' => 'history', 'headerName' => $qh('col_history'), 'type' => 'text', 'width' => 190, 'minWidth' => 150, 'sortable' => true, 'filter' => 'text'],
            ],
            ...$built,
        ];
    }

    /**
     * Inter-Supplier Price Benchmarks (Mission 07): one row per PR item in the analysis currency, with the
     * original currency values and bases as subtitles. Replaces the semantic table on the Flush surface.
     *
     * @param  list<array<string, mixed>>  $matrix
     * @return array{columns: list<array<string, mixed>>, rows: list<array<string, mixed>>, total: int, truncated: bool}
     */
    public static function priceBenchmarks(array $matrix, string $currency, RegionalDisplayFormatter $formatter, string $referencePeriodLabel): array
    {
        $pc = 'purchasing.comparison_analytics';
        $map = new GridColumnMap([
            GridColumn::text('material'),
            GridColumn::text('dimensions'),
            GridColumn::text('supplier'),
            GridColumn::number('best_current'),
            GridColumn::number('historical_best'),
            GridColumn::number('historical_average'),
            GridColumn::number('best_reference'),
            GridColumn::number('reference_average'),
            GridColumn::text('notes'),
        ]);

        $money = static fn (mixed $value, ?string $code = null): string => is_numeric($value)
            ? trim(($code ?? $currency).' '.$formatter->groupedDecimal($value, ($code ?? $currency) === 'IDR' ? 2 : 4))
            : '—';

        $built = LocalGridRows::make($map, $matrix, static function (array $row) use ($pc, $money, $referencePeriodLabel): array {
            $item = $row['item'];
            $ind = $row['indicators'] ?? [];
            $best = is_array($ind['best_current'] ?? null) ? $ind['best_current'] : null;
            $history = $ind['history'] ?? [];
            $reference = is_array($ind['reference'] ?? null) ? $ind['reference'] : null;
            $category = $reference !== null ? (($reference['category_name'] ?? $reference['category_key'] ?? null) ?: null) : null;

            $notes = [];
            if (($ind['unavailable_currencies'] ?? []) !== []) {
                $notes[] = __($pc.'.rate_unavailable').': '.__($pc.'.unavailable_note', ['currencies' => implode(', ', $ind['unavailable_currencies'])]);
            }
            if ((int) ($history['excluded']['lines'] ?? 0) > 0) {
                $notes[] = __($pc.'.excluded_note', ['lines' => $history['excluded']['lines'], 'kg' => NumberFormat::maxDecimals($history['excluded']['kg']), 'currencies' => implode(', ', $history['excluded']['currencies'])]);
            }
            if ($reference !== null && (int) ($reference['excluded']['lines'] ?? 0) > 0) {
                $notes[] = __('materials.reference_prices.historical.excluded_notice', ['lines' => $reference['excluded']['lines'], 'kg' => NumberFormat::maxDecimals($reference['excluded']['kg'])]);
            }

            if ($reference !== null && ! empty($reference['matched'])) {
                $referenceAverage = $reference['average_converted'] ?? $reference['converted'] ?? null;
                $referenceCell = GridCells::number(
                    raw: is_numeric($referenceAverage) ? $referenceAverage : null,
                    formatted: $money($referenceAverage),
                    maxDecimals: 4,
                    subtitle: $category !== null
                        ? implode(' · ', [$category, $referencePeriodLabel, __($pc.'.history_basis', ['pos' => $reference['po_count'] ?? 0, 'kg' => NumberFormat::maxDecimals($reference['total_kg'] ?? 0)])])
                        : (is_numeric($reference['original'] ?? null) ? $money($reference['original'], $reference['original_currency'] ?? null) : null),
                );
            } elseif ($reference !== null) {
                $referenceCell = GridCells::number(
                    null,
                    __('materials.reference_prices.reasons.'.($reference['reason'] ?? 'no_historical_po')),
                    subtitle: $category !== null ? $category.' · '.$referencePeriodLabel : null,
                );
            } else {
                $referenceCell = GridCells::number(null);
            }

            $bestReference = $reference !== null && ! empty($reference['matched']) ? ($reference['best_converted'] ?? null) : null;
            $historyAverage = $history['weighted_average'] ?? null;

            return GridResponse::row(
                id: 'benchmark-'.$item->id,
                cells: [
                    'material' => GridCells::text((string) $item->material_name),
                    'dimensions' => GridCells::text(($row['dimension_display'] ?? null) ?: (($item->dimension_label ?? null) ?: null)),
                    'supplier' => GridCells::text($best !== null ? (string) ($best['supplier'] ?? '') : null),
                    'best_current' => GridCells::number(
                        raw: $best !== null && is_numeric($best['converted'] ?? null) ? $best['converted'] : null,
                        formatted: $best !== null ? $money($best['converted'] ?? null) : '—',
                        maxDecimals: 4,
                        subtitle: $best !== null ? $money($best['original'] ?? null, $best['original_currency'] ?? null) : null,
                    ),
                    'historical_best' => GridCells::number(
                        raw: is_numeric($history['best'] ?? null) ? $history['best'] : null,
                        formatted: $money($history['best'] ?? null),
                        maxDecimals: 4,
                    ),
                    'historical_average' => is_numeric($historyAverage)
                        ? GridCells::number(
                            raw: $historyAverage,
                            formatted: $money($historyAverage),
                            maxDecimals: 4,
                            subtitle: __($pc.'.history_basis', ['pos' => $history['po_count'] ?? 0, 'kg' => NumberFormat::maxDecimals($history['total_kg'] ?? 0)]),
                        )
                        : GridCells::number(null, __($pc.'.no_history')),
                    'best_reference' => GridCells::number(
                        raw: is_numeric($bestReference) ? $bestReference : null,
                        formatted: $money($bestReference),
                        maxDecimals: 4,
                        subtitle: is_numeric($bestReference) && $category !== null ? $category.' · '.$referencePeriodLabel : null,
                    ),
                    'reference_average' => $referenceCell,
                    'notes' => GridCells::text($notes === [] ? null : implode(' · ', $notes)),
                ],
            );
        });

        return [
            'columns' => [
                ['field' => 'material', 'headerName' => __('purchasing.copy.material'), 'type' => 'text', 'width' => 200, 'minWidth' => 160, 'sortable' => true, 'filter' => 'text', 'searchable' => true, 'nameColumn' => true],
                ['field' => 'dimensions', 'headerName' => __('purchasing.copy.dimensions'), 'type' => 'text', 'width' => 170, 'minWidth' => 130, 'sortable' => true, 'filter' => 'text'],
                ['field' => 'supplier', 'headerName' => __('purchasing.copy.supplier'), 'type' => 'text', 'width' => 190, 'minWidth' => 150, 'sortable' => true, 'filter' => 'text', 'searchable' => true],
                ['field' => 'best_current', 'headerName' => __($pc.'.best_current'), 'type' => 'number', 'width' => 170, 'minWidth' => 140, 'sortable' => true, 'filter' => 'number', 'align' => 'right', 'stacked' => true],
                ['field' => 'historical_best', 'headerName' => __($pc.'.historical_best'), 'type' => 'number', 'width' => 160, 'minWidth' => 130, 'sortable' => true, 'filter' => 'number', 'align' => 'right'],
                ['field' => 'historical_average', 'headerName' => __($pc.'.historical_average'), 'type' => 'number', 'width' => 190, 'minWidth' => 150, 'sortable' => true, 'filter' => 'number', 'align' => 'right', 'stacked' => true],
                ['field' => 'best_reference', 'headerName' => __($pc.'.best_price_reference'), 'type' => 'number', 'width' => 190, 'minWidth' => 150, 'sortable' => true, 'filter' => 'number', 'align' => 'right', 'stacked' => true],
                ['field' => 'reference_average', 'headerName' => __($pc.'.price_reference_average'), 'type' => 'number', 'width' => 240, 'minWidth' => 170, 'sortable' => true, 'filter' => 'number', 'align' => 'right', 'stacked' => true],
                ['field' => 'notes', 'headerName' => __($pc.'.benchmark_notes'), 'type' => 'text', 'width' => 260, 'minWidth' => 180, 'sortable' => false, 'filter' => 'text'],
            ],
            ...$built,
        ];
    }

    /** Grid links must be root-relative (GridUrl rejects absolute hosts); route() returns absolute URLs. */
    private static function rootRelative(string $url): string
    {
        $parts = parse_url($url);
        if ($parts === false || ! isset($parts['path'])) {
            return $url;
        }

        return $parts['path']
            .(isset($parts['query']) ? '?'.$parts['query'] : '')
            .(isset($parts['fragment']) ? '#'.$parts['fragment'] : '');
    }

    /**
     * @return list<array<string, mixed>>
     */
    private static function companyReferenceColumns(string $currency): array
    {
        return [
            ['field' => 'company_ref_price', 'headerName' => __('purchasing.comparison_analytics.company_ref_column', ['currency' => $currency]), 'type' => 'number', 'width' => 190, 'minWidth' => 160, 'sortable' => true, 'filter' => 'number', 'align' => 'right', 'stacked' => true, 'hide' => true],
            ['field' => 'company_ref_delta', 'headerName' => __('purchasing.comparison_analytics.company_ref_delta_column'), 'type' => 'number', 'width' => 130, 'minWidth' => 110, 'sortable' => true, 'filter' => 'number', 'align' => 'right', 'hide' => true],
        ];
    }

    /**
     * @param  array<string, mixed>  $row
     * @return array<string, array<string, mixed>>
     */
    private static function companyReferenceCells(array $row, string $currency, RegionalDisplayFormatter $formatter): array
    {
        $reference = $row['company_ref_price'] ?? null;
        // "2025 · 16-50 mm": the business year and rule category the line was matched against.
        $basis = trim(implode(' · ', array_filter([
            isset($row['company_ref_year']) ? (string) $row['company_ref_year'] : null,
            is_string($row['company_ref_category'] ?? null) ? $row['company_ref_category'] : null,
        ])));

        if ($reference === null) {
            $reason = match ($row['company_ref_status'] ?? null) {
                'no_category' => __('purchasing.comparison_analytics.company_ref_no_category'),
                'mixed_categories' => __('purchasing.comparison_analytics.company_ref_mixed_categories'),
                default => __('purchasing.comparison_analytics.company_ref_unavailable'),
            };

            return [
                'company_ref_price' => GridCells::number(null, $reason, subtitle: $basis !== '' ? $basis : null),
                'company_ref_delta' => GridCells::text(null, '—'),
            ];
        }

        return [
            'company_ref_price' => GridCells::number(
                raw: $reference,
                formatted: self::price($reference, $currency, $formatter),
                maxDecimals: 4,
                subtitle: $basis !== '' ? $basis : null,
            ),
            'company_ref_delta' => self::changeCell($row['company_ref_delta_pct'] ?? null, $formatter),
        ];
    }

    /**
     * Signed percentage: increases read as error, decreases as success, and the sign carries the meaning.
     *
     * @return array<string, mixed>
     */
    private static function changeCell(mixed $value, RegionalDisplayFormatter $formatter): array
    {
        if (! is_numeric($value)) {
            return GridCells::text(null, '—');
        }

        $raw = Money::normalize($value, 4);
        $comparison = Money::compare($raw, '0', 4);
        $magnitude = $formatter->number(NumberFormat::maxDecimals(abs((float) $value), 2), 'decimal');
        $label = match (true) {
            $comparison > 0 => '+'.$magnitude.'%',
            $comparison < 0 => '−'.$magnitude.'%',
            default => '0%',
        };

        return GridCells::status(
            raw: $raw,
            label: $label,
            tone: match (true) {
                $comparison > 0 => 'error',
                $comparison < 0 => 'success',
                default => 'neutral',
            },
        );
    }

    /**
     * @return array<string, mixed>
     */
    private static function priceCell(mixed $value, string $currency, RegionalDisplayFormatter $formatter): array
    {
        return GridCells::number(
            raw: is_numeric($value) ? $value : null,
            formatted: is_numeric($value) ? self::price($value, $currency, $formatter) : '—',
            maxDecimals: 4,
        );
    }

    private static function price(mixed $value, string $currency, RegionalDisplayFormatter $formatter, int $decimals = 4): string
    {
        if (! is_numeric($value)) {
            return '—';
        }

        return trim($currency.' '.$formatter->groupedDecimal($value, $decimals, 'indonesian'));
    }

    private static function historyBasis(mixed $poCount, mixed $totalKg, RegionalDisplayFormatter $formatter): string
    {
        return __('purchasing.comparison_analytics.history_basis', [
            'pos' => (int) $poCount,
            'kg' => $formatter->number(NumberFormat::maxDecimals((float) $totalKg, 2), 'decimal'),
        ]);
    }
}
