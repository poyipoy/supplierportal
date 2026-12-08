<?php

namespace App\Support\Grid;

use Illuminate\Contracts\Database\Query\Expression;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Grammar;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Collection;
use InvalidArgumentException;

/**
 * Stateless, allowlist-driven query applier for server-side AG Grid endpoints.
 *
 * Security & correctness invariants:
 * - Default-deny: only columns registered in GridColumnMap can be searched, filtered, or sorted.
 * - Global search and all disjunctive clauses are parenthesized inside WHERE (...) so they can
 *   never escape pre-applied ownership/tenant scopes (e.g. `where('supplier_id', auth()->id())`).
 * - LIKE patterns escape wildcards reliably with an explicit ESCAPE '!' clause compatible with
 *   both MySQL 8.0 and MariaDB 11.4 regardless of NO_BACKSLASH_ESCAPES mode.
 * - Total count is computed BEFORE ORDER BY / LIMIT / OFFSET without ORDER BY in any COUNT SQL,
 *   handling both standard queries (flat COUNT) and GROUP BY / HAVING / DISTINCT / UNION queries.
 * - Client sorting always calls reorder() first so base query ordering never shadows client sort;
 *   defaultOrder runs only when zero valid allowlisted sort columns are provided.
 */
final class GridQueryApplier
{
    private const LIKE_ESCAPE_CHAR = '!';

    /**
     * Apply search, typed QBE filters, accurate total count, allowlisted sorting, and bounded slicing.
     * The caller's original query builder instance is cloned and never mutated.
     *
     * @param  (callable(EloquentBuilder|QueryBuilder): void)|null  $defaultOrder
     * @param  (callable(EloquentBuilder|QueryBuilder): void)|null  $tieBreaker
     */
    public static function apply(
        EloquentBuilder|QueryBuilder $query,
        GridRequest $request,
        GridColumnMap $columns,
        ?callable $defaultOrder = null,
        ?callable $tieBreaker = null,
        ?int $precomputedTotal = null,
    ): GridPageResult {
        $filtered = self::applySearchAndFilters($query, $request, $columns);
        $working = $filtered['query'];
        $appliedFilters = $filtered['applied_filters'];

        $total = $precomputedTotal !== null ? max(0, $precomputedTotal) : self::countTotal($working);
        $appliedSort = self::resolveAppliedSort($request, $columns);

        $offset = $request->offset();
        $limit = $request->limit();

        if ($total === 0 || $offset >= $total) {
            return new GridPageResult(
                rows: new Collection,
                total: $total,
                request: $request,
                appliedSort: $appliedSort,
                appliedFilters: $appliedFilters,
            );
        }

        self::applySorting($working, $columns, $appliedSort, $defaultOrder, $tieBreaker);

        $rows = $working->skip($offset)->take($limit)->get();

        return new GridPageResult(
            rows: $rows,
            total: $total,
            request: $request,
            appliedSort: $appliedSort,
            appliedFilters: $appliedFilters,
        );
    }

    /**
     * Apply only global search and validated QBE filters to a cloned query (no COUNT/ORDER/LIMIT).
     * Useful for computing filtered summary totals on the exact same filtered dataset.
     *
     * @return array{query: EloquentBuilder|QueryBuilder, applied_filters: array<string, GridFilterCriterion>}
     */
    public static function applySearchAndFilters(
        EloquentBuilder|QueryBuilder $query,
        GridRequest $request,
        GridColumnMap $columns,
    ): array {
        $working = self::wrapUnionIfNeeded(clone $query);

        self::applyGlobalSearch($working, $request->search, $columns);
        $appliedFilters = self::applyFilters($working, $request->filters, $columns);

        return [
            'query' => $working,
            'applied_filters' => $appliedFilters,
        ];
    }

    /**
     * Escape LIKE wildcard characters (`%`, `_`, and the escape character itself).
     */
    public static function escapeLike(string $value, string $escapeChar = '\\'): string
    {
        if (strlen($escapeChar) !== 1 || $escapeChar === '%' || $escapeChar === '_') {
            throw new InvalidArgumentException('LIKE escape character must be a single non-wildcard ASCII byte.');
        }

        return strtr($value, [
            $escapeChar => $escapeChar.$escapeChar,
            '%' => $escapeChar.'%',
            '_' => $escapeChar.'_',
        ]);
    }

