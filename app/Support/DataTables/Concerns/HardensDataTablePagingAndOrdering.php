<?php

namespace App\Support\DataTables\Concerns;

use App\Support\DataTables\SafeQueryDataTable;
use Illuminate\Support\Str;
use Yajra\DataTables\Processors\DataProcessor;
use Yajra\DataTables\Utilities\Helper;

/**
 * Shared server-side paging and ordering hardening for SafeQueryDataTable and SafeEloquentDataTable.
 *
 * - Enforces an unconditional server-side page length cap (1..100, fallback configured default)
 *   so client requests omitting start/length or sending length=-1 / length=100000 / invalid values
 *   cannot bypass pagination.
 * - Bounds `start` safely below PHP_INT_MAX so DataProcessor::$start (++$this->start) can never overflow.
 * - Supports deferred defaultOrder(callable) so base queries carry no ORDER BY during COUNT
 *   preparation (eliminating Yajra's derived-table `count_row_table` wrapper) and client-requested
 *   order[] clears any base order via reorder() instead of being shadowed.
 * - Safely ignores malformed `order[]` / `columns[]` payloads and falls back to defaultOrder()
 *   instead of crashing with TypeError / InvalidArgumentException 500s.
 */
trait HardensDataTablePagingAndOrdering
{
    private const MAX_START_OFFSET = 2_147_483_647;

    private const MAX_ORDER_COLUMNS = 10;

    private const MAX_INSPECTED_ORDER_ENTRIES = 50;

    /**
     * Default ordering callback applied only when the client sends no valid order columns.
     *
     * @var callable|null
     */
    protected $defaultOrderCallback = null;

    /**
     * Register a default ordering callback that only runs when the client sends no valid order[] columns.
     *
     * @return $this
     */
    public function defaultOrder(callable $callback): static
    {
        $this->defaultOrderCallback = $callback;

        return $this;
    }

    /**
     * Always apply bounded pagination unless skipPaging() was explicitly requested server-side.
     */
    protected function paginate(): void
    {
        if (! $this->skipPaging) {
            $this->paging();
        }
    }

    /**
     * Perform bounded pagination with safe start offset and capped length.
     */
    public function paging(): void
    {
        $start = $this->resolveSafeStart();
        $limit = $this->resolveSafeLength();

        if (is_callable($this->limitCallback)) {
            $this->query->limit($limit);
            call_user_func_array($this->limitCallback, [$this->query]);
        } else {
            $this->query->skip($start)->take($limit);
        }
    }

    /**
     * Use the sanitized non-negative start offset when computing DT_RowIndex.
     *
     * @param  iterable  $results
     */
    protected function processResults($results, $object = false): array
    {
        $processor = new DataProcessor(
            $results,
            $this->getColumnsDefinition(),
            $this->templates,
            $this->resolveSafeStart()
        );

        return $processor->process($object);
    }

    /**
     * Safely resolve a client-supplied column name without crashing on missing/malformed entries
     * or invalid SQL identifier characters.
     */
    protected function getColumnName(int $index, bool $wantsAlias = false): ?string
    {
        $columns = $this->request->getBaseRequest()->input('columns');
        if (! is_array($columns) || ! array_key_exists($index, $columns) || ! is_array($columns[$index])) {
            return null;
        }

        $columnDef = $columns[$index];
        $rawName = $columnDef['name'] ?? null;
        $rawData = $columnDef['data'] ?? null;

        if (is_scalar($rawName) && trim((string) $rawName) !== '') {
            $column = trim((string) $rawName);
        } elseif (is_scalar($rawData) && trim((string) $rawData) !== '') {
            $column = trim((string) $rawData);
        } else {
            return null;
        }

        if (preg_match('/\A[a-zA-Z0-9_.\-> ]+\z/', $column) !== 1) {
            return null;
        }

        if (is_numeric($column)) {
            $column = $this->getColumnNameByIndex($index);
        }

        if (Str::contains(Str::upper($column), ' AS ')) {
            $column = Helper::extractColumnName($column, $wantsAlias);
        }

        return $column !== '' ? $column : null;
    }

    /**
     * Apply valid client-requested order[] columns after clearing any base order via reorder(),
     * or fall back to the configured defaultOrder() callback when no valid client order exists.
     */
    protected function defaultOrdering(): void
    {
        $validOrderables = $this->resolveSafeOrderableColumns();

        if ($validOrderables === []) {
            if (is_callable($this->defaultOrderCallback)) {
                call_user_func($this->defaultOrderCallback, $this->query);
            }

            return;
        }

        $this->query->reorder();

        foreach ($validOrderables as $orderable) {
            if ($this->hasOrderColumn($orderable['name'])) {
                $this->applyOrderColumn($orderable);
            } else {
                $column = $this->resolveRelationColumn($orderable['name']);
                $nullsLastSql = $this->getNullsLastSql($column, $orderable['direction']);
                $normalSql = $this->wrap($column).' '.$orderable['direction'];
                $sql = $this->nullsLast ? $nullsLastSql : $normalSql;
                $this->query->orderByRaw($sql);
            }
        }
    }

