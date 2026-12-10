<?php

namespace App\Support\Grid;

use InvalidArgumentException;

/**
 * Bounded, allowlist-validated SSR row builder for `<x-ui.ag-grid mode="local">`.
 *
 * Callers should query `->limit($cap + 1)` so truncation is detected without an extra COUNT.
 * Every emitted row uses the zero-HTML `GridResponse::row()` + `GridCells::*` shape and rejects
 * sensitive or unmapped column keys.
 */
final class LocalGridRows
{
    public const DEFAULT_CAP = 500;

    public const MAX_CAP = 2000;

    /**
     * @param  iterable<mixed>  $models
     * @param  callable(mixed, int): array<string, mixed>  $rowMapper
     * @return array{
     *     rows: list<array{id: string, cells: array<string, array<string, mixed>>, meta: array<string, mixed>, actions: list<array<string, mixed>>}>,
     *     total: int,
     *     truncated: bool
     * }
     */
    public static function make(
        GridColumnMap $map,
        iterable $models,
        callable $rowMapper,
        int $cap = self::DEFAULT_CAP,
    ): array {
        if ($cap < 1 || $cap > self::MAX_CAP) {
            throw new InvalidArgumentException(
                sprintf('LocalGridRows cap must be between 1 and %d; got %d.', self::MAX_CAP, $cap)
            );
        }

        foreach ($map->keys() as $columnKey) {
            if (GridColumn::isSensitiveIdentifier($columnKey)) {
                throw new InvalidArgumentException("Local grid column [{$columnKey}] references a restricted sensitive column.");
            }
        }

        $rows = [];
        $count = 0;
        $truncated = false;

        foreach ($models as $model) {
            if ($count >= $cap) {
                $truncated = true;
                break;
            }

            $rawRow = $rowMapper($model, $count);
            if (! is_array($rawRow)) {
                throw new InvalidArgumentException("Local grid row mapper at index [{$count}] must return an array.");
            }

            $normalized = GridResponse::normalizeRow($rawRow, $count);

            foreach (array_keys($normalized['cells']) as $cellKey) {
                if (GridColumn::isSensitiveIdentifier($cellKey)) {
                    throw new InvalidArgumentException("Local grid cell [{$cellKey}] references a restricted sensitive column.");
                }
                if (! $map->has($cellKey)) {
                    throw new InvalidArgumentException("Local grid cell [{$cellKey}] is not registered in GridColumnMap.");
                }
            }

            $rows[] = $normalized;
            $count++;
        }

        return [
            'rows' => $rows,
            'total' => $count,
            'truncated' => $truncated,
        ];
    }
}
