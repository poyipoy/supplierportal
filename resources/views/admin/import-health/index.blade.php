@extends('layouts.app')
@section('title', __('local_procurement.health.title'))
@section('page-title', __('local_procurement.health.title'))

@php
    use App\Support\BusinessTime;

    $queue = $health['queue'];
    $count = fn ($value) => $regionalFormatter->number(number_format((float) $value, 0, '.', ','), 'international');
    $decimal = fn ($value) => $value === null ? '—' : $regionalFormatter->number(number_format((float) $value, 1, '.', ','), 'international');
    $duration = function (?float $seconds) use ($count, $decimal): string {
        if ($seconds === null) {
            return '—';
        }

        return $seconds >= 60 ? __('local_procurement.health.minutes', ['count' => $decimal($seconds / 60)]) : __('local_procurement.health.seconds', ['count' => $decimal($seconds)]);
    };
    $stageCell = function (?array $metrics) use ($duration, $count): string {
        if (! $metrics) {
            return '—';
        }
        $parts = [$duration($metrics['seconds'] ?? null)];
        if (($metrics['rows_per_second'] ?? null) !== null && ($metrics['rows'] ?? 0) > 0) {
            $parts[] = __('local_procurement.health.rate', ['count' => $count($metrics['rows_per_second'])]);
        }
        if (($metrics['cpu_percent'] ?? null) !== null) {
            $parts[] = __('local_procurement.health.cpu', ['count' => $count($metrics['cpu_percent'])]);
        }

        return implode(' · ', $parts);
    };
@endphp

