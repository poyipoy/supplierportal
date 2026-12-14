<?php

namespace App\Http\Requests\Export\Filters;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

final class RequisitionExportFilters
{
    public static function validated(Request $request): array
    {
        $data = $request->all();
        if (is_array($data['search'] ?? null)) {
            $data['search'] = $data['search']['value'] ?? null;
        }

        $rawPeriod = $data['period_id'] ?? null;
        if (is_string($rawPeriod) && str_contains($rawPeriod, ',')) {
            $data['period_id'] = explode(',', $rawPeriod);
        }

        $isPeriodArray = is_array($data['period_id'] ?? null);
        if ($isPeriodArray) {
            $data['period_id'] = array_values(array_filter(
                $data['period_id'],
                static fn (mixed $v): bool => $v !== null && trim((string) $v) !== ''
            ));
        }

        $rules = [
            'period_id' => $isPeriodArray ? ['nullable', 'array', 'max:50'] : ['nullable', 'integer', 'exists:periods,id'],
            'status' => ['nullable', Rule::in(['draft', 'submitted', 'rejected', 'bidding', 'completed', 'cancelled'])],
            'search' => ['nullable', 'string', 'max:255'],
        ];
        if ($isPeriodArray) {
            $rules['period_id.*'] = ['integer', 'exists:periods,id'];
        }

        $filters = validator($data, $rules)->validate();
        if (isset($filters['period_id'])) {
            if (is_array($filters['period_id'])) {
                $ids = array_values(array_unique(array_map('intval', $filters['period_id'])));
                if ($ids === []) {
                    unset($filters['period_id']);
                } else {
                    $filters['period_id'] = $ids;
                }
            } else {
                $filters['period_id'] = (int) $filters['period_id'];
            }
        }

        return $filters;
    }

    public static function apply(Builder $query, array $filters): void
    {
        if (! empty($filters['period_id'])) {
            $col = $query->qualifyColumn('period_id');
            if (is_array($filters['period_id'])) {
                $query->whereIn($col, array_map('intval', $filters['period_id']));
            } else {
                $query->where($col, (int) $filters['period_id']);
            }
        }
        if (! empty($filters['status'])) {
            $query->where($query->qualifyColumn('status'), $filters['status']);
        }
        if ($search = trim((string) ($filters['search'] ?? ''))) {
            $prNumberColumn = $query->qualifyColumn('pr_number');
            $createdAtColumn = $query->qualifyColumn('created_at');
            $query->where(fn ($q) => $q->where($prNumberColumn, 'like', '%'.$search.'%')
                ->orWhereHas('period', fn ($q) => $q->where('name', 'like', '%'.$search.'%'))
                ->orWhereHas('creator', fn ($q) => $q->where('name', 'like', '%'.$search.'%'))
                ->orWhereHas('items', fn ($q) => $q->where('material_name', 'like', '%'.$search.'%'))
                ->orWhere($createdAtColumn, 'like', '%'.$search.'%'));
        }
    }

    public static function schema(): array
    {
        return [
            ['name' => 'period_id', 'type' => 'period'],
            ['name' => 'status', 'type' => 'select', 'domain' => 'pr', 'options' => ['draft', 'submitted', 'rejected', 'bidding', 'completed', 'cancelled']],
            [
                'name' => 'search',
                'type' => 'text',
                'placeholder' => 'exports.advanced.filters.placeholders.pr_search',
                'hint' => 'exports.advanced.filters.hints.pr_search',
            ],
        ];
    }
}
