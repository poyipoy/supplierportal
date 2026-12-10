@extends('layouts.app')
@section('title', __('finance.ga.register_title').' - '.__('finance.labels.finance_ap'))
@section('page-title', __('finance.ga.register_title'))

@section('content')
<div class="tw:grid tw:gap-3">
    <x-ui.grid-page-title :title="__('finance.ga.register_title')" />

    @if(session('success'))
        <x-ui.alert tone="success">{{ session('success') }}</x-ui.alert>
    @endif

    @php
        $employeeList = $employees ?? collect();
        $rawGaStatus = request('status');
        $rawGaEmployeeId = request('employee_id');
        $rawGaDepartment = request('department');
        $rawGaSearch = request('search', '');
        $gaInitialFilters = [];
        if (is_string($rawGaStatus) && trim($rawGaStatus) !== '') {
            $gaInitialFilters['status'] = [
                'op' => 'eq',
                'val' => trim($rawGaStatus),
            ];
        }

        $gaScopeChips = [];
        if (is_string($rawGaEmployeeId) && trim($rawGaEmployeeId) !== '') {
            $empHash = trim($rawGaEmployeeId);
            $selectedGaEmployee = collect($employeeList)->firstWhere('hash', $empHash);
            $gaScopeChips[] = [
                'name' => 'employee_id',
                'value' => $empHash,
                'label' => __('ga.labels.employee_name'),
                'valueLabel' => $selectedGaEmployee ? ($selectedGaEmployee->name.' ('.$selectedGaEmployee->department.')') : $empHash,
            ];
        }
        if (is_string($rawGaDepartment) && trim($rawGaDepartment) !== '') {
            $deptHash = trim($rawGaDepartment);
            $gaScopeChips[] = [
                'name' => 'department',
                'value' => $deptHash,
                'label' => __('departments.filters.department_label'),
                'valueLabel' => $deptHash,
            ];
        }
        $gaSearchValue = is_string($rawGaSearch) ? $rawGaSearch : '';
        $gaClaimsViewPayload = $tableViewPayload ?? ['views_endpoint' => null, 'initial_view' => null, 'saved_views' => [], 'can_share_team_views' => false];
    @endphp

    <x-ui.ag-grid
        id="financeGaClaimsGrid"
        :title="__('ga.list.heading')"
        variant="index"
        table-key="finance.ga_claims"
        drill-action="detail"
        :data-url="route('finance.ga-claims.grid-data')"
        :columns="$gridColumns ?? []"
        :initial-rows="$gridInitialRows ?? null"
        :initial-pagination="$gridInitialPagination ?? null"
        :initial-totals="$gridInitialTotals ?? null"
        :initial-search="$gaSearchValue"
        :initial-filters="$gaInitialFilters"
        :scope-chips="$gaScopeChips"
        :page-size="$gridPageSize ?? 25"
        :views-endpoint="$gaClaimsViewPayload['views_endpoint']"
        :initial-view="$gaClaimsViewPayload['initial_view']"
        :saved-views="$gaClaimsViewPayload['saved_views']"
        :can-share-team-views="$gaClaimsViewPayload['can_share_team_views']"
        :empty-description="__('finance.copy_review.ga_empty')"
        command-bar
        searchable
        search-name="search"
        :search-placeholder="__('ga.filters.claim_search')"
        :search-label="__('table.search.finance_ga_claims_label')"
    >
        <x-slot:references>
            <x-ui.grid-command-item icon="arrow-left" :href="route('finance.dashboard')">
                {{ __('common.labels_review.dashboard') }}
            </x-ui.grid-command-item>
            <x-ui.grid-command-item icon="credit-card" :href="route('finance.drp.ga')">
                {{ __('finance.ga.manage_drp') }}
            </x-ui.grid-command-item>
        </x-slot:references>
        <x-slot:help>{{ __('finance.ga.register_help') }}</x-slot:help>
    </x-ui.ag-grid>
</div>
@endsection
