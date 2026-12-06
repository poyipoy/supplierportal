<?php

namespace App\Support\DataTables;

use App\Support\DataTables\Concerns\HardensDataTablePagingAndOrdering;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Yajra\DataTables\EloquentDataTable;

class SafeEloquentDataTable extends EloquentDataTable
{
    use HardensDataTablePagingAndOrdering;

    protected function isBlacklisted($column): bool
    {
        if (! is_string($column) || $column === '') {
            return true;
        }

        if ($this->hasInvalidIdentifierOrSensitiveSegment($column)) {
            return true;
        }

        if ($this->targetsHiddenAttribute($column)) {
            return true;
        }

        if (str_contains($column, '.') && ! $this->isAllowedEloquentDottedColumn($column)) {
            return true;
        }

        $baseTable = $this->query->getModel()->getTable();

        if ($this->isColumnExplicitlyBlacklisted($column, $baseTable)) {
            return true;
        }

        if (! parent::isBlacklisted($column)) {
            return false;
        }

        // Yajra's columnSearch() resolves base columns to `<table>.<column>` before
        // compileQuerySearch(); allow that exact base-table qualification when the
        // unqualified column is permitted and neither form is blacklisted.
        if (substr_count($column, '.') === 1) {
            [$prefix, $unqualified] = explode('.', $column, 2);

            if (
                strcasecmp($prefix, $baseTable) === 0
                && ! parent::isBlacklisted($unqualified)
            ) {
                return false;
            }
        }

        return true;
    }

    /**
     * Override Yajra's compileQuerySearch to close the un-whitelisted multi-dot
     * `substr_count($column, '.') > 1` traversal bypass and sensitive attribute queries.
     *
     * @param  QueryBuilder|EloquentBuilder  $query
     */
    protected function compileQuerySearch($query, string $column, string $keyword, string $boolean = 'or', bool $nested = false): void
    {
        if (! $nested && $this->isBlacklisted($column)) {
            return;
        }

        if ($nested && $this->hasInvalidIdentifierOrSensitiveSegment($column)) {
            return;
        }

        parent::compileQuerySearch($query, $column, $keyword, $boolean, $nested);
    }

    protected function resolveRelationColumn(string $column): string
    {
        if ($this->hasInvalidIdentifierOrSensitiveSegment($column) || $this->targetsHiddenAttribute($column)) {
            return $this->query->getModel()->getQualifiedKeyName();
        }

        if (str_contains($column, '.') && ! $this->isAllowedEloquentDottedColumn($column)) {
            return $this->query->getModel()->getQualifiedKeyName();
        }

        // Prevent `SELECT *` from clobbering base model columns (e.g. `id`, `created_at`, `status`)
        // or hydrating joined table attributes (e.g. `users.password`) when Yajra performs a LEFT JOIN
        // for an eager-loaded relation during ordering.
        if (str_contains($column, '.')) {
            $parts = explode('.', $column);
            array_pop($parts);
            $relation = (string) preg_replace('/\[.*?\]/', '', implode('.', $parts));

            if ($relation !== '' && ! $this->isNotEagerLoaded($relation)) {
                $baseQuery = $this->getBaseQueryBuilder();
                if (empty($baseQuery->columns) || $baseQuery->columns === ['*']) {
                    $this->query->select($this->query->getModel()->getTable().'.*');
                }
            }
        }

        return parent::resolveRelationColumn($column);
    }

    private function hasInvalidIdentifierOrSensitiveSegment(string $column): bool
    {
        if (preg_match('/\A[A-Za-z0-9_]+(?:\.[A-Za-z0-9_]+)*\z/', $column) !== 1) {
            return true;
        }

        foreach (explode('.', $column) as $segment) {
            if (in_array(strtolower($segment), SafeQueryDataTable::SENSITIVE_COLUMNS, true)) {
                return true;
            }
        }

        return false;
    }

    private function targetsHiddenAttribute(string $column): bool
    {
        $model = $this->query->getModel();

        if (! str_contains($column, '.')) {
            return in_array(strtolower($column), array_map('strtolower', $model->getHidden()), true);
        }

        $segments = explode('.', $column);
        $leaf = strtolower(array_pop($segments));
        $prefix = implode('.', $segments);

        if (strcasecmp($prefix, $model->getTable()) === 0) {
            return in_array($leaf, array_map('strtolower', $model->getHidden()), true);
        }

        $current = $model;
        foreach ($segments as $segment) {
            if (! method_exists($current, $segment)) {
                return false;
            }

            try {
                $relation = $current->$segment();
            } catch (\Throwable) {
                return true;
            }

            if (! $relation instanceof Relation) {
                return false;
            }

            if ($relation instanceof MorphTo) {
                return true;
            }

            $current = $relation->getRelated();
        }

        return in_array($leaf, array_map('strtolower', $current->getHidden()), true);
    }

    private function isAllowedEloquentDottedColumn(string $column): bool
    {
        $segments = explode('.', $column);
        array_pop($segments);
        $relationPath = implode('.', $segments);

        $model = $this->query->getModel();
        if (strcasecmp($relationPath, $model->getTable()) === 0) {
            return true;
        }

        $eagerLoads = $this->query->getEagerLoads();
        if (array_key_exists($relationPath, $eagerLoads)) {
            $current = $model;
            foreach ($segments as $segment) {
                if (! method_exists($current, $segment)) {
                    return false;
                }

                try {
                    $relation = $current->$segment();
                } catch (\Throwable) {
                    return false;
                }

                if (! $relation instanceof Relation) {
                    return false;
                }

                if ($relation instanceof MorphTo) {
                    return false;
                }

                $current = $relation->getRelated();
            }

            return true;
        }

        if (substr_count($column, '.') === 1) {
            $baseQuery = $this->getBaseQueryBuilder();
            $allowedTables = [$model->getTable()];

            foreach ($baseQuery->joins ?? [] as $join) {
                if (is_string($join->table ?? null) && $join->table !== '') {
                    $rawTable = trim($join->table);
                    $allowedTables[] = $rawTable;
                    if (preg_match('/^([A-Za-z0-9_]+)(?:\s+(?:as\s+)?([A-Za-z0-9_]+))?/i', $rawTable, $matches) === 1) {
                        $allowedTables[] = $matches[1];
                        if (isset($matches[2])) {
                            $allowedTables[] = $matches[2];
                        }
                    }
                }
            }

            return in_array(strtolower($relationPath), array_map('strtolower', $allowedTables), true);
        }

        return false;
    }
}
