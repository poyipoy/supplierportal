@extends('layouts.app')
@section('title', __('maintenance.page.browser_title'))
@section('page-title', __('maintenance.page.title'))

@php
    use App\Models\MaintenanceRecord;
    use App\Support\BusinessTime;
    use App\Support\StatusHelper;

    $displayStatus = $record->displayStatus($now);
    $isDeleted = $record->trashed();
    $isEffective = ! $isDeleted && $record->isEffective($now);
    $canActivate = ! $isDeleted && ! $isEffective && in_array($record->status, [MaintenanceRecord::STATUS_DRAFT, MaintenanceRecord::STATUS_SCHEDULED], true);
    $notSet = __('maintenance.table.not_set');
    $preview = [[
        'title' => $record->title,
        'description' => $record->description,
        'starts_at' => $record->starts_at ? BusinessTime::format($record->starts_at) : $notSet,
        'estimated_end_at' => $record->estimated_end_at ? BusinessTime::format($record->estimated_end_at) : $notSet,
    ]];
    // Lifecycle rows split over the General (who/what) and Control (state changes) groups.
    $lifecycleGeneral = [
        ['maintenance.fields.type', __('maintenance.types.'.$record->type)],
        ['maintenance.fields.created', BusinessTime::format($record->created_at)],
        ['maintenance.fields.created_by', $record->creator?->name ?? '—'],
    ];
    $lifecycleControl = [
        ['maintenance.fields.last_updated', BusinessTime::format($record->updated_at)],
        ['maintenance.fields.updated_by', $record->updater?->name ?? '—'],
        ['maintenance.fields.completed', $record->completed_at ? BusinessTime::format($record->completed_at) : '—'],
        ['maintenance.fields.deleted', $record->deleted_at ? BusinessTime::format($record->deleted_at) : '—'],
    ];
    $isGlobal = $record->isGlobal();
    $bottomTabs = $isGlobal ? [] : [
        ['id' => 'maintenance-modules', 'label' => __('maintenance.detail.modules'), 'icon' => 'layers', 'count' => $record->modules->count()],
    ];
@endphp

@section('content')
<x-ui.record-workspace
    id="maintenance-ws"
    storage-key="admin.maintenance"
    :variant="$isGlobal ? 'single' : 'split'"
    :bottom-tabs="$bottomTabs"
    bottom-active="maintenance-modules"
    data-maintenance-detail="{{ $displayStatus }}"
