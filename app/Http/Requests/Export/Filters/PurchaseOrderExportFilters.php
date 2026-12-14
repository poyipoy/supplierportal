<?php

namespace App\Http\Requests\Export\Filters;

use App\Models\PurchaseOrder;
use App\Models\User;
use App\Support\BusinessTime;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

final class PurchaseOrderExportFilters
{
    public static function validated(Request $request, bool $supplier = false, bool $index = false): array
    {
        $data = $request->all();
        if ($index && is_array($data['search'] ?? null)) {
            $data['search'] = $data['search']['value'] ?? null;
        }
        $dateRule = $index || $request->input('options') !== null ? 'date_format:Y-m-d' : 'date';
        $rawSupplier = $data['supplier_id'] ?? null;
        if (! $supplier && is_string($rawSupplier) && str_contains($rawSupplier, ',')) {
            $data['supplier_id'] = explode(',', $rawSupplier);
        }

        $isSupplierArray = ! $supplier && is_array($data['supplier_id'] ?? null);
        if ($isSupplierArray) {
            $data['supplier_id'] = array_values(array_filter(
                $data['supplier_id'],
                static fn (mixed $v): bool => is_string($v) && trim($v) !== ''
            ));
        }

        $rules = [
            'supplier_id' => $supplier
                ? ['exclude']
                : ($isSupplierArray ? ['nullable', 'array', 'max:50'] : ['nullable', 'string', 'max:255']),
            'start_date' => ['nullable', $dateRule],
            'end_date' => ['nullable', $dateRule],
            'po_number' => ['nullable', 'string', 'max:100'],
            'status' => ['nullable', Rule::in($supplier ? ['draft', 'active', 'waiting_qc', 'claim_needed', 'overdue', 'completed', 'cancelled'] : ['active', 'waiting_qc', 'claim_needed', 'overdue', 'completed', 'cancelled'])],
            'search' => ['nullable', 'string', 'max:255'],
            'date_range' => ['sometimes', 'array:mode,days'],
            'date_range.mode' => ['required_with:date_range', Rule::in(['relative', 'absolute'])],
            'date_range.days' => ['required_if:date_range.mode,relative', 'integer', 'min:1', 'max:3650'],
        ];
        if ($isSupplierArray) {
            $rules['supplier_id.*'] = ['string', 'max:255'];
        }

        $filters = validator($data, $rules)->validate();
        if (($filters['date_range']['mode'] ?? null) === 'relative') {
            $filters['end_date'] = BusinessTime::today()->toDateString();
            $filters['start_date'] = BusinessTime::today()->subDays($filters['date_range']['days'] - 1)->toDateString();
        }
        unset($filters['date_range']);
        if (! empty($filters['start_date']) && ! empty($filters['end_date']) && $filters['end_date'] < $filters['start_date']) {
            throw ValidationException::withMessages(['end_date' => __($supplier ? 'supplier.copy.end_date_cannot_be_before_start_date' : 'purchasing.copy.end_date_cannot_be_before_start_date')]);
        }
        if (! $supplier && ! empty($filters['supplier_id'])) {
            $entries = is_array($filters['supplier_id']) ? $filters['supplier_id'] : [$filters['supplier_id']];
            $resolvedIds = [];
            foreach ($entries as $entry) {
                $id = trim((string) $entry);
                abort_unless($id !== '' && ! ctype_digit($id), 404);
                $owner = (new User)->resolveRouteBinding($id);
                abort_unless($owner instanceof User && $owner->role === 'supplier', 404);
                $resolvedIds[(int) $owner->id] = (int) $owner->id;
            }
            if ($isSupplierArray) {
                if ($resolvedIds === []) {
                    unset($filters['supplier_id']);
                } else {
                    $filters['supplier_id'] = array_values($resolvedIds);
                }
            } else {
                $filters['supplier_id'] = array_values($resolvedIds)[0];
            }
        }

        return $filters;
    }

    public static function apply(Builder $query, array $filters): void
    {
        if (! empty($filters['supplier_id'])) {
            $col = $query->qualifyColumn('supplier_id');
            if (is_array($filters['supplier_id'])) {
                $query->whereIn($col, array_map('intval', $filters['supplier_id']));
            } else {
                $query->where($col, (int) $filters['supplier_id']);
            }
        }
        if (! empty($filters['po_number'])) {
            $query->where($query->qualifyColumn('po_number'), 'like', '%'.trim((string) $filters['po_number']).'%');
        }
        if (($filters['status'] ?? null) === 'overdue') {
            // Gate 2 PUR-08: the single SQL twin of PurchaseOrder::is_overdue.
            PurchaseOrder::whereOverdue($query);
        } elseif (! empty($filters['status'])) {
            $query->where($query->qualifyColumn('status'), $filters['status']);
        }
        if (! empty($filters['start_date'])) {
            $query->where($query->qualifyColumn('created_at'), '>=', BusinessTime::toStorage(BusinessTime::parseDate($filters['start_date'])));
        }
        if (! empty($filters['end_date'])) {
            $query->where($query->qualifyColumn('created_at'), '<', BusinessTime::toStorage(BusinessTime::parseDate($filters['end_date'])->addDay()));
        }
        if ($search = trim((string) ($filters['search'] ?? ''))) {
            $poNumberCol = $query->qualifyColumn('po_number');
            $notesCol = $query->qualifyColumn('notes');
            $statusCol = $query->qualifyColumn('status');
            $etaCol = $query->qualifyColumn('estimated_arrival');
            $query->where(fn ($q) => $q->where($poNumberCol, 'like', '%'.$search.'%')
                ->orWhereHas('supplier', fn ($q) => $q->where('name', 'like', '%'.$search.'%'))
                ->orWhereHas('quotations.purchaseRequisition.period', fn ($q) => $q->where('name', 'like', '%'.$search.'%'))
                ->orWhereHas('quotations.purchaseRequisition', fn ($q) => $q->where('pr_number', 'like', '%'.$search.'%'))
                ->orWhere($notesCol, 'like', '%'.$search.'%')->orWhere($statusCol, 'like', '%'.$search.'%')->orWhere($etaCol, 'like', '%'.$search.'%'));
        }
    }

    public static function schema(bool $supplier): array
    {
        $searchKey = $supplier ? 'po_search_supplier' : 'po_search_purchasing';
        $fields = [
            ['name' => 'start_date', 'type' => 'date'],
            ['name' => 'end_date', 'type' => 'date'],
            [
                'name' => 'search',
                'type' => 'text',
                'placeholder' => 'exports.advanced.filters.placeholders.'.$searchKey,
                'hint' => 'exports.advanced.filters.hints.'.$searchKey,
            ],
            ['name' => 'status', 'type' => 'select', 'options' => $supplier ? ['draft', 'active', 'waiting_qc', 'claim_needed', 'overdue', 'completed', 'cancelled'] : ['active', 'waiting_qc', 'claim_needed', 'overdue', 'completed', 'cancelled']],
        ];
        if (! $supplier) {
            $fields[] = ['name' => 'supplier_id', 'type' => 'supplier'];
        }

        return $fields;
    }
}
