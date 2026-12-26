@extends('layouts.app')

@section('title', __('menu_access.page_title'))
@section('page-title', __('menu_access.page_title'))

@section('content')
<script type="application/json" id="menuAccessBootstrap">@json($bootstrap)</script>

<div
    class="ui-menu-access-shell ui-flush-edge"
    x-data="adminMenuAccess()"
    x-bind:style="rootStyle"
    data-page="admin-menu-access"
    aria-label="{{ __('menu_access.aria.workspace') }}"
>
    {{-- Infor LN Session Band & Command Bar --}}
    <x-ui.page-header
        :title="__('menu_access.page_title')"
        :description="__('menu_access.subtitle')"
    >
        <x-slot:status>
            <span class="ui-menu-tree__code" title="{{ __('menu_access.session_code') }}">{{ __('menu_access.session_code') }}</span>
            <span
                x-show="hasDirtyChanges"
                x-cloak
                class="ui-status-chip ui-status-chip--warning"
                role="status"
                aria-live="polite"
            >
                <span x-text="dirtyBadgeText"></span>
            </span>
        </x-slot:status>

        <x-slot:actions>
            <div class="ui-menu-access-cmdbar" role="toolbar" aria-label="{{ __('menu_access.page_title') }}">
                <button
                    type="button"
                    class="ui-focus-ring tw:inline-flex tw:items-center tw:gap-1.5 tw:h-8 tw:px-3 tw:rounded-ui-sm tw:border-0 tw:bg-primary tw:text-primary-foreground tw:text-ui-xs tw:font-semibold tw:cursor-pointer tw:disabled:opacity-50 tw:disabled:cursor-not-allowed"
                    x-on:click="saveChanges"
                    x-bind:disabled="saveDisabled"
                    data-menu-access-save
                >
                    <x-ui.icon name="save" size="xs" />
                    <span x-text="saveButtonLabel">{{ __('menu_access.actions.save') }}</span>
                </button>

                <button
                    type="button"
                    class="ui-focus-ring tw:inline-flex tw:items-center tw:gap-1.5 tw:h-8 tw:px-2.5 tw:rounded-ui-sm tw:border tw:border-outline tw:bg-surface tw:text-on-surface tw:text-ui-xs tw:font-semibold tw:cursor-pointer tw:hover:bg-surface-container tw:disabled:opacity-50 tw:disabled:cursor-not-allowed"
                    x-on:click="discardChanges"
                    x-bind:disabled="discardDisabled"
                    data-menu-access-discard
                >
                    <x-ui.icon name="rotate-ccw" size="xs" />
                    <span>{{ __('menu_access.actions.discard') }}</span>
                </button>

                <span class="ui-menu-access-divider" aria-hidden="true"></span>

                <button
                    type="button"
                    x-ref="historyTrigger"
                    class="ui-focus-ring tw:inline-flex tw:items-center tw:gap-1.5 tw:h-8 tw:px-2.5 tw:rounded-ui-sm tw:border tw:border-outline tw:bg-surface tw:text-on-surface tw:text-ui-xs tw:font-semibold tw:cursor-pointer tw:hover:bg-surface-container"
                    x-on:click="openCurrentAuditDialog"
                    data-menu-access-history
                >
                    <x-ui.icon name="history" size="xs" />
                    <span>{{ __('menu_access.actions.history') }}</span>
                </button>
            </div>
        </x-slot:actions>
    </x-ui.page-header>

    {{-- Split-Pane Master-Detail Workspace --}}
    <div
        class="ui-menu-access-split"
        x-ref="splitContainer"
        x-bind:class="splitClass"
        x-bind:data-menu-resizing="resizingAttr"
    >
        @include('admin.menu-access._left_pane')

        <x-ui.splitter
            class="ui-menu-access-splitter"
            x-ref="splitterEl"
            controls="menuAccessLeftPane"
            :min="0"
            :max="1200"
            :value="320"
            :label="__('menu_access.aria.splitter')"
            x-bind:class="splitterClass"
            x-bind:aria-valuemax="maxLeftWidth"
            x-bind:aria-valuenow="leftWidth"
            x-bind:aria-valuetext="splitterValueText"
            x-bind:data-pane-edge="splitterEdge"
            x-on:pointerdown="startSplitterDrag($event)"
            x-on:keydown="handleSplitterKeydown($event)"
            x-on:dblclick="resetSplitterWidth"
        />

        @include('admin.menu-access._tree_pane')
    </div>

    {{-- Bottom Infor LN Session Status Bar --}}
    <footer class="ui-menu-access-statusbar">
        <div class="ui-menu-access-statusbar__group">
            <span class="ui-menu-access-statusbar__cell tw:font-semibold tw:text-on-surface" role="status" aria-live="polite" x-text="statusBarText">
                {{ __('menu_access.status_bar.ready') }}
            </span>
            <span class="ui-menu-access-statusbar__cell ui-tabular-nums" x-show="matrix" x-cloak>
                <span x-text="activeRatioText"></span>
            </span>
        </div>
        <div class="ui-menu-access-statusbar__group">
            <span class="ui-menu-access-statusbar__cell" x-show="showLastSaved" x-cloak>
                <span x-text="lastSavedText"></span>
            </span>
            <span class="ui-menu-access-statusbar__cell" x-show="showNeverSaved" x-cloak>
                {{ __('menu_access.status_bar.never_saved') }}
            </span>
            <span class="ui-menu-access-statusbar__cell ui-tabular-nums">
                {{ __('menu_access.session_code') }}
            </span>
        </div>
    </footer>

    <div class="tw:sr-only" role="status" aria-live="polite" aria-atomic="true" x-text="srAnnouncement"></div>

    @include('admin.menu-access._audit_dialog')
</div>
@endsection
