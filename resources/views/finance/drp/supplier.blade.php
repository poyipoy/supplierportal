@extends('layouts.app')
@section('title', __('finance.closure.supplier_title', ['audience' => 'Finance AP']))
@section('page-title', __('finance.drp.supplier_heading'))

@section('content')
<div class="tw:grid tw:gap-6">
    <x-ui.page-header
        :title="__('finance.drp.supplier_title')"
        :description="__('finance.drp_surface.supplier_help')"
        :eyebrow="__('finance.labels.finance_ap')"
    >
        <x-slot:actions>
            <x-ui.button :href="route('finance.dashboard')" variant="outline" size="sm">
                <x-ui.icon name="arrow-left" size="sm" />
                <span>{{ __('common.labels_review.dashboard') }}</span>
            </x-ui.button>
            <x-ui.button :href="route('finance.drp.ga')" variant="outline" size="sm">
                <x-ui.icon name="credit-card" size="sm" />
                <span>{{ __('finance.drp.open_ga') }}</span>
            </x-ui.button>
        </x-slot:actions>
    </x-ui.page-header>

    {{-- Section 1: Eligible Supplier Invoices for New DRP Batch --}}
    <div class="tw:grid tw:gap-3">
        @php
            $drpSupplierBaseUrl = route('finance.drp.supplier');
            $drpSupplierResetUrl = $candidateSort || $candidateDirection
                ? $drpSupplierBaseUrl.'?'.http_build_query(array_filter(['sort' => $candidateSort, 'direction' => $candidateDirection]))
                : $drpSupplierBaseUrl;
            $drpSupplierRemoveUrl = static function (array $dropKeys) use ($drpSupplierBaseUrl): string {
                $query = request()->query();
                foreach ($dropKeys as $key) {
                    unset($query[$key]);
                }

                return $query === [] ? $drpSupplierBaseUrl : $drpSupplierBaseUrl.'?'.http_build_query($query);
            };

            $drpSupplierAdvancedCount = collect([
                request()->filled('due_date_from') || request()->filled('due_date_to'),
                request()->filled('verification_date_from') || request()->filled('verification_date_to'),
            ])->filter()->count();

            $drpSupplierChips = [];
            if ($supplierFilter) {
                $drpSupplierChips[] = [
                    'key' => 'supplier_id',
                    'label' => __('finance.drp_surface.supplier_filter'),
                    'value' => $supplierFilter->supplier?->company_name ?: $supplierFilter->name,
                    'removeUrl' => $drpSupplierRemoveUrl(['supplier_id']),
                ];
            }
            if (request()->filled('due_date_from') || request()->filled('due_date_to')) {
                $dueRangeVal = request()->filled('due_date_from') && request()->filled('due_date_to')
                    ? request('due_date_from').' - '.request('due_date_to')
                    : (string) (request('due_date_from') ?: request('due_date_to'));
                $drpSupplierChips[] = [
                    'key' => 'due_date_range',
                    'label' => __('local_invoice.filters.due_range'),
                    'value' => $dueRangeVal,
                    'removeUrl' => $drpSupplierRemoveUrl(['due_date_from', 'due_date_to']),
                ];
            }
            if (request()->filled('verification_date_from') || request()->filled('verification_date_to')) {
                $verRangeVal = request()->filled('verification_date_from') && request()->filled('verification_date_to')
                    ? request('verification_date_from').' - '.request('verification_date_to')
                    : (string) (request('verification_date_from') ?: request('verification_date_to'));
                $drpSupplierChips[] = [
                    'key' => 'verification_date_range',
                    'label' => __('local_invoice.labels.date'),
                    'value' => $verRangeVal,
                    'removeUrl' => $drpSupplierRemoveUrl(['verification_date_from', 'verification_date_to']),
                ];
            }
        @endphp

        <x-ui.filter-bar
            id="drpSupplierCandidateFilterForm"
            :action="$drpSupplierBaseUrl"
            variant="embedded"
            advanced-id="drpSupplierMoreFilters"
            :advanced-count="$drpSupplierAdvancedCount"
            :advanced-open="$drpSupplierAdvancedCount > 0"
            :has-active-filters="count($drpSupplierChips) > 0"
            :reset-url="$drpSupplierBaseUrl"
            :reset-label="__('finance.candidates.reset')"
            :submit-label="__('common.labels_review.filter')"
        >
            <x-slot:filters>
                <label for="candidate_supplier" class="tw:sr-only">{{ __('finance.drp_surface.supplier_filter') }}</label>
                <select id="candidate_supplier" name="supplier_id" class="ui-select ui-select--sm tw:w-full tw:min-w-0 tw:sm:w-56">
                    <option value="">{{ __('finance.drp_surface.local_suppliers') }}</option>
                    @foreach(($suppliers ?? []) as $supplier)
                        <option value="{{ $supplier->hash }}" @selected($supplierFilter?->id === $supplier->id)>{{ $supplier->supplier?->company_name ?: $supplier->name }}</option>
                    @endforeach
                </select>
            </x-slot:filters>

            <x-slot:advanced>
                <div>
                    <label class="tw:block tw:text-ui-xs tw:font-semibold tw:text-on-surface tw:mb-1.5">{{ __('local_invoice.filters.due_range') }}</label>
                    <x-ui.date-range-picker id="candidate-due-range" start-name="due_date_from" end-name="due_date_to" :start-label="__('finance.candidates.due_from')" :end-label="__('finance.candidates.due_to')" :start-value="request('due_date_from')" :end-value="request('due_date_to')" :compact="true" />
                </div>
                <div>
                    <label class="tw:block tw:text-ui-xs tw:font-semibold tw:text-on-surface tw:mb-1.5">{{ __('local_invoice.labels.date') }}</label>
                    <x-ui.date-range-picker id="candidate-verification-range" start-name="verification_date_from" end-name="verification_date_to" :start-label="__('finance.candidates.verification_from')" :end-label="__('finance.candidates.verification_to')" :start-value="request('verification_date_from')" :end-value="request('verification_date_to')" :compact="true" />
                </div>
            </x-slot:advanced>

            <x-slot:chips>
                <x-ui.filter-chips id="drpSupplierCandidateChips" :items="$drpSupplierChips" :clear-url="$drpSupplierResetUrl" />
            </x-slot:chips>
        </x-ui.filter-bar>

        <p id="drpCandidatesSortStatus" class="tw:sr-only" role="status" aria-live="polite" aria-atomic="true">
            {{ __('common.table.sorted_status', [
                'column' => $candidateSort === 'verification_date'
                    ? __('finance.candidates.verification_date')
                    : __('local_invoice.labels.due_date'),
                'direction' => $candidateDirection === 'desc'
                    ? __('common.table.direction_desc')
                    : __('common.table.direction_asc'),
                'count' => method_exists($eligibleInvoices, 'total') ? $eligibleInvoices->total() : $eligibleInvoices->count(),
            ]) }}
        </p>

        <x-ui.ag-grid
            id="drpSupplierCandidateGrid"
            :title="__('finance.drp.create_supplier')"
            :description="__('common.final_review.ready_invoice_help')"
            variant="index"
            mode="paginated"
            :selectable="true"
            table-key="finance.drp.supplier_candidates"
            :data-url="route('finance.drp.supplier.candidates.grid-data')"
            filter-bar-selector="#drpSupplierCandidateFilterForm"
            filter-chips-selector="#drpSupplierCandidateChips"
            data-bulk-form-selector="#drpSupplierCreateForm"
            data-bulk-input-name="invoice_ids[]"
            :columns="$candidateGridColumns"
            :initial-rows="$candidateGridInitialRows"
            :initial-pagination="$candidateGridInitialPagination"
            :initial-totals="$candidateGridInitialTotals"
            :initial-sort="$candidateGridInitialSort"
            :page-size="$candidateGridPageSize"
            :views-endpoint="$candidateTableViewPayload['views_endpoint']"
            :initial-view="$candidateTableViewPayload['initial_view']"
            :saved-views="$candidateTableViewPayload['saved_views']"
            :can-share-team-views="$candidateTableViewPayload['can_share_team_views']"
            :empty-description="__('finance.drp.empty_supplier_candidates')"
        >
            <x-slot:bulkActions>
                <form id="drpSupplierCreateForm" method="POST" action="{{ route('finance.drp.supplier.create') }}" class="tw:flex tw:flex-wrap tw:items-center tw:gap-2">
                    @csrf
                    <input
                        type="text"
                        name="notes"
                        maxlength="1000"
                        class="ui-input ui-input--sm tw:w-56"
                        aria-label="{{ __('common.final_review.batch_notes') }}"
                        placeholder="{{ __('common.final_review.batch_notes') }}"
                    >
                    <x-ui.button type="submit" variant="primary" size="sm" data-adasi-bulk-submit disabled>
                        <x-ui.icon name="plus" size="sm" />
                        <span>{{ __('finance.drp.create_draft') }}</span>
                    </x-ui.button>
                </form>
            </x-slot:bulkActions>
        </x-ui.ag-grid>
    </div>

    {{-- Section 2: Supplier DRP Batches --}}
    <x-ui.ag-grid
        id="drpSupplierBatchGrid"
        :title="__('finance.drp.supplier_list')"
        :description="__('finance.drp_surface.supplier_history')"
        variant="index"
        mode="paginated"
        :selectable="true"
        table-key="finance.drp.supplier_batches"
        :data-url="route('finance.drp.supplier.batches.grid-data')"
        :columns="$batchGridColumns"
        :initial-rows="$batchGridInitialRows"
        :initial-pagination="$batchGridInitialPagination"
        :initial-totals="$batchGridInitialTotals"
        :page-size="$batchGridPageSize"
        :views-endpoint="$batchTableViewPayload['views_endpoint']"
        :initial-view="$batchTableViewPayload['initial_view']"
        :saved-views="$batchTableViewPayload['saved_views']"
        :can-share-team-views="$batchTableViewPayload['can_share_team_views']"
        :empty-description="__('finance.drp.empty_supplier')"
    >
        <x-slot:bulkActions>
            <x-ui.button
                type="button"
                variant="primary"
                size="sm"
                id="btnExportTransfer"
                disabled
                data-adasi-bulk-transfer-btn
                data-transfer-url="{{ route('finance.drp.export-transfer') }}"
                :title="__('finance.drp_surface.choose_batch')"
            >
                <x-ui.icon name="download" size="sm" />
                <span>{{ __('exports.actions.transfer') }}</span>
            </x-ui.button>
        </x-slot:bulkActions>
    </x-ui.ag-grid>
</div>
@endsection

@push('scripts')
<script>
(() => {
    const bootDrpSupplier = () => {
        window.AdasiFilterBar?.bindLive?.('#drpSupplierCandidateFilterForm', {
            debounceMs: 250,
            fields: [
                { key: 'supplier_id', label: @json(__('finance.drp_surface.supplier_filter')), selector: '#candidate_supplier', type: 'select' },
                { key: 'due_date_range', label: @json(__('local_invoice.filters.due_range')), startSelector: 'input[name="due_date_from"]', endSelector: 'input[name="due_date_to"]', type: 'date-range', advanced: true },
                { key: 'verification_date_range', label: @json(__('local_invoice.labels.date')), startSelector: 'input[name="verification_date_from"]', endSelector: 'input[name="verification_date_to"]', type: 'date-range', advanced: true },
            ],
        });
    };

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', bootDrpSupplier, { once: true });
    } else {
        bootDrpSupplier();
    }
})();
</script>
@endpush
