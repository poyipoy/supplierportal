@extends('layouts.app')
@section('title', __('finance.closure.supplier_title', ['audience' => 'Finance AP']))
@section('page-title', __('finance.drp.supplier_heading'))

@section('content')
<div class="tw:grid tw:grid-cols-[minmax(0,1fr)] tw:gap-6 tw:min-w-0">
    <x-ui.grid-page-title :title="__('finance.drp.supplier_title')" />

    {{-- Section 1: Eligible Supplier Invoices for New DRP Batch --}}
    <div class="tw:grid tw:min-w-0 tw:gap-3">
        @php
            // Old filter-bar deep links keep working: date ranges become QBE criteria, the supplier hashid a scope chip.
            $candidateRange = static function (?string $from, ?string $to): ?array {
                return match (true) {
                    $from !== null && $to !== null => ['op' => 'between', 'val' => $from, 'val_to' => $to],
                    $from !== null => ['op' => 'gte', 'val' => $from],
                    $to !== null => ['op' => 'lte', 'val' => $to],
                    default => null,
                };
            };
            $candidateInitialFilters = array_filter([
                'due_date' => $candidateRange($candidateFilters['due_date_from'] ?? null, $candidateFilters['due_date_to'] ?? null),
                'verification_date' => $candidateRange($candidateFilters['verification_date_from'] ?? null, $candidateFilters['verification_date_to'] ?? null),
            ]);
            $candidateScopeChips = $supplierFilter ? [[
                'name' => 'supplier_id',
                'value' => (string) $supplierFilter->hash,
                'label' => __('finance.drp_surface.supplier_filter'),
                'valueLabel' => (string) ($supplierFilter->supplier?->company_name ?: $supplierFilter->name),
            ]] : [];
        @endphp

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
            variant="index"
            mode="records"
            :selectable="true"
            table-key="finance.drp.supplier_candidates"
            drill-action="detail"
            :data-url="route('finance.drp.supplier.candidates.grid-data')"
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
            :initial-filters="$candidateInitialFilters"
            :scope-chips="$candidateScopeChips"
            command-bar
        >
            <x-slot:references>
                <x-ui.grid-command-item icon="layout-dashboard" :href="route('finance.dashboard')">
                    {{ __('common.labels_review.dashboard') }}
                </x-ui.grid-command-item>
                <x-ui.grid-command-item icon="credit-card" :href="route('finance.drp.ga')">
                    {{ __('navigation.drp_ga') }}
                </x-ui.grid-command-item>
                <x-ui.grid-command-item icon="badge-check" :href="route('finance.drp.paid.index')">
                    {{ __('navigation.drp_paid') }}
                </x-ui.grid-command-item>
            </x-slot:references>
            <x-slot:help>{{ __('finance.drp_surface.supplier_help') }} {{ __('common.final_review.ready_invoice_help') }}</x-slot:help>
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
        variant="index"
        mode="records"
        :selectable="true"
        table-key="finance.drp.supplier_batches"
        drill-action="detail"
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
        command-bar
    >
        <x-slot:help>{{ __('finance.drp_surface.supplier_history') }}</x-slot:help>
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
