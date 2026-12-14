<?php

namespace App\Support\Grid;

use App\Models\ExchangeRate;
use Carbon\CarbonImmutable;

/**
 * Filter Row (QBE) contract of the Price Comparison "Supporting Data" grid.
 *
 * The grid is a records window over the Historical page's own JSON pipeline, not an Eloquent query, so
 * `GridQueryApplier` does not apply. Each column below maps to one of the pipeline's existing supporting
 * filter parameters (`HistoricalPriceQueryService::extractSupportingFilters`). The mapping is row-only: the
 * window feed forwards the result to its inner request, while the chart and KPIs use the page request.
 *
 * Only the operators listed per column are offered by the Filter Row (`operators` column meta) and honoured
 * here; anything else is ignored, like every other grid contract.
 */
final class HistoricalSupportingQbe
{
    /** @var array<string, list<string>> */
    public const MONTHLY_OPERATORS = [
        'pr_number' => [GridFilterCriterion::OP_CONTAINS],
        'po_number' => [GridFilterCriterion::OP_CONTAINS],
        'category' => [GridFilterCriterion::OP_EQ],
        'source_currency' => [GridFilterCriterion::OP_EQ],
        'price_kg' => [
            GridFilterCriterion::OP_EQ,
            GridFilterCriterion::OP_GTE,
            GridFilterCriterion::OP_LTE,
            GridFilterCriterion::OP_BETWEEN,
        ],
        'po_date' => [
            GridFilterCriterion::OP_EQ,
            GridFilterCriterion::OP_GT,
            GridFilterCriterion::OP_GTE,
            GridFilterCriterion::OP_LT,
            GridFilterCriterion::OP_LTE,
            GridFilterCriterion::OP_BETWEEN,
        ],
        'change_pct' => [GridFilterCriterion::OP_EQ],
    ];

    /** @var array<string, list<string>> */
    public const YEARLY_OPERATORS = [
        'year' => [
            GridFilterCriterion::OP_EQ,
            GridFilterCriterion::OP_GT,
            GridFilterCriterion::OP_GTE,
            GridFilterCriterion::OP_LT,
            GridFilterCriterion::OP_LTE,
            GridFilterCriterion::OP_BETWEEN,
        ],
    ];

    /** @var list<string> */
    public const CHANGE_DIRECTIONS = ['increased', 'decreased', 'unchanged'];

    private const DATE_FORMAT = 'Y-m-d';

    private const MIN_YEAR = 1900;

    private const MAX_YEAR = 9999;

    /**
     * Column meta (filter type, operators, select options) merged into the supporting grid columns.
     * Columns without a Filter Row contract get `filter => false`.
     *
     * @param  list<array{key: string, label: string}>  $categoryOptions
     * @param  array<string, string>  $changeLabels  direction => label
     * @return array<string, mixed>
     */
    public static function columnMeta(string $field, array $categoryOptions, array $changeLabels): array
    {
        $operators = self::MONTHLY_OPERATORS[$field] ?? self::YEARLY_OPERATORS[$field] ?? null;
        if ($operators === null) {
            return ['filter' => false];
        }

        $meta = ['operators' => $operators];

        return match ($field) {
            'category' => $meta + [
                'filter' => 'select',
                'filterOptions' => array_map(
                    static fn (array $option): array => ['value' => (string) $option['key'], 'label' => (string) $option['label']],
                    $categoryOptions,
                ),
            ],
            'source_currency' => $meta + [
                'filter' => 'select',
                'filterOptions' => array_map(
                    static fn (string $code): array => ['value' => $code, 'label' => $code],
                    ExchangeRate::CURRENCIES,
                ),
            ],
            'change_pct' => $meta + [
                'filter' => 'select',
                'filterOptions' => array_map(
                    static fn (string $direction): array => ['value' => $direction, 'label' => (string) ($changeLabels[$direction] ?? $direction)],
                    self::CHANGE_DIRECTIONS,
                ),
            ],
            'price_kg' => $meta + ['filter' => 'number'],
            'po_date' => $meta + ['filter' => 'date'],
            'year' => $meta + ['filter' => 'number'],
            default => $meta + ['filter' => 'text'],
        };
    }

    /**
     * Request parameters the Filter Row contributes for the active period view. Criteria for columns of the
     * other view are ignored, so a stale model for a hidden column can never narrow the rows.
     *
     * @param  array<string, GridFilterCriterion>  $filters
     * @return array<string, mixed>
     */
    public static function toRequestParams(array $filters, string $periodView): array
    {
        $params = [];

        if ($periodView === 'yearly') {
            if (isset($filters['year']) && self::allows('year', $filters['year'], self::YEARLY_OPERATORS)) {
                $params = array_merge($params, self::yearRange($filters['year']));
            }

            return $params;
        }

        foreach ($filters as $column => $criterion) {
            if (! self::allows($column, $criterion, self::MONTHLY_OPERATORS)) {
                continue;
            }

            $params = array_merge($params, match ($column) {
                'pr_number' => self::text('pr_search', $criterion),
                'po_number' => self::text('po_search', $criterion),
                'category' => self::single('categories', $criterion, static fn (string $value): array => [$value]),
                'source_currency' => self::single('source_currencies', $criterion, static fn (string $value): array => [strtoupper($value)]),
                'change_pct' => self::changeDirection($criterion),
                'price_kg' => self::priceRange($criterion),
                'po_date' => self::dateRange($criterion),
                default => [],
            });
        }

        return $params;
    }

