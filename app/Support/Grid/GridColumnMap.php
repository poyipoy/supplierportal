<?php

namespace App\Support\Grid;

use InvalidArgumentException;

/**
 * Default-deny allowlist registry of GridColumn definitions for a grid endpoint.
 */
final readonly class GridColumnMap
{
    /** @var array<string, GridColumn> */
    private array $columns;

    /**
     * @param  iterable<GridColumn>  $columns
     */
    public function __construct(iterable $columns)
    {
        $indexed = [];
        $seenLower = [];

        foreach ($columns as $column) {
            if (! $column instanceof GridColumn) {
                throw new InvalidArgumentException('GridColumnMap only accepts GridColumn instances.');
            }

            $lowerKey = strtolower($column->key);
            if (isset($seenLower[$lowerKey])) {
                throw new InvalidArgumentException("Duplicate grid column key [{$column->key}].");
            }

            $seenLower[$lowerKey] = true;
            $indexed[$column->key] = $column;
        }

        $this->columns = $indexed;
    }

    /**
     * @param  iterable<GridColumn>  $columns
     */
    public static function make(iterable $columns): self
    {
        return new self($columns);
    }

    public function get(string $key): ?GridColumn
    {
        return $this->columns[$key] ?? null;
    }

    public function has(string $key): bool
    {
        return isset($this->columns[$key]);
    }

    public function sortable(string $key): ?GridColumn
    {
        $column = $this->columns[$key] ?? null;

        return $column !== null && $column->sortable ? $column : null;
    }

    public function filterable(string $key): ?GridColumn
    {
        $column = $this->columns[$key] ?? null;

        return $column !== null && $column->filterable ? $column : null;
    }

    /**
     * @return list<GridColumn>
     */
    public function searchableColumns(): array
    {
        $searchable = [];
        foreach ($this->columns as $column) {
            if ($column->searchable) {
                $searchable[] = $column;
            }
        }

        return $searchable;
    }

    /**
     * @return list<string>
     */
    public function keys(): array
    {
        return array_keys($this->columns);
    }

    /**
     * @return array<string, GridColumn>
     */
    public function all(): array
    {
        return $this->columns;
    }
}
