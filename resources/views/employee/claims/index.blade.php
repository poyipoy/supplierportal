@extends('layouts.app')
@section('title', __('ga.self_service.page_title'))
@section('page-title', __('navigation.claim_vouchers'))

@section('content')
<div class="tw:grid tw:gap-4 tw:pb-12">
    <x-ui.grid-page-title :title="__('ga.self_service.heading')" />

    @if(! $employee)
        <x-ui.alert tone="warning" :title="__('ga.self_service.unlinked_title')">
            {{ __('ga.self_service.unlinked_body') }}
        </x-ui.alert>
    @elseif(! $employee->is_active)
        <x-ui.alert tone="error" :title="__('ga.self_service.inactive_title')">
            {{ __('ga.self_service.inactive_body') }}
        </x-ui.alert>
    @else
        {{-- Read-only Employee & Destination Bank Summary --}}
        <x-ui.card>
            <div class="tw:flex tw:flex-wrap tw:items-center tw:justify-between tw:gap-4 tw:text-ui-xs">
                <div class="tw:grid tw:gap-0.5">
                    <span class="tw:font-semibold tw:text-on-surface-variant">{{ __('ga.self_service.account_owner') }}</span>
                    <span class="tw:text-ui-sm tw:font-bold tw:text-on-surface">{{ $employee->name }} · {{ $employee->department }}</span>
                </div>
                @php
                    $activeEmployeeBanks = $employee->activeBankAccounts ?? collect();
                    $primaryEmployeeBank = $activeEmployeeBanks->firstWhere('is_primary', true) ?? $activeEmployeeBanks->first();
                @endphp
                <div class="tw:grid tw:gap-0.5">
                    <span class="tw:font-semibold tw:text-on-surface-variant">{{ __('ga.labels.bank_account') }} ({{ __('payment_voucher.methods.bank') }})</span>
                    <span class="tw:text-ui-sm tw:font-semibold tw:text-on-surface">
                        {{ $primaryEmployeeBank?->bank_name ?? $employee->bank_name }} · <span class="ui-tabular-nums">{{ $primaryEmployeeBank?->account_number ?? $employee->account_number }}</span> ({{ $primaryEmployeeBank?->account_holder_name ?? $employee->account_holder_name }})
                        @if($activeEmployeeBanks->count() > 1)
                            <span class="tw:ms-1 tw:inline-flex tw:px-1.5 tw:py-0.5 tw:rounded-ui-xs tw:text-ui-xs tw:font-semibold tw:bg-info-container tw:text-on-info-container">
                                {{ __('ga.bank_accounts.more_active_inline', ['count' => $activeEmployeeBanks->count() - 1]) }}
                            </span>
                        @endif
                    </span>
                </div>
            </div>
        </x-ui.card>
    @endif

    @if(isset($drafts) && $drafts->isNotEmpty())
        <x-ui.card :title="__('ga.drafts.title')" padding="sm">
            <ul class="tw:m-0 tw:p-0 tw:list-none tw:grid tw:gap-2 tw:text-ui-xs">
                @foreach($drafts as $draftItem)
                    <li class="tw:flex tw:flex-wrap tw:items-center tw:justify-between tw:gap-2 tw:py-1.5 tw:border-b tw:border-outline-variant">
                        <span class="tw:text-on-surface">
                            <strong>{{ $draftItem->summary ?: __('ga.drafts.untitled') }}</strong>
                            <span class="tw:text-on-surface-variant"> · {{ __('ga.drafts.last_updated') }} {{ $regionalFormatter->timestamp($draftItem->updated_at) }}</span>
                        </span>
                        <x-ui.button :href="route($routePrefix.'.drafts.edit', $draftItem)" variant="outline" size="sm">{{ __('ga.drafts.continue') }}</x-ui.button>
                    </li>
                @endforeach
            </ul>
        </x-ui.card>
    @endif

    <x-ui.ag-grid
        id="selfServiceClaimsGrid"
        :title="__('ga.self_service.table_title')"
        variant="index"
        table-key="employee.claims"
        drill-action="detail"
        :data-url="route($routePrefix.'.grid-data')"
        :columns="$gridColumns"
        :initial-rows="$gridInitialRows"
        :initial-pagination="$gridInitialPagination"
        :initial-totals="$gridInitialTotals"
        :initial-search="$initialSearch ?? ''"
        :initial-filters="$initialFilters ?? []"
        :page-size="$gridPageSize"
        :views-endpoint="$tableViewPayload['views_endpoint']"
        :initial-view="$tableViewPayload['initial_view']"
        :saved-views="$tableViewPayload['saved_views']"
        :can-share-team-views="$tableViewPayload['can_share_team_views']"
        :empty-title="__('ga.self_service.empty')"
        command-bar
        searchable
        search-name="q"
        :search-placeholder="__('table.search.self_service_claims_placeholder')"
        :search-label="__('table.search.self_service_claims_label')"
    >
        @if($employee && $employee->is_active)
            <x-slot:create>
                <x-ui.grid-command
                    create
                    :href="route($routePrefix.'.create')"
                    :aria-label="__('table.toolbar.new').': '.__('navigation.submit_claim_voucher')"
                />
            </x-slot:create>
        @endif
        <x-slot:help>{{ __('ga.self_service.description') }}</x-slot:help>
    </x-ui.ag-grid>
</div>
@endsection