    /**
     * Apply a parameterized LIKE / NOT LIKE condition with explicit ESCAPE '!' so literal
     * `%`, `_`, `\`, and `!` characters always match literally on MySQL 8.0 and MariaDB 11.4.
     */
    public static function applyLike(
        EloquentBuilder|QueryBuilder $query,
        string $dbColumn,
        string $value,
        string $mode = GridFilterCriterion::OP_CONTAINS,
        bool $not = false,
        string $boolean = 'and',
    ): void {
        if (
            preg_match('/\A[A-Za-z0-9_]{1,64}(?:\.[A-Za-z0-9_]{1,64})?\z/', $dbColumn) !== 1
            || GridColumn::isSensitiveIdentifier($dbColumn)
        ) {
            throw new InvalidArgumentException("Invalid or sensitive LIKE column [{$dbColumn}].");
        }

        $boolean = strtolower($boolean);
        if ($boolean !== 'and' && $boolean !== 'or') {
            throw new InvalidArgumentException("Invalid SQL boolean [{$boolean}].");
        }

        $escaped = self::escapeLike($value, self::LIKE_ESCAPE_CHAR);
        $pattern = match ($mode) {
            GridFilterCriterion::OP_CONTAINS, GridFilterCriterion::OP_NOT_CONTAINS => '%'.$escaped.'%',
            GridFilterCriterion::OP_STARTS => $escaped.'%',
            GridFilterCriterion::OP_ENDS => '%'.$escaped,
            default => throw new InvalidArgumentException("Unsupported LIKE match mode [{$mode}]."),
        };

        $grammar = ($query instanceof EloquentBuilder ? $query->getQuery() : $query)->getGrammar();
        $wrapped = $grammar->wrap($dbColumn);
        $operator = $not ? 'not like' : 'like';
        $escapeSql = self::LIKE_ESCAPE_CHAR;

        $query->whereRaw("{$wrapped} {$operator} ? ESCAPE '{$escapeSql}'", [$pattern], $boolean);
    }

    private static function applyGlobalSearch(
        EloquentBuilder|QueryBuilder $query,
        string $search,
        GridColumnMap $columns,
    ): void {
        if ($search === '') {
            return;
        }

        $searchableColumns = $columns->searchableColumns();
        if ($searchableColumns === []) {
            return;
        }

        $query->where(function (EloquentBuilder|QueryBuilder $group) use ($searchableColumns, $search): void {
            foreach ($searchableColumns as $index => $column) {
                $boolean = $index === 0 ? 'and' : 'or';

                if ($column->searchUsing !== null) {
                    $group->where(function (EloquentBuilder|QueryBuilder $sub) use ($column, $search): void {
                        ($column->searchUsing)($sub, $search);
                    }, null, null, $boolean);
                } elseif ($column->dbColumn !== null) {
                    self::applyLike(
                        query: $group,
                        dbColumn: $column->dbColumn,
                        value: $search,
                        mode: GridFilterCriterion::OP_CONTAINS,
                        not: false,
                        boolean: $boolean,
                    );
                }
            }
        });
    }

    /**
     * @param  array<string, GridFilterCriterion>  $filters
     * @return array<string, GridFilterCriterion>
     */
    private static function applyFilters(
        EloquentBuilder|QueryBuilder $query,
        array $filters,
        GridColumnMap $columns,
    ): array {
        $applied = [];

        foreach ($filters as $colKey => $criterion) {
            $column = $columns->filterable($colKey);
            if ($column === null || ! $column->allowsOperator($criterion->op)) {
                continue;
            }

            $normalized = GridCriterionNormalizer::normalize($column, $criterion);
            if ($normalized === null) {
                continue;
            }

            if ($column->filterUsing !== null) {
                $query->where(function (EloquentBuilder|QueryBuilder $sub) use ($column, $normalized): void {
                    ($column->filterUsing)($sub, $normalized);
                });
                $applied[$column->key] = $normalized;

                continue;
            }

            if ($column->dbColumn === null) {
                continue;
            }

            if (self::applyBuiltInFilter($query, $column, $normalized)) {
                $applied[$column->key] = $normalized;
            }
        }

        return $applied;
    }