    /**
     * @param  array<string, list<string>>  $contract
     */
    private static function allows(string $column, GridFilterCriterion $criterion, array $contract): bool
    {
        return in_array($criterion->op, $contract[$column] ?? [], true);
    }

    /**
     * @return array<string, string>
     */
    private static function text(string $param, GridFilterCriterion $criterion): array
    {
        $value = trim((string) $criterion->val);

        return $value === '' ? [] : [$param => mb_substr($value, 0, 100)];
    }

    /**
     * @param  callable(string): array<int, string>  $wrap
     * @return array<string, array<int, string>>
     */
    private static function single(string $param, GridFilterCriterion $criterion, callable $wrap): array
    {
        $value = trim((string) $criterion->val);

        return $value === '' ? [] : [$param => $wrap($value)];
    }

    /**
     * @return array<string, string>
     */
    private static function changeDirection(GridFilterCriterion $criterion): array
    {
        $value = strtolower(trim((string) $criterion->val));

        return in_array($value, self::CHANGE_DIRECTIONS, true) ? ['change_direction' => $value] : [];
    }

    /**
     * Price per kg in the analysis currency; the bounds are inclusive like the former modal range.
     *
     * @return array<string, string>
     */
    private static function priceRange(GridFilterCriterion $criterion): array
    {
        $min = null;
        $max = null;
        switch ($criterion->op) {
            case GridFilterCriterion::OP_EQ:
                $min = $max = self::price($criterion->val);
                break;
            case GridFilterCriterion::OP_GTE:
                $min = self::price($criterion->val);
                break;
            case GridFilterCriterion::OP_LTE:
                $max = self::price($criterion->val);
                break;
            case GridFilterCriterion::OP_BETWEEN:
                $min = self::price($criterion->val);
                $max = self::price($criterion->valTo);
                break;
        }

        return array_filter(['price_min' => $min, 'price_max' => $max], static fn (?string $bound): bool => $bound !== null);
    }

    private static function price(?string $raw): ?string
    {
        $clean = trim((string) $raw);

        return $clean !== '' && is_numeric($clean) && (float) $clean >= 0 ? $clean : null;
    }

    /**
     * @return array<string, string>
     */
    private static function dateRange(GridFilterCriterion $criterion): array
    {
        $from = self::date($criterion->val);
        $to = self::date($criterion->valTo);
        $start = null;
        $end = null;

        switch ($criterion->op) {
            case GridFilterCriterion::OP_EQ:
                $start = $end = $from;
                break;
            case GridFilterCriterion::OP_GTE:
                $start = $from;
                break;
            case GridFilterCriterion::OP_GT:
                $start = $from?->addDay();
                break;
            case GridFilterCriterion::OP_LTE:
                $end = $from;
                break;
            case GridFilterCriterion::OP_LT:
                $end = $from?->subDay();
                break;
            case GridFilterCriterion::OP_BETWEEN:
                $start = $from;
                $end = $to;
                break;
        }

        return array_filter([
            'start_date' => $start?->format(self::DATE_FORMAT),
            'end_date' => $end?->format(self::DATE_FORMAT),
        ], static fn (?string $bound): bool => $bound !== null);
    }

    private static function date(?string $raw): ?CarbonImmutable
    {
        $clean = trim((string) $raw);
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $clean) !== 1) {
            return null;
        }

        $parsed = CarbonImmutable::createFromFormat('!'.self::DATE_FORMAT, $clean);

        return $parsed !== false && $parsed->format(self::DATE_FORMAT) === $clean ? $parsed : null;
    }

    /**
     * Calendar-year bounds for the yearly view; the year filter narrows the PO lines the aggregates use.
     *
     * @return array<string, string>
     */
    private static function yearRange(GridFilterCriterion $criterion): array
    {
        $year = self::year($criterion->val);
        $yearTo = self::year($criterion->valTo);
        $start = null;
        $end = null;

        switch ($criterion->op) {
            case GridFilterCriterion::OP_EQ:
                $start = $year;
                $end = $year;
                break;
            case GridFilterCriterion::OP_GTE:
                $start = $year;
                break;
            case GridFilterCriterion::OP_GT:
                $start = $year === null ? null : $year + 1;
                break;
            case GridFilterCriterion::OP_LTE:
                $end = $year;
                break;
            case GridFilterCriterion::OP_LT:
                $end = $year === null ? null : $year - 1;
                break;
            case GridFilterCriterion::OP_BETWEEN:
                $start = $year;
                $end = $yearTo;
                if ($start !== null && $end !== null && $start > $end) {
                    [$start, $end] = [$end, $start];
                }
                break;
        }

        return array_filter([
            'start_date' => $start !== null && self::validYear($start) ? sprintf('%04d-01-01', $start) : null,
            'end_date' => $end !== null && self::validYear($end) ? sprintf('%04d-12-31', $end) : null,
        ], static fn (?string $bound): bool => $bound !== null);
    }

    private static function year(?string $raw): ?int
    {
        $clean = trim((string) $raw);

        return preg_match('/^\d{4}$/', $clean) === 1 ? (int) $clean : null;
    }

    private static function validYear(int $year): bool
    {
        return $year >= self::MIN_YEAR && $year <= self::MAX_YEAR;
    }
}
