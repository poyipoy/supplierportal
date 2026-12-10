{{-- Swapped by server tabs: command bar, AG Grid queue table, and empty state. --}}
@php
    $activeTab = ($tab ?? 'pending') === 'history' ? 'history' : 'pending';
    $isHistory = $activeTab === 'history';
    $gaaInitialFilters = filled($filters['type'] ?? null)
        ? ['claim_type' => ['op' => 'eq', 'val' => (string) $filters['type']]]
        : [];
@endphp

<x-ui.ag-grid
    id="gaApprovalsGrid"
    :title="$isHistory ? __('ga.ga_approval.table.history_title') : __('ga.ga_approval.table.title')"
    variant="index"
    table-key="ga.approvals"
    drill-action="review"
    :data-url="route('ga.approvals.grid-data')"
    :columns="$gridColumns"
    :initial-rows="$gridInitialRows"
    :initial-pagination="$gridInitialPagination"
    :initial-totals="$gridInitialTotals"
    :initial-search="(string) ($filters['q'] ?? '')"
    :initial-filters="$gaaInitialFilters"
    :page-size="$gridPageSize"
    :views-endpoint="$tableViewPayload['views_endpoint']"
    :initial-view="$tableViewPayload['initial_view']"
    :saved-views="$tableViewPayload['saved_views']"
    :can-share-team-views="$tableViewPayload['can_share_team_views']"
    :empty-title="$isHistory ? __('ga.ga_approval.table.empty_history') : __('ga.ga_approval.table.empty_pending')"
    command-bar
    searchable
    search-name="q"
    :search-placeholder="__('ga.ga_approval.filters.search')"
    :search-label="__('table.search.ga_approvals_label')"
>
    <x-slot:scope>
        <input type="hidden" name="tab" value="{{ $activeTab }}" data-filter-bar-preserve="true">
    </x-slot:scope>
    <x-slot:help>{{ __('ga.ga_approval.description') }}</x-slot:help>
</x-ui.ag-grid>
