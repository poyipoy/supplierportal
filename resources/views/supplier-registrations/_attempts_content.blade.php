{{-- Area yang diganti server tabs: pencarian + AG Grid percobaan registrasi untuk satu status. --}}
@php
    $regResetUrl = route('supplier-registrations.index', ['status' => $statusFilter]);
    $regSearch = (string) request('search', '');
    $regChips = [];
    if ($regSearch !== '') {
        $regChips[] = [
            'key' => 'search',
            'label' => __('local_invoice.actions.search'),
            'value' => $regSearch,
            'removeUrl' => $regResetUrl,
        ];
    }
    $regInitialExtraParams = array_filter([
        'status' => $statusFilter,
    ], static fn ($value) => $value !== null && $value !== '');
@endphp

<x-ui.ag-grid
    id="supplierRegistrationsGrid"
    :title="__('local_procurement.registration.attempt_count', ['count' => $attempts->total()])"
    :description="__('local_procurement.registration.review_help')"
    variant="index"
    mode="paginated"
    table-key="supplier_registrations.attempts"
    :data-url="route('supplier-registrations.grid-data')"
    filter-bar-selector="#registrationAttemptsFilterForm"
    :columns="$gridColumns"
    :initial-rows="$gridInitialRows"
    :initial-pagination="$gridInitialPagination"
    :initial-search="$regSearch"
    :initial-extra-params="$regInitialExtraParams"
    :page-size="$gridPageSize"
    :views-endpoint="$tableViewPayload['views_endpoint']"
    :initial-view="$tableViewPayload['initial_view']"
    :saved-views="$tableViewPayload['saved_views']"
    :can-share-team-views="$tableViewPayload['can_share_team_views']"
    :empty-description="__('finance.copy_review.registration_empty')"
>
    <x-slot:filters>
        <x-ui.filter-bar
            id="registrationAttemptsFilterForm"
            :action="route('supplier-registrations.index')"
            variant="embedded"
            :server-tabs="true"
            :has-active-filters="$regSearch !== ''"
            :reset-url="$regResetUrl"
            :reset-label="__('common.actions.clear')"
            :submit-label="__('finance.drp_ui.filter')"
        >
            <x-slot:hidden>
                <input type="hidden" name="status" value="{{ $statusFilter }}">
            </x-slot:hidden>

            <x-slot:search>
                <label for="registrationAttemptsSearch" class="tw:sr-only">{{ __('local_procurement.registration.search') }}</label>
                <x-ui.icon name="search" size="sm" class="ui-filter-bar__search-icon" aria-hidden="true" />
                <input
                    id="registrationAttemptsSearch"
                    type="search"
                    name="search"
                    value="{{ $regSearch }}"
                    placeholder="{{ __('local_procurement.registration.search') }}"
                    class="ui-input ui-input--sm ui-filter-bar__search-input"
                >
            </x-slot:search>

            <x-slot:chips>
                <x-ui.filter-chips :items="$regChips" :clear-url="$regResetUrl" :server-tabs="true" />
            </x-slot:chips>
        </x-ui.filter-bar>
    </x-slot:filters>
</x-ui.ag-grid>
