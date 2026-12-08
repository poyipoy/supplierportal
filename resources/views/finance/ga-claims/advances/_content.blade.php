{{-- Swapped by server tabs: filters, summary, AG Grid, and empty state of one queue. --}}
@php
    use App\Http\Requests\Export\Filters\AdvanceMonitoringFilters as Queues;
    use App\Models\GaClaim;

    $indexRoute = 'finance.ga-claims.advances.index';
    $resetUrl = route($indexRoute, ['queue' => $queue]);
    $removeUrl = static function (array $dropKeys) use ($indexRoute, $queue): string {
        $query = request()->query();
        $query['queue'] = $queue;
        unset($query['page']);
        foreach ($dropKeys as $key) {
            unset($query[$key]);
        }

        return route($indexRoute, $query);
    };

    $advancedCount = collect([
        ! empty($filters['disbursed_from']) || ! empty($filters['disbursed_to']),
        ! empty($filters['overdue']),
    ])->filter()->count();

    $chips = [];
    if (! empty($filters['q'])) {
        $chips[] = ['key' => 'q', 'label' => __('ga.monitoring.filters.search'), 'value' => (string) $filters['q'], 'removeUrl' => $removeUrl(['q'])];
    }
    if ($selectedDepartment) {
        $chips[] = ['key' => 'department', 'label' => __('departments.filters.department_label'), 'value' => $selectedDepartment->name, 'removeUrl' => $removeUrl(['department'])];
    }
    if (! empty($filters['category'])) {
        $chips[] = ['key' => 'category', 'label' => __('ga.advance.category'), 'value' => GaClaim::advanceCategoryLabel($filters['category']), 'removeUrl' => $removeUrl(['category'])];
    }
    if (! empty($filters['disbursed_from']) || ! empty($filters['disbursed_to'])) {
        $chips[] = [
            'key' => 'disbursed',
            'label' => __('ga.advance.disbursed_on'),
            'value' => trim(($filters['disbursed_from'] ?? '').' - '.($filters['disbursed_to'] ?? ''), ' -'),
            'removeUrl' => $removeUrl(['disbursed_from', 'disbursed_to']),
        ];
    }
    if (! empty($filters['overdue'])) {
        $chips[] = ['key' => 'overdue', 'label' => __('ga.monitoring.filters.overdue_chip'), 'value' => __('ga.advance.overdue_badge', ['days' => $alertDays]), 'removeUrl' => $removeUrl(['overdue'])];
    }

    $advanceInitialExtraParams = array_filter([
        'queue' => $queue,
        'department' => $selectedDepartment?->hash,
        'category' => $filters['category'] ?? null,
        'disbursed_from' => $filters['disbursed_from'] ?? null,
        'disbursed_to' => $filters['disbursed_to'] ?? null,
        'overdue' => ! empty($filters['overdue']) ? '1' : null,
    ], static fn ($value) => $value !== null && $value !== '');
@endphp

<x-ui.ag-grid
    id="financeAdvanceMonitoringGrid"
    :title="__('ga.monitoring.queues.'.$queue)"
    :description="__('ga.monitoring.summary', ['count' => $regionalFormatter->money((string) $advances->total(), 0), 'total' => $regionalFormatter->money($totalAmount, 2)])"
    variant="index"
    mode="paginated"
    table-key="finance.ga_advances"
    :data-url="route('finance.ga-claims.advances.grid-data')"
    filter-bar-selector="#advanceMonitoringFilterForm"
    :columns="$gridColumns"
    :initial-rows="$gridInitialRows"
    :initial-pagination="$gridInitialPagination"
    :initial-totals="$gridInitialTotals"
    :initial-search="(string) ($filters['q'] ?? '')"
    :initial-extra-params="$advanceInitialExtraParams"
    :page-size="$gridPageSize"
    :views-endpoint="$tableViewPayload['views_endpoint']"
    :initial-view="$tableViewPayload['initial_view']"
    :saved-views="$tableViewPayload['saved_views']"
    :can-share-team-views="$tableViewPayload['can_share_team_views']"
    :empty-title="__('ga.monitoring.empty.'.$queue)"
