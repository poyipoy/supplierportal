@extends('layouts.app')
@section('title', __('purchasing.copy.purchasing_dashboard_adasi_portal'))
@section('page-title', __('purchasing.copy.purchasing_dashboard'))

@section('content')
<div @class(['tw:grid', 'tw:gap-4' => ! \App\Support\Ui\Surface::flush()])>
    <x-ui.infor-session-bar
        :title="__('purchasing.copy.purchasing_dashboard')"
        :eyebrow="__('purchasing.copy.operations_overview')"
        :description="__('dashboard.infor.purchasing.description')"
    >
        <x-slot:actions>
            <x-ui.button type="button" variant="outline" size="sm" data-ui-modal-open="#kursModal">
                <x-ui.icon name="square-pen" size="sm" />
                <span>{{ __('purchasing.copy.update_rate') }}</span>
            </x-ui.button>
            <x-ui.button :href="\App\Support\PurchasingNavigation::toRoute('purchasing.requisitions.create')" size="sm">
                <x-ui.icon name="plus-circle" size="sm" />
                <span>{{ __('purchasing.copy.create_requisition') }}</span>
            </x-ui.button>
        </x-slot:actions>
    </x-ui.infor-session-bar>

    @if(\App\Support\Ui\Surface::flush())
        {{-- Infor LN role dashboard: figures and AA analytics above the splitter, tabbed queues below. --}}
        <x-ui.workbench-360
            id="purchasingDashboard360"
            :company-bar="false"
            :default-ratio="50"
            :splitter-label="__('dashboard.infor.purchasing.resize')"
            class="ui-infor-dashboard-360"
        >
            <x-slot:overview>@include('purchasing._dashboard_overview')</x-slot:overview>
            @include('purchasing._dashboard_queues')
        </x-ui.workbench-360>
    @else
        <x-ui.card>@include('purchasing._dashboard_overview')</x-ui.card>
        <div class="tw:grid tw:gap-3">@include('purchasing._dashboard_queues')</div>
    @endif
</div>

{{-- Exchange Rate Update Modal --}}
<dialog class="ui-native-dialog" id="kursModal" aria-labelledby="purchasingKursModalTitle" closedby="any">
    <div class="modal-dialog modal-sm">
        <div class="modal-content">
            <form action="{{ route('purchasing.kurs.update') }}" method="POST">
                @csrf
                <div class="modal-header">
                    <h2 class="modal-title tw:text-ui-lg tw:font-bold" id="purchasingKursModalTitle">{{ __('purchasing.copy.update_exchange_rate') }}</h2>
                    <x-ui.icon-button icon="x" variant="ghost" size="sm" :label="__('purchasing.copy.close')" data-ui-modal-close />
                </div>
                <div class="modal-body">
                    <div class="tw:mb-3">
                        <label class="ui-label tw:text-ui-sm tw:font-semibold tw:text-on-surface" for="exchange-rate-currency">{{ __('purchasing.copy.currency') }}</label>
                        <select name="currency" id="exchange-rate-currency" class="ui-select ui-select--sm" required>
                            @foreach(\App\Models\ExchangeRate::currencyOptions() as $code => $label)
                                <option value="{{ $code }}">{{ $label }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div class="tw:mb-3">
                        <label class="ui-label tw:text-ui-sm tw:font-semibold tw:text-on-surface" for="exchange-rate-value">
                            {{ __('purchasing.copy.rate_to_idr') }}
                            <x-ui.icon name="info" class="tw:ms-1 tw:text-on-surface-variant" data-ui-tooltip="{{ __('purchasing.copy.new_exchange_rate_is_saved_as_a_new_historical_record_preserving_past_snapshots') }}" />
                        </label>
                        <input type="number" step="0.01" name="rate_to_idr" id="exchange-rate-value" class="ui-input ui-input--sm" required placeholder="16500">
                    </div>
                </div>
                <div class="modal-footer">
                    <x-ui.button type="button" variant="ghost" size="sm" data-ui-modal-close>{{ __('purchasing.copy.cancel') }}</x-ui.button>
                    <x-ui.button type="submit" variant="primary" size="sm"><x-ui.icon name="save" size="sm" /> {{ __('purchasing.copy.save_rate') }}</x-ui.button>
                </div>
            </form>
        </div>
    </div>
</dialog>
@endsection
