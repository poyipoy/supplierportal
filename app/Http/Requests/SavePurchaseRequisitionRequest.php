<?php

namespace App\Http\Requests;

use App\Models\PrItem;
use App\Models\PurchaseRequisition;
use App\Support\Materials\UnitCatalog;
use App\Support\Procurement\LogisticsTerms;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class SavePurchaseRequisitionRequest extends FormRequest
{
    protected function prepareForValidation(): void
    {
        $items = $this->input('items');
        if (! is_array($items)) {
            return;
        }

        foreach ($items as $index => $item) {
            if (! is_array($item) || ! array_key_exists('unit', $item) || ! is_string($item['unit'])) {
                continue;
            }
            $normalized = strtolower(trim($item['unit']));
            $items[$index]['unit'] = $normalized === '' ? null : $normalized;
        }

        $this->merge(['items' => $items]);
    }

    public function authorize(): bool
    {
        return $this->user() && in_array($this->user()->role, ['purchasing', 'admin'], true);
    }

    public function rules(): array
    {
        $prId = $this->route('requisition') ?? $this->route('id');
        if ($prId instanceof PurchaseRequisition) {
            $prId = $prId->id;
        }

        $activeSupplier = Rule::exists('users', 'id')
            ->where(function ($query) use ($prId) {
                $query->where('role', 'supplier')
                    ->where('is_active', true)
                    ->where(function ($subQuery) use ($prId) {
                        $subQuery->whereExists(function ($q) {
                            $q->select(DB::raw(1))
                                ->from('supplier_scopes')
                                ->whereColumn('supplier_scopes.supplier_id', 'users.id')
                                ->where('supplier_scopes.scope', 'import');
                        });

                        if ($prId) {
                            $subQuery->orWhereExists(function ($q) use ($prId) {
                                $q->select(DB::raw(1))
                                    ->from('purchase_requisition_suppliers')
                                    ->whereColumn('purchase_requisition_suppliers.supplier_id', 'users.id')
                                    ->where('purchase_requisition_suppliers.pr_id', $prId);
                            });
                        }
                    });
            });
        $activeMaterial = Rule::exists('material_masters', 'id')->where('is_active', true);

        return [
            'period_id' => ['required', 'integer', 'exists:periods,id'],
            'action' => ['required', Rule::in(['draft', 'submitted'])],
            'save_mode' => ['nullable', 'string', Rule::in(['stay', 'exit'])],
            'notes' => ['nullable', 'string', 'max:5000'],
            // Optional on a draft, required on submit (decision 12).
            'port_of_discharge' => ['nullable', 'required_if:action,submitted', 'string', Rule::in(LogisticsTerms::ports())],
            'incoterm' => ['nullable', 'required_if:action,submitted', 'string', Rule::in(LogisticsTerms::incoterms())],
            'supplier_selection_present' => ['nullable', 'boolean'],
            'supplier_id' => ['nullable', 'integer', $activeSupplier],
            'supplier_ids' => ['nullable', 'array', 'max:50'],
            'supplier_ids.*' => ['nullable', 'integer', 'distinct', $activeSupplier],
            'items' => ['required', 'array', 'min:1', 'max:100'],
            'items.*.id' => ['nullable', 'integer'],
            'items.*.material_master_id' => ['required', 'integer', $activeMaterial],
            'items.*.material_name' => ['nullable', 'string', 'max:255'],
            'items.*.quantity' => ['required', 'integer', 'min:1'],
            'items.*.unit' => ['nullable', 'string', 'max:10', Rule::in(UnitCatalog::codes())],
            'items.*.shape' => ['nullable', Rule::in(PrItem::SHAPES)],
            'items.*.thickness' => ['nullable', 'numeric', 'gt:0'],
            'items.*.d_inner' => ['nullable', 'numeric', 'gt:0'],
            'items.*.d_outer' => ['nullable', 'numeric', 'gt:0'],
            'items.*.width' => ['nullable', 'numeric', 'gt:0'],
            'items.*.length' => ['nullable', 'numeric', 'gt:0'],
            'items.*.manual_hs_code' => ['nullable', 'string', 'max:20'],
            'items.*.hs_code' => ['nullable', 'string', 'max:20'],
            'items.*.hs_code_manual_override' => ['nullable', 'boolean'],
            'items.*.weight_needed' => ['nullable', 'numeric'],
            'items.*.weight_manual_override' => ['nullable', 'boolean'],
            'items.*.remark' => ['nullable', 'string', 'max:2000'],
        ];
    }

    public function messages(): array
    {
        return [
            'items.required' => __('purchasing.validation.material_required'),
            'items.*.material_master_id.required' => __('purchasing.validation.select_master'),
            'items.*.material_master_id.exists' => __('purchasing.validation.material_unavailable'),
            'items.*.quantity.min' => __('purchasing.validation.quantity_minimum'),
            'items.*.unit.in' => __('materials.copy.invalid_unit'),
            'supplier_id.exists' => __('purchasing.validation.supplier_active'),
            'supplier_ids.*.exists' => __('purchasing.validation.supplier_active'),
            'port_of_discharge.required_if' => __('procurement.logistics.port_required_on_submit'),
            'port_of_discharge.in' => __('procurement.logistics.port_invalid'),
            'incoterm.required_if' => __('procurement.logistics.incoterm_required_on_submit'),
            'incoterm.in' => __('procurement.logistics.incoterm_invalid'),
        ];
    }
}
