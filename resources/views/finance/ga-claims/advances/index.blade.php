@extends('layouts.app')
@section('title', __('ga.monitoring.title'))
@section('page-title', __('ga.monitoring.title'))

@section('content')
<div class="tw:grid tw:gap-6 tw:pb-12">
    <x-ui.page-header
        :title="__('ga.monitoring.title')"
        :description="__('ga.monitoring.description', ['days' => $alertDays])"
    >
        <x-slot:actions>
            <x-ui.button :href="route('finance.approval-settings.index')" variant="outline" size="sm">
                <x-slot:leading><x-ui.icon name="sliders-horizontal" size="sm" /></x-slot:leading>
                {{ __('ga.approval_settings.shortcut') }}
            </x-ui.button>
            {{-- Reads the live filters at export time, so the file always matches the table (queue included). --}}
            <x-export.advanced-modal
                :export-key="\App\Http\Controllers\Finance\AdvanceMonitoringController::EXPORT_KEY"
                :action="route('finance.ga-claims.advances.export')"
                :filter-selectors="[
                    'queue' => '#advance-monitoring-queue',
                    'q' => '#advance-monitoring-q',
                    'department' => '#advance-monitoring-department',
                    'category' => '#advance-monitoring-category',
                    'disbursed_from' => '#advance-monitoring-disbursed-from',
                    'disbursed_to' => '#advance-monitoring-disbursed-to',
                    'overdue' => '#advance-monitoring-overdue',
                ]"
            />
        </x-slot:actions>
    </x-ui.page-header>

    @if(session('success'))
        <x-ui.alert tone="success">{{ session('success') }}</x-ui.alert>
    @endif

    @if(session('error'))
        <x-ui.alert tone="error">{{ session('error') }}</x-ui.alert>
    @endif

    {{-- Server-navigated queue tabs (links + aria-current, not a WAI-ARIA tablist): only the table region below is swapped. --}}
    <div id="advanceMonitoringTabsContainer" class="tw:grid tw:min-w-0 tw:gap-6" data-server-tabs-container>
        <div class="tw:flex tw:max-w-full">
            <nav aria-label="{{ __('ga.monitoring.tabs.aria_label') }}" class="tw:flex tw:w-full tw:flex-wrap tw:items-center tw:gap-1.5 tw:rounded-ui-md tw:border tw:border-outline tw:bg-surface-container tw:p-1.5 tw:sm:inline-flex tw:sm:w-auto" data-server-tabs-nav>
                @include('finance.ga-claims.advances._tabs')
            </nav>
        </div>

        <div id="advanceMonitoringTabsContent" class="tw:grid tw:min-w-0 tw:max-w-full tw:gap-6" data-server-tabs-content>
            @include('finance.ga-claims.advances._content')
        </div>
    </div>
</div>
@endsection

@push('scripts')
<script>
    (function () {
        const containerSelector = '#advanceMonitoringTabsContainer';
        // Counts move as employees settle and Finance verifies, so cached fragments stay short-lived.
        const options = { cacheTtlMs: 30000 };

        const start = function () {
            if (typeof AdasiServerTabs === 'undefined') {
                return;
            }
            AdasiServerTabs.init(containerSelector, options);
        };

        if (typeof AdasiServerTabs !== 'undefined') {
            start();
        } else {
            document.addEventListener('DOMContentLoaded', start, { once: true });
        }
    })();
</script>
@endpush
