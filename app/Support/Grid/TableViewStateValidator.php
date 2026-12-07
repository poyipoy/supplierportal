<?php

namespace App\Support\Grid;

use App\Models\UserTableView;
use Illuminate\Validation\ValidationException;
use JsonException;

/**
 * Strict allowlist validator and canonicalizer for `user_table_views.state` JSON payloads.
 *
 * Rejects any unknown state keys, non-allowlisted columns, out-of-range widths/ratios,
 * excessive pinned/sort/filter counts, malformed UTF-8/null bytes, or oversized JSON (> 16 KiB).
 */
final class TableViewStateValidator
{
    /** @var list<string> */
    public const ALLOWED_STATE_KEYS = [
        'columns_order',
        'columns_visible',
        'columns_widths',
        'pinned_left',
        'page_length',
        'sort',
        'qbe_filters',
        'mmt_split_ratio',
        'mmt_orientation',
    ];

    /**
     * @param  array<string, mixed>  $rawState
     * @return array<string, mixed>
     */
    public static function validateAndNormalize(array $rawState, string $tableKey): array
    {
        $definition = TableViewRegistry::definition($tableKey);
        if ($definition === null) {
            throw ValidationException::withMessages([
                'table_key' => __('table.views.invalid_table'),
            ]);
        }

        // Fail fast on oversized raw payloads BEFORE looping over keys/entries.
        try {
            $rawEncoded = json_encode($rawState, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw ValidationException::withMessages(['state' => __('table.views.invalid_state')]);
        }

        if (strlen($rawEncoded) > UserTableView::MAX_STATE_BYTES * 2) {
            throw ValidationException::withMessages([
                'state' => __('table.views.state_too_large'),
            ]);
        }

        $errors = [];

        foreach (array_keys($rawState) as $key) {
            if (! is_string($key) || ! in_array($key, self::ALLOWED_STATE_KEYS, true)) {
                $errors['state'][] = __('table.views.unknown_state_key', ['key' => (string) $key]);
            }
        }

        $allowedColumns = $definition['columns'];
        $requiredColumns = $definition['required_columns'];
        $lockedRight = $definition['locked_right'];
        $sortableColumns = $definition['sortable_columns'];
        $filterableColumns = $definition['filterable_columns'];
        $filterSpecs = $definition['filter_specs'];

        $normalized = [];

        if (array_key_exists('columns_order', $rawState)) {
            $order = self::validateColumnList($rawState['columns_order'], $allowedColumns, 'state.columns_order', $errors);
            if ($order !== null) {
                $normalized['columns_order'] = $order;
            }
        }

        if (array_key_exists('columns_visible', $rawState)) {
            $visible = self::validateColumnList($rawState['columns_visible'], $allowedColumns, 'state.columns_visible', $errors);
            if ($visible !== null) {
                foreach ($requiredColumns as $requiredCol) {
                    if (! in_array($requiredCol, $visible, true)) {
                        $errors['state.columns_visible'][] = __('table.views.required_column_hidden', ['column' => $requiredCol]);
                    }
                }
                if ($visible === []) {
                    $errors['state.columns_visible'][] = __('table.views.invalid_state');
                }
                $normalized['columns_visible'] = $visible;
            }
        }

        if (array_key_exists('columns_widths', $rawState)) {
            $widths = $rawState['columns_widths'];
            if (! is_array($widths)) {
                $errors['state.columns_widths'][] = __('table.views.invalid_state');
            } else {
                $cleanWidths = [];
                foreach ($widths as $col => $width) {
                    if (! is_string($col) || ! in_array($col, $allowedColumns, true)) {
                        $errors['state.columns_widths'][] = __('table.views.unknown_column', ['column' => (string) $col]);

                        continue;
                    }
                    if (! is_int($width) && ! (is_float($width) && floor($width) === $width)) {
                        $errors['state.columns_widths'][] = __('table.views.invalid_width', ['column' => $col]);

                        continue;
                    }
                    $intWidth = (int) $width;
                    if ($intWidth < UserTableView::MIN_COLUMN_WIDTH || $intWidth > UserTableView::MAX_COLUMN_WIDTH) {
                        $errors['state.columns_widths'][] = __('table.views.invalid_width', ['column' => $col]);

                        continue;
                    }
                    $cleanWidths[$col] = $intWidth;
                }
                $normalized['columns_widths'] = $cleanWidths;
            }
        }

        if (array_key_exists('pinned_left', $rawState)) {
            $pinned = self::validateColumnList($rawState['pinned_left'], $allowedColumns, 'state.pinned_left', $errors);
            if ($pinned !== null) {
                if (count($pinned) > UserTableView::MAX_PINNED_LEFT) {
                    $errors['state.pinned_left'][] = __('table.views.pin_limit', ['limit' => UserTableView::MAX_PINNED_LEFT]);
                }
                foreach ($pinned as $col) {
                    if (in_array($col, $lockedRight, true)) {
                        $errors['state.pinned_left'][] = __('table.views.invalid_pinned_column', ['column' => $col]);
                    }
                }
                $normalized['pinned_left'] = $pinned;
            }
        }

        if (array_key_exists('page_length', $rawState)) {
            $pageLength = $rawState['page_length'];
            if (! is_int($pageLength) || ! in_array($pageLength, GridRequest::ALLOWED_PAGE_SIZES, true)) {
                $errors['state.page_length'][] = __('table.views.invalid_page_length');
            } else {
                $normalized['page_length'] = $pageLength;
            }
        }

        if (array_key_exists('sort', $rawState)) {
            $sort = $rawState['sort'];
            if (! is_array($sort) || ! array_is_list($sort) || count($sort) > GridRequest::MAX_SORT_COLUMNS) {
                $errors['state.sort'][] = __('table.views.invalid_sort');
            } else {
                $cleanSort = [];
                $seenCols = [];
                foreach ($sort as $entry) {
                    if (! is_array($entry)) {
                        $errors['state.sort'][] = __('table.views.invalid_sort');

                        continue;
                    }
                    $extraKeys = array_diff(array_keys($entry), ['col', 'dir']);
                    if ($extraKeys !== [] || ! isset($entry['col'], $entry['dir']) || ! is_string($entry['col']) || ! is_string($entry['dir'])) {
                        $errors['state.sort'][] = __('table.views.invalid_sort');

                        continue;
                    }
                    if (! in_array($entry['col'], $sortableColumns, true) || ! in_array($entry['dir'], ['asc', 'desc'], true)) {
                        $errors['state.sort'][] = __('table.views.invalid_sort');

                        continue;
                    }
                    if (isset($seenCols[$entry['col']])) {
                        $errors['state.sort'][] = __('table.views.invalid_sort');

                        continue;
                    }
                    $seenCols[$entry['col']] = true;
                    $cleanSort[] = [
                        'col' => $entry['col'],
                        'dir' => $entry['dir'],
                    ];
                }
                $normalized['sort'] = $cleanSort;
            }
        }

        if (array_key_exists('qbe_filters', $rawState)) {
            $filters = $rawState['qbe_filters'];
            if (! is_array($filters) || count($filters) > GridRequest::MAX_FILTERS) {
                $errors['state.qbe_filters'][] = __('table.views.invalid_filters');
            } else {
                $cleanFilters = [];
                foreach ($filters as $col => $criterion) {
                    if (! is_string($col) || ! in_array($col, $filterableColumns, true) || ! is_array($criterion)) {
                        $errors['state.qbe_filters'][] = __('table.views.invalid_filters');

                        continue;
                    }
                    $spec = $filterSpecs[$col] ?? ['type' => GridColumn::TYPE_TEXT];
                    $validatedCriterion = self::sanitizeCriterionForSpec($criterion, $spec);
                    if ($validatedCriterion === null) {
                        $errors['state.qbe_filters'][] = __('table.views.invalid_filters');
                    } else {
                        $cleanFilters[$col] = $validatedCriterion;
                    }
                }
                $normalized['qbe_filters'] = $cleanFilters;
            }
        }

        if (array_key_exists('mmt_split_ratio', $rawState)) {
            $ratio = $rawState['mmt_split_ratio'];
            if (! is_int($ratio) && ! (is_float($ratio) && floor($ratio) === $ratio)) {
                $errors['state.mmt_split_ratio'][] = __('table.views.invalid_split_ratio');
            } else {
                $intRatio = (int) $ratio;
                if ($intRatio < UserTableView::MIN_MMT_SPLIT_RATIO || $intRatio > UserTableView::MAX_MMT_SPLIT_RATIO) {
                    $errors['state.mmt_split_ratio'][] = __('table.views.invalid_split_ratio');
                } else {
                    $normalized['mmt_split_ratio'] = $intRatio;
                }
            }
        }

        if (array_key_exists('mmt_orientation', $rawState)) {
            $orientation = $rawState['mmt_orientation'];
            if (! is_string($orientation) || ! in_array($orientation, UserTableView::MMT_ORIENTATIONS, true)) {
                $errors['state.mmt_orientation'][] = __('table.views.invalid_orientation');
            } else {
                $normalized['mmt_orientation'] = $orientation;
            }
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        try {
            $encoded = json_encode($normalized, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw ValidationException::withMessages(['state' => __('table.views.invalid_state')]);
        }

        if (strlen($encoded) > UserTableView::MAX_STATE_BYTES) {
            throw ValidationException::withMessages([
                'state' => __('table.views.state_too_large'),
            ]);
        }

        return $normalized;
    }

    /**
     * @param  list<string>  $allowedColumns
     * @param  array<string, list<string>>  $errors
     * @return list<string>|null
     */
    private static function validateColumnList(mixed $value, array $allowedColumns, string $field, array &$errors): ?array
    {
        if (! is_array($value) || ! array_is_list($value)) {
            $errors[$field][] = __('table.views.invalid_state');

            return null;
        }

        $result = [];
        $seen = [];
        foreach ($value as $col) {
            if (! is_string($col) || ! in_array($col, $allowedColumns, true)) {
                $errors[$field][] = __('table.views.unknown_column', ['column' => is_scalar($col) ? (string) $col : '']);

                continue;
            }
            if (isset($seen[$col])) {
                $errors[$field][] = __('table.views.invalid_state');

                continue;
            }
            $seen[$col] = true;
            $result[] = $col;
        }

        return $result;
    }

    /**
     * Validate and canonicalize a single QBE criterion against its column type specification.
     * Shared by write validation (`validateAndNormalize`) and defensive read sanitization (`sanitizeStateForRead`).
     *
     * @param  array<string, mixed>  $criterion
     * @param  array{type: string, allowed_values?: list<string>}  $spec
     * @return array<string, mixed>|null
     */
    public static function sanitizeCriterionForSpec(array $criterion, array $spec): ?array
    {
        $allowedCriterionKeys = ['op', 'val', 'val_to', 'values'];
        if (array_diff(array_keys($criterion), $allowedCriterionKeys) !== []) {
            return null;
        }

        $type = $spec['type'] ?? GridColumn::TYPE_TEXT;
        $allowedOps = GridColumn::defaultAllowedOps($type);

        $op = $criterion['op'] ?? null;
        if (! is_string($op) || ! in_array($op, $allowedOps, true)) {
            return null;
        }

        if ($op === GridFilterCriterion::OP_EMPTY || $op === GridFilterCriterion::OP_NOT_EMPTY) {
            return ['op' => $op];
        }

        if ($op === GridFilterCriterion::OP_IN) {
            $rawValues = $criterion['values'] ?? null;
            if (! is_array($rawValues) || ! array_is_list($rawValues) || $rawValues === [] || count($rawValues) > GridFilterCriterion::MAX_IN_VALUES) {
                return null;
            }
            $cleanValues = [];
            foreach ($rawValues as $item) {
                $typed = self::validateTypedValue($item, $spec);
                if ($typed === null) {
                    return null;
                }
                $cleanValues[] = $typed;
            }

            return ['op' => $op, 'values' => array_values(array_unique($cleanValues))];
        }

        if ($op === GridFilterCriterion::OP_BETWEEN) {
            $hasVal = array_key_exists('val', $criterion) && $criterion['val'] !== null && $criterion['val'] !== '';
            $hasValTo = array_key_exists('val_to', $criterion) && $criterion['val_to'] !== null && $criterion['val_to'] !== '';
            if (! $hasVal && ! $hasValTo) {
                return null;
            }

            $val = $hasVal ? self::validateTypedValue($criterion['val'], $spec) : null;
            $valTo = $hasValTo ? self::validateTypedValue($criterion['val_to'], $spec) : null;
            if (($hasVal && $val === null) || ($hasValTo && $valTo === null)) {
                return null;
            }

            return [
                'op' => $op,
                'val' => $val,
                'val_to' => $valTo,
            ];
        }

        $val = self::validateTypedValue($criterion['val'] ?? null, $spec);
        if ($val === null) {
            return null;
        }

        return [
            'op' => $op,
            'val' => $val,
        ];
    }

    /**
     * @param  array{type: string, allowed_values?: list<string>}  $spec
     */
    private static function validateTypedValue(mixed $raw, array $spec): ?string
    {
        $scalar = self::sanitizeScalarFilterValue($raw);
        if ($scalar === null) {
            return null;
        }

        $type = $spec['type'] ?? GridColumn::TYPE_TEXT;

        return match ($type) {
            GridColumn::TYPE_NUMBER => GridCriterionNormalizer::parseStrictDecimal($scalar),
            GridColumn::TYPE_DATE => GridCriterionNormalizer::parseStrictDate($scalar),
            GridColumn::TYPE_DATETIME => GridCriterionNormalizer::parseDateTimeInput($scalar)['normalized'] ?? null,
            GridColumn::TYPE_ENUM => in_array($scalar, $spec['allowed_values'] ?? [], true) ? $scalar : null,
            GridColumn::TYPE_BOOLEAN => ($bool = GridCriterionNormalizer::parseStrictBoolean($scalar)) === null
                ? null
                : ($bool ? 'true' : 'false'),
            default => $scalar,
        };
    }

    private static function sanitizeScalarFilterValue(mixed $raw): ?string
    {
        if (is_int($raw) || is_float($raw)) {
            if (is_float($raw) && (! is_finite($raw))) {
                return null;
            }
            $raw = (string) $raw;
        } elseif (is_bool($raw)) {
            $raw = $raw ? 'true' : 'false';
        } elseif (! is_string($raw)) {
            return null;
        }

        if (! mb_check_encoding($raw, 'UTF-8') || str_contains($raw, "\0")) {
            return null;
        }

        $trimmed = trim($raw);
        if ($trimmed === '' || mb_strlen($trimmed, 'UTF-8') > GridRequest::MAX_FILTER_VALUE_LENGTH) {
            return null;
        }

        return $trimmed;
    }
}