@section('content')
<div class="tw:grid tw:gap-4" data-import-health>
    <x-ui.page-header :title="__('local_procurement.health.title')" :description="__('local_procurement.health.description')">
        <x-slot:status>
            <x-ui.status-chip :tone="$queue['alert'] ? 'warning' : 'success'">{{ __($queue['alert'] ? 'local_procurement.health.attention' : 'local_procurement.health.normal') }}</x-ui.status-chip>
        </x-slot:status>
        <x-slot:actions>
            <x-ui.button :href="route('admin.import-health.index')" variant="outline" size="sm"><x-ui.icon name="refresh-cw" size="sm" /> {{ __('local_procurement.health.refresh') }}</x-ui.button>
        </x-slot:actions>
    </x-ui.page-header>

    <div class="tw:grid tw:gap-4 tw:lg:grid-cols-3">
        <x-ui.data-table :title="__('local_procurement.health.queue_title')" :description="__('local_procurement.health.queue_help', ['limit' => $count($queue['limit'])])">
            <table class="ui-table tw:m-0 tw:w-full tw:text-ui-sm" data-import-health-queue>
                <tbody>
                    @foreach($queue['statuses'] as $status => $imports)
                        <tr><th scope="row">{{ __('js.local_import.status.'.$status) }}</th><td class="ui-tabular-nums tw:text-end">{{ $count($imports) }}</td></tr>
                    @endforeach
                    <tr><th scope="row">{{ __('local_procurement.health.oldest_wait') }}</th><td class="ui-tabular-nums tw:text-end">{{ $duration($queue['oldest_seconds']) }}</td></tr>
                    <tr><th scope="row">{{ __('local_procurement.health.jobs') }}</th><td class="ui-tabular-nums tw:text-end">{{ $count($queue['jobs']) }} ({{ __('local_procurement.health.reserved', ['count' => $count($queue['reserved'])]) }})</td></tr>
                    <tr><th scope="row">{{ __('local_procurement.health.oldest_job') }}</th><td class="ui-tabular-nums tw:text-end">{{ $duration($queue['oldest_job_seconds']) }}</td></tr>
                    <tr><th scope="row">{{ __('local_procurement.health.failed_24h') }}</th><td class="ui-tabular-nums tw:text-end">{{ $count($queue['failed_24h']) }}</td></tr>
                </tbody>
            </table>
        </x-ui.data-table>

        <x-ui.data-table :title="__('local_procurement.health.outcomes_title')" :description="__('local_procurement.health.outcomes_help')">
            <table class="ui-table tw:m-0 tw:w-full tw:text-ui-sm" data-import-health-outcomes>
                <tbody>
                    @foreach($health['outcomes'] as $status => $imports)
                        <tr><th scope="row">{{ __('js.local_import.status.'.$status) }}</th><td class="ui-tabular-nums tw:text-end">{{ $count($imports) }}</td></tr>
                    @endforeach
                </tbody>
            </table>
        </x-ui.data-table>

        <x-ui.data-table :title="__('local_procurement.health.switches_title')" :description="__('local_procurement.health.switches_help')">
            <table class="ui-table tw:m-0 tw:w-full tw:text-ui-sm" data-import-health-switches>
                <tbody>
                    @foreach($health['switches'] as $switch => $enabled)
                        <tr>
                            <th scope="row">{{ __('local_procurement.health.switch.'.$switch) }}</th>
                            <td class="tw:text-end"><x-ui.status-chip :tone="$enabled ? 'info' : 'neutral'">{{ __($enabled ? 'local_procurement.health.on' : 'local_procurement.health.off') }}</x-ui.status-chip></td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </x-ui.data-table>
    </div>

    <x-ui.data-table :title="__('local_procurement.health.recent_title')" :description="__('local_procurement.health.recent_help')" :empty="$health['recent'] === []">
        <table class="ui-table tw:m-0 tw:w-full tw:text-ui-sm" data-import-health-recent>
            <thead>
                <tr>
                    <th scope="col">{{ __('local_procurement.health.updated') }}</th>
                    <th scope="col">{{ __('local_procurement.health.kind') }}</th>
                    <th scope="col">{{ __('local_procurement.large_import.status') }}</th>
                    <th scope="col" class="tw:text-end">{{ __('local_procurement.health.rows') }}</th>
                    <th scope="col">{{ __('local_procurement.health.queue_wait') }}</th>
                    @foreach(\App\Services\LocalInvoice\LocalProcurementImportMetrics::STAGES as $stage)
                        <th scope="col">{{ __('local_procurement.health.stage.'.$stage) }}</th>
                    @endforeach
                    <th scope="col" class="tw:text-end">{{ __('local_procurement.health.peak') }}</th>
                    <th scope="col">{{ __('local_procurement.health.flags') }}</th>
                </tr>
            </thead>
            <tbody>
                @forelse($health['recent'] as $import)
                    <tr>
                        <td class="ui-tabular-nums">{{ BusinessTime::format($import['updated_at']) }}</td>
                        <td>{{ $import['kind'] }}</td>
                        <td>{{ __('js.local_import.status.'.$import['status']) }}</td>
                        <td class="ui-tabular-nums tw:text-end">{{ $count($import['rows']) }}</td>
                        <td class="ui-tabular-nums">{{ $duration($import['stages']['read']['queue_wait_seconds'] ?? $import['stages']['commit']['queue_wait_seconds'] ?? null) }}</td>
                        @foreach(\App\Services\LocalInvoice\LocalProcurementImportMetrics::STAGES as $stage)
                            <td class="ui-tabular-nums">{{ $stageCell($import['stages'][$stage] ?? null) }}</td>
                        @endforeach
                        <td class="ui-tabular-nums tw:text-end">{{ collect($import['stages'])->max('peak_mb') !== null ? __('local_procurement.health.megabytes', ['count' => $count(collect($import['stages'])->max('peak_mb'))]) : '—' }}</td>
                        <td>
                            @forelse($import['flags'] as $flag)
                                <x-ui.status-chip tone="warning">{{ __('local_procurement.health.flag.'.$flag) }}</x-ui.status-chip>
                            @empty
                                —
                            @endforelse
                        </td>
                    </tr>
                @empty
                    <tr><td colspan="{{ 7 + count(\App\Services\LocalInvoice\LocalProcurementImportMetrics::STAGES) }}">{{ __('local_procurement.health.no_recent') }}</td></tr>
                @endforelse
            </tbody>
        </table>
    </x-ui.data-table>
</div>
@endsection
