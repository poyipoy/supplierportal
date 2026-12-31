@extends('layouts.app')

@section('title', __('supplier.copy.supplier_dashboard_adasi_portal'))
@section('page-title', __('supplier.copy.supplier_dashboard'))

@section('content')
@php
    $periodMonths = $scorecard?->period->months ?? \App\Data\Scorecard\ScorecardPeriod::DEFAULT_MONTHS;
@endphp
<div @class(['tw:grid', 'tw:gap-4' => ! \App\Support\Ui\Surface::flush()])>
    <x-ui.infor-session-bar
        :title="__('supplier.copy.supplier_dashboard')"
        :description="__('dashboard.infor.supplier_import.description')"
    >
        <x-slot:actions>
            <span class="tw:text-ui-xs tw:text-on-surface-variant" id="supplierScorecardPeriodLabel">{{ __('scorecard.period_label') }}</span>
            <nav class="ui-scorecard__period-group" aria-labelledby="supplierScorecardPeriodLabel">
                @foreach(\App\Data\Scorecard\ScorecardPeriod::ALLOWED_MONTHS as $monthsOption)
                    <a
                        href="{{ route('supplier.dashboard', ['period' => $monthsOption]) }}"
                        class="ui-scorecard__period-link ui-focus-ring ui-tabular-nums"
                        @if($periodMonths === $monthsOption) aria-current="true" @endif
                    >{{ __('scorecard.period_short', ['months' => $monthsOption]) }}</a>
                @endforeach
            </nav>
            <x-ui.button :href="route('supplier.conversations.index')" variant="outline" size="sm">
                <x-ui.icon name="message-square" size="sm" />
                <span>{{ __('supplier.copy.open_negotiations') }}</span>
            </x-ui.button>
        </x-slot:actions>
    </x-ui.infor-session-bar>

    @if(\App\Support\Ui\Surface::flush())
        <x-ui.workbench-360
            id="supplierImportDashboard360"
            :company-bar="false"
            :default-ratio="48"
            :splitter-label="__('dashboard.infor.supplier_import.resize')"
            class="ui-infor-dashboard-360"
        >
            <x-slot:overview>@include('supplier._dashboard_overview')</x-slot:overview>
            @include('supplier._dashboard_queues')
        </x-ui.workbench-360>
    @else
        <x-ui.card>@include('supplier._dashboard_overview')</x-ui.card>
        <div class="tw:grid tw:gap-3">@include('supplier._dashboard_queues')</div>
    @endif
</div>
@endsection
