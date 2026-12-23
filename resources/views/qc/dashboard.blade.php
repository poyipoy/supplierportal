@extends('layouts.app')

@section('title', __('qc.copy.qc_dashboard_adasi_portal'))
@section('page-title', __('qc.copy.quality_control_dashboard'))

@section('content')
<div @class(['tw:grid', 'tw:gap-4' => ! \App\Support\Ui\Surface::flush()])>
    <x-ui.grid-page-title :title="__('qc.copy.quality_control_dashboard')" />

    @if(\App\Support\Ui\Surface::flush())
        {{-- Infor LN role dashboard: figures on top, a splitter, the inspection lists filling the rest. --}}
        <x-ui.workbench-360
            id="qcDashboard360"
            :company-bar="false"
            :default-ratio="40"
            grid-id="qcDashboardWaitingGrid"
            :splitter-label="__('qc.dashboard.resize')"
            class="ui-qc-dashboard"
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

@push('scripts')
@if($totalInspections > 0)
<script src="https://cdn.jsdelivr.net/npm/chart.js@4.5.1/dist/chart.umd.min.js" integrity="sha384-jb8JQMbMoBUzgWatfe6COACi2ljcDdZQ2OxczGA3bGNeWe+6DChMTBJemed7ZnvJ" crossorigin="anonymous"></script>
<script>
    // Runs after the deferred app module, so AdasiChart (tokens, scales, a11y plugin) is ready.
    document.addEventListener('DOMContentLoaded', function() {
        const trendCanvas = document.getElementById('trendChart');
        if (!trendCanvas || !window.AdasiChart) return;
        const chart = window.AdasiChart;
        const scales = chart.getScales({ yMaxTicks: 4, yBeginAtZero: true });
        scales.y.ticks.precision = 0;

        new Chart(trendCanvas, {
            type: 'line',
            data: {
                labels: @json(array_column($trendData, 'label')),
                datasets: [
                    {
                        label: @json(\App\Support\StatusHelper::qcLabel('ok')),
                        data: @json(array_column($trendData, 'ok')),
                        ...chart.lineDataset({ color: chart.color('ok'), pointStyle: 'circle', borderDash: [] }),
                    },
                    {
                        label: @json(\App\Support\StatusHelper::qcLabel('ng')),
                        data: @json(array_column($trendData, 'ng')),
                        ...chart.lineDataset({ color: chart.color('ng'), pointStyle: 'triangle', borderDash: [6, 4] }),
                    },
                ],
            },
            options: {
                interaction: { mode: 'index', intersect: false },
                plugins: {
                    // Beside the lines: below them it would take half of this short plot.
                    legend: chart.getLegend({ position: 'right', labels: { padding: 8 } }),
                    tooltip: chart.getTooltip({
                        callbacks: {
                            label: (ctx) => ' ' + ctx.dataset.label + ': ' + chart.formatNumber(ctx.parsed.y),
                        },
                    }),
                },
                scales,
            },
        });
    });
</script>
@endif
@endpush