    /**
     * Parse and filter client `order[]` clauses defensively so malformed inputs never throw 500s.
     *
     * @return list<array{column: int, direction: 'asc'|'desc', name: string}>
     */
    protected function resolveSafeOrderableColumns(): array
    {
        $baseRequest = $this->request->getBaseRequest();
        $rawOrder = $baseRequest->input('order');
        $rawColumns = $baseRequest->input('columns');

        if (! is_array($rawOrder) || ! is_array($rawColumns) || $rawOrder === []) {
            return [];
        }

        $valid = [];
        $entries = array_slice(array_values($rawOrder), 0, self::MAX_INSPECTED_ORDER_ENTRIES);

        foreach ($entries as $entry) {
            if (! is_array($entry)) {
                continue;
            }

            $rawColumnIndex = $entry['column'] ?? null;
            if (is_int($rawColumnIndex) && $rawColumnIndex >= 0) {
                $columnIndex = $rawColumnIndex;
            } elseif (is_string($rawColumnIndex) && ctype_digit(trim($rawColumnIndex))) {
                $columnIndex = (int) trim($rawColumnIndex);
            } else {
                continue;
            }

            if (! array_key_exists($columnIndex, $rawColumns) || ! is_array($rawColumns[$columnIndex])) {
                continue;
            }

            $columnSpec = $rawColumns[$columnIndex];
            if (array_key_exists('orderable', $columnSpec)) {
                $flag = $columnSpec['orderable'];
                $isOrderable = $flag === true
                    || $flag === 1
                    || (is_string($flag) && in_array(strtolower(trim($flag)), ['true', '1'], true));
                if (! $isOrderable) {
                    continue;
                }
            }

            $rawDir = $entry['dir'] ?? null;
            if (! is_scalar($rawDir)) {
                continue;
            }

            $direction = strtolower(trim((string) $rawDir));
            if (! in_array($direction, ['asc', 'desc'], true)) {
                continue;
            }

            $name = $this->getColumnName($columnIndex, true);
            if (! is_string($name) || $name === '') {
                continue;
            }

            if ($this->hasOrderColumn($name)) {
                if (($this->columnDef['order'][$name]['sql'] ?? false) === false) {
                    continue;
                }
            } elseif ($this->isBlacklisted($name)) {
                continue;
            }

            $valid[] = [
                'column' => $columnIndex,
                'direction' => $direction,
                'name' => $name,
            ];

            if (count($valid) >= self::MAX_ORDER_COLUMNS) {
                break;
            }
        }

        return $valid;
    }

    /**
     * Case-insensitive check against the configured/dynamic blacklist, including base-table
     * qualified variants (`<table>.<column>`) so uppercase identifiers cannot bypass blacklisting on MySQL/MariaDB.
     */
    protected function isColumnExplicitlyBlacklisted(string $column, ?string $baseTable = null): bool
    {
        $colDef = $this->getColumnsDefinition();
        $blacklist = $colDef['blacklist'] ?? [];
        if (! is_array($blacklist) || $blacklist === []) {
            return false;
        }

        $lowerBlacklist = array_map(
            'strtolower',
            array_filter($blacklist, 'is_string')
        );

        if (in_array(strtolower($column), $lowerBlacklist, true)) {
            return true;
        }

        if (is_string($baseTable) && $baseTable !== '' && substr_count($column, '.') === 1) {
            [$prefix, $unqualified] = explode('.', $column, 2);
            if (strcasecmp($prefix, $baseTable) === 0 && in_array(strtolower($unqualified), $lowerBlacklist, true)) {
                return true;
            }
        }

        return false;
    }

    protected function resolveSafeStart(): int
    {
        $raw = $this->request->getBaseRequest()->input('start');
        if ($raw === null || $raw === '' || ! is_scalar($raw)) {
            return 0;
        }

        $trimmed = is_string($raw) ? trim($raw) : $raw;
        if (! is_numeric($trimmed)) {
            return 0;
        }

        $numeric = (float) $trimmed;
        if (! is_finite($numeric) || $numeric <= 0) {
            return 0;
        }

        $maxStart = min(self::MAX_START_OFFSET, PHP_INT_MAX - SafeQueryDataTable::MAX_PAGE_LENGTH);
        if ($numeric >= $maxStart) {
            return $maxStart;
        }

        return (int) $numeric;
    }

    protected function resolveSafeLength(): int
    {
        $configuredDefault = config('user_preferences.defaults.page_size', 25);
        $default = is_numeric($configuredDefault) ? (int) $configuredDefault : 25;
        $default = max(
            SafeQueryDataTable::MIN_PAGE_LENGTH,
            min(SafeQueryDataTable::MAX_PAGE_LENGTH, $default)
        );

        $raw = $this->request->getBaseRequest()->input('length');
        if ($raw === null || $raw === '' || ! is_scalar($raw)) {
            return $default;
        }

        $trimmed = is_string($raw) ? trim($raw) : $raw;
        if (! is_numeric($trimmed)) {
            return $default;
        }

        $numeric = (float) $trimmed;
        if (! is_finite($numeric) || $numeric < SafeQueryDataTable::MIN_PAGE_LENGTH) {
            return $default;
        }

        if ($numeric > SafeQueryDataTable::MAX_PAGE_LENGTH) {
            return SafeQueryDataTable::MAX_PAGE_LENGTH;
        }

        return max(
            SafeQueryDataTable::MIN_PAGE_LENGTH,
            min(SafeQueryDataTable::MAX_PAGE_LENGTH, (int) $numeric)
        );
    }
}
