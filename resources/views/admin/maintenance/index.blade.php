@extends('layouts.app')
@section('title', __('maintenance.page.browser_title'))
@section('page-title', __('maintenance.page.title'))

@php
    use App\Models\MaintenanceRecord;

    $queue = [
        [MaintenanceRecord::STATUS_SCHEDULED, 'maintenance.summary.scheduled', 'calendar-clock'],
        [MaintenanceRecord::DISPLAY_OVERDUE, 'maintenance.summary.overdue', 'triangle-alert'],
        [MaintenanceRecord::STATUS_DRAFT, 'maintenance.summary.drafts', 'file-pen'],
    ];
@endphp

@section('content')
<div class="tw:grid tw:gap-4">
    <x-ui.grid-page-title :title="__('maintenance.page.title')" />

    <x-ui.card
        :title="__('maintenance.summary.title')"
        :description="__('maintenance.summary.description')"
        data-maintenance-summary
    >
        <div class="tw:grid tw:gap-5 tw:lg:grid-cols-3">
            <div class="tw:grid tw:content-start tw:gap-4 tw:lg:col-span-2">
                @if($globalRecords->isNotEmpty())
                    <x-ui.alert tone="warning" data-maintenance-global-active>
                        <p class="tw:m-0 tw:font-semibold">{{ __('maintenance.summary.global_active') }}</p>
                        <ul class="tw:m-0 tw:mt-1 tw:ps-4">
                            @foreach($globalRecords as $globalRecord)
                                <li><a href="{{ route('admin.maintenance.show', $globalRecord) }}" class="tw:font-semibold tw:text-inherit tw:underline">{{ $globalRecord->title }}</a></li>
                            @endforeach
                        </ul>
                    </x-ui.alert>
                @else
                    <p class="tw:m-0 tw:flex tw:items-center tw:gap-2 tw:text-ui-sm tw:text-on-surface">
                        <x-ui.icon name="circle-check" size="sm" class="tw:shrink-0 tw:text-success" /> {{ __('maintenance.summary.no_global') }}
                    </p>
                @endif

                <div>
                    <h3 class="tw:m-0 tw:text-ui-sm tw:font-semibold tw:text-on-surface">{{ __('maintenance.summary.blocked_modules') }}</h3>
                    @if($blockedModules === [])
                        <p class="tw:m-0 tw:mt-1 tw:text-ui-sm tw:text-on-surface-variant">{{ __('maintenance.summary.no_blocked_modules') }}</p>
                    @else
                        <ul class="tw:m-0 tw:mt-2 tw:grid tw:list-none tw:gap-2 tw:p-0 tw:sm:grid-cols-2" data-maintenance-blocked-modules>
                            @foreach($blockedModules as $moduleKey => $holders)
                                <li class="tw:flex tw:items-start tw:justify-between tw:gap-3 tw:rounded-ui-sm tw:border tw:border-outline-variant tw:px-3 tw:py-2">
                                    <span class="tw:min-w-0">
                                        <a href="{{ route('admin.maintenance.index', ['module' => $moduleKey]) }}" class="tw:font-semibold tw:text-on-surface tw:underline-offset-2 tw:hover:underline">{{ $registry->label($moduleKey) }}</a>
                                        <span class="tw:block tw:text-ui-xs tw:text-on-surface-variant">{{ $registry->scopeLabel((string) $registry->scopeOf($moduleKey)) }}</span>
                                    </span>
                                    <span class="tw:shrink-0 tw:text-ui-xs tw:text-on-surface-variant ui-tabular-nums">{{ trans_choice('maintenance.summary.held_by', $holders, ['count' => $holders]) }}</span>
                                </li>
                            @endforeach
                        </ul>
                    @endif
                </div>
            </div>

            <div class="tw:grid tw:content-start tw:gap-2 tw:border-outline-variant tw:lg:border-s tw:lg:ps-5">
                <h3 class="tw:m-0 tw:text-ui-sm tw:font-semibold tw:text-on-surface">{{ __('maintenance.summary.queue') }}</h3>
                <ul class="tw:m-0 tw:grid tw:list-none tw:gap-1 tw:p-0">
                    @foreach($queue as [$queueStatus, $queueLabel, $queueIcon])
                        <li>
                            <a href="{{ route('admin.maintenance.index', ['status' => $queueStatus]) }}" class="ui-focus-ring ui-motion tw:flex tw:min-h-10 tw:items-center tw:justify-between tw:gap-3 tw:rounded-ui-sm tw:px-2 tw:text-ui-sm tw:text-on-surface tw:no-underline tw:hover:bg-surface-container">
                                <span class="tw:flex tw:items-center tw:gap-2"><x-ui.icon :name="$queueIcon" size="sm" class="tw:text-on-surface-variant" /> {{ __($queueLabel) }}</span>
                                <span @class(['tw:font-semibold ui-tabular-nums', 'tw:text-error' => $queueStatus === MaintenanceRecord::DISPLAY_OVERDUE && $counts[$queueStatus] > 0])>{{ $counts[$queueStatus] }}</span>
                            </a>
                        </li>
                    @endforeach
                </ul>
            </div>
        </div>
    </x-ui.card>

    <x-ui.ag-grid
        id="maintenanceRecordsGrid"
        variant="index"
        table-key="admin.maintenance"
        drill-action="detail"
        :title="__('maintenance.table.title')"
        :data-url="route('admin.maintenance.grid-data')"
        :views-endpoint="$tableViewPayload['views_endpoint']"
        :initial-view="$tableViewPayload['initial_view']"
        :saved-views="$tableViewPayload['saved_views']"
        :can-share-team-views="$tableViewPayload['can_share_team_views']"
        :columns="$gridColumns"
        :page-size="$pageSize"
        :initial-search="$initialSearch"
        :initial-filters="$initialFilters"
        :scope-chips="$scopeChips"
        :empty-title="__('maintenance.table.empty_title')"
        :empty-description="__('maintenance.table.empty_description')"
        command-bar
        searchable
        :search-placeholder="__('table.search.maintenance_placeholder')"
        :search-label="__('table.search.maintenance_label')"
    >
        <x-slot:create>
            <x-ui.grid-command
                create
                :href="route('admin.maintenance.create')"
                :aria-label="__('table.toolbar.new').': '.__('maintenance.actions.create')"
            />
        </x-slot:create>
        <x-slot:help>{{ __('maintenance.page.description') }}</x-slot:help>
    </x-ui.ag-grid>
</div>
@endsection
