@extends('layouts.app')
@section('title', __('local_procurement.closure.po_title'))
@section('page-title', __('local_procurement.closure.po_title'))

@section('content')
<div class="tw:grid tw:grid-cols-[minmax(0,1fr)] tw:gap-4 tw:min-w-0">
    <x-ui.page-header
        :title="__('local_procurement.list.title')"
        :description="__('local_procurement.review.po_help')"
        :eyebrow="__('local_procurement.review.local')"
    >
        <x-slot:actions>
            <x-ui.button :href="route('local-supplier.dashboard')" variant="outline" size="sm">
                <x-ui.icon name="arrow-left" size="sm" />
                <span>{{ __('common.labels_review.dashboard') }}</span>
            </x-ui.button>
            <x-ui.button :href="route('local-supplier.invoices.create')" :disabled="(bool) ($supplierAuditInvoiceBlock ?? null)" :title="($supplierAuditInvoiceBlock ?? null) ? __('supplier_audit.invoice_block.short') : null" variant="primary" size="sm">
                <x-ui.icon name="plus" size="sm" />
                <span>{{ __('local_invoice.actions.submit') }}</span>
            </x-ui.button>
        </x-slot:actions>
    </x-ui.page-header>

    @php
        $supplierPoHasFilters = request()->filled('q')
            || request()->filled('status')
            || request()->filled('date_from')
            || request()->filled('date_to');
    @endphp

    <x-ui.filter-bar
        id="supplierPoFilterForm"
        mode="live"
        :sticky="true"
        :aria-label="__('common.accessibility.po_filters')"
        :has-active-filters="$supplierPoHasFilters"
        :reset-label="__('common.actions.reset')"
    >
        <x-slot:search>
            <label for="supplier-po-search" class="tw:sr-only">{{ __('local_invoice.actions.search') }}</label>
            <x-ui.icon name="search" size="sm" class="ui-filter-bar__search-icon" aria-hidden="true" />
            <input
                type="search"
                name="q"
                id="supplier-po-search"
                value="{{ request('q') }}"
                placeholder="{{ __('local_procurement.filters.po_search') }}"
                class="ui-input ui-input--sm ui-filter-bar__search-input"
                maxlength="100"
                autocomplete="off"
            >
        </x-slot:search>

        <x-slot:filters>
            <label for="supplier-po-status" class="tw:sr-only">{{ __('local_invoice.labels.status') }}</label>
            <select
                name="status"
                id="supplier-po-status"
                class="ui-select ui-select--sm tw:w-full tw:min-w-0 tw:sm:w-44"
            >
                <option value="">{{ __('local_invoice.labels.all_statuses') }}</option>
                <option value="OPEN" @selected(request('status') === 'OPEN')>{{ __('status.finance.open') }}</option>
                <option value="CLOSED" @selected(request('status') === 'CLOSED')>{{ __('status.claim.closed') }}</option>
                <option value="CANCELLED" @selected(request('status') === 'CANCELLED')>{{ __('local_invoice.labels.cancelled') }}</option>
            </select>

            <div class="tw:w-full tw:min-w-0 tw:sm:w-64">
                <x-ui.date-range-picker
                    id="supplier-po-date-range"
                    start-name="date_from"
                    end-name="date_to"
                    start-id="supplier_po_date_from"
                    end-id="supplier_po_date_to"
                    :start-label="__('local_invoice.labels.from_date')"
                    :end-label="__('local_invoice.labels.to_date')"
                    :start-value="request('date_from')"
                    :end-value="request('date_to')"
                    :compact="true"
                />
            </div>
        </x-slot:filters>

        <x-slot:chips>
            <x-ui.filter-chips id="supplierPoFilterChips" />
        </x-slot:chips>
    </x-ui.filter-bar>

    {{-- Resizable Multi Main Table Workspace (AG Grid Master + Satellite Preview) --}}
    <p id="supplier-local-po-mmt-hint" class="tw:sr-only">{{ __('local_procurement.mmt.row_hint') }}</p>
    <x-ui.mmt-workspace
        id="supplierLocalPoMmtWorkspace"
        satellite-id="supplier-local-po-mmt-satellite"
        :master-label="__('local_procurement.mmt.master_label')"
        :satellite-title="__('local_procurement.mmt.satellite_title')"
        :satellite-empty-title="__('local_procurement.mmt.satellite_empty_title')"
        :satellite-empty="__('local_procurement.mmt.satellite_empty')"
        :master-frameless="true"
        :resizable="true"
        :initial-split-ratio="(int) ($tableViewPayload['initial_view']['state']['mmt_split_ratio'] ?? 55)"
        :initial-orientation="(string) ($tableViewPayload['initial_view']['state']['mmt_orientation'] ?? 'vertical')"
    >
        <x-ui.ag-grid
            :id="$gridId ?? 'supplierLocalPoGrid'"
            variant="index"
            mode="paginated"
            :title="__('local_procurement.review.registered')"
            :description="__('local_procurement.review.po_count', ['count' => $purchaseOrders->total()])"
            :aria-label="__('local_procurement.review.registered')"
            aria-describedby="supplier-local-po-mmt-hint"
            :table-key="$gridTableKey"
            :data-url="$gridDataUrl"
            :views-endpoint="$tableViewPayload['views_endpoint'] ?? null"
            :initial-view="$tableViewPayload['initial_view'] ?? null"
            :saved-views="$tableViewPayload['saved_views'] ?? []"
            :can-share-team-views="$tableViewPayload['can_share_team_views'] ?? false"
            :columns="$gridColumns"
            :initial-rows="$gridInitialRows"
            :initial-pagination="$gridInitialPagination"
            :initial-totals="$gridInitialTotals"
            :page-size="$gridPageSize"
            :empty-title="__('local_procurement.review.registered')"
            :empty-description="$supplierPoHasFilters ? __('local_procurement.empty.po_filtered') : __('local_procurement.empty.po')"
            filter-bar-selector="#supplierPoFilterForm"
            filter-chips-selector="#supplierPoFilterChips"
            mmt-workspace-selector="#supplierLocalPoMmtWorkspace"
        />
    </x-ui.mmt-workspace>
</div>
@endsection

@push('scripts')
<script>
(() => {
    const bootSupplierLocalPoFilterBar = () => {
        if (typeof window.AdasiFilterBar?.bindLive !== 'function') return;

        window.AdasiFilterBar.bindLive('#supplierPoFilterForm', {
            fields: [
                { key: 'q', label: @json(__('local_invoice.actions.search')), selector: '#supplier-po-search', type: 'search' },
                { key: 'status', label: @json(__('local_invoice.labels.status')), selector: '#supplier-po-status', type: 'select' },
                {
                    key: 'date_range',
                    label: @json(__('local_invoice.labels.date')),
                    type: 'date-range',
                    picker: '#supplier-po-date-range',
                    start: '#supplier_po_date_from',
                    end: '#supplier_po_date_to',
                },
            ],
        });
    };

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', bootSupplierLocalPoFilterBar, { once: true });
    } else {
        bootSupplierLocalPoFilterBar();
    }
})();
</script>
@endpush
