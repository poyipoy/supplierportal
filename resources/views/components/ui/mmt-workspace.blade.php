@props([
    'id' => 'mmt-workspace',
    'satelliteId' => null,
    'masterLabel' => '',
    'satelliteTitle' => '',
    'satelliteEmptyTitle' => '',
    'satelliteEmpty' => '',
    // Kept for caller compatibility: the satellite now opens in a dialog, so there is no split to size.
    'masterFrameless' => false,
    'resizable' => false,
    'initialSplitRatio' => null,
    'initialOrientation' => 'vertical',
])

{{--
    MMT (Infor LN multi-main-table) as a record dialog: the master grid keeps the full page height and
    the satellite opens in a dialog from the grid toolbar ("Record Details", one checked row). The
    satellite container keeps its server-tabs contract, so `*.satellite` fragments load unchanged.
    Behaviour: resources/js/grid/adasi-ag-mmt-dialog.js.
--}}
@php
    $resolvedSatelliteId = $satelliteId ?: $id.'-satellite';
    $resolvedEmptyTitle = $satelliteEmptyTitle !== '' ? $satelliteEmptyTitle : ($satelliteTitle !== '' ? $satelliteTitle : __('common.states.empty'));
    $dialogId = $id.'-dialog';
    $dialogTitleId = $dialogId.'-title';
    $dialogTitle = $satelliteTitle !== '' ? $satelliteTitle : __('table.mmt_dialog.title');
@endphp

<div
    id="{{ $id }}"
    {{ $attributes->class(['ui-mmt-workspace ui-mmt-workspace--dialog tw:min-w-0']) }}
    data-mmt-workspace
    data-mmt-mode="dialog"
    data-mmt-satellite-target="#{{ $resolvedSatelliteId }}"
>
    <div class="tw:min-w-0" data-mmt-master-content @if ($masterLabel !== '') role="region" aria-label="{{ $masterLabel }}" @endif>
        @isset($masterToolbar)
            <div class="tw:border-b tw:border-outline-variant tw:px-4 tw:py-2.5">{{ $masterToolbar }}</div>
        @endisset
        {{ $header ?? $slot }}
    </div>

    <dialog
        id="{{ $dialogId }}"
        class="ui-native-dialog ui-mmt-dialog"
        aria-labelledby="{{ $dialogTitleId }}"
        data-mmt-dialog
    >
        <div class="modal-dialog">
            <div class="modal-content tw:rounded-ui-md tw:border tw:border-outline tw:bg-dialog tw:text-on-surface">
                <div class="modal-header tw:flex tw:items-center tw:justify-between tw:gap-3 tw:border-b tw:border-outline-variant tw:bg-surface-container tw:px-4 tw:py-3">
                    <div class="tw:flex tw:min-w-0 tw:items-center tw:gap-2">
                        <x-ui.icon name="layers" size="sm" class="tw:shrink-0 tw:text-primary" aria-hidden="true" />
                        <h2 id="{{ $dialogTitleId }}" class="modal-title tw:m-0 tw:truncate tw:text-ui-base tw:font-bold tw:text-on-surface">{{ $dialogTitle }}</h2>
                        <span
                            class="tw:hidden tw:inline-flex tw:items-center tw:rounded-ui-full tw:border tw:border-outline-variant tw:bg-surface tw:px-2.5 tw:py-0.5 tw:text-ui-xs tw:font-semibold tw:text-primary ui-tabular-nums"
                            data-mmt-active-ref
                            hidden
                        ></span>
                    </div>
                    <x-ui.icon-button icon="x" variant="ghost" size="sm" :label="__('table.mmt_dialog.close')" data-ui-modal-close />
                </div>

                <div class="ui-mmt-dialog__commands tw:flex tw:flex-wrap tw:items-center tw:justify-between tw:gap-2 tw:border-b tw:border-outline-variant tw:px-3 tw:py-1.5">
                    <div role="toolbar" aria-label="{{ __('table.mmt_dialog.toolbar_label') }}" class="tw:flex tw:flex-wrap tw:items-center tw:gap-1">
                        <button type="button" class="ui-ag-command ui-ag-command--icon ui-motion ui-focus-ring" aria-label="{{ __('table.mmt_dialog.previous') }}" data-ui-tooltip="{{ __('table.mmt_dialog.previous') }}" aria-disabled="true" data-mmt-prev>
                            <x-ui.icon name="chevron-up" size="sm" aria-hidden="true" />
                        </button>
                        <button type="button" class="ui-ag-command ui-ag-command--icon ui-motion ui-focus-ring" aria-label="{{ __('table.mmt_dialog.next') }}" data-ui-tooltip="{{ __('table.mmt_dialog.next') }}" aria-disabled="true" data-mmt-next>
                            <x-ui.icon name="chevron-down" size="sm" aria-hidden="true" />
                        </button>
                        <span class="ui-mmt-dialog__divider" aria-hidden="true"></span>
                        <button type="button" class="ui-ag-command ui-motion ui-focus-ring" aria-disabled="true" data-mmt-open-detail>
                            <x-ui.icon name="external-link" size="sm" aria-hidden="true" />
                            <span class="ui-ag-command__label">{{ __('table.mmt_dialog.open_detail') }}</span>
                        </button>
                        <div class="tw:inline-flex" data-mmt-actions-host>
                            <x-ui.grid-command-menu :id="$dialogId.'-actions'" :label="__('table.mmt_dialog.actions')" />
                        </div>
                    </div>
                    <button type="button" class="ui-ag-command ui-motion ui-focus-ring" data-ui-modal-close>
                        <span class="ui-ag-command__label tw:font-bold">{{ __('table.mmt_dialog.close') }}</span>
                    </button>
                </div>

                <div class="modal-body">
                    <div
                        id="{{ $resolvedSatelliteId }}"
                        class="tw:p-4"
                        data-server-tabs-container
                        data-mmt-satellite
                        aria-live="polite"
                    >
                        <div data-server-tabs-nav class="tw:mb-3 tw:empty:hidden">{{ $satelliteNav ?? '' }}</div>

                        <div data-server-tabs-content>
                            @isset($satellite)
                                {{ $satellite }}
                            @elseif ($satelliteEmpty !== '')
                                <x-ui.empty-state
                                    icon="mouse-pointer-click"
                                    :title="$resolvedEmptyTitle"
                                    :description="$satelliteEmpty"
                                    class="tw:py-6"
                                />
                            @endisset
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </dialog>
</div>
