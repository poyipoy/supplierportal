<?php

namespace App\Support\Grid;

use Illuminate\Support\Collection;

/**
 * Immutable result produced by GridQueryApplier::apply().
 */
final readonly class GridPageResult
{
    /**
     * @param  Collection<int, mixed>  $rows
     * @param  list<array{col: string, dir: 'asc'|'desc'}>  $appliedSort
     * @param  array<string, GridFilterCriterion>  $appliedFilters
     */
    public function __construct(
        public Collection $rows,
        public int $total,
        public GridRequest $request,
        public array $appliedSort = [],
        public array $appliedFilters = [],
    ) {}

    /**
     * @return array{page: int, per_page: int, total: int, last_page: int, from: int|null, to: int|null}
     */
    public function pagination(): array
    {
        $total = max(0, $this->total);
        $perPage = $this->request->perPage;
        $lastPage = max(1, (int) ceil($total / $perPage));
        $count = $this->rows->count();

        if ($total === 0 || $count === 0) {
            $from = null;
            $to = null;
        } else {
            $from = $this->request->startRow + 1;
            $to = $this->request->startRow + $count;
        }

        return [
            'page' => $this->request->page,
            'per_page' => $perPage,
            'total' => $total,
            'last_page' => $lastPage,
            'from' => $from,
            'to' => $to,
        ];
    }

    /**
     * InfiniteRowModel metadata when request mode === 'infinite'; null in paginated mode.
     *
     * @return array{start_row: int, end_row: int, last_row: int}|null
     */
    public function infinite(): ?array
    {
        if (! $this->request->isInfinite()) {
            return null;
        }

        return [
            'start_row' => $this->request->startRow,
            'end_row' => $this->request->endRow,
            'last_row' => max(0, $this->total),
        ];
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    public function activeFiltersArray(): array
    {
        $active = [];
        foreach ($this->appliedFilters as $key => $criterion) {
            $active[$key] = $criterion->toArray();
        }

        return $active;
    }
}
