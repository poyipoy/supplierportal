@props([
    'id' => null,
    'title' => null,
    'description' => null,
    'variant' => 'index',
    'mode' => 'paginated',
    'dataUrl' => '',
    'columns' => [],
    'initialRows' => null,
    'initialPagination' => null,
    'initialTotals' => null,
    'initialSort' => [],
    'initialSearch' => '',
    'initialExtraParams' => [],
    'pageSize' => null,
    'pageSizes' => [10, 25, 50, 100],
    'selectable' => false,
    'qbe' => true,
    'qbeOpen' => true,
    'autoLoad' => true,
    'filterBarSelector' => null,
    'filterChipsSelector' => null,
    'mmtWorkspaceSelector' => null,
    'height' => 'clamp(22rem, 62dvh, 46rem)',
    'tableKey' => null,
    'viewsEndpoint' => null,
    'initialView' => null,
    'savedViews' => [],
    'canShareTeamViews' => false,
    'emptyTitle' => null,
    'emptyDescription' => null,
    'ariaLabel' => null,
])

@php
    $resolvedId = $id ?: ($attributes->get('id') ?: 'ui-ag-grid-'.\Illuminate\Support\Str::lower(\Illuminate\Support\Str::random(6)));
    $resolvedVariant = strtolower((string) $variant) === 'detail' ? 'detail' : 'index';
    $resolvedMode = strtolower((string) $mode) === 'infinite' ? 'infinite' : 'paginated';
    $resolvedPageSize = $pageSize !== null && in_array((int) $pageSize, [10, 25, 50, 100], true) ? (int) $pageSize : null;
    $resolvedHeight = is_string($height) && trim($height) !== '' ? trim($height) : 'clamp(22rem, 62dvh, 46rem)';
    $titleId = $title ? $resolvedId.'-title' : null;
    $resolvedLabel = is_string($title) && trim($title) !== ''
        ? trim($title)
        : (is_string($ariaLabel) && trim($ariaLabel) !== '' ? trim($ariaLabel) : null);
    $bulkRegionLabel = $resolvedLabel
        ? $resolvedLabel.' — '.__('table.selection.bulk_actions')
        : __('table.selection.bulk_actions');
    $shortcutsDialogId = $resolvedId.'-shortcuts';
    $shortcutsTitleId = $resolvedId.'-shortcuts-title';

    $gridConfig = [
        'id' => $resolvedId,
        'title' => $resolvedLabel,
        'tableKey' => $tableKey,
        'viewsEndpoint' => is_string($viewsEndpoint) && trim($viewsEndpoint) !== '' ? trim($viewsEndpoint) : null,
        'initialView' => is_array($initialView) ? $initialView : null,
        'savedViews' => is_array($savedViews) ? array_values($savedViews) : [],
        'canShareTeamViews' => (bool) $canShareTeamViews,
        'variant' => $resolvedVariant,
        'mode' => $resolvedMode,
        'dataUrl' => $dataUrl,
        'columns' => array_values(is_array($columns) ? $columns : []),
        'pageSize' => $resolvedPageSize,
        'pageSizes' => array_values(is_array($pageSizes) ? $pageSizes : [10, 25, 50, 100]),
        'selectable' => (bool) $selectable && $resolvedMode === 'paginated',
        'qbe' => (bool) $qbe,
        'qbeOpen' => (bool) $qbe && (bool) $qbeOpen,
        'autoLoad' => (bool) $autoLoad,
        'height' => $resolvedHeight,
        'filterBarSelector' => $filterBarSelector,
        'filterChipsSelector' => $filterChipsSelector,
        'mmtWorkspaceSelector' => $mmtWorkspaceSelector,
        'initialRows' => is_array($initialRows) ? array_values($initialRows) : null,
        'initialPagination' => is_array($initialPagination) ? $initialPagination : null,
        'initialTotals' => is_array($initialTotals) ? $initialTotals : null,
        'initialSort' => is_array($initialSort) ? array_values($initialSort) : [],
        'initialSearch' => is_string($initialSearch) ? trim($initialSearch) : '',
        'initialExtraParams' => is_array($initialExtraParams) ? $initialExtraParams : [],
        'emptyTitle' => $emptyTitle,
        'emptyDescription' => $emptyDescription,
    ];

    $jsonFlags = JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR;