    private static function applyBuiltInFilter(
        EloquentBuilder|QueryBuilder $query,
        GridColumn $column,
        GridFilterCriterion $criterion,
    ): bool {
        $dbCol = $column->dbColumn;
        if ($dbCol === null) {
            return false;
        }

        $op = $criterion->op;

        if ($op === GridFilterCriterion::OP_EMPTY) {
            if ($column->type === GridColumn::TYPE_TEXT) {
                $query->where(function (EloquentBuilder|QueryBuilder $group) use ($dbCol): void {
                    $group->whereNull($dbCol)->orWhere($dbCol, '=', '');
                });
            } else {
                $query->whereNull($dbCol);
            }

            return true;
        }

        if ($op === GridFilterCriterion::OP_NOT_EMPTY) {
            if ($column->type === GridColumn::TYPE_TEXT) {
                $query->where(function (EloquentBuilder|QueryBuilder $group) use ($dbCol): void {
                    $group->whereNotNull($dbCol)->where($dbCol, '!=', '');
                });
            } else {
                $query->whereNotNull($dbCol);
            }

            return true;
        }

        return match ($column->type) {
            GridColumn::TYPE_TEXT => self::applyTextFilter($query, $dbCol, $criterion),
            GridColumn::TYPE_NUMBER => self::applyScalarComparisonFilter($query, $dbCol, $criterion),
            GridColumn::TYPE_DATE => self::applyScalarComparisonFilter($query, $dbCol, $criterion),
            GridColumn::TYPE_DATETIME => self::applyDateTimeFilter($query, $dbCol, $criterion),
            GridColumn::TYPE_ENUM => self::applyEnumFilter($query, $dbCol, $criterion),
            GridColumn::TYPE_BOOLEAN => self::applyBooleanFilter($query, $dbCol, $criterion),
            default => false,
        };
    }

    private static function applyTextFilter(
        EloquentBuilder|QueryBuilder $query,
        string $dbCol,
        GridFilterCriterion $criterion,
    ): bool {
        switch ($criterion->op) {
            case GridFilterCriterion::OP_CONTAINS:
                self::applyLike($query, $dbCol, (string) $criterion->val, GridFilterCriterion::OP_CONTAINS, false);

                return true;
            case GridFilterCriterion::OP_NOT_CONTAINS:
                self::applyLike($query, $dbCol, (string) $criterion->val, GridFilterCriterion::OP_CONTAINS, true);

                return true;
            case GridFilterCriterion::OP_STARTS:
                self::applyLike($query, $dbCol, (string) $criterion->val, GridFilterCriterion::OP_STARTS, false);

                return true;
            case GridFilterCriterion::OP_ENDS:
                self::applyLike($query, $dbCol, (string) $criterion->val, GridFilterCriterion::OP_ENDS, false);

                return true;
            case GridFilterCriterion::OP_EQ:
                $query->where($dbCol, '=', $criterion->val);

                return true;
            case GridFilterCriterion::OP_NEQ:
                $query->where($dbCol, '!=', $criterion->val);

                return true;
            case GridFilterCriterion::OP_IN:
                $query->whereIn($dbCol, $criterion->values);

                return true;
            default:
                return false;
        }
    }

    private static function applyScalarComparisonFilter(
        EloquentBuilder|QueryBuilder $query,
        string $dbCol,
        GridFilterCriterion $criterion,
    ): bool {
        switch ($criterion->op) {
            case GridFilterCriterion::OP_EQ:
                $query->where($dbCol, '=', $criterion->val);

                return true;
            case GridFilterCriterion::OP_NEQ:
                $query->where($dbCol, '!=', $criterion->val);

                return true;
            case GridFilterCriterion::OP_GT:
                $query->where($dbCol, '>', $criterion->val);

                return true;
            case GridFilterCriterion::OP_GTE:
                $query->where($dbCol, '>=', $criterion->val);

                return true;
            case GridFilterCriterion::OP_LT:
                $query->where($dbCol, '<', $criterion->val);

                return true;
            case GridFilterCriterion::OP_LTE:
                $query->where($dbCol, '<=', $criterion->val);

                return true;
            case GridFilterCriterion::OP_IN:
                $query->whereIn($dbCol, $criterion->values);

                return true;
            case GridFilterCriterion::OP_BETWEEN:
                if ($criterion->val !== null) {
                    $query->where($dbCol, '>=', $criterion->val);
                }
                if ($criterion->valTo !== null) {
                    $query->where($dbCol, '<=', $criterion->valTo);
                }

                return true;
            default:
                return false;
        }
    }

