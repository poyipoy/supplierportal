{{-- Finance DRP Paid — AG Grid table content partial (rendered standalone for AdasiServerTabs AJAX, @included in paid.blade.php for SSR) --}}
@php
    $paidInitialExtraParams = array_filter([
        'tab' => $tab ?? 'unpaid',
        'type' => $type ?? null,
        'q' => $q ?? null,
        'date_from' => $dateFrom ?? null,
        'date_to' => $dateTo ?? null,
        'overpayment_status' => $overpaymentStatus ?? null,
    ], static fn ($value) => $value !== null && $value !== '');
@endphp
<x-ui.ag-grid
    id="drpPaidGrid"
    :title="__('finance.drp.paid_monitor')"
    :description="trans_choice('finance.closure.batch_export_count', $batches->total())"
    variant="index"
    mode="paginated"
    :selectable="true"
    table-key="finance.drp.paid"
    :data-url="route('finance.drp.paid.grid-data')"
    filter-bar-selector="#drpPaidFilterForm"
    filter-chips-selector="#drpPaidFilterChips"
    :columns="$paidGridColumns"
    :initial-rows="$paidGridInitialRows"
    :initial-pagination="$paidGridInitialPagination"
    :initial-totals="$paidGridInitialTotals"
    :initial-extra-params="$paidInitialExtraParams"
    :page-size="$paidGridPageSize"
    :views-endpoint="$paidTableViewPayload['views_endpoint']"
    :initial-view="$paidTableViewPayload['initial_view']"
    :saved-views="$paidTableViewPayload['saved_views']"
    :can-share-team-views="$paidTableViewPayload['can_share_team_views']"
    :empty-description="__('finance.drp.empty_filtered')"
>
    <x-slot:bulkActions>
        <x-ui.button
            type="button"
            variant="primary"
            size="sm"
            id="btnExportTransferPaid"
            disabled
            data-adasi-bulk-transfer-btn
            data-transfer-url="{{ route('finance.drp.export-transfer') }}"
            :title="__('finance.drp_surface.choose_supplier_batch')"
        >
            <x-ui.icon name="download" size="sm" />
            <span>{{ __('exports.actions.transfer') }}</span>
        </x-ui.button>
    </x-slot:bulkActions>
</x-ui.ag-grid>
