{{-- Swapped by server tabs: filters, AG Grid queue table, and empty state. --}}
@php
    use App\Http\Controllers\Ga\GaApprovalController;
    use App\Models\GaClaim;

    $activeTab = ($tab ?? 'pending') === 'history' ? 'history' : 'pending';
    $isHistory = $activeTab === 'history';
    $baseIndexUrl = route('ga.approvals.index', ['tab' => $activeTab]);
    $baseFilters = array_filter([
        'q' => filled($filters['q'] ?? null) ? trim((string) $filters['q']) : null,
        'type' => filled($filters['type'] ?? null) ? (string) $filters['type'] : null,
    ], static fn ($value): bool => $value !== null && $value !== '');

    $typeOptions = [];
    foreach (GaClaim::GA_APPROVAL_CLAIM_TYPES as $claimType) {
        $typeOptions[$claimType] = GaClaim::claimTypeLabel($claimType);
    }
    $typeOptions[GaApprovalController::FILTER_SETTLEMENT] = __('ga.ga_approval.filters.advance_settlement');

    $buildRemoveUrl = static function (array $dropKeys) use ($activeTab, $baseFilters): string {
        $query = ['tab' => $activeTab, ...$baseFilters];
        foreach ($dropKeys as $key) {
            unset($query[$key]);
        }

        return route('ga.approvals.index', $query);
    };

    $activeChips = [];
    if (! empty($filters['q'])) {
        $activeChips[] = ['key' => 'q', 'label' => __('payment_voucher.filters.search'), 'value' => (string) $filters['q'], 'removeUrl' => $buildRemoveUrl(['q'])];
    }
    if (! empty($filters['type'])) {
        $activeChips[] = ['key' => 'type', 'label' => __('ga.ga_approval.filters.type'), 'value' => $typeOptions[$filters['type']] ?? (string) $filters['type'], 'removeUrl' => $buildRemoveUrl(['type'])];
    }

    $gaaInitialExtraParams = array_filter([
        'tab' => $activeTab,
        'type' => $filters['type'] ?? null,
    ], static fn ($value) => $value !== null && $value !== '');
@endphp

<x-ui.ag-grid
    id="gaApprovalsGrid"
    :title="$isHistory ? __('ga.ga_approval.table.history_title') : __('ga.ga_approval.table.title')"
    :description="__('ga.ga_approval.table.summary', ['count' => $regionalFormatter->number((string) $claims->total())])"
    variant="index"
    mode="paginated"
    table-key="ga.approvals"
    :data-url="route('ga.approvals.grid-data')"
    filter-bar-selector="#gaApprovalsFilterForm"
    :columns="$gridColumns"
    :initial-rows="$gridInitialRows"
    :initial-pagination="$gridInitialPagination"
    :initial-totals="$gridInitialTotals"
    :initial-search="(string) ($filters['q'] ?? '')"
    :initial-extra-params="$gaaInitialExtraParams"
    :page-size="$gridPageSize"
    :views-endpoint="$tableViewPayload['views_endpoint']"
    :initial-view="$tableViewPayload['initial_view']"
    :saved-views="$tableViewPayload['saved_views']"
    :can-share-team-views="$tableViewPayload['can_share_team_views']"
    :empty-title="$isHistory ? __('ga.ga_approval.table.empty_history') : __('ga.ga_approval.table.empty_pending')"
>
    <x-slot:filters>
        <x-ui.filter-bar
            id="gaApprovalsFilterForm"
            :action="route('ga.approvals.index')"
            :aria-label="$isHistory ? __('ga.ga_approval.table.history_title') : __('ga.ga_approval.table.title')"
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
                <label for="gaa-filter-q" class="tw:sr-only">{{ __('ga.ga_approval.filters.search') }}</label>
                <x-ui.icon name="search" size="sm" class="ui-filter-bar__search-icon" aria-hidden="true" />
                <input
                    id="gaa-filter-q"
                    type="search"
                    name="q"
                    value="{{ $filters['q'] ?? '' }}"
                    placeholder="{{ __('ga.ga_approval.filters.search') }}"
                    maxlength="120"
                    autocomplete="off"
                    class="ui-input ui-input--sm ui-filter-bar__search-input"
                >
            </x-slot:search>

            <x-slot:filters>
                <label for="gaa-filter-type" class="tw:sr-only">{{ __('ga.ga_approval.filters.type') }}</label>
                <select id="gaa-filter-type" name="type" class="ui-select ui-select--sm tw:w-full tw:min-w-0 tw:sm:w-auto tw:sm:min-w-[200px]">
                    <option value="">{{ __('ga.ga_approval.filters.all_types') }}</option>
                    @foreach($typeOptions as $value => $label)
                        <option value="{{ $value }}" @selected(($filters['type'] ?? '') === $value)>{{ $label }}</option>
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
