{{-- Swapped by server tabs: filters, AG Grid queue table, and empty state. --}}
@php
    use App\Models\GaClaim;

    $activeTab = ($tab ?? 'pending') === 'history' ? 'history' : 'pending';
    $isHistory = $activeTab === 'history';
    $baseIndexUrl = route('dept-head.approvals.index', ['tab' => $activeTab]);
    $baseFilters = array_filter([
        'q' => filled($filters['q'] ?? null) ? trim((string) $filters['q']) : null,
        'department' => $selectedDepartment?->hash,
        'claim_type' => filled($filters['claim_type'] ?? null) ? (string) $filters['claim_type'] : null,
        'category' => filled($filters['category'] ?? null) ? (string) $filters['category'] : null,
    ], static fn ($value): bool => $value !== null && $value !== '');

    $buildRemoveUrl = static function (array $dropKeys) use ($activeTab, $baseFilters): string {
        $query = ['tab' => $activeTab, ...$baseFilters];
        foreach ($dropKeys as $key) {
            unset($query[$key]);
        }

        return route('dept-head.approvals.index', $query);
    };

    $activeChips = [];
    if (! empty($filters['q'])) {
        $activeChips[] = [
            'key' => 'q',
            'label' => __('payment_voucher.filters.search'),
            'value' => (string) $filters['q'],
            'removeUrl' => $buildRemoveUrl(['q']),
        ];
    }
    if ($selectedDepartment !== null) {
        $activeChips[] = [
            'key' => 'department',
            'label' => __('departments.filters.department_label'),
            'value' => $selectedDepartment->name,
            'removeUrl' => $buildRemoveUrl(['department']),
        ];
    }
    if (! empty($filters['claim_type'])) {
        $activeChips[] = [
            'key' => 'claim_type',
            'label' => __('ga.labels.claim_type'),
            'value' => GaClaim::claimTypeLabel((string) $filters['claim_type']),
            'removeUrl' => $buildRemoveUrl(['claim_type']),
        ];
    }
    if (! empty($filters['category'])) {
        $activeChips[] = [
            'key' => 'category',
            'label' => __('ga.advance.category'),
            'value' => GaClaim::advanceCategoryLabel((string) $filters['category']),
            'removeUrl' => $buildRemoveUrl(['category']),
        ];
    }

    $dhInitialExtraParams = array_filter([
        'tab' => $activeTab,
        'department' => $selectedDepartment?->hash,
        'claim_type' => $filters['claim_type'] ?? null,
        'category' => $filters['category'] ?? null,
    ], static fn ($value) => $value !== null && $value !== '');
@endphp

<x-ui.ag-grid
    id="deptHeadApprovalsGrid"
    :title="$isHistory ? __('ga.dept_head.table.history_title') : __('ga.dept_head.table.title')"
    :description="__('ga.dept_head.table.summary', ['count' => $claims->total()])"
    variant="index"
    mode="paginated"
    table-key="dept_head.approvals"
    :data-url="route('dept-head.approvals.grid-data')"
    filter-bar-selector="#deptHeadApprovalsFilterForm"
    :columns="$gridColumns"
    :initial-rows="$gridInitialRows"
    :initial-pagination="$gridInitialPagination"
    :initial-totals="$gridInitialTotals"
    :initial-search="(string) ($filters['q'] ?? '')"
    :initial-extra-params="$dhInitialExtraParams"
    :page-size="$gridPageSize"
    :views-endpoint="$tableViewPayload['views_endpoint']"
    :initial-view="$tableViewPayload['initial_view']"
    :saved-views="$tableViewPayload['saved_views']"
    :can-share-team-views="$tableViewPayload['can_share_team_views']"
    :empty-title="$isHistory ? __('ga.dept_head.table.empty_history') : __('ga.dept_head.table.empty_pending')"
>
    <x-slot:filters>
        <x-ui.filter-bar
            id="deptHeadApprovalsFilterForm"
            :action="route('dept-head.approvals.index')"
            :aria-label="$isHistory ? __('ga.dept_head.table.history_title') : __('ga.dept_head.table.title')"
            variant="embedded"
            :server-tabs="true"
            :has-active-filters="count($activeChips) > 0"
            :reset-url="$baseIndexUrl"
            :reset-label="__('payment_voucher.actions.reset_filters')"
            :submit-label="__('payment_voucher.actions.apply_filters')"
        >
            <x-slot:hidden>
                <input type="hidden" name="tab" value="{{ $activeTab }}">
            </x-slot:hidden>

            <x-slot:search>
                <label for="dh-filter-q" class="tw:sr-only">{{ __('ga.dept_head.filters.search') }}</label>
                <x-ui.icon name="search" size="sm" class="ui-filter-bar__search-icon" aria-hidden="true" />
                <input
                    id="dh-filter-q"
                    type="search"
                    name="q"
                    value="{{ $filters['q'] ?? '' }}"
                    placeholder="{{ __('ga.dept_head.filters.search') }}"
                    maxlength="120"
                    autocomplete="off"
                    class="ui-input ui-input--sm ui-filter-bar__search-input"
                >
            </x-slot:search>

            <x-slot:filters>
                @if($filterDepartments->count() > 1)
                    <label for="dh-filter-dept" class="tw:sr-only">{{ __('departments.filters.department_label') }}</label>
                    <select
                        id="dh-filter-dept"
                        name="department"
                        class="ui-select ui-select--sm tw:w-full tw:min-w-0 tw:sm:w-auto tw:sm:min-w-[180px]"
                    >
                        <option value="">{{ __('ga.dept_head.filters.all_departments') }}</option>
                        @foreach($filterDepartments as $dept)
                            <option value="{{ $dept->hash }}" @selected($selectedDepartment?->id === $dept->id)>
                                {{ $dept->name }}
                            </option>
                        @endforeach
                    </select>
                @endif

                <label for="dh-filter-claim-type" class="tw:sr-only">{{ __('ga.labels.claim_type') }}</label>
                <select
                    id="dh-filter-claim-type"
                    name="claim_type"
                    class="ui-select ui-select--sm tw:w-full tw:min-w-0 tw:sm:w-auto tw:sm:min-w-[170px]"
                >
                    <option value="">{{ __('ga.ga_approval.filters.all_types') }}</option>
                    @foreach(GaClaim::CLAIM_TYPES as $claimTypeOption)
                        <option value="{{ $claimTypeOption }}" @selected(($filters['claim_type'] ?? '') === $claimTypeOption)>
                            {{ GaClaim::claimTypeLabel($claimTypeOption) }}
                        </option>
                    @endforeach
                </select>

                <label for="dh-filter-category" class="tw:sr-only">{{ __('ga.advance.category') }}</label>
                <select
                    id="dh-filter-category"
                    name="category"
                    class="ui-select ui-select--sm tw:w-full tw:min-w-0 tw:sm:w-auto tw:sm:min-w-[160px]"
                >
                    <option value="">{{ __('ga.dept_head.filters.all_categories') }}</option>
                    @foreach(GaClaim::ADVANCE_CATEGORIES as $cat)
                        <option value="{{ $cat }}" @selected(($filters['category'] ?? '') === $cat)>
                            {{ GaClaim::advanceCategoryLabel($cat) }}
                        </option>
                    @endforeach
                </select>
            </x-slot:filters>

            @if(count($activeChips) > 0)
                <x-slot:chips>
                    <x-ui.filter-chips :items="$activeChips" :clear-url="$baseIndexUrl" :server-tabs="true" />
                </x-slot:chips>
            @endif
        </x-ui.filter-bar>
    </x-slot:filters>
</x-ui.ag-grid>