    private static function applyDateTimeFilter(
        EloquentBuilder|QueryBuilder $query,
        string $dbCol,
        GridFilterCriterion $criterion,
    ): bool {
        if ($criterion->op === GridFilterCriterion::OP_BETWEEN) {
            if ($criterion->val !== null) {
                $from = GridCriterionNormalizer::parseDateTimeInput($criterion->val);
                if ($from === null) {
                    return false;
                }
                $query->where($dbCol, '>=', $from['start_utc']);
            }
            if ($criterion->valTo !== null) {
                $to = GridCriterionNormalizer::parseDateTimeInput($criterion->valTo);
                if ($to === null) {
                    return false;
                }
                if ($to['is_day']) {
                    $query->where($dbCol, '<', $to['next_start_utc']);
                } else {
                    $query->where($dbCol, '<=', $to['start_utc']);
                }
            }

            return true;
        }

        if ($criterion->val === null) {
            return false;
        }

        $parsed = GridCriterionNormalizer::parseDateTimeInput($criterion->val);
        if ($parsed === null) {
            return false;
        }

        if ($parsed['is_day']) {
            $startUtc = $parsed['start_utc'];
            $nextStartUtc = $parsed['next_start_utc'];

            switch ($criterion->op) {
                case GridFilterCriterion::OP_EQ:
                    $query->where(function (EloquentBuilder|QueryBuilder $group) use ($dbCol, $startUtc, $nextStartUtc): void {
                        $group->where($dbCol, '>=', $startUtc)->where($dbCol, '<', $nextStartUtc);
                    });

                    return true;
                case GridFilterCriterion::OP_NEQ:
                    $query->where(function (EloquentBuilder|QueryBuilder $group) use ($dbCol, $startUtc, $nextStartUtc): void {
                        $group->where($dbCol, '<', $startUtc)->orWhere($dbCol, '>=', $nextStartUtc);
                    });

                    return true;
                case GridFilterCriterion::OP_GT:
                    $query->where($dbCol, '>=', $nextStartUtc);

                    return true;
                case GridFilterCriterion::OP_GTE:
                    $query->where($dbCol, '>=', $startUtc);

                    return true;
                case GridFilterCriterion::OP_LT:
                    $query->where($dbCol, '<', $startUtc);

                    return true;
                case GridFilterCriterion::OP_LTE:
                    $query->where($dbCol, '<', $nextStartUtc);

                    return true;
                default:
                    return false;
            }
        }

        $instantUtc = $parsed['start_utc'];

        return match ($criterion->op) {
            GridFilterCriterion::OP_EQ => tap(true, fn () => $query->where($dbCol, '=', $instantUtc)),
            GridFilterCriterion::OP_NEQ => tap(true, fn () => $query->where($dbCol, '!=', $instantUtc)),
            GridFilterCriterion::OP_GT => tap(true, fn () => $query->where($dbCol, '>', $instantUtc)),
            GridFilterCriterion::OP_GTE => tap(true, fn () => $query->where($dbCol, '>=', $instantUtc)),
            GridFilterCriterion::OP_LT => tap(true, fn () => $query->where($dbCol, '<', $instantUtc)),
            GridFilterCriterion::OP_LTE => tap(true, fn () => $query->where($dbCol, '<=', $instantUtc)),
            default => false,
        };
    }

    private static function applyEnumFilter(
        EloquentBuilder|QueryBuilder $query,
        string $dbCol,
        GridFilterCriterion $criterion,
    ): bool {
        return match ($criterion->op) {
            GridFilterCriterion::OP_EQ => tap(true, fn () => $query->where($dbCol, '=', $criterion->val)),
            GridFilterCriterion::OP_NEQ => tap(true, fn () => $query->where($dbCol, '!=', $criterion->val)),
            GridFilterCriterion::OP_IN => tap(true, fn () => $query->whereIn($dbCol, $criterion->values)),
            default => false,
        };
    }

