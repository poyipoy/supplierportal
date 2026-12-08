@extends('layouts.app')
@section('title', __('ga.self_service.page_title'))
@section('page-title', __('navigation.claim_vouchers'))

@section('content')
@php
    use App\Enums\GaClaimStatus;
    use App\Models\GaClaim;

    $resetUrl = route($routePrefix.'.index');
    $hasFilters = ! empty($filters['q']) || ! empty($filters['status']) || ! empty($filters['claim_type']);
    $selfServiceInitialExtraParams = array_filter([
        'status' => $filters['status'] ?? null,
        'claim_type' => $filters['claim_type'] ?? null,
    ], static fn ($value) => $value !== null && $value !== '');
@endphp

<div class="tw:grid tw:gap-6 tw:pb-12">
    <x-ui.page-header
        :title="__('ga.self_service.heading')"
        :description="__('ga.self_service.description')"
        :eyebrow="__('navigation.claim_vouchers')"
    >
        <x-slot:actions>
            @if($employee && $employee->is_active)
                <x-ui.button :href="route($routePrefix.'.create')" variant="primary" size="md">
                    <x-slot:leading><x-ui.icon name="plus" size="sm" /></x-slot:leading>
                    {{ __('navigation.submit_claim_voucher') }}
                </x-ui.button>
            @endif
        </x-slot:actions>
    </x-ui.page-header>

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
                            <span class="tw:ms-1 tw:inline-flex tw:px-1.5 tw:py-0.5 tw:rounded-sm tw:text-ui-xs tw:font-semibold tw:bg-info/10 tw:text-info">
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
        :description="__('ga.list.summary', ['count' => $claims->total()])"
        variant="index"
        mode="paginated"
        table-key="employee.claims"
        :data-url="route($routePrefix.'.grid-data')"
        filter-bar-selector="#selfServiceClaimsFilter"
        :columns="$gridColumns"
        :initial-rows="$gridInitialRows"
        :initial-pagination="$gridInitialPagination"
        :initial-totals="$gridInitialTotals"
        :initial-search="(string) ($filters['q'] ?? '')"
        :initial-extra-params="$selfServiceInitialExtraParams"
        :page-size="$gridPageSize"
        :views-endpoint="$tableViewPayload['views_endpoint']"
        :initial-view="$tableViewPayload['initial_view']"
        :saved-views="$tableViewPayload['saved_views']"
        :can-share-team-views="$tableViewPayload['can_share_team_views']"
        :empty-title="__('ga.self_service.empty')"
    >
        <x-slot:filters>
            <x-ui.filter-bar
                id="selfServiceClaimsFilter"
                :action="$resetUrl"
                variant="embedded"
                :aria-label="__('ga.self_service.heading')"
                :has-active-filters="$hasFilters"
                :reset-url="$resetUrl"
                :reset-label="__('common.actions.reset')"
                :submit-label="__('payment_voucher.actions.apply_filters')"
            >
                <x-slot:search>
                    <label for="ss-claim-q" class="tw:sr-only">{{ __('local_invoice.actions.search') }}</label>
                    <x-ui.icon name="search" size="sm" class="ui-filter-bar__search-icon" aria-hidden="true" />
                    <input
                        id="ss-claim-q"
                        type="search"
                        name="q"
                        value="{{ $filters['q'] ?? '' }}"
                        placeholder="{{ __('ga.filters.claim_search') }}"
                        maxlength="120"
                        autocomplete="off"
                        class="ui-input ui-input--sm ui-filter-bar__search-input"
                    >
                </x-slot:search>

                <x-slot:filters>
                    <label for="ss-claim-status" class="tw:sr-only">{{ __('local_invoice.labels.status') }}</label>
                    <select id="ss-claim-status" name="status" class="ui-select ui-select--sm tw:w-full tw:min-w-0 tw:sm:w-48">
                        <option value="">{{ __('payment_voucher.filters.all_statuses') }}</option>
                        @foreach(GaClaimStatus::cases() as $st)
                            <option value="{{ $st->value }}" @selected(($filters['status'] ?? '') === $st->value)>
                                {{ $st->label() }}
                            </option>
                        @endforeach
                    </select>

                    <label for="ss-claim-type" class="tw:sr-only">{{ __('ga.labels.claim_type') }}</label>
                    <select id="ss-claim-type" name="claim_type" class="ui-select ui-select--sm tw:w-full tw:min-w-0 tw:sm:w-48">
                        <option value="">{{ __('ga.filters.all_claim_types') }}</option>
                        @foreach($claimTypes as $type)
                            <option value="{{ $type }}" @selected(($filters['claim_type'] ?? '') === $type)>
                                {{ GaClaim::claimTypeLabel($type) }}
                            </option>
                        @endforeach
                    </select>
                </x-slot:filters>
            </x-ui.filter-bar>
        </x-slot:filters>
    </x-ui.ag-grid>
</div>
@endsection
