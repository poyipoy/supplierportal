<?php

namespace App\Support\DataTables;

use App\Support\DataTables\Concerns\HardensDataTablePagingAndOrdering;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Yajra\DataTables\QueryDataTable;

class SafeQueryDataTable extends QueryDataTable
{
    use HardensDataTablePagingAndOrdering;

    public const MIN_PAGE_LENGTH = 1;

    public const MAX_PAGE_LENGTH = 100;

    /**
     * Security-sensitive columns that must never be exposed to client-controlled
     * DataTables search, filter, or ordering clauses.
     *
     * @var list<string>
     */
    public const SENSITIVE_COLUMNS = [
        'password',
        'remember_token',
        'two_factor_secret',
        'two_factor_recovery_codes',
        'two_factor_confirmed_at',
        'two_factor_last_used_step',
        'token_hash',
        'jti_hash',
        'device_hash',
        'auth_session_version',
        'secret',
        'access_token',
        'refresh_token',
        'api_token',
        'client_secret',
        'verification_token',
        'private_key',
    ];

    protected function isBlacklisted($column): bool
    {
        if (! is_string($column) || $column === '') {
            return true;
        }

        if ($this->hasInvalidIdentifierOrSensitiveSegment($column)) {
            return true;
        }

        if (str_contains($column, '.') && ! $this->isAllowedQualifiedColumn($column)) {
            return true;
        }

        if ($this->isColumnExplicitlyBlacklisted($column, $this->getTablePrefix($this->query))) {
            return true;
        }

        return parent::isBlacklisted($column);
    }

    /**
     * @param  QueryBuilder|EloquentBuilder  $query
     */
    protected function compileQuerySearch($query, string $column, string $keyword, string $boolean = 'or'): void
    {
        if ($this->hasInvalidIdentifierOrSensitiveSegment($column)) {
            return;
        }

        if (str_contains($column, '.') && ! $this->isAllowedQualifiedColumn($column)) {
            return;
        }

        parent::compileQuerySearch($query, $column, $keyword, $boolean);
    }

    protected function hasInvalidIdentifierOrSensitiveSegment(string $column): bool
    {
        if (preg_match('/\A[A-Za-z0-9_]+(?:\.[A-Za-z0-9_]+)*\z/', $column) !== 1) {
            return true;
        }

        foreach (explode('.', $column) as $segment) {
            if (in_array(strtolower($segment), self::SENSITIVE_COLUMNS, true)) {
                return true;
            }
        }

        return false;
    }

    protected function isAllowedQualifiedColumn(string $column): bool
    {
        if (substr_count($column, '.') !== 1) {
            return false;
        }

        [$tableOrAlias] = explode('.', $column, 2);

        $baseQuery = $this->getBaseQueryBuilder();
        $allowedTables = $this->collectJoinedAndBaseTables($baseQuery);

        return in_array(strtolower($tableOrAlias), $allowedTables, true);
    }

    /**
     * @return list<string>
     */
    protected function collectJoinedAndBaseTables(QueryBuilder $baseQuery): array
    {
        $tables = [];

        $from = $baseQuery->from;
        if (is_string($from) && $from !== '') {
            $tables[] = strtolower($from);
            if (preg_match('/\b(?:as\s+)?([A-Za-z0-9_]+)\z/i', trim($from), $matches) === 1) {
                $tables[] = strtolower($matches[1]);
            }
        }

        foreach ($baseQuery->joins ?? [] as $join) {
            if (is_string($join->table ?? null) && $join->table !== '') {
                $rawTable = trim($join->table);
                $tables[] = strtolower($rawTable);
                if (preg_match('/^([A-Za-z0-9_]+)(?:\s+(?:as\s+)?([A-Za-z0-9_]+))?/i', $rawTable, $matches) === 1) {
                    $tables[] = strtolower($matches[1]);
                    if (isset($matches[2])) {
                        $tables[] = strtolower($matches[2]);
                    }
                }
            }
        }

        return array_values(array_unique($tables));
    }
}