    private static function applyBooleanFilter(
        EloquentBuilder|QueryBuilder $query,
        string $dbCol,
        GridFilterCriterion $criterion,
    ): bool {
        $bool = GridCriterionNormalizer::parseStrictBoolean((string) $criterion->val);
        if ($bool === null) {
            return false;
        }

        return match ($criterion->op) {
            GridFilterCriterion::OP_EQ => tap(true, fn () => $query->where($dbCol, '=', $bool)),
            GridFilterCriterion::OP_NEQ => tap(true, fn () => $query->where($dbCol, '!=', $bool)),
            default => false,
        };
    }

    /**
     * Wrap UNION queries into a derived source table before applying search, QBE filters,
     * count, sort, and slicing so WHERE predicates apply across every union branch instead
     * of silently filtering only the first branch.
     */
    private static function wrapUnionIfNeeded(EloquentBuilder|QueryBuilder $query): EloquentBuilder|QueryBuilder
    {
        $rawQuery = $query instanceof EloquentBuilder ? $query->getQuery() : $query;
        if (empty($rawQuery->unions)) {
            return $query;
        }

        $base = $query instanceof EloquentBuilder
            ? (clone $query)->toBase()
            : clone $query;

        $outerOrders = $base->unionOrders;
        $outerOrderBindings = $base->bindings['unionOrder'] ?? [];

        $without = ['unionOrders', 'unionLimit', 'unionOffset'];
        $withoutBindings = ['unionOrder'];
        if ($base->limit === null) {
            $without[] = 'orders';
            $withoutBindings[] = 'order';
        }

        $innerUnion = $base
            ->cloneWithout($without)
            ->cloneWithoutBindings($withoutBindings);

        $outerQuery = $base->newQuery()->fromSub($innerUnion, 'grid_union_source');
        if (! empty($outerOrders)) {
            $outerQuery->orders = $outerOrders;
            $outerQuery->bindings['order'] = $outerOrderBindings;
        }

        if ($query instanceof EloquentBuilder) {
            return $query->getModel()
                ->newQueryWithoutScopes()
                ->setEagerLoads($query->getEagerLoads())
                ->setQuery($outerQuery);
        }

        return $outerQuery;
    }

    private static function countTotal(EloquentBuilder|QueryBuilder $query): int
    {
        $base = $query instanceof EloquentBuilder
            ? (clone $query)->toBase()
            : clone $query;

        $hasGroups = ! empty($base->groups);
        $hasHavings = ! empty($base->havings);
        $hasUnions = ! empty($base->unions);
        $isDistinct = (bool) $base->distinct;

        if (! $hasGroups && ! $hasHavings && ! $hasUnions && ! $isDistinct) {
            return (int) $base
                ->cloneWithout(['columns', 'orders', 'limit', 'offset'])
                ->cloneWithoutBindings(['select', 'order'])
                ->count();
        }

        if ($hasGroups && ! $hasHavings && ! $hasUnions && ! $isDistinct && ! self::groupsReferenceSelectAlias($base)) {
            $sub = $base
                ->cloneWithout(['columns', 'orders', 'limit', 'offset'])
                ->cloneWithoutBindings(['select', 'order'])
                ->selectRaw('1');

            return (int) $base->newQuery()
                ->fromSub($sub, 'grid_count_table')
                ->count();
        }

        $without = ['unionOrders', 'limit', 'offset', 'unionLimit', 'unionOffset'];
        $withoutBindings = ['unionOrder'];
        if (! $hasUnions || $base->limit === null) {
            $without[] = 'orders';
            $withoutBindings[] = 'order';
        }

        $sub = $base
            ->cloneWithout($without)
            ->cloneWithoutBindings($withoutBindings);

        if ((empty($sub->columns) || $sub->columns === ['*']) && ! empty($sub->joins)) {
            $fromAlias = self::extractFromAlias($sub->from, $sub->getGrammar());
            if ($fromAlias !== null) {
                $sub->columns = null;
                $sub->select($fromAlias.'.*');
            }
        }

        return (int) $base->newQuery()
            ->fromSub($sub, 'grid_count_table')
            ->count();
    }