>
    <x-slot:header>
        <x-ui.page-header
            variant="toolbar"
            menu-id="admin-maintenance-menu"
            :title="$record->title"
            :eyebrow="__('maintenance.page.detail_eyebrow')"
            :description="__('maintenance.types.'.$record->type)"
            :record-nav="$recordNav ?? null"
        >
            <x-slot:status>
                <x-ui.status-chip :tone="StatusHelper::maintenanceTone($displayStatus)">{{ StatusHelper::maintenanceLabel($displayStatus) }}</x-ui.status-chip>
            </x-slot:status>
            @unless($isDeleted)
                {{-- Delete is destructive and rare: it lives in the overflow menu; its form sits outside the toolbar. --}}
                <x-slot:menu>
                    <li role="none">
                        <button type="submit" form="maintenance-delete-form" role="menuitem" class="dropdown-item ui-ag-command-item"
                            data-maintenance-confirm data-confirm-danger="1"
                            data-confirm-title="{{ __('maintenance.confirm.delete_title') }}"
                            data-confirm-text="{{ __('maintenance.confirm.delete_text') }}"
                            data-confirm-label="{{ __('maintenance.confirm.delete_confirm') }}"
                            data-confirm-cancel="{{ __('maintenance.confirm.cancel') }}">
                            <x-ui.icon name="trash-2" size="xs" aria-hidden="true" />
                            <span class="ui-ag-command-item__label">{{ __('maintenance.actions.delete') }}</span>
                        </button>
                    </li>
                </x-slot:menu>
            @endunless
            <x-slot:actions>
                <x-ui.button :href="route('admin.maintenance.index')" variant="outline" size="sm"><x-ui.icon name="arrow-left" size="sm" /> {{ __('maintenance.page.back') }}</x-ui.button>
                @unless($isDeleted)
                    <x-ui.button :href="route('admin.maintenance.edit', $record)" variant="outline" size="sm"><x-ui.icon name="pencil-line" size="sm" /> {{ __('maintenance.actions.edit') }}</x-ui.button>
                @endunless
                @if($canActivate)
                    <form method="POST" action="{{ route('admin.maintenance.activate', $record) }}" class="tw:m-0">
                        @csrf
                        <x-ui.button type="submit" size="sm" data-maintenance-confirm
                            :data-confirm-title="__('maintenance.confirm.activate_title')"
                            :data-confirm-text="__('maintenance.confirm.activate_text')"
                            :data-confirm-label="__('maintenance.confirm.activate_confirm')"
                            :data-confirm-cancel="__('maintenance.confirm.cancel')"><x-ui.icon name="play" size="sm" /> {{ __('maintenance.actions.activate_now') }}</x-ui.button>
                    </form>
                @elseif($isEffective)
                    <form method="POST" action="{{ route('admin.maintenance.deactivate', $record) }}" class="tw:m-0">
                        @csrf
                        <x-ui.button type="submit" size="sm" data-maintenance-confirm
                            :data-confirm-title="__('maintenance.confirm.deactivate_title')"
                            :data-confirm-text="__('maintenance.confirm.deactivate_text')"
                            :data-confirm-label="__('maintenance.confirm.deactivate_confirm')"
                            :data-confirm-cancel="__('maintenance.confirm.cancel')"><x-ui.icon name="circle-stop" size="sm" /> {{ __('maintenance.actions.deactivate') }}</x-ui.button>
                    </form>
                @endif
            </x-slot:actions>
        </x-ui.page-header>
    </x-slot:header>

    @unless($isDeleted)
        <form id="maintenance-delete-form" method="POST" action="{{ route('admin.maintenance.destroy', $record) }}" class="tw:hidden">
            @csrf
            @method('DELETE')
        </form>
    @endunless

    @if($isDeleted)
        <x-ui.alert tone="info">{{ __('maintenance.detail.deleted_notice', ['time' => BusinessTime::format($record->deleted_at)]) }}</x-ui.alert>
    @elseif($displayStatus === MaintenanceRecord::DISPLAY_OVERDUE)
        <x-ui.alert tone="warning">{{ __('maintenance.detail.overdue_notice') }}</x-ui.alert>
    @elseif($record->status === MaintenanceRecord::STATUS_COMPLETED)
        <x-ui.alert tone="info">{{ __('maintenance.detail.completed_notice') }}</x-ui.alert>
    @endif

    <x-ui.record-columns :count="3">
        <x-ui.record-fields :title="__('maintenance.detail.lifecycle')">
            @foreach($lifecycleGeneral as [$lifecycleLabel, $lifecycleValue])
                <x-ui.record-field :label="__($lifecycleLabel)" :value="$lifecycleValue" :numeric="true" />
            @endforeach
            @if($isGlobal)
                <x-ui.record-field :label="__('maintenance.table.coverage')" :value="__('maintenance.detail.global_coverage')" :wide="true" />
            @endif
        </x-ui.record-fields>

        <x-ui.record-fields :title="__('common.record_workspace.group_control')">
            <x-ui.record-field :label="__('maintenance.table.status')">
                <x-ui.status-chip :tone="StatusHelper::maintenanceTone($displayStatus)">{{ StatusHelper::maintenanceLabel($displayStatus) }}</x-ui.status-chip>
            </x-ui.record-field>
            @foreach($lifecycleControl as [$lifecycleLabel, $lifecycleValue])
                <x-ui.record-field :label="__($lifecycleLabel)" :value="$lifecycleValue" :numeric="true" />
            @endforeach
        </x-ui.record-fields>

        <x-ui.record-fields :title="__('common.record_workspace.group_text')">
            <x-ui.record-field :label="__('maintenance.detail.notice')" :wide="true">
                @include('maintenance._notices', ['notices' => $preview, 'headingTag' => 'h3'])
            </x-ui.record-field>
        </x-ui.record-fields>
    </x-ui.record-columns>

    @unless($isGlobal)
        <x-slot:bottom>
            <x-ui.record-pane id="maintenance-modules" :active="true">
                <x-ui.data-table>
                    <div class="ui-data-table__scroll tw:overflow-x-auto">
                        <table class="ui-table tw:align-middle tw:m-0 tw:w-full tw:text-ui-sm" data-maintenance-modules-table>
                            <caption class="tw:sr-only">{{ __('maintenance.detail.modules') }}</caption>
                            <thead>
                                <tr>
                                    <th scope="col">{{ __('maintenance.detail.module') }}</th>
                                    <th scope="col">{{ __('maintenance.detail.module_status') }}</th>
                                    <th scope="col">{{ __('maintenance.detail.other_blockers') }}</th>
                                    <th scope="col" class="tw:text-end">{{ __('maintenance.table.actions') }}</th>
                                </tr>
                            </thead>
                            <tbody>
                                @foreach($record->modules as $moduleRow)
                                    @php
                                        $blockers = $otherBlockers[$moduleRow->module_key] ?? collect();
                                        $rowBlocking = $isEffective && $moduleRow->deactivated_at === null;
                                    @endphp
                                    <tr data-maintenance-module="{{ $moduleRow->module_key }}">
                                        <td class="ui-col-data-name">
                                            <span class="tw:font-semibold tw:text-on-surface">{{ $registry->label($moduleRow->module_key) }}</span>
                                            <span class="tw:block tw:text-ui-xs tw:text-on-surface-variant">{{ $registry->scopeLabel((string) $registry->scopeOf($moduleRow->module_key)) }}</span>
                                        </td>
                                        <td class="tw:whitespace-nowrap">
                                            @if($rowBlocking)
                                                <x-ui.status-chip tone="warning">{{ __('maintenance.detail.blocking') }}</x-ui.status-chip>
                                            @elseif($moduleRow->deactivated_at)
                                                <span class="ui-tabular-nums">{{ __('maintenance.detail.released_at', ['time' => BusinessTime::format($moduleRow->deactivated_at)]) }}</span>
                                            @elseif(! $isDeleted && in_array($record->status, [MaintenanceRecord::STATUS_DRAFT, MaintenanceRecord::STATUS_SCHEDULED], true))
                                                {{ __('maintenance.detail.planned') }}
                                            @else
                                                {{ __('maintenance.detail.not_blocking') }}
                                            @endif
                                        </td>
                                        <td>
                                            @if($blockers->isEmpty())
                                                <span class="tw:text-on-surface-variant">{{ __('maintenance.detail.none') }}</span>
                                            @else
                                                <ul class="tw:m-0 tw:list-none tw:p-0" data-maintenance-other-blockers>
                                                    @foreach($blockers as $blocker)
                                                        <li class="tw:flex tw:items-center tw:gap-1.5">
                                                            <x-ui.icon name="triangle-alert" size="xs" class="tw:shrink-0 tw:text-warning" />
                                                            <a href="{{ route('admin.maintenance.show', $blocker) }}" class="tw:text-on-surface tw:underline-offset-2 tw:hover:underline">{{ $blocker->title }}</a>
                                                            <span class="tw:text-ui-xs tw:text-on-surface-variant">({{ __('maintenance.types.'.$blocker->type) }})</span>
                                                        </li>
                                                    @endforeach
                                                </ul>
                                            @endif
                                        </td>
                                        <td class="tw:text-end">
                                            @if($rowBlocking)
                                                <form method="POST" action="{{ route('admin.maintenance.modules.deactivate', [$record, $moduleRow->module_key]) }}" class="tw:m-0">
                                                    @csrf
                                                    <x-ui.button type="submit" variant="outline" size="sm" data-maintenance-confirm
                                                        :data-confirm-title="__('maintenance.confirm.module_title', ['module' => $registry->label($moduleRow->module_key)])"
                                                        :data-confirm-text="__('maintenance.confirm.module_text')"
                                                        :data-confirm-label="__('maintenance.confirm.module_confirm')"
                                                        :data-confirm-cancel="__('maintenance.confirm.cancel')">{{ __('maintenance.actions.deactivate_module') }}</x-ui.button>
                                                </form>
                                            @endif
                                        </td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                </x-ui.data-table>
            </x-ui.record-pane>
        </x-slot:bottom>
    @endunless
</x-ui.record-workspace>

@include('admin.maintenance._confirm-script')
@endsection
