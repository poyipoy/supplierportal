{{--
    Contact-person change history, shared by the supplier Company Profile and the Purchasing detail page.
    @param \Illuminate\Support\Collection<\App\Models\SupplierChangeRequest> $requests
--}}
<x-ui.card :title="__('supplier_contact.common.history_title')" padding="none">
    @if($requests->isEmpty())
        <p class="tw:m-0 tw:px-4 tw:py-6 tw:text-ui-sm tw:text-on-surface-variant">{{ __('supplier_contact.profile.history_empty') }}</p>
    @else
        @php
            $contactHistoryLocal = \App\Support\Grid\ProcurementDetailLocalGrids::supplierContactHistory($requests, $regionalFormatter);
        @endphp
        <x-ui.ag-grid
            id="supplierContactHistoryGrid"
            variant="detail"
            mode="local"
            :columns="$contactHistoryLocal['columns']"
            :initial-rows="$contactHistoryLocal['rows']"
            :local-total="$contactHistoryLocal['total']"
            :local-truncated="$contactHistoryLocal['truncated']"
            :aria-label="__('supplier_contact.common.history_title')"
        />
    @endif
</x-ui.card>