    /**
     * Detect whether any GROUP BY entry may depend on a SELECT alias or positional column index.
     */
    private static function groupsReferenceSelectAlias(QueryBuilder $base): bool
    {
        if (empty($base->groups)) {
            return false;
        }

        $grammar = $base->getGrammar();
        $selectAliases = [];

        foreach ($base->columns ?? [] as $column) {
            $sql = is_string($column)
                ? $column
                : ($column instanceof Expression ? (string) $column->getValue($grammar) : '');

            if ($sql === '') {
                continue;
            }

            if (preg_match_all('/\bas\s+`?([A-Za-z_][A-Za-z0-9_]*)`?(?=\s*(?:,|\z))/i', $sql, $matches) > 0) {
                foreach ($matches[1] as $alias) {
                    $selectAliases[strtolower($alias)] = true;
                }
            }
        }

        foreach ($base->groups as $group) {
            $groupSql = trim(is_string($group)
                ? $group
                : ($group instanceof Expression ? (string) $group->getValue($grammar) : ''));

            if ($groupSql === '') {
                continue;
            }

            // Positional GROUP BY (e.g. `GROUP BY 1`) depends on SELECT columns.
            if (preg_match('/\A\d+\z/', $groupSql) === 1) {
                return true;
            }

            // Qualified `table.column` references cannot be SELECT aliases.
            if (preg_match('/\A`?[A-Za-z0-9_]+`?\.`?[A-Za-z0-9_]+`?\z/', $groupSql) === 1) {
                continue;
            }

            foreach (array_keys($selectAliases) as $alias) {
                if (preg_match('/\b'.preg_quote($alias, '/').'\b/i', $groupSql) === 1) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Extract the effective table or alias name from a QueryBuilder::$from value
     * (handles plain table names, `table as alias`, `table alias`, and `fromSub` Expressions).
     */
    private static function extractFromAlias(mixed $from, Grammar $grammar): ?string
    {
        if ($from instanceof Expression) {
            $raw = trim((string) $from->getValue($grammar));
            if (preg_match('/\)\s+(?:as\s+)?`?([A-Za-z0-9_]{1,64})`?\s*\z/i', $raw, $matches) === 1) {
                return $matches[1];
            }

            return null;
        }

        if (! is_string($from)) {
            return null;
        }

        $raw = trim($from);
        if ($raw === '') {
            return null;
        }

        if (preg_match('/\A`?[A-Za-z0-9_]{1,64}`?(?:\.`?[A-Za-z0-9_]{1,64}`?)?\s+(?:as\s+)?`?([A-Za-z0-9_]{1,64})`?\z/i', $raw, $matches) === 1) {
            return $matches[1];
        }

        if (preg_match('/\A`?([A-Za-z0-9_]{1,64})`?(?:\.`?([A-Za-z0-9_]{1,64})`?)?\z/', $raw, $matches) === 1) {
            return ($matches[2] ?? '') !== '' ? $matches[2] : $matches[1];
        }

        return null;
    }

    /**
     * @return list<array{col: string, dir: 'asc'|'desc'}>
     */
    private static function resolveAppliedSort(GridRequest $request, GridColumnMap $columns): array
    {
        $applied = [];

        foreach ($request->sort as $entry) {
            $dir = $entry['dir'] ?? null;
            if ($dir !== 'asc' && $dir !== 'desc') {
                continue;
            }

            $column = $columns->sortable($entry['col']);
            if ($column === null) {
                continue;
            }

            $applied[] = [
                'col' => $column->key,
                'dir' => $dir,
            ];
        }

        return $applied;
    }

    /**
     * @param  list<array{col: string, dir: 'asc'|'desc'}>  $appliedSort
     * @param  (callable(EloquentBuilder|QueryBuilder): void)|null  $defaultOrder
     * @param  (callable(EloquentBuilder|QueryBuilder): void)|null  $tieBreaker
     */
    private static function applySorting(
        EloquentBuilder|QueryBuilder $query,
        GridColumnMap $columns,
        array $appliedSort,
        ?callable $defaultOrder,
        ?callable $tieBreaker,
    ): void {
        if ($appliedSort !== []) {
            $query->reorder();

            foreach ($appliedSort as $entry) {
                $column = $columns->sortable($entry['col']);
                if ($column === null) {
                    continue;
                }

                if ($column->sortUsing !== null) {
                    ($column->sortUsing)($query, $entry['dir']);
                } elseif ($column->dbColumn !== null) {
                    $query->orderBy($column->dbColumn, $entry['dir']);
                }
            }

            if ($tieBreaker !== null) {
                $tieBreaker($query);
            }

            return;
        }

        if ($defaultOrder !== null) {
            $query->reorder();
            $defaultOrder($query);
        }
    }
}
