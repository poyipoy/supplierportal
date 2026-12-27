@extends('layouts.app')

@section('title', __('qc.copy.qc_dashboard_adasi_portal'))
@section('page-title', __('qc.copy.quality_control_dashboard'))

@section('content')
<div @class(['tw:grid', 'tw:gap-4' => ! \App\Support\Ui\Surface::flush()])>
    <x-ui.infor-session-bar
        :title="__('qc.copy.quality_control_dashboard')"
        :description="__('dashboard.infor.qc.description')"
    >
        <x-slot:actions>
            <x-ui.button :href="route('qc.inspections.index')" variant="outline" size="sm">
                <x-ui.icon name="clipboard-check" size="sm" />
                <span>{{ __('qc.copy.waiting_for_inspection') }}</span>
            </x-ui.button>
            <x-ui.button :href="route('qc.inspections.index', ['tab' => 'history'])" variant="outline" size="sm">
                <x-ui.icon name="history" size="sm" />
                <span>{{ __('qc.copy.view_full_history') }}</span>
            </x-ui.button>
        </x-slot:actions>
    </x-ui.infor-session-bar>

    @if(\App\Support\Ui\Surface::flush())
        {{-- Infor LN role dashboard: figures and AA analytics on top, a splitter, inspection lists below. --}}
        <x-ui.workbench-360
            id="qcDashboard360"
            :company-bar="false"
            :default-ratio="46"
            grid-id="qcDashboardWaitingGrid"
            :splitter-label="__('qc.dashboard.resize')"
            class="ui-qc-dashboard ui-infor-dashboard-360"
        >
            <x-slot:overview>@include('qc._dashboard_figures')</x-slot:overview>
            @include('qc._dashboard_lists')
        </x-ui.workbench-360>
    @else
        <x-ui.card>@include('qc._dashboard_figures')</x-ui.card>
        <div class="tw:grid tw:gap-3">@include('qc._dashboard_lists')</div>
    @endif
</div>
@endsection
