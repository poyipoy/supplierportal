@extends('layouts.app')
@section('title', __('finance.dashboard.title'))
@section('page-title', __('finance.dashboard.heading'))

@section('content')
<div @class(['tw:grid', 'tw:gap-4' => ! \App\Support\Ui\Surface::flush()])>
    <x-ui.infor-session-bar
        :title="__('finance.dashboard.heading')"
        :description="__('dashboard.infor.finance.description')"
        :eyebrow="__('finance.labels.finance_ap')"
    >
        <x-slot:actions>
            <x-ui.button :href="route('finance.drp.supplier')" variant="outline" size="sm">
                <x-ui.icon name="wallet" size="sm" />
                <span>{{ __('navigation.drp_supplier') }}</span>
            </x-ui.button>
            <x-ui.button :href="route('finance.drp.ga')" variant="outline" size="sm">
                <x-ui.icon name="credit-card" size="sm" />
                <span>{{ __('navigation.drp_ga') }}</span>
            </x-ui.button>
            <x-ui.button :href="route('finance.invoices.index')" variant="primary" size="sm">
                <x-ui.icon name="list" size="sm" />
                <span>{{ __('local_invoice.list.title') }}</span>
            </x-ui.button>
        </x-slot:actions>
    </x-ui.infor-session-bar>

    @if(\App\Support\Ui\Surface::flush())
        {{-- Infor LN role dashboard: figure groups & analytics on top, splitter, tabbed queues below. --}}
        <x-ui.workbench-360
            id="financeDashboard360"
            :company-bar="false"
            :default-ratio="64"
            :splitter-label="__('dashboard.infor.finance.resize')"
            class="ui-infor-dashboard-360"
        >
            <x-slot:overview>@include('finance._dashboard_overview')</x-slot:overview>
            @include('finance._dashboard_queues')
        </x-ui.workbench-360>
    @else
        <x-ui.card>@include('finance._dashboard_overview')</x-ui.card>
        <div class="tw:grid tw:gap-3">@include('finance._dashboard_queues')</div>
    @endif
</div>
@endsection
