{{-- Purchasing DRP Paid (read-only): swapped by server tabs. Command bar (Find, QBE, References) and AG Grid only; no write commands, selection, or bulk actions. --}}
<x-ui.ag-grid
    id="purchasingDrpPaidGrid"
    :title="__('finance.drp.paid_monitor')"
    variant="index"
    :selectable="false"
    table-key="purchasing.drp.paid"
    drill-action="detail"
    :data-url="route('purchasing.drp.paid.grid-data')"
    :columns="$paidGridColumns"
    :initial-rows="$paidGridInitialRows"
    :initial-pagination="$paidGridInitialPagination"
    :initial-totals="$paidGridInitialTotals"
    :initial-search="(string) ($q ?? '')"
    :initial-filters="$initialFilters ?? []"
    :scope-chips="$scopeChips ?? []"
    :page-size="$paidGridPageSize"
    :views-endpoint="$paidTableViewPayload['views_endpoint']"
    :initial-view="$paidTableViewPayload['initial_view']"
    :saved-views="$paidTableViewPayload['saved_views']"
    :can-share-team-views="$paidTableViewPayload['can_share_team_views']"
    :empty-description="__('finance.drp.empty_filtered')"
    command-bar
    searchable
    search-name="q"
    :search-placeholder="__('finance.drp.filter_placeholder')"
    :search-label="__('finance.drp_surface.paid_search_label')"
>
    <x-slot:references>
        <x-ui.grid-command-item icon="layout-dashboard" :href="\App\Support\PurchasingNavigation::listUrl('purchasing.dashboard')">
            {{ __('common.labels_review.dashboard') }}
        </x-ui.grid-command-item>
        <x-ui.grid-command-item icon="wallet" :href="\App\Support\PurchasingNavigation::listUrl('purchasing.drp.supplier')">
            {{ __('navigation.drp_supplier') }}
        </x-ui.grid-command-item>
        <x-ui.grid-command-item icon="credit-card" :href="\App\Support\PurchasingNavigation::listUrl('purchasing.drp.ga')">
            {{ __('navigation.drp_ga') }}
        </x-ui.grid-command-item>
    </x-slot:references>
    <x-slot:scope>
        <input type="hidden" id="purchasing-drp-paid-tab" name="tab" value="{{ $tab ?? 'unpaid' }}" data-filter-bar-preserve="true">
    </x-slot:scope>
    <x-slot:help>{{ __('finance.drp_surface.paid_monitor_help') }}</x-slot:help>
</x-ui.ag-grid>
