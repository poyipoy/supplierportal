{{-- Swapped by server tabs: command bar, AG Grid, export modal, and empty state of one queue. --}}
@php
    $advanceInitialFilters = [];
    if (! empty($filters['category'])) {
        $advanceInitialFilters['advance_category'] = [
            'op' => 'eq',
            'val' => (string) $filters['category'],
        ];
    }
    if (! empty($filters['disbursed_from']) || ! empty($filters['disbursed_to'])) {
        $from = (string) ($filters['disbursed_from'] ?? '');
        $to = (string) ($filters['disbursed_to'] ?? '');
        $advanceInitialFilters['disbursed_on'] = match (true) {
            $from !== '' && $to !== '' => ['op' => 'between', 'val' => $from, 'val_to' => $to],
            $from !== '' => ['op' => 'gte', 'val' => $from],
            default => ['op' => 'lte', 'val' => $to],
        };
    }

    $advanceScopeChips = [];
    if ($selectedDepartment) {
        $advanceScopeChips[] = [
            'name' => 'department',
            'value' => (string) $selectedDepartment->hash,
            'label' => __('departments.filters.department_label'),
            'valueLabel' => (string) $selectedDepartment->name,
        ];
    }
    if (! empty($filters['overdue'])) {
        $advanceScopeChips[] = [
            'name' => 'overdue',
            'value' => '1',
            'label' => __('ga.monitoring.filters.overdue_chip'),
            'valueLabel' => __('ga.advance.overdue_badge', ['days' => $alertDays]),
        ];
    }
@endphp

<x-ui.ag-grid
    id="financeAdvanceMonitoringGrid"
    :title="__('ga.monitoring.queues.'.$queue)"
    variant="index"
    table-key="finance.ga_advances"
    drill-action="detail"
    :data-url="route('finance.ga-claims.advances.grid-data')"
    :columns="$gridColumns"
    :initial-rows="$gridInitialRows"
    :initial-pagination="$gridInitialPagination"
    :initial-totals="$gridInitialTotals"
    :initial-search="(string) ($filters['q'] ?? '')"
    :initial-filters="$advanceInitialFilters"
    :scope-chips="$advanceScopeChips"
    :page-size="$gridPageSize"
    :views-endpoint="$tableViewPayload['views_endpoint']"
    :initial-view="$tableViewPayload['initial_view']"
    :saved-views="$tableViewPayload['saved_views']"
    :can-share-team-views="$tableViewPayload['can_share_team_views']"
    :empty-title="__('ga.monitoring.empty.'.$queue)"
    command-bar
    searchable
    search-name="q"
    :search-placeholder="__('ga.monitoring.filters.search_placeholder')"
    :search-label="__('ga.monitoring.filters.search')"
>
    <x-slot:export>
        <x-export.grid-menu :export-key="\App\Http\Controllers\Finance\AdvanceMonitoringController::EXPORT_KEY" />
    </x-slot:export>
    <x-slot:references>
        <x-ui.grid-command-item icon="sliders-horizontal" :href="route('finance.approval-settings.index')">
            {{ __('ga.approval_settings.shortcut') }}
        </x-ui.grid-command-item>
    </x-slot:references>
    <x-slot:scope>
        <input type="hidden" id="advance-monitoring-queue" name="queue" value="{{ $queue }}" data-filter-bar-preserve="true">
    </x-slot:scope>
    <x-slot:help>{{ __('ga.monitoring.description', ['days' => $alertDays]) }}</x-slot:help>
</x-ui.ag-grid>

{{-- Inside the swapped region so it re-binds with the grid; outside the grid section so grid shortcuts never fire from inside the dialog. --}}
<x-export.advanced-modal
    :export-key="\App\Http\Controllers\Finance\AdvanceMonitoringController::EXPORT_KEY"
    :action="route('finance.ga-claims.advances.export')"
    triggers="external"
    grid-source="#financeAdvanceMonitoringGrid"
    :grid-map="[
        'advance_category' => 'category',
        'disbursed_on' => ['from' => 'disbursed_from', 'to' => 'disbursed_to'],
        '@search' => 'q',
        '@param:queue' => 'queue',
        '@param:department' => 'department',
        '@param:overdue' => 'overdue',
    ]"
/>
