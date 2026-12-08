{{-- Purchasing DRP Paid (Read-Only) — AG Grid table content partial (rendered standalone for AdasiServerTabs AJAX, @included in paid.blade.php for SSR) --}}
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
    id="purchasingDrpPaidGrid"
    :title="__('finance.drp.paid_monitor')"
    :description="trans_choice('finance.closure.batch_count', $batches->total())"
    variant="index"
    mode="paginated"
    :selectable="false"
    table-key="purchasing.drp.paid"
    :data-url="route('purchasing.drp.paid.grid-data')"
    filter-bar-selector="#drpPaidFilterForm"
    filter-chips-selector="#purchasingDrpPaidFilterChips"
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
/>
