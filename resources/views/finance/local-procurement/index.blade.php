@extends('layouts.app')
@section('title', __('local_procurement.register.title'))
@section('page-title', __('local_procurement.register.title'))

@section('content')
<div class="tw:grid tw:gap-4">
    <x-ui.page-header
        :title="__('local_procurement.register.title')"
        :description="__('local_procurement.register.help')"
        :eyebrow="__('local_procurement.register.eyebrow')"
    >
        <x-slot:actions>
            <x-ui.button type="button" variant="outline" size="sm" data-ui-modal-open="#uploadPoDocumentModal">
                <x-ui.icon name="file-up" size="sm" />
                <span>{{ __('local_procurement.actions.upload_po') }}</span>
            </x-ui.button>
            <x-ui.button type="button" variant="outline" size="sm" data-ui-modal-open="#uploadGrBulkModal">
                <x-ui.icon name="file-up" size="sm" />
                <span>{{ __('local_procurement.gr_documents.action') }}</span>
            </x-ui.button>
            <x-ui.button type="button" variant="outline" size="sm" data-ui-modal-open="#localPoImportModal">
                <x-ui.icon name="file-spreadsheet" size="sm" />
                <span>{{ __('local_procurement.import.po') }}</span>
            </x-ui.button>
            <x-ui.button type="button" variant="outline" size="sm" data-ui-modal-open="#localGrImportModal">
                <x-ui.icon name="package-check" size="sm" />
                <span>{{ __('local_procurement.import.gr') }}</span>
            </x-ui.button>
            <x-ui.button :href="route($routePrefix.'.create')" size="sm" variant="primary">
                <x-ui.icon name="plus" size="sm" />
                <span>{{ __('local_procurement.actions.new_po') }}</span>
            </x-ui.button>
        </x-slot:actions>
    </x-ui.page-header>

    @php
        $localPoAdvancedCount = collect([
            request()->filled('supplier_id'),
            request()->filled('date_from') || request()->filled('date_to'),
        ])->filter()->count();
        $localPoHasFilters = request()->filled('q') || request()->filled('status') || $localPoAdvancedCount > 0;
    @endphp

    <x-ui.filter-bar
        id="localPoFilterForm"
        mode="live"
        :sticky="true"
        :aria-label="__('local_procurement.register.filters')"
        advanced-id="localPoMoreFilters"
        :advanced-count="$localPoAdvancedCount"
        :advanced-open="$localPoAdvancedCount > 0"
        :has-active-filters="$localPoHasFilters"
        :reset-label="__('common.actions.reset')"
    >
        <x-slot:search>
            <label for="local-po-search" class="tw:sr-only">{{ __('local_invoice.actions.search') }}</label>
            <x-ui.icon name="search" size="sm" class="ui-filter-bar__search-icon" aria-hidden="true" />
            <input
                type="search"
                name="q"
                id="local-po-search"
                value="{{ request('q') }}"
                placeholder="{{ __('local_procurement.filters.po_search') }}"
                class="ui-input ui-input--sm ui-filter-bar__search-input"
                maxlength="100"
                autocomplete="off"
            >
        </x-slot:search>

        <x-slot:filters>
            <label for="po-status" class="tw:sr-only">{{ __('local_procurement.labels.po_status') }}</label>
            <select id="po-status" name="status" class="ui-select ui-select--sm tw:w-full tw:min-w-0 tw:sm:w-40">
                <option value="">{{ __('local_invoice.labels.all_statuses') }}</option>
                @foreach(['OPEN', 'CLOSED', 'CANCELLED'] as $status)
                    <option value="{{ $status }}" @selected(request('status') === $status)>{{ \App\Support\StatusHelper::localFinanceLabel($status) }}</option>
                @endforeach
            </select>
        </x-slot:filters>

        <x-slot:advanced>
            <div>
                <label for="po-supplier" class="tw:block tw:text-ui-xs tw:font-semibold tw:text-on-surface tw:mb-1.5">{{ __('local_invoice.labels.supplier') }}</label>
                <select id="po-supplier" name="supplier_id" class="ui-select ui-select--sm tw:w-full">
                    <option value="">{{ __('local_invoice.labels.all_suppliers') }}</option>
                    @foreach($suppliers as $supplier)
                        <option value="{{ $supplier->hash }}" @selected((string) request('supplier_id') === (string) $supplier->hash)>
                            {{ $supplier->supplier?->company_name ?: $supplier->name }}
                        </option>
                    @endforeach
                </select>
            </div>

            <div>
                <label class="tw:block tw:text-ui-xs tw:font-semibold tw:text-on-surface tw:mb-1.5">{{ __('local_invoice.labels.date') }}</label>
                <x-ui.date-range-picker
                    id="local-po-date-range"
                    start-name="date_from"
                    end-name="date_to"
                    :start-label="__('local_invoice.labels.from_date')"
                    :end-label="__('local_invoice.labels.to_date')"
                    :start-value="request('date_from')"
                    :end-value="request('date_to')"
                    :compact="true"
                />
            </div>
        </x-slot:advanced>

        <x-slot:chips>
            <x-ui.filter-chips id="localPoFilterChips" />
        </x-slot:chips>
    </x-ui.filter-bar>

    {{-- Resizable Multi Main Table Workspace (AG Grid Master + Satellite Preview) --}}
    <x-ui.mmt-workspace
        id="localPoMmtWorkspace"
        satellite-id="local-po-mmt-satellite"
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
            :id="$gridId ?? 'localPoGrid'"
            variant="index"
            mode="paginated"
            :title="__('local_procurement.list.local')"
            :description="__('local_procurement.register.po_count', ['count' => $purchaseOrders->total()])"
            :aria-label="__('local_procurement.list.local')"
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
            :empty-title="__('local_procurement.list.local')"
            :empty-description="__('local_procurement.empty.po_filtered')"
            filter-bar-selector="#localPoFilterForm"
            filter-chips-selector="#localPoFilterChips"
            mmt-workspace-selector="#localPoMmtWorkspace"
        />
    </x-ui.mmt-workspace>
</div>

@include('finance.local-procurement._import_po_modal')
@include('finance.local-procurement._import_gr_modal')
@include('finance.local-procurement._upload_po_modal')
@include('finance.local-procurement._upload_gr_modal')
@endsection

@push('scripts')
<script>
(() => {
    const bootLocalPoFilterBar = () => {
        if (typeof window.AdasiFilterBar?.bindLive !== 'function') return;

        window.AdasiFilterBar.bindLive('#localPoFilterForm', {
            fields: [
                { key: 'q', label: @json(__('local_invoice.actions.search')), selector: '#local-po-search', type: 'search' },
                { key: 'status', label: @json(__('local_procurement.labels.po_status')), selector: '#po-status', type: 'select' },
                { key: 'supplier_id', label: @json(__('local_invoice.labels.supplier')), selector: '#po-supplier', type: 'select' },
                {
                    key: 'date_range',
                    label: @json(__('local_invoice.labels.date')),
                    type: 'date-range',
                    picker: '#local-po-date-range',
                    start: '#date_from',
                    end: '#date_to',
                },
            ],
        });
    };

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', bootLocalPoFilterBar, { once: true });
    } else {
        bootLocalPoFilterBar();
    }
})();
</script>
@endpush
