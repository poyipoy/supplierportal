@extends('layouts.app')

@section('title', $recordTitle.' - ADASI Portal')
@section('page-title', $recordTitle)

@section('content')
@php
    $isFlush = \App\Support\Ui\Surface::flush();
    $toolbarEmbedded = (bool) ($isWorkspaceEmbed ?? false);
    $recordIcons = [
        ['save-x', 'save_exit', 'e'],
        ['save', 'save', 's'],
        ['undo-2', 'revert', 'z'],
        ['file-plus', 'new_record', 'c'],
        ['copy-plus', 'duplicate', 'd'],
        ['trash-2', 'delete', 'Del'],
    ];
    $navButtons = [
        ['first', 'chevron-first', __('table.toolbar.first_records')],
        ['previous', 'chevron-left', __('navigation.record_nav.previous_hint')],
        ['next', 'chevron-right', __('navigation.record_nav.next_hint')],
        ['last', 'chevron-last', __('table.toolbar.last_records')],
    ];
@endphp

<x-ui.record-workspace
    id="grid-record-detail-ws"
    storage-key="grid.record_detail"
    variant="single"
    data-grid-record-detail
    :data-record-job="$recordJob"
>
    <x-slot:header>
        <header @class([
            'ui-page-header ui-flush-edge',
            'ui-record-toolbar' => $isFlush,
            'tw:flex tw:flex-wrap tw:items-center tw:justify-between tw:gap-3 tw:border-b tw:border-outline-variant tw:pb-3' => ! $isFlush,
        ]) data-record-toolbar>
            <div @class(['ui-record-toolbar__title', 'tw:sr-only' => $toolbarEmbedded && $isFlush])>
                <h1 class="tw:m-0 tw:text-ui-base tw:font-bold tw:text-on-surface" data-record-detail-title>{{ $recordTitle }}</h1>
            </div>

            <div class="ui-ag-commands ui-record-toolbar__bar" role="toolbar" aria-label="{{ __('table.toolbar.commands') }}">
                <div class="ui-ag-commands__group" data-command-group="record">
                    @foreach($recordIcons as [$icon, $key, $hint])
                        <button type="button" class="ui-ag-command ui-ag-command--icon ui-motion ui-focus-ring" aria-label="{{ __('table.toolbar.'.$key) }}" aria-disabled="true" data-ui-tooltip="{{ __('table.toolbar.'.$key) }} ({{ $hint }})">
                            <x-ui.icon :name="$icon" size="sm" aria-hidden="true" />
                        </button>
                    @endforeach
                </div>

                <nav class="ui-ag-commands__group ui-record-nav" aria-label="{{ __('navigation.record_nav.label') }}" data-command-group="navigate">
                    @foreach($navButtons as [$dir, $icon, $label])
                        @if($dir === 'next')
                            <span
                                class="ui-record-nav__counter ui-tabular-nums"
                                data-record-detail-counter
                                data-template="{{ __('navigation.record_nav.position', ['position' => ':current', 'total' => ':total']) }}"
                            ></span>
                        @endif
                        <button
                            type="button"
                            class="ui-ag-command ui-ag-command--icon ui-record-nav__btn ui-record-nav__btn--{{ $dir }} ui-motion ui-focus-ring"
                            data-record-detail-nav="{{ $dir }}"
                            aria-disabled="true"
                            aria-label="{{ $label }}"
                            data-ui-tooltip="{{ $label }}"
                        >
                            <x-ui.icon :name="$icon" size="sm" aria-hidden="true" />
                        </button>
                    @endforeach
                </nav>

                <div class="ui-ag-commands__group ui-record-toolbar__process" data-command-group="process">
                    <x-ui.button type="button" variant="outline" size="sm" data-record-detail-back>
                        <x-ui.icon name="arrow-left" size="sm" />
                        <span>{{ __('table.record_detail.back') }}</span>
                    </x-ui.button>
                    <x-ui.button href="#" variant="primary" size="sm" data-record-detail-open-full hidden>
                        <x-ui.icon name="external-link" size="sm" />
                        <span>{{ __('table.record_detail.open_full') }}</span>
                    </x-ui.button>
                </div>
            </div>
        </header>

        <aside class="ui-record-line-context" data-record-detail-context-bar hidden>
            <div class="ui-record-line-context__item" data-record-detail-parent-wrap>
                <span class="ui-record-line-context__label">{{ __('table.record_detail.source') }}:</span>
                <span class="ui-record-line-context__value" data-record-detail-parent></span>
            </div>
            <div class="ui-record-line-context__item">
                <span class="ui-record-line-context__label">{{ __('table.record_detail.position_label') }}:</span>
                <span class="ui-record-line-context__badge ui-tabular-nums" data-record-detail-position-box></span>
            </div>
            <div class="ui-record-line-context__item">
                <span class="ui-record-line-context__label">{{ __('table.record_detail.record') }}:</span>
                <span class="ui-record-line-context__value tw:font-bold" data-record-detail-context></span>
            </div>
        </aside>
    </x-slot:header>

    <p class="tw:m-0 tw:py-10 tw:text-center tw:text-ui-sm tw:text-on-surface-variant" role="status" data-record-detail-loading>
        {{ __('table.states.loading') }}
    </p>

    <div data-record-detail-expired hidden>
        <x-ui.alert tone="warning">{{ __('table.record_detail.expired') }}</x-ui.alert>
    </div>

    <div class="tw:grid tw:min-w-0 tw:grid-cols-1 tw:gap-4" data-record-detail-body hidden>
        <div class="ui-record-columns ui-record-columns--2" data-record-detail-columns>
            <div class="ui-record-group">
                <h2 class="ui-record-group__title">{{ __('table.record_detail.group_general') }}</h2>
                <dl class="ui-record-fields" data-record-detail-general-fields></dl>
            </div>
            <div class="ui-record-group" data-record-detail-secondary-group>
                <h2 class="ui-record-group__title">{{ __('table.record_detail.group_details') }}</h2>
                <dl class="ui-record-fields" data-record-detail-secondary-fields></dl>
            </div>
        </div>
    </div>

    <p class="tw:sr-only" aria-live="polite" data-record-detail-live></p>
</x-ui.record-workspace>
@endsection
