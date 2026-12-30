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
        :eyebrow="__('supplier.copy.supplier_portal')"
        :description="__('dashboard.infor.supplier_import.description')"
    >
        <x-slot:actions>
            <nav class="ui-scorecard__period-group" aria-label="{{ __('scorecard.period_label') }}">
                @foreach(\App\Data\Scorecard\ScorecardPeriod::ALLOWED_MONTHS as $monthsOption)
                    <a
                        href="{{ route('supplier.dashboard', ['period' => $monthsOption]) }}"
                        class="ui-scorecard__period-link ui-focus-ring ui-tabular-nums"
                        @if($periodMonths === $monthsOption) aria-current="true" @endif
                    >{{ __('scorecard.period_short', ['months' => $monthsOption]) }}</a>
                @endforeach
            </nav>
            <x-ui.button :href="route('supplier.scorecard.show', ['period' => $periodMonths])" variant="outline" size="sm">
                <x-ui.icon name="award" size="sm" />
                <span>{{ __('scorecard.detail_link') }}</span>
            </x-ui.button>
            <x-ui.button :href="route('supplier.conversations.index')" variant="outline" size="sm">
                <x-ui.icon name="message-square" size="sm" />
                <span>{{ __('supplier.copy.open_negotiations') }}</span>
            </x-ui.button>
        </x-slot:actions>
    </x-ui.infor-session-bar>

    @if($belumDirespons > 0)
        <x-ui.alert tone="warning" :title="__('supplier.copy.quotation_response_required')">
            <div class="tw:flex tw:flex-col tw:gap-3 tw:sm:flex-row tw:sm:items-center tw:sm:justify-between">
                <span>{{ trans_choice('supplier.audit_ui.quotation_opportunities', $belumDirespons, ['count' => $belumDirespons]) }}</span>
                <x-ui.button :href="route('supplier.quotations.index')" size="sm">
                    <span>{{ __('supplier.copy.view_opportunities') }}</span>
                    <x-slot:trailing><x-ui.icon name="arrow-right" size="sm" /></x-slot:trailing>
                </x-ui.button>
            </div>
        </x-ui.alert>
    @endif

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
