<?php

namespace App\Support\Grid;

use Illuminate\Container\Container;
use Illuminate\Http\Request;
use InvalidArgumentException;

/**
 * Immutable, defensively sanitized server-side grid request parameters.
 *
 * Supports both Page-Based pagination (`mode=paginated`) and AG Grid Community
 * InfiniteRowModel block slicing (`mode=infinite`), multi-column sort (<= 3),
 * typed column QBE filters (<= 25), and bounded global search.
 *
 * Malformed, non-scalar, overflowed, or excessive client inputs are sanitized
 * cleanly without throwing HTTP 500 errors.
 */
final readonly class GridRequest
{
    public const MODE_PAGINATED = 'paginated';

    public const MODE_INFINITE = 'infinite';

    /** @var list<int> */
    public const ALLOWED_PAGE_SIZES = [10, 25, 50, 100];

    public const DEFAULT_PAGE_SIZE = 25;

    public const MIN_INFINITE_BLOCK_SIZE = 1;

    public const MAX_INFINITE_BLOCK_SIZE = 100;

    public const MAX_OFFSET = 2_147_483_647;

    public const MAX_SORT_COLUMNS = 3;

    public const MAX_FILTERS = 25;

    public const MAX_SEARCH_LENGTH = 200;

    public const MAX_FILTER_VALUE_LENGTH = 200;

    private const MAX_INSPECTED_SORT_ENTRIES = 25;

    private const MAX_INSPECTED_FILTER_ENTRIES = 100;

    private const MAX_INSPECTED_IN_VALUES = 250;

    private const MAX_JSON_INPUT_BYTES = 65_536;

    private const MAX_JSON_DEPTH = 8;

    /** @var list<array{col: string, dir: 'asc'|'desc'}> */
    public array $sort;

    /** @var array<string, GridFilterCriterion> */
    public array $filters;

    /**
     * @param  list<array{col: string, dir: 'asc'|'desc'}>  $sort
     * @param  array<string, GridFilterCriterion>  $filters
     */
    public function __construct(
        public string $mode,
        public int $page,
        public int $perPage,
        public int $startRow,
        public int $endRow,
        array $sort = [],
        array $filters = [],
        public string $search = '',
    ) {
        if ($mode !== self::MODE_PAGINATED && $mode !== self::MODE_INFINITE) {
            throw new InvalidArgumentException("Unsupported grid request mode [{$mode}].");
        }

        if (! in_array($perPage, self::ALLOWED_PAGE_SIZES, true)) {
            throw new InvalidArgumentException("Grid request perPage [{$perPage}] must be one of the allowed page sizes.");
        }

        if ($page < 1) {
            throw new InvalidArgumentException("Grid request page [{$page}] must be >= 1.");
        }

        if ($startRow < 0 || $startRow > self::MAX_OFFSET) {
            throw new InvalidArgumentException("Grid request startRow [{$startRow}] is out of bounds.");
        }

        $blockSize = $endRow - $startRow;
        if ($blockSize < self::MIN_INFINITE_BLOCK_SIZE || $blockSize > self::MAX_INFINITE_BLOCK_SIZE) {
            throw new InvalidArgumentException("Grid request row block size [{$blockSize}] must be between 1 and 100.");
        }

        if (count($sort) > self::MAX_SORT_COLUMNS) {
            throw new InvalidArgumentException('Grid request cannot exceed '.self::MAX_SORT_COLUMNS.' sort entries.');
        }

        $validatedSort = [];
        $seenSortCols = [];
        foreach ($sort as $index => $entry) {
            if (! is_array($entry) || ! isset($entry['col'], $entry['dir']) || ! is_string($entry['col']) || ! is_string($entry['dir'])) {
                throw new InvalidArgumentException("Invalid grid sort entry at index [{$index}].");
            }

            if (preg_match('/\A[A-Za-z0-9_]{1,64}\z/', $entry['col']) !== 1) {
                throw new InvalidArgumentException("Invalid grid sort column [{$entry['col']}].");
            }

            if ($entry['dir'] !== 'asc' && $entry['dir'] !== 'desc') {
                throw new InvalidArgumentException("Invalid grid sort direction [{$entry['dir']}].");
            }

            $dedupeKey = strtolower($entry['col']);
            if (isset($seenSortCols[$dedupeKey])) {
                throw new InvalidArgumentException("Duplicate grid sort column [{$entry['col']}].");
            }
            $seenSortCols[$dedupeKey] = true;

            $validatedSort[] = [
                'col' => $entry['col'],
                'dir' => $entry['dir'],
            ];
        }
        $this->sort = $validatedSort;

        if (count($filters) > self::MAX_FILTERS) {
            throw new InvalidArgumentException('Grid request cannot exceed '.self::MAX_FILTERS.' filter criteria.');
        }

        $validatedFilters = [];
        foreach ($filters as $colKey => $criterion) {
            if (! is_string($colKey) || ! $criterion instanceof GridFilterCriterion || $criterion->col !== $colKey) {
                throw new InvalidArgumentException('Grid request filters must map column keys to matching GridFilterCriterion instances.');
            }
            $validatedFilters[$colKey] = $criterion;
        }
        $this->filters = $validatedFilters;

        if (! mb_check_encoding($search, 'UTF-8') || str_contains($search, "\0") || mb_strlen($search, 'UTF-8') > self::MAX_SEARCH_LENGTH) {
            throw new InvalidArgumentException('Grid request search must be valid UTF-8 within the maximum length.');
        }
    }

    public static function fromHttpRequest(Request $request, ?int $defaultPerPage = null): self
    {
        $resolvedDefaultPerPage = self::resolveDefaultPerPage($defaultPerPage);
        $perPage = self::parsePerPage(
            $request->input('per_page') ?? $request->input('perPage'),
            $resolvedDefaultPerPage
        );
        $mode = self::parseMode($request->input('mode'));

        if ($mode === self::MODE_INFINITE) {
            $startRow = self::parseStartRow($request->input('start_row') ?? $request->input('startRow'));
            $endRow = self::parseEndRow($request->input('end_row') ?? $request->input('endRow'), $startRow, $perPage);
            $page = intdiv($startRow, $perPage) + 1;
        } else {
            $page = self::parsePage($request->input('page'), $perPage);
            $startRow = ($page - 1) * $perPage;
            $endRow = $startRow + $perPage;
        }

        return new self(
            mode: $mode,
            page: $page,
            perPage: $perPage,
            startRow: $startRow,
            endRow: $endRow,
            sort: self::parseSort($request->input('sort')),
            filters: self::parseFilters($request->input('filters')),
            search: self::parseSearch($request->input('search')),
        );
    }

    public function isInfinite(): bool
    {
        return $this->mode === self::MODE_INFINITE;
    }

    public function isPaginated(): bool
    {
        return $this->mode === self::MODE_PAGINATED;
    }

    public function offset(): int
    {
        return $this->startRow;
    }

    public function limit(): int
    {
        return $this->isInfinite()
            ? max(self::MIN_INFINITE_BLOCK_SIZE, min(self::MAX_INFINITE_BLOCK_SIZE, $this->endRow - $this->startRow))
            : $this->perPage;
    }

    private static function resolveDefaultPerPage(?int $defaultPerPage): int
    {
        if ($defaultPerPage !== null) {
            return in_array($defaultPerPage, self::ALLOWED_PAGE_SIZES, true)
                ? $defaultPerPage
                : self::DEFAULT_PAGE_SIZE;
        }

        $container = Container::getInstance();
        if ($container->bound('config')) {
            $configured = $container->make('config')->get('user_preferences.defaults.page_size', self::DEFAULT_PAGE_SIZE);
            if (is_int($configured) && in_array($configured, self::ALLOWED_PAGE_SIZES, true)) {
                return $configured;
            }
            if (is_string($configured) && preg_match('/\A\d{1,3}\z/', trim($configured)) === 1) {
                $parsed = (int) trim($configured);
                if (in_array($parsed, self::ALLOWED_PAGE_SIZES, true)) {
                    return $parsed;
                }
            }
        }

        return self::DEFAULT_PAGE_SIZE;
    }

    private static function parseMode(mixed $raw): string
    {
        if (! is_string($raw)) {
            return self::MODE_PAGINATED;
        }

        return strtolower(trim($raw)) === self::MODE_INFINITE
            ? self::MODE_INFINITE
            : self::MODE_PAGINATED;
    }

    private static function parsePerPage(mixed $raw, int $default): int
    {
        if (is_int($raw)) {
            return in_array($raw, self::ALLOWED_PAGE_SIZES, true) ? $raw : $default;
        }

        if (is_string($raw)) {
            $trimmed = trim($raw);
            if (preg_match('/\A\d{1,3}\z/', $trimmed) === 1) {
                $parsed = (int) $trimmed;
                if (in_array($parsed, self::ALLOWED_PAGE_SIZES, true)) {
                    return $parsed;
                }
            }
        }

        return $default;
    }

    private static function parsePage(mixed $raw, int $perPage): int
    {
        $maxPage = intdiv(self::MAX_OFFSET, $perPage) + 1;
        $parsed = self::parseBoundedNonNegativeInt($raw, $maxPage);

        if ($parsed === null || $parsed < 1) {
            return 1;
        }

        return $parsed;
    }

    private static function parseStartRow(mixed $raw): int
    {
        return self::parseBoundedNonNegativeInt($raw, self::MAX_OFFSET) ?? 0;
    }

    private static function parseEndRow(mixed $raw, int $startRow, int $defaultBlockSize): int
    {
        $maxEndRow = $startRow + self::MAX_INFINITE_BLOCK_SIZE;
        $parsed = self::parseBoundedNonNegativeInt($raw, $maxEndRow);

        if ($parsed === null || $parsed <= $startRow) {
            return $startRow + $defaultBlockSize;
        }

        $blockSize = max(
            self::MIN_INFINITE_BLOCK_SIZE,
            min(self::MAX_INFINITE_BLOCK_SIZE, $parsed - $startRow)
        );

        return $startRow + $blockSize;
    }

    /**
     * Parse a non-negative base-10 integer safely without float precision loss or int overflow.
     * Values above $max clamp to $max; invalid/negative/non-integer values return null.
     */
    private static function parseBoundedNonNegativeInt(mixed $raw, int $max): ?int
    {
        if (is_int($raw)) {
            if ($raw < 0) {
                return null;
            }

            return min($raw, $max);
        }

        if (! is_string($raw)) {
            return null;
        }

        $trimmed = trim($raw);
        if (preg_match('/\A\d+\z/', $trimmed) !== 1) {
            return null;
        }

        $normalized = ltrim($trimmed, '0');
        if ($normalized === '') {
            return 0;
        }

        $maxStr = (string) $max;
        if (
            strlen($normalized) > strlen($maxStr)
            || (strlen($normalized) === strlen($maxStr) && strcmp($normalized, $maxStr) >= 0)
        ) {
            return $max;
        }

        return (int) $normalized;
    }

    /**
     * @return list<array{col: string, dir: 'asc'|'desc'}>
     */
    private static function parseSort(mixed $raw): array
    {
        $entries = self::decodeArrayOrJson($raw);
        if ($entries === null || $entries === []) {
            return [];
        }

        $result = [];
        $seen = [];

        foreach (array_slice(array_values($entries), 0, self::MAX_INSPECTED_SORT_ENTRIES) as $entry) {
            if (! is_array($entry)) {
                continue;
            }

            $rawCol = $entry['col'] ?? null;
            $rawDir = $entry['dir'] ?? null;

            if (! is_string($rawCol) || ! is_string($rawDir)) {
                continue;
            }

            $col = trim($rawCol);
            if (preg_match('/\A[A-Za-z0-9_]{1,64}\z/', $col) !== 1) {
                continue;
            }

            $dir = strtolower(trim($rawDir));
            if ($dir !== 'asc' && $dir !== 'desc') {
                continue;
            }

            $dedupeKey = strtolower($col);
            if (isset($seen[$dedupeKey])) {
                continue;
            }
            $seen[$dedupeKey] = true;

            $result[] = [
                'col' => $col,
                'dir' => $dir,
            ];

            if (count($result) >= self::MAX_SORT_COLUMNS) {
                break;
            }
        }

        return $result;
    }

    /**
     * @return array<string, GridFilterCriterion>
     */
    private static function parseFilters(mixed $raw): array
    {
        $entries = self::decodeArrayOrJson($raw);
        if ($entries === null || $entries === []) {
            return [];
        }

        $result = [];
        $inspected = 0;

        foreach ($entries as $rawCol => $spec) {
            if ($inspected >= self::MAX_INSPECTED_FILTER_ENTRIES) {
                break;
            }
            $inspected++;

            if (! is_string($rawCol) || ! is_array($spec)) {
                continue;
            }

            $col = trim($rawCol);
            if (preg_match('/\A[A-Za-z0-9_]{1,64}\z/', $col) !== 1) {
                continue;
            }

            $rawOp = $spec['op'] ?? null;
            if (! is_string($rawOp)) {
                continue;
            }

            $op = strtolower(trim($rawOp));
            if (! in_array($op, GridFilterCriterion::OPERATORS, true)) {
                continue;
            }

            $criterion = self::buildCriterion($col, $op, $spec);
            if ($criterion === null) {
                continue;
            }

            $result[$col] = $criterion;

            if (count($result) >= self::MAX_FILTERS) {
                break;
            }
        }

        return $result;
    }

    /**
     * @param  array<mixed>  $spec
     */
    private static function buildCriterion(string $col, string $op, array $spec): ?GridFilterCriterion
    {
        if ($op === GridFilterCriterion::OP_EMPTY || $op === GridFilterCriterion::OP_NOT_EMPTY) {
            return new GridFilterCriterion(col: $col, op: $op);
        }

        if ($op === GridFilterCriterion::OP_IN) {
            $rawList = array_key_exists('values', $spec) ? $spec['values'] : ($spec['val'] ?? null);
            $values = [];
            $seen = [];

            if (is_array($rawList)) {
                $inspected = 0;
                foreach ($rawList as $item) {
                    if ($inspected >= self::MAX_INSPECTED_IN_VALUES) {
                        break;
                    }
                    $inspected++;

                    $normalized = self::normalizeFilterScalar($item);
                    if ($normalized === null || isset($seen[$normalized])) {
                        continue;
                    }
                    $seen[$normalized] = true;
                    $values[] = $normalized;
                    if (count($values) >= GridFilterCriterion::MAX_IN_VALUES) {
                        break;
                    }
                }
            } else {
                $single = self::normalizeFilterScalar($rawList);
                if ($single !== null) {
                    $values[] = $single;
                }
            }

            if ($values === []) {
                return null;
            }

            return new GridFilterCriterion(col: $col, op: $op, values: $values);
        }

        if ($op === GridFilterCriterion::OP_BETWEEN) {
            $val = self::normalizeFilterScalar($spec['val'] ?? null);
            $valTo = self::normalizeFilterScalar(
                array_key_exists('val_to', $spec) ? $spec['val_to'] : ($spec['valTo'] ?? null)
            );

            if ($val === null && $valTo === null) {
                return null;
            }

            return new GridFilterCriterion(col: $col, op: $op, val: $val, valTo: $valTo);
        }

        $val = self::normalizeFilterScalar($spec['val'] ?? null);
        if ($val === null) {
            return null;
        }

        return new GridFilterCriterion(col: $col, op: $op, val: $val);
    }

    private static function normalizeFilterScalar(mixed $raw): ?string
    {
        if ($raw === null || ! is_scalar($raw)) {
            return null;
        }

        if (is_bool($raw)) {
            return $raw ? 'true' : 'false';
        }

        if (is_float($raw) && ! is_finite($raw)) {
            return null;
        }

        $stringValue = (string) $raw;
        if (! mb_check_encoding($stringValue, 'UTF-8')) {
            return null;
        }

        $clean = trim(str_replace("\0", '', $stringValue));
        if ($clean === '') {
            return null;
        }

        return mb_substr($clean, 0, self::MAX_FILTER_VALUE_LENGTH, 'UTF-8');
    }

    private static function parseSearch(mixed $raw): string
    {
        if ($raw === null || is_bool($raw) || ! is_scalar($raw)) {
            return '';
        }

        if (is_float($raw) && ! is_finite($raw)) {
            return '';
        }

        $stringValue = (string) $raw;
        if (! mb_check_encoding($stringValue, 'UTF-8')) {
            return '';
        }

        $clean = trim(str_replace("\0", '', $stringValue));
        if ($clean === '') {
            return '';
        }

        return mb_substr($clean, 0, self::MAX_SEARCH_LENGTH, 'UTF-8');
    }

    /**
     * Safely read a scalar query parameter as a trimmed UTF-8 string.
     * Returns $default when the parameter is missing, non-scalar (e.g. crafted array `?q[]=x`),
     * boolean, non-finite float, or invalid UTF-8 so callers never trigger HTTP 500 casts.
     */
    public static function queryString(Request $request, string $key, string $default = ''): string
    {
        return self::sanitizeScalarString($request->query($key), $default);
    }

    /**
     * Safely read a scalar input parameter as a trimmed UTF-8 string.
     */
    public static function inputString(Request $request, string $key, string $default = ''): string
    {
        return self::sanitizeScalarString($request->input($key), $default);
    }

    private static function sanitizeScalarString(mixed $raw, string $default = ''): string
    {
        if ($raw === null || is_bool($raw) || ! is_scalar($raw)) {
            return $default;
        }

        if (is_float($raw) && ! is_finite($raw)) {
            return $default;
        }

        $stringValue = (string) $raw;
        if (! mb_check_encoding($stringValue, 'UTF-8')) {
            return $default;
        }

        return trim(str_replace("\0", '', $stringValue));
    }

    /**
     * @return array<mixed>|null
     */
    private static function decodeArrayOrJson(mixed $raw): ?array
    {
        if (is_array($raw)) {
            return $raw;
        }

        if (! is_string($raw)) {
            return null;
        }

        $trimmed = trim($raw);
        if ($trimmed === '' || strlen($trimmed) > self::MAX_JSON_INPUT_BYTES) {
            return null;
        }

        $decoded = json_decode($trimmed, true, self::MAX_JSON_DEPTH);
        if (json_last_error() !== JSON_ERROR_NONE || ! is_array($decoded)) {
            return null;
        }

        return $decoded;
    }
}