>
    <x-slot:filters>
        <x-ui.filter-bar
            id="advanceMonitoringFilterForm"
            :action="route($indexRoute)"
            :aria-label="__('ga.monitoring.filters.aria_label')"
            variant="embedded"
            :server-tabs="true"
            advanced-id="advanceMonitoringMoreFilters"
            :advanced-count="$advancedCount"
            :advanced-open="$advancedCount > 0"
            :has-active-filters="count($chips) > 0"
            :reset-url="$resetUrl"
            :reset-label="__('payment_voucher.actions.reset_filters')"
            :submit-label="__('payment_voucher.actions.apply_filters')"
        >
            <x-slot:hidden>
                <input type="hidden" id="advance-monitoring-queue" name="queue" value="{{ $queue }}">
            </x-slot:hidden>

            <x-slot:search>
                <label for="advance-monitoring-q" class="tw:sr-only">{{ __('ga.monitoring.filters.search') }}</label>
                <x-ui.icon name="search" size="sm" class="ui-filter-bar__search-icon" aria-hidden="true" />
                <input
                    id="advance-monitoring-q"
                    type="search"
                    name="q"
                    value="{{ $filters['q'] ?? '' }}"
                    placeholder="{{ __('ga.monitoring.filters.search_placeholder') }}"
                    maxlength="120"
                    autocomplete="off"
                    class="ui-input ui-input--sm ui-filter-bar__search-input"
                >
            </x-slot:search>

            <x-slot:filters>
                <label for="advance-monitoring-department" class="tw:sr-only">{{ __('departments.filters.department_label') }}</label>
                <select id="advance-monitoring-department" name="department" class="ui-select ui-select--sm tw:w-full tw:min-w-0 tw:sm:w-auto tw:sm:min-w-[180px]">
                    <option value="">{{ __('departments.filters.all_departments') }}</option>
                    @foreach($filterDepartments as $departmentOption)
                        <option value="{{ $departmentOption->hash }}" @selected(($selectedDepartment?->id ?? null) === $departmentOption->id)>
                            {{ $departmentOption->name }}@if(! $departmentOption->is_active) ({{ __('departments.status.inactive') }})@endif
                        </option>
                    @endforeach
                </select>

                <label for="advance-monitoring-category" class="tw:sr-only">{{ __('ga.advance.category') }}</label>
                <select id="advance-monitoring-category" name="category" class="ui-select ui-select--sm tw:w-full tw:min-w-0 tw:sm:w-auto tw:sm:min-w-[160px]">
                    <option value="">{{ __('ga.monitoring.filters.all_categories') }}</option>
                    @foreach(GaClaim::ADVANCE_CATEGORIES as $categoryOption)
                        <option value="{{ $categoryOption }}" @selected(($filters['category'] ?? '') === $categoryOption)>{{ GaClaim::advanceCategoryLabel($categoryOption) }}</option>
                    @endforeach
                </select>
            </x-slot:filters>

            <x-slot:advanced>
                <div>
                    <span class="tw:block tw:text-ui-xs tw:font-semibold tw:text-on-surface tw:mb-1.5">{{ __('ga.advance.disbursed_on') }}</span>
                    <x-ui.date-range-picker
                        id="advance-monitoring-disbursed"
                        startName="disbursed_from"
                        endName="disbursed_to"
                        startId="advance-monitoring-disbursed-from"
                        endId="advance-monitoring-disbursed-to"
                        :startValue="$filters['disbursed_from'] ?? null"
                        :endValue="$filters['disbursed_to'] ?? null"
                        compact
                        class="tw:w-full"
                    />
                </div>
                <label class="tw:inline-flex tw:min-h-6 tw:items-center tw:gap-2 tw:text-ui-xs tw:font-semibold tw:text-on-surface">
                    <input type="checkbox" id="advance-monitoring-overdue" name="overdue" value="1" class="ui-check tw:m-0" @checked(! empty($filters['overdue']))>
                    {{ __('ga.monitoring.filters.overdue', ['days' => $alertDays]) }}
                </label>
            </x-slot:advanced>

            <x-slot:chips>
                <x-ui.filter-chips :items="$chips" :clear-url="$resetUrl" :server-tabs="true" />
            </x-slot:chips>
        </x-ui.filter-bar>
    </x-slot:filters>
</x-ui.ag-grid>
