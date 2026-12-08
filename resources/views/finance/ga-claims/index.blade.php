@extends('layouts.app')
@section('title', __('finance.ga.register_title').' - '.__('finance.labels.finance_ap'))
@section('page-title', __('finance.ga.register_title'))

@section('content')
<div class="tw:grid tw:gap-6">
    <x-ui.page-header
        :title="__('finance.ga.register_title')"
        :description="__('finance.ga.register_help')"
        :eyebrow="__('finance.labels.finance_ap')"
    >
        <x-slot:actions>
            <x-ui.button :href="route('finance.dashboard')" variant="outline" size="sm">
                <x-ui.icon name="arrow-left" size="sm" />
                <span>{{ __('common.labels_review.dashboard') }}</span>
            </x-ui.button>
            <x-ui.button :href="route('finance.drp.ga')" variant="outline" size="sm">
                <x-ui.icon name="credit-card" size="sm" />
                <span>{{ __('finance.ga.manage_drp') }}</span>
            </x-ui.button>
        </x-slot:actions>
    </x-ui.page-header>

    @if(session('success'))
        <x-ui.alert tone="success">{{ session('success') }}</x-ui.alert>
    @endif

    @php
        $gaClaimsResetUrl = route('finance.ga-claims.index');
        $gaClaimsRemoveUrl = static function (array $dropKeys) use ($gaClaimsResetUrl): string {
            $query = request()->query();
            foreach ($dropKeys as $key) {
                unset($query[$key]);
            }

            return $query === [] ? $gaClaimsResetUrl : $gaClaimsResetUrl.'?'.http_build_query($query);
        };

        $employeeList = $employees ?? collect();
        $gaClaimsChips = [];
        if (request()->filled('search')) {
            $gaClaimsChips[] = [
                'key' => 'search',
                'label' => __('local_invoice.actions.search'),
                'value' => (string) request('search'),
                'removeUrl' => $gaClaimsRemoveUrl(['search']),
            ];
        }
        if (request()->filled('status')) {
            $gaClaimStatusVal = match (request('status')) {
                'SUBMITTED' => __('local_invoice.labels.submitted'),
                'PAID' => __('local_invoice.labels.paid'),
                default => \App\Support\StatusHelper::gaClaimLabel((string) request('status')),
            };
            $gaClaimsChips[] = [
                'key' => 'status',
                'label' => __('local_invoice.labels.status'),
                'value' => $gaClaimStatusVal,
                'removeUrl' => $gaClaimsRemoveUrl(['status']),
            ];
        }
        if (request()->filled('employee_id')) {
            $selectedGaEmployee = collect($employeeList)->firstWhere('hash', (string) request('employee_id'));
            $gaClaimsChips[] = [
                'key' => 'employee_id',
                'label' => __('ga.labels.employee_name'),
                'value' => $selectedGaEmployee ? ($selectedGaEmployee->name.' ('.$selectedGaEmployee->department.')') : (string) request('employee_id'),
                'removeUrl' => $gaClaimsRemoveUrl(['employee_id']),
            ];
        }
        $gaClaimsInitialExtraParams = array_filter([
            'status' => request('status'),
            'employee_id' => request('employee_id'),
            'department' => request('department'),
        ], static fn ($value) => $value !== null && $value !== '');
        $gaClaimsViewPayload = $tableViewPayload ?? ['views_endpoint' => null, 'initial_view' => null, 'saved_views' => [], 'can_share_team_views' => false];
    @endphp

    <x-ui.ag-grid
        id="financeGaClaimsGrid"
        :title="__('ga.list.heading')"
        :description="__('finance.ga.verification_help')"
        variant="index"
        mode="paginated"
        table-key="finance.ga_claims"
        :data-url="route('finance.ga-claims.grid-data')"
        filter-bar-selector="#gaClaimsFilterForm"
        :columns="$gridColumns ?? []"
        :initial-rows="$gridInitialRows ?? null"
        :initial-pagination="$gridInitialPagination ?? null"
        :initial-totals="$gridInitialTotals ?? null"
        :initial-search="(string) request('search', '')"
        :initial-extra-params="$gaClaimsInitialExtraParams"
        :page-size="$gridPageSize ?? 25"
        :views-endpoint="$gaClaimsViewPayload['views_endpoint']"
        :initial-view="$gaClaimsViewPayload['initial_view']"
        :saved-views="$gaClaimsViewPayload['saved_views']"
        :can-share-team-views="$gaClaimsViewPayload['can_share_team_views']"
        :empty-description="__('finance.copy_review.ga_empty')"
    >
        <x-slot:filters>
            <x-ui.filter-bar
                id="gaClaimsFilterForm"
                :action="$gaClaimsResetUrl"
                variant="embedded"
                :has-active-filters="count($gaClaimsChips) > 0"
                :reset-url="$gaClaimsResetUrl"
                :reset-label="__('common.actions.reset')"
                :submit-label="__('common.labels_review.filter')"
            >
                <x-slot:search>
                    <label for="ga-claim-search" class="tw:sr-only">{{ __('local_invoice.actions.search') }}</label>
                    <x-ui.icon name="search" size="sm" class="ui-filter-bar__search-icon" aria-hidden="true" />
                    <input
                        type="search"
                        id="ga-claim-search"
                        name="search"
                        class="ui-input ui-input--sm ui-filter-bar__search-input"
                        placeholder="{{ __('ga.filters.claim_search') }}"
                        value="{{ request('search') }}"
                        autocomplete="off"
                    >
                </x-slot:search>

                <x-slot:filters>
                    <label for="ga-claim-status" class="tw:sr-only">{{ __('local_invoice.labels.status') }}</label>
                    <select id="ga-claim-status" name="status" class="ui-select ui-select--sm tw:w-full tw:min-w-0 tw:sm:w-44">
                        <option value="">{{ __('local_invoice.labels.all_statuses') }}</option>
                        <option value="SUBMITTED" @selected(request('status') === 'SUBMITTED')>{{ __('local_invoice.labels.submitted') }}</option>
                        <option value="BASIC_VERIFIED" @selected(request('status') === 'BASIC_VERIFIED')>{{ \App\Support\StatusHelper::gaClaimLabel('BASIC_VERIFIED') }}</option>
                        <option value="NEED_REVISION" @selected(request('status') === 'NEED_REVISION')>{{ \App\Support\StatusHelper::gaClaimLabel('NEED_REVISION') }}</option>
                        <option value="READY_TO_PAY" @selected(request('status') === 'READY_TO_PAY')>{{ \App\Support\StatusHelper::gaClaimLabel('READY_TO_PAY') }}</option>
                        <option value="PAID" @selected(request('status') === 'PAID')>{{ __('local_invoice.labels.paid') }}</option>
                    </select>

                    <label for="ga-claim-employee" class="tw:sr-only">{{ __('ga.labels.employee_name') }}</label>
                    <select id="ga-claim-employee" name="employee_id" class="ui-select ui-select--sm tw:w-full tw:min-w-0 tw:sm:w-52">
                        <option value="">{{ __('ga.filters.all_employees') }}</option>
                        @foreach($employeeList as $emp)
                            <option value="{{ $emp->hash }}" @selected((string) request('employee_id') === (string) $emp->hash)>
                                {{ $emp->name }} ({{ $emp->department }})
                            </option>
                        @endforeach
                    </select>
                </x-slot:filters>

                <x-slot:chips>
                    <x-ui.filter-chips :items="$gaClaimsChips" :clear-url="$gaClaimsResetUrl" />
                </x-slot:chips>
            </x-ui.filter-bar>
        </x-slot:filters>
    </x-ui.ag-grid>
</div>
@endsection