@endphp

<section
    id="{{ $resolvedId }}"
    data-adasi-ag-grid
    data-grid-variant="{{ $resolvedVariant }}"
    data-grid-mode="{{ $resolvedMode }}"
    data-grid-url="{{ $dataUrl }}"
    data-qbe-open="{{ $qbe && $qbeOpen ? 'true' : 'false' }}"
    @if($tableKey) data-grid-table-key="{{ $tableKey }}" @endif
    aria-busy="false"
    @if($titleId) aria-labelledby="{{ $titleId }}" @else aria-label="{{ $ariaLabel ?? __('table.a11y.grid_region') }}" @endif
    {{ $attributes->except('id')->class(['ui-ag-grid ui-data-table tw:min-w-0 tw:max-w-full tw:overflow-clip tw:rounded-ui-md tw:border tw:border-outline tw:bg-surface tw:shadow-ui-surface']) }}
>
    <header class="ui-data-table__header ui-ag-grid__header tw:grid tw:border-b tw:border-outline-variant">
        <div class="tw:flex tw:flex-col tw:gap-2.5 tw:shell:flex-row tw:shell:items-center tw:shell:justify-between">
            <div class="tw:min-w-0">
                @if($title)
                    <h2 id="{{ $titleId }}" class="tw:m-0 tw:text-base tw:font-bold tw:text-on-surface">{{ $title }}</h2>
                @endif
                @if($description)
                    <p class="tw:m-0 tw:mt-0.5 tw:text-ui-xs tw:text-on-surface-variant">{{ $description }}</p>
                @endif
            </div>

            <div class="ui-ag-grid__toolbar-controls tw:flex tw:shrink-0 tw:flex-wrap tw:items-center tw:gap-2 tw:shell:justify-end">
                @isset($toolbar)
                    {{ $toolbar }}
                @elseif(isset($actions))
                    {{ $actions }}
                @endisset

                @if($tableKey)
                    <button
                        type="button"
                        class="ui-button ui-motion ui-focus-ring ui-ag-grid__toolbar-btn tw:inline-flex tw:items-center tw:justify-center tw:gap-1.5 tw:rounded-ui-sm tw:border tw:border-outline-strong tw:bg-surface tw:px-2.5 tw:text-ui-xs tw:font-semibold tw:text-on-surface tw:hover:bg-surface-container"
                        data-adasi-grid-views-trigger
                        aria-expanded="false"
                    >
                        <x-ui.icon name="bookmark" size="xs" aria-hidden="true" />
                        <span data-adasi-grid-views-label>{{ __('table.toolbar.views') }}</span>
                    </button>

                    <button
                        type="button"
                        class="ui-button ui-motion ui-focus-ring ui-ag-grid__toolbar-btn tw:inline-flex tw:items-center tw:justify-center tw:gap-1.5 tw:rounded-ui-sm tw:border tw:border-outline-strong tw:bg-surface tw:px-2.5 tw:text-ui-xs tw:font-semibold tw:text-on-surface tw:hover:bg-surface-container"
                        data-adasi-grid-columns-trigger
                    >
                        <x-ui.icon name="sliders-horizontal" size="xs" aria-hidden="true" />
                        <span>{{ __('table.toolbar.columns') }}</span>
                    </button>
                @endif

                @if($qbe)
                    <button
                        type="button"
                        class="ui-button ui-motion ui-focus-ring ui-ag-grid__toolbar-btn tw:inline-flex tw:items-center tw:justify-center tw:gap-1.5 tw:rounded-ui-sm tw:border tw:border-outline-strong tw:bg-surface tw:px-2.5 tw:text-ui-xs tw:font-semibold tw:text-on-surface tw:hover:bg-surface-container"
                        data-adasi-grid-qbe-toggle
                        aria-pressed="{{ $qbeOpen ? 'true' : 'false' }}"
                    >
                        <x-ui.icon name="filter" size="xs" aria-hidden="true" />
                        <span>{{ __('table.toolbar.toggle_filters') }}</span>
                    </button>
                @endif

                <x-ui.icon-button
                    icon="refresh-cw"
                    variant="outline"
                    size="sm"
                    :label="__('table.toolbar.refresh')"
                    data-adasi-grid-refresh
                />

                <x-ui.icon-button
                    icon="keyboard"
                    variant="outline"
                    size="sm"
                    :label="__('table.toolbar.shortcuts')"
                    data-adasi-grid-shortcuts-trigger
                />
            </div>
        </div>

        @isset($filters)
            <div class="tw:flex tw:flex-col tw:gap-2.5 tw:shell:flex-row tw:shell:flex-wrap tw:shell:items-end">
                {{ $filters }}
            </div>
        @endisset

        <div
            class="ui-filter-chips ui-ag-grid__qbe-chips tw:hidden"
            data-adasi-grid-qbe-chips
            data-active-label="{{ __('table.qbe.active_filters') }}"
            data-clear-label="{{ __('table.qbe.clear_all') }}"
            data-remove-template="{{ __('table.qbe.clear_filter', ['label' => ':label']) }}"
            hidden
        ></div>
    </header>

    @if($selectable && $resolvedMode === 'paginated')
        <div
            class="ui-ag-grid__bulk-bar tw:hidden tw:flex tw:flex-wrap tw:items-center tw:justify-between tw:gap-2 tw:border-b tw:border-outline-variant tw:bg-primary-container tw:px-4 tw:py-2"
            role="region"
            aria-label="{{ $bulkRegionLabel }}"
            data-adasi-grid-bulk-bar
            hidden
        >
            <div class="tw:flex tw:flex-wrap tw:items-center tw:gap-2.5">
                <span class="tw:text-ui-xs tw:font-bold tw:text-primary-container-foreground ui-tabular-nums" data-adasi-grid-bulk-count></span>
                <span
                    class="ui-ag-grid__bulk-total tw:hidden tw:inline-flex tw:items-center tw:rounded-ui-sm tw:border tw:border-primary/30 tw:bg-surface tw:px-2 tw:py-0.5 tw:text-ui-xs tw:font-bold tw:text-primary ui-tabular-nums"
                    data-adasi-grid-bulk-total
                    hidden
                ></span>
                <button
                    type="button"
                    class="ui-button ui-motion ui-focus-ring tw:inline-flex tw:min-h-[28px] tw:items-center tw:gap-1 tw:rounded-ui-sm tw:border tw:border-primary/40 tw:bg-surface tw:px-2.5 tw:text-ui-xs tw:font-semibold tw:text-on-surface tw:hover:bg-surface-container"
                    data-adasi-grid-bulk-clear
                >
                    <x-ui.icon name="x" size="xs" aria-hidden="true" />
                    <span>{{ __('table.selection.clear_selection') }}</span>
                </button>
            </div>
            @isset($bulkActions)
                <div class="tw:flex tw:flex-wrap tw:items-center tw:gap-2">{{ $bulkActions }}</div>
            @endisset
        </div>
    @endif

    <progress
        class="ui-ag-grid__progress tw:hidden"
        role="progressbar"
        aria-label="{{ __('table.states.loading') }}"
        data-adasi-grid-progress
        hidden
    ></progress>

    <div
        class="ui-ag-grid__error tw:hidden tw:p-3.5"
        role="alert"
        data-adasi-grid-error
        hidden
    >
        <div class="tw:flex tw:flex-wrap tw:items-center tw:justify-between tw:gap-3 tw:rounded-ui-md tw:border tw:border-error/40 tw:bg-error-container tw:px-3.5 tw:py-2.5 tw:text-error-container-foreground">
            <div class="tw:flex tw:min-w-0 tw:items-center tw:gap-2">
                <x-ui.icon name="circle-alert" size="sm" class="tw:shrink-0" aria-hidden="true" />
                <div class="tw:min-w-0">
                    <p class="tw:m-0 tw:text-ui-xs tw:font-bold">{{ __('table.states.error_title') }}</p>
                    <p class="tw:m-0 tw:text-ui-xs" data-adasi-grid-error-message>{{ __('table.states.error_message') }}</p>
                </div>
            </div>
            <button
                type="button"
                class="ui-data-action ui-data-action--danger ui-motion ui-focus-ring"
                data-adasi-grid-retry
            >
                <x-ui.icon name="refresh-cw" size="xs" aria-hidden="true" />
                <span>{{ __('table.toolbar.retry') }}</span>
            </button>
        </div>
    </div>

    <div
        class="ui-ag-grid__viewport"
        data-adasi-ag-grid-viewport
        data-grid-variant="{{ $resolvedVariant }}"
    ></div>

    <div
        class="ui-ag-grid__empty tw:hidden tw:flex tw:flex-col tw:items-center tw:justify-center tw:gap-2 tw:px-4 tw:py-10 tw:text-center"
        data-adasi-grid-empty
        hidden
    >
        <x-ui.icon name="inbox" size="lg" class="tw:text-on-surface-variant" aria-hidden="true" />
        <p class="tw:m-0 tw:text-ui-sm tw:font-bold tw:text-on-surface" data-adasi-grid-empty-title>{{ $emptyTitle ?? __('table.states.empty_title') }}</p>
        <p class="tw:m-0 tw:max-w-md tw:text-ui-xs tw:text-on-surface-variant" data-adasi-grid-empty-description>{{ $emptyDescription ?? __('table.states.empty_description') }}</p>
        <button
            type="button"
            class="ui-button ui-motion ui-focus-ring tw:hidden tw:mt-1 tw:inline-flex tw:min-h-[34px] tw:items-center tw:gap-1.5 tw:rounded-ui-sm tw:border tw:border-outline-strong tw:bg-surface tw:px-3 tw:text-ui-xs tw:font-semibold tw:text-on-surface tw:hover:bg-surface-container"
            data-adasi-grid-clear-filters
            hidden
        >
            <x-ui.icon name="rotate-ccw" size="xs" aria-hidden="true" />
            <span>{{ __('table.toolbar.clear_filters') }}</span>
        </button>
    </div>

    @php($reserveFooter = $dataUrl !== '' && (bool) $autoLoad)
    <footer
        class="ui-data-table__footer ui-ag-grid__footer {{ $reserveFooter ? '' : 'tw:hidden' }} tw:border-t tw:border-outline-variant tw:bg-surface-low"
        data-adasi-grid-footer
        @unless($reserveFooter) hidden @endunless
    ></footer>

    <div
        class="tw:sr-only"
        role="status"
        aria-live="polite"
        aria-atomic="true"
        data-adasi-grid-live
    ></div>

    <dialog
        id="{{ $shortcutsDialogId }}"
        class="ui-native-dialog ui-ag-shortcuts-dialog"
        aria-labelledby="{{ $shortcutsTitleId }}"
        data-adasi-grid-shortcuts-dialog
    >
        <div class="modal-dialog tw:max-w-md">
            <div class="modal-content tw:rounded-ui-md tw:border tw:border-outline tw:bg-dialog tw:text-on-surface">
                <div class="modal-header tw:flex tw:items-center tw:justify-between tw:gap-3 tw:border-b tw:border-outline-variant tw:px-4 tw:py-3">
                    <div class="tw:min-w-0">
                        <h3 id="{{ $shortcutsTitleId }}" class="modal-title tw:m-0 tw:text-ui-base tw:font-bold tw:text-on-surface">{{ __('table.shortcuts.title') }}</h3>
                        <p class="tw:m-0 tw:mt-0.5 tw:text-ui-xs tw:text-on-surface-variant">{{ __('table.shortcuts.description') }}</p>
                    </div>
                    <x-ui.icon-button
                        icon="x"
                        variant="ghost"
                        size="sm"
                        :label="__('table.toolbar.close')"
                        data-ui-modal-close
                    />
                </div>
                <div class="modal-body tw:px-4 tw:py-3">
                    <dl class="ui-ag-shortcuts-list">
                        <div class="ui-ag-shortcuts-list__row">
                            <dt><kbd class="ui-ag-kbd">/</kbd></dt>
                            <dd>{{ __('table.shortcuts.focus_search') }}</dd>
                        </div>
                        <div class="ui-ag-shortcuts-list__row">
                            <dt><kbd class="ui-ag-kbd">f</kbd></dt>
                            <dd>{{ __('table.shortcuts.toggle_qbe') }}</dd>
                        </div>
                        <div class="ui-ag-shortcuts-list__row">
                            <dt><kbd class="ui-ag-kbd">r</kbd></dt>
                            <dd>{{ __('table.shortcuts.refresh') }}</dd>
                        </div>
                        <div class="ui-ag-shortcuts-list__row">
                            <dt><kbd class="ui-ag-kbd">?</kbd></dt>
                            <dd>{{ __('table.shortcuts.open_help') }}</dd>
                        </div>
                        <div class="ui-ag-shortcuts-list__row">
                            <dt><kbd class="ui-ag-kbd">Arrow</kbd></dt>
                            <dd>{{ __('table.shortcuts.navigate_cells') }}</dd>
                        </div>
                        <div class="ui-ag-shortcuts-list__row">
                            <dt><kbd class="ui-ag-kbd">Shift + Click</kbd></dt>
                            <dd>{{ __('table.shortcuts.multi_sort') }}</dd>
                        </div>
                        <div class="ui-ag-shortcuts-list__row">
                            <dt><kbd class="ui-ag-kbd">Space</kbd></dt>
                            <dd>{{ __('table.shortcuts.select_row') }}</dd>
                        </div>
                        <div class="ui-ag-shortcuts-list__row">
                            <dt><kbd class="ui-ag-kbd">Tab</kbd></dt>
                            <dd>{{ __('table.shortcuts.exit_grid') }}</dd>
                        </div>
                    </dl>
                </div>
            </div>
        </div>
    </dialog>

    <script type="application/json" data-adasi-grid-config>{!! json_encode($gridConfig, $jsonFlags) !!}</script>

    @once('adasi-grid-i18n')
        <script type="application/json" data-adasi-grid-i18n>{!! json_encode(__('table'), $jsonFlags) !!}</script>
    @endonce

    @once('adasi-grid-icons')
        <template data-adasi-grid-icon="circle"><x-ui.icon name="circle" size="xs" /></template>
        <template data-adasi-grid-icon="info"><x-ui.icon name="info" size="xs" /></template>
        <template data-adasi-grid-icon="circle-check"><x-ui.icon name="circle-check" size="xs" /></template>
        <template data-adasi-grid-icon="triangle-alert"><x-ui.icon name="triangle-alert" size="xs" /></template>
        <template data-adasi-grid-icon="circle-x"><x-ui.icon name="circle-x" size="xs" /></template>
        <template data-adasi-grid-icon="more-vertical"><x-ui.icon name="more-vertical" size="xs" /></template>
        <template data-adasi-grid-icon="chevron-left"><x-ui.icon name="chevron-left" size="xs" /></template>
        <template data-adasi-grid-icon="chevron-right"><x-ui.icon name="chevron-right" size="xs" /></template>
        <template data-adasi-grid-icon="chevron-down"><x-ui.icon name="chevron-down" size="xs" /></template>
        <template data-adasi-grid-icon="calendar-days"><x-ui.icon name="calendar-days" size="xs" /></template>
        <template data-adasi-grid-icon="panel-right"><x-ui.icon name="panel-right" size="xs" /></template>
        <template data-adasi-grid-icon="external-link"><x-ui.icon name="external-link" size="xs" /></template>
        <template data-adasi-grid-icon="eye"><x-ui.icon name="eye" size="xs" /></template>
        <template data-adasi-grid-icon="pencil"><x-ui.icon name="pencil" size="xs" /></template>
        <template data-adasi-grid-icon="trash-2"><x-ui.icon name="trash-2" size="xs" /></template>
        <template data-adasi-grid-icon="download"><x-ui.icon name="download" size="xs" /></template>
        <template data-adasi-grid-icon="file-text"><x-ui.icon name="file-text" size="xs" /></template>
        <template data-adasi-grid-icon="check"><x-ui.icon name="check" size="xs" /></template>
        <template data-adasi-grid-icon="minus"><x-ui.icon name="minus" size="xs" /></template>
        <template data-adasi-grid-icon="truck"><x-ui.icon name="truck" size="xs" /></template>
        <template data-adasi-grid-icon="clock"><x-ui.icon name="clock" size="xs" /></template>
        <template data-adasi-grid-icon="ban"><x-ui.icon name="ban" size="xs" /></template>
        <template data-adasi-grid-icon="x"><x-ui.icon name="x" size="xs" /></template>
        <template data-adasi-grid-icon="rotate-ccw"><x-ui.icon name="rotate-ccw" size="xs" /></template>
        <template data-adasi-grid-icon="pin"><x-ui.icon name="pin" size="xs" /></template>
        <template data-adasi-grid-icon="pin-off"><x-ui.icon name="pin-off" size="xs" /></template>
        <template data-adasi-grid-icon="arrow-up"><x-ui.icon name="arrow-up" size="xs" /></template>
        <template data-adasi-grid-icon="arrow-down"><x-ui.icon name="arrow-down" size="xs" /></template>
        <template data-adasi-grid-icon="star"><x-ui.icon name="star" size="xs" /></template>
        <template data-adasi-grid-icon="grip-vertical"><x-ui.icon name="grip-vertical" size="xs" /></template>
        <template data-adasi-grid-icon="printer"><x-ui.icon name="printer" size="xs" /></template>
        <template data-adasi-grid-icon="shield-alert"><x-ui.icon name="shield-alert" size="xs" /></template>
        <template data-adasi-grid-icon="list"><x-ui.icon name="list" size="xs" /></template>
        <template data-adasi-grid-icon="send"><x-ui.icon name="send" size="xs" /></template>
        <template data-adasi-grid-icon="plus"><x-ui.icon name="plus" size="xs" /></template>
        <template data-adasi-grid-icon="package"><x-ui.icon name="package" size="xs" /></template>
        <template data-adasi-grid-icon="power"><x-ui.icon name="power" size="xs" /></template>
        <template data-adasi-grid-icon="file-up"><x-ui.icon name="file-up" size="xs" /></template>
        <template data-adasi-grid-icon="upload"><x-ui.icon name="upload" size="xs" /></template>
        <template data-adasi-grid-icon="clipboard-check"><x-ui.icon name="clipboard-check" size="xs" /></template>
        <template data-adasi-grid-icon="shield-check"><x-ui.icon name="shield-check" size="xs" /></template>
        <template data-adasi-grid-icon="rotate-cw"><x-ui.icon name="rotate-cw" size="xs" /></template>
        <template data-adasi-grid-icon="chart-no-axes-combined"><x-ui.icon name="chart-no-axes-combined" size="xs" /></template>
        <template data-adasi-grid-icon="trending-up"><x-ui.icon name="trending-up" size="xs" /></template>
        <template data-adasi-grid-icon="badge-check"><x-ui.icon name="badge-check" size="xs" /></template>
        <template data-adasi-grid-icon="eye-off"><x-ui.icon name="eye-off" size="xs" /></template>
        <template data-adasi-grid-icon="refresh-cw"><x-ui.icon name="refresh-cw" size="xs" /></template>
        <template data-adasi-grid-icon="lock"><x-ui.icon name="lock" size="xs" /></template>
        <template data-adasi-grid-icon="hand-coins"><x-ui.icon name="hand-coins" size="xs" /></template>
        <template data-adasi-grid-icon="credit-card"><x-ui.icon name="credit-card" size="xs" /></template>
        <template data-adasi-grid-icon="user-x"><x-ui.icon name="user-x" size="xs" /></template>
        <template data-adasi-grid-icon="user-check"><x-ui.icon name="user-check" size="xs" /></template>
    @endonce
</section>
