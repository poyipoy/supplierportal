@extends('layouts.app')
@section('title', __('admin.copy.exchange_rates_adasi_portal'))
@section('page-title', __('admin.copy.exchange_rates'))

@php
    $masterRoutePrefix = $masterRoutePrefix ?? 'admin';
@endphp

@section('content')
<div class="tw:grid tw:gap-6">
    <x-ui.page-header :title="__('admin.copy.exchange_rates')" :description="__('annual_rates.workspace_description')" :eyebrow="$masterRoutePrefix === 'purchasing.master-data' ? __('navigation.master_data') : __('admin.copy.admin_finance')">
        <x-slot:actions><span data-exchange-rates-effective-action @if($activeTab !== 'effective') hidden @endif><x-ui.button type="button" size="sm" data-ui-modal-open="#rateModal"><x-ui.icon name="plus" size="sm" /> {{ __('admin.copy.add_effective_rate') }}</x-ui.button></span></x-slot:actions>
    </x-ui.page-header>

    <div id="exchangeRatesWorkspace" class="tw:grid tw:min-w-0 tw:gap-6" data-server-tabs-container data-exchange-rates-workspace>
        <x-ui.server-tab-nav layout="scroll" :label="__('annual_rates.tabs_label')">
            @include('admin.exchange-rates._tabs')
        </x-ui.server-tab-nav>
        <div class="tw:min-w-0 tw:max-w-full" data-server-tabs-content>
            @include('admin.exchange-rates._content')
        </div>
        <script type="application/json" data-exchange-rates-config>@json(['refreshLabel' => __('annual_rates.refresh_list'), 'refreshFailed' => __('annual_rates.saved_refresh_failed'), 'saveUnknown' => __('annual_rates.save_unknown')])</script>
    </div>
</div>

<dialog class="ui-native-dialog ui-infor-dialog ui-density-modal" id="rateModal" aria-labelledby="rateModalTitle" closedby="any">
    <div class="modal-dialog modal-dialog-centered modal-dialog-scrollable">
        <form action="{{ route($masterRoutePrefix.'.exchange-rates.store') }}" method="POST" class="modal-content" data-exchange-rates-save data-async-files-hint="false">
            @csrf
            <div class="modal-header tw:flex tw:items-center tw:justify-between tw:gap-3">
                <h2 class="modal-title tw:m-0 tw:truncate tw:text-ui-base tw:font-bold tw:text-on-surface" id="rateModalTitle">{{ __('admin.copy.add_effective_rate') }}</h2>
                <x-ui.icon-button icon="x" variant="ghost" size="sm" :label="__('admin.copy.close')" data-ui-modal-close />
            </div>
            <div class="ui-infor-dialog__commands" role="toolbar" aria-label="{{ __('table.record_dialog.toolbar_label') }}">
                <div class="ui-infor-dialog__commands-group">
                    <button type="submit" class="ui-ag-command ui-motion ui-focus-ring">
                        <x-ui.icon name="save" size="xs" aria-hidden="true" />
                        <span class="ui-ag-command__label tw:font-bold">{{ __('admin.copy.save_rate') }}</span>
                    </button>
                    <button type="button" class="ui-ag-command ui-motion ui-focus-ring" data-ui-modal-close>
                        <span class="ui-ag-command__label">{{ __('admin.copy.cancel') }}</span>
                    </button>
                </div>
            </div>
            <p class="ui-infor-dialog__help">{{ __('admin.copy.a_new_record_is_appended_existing_values_remain_unchanged') }}</p>
            <div class="modal-body tw:grid tw:gap-4">
                <x-ui.select name="currency" :label="__('admin.copy.currency')" :options="\App\Models\ExchangeRate::currencyOptions()" :value="old('currency')" required />
                <x-ui.input name="rate_to_idr" type="number" :label="__('admin.copy.rate_to_idr')" step="0.01" min="1" :placeholder="__('admin.copy.example_15500')" required />
                <x-ui.date-picker name="valid_from" :label="__('admin.copy.effective_date')" :value="old('valid_from', date('Y-m-d'))" required />
            </div>
            <div class="ui-infor-dialog__statusbar">
                <span>{{ __('admin.copy.exchange_rates') }}</span>
                <span class="ui-tabular-nums">IDR</span>
            </div>
        </form>
    </div>
</dialog>
@endsection

@if($activeTab === 'effective' && $errors->getBag('default')->any())
    @push('scripts')<script>document.addEventListener('DOMContentLoaded', () => window.AdasiModal?.getOrCreateInstance?.(document.getElementById('rateModal'))?.show());</script>@endpush
@endif
