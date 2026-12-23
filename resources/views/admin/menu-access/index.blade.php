@extends('layouts.app')

@section('title', __('menu_access.page_title'))
@section('page-title', __('menu_access.page_title'))

@section('content')
<script type="application/json" id="menuAccessBootstrap">@json($bootstrap)</script>

<div
    class="ui-menu-access-shell ui-flush-edge"
    x-data="adminMenuAccess()"
    x-bind:style="{ '--menu-access-left-width': leftWidth + 'px' }"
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
                x-show="dirtyCount > 0"
                x-cloak
                class="ui-status-chip ui-status-chip--warning"
                role="status"
                aria-live="polite"
            >
                <span x-text="tPlural('badges.unsaved_count', dirtyCount)"></span>
            </span>
        </x-slot:status>

        <x-slot:actions>
            <div class="ui-menu-access-cmdbar" role="toolbar" aria-label="{{ __('menu_access.page_title') }}">
                <button
                    type="button"
                    class="ui-focus-ring tw:inline-flex tw:items-center tw:gap-1.5 tw:h-8 tw:px-3 tw:rounded-ui-sm tw:border-0 tw:bg-primary tw:text-primary-foreground tw:text-ui-xs tw:font-semibold tw:cursor-pointer tw:disabled:opacity-50 tw:disabled:cursor-not-allowed"
                    x-on:click="saveChanges()"
                    x-bind:disabled="saving || dirtyCount === 0 || !matrix"
                    data-menu-access-save
                >
                    <x-ui.icon name="save" size="xs" />
                    <span x-text="saving ? t('actions.saving') : t('actions.save')">{{ __('menu_access.actions.save') }}</span>
                </button>

                <button
                    type="button"
                    class="ui-focus-ring tw:inline-flex tw:items-center tw:gap-1.5 tw:h-8 tw:px-2.5 tw:rounded-ui-sm tw:border tw:border-outline tw:bg-surface tw:text-on-surface tw:text-ui-xs tw:font-semibold tw:cursor-pointer tw:hover:bg-surface-container tw:disabled:opacity-50 tw:disabled:cursor-not-allowed"
                    x-on:click="discardChanges()"
                    x-bind:disabled="saving || dirtyCount === 0"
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
                    x-on:click="openAuditDialog('current')"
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
        x-bind:class="{ 'tw:select-none': isDraggingSplitter }"
        x-bind:data-menu-resizing="isDraggingSplitter ? 'true' : null"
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
            x-bind:class="{ 'is-dragging': isDraggingSplitter }"
            x-bind:aria-valuemax="maxLeftWidth"
            x-bind:aria-valuenow="leftWidth"
            x-bind:aria-valuetext="splitterValueText"
            x-bind:data-pane-edge="splitterEdge"
            x-on:pointerdown="startSplitterDrag($event)"
            x-on:keydown="handleSplitterKeydown($event)"
            x-on:dblclick="resetSplitterWidth()"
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
                <span x-text="t('badges.active_ratio', { allowed: liveStats.allowed, total: liveStats.total })"></span>
            </span>
        </div>
        <div class="ui-menu-access-statusbar__group">
            <span class="ui-menu-access-statusbar__cell" x-show="matrix && matrix.last_updated_by" x-cloak>
                <span x-text="t('status_bar.last_saved', { time: matrix?.last_updated_at || '', actor: matrix?.last_updated_by || '' })"></span>
            </span>
            <span class="ui-menu-access-statusbar__cell" x-show="matrix && !matrix.last_updated_by" x-cloak>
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
