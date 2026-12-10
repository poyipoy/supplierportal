<?php

namespace App\Support\Grid;

use Illuminate\Contracts\Support\Responsable;
use Illuminate\Http\JsonResponse;
use InvalidArgumentException;
use JsonSerializable;
use stdClass;

/**
 * Structured, typed, zero-raw-HTML JSON response contract for ADASI AG Grid endpoints.
 *
 * Implements Section 5.1 of the approved table standardization blueprint:
 * - `meta`: `{ version: 1, mode, sort, active_filters }`
 * - `data[]`: `{ id, cells, meta: { mmt_url, mmt_ref, smart_panel_url, selectable }, actions[] }`
 * - `pagination`: `{ page, per_page, total, last_page, from, to }`
 * - `infinite` (only when `mode === 'infinite'`): `{ start_row, end_row, last_row }`
 * - `totals`: associative map of typed summary cells (for AG Grid `pinnedBottomRowData`)
 */
final readonly class GridResponse implements JsonSerializable, Responsable
{
    public const PROTOCOL_VERSION = 1;

    private const RESERVED_ROW_META_KEYS = ['mmt_url', 'mmt_ref', 'smart_panel_url', 'selectable'];

    private const RESERVED_TOP_META_KEYS = ['version', 'mode', 'sort', 'active_filters'];

    /** @var list<array{id: string, cells: array<string, array<string, mixed>>, meta: array<string, mixed>, actions: list<array<string, mixed>>}> */
    public array $rows;

    /** @var array<string, array<string, mixed>> */
    public array $totals;

    /** @var array<string, mixed> */
    public array $extraMeta;

    /**
     * @param  list<array<string, mixed>>  $rows
     * @param  array<string, array<string, mixed>>  $totals
     * @param  array<string, mixed>  $extraMeta
     */
    public function __construct(
        public GridPageResult $page,
        array $rows,
        array $totals = [],
        array $extraMeta = [],
    ) {
        foreach (self::RESERVED_TOP_META_KEYS as $reservedKey) {
            if (array_key_exists($reservedKey, $extraMeta)) {
                throw new InvalidArgumentException("Reserved grid response meta key [{$reservedKey}] cannot be overwritten.");
            }
        }

        $normalizedTotals = self::validateAndNormalizeCellsMap($totals, 'totals');
        $normalizedExtraMeta = self::validateAndNormalizeUrlsRecursively($extraMeta, 'meta');

        $normalizedRows = [];
        foreach (array_values($rows) as $index => $rawRow) {
            if (! is_array($rawRow)) {
                throw new InvalidArgumentException("Grid row at index [{$index}] must be an array.");
            }
            $normalizedRows[] = self::validateAndNormalizeRowArray($rawRow, $index);
        }

        $this->rows = $normalizedRows;
        $this->totals = $normalizedTotals;
        $this->extraMeta = $normalizedExtraMeta;
    }

    /**
     * Build one normalized, URL-validated row payload for GridResponse.
     *
     * @param  array<string, array<string, mixed>>  $cells
     * @param  list<GridAction|array<string, mixed>>  $actions
     * @param  array<string, mixed>  $extraMeta
     * @return array{
     *     id: string,
     *     cells: array<string, array<string, mixed>>,
     *     meta: array<string, mixed>,
     *     actions: list<array<string, mixed>>
     * }
     */
    public static function row(
        string $id,
        array $cells,
        array $actions = [],
        ?string $mmtUrl = null,
        ?string $mmtRef = null,
        ?string $smartPanelUrl = null,
        bool $selectable = false,
        array $extraMeta = [],
    ): array {
        if (trim($id) === '') {
            throw new InvalidArgumentException('Grid row id must be a non-empty string.');
        }

        foreach (self::RESERVED_ROW_META_KEYS as $reservedKey) {
            if (array_key_exists($reservedKey, $extraMeta)) {
                throw new InvalidArgumentException("Reserved grid row meta key [{$reservedKey}] must be passed via its dedicated parameter.");
            }
        }

        $normalizedExtraMeta = self::validateAndNormalizeUrlsRecursively($extraMeta, 'row.meta');
        $normalizedCells = self::validateAndNormalizeCellsMap($cells, 'row.cells');

        $normalizedActions = self::normalizeActions($actions);

        return [
            'id' => $id,
            'cells' => $normalizedCells,
            'meta' => array_merge($normalizedExtraMeta, [
                'mmt_url' => GridUrl::assertNullableSafe($mmtUrl, 'mmt_url'),
                'mmt_ref' => $mmtRef,
                'smart_panel_url' => GridUrl::assertNullableSafe($smartPanelUrl, 'smart_panel_url'),
                'selectable' => $selectable,
            ]),
            'actions' => $normalizedActions,
        ];
    }

    /**
     * Build a GridResponse from a GridPageResult using a per-row mapper callback.
     *
     * @param  callable(mixed, int): array<string, mixed>  $rowMapper
     * @param  array<string, array<string, mixed>>  $totals
     * @param  array<string, mixed>  $extraMeta
     */
    public static function fromPage(
        GridPageResult $page,
        callable $rowMapper,
        array $totals = [],
        array $extraMeta = [],
    ): self {
        $mappedRows = [];
        $index = 0;

        foreach ($page->rows as $item) {
            $mappedRows[] = $rowMapper($item, $index);
            $index++;
        }

        return new self(
            page: $page,
            rows: $mappedRows,
            totals: $totals,
            extraMeta: $extraMeta,
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        $payload = [
            'meta' => array_merge($this->extraMeta, [
                'version' => self::PROTOCOL_VERSION,
                'mode' => $this->page->request->mode,
                'sort' => $this->page->appliedSort,
                'active_filters' => $this->page->activeFiltersArray(),
            ]),
            'data' => $this->rows,
            'pagination' => $this->page->pagination(),
        ];

        $infinite = $this->page->infinite();
        if ($infinite !== null) {
            $payload['infinite'] = $infinite;
        }

        $payload['totals'] = $this->totals;

        return $payload;
    }

    /**
     * JSON representation preserving empty associative maps (`active_filters`, `totals`) as JSON `{}`.
     *
     * @return array<string, mixed>
     */
    public function jsonSerialize(): array
    {
        $payload = $this->toArray();

        if ($payload['meta']['active_filters'] === []) {
            $payload['meta']['active_filters'] = new stdClass;
        }

        if ($payload['totals'] === []) {
            $payload['totals'] = new stdClass;
        }

        foreach ($payload['data'] as $index => $row) {
            if ($row['cells'] === []) {
                $payload['data'][$index]['cells'] = new stdClass;
            }
        }

        return $payload;
    }

    public function toResponse($request): JsonResponse
    {
        return response()->json(
            data: $this->jsonSerialize(),
            status: 200,
            headers: [
                'Cache-Control' => 'private, no-store',
            ],
            options: JSON_HEX_TAG,
        );
    }

    /**
     * Validate and normalize a single pre-built row array using the exact GridResponse contract.
     *
     * @param  array<string, mixed>  $rawRow
     * @return array{id: string, cells: array<string, array<string, mixed>>, meta: array<string, mixed>, actions: list<array<string, mixed>>}
     */
    public static function normalizeRow(array $rawRow, int $index = 0): array
    {
        return self::validateAndNormalizeRowArray($rawRow, $index);
    }

    /**
     * @param  array<string, mixed>  $rawRow
     * @return array{id: string, cells: array<string, array<string, mixed>>, meta: array<string, mixed>, actions: list<array<string, mixed>>}
     */
    private static function validateAndNormalizeRowArray(array $rawRow, int $index): array
    {
        if (! isset($rawRow['id']) || ! is_string($rawRow['id']) || trim($rawRow['id']) === '') {
            throw new InvalidArgumentException("Grid row at index [{$index}] must have a non-empty string [id].");
        }

        if (! isset($rawRow['cells']) || ! is_array($rawRow['cells'])) {
            throw new InvalidArgumentException("Grid row at index [{$index}] must have an array [cells].");
        }

        $normalizedCells = self::validateAndNormalizeCellsMap($rawRow['cells'], "data.{$index}.cells");

        $rawMeta = $rawRow['meta'] ?? [];
        if (! is_array($rawMeta)) {
            throw new InvalidArgumentException("Grid row at index [{$index}] has non-array [meta].");
        }

        $mmtUrl = $rawMeta['mmt_url'] ?? null;
        $mmtRef = $rawMeta['mmt_ref'] ?? null;
        $smartPanelUrl = $rawMeta['smart_panel_url'] ?? null;
        $selectable = (bool) ($rawMeta['selectable'] ?? false);

        if ($mmtUrl !== null && ! is_string($mmtUrl)) {
            throw new InvalidArgumentException("Grid row [{$index}] meta.mmt_url must be a string or null.");
        }
        if ($mmtRef !== null && ! is_string($mmtRef)) {
            throw new InvalidArgumentException("Grid row [{$index}] meta.mmt_ref must be a string or null.");
        }
        if ($smartPanelUrl !== null && ! is_string($smartPanelUrl)) {
            throw new InvalidArgumentException("Grid row [{$index}] meta.smart_panel_url must be a string or null.");
        }

        $extraMeta = array_diff_key($rawMeta, array_flip(self::RESERVED_ROW_META_KEYS));
        $normalizedExtraMeta = self::validateAndNormalizeUrlsRecursively($extraMeta, "data.{$index}.meta");

        $rawActions = $rawRow['actions'] ?? [];
        if (! is_array($rawActions)) {
            throw new InvalidArgumentException("Grid row at index [{$index}] has non-array [actions].");
        }

        return [
            'id' => $rawRow['id'],
            'cells' => $normalizedCells,
            'meta' => array_merge($normalizedExtraMeta, [
                'mmt_url' => GridUrl::assertNullableSafe($mmtUrl, "data.{$index}.meta.mmt_url"),
                'mmt_ref' => $mmtRef,
                'smart_panel_url' => GridUrl::assertNullableSafe($smartPanelUrl, "data.{$index}.meta.smart_panel_url"),
                'selectable' => $selectable,
            ]),
            'actions' => self::normalizeActions($rawActions),
        ];
    }

    /**
     * @param  array<mixed>  $actions
     * @return list<array<string, mixed>>
     */
    private static function normalizeActions(array $actions): array
    {
        $normalized = [];

        foreach ($actions as $index => $action) {
            if ($action instanceof GridAction) {
                $normalized[] = $action->toArray();

                continue;
            }

            if (! is_array($action)) {
                throw new InvalidArgumentException("Grid action at index [{$index}] must be a GridAction or array.");
            }

            foreach (['key', 'label', 'url'] as $requiredStringField) {
                if (! isset($action[$requiredStringField]) || ! is_string($action[$requiredStringField])) {
                    throw new InvalidArgumentException("Grid action at index [{$index}] must have a string [{$requiredStringField}].");
                }
            }

            foreach (['method', 'tone', 'confirm_title', 'confirm_message', 'icon', 'target', 'tooltip'] as $optionalStringField) {
                if (array_key_exists($optionalStringField, $action) && $action[$optionalStringField] !== null && ! is_string($action[$optionalStringField])) {
                    throw new InvalidArgumentException("Grid action at index [{$index}] field [{$optionalStringField}] must be a string or null.");
                }
            }

            $key = $action['key'];
            $label = $action['label'];
            $url = $action['url'];
            $method = $action['method'] ?? 'GET';
            $primary = (bool) ($action['primary'] ?? false);
            $tone = $action['tone'] ?? 'default';
            $confirm = (bool) ($action['confirm'] ?? false);
            $confirmTitle = $action['confirm_title'] ?? null;
            $confirmMessage = $action['confirm_message'] ?? null;
            $icon = $action['icon'] ?? null;
            $disabled = (bool) ($action['disabled'] ?? false);
            $target = $action['target'] ?? null;
            $tooltip = $action['tooltip'] ?? null;

            $normalized[] = GridAction::make(
                key: $key,
                label: $label,
                url: $url,
                method: $method,
                primary: $primary,
                tone: $tone,
                confirm: $confirm,
                confirmMessage: $confirmMessage,
                icon: $icon,
                disabled: $disabled,
                target: $target,
                confirmTitle: $confirmTitle,
                tooltip: $tooltip,
            )->toArray();
        }

        return $normalized;
    }

    /**
     * Validate and normalize every cell map entry, recursively asserting safe URLs
     * on any `href`, `url`, `*_href`, or `*_url` fields (including nested structures).
     *
     * @param  array<string, mixed>  $cells
     * @return array<string, array<string, mixed>>
     */
    private static function validateAndNormalizeCellsMap(array $cells, string $context): array
    {
        $normalized = [];

        foreach ($cells as $colKey => $cell) {
            if (! is_string($colKey) || ! is_array($cell)) {
                throw new InvalidArgumentException("Grid cell [{$context}.{$colKey}] must be a keyed array.");
            }

            $normalized[$colKey] = self::validateAndNormalizeUrlsRecursively($cell, "{$context}.{$colKey}");
        }

        return $normalized;
    }

    /**
     * Recursively validate and trim any URL-like field (`url`, `href`, `*_url`, `*_href`)
     * within nested arrays so hand-crafted cell/meta payloads cannot smuggle unsafe URLs.
     *
     * @param  array<mixed>  $data
     * @return array<mixed>
     */
    private static function validateAndNormalizeUrlsRecursively(array $data, string $context): array
    {
        $normalized = [];

        foreach ($data as $key => $value) {
            $path = "{$context}.{$key}";

            if (is_string($key) && self::isUrlFieldName($key)) {
                if ($value === null) {
                    $normalized[$key] = null;

                    continue;
                }

                if (! is_string($value)) {
                    throw new InvalidArgumentException("Grid URL field [{$path}] must be a string or null.");
                }

                $normalized[$key] = GridUrl::assertSafe($value, $path);

                continue;
            }

            if (is_array($value)) {
                $normalized[$key] = self::validateAndNormalizeUrlsRecursively($value, $path);

                continue;
            }

            $normalized[$key] = $value;
        }

        return $normalized;
    }

    private static function isUrlFieldName(string $key): bool
    {
        $lower = strtolower($key);

        return $lower === 'url'
            || $lower === 'href'
            || str_ends_with($lower, '_url')
            || str_ends_with($lower, '_href');
    }
}
