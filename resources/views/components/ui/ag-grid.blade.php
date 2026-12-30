@props([
    'id' => null,
    'title' => null,
    'description' => null,
    'variant' => 'index',
    'mode' => 'auto',
    'dataUrl' => '',
    'columns' => [],
    'initialRows' => null,
    'initialPagination' => null,
    'initialTotals' => null,
    'initialSort' => [],
    'initialSearch' => '',
    'initialExtraParams' => [],
    'initialFilters' => [],
    'pageSize' => null,
    'pageSizes' => [10, 25, 50, 100],
    'selectable' => null,
    'qbe' => true,
    'qbeOpen' => true,
    'autoLoad' => true,
    'filterBarSelector' => null,
    'filterChipsSelector' => null,
    'mmtWorkspaceSelector' => null,
    // Infor LN record zoom (Flush / Infor Unified only): the checked or focused row as a
    // label / value form with First / Previous / Next / Last (x-ui.ag-grid-record-dialog).
    'recordDialog' => false,
    'height' => null,
    'tableKey' => null,
    'viewsEndpoint' => null,
    'initialView' => null,
    'savedViews' => [],
    'canShareTeamViews' => false,
    'emptyTitle' => null,
    'emptyDescription' => null,
    // Infor LN drill-down arrow column (flush surface only): key of the row's GET GridAction to open.
    'drillAction' => null,
    // Local mode (v1: detail sub-tables without an HTTP endpoint) metadata.
    'localTotal' => null,
    'localTruncated' => false,
    'localFullListUrl' => null,
    'localFullListLabel' => null,
    'ariaLabel' => null,
    'commandBar' => false,
    'searchable' => false,
    'searchName' => 'search',
    'searchPlaceholder' => null,
    'searchLabel' => null,
    'scopeChips' => [],
    'inlineEditUrl' => null,
    'inlineExitUrl' => null,
])

@php
    $resolvedId = $id ?: ($attributes->get('id') ?: 'ui-ag-grid-'.\Illuminate\Support\Str::lower(\Illuminate\Support\Str::random(6)));
    $resolvedVariant = strtolower((string) $variant) === 'detail' ? 'detail' : 'index';
    // `auto` (default) becomes Infor LN `records` scrolling in the browser when this is the only index
    // grid in its section; otherwise `paginated`. `local` is an explicit opt-in for detail sub-tables
    // without an endpoint (v1: no selection, saved views, or export).
    $resolvedMode = in_array(strtolower((string) $mode), ['auto', 'paginated', 'infinite', 'records', 'local'], true)
        ? strtolower((string) $mode)
        : 'auto';
    if ($resolvedMode === 'local') {
        $localContractValid = trim((string) $dataUrl) === '' && is_array($initialRows);
        if (! $localContractValid) {
            if (! app()->isProduction()) {
                throw new \InvalidArgumentException('AG Grid local mode requires an empty dataUrl and an array of initialRows.');
            }
            $resolvedMode = 'paginated';
        }
    }
    $isLocalMode = $resolvedMode === 'local';
    $isPagedMode = in_array($resolvedMode, ['auto', 'paginated'], true);
    $isFlushSurface = \App\Support\Ui\Surface::flush();
    // Flush Infor LN surface: checkboxes work across records, paginated, and local modes.
    // Card surface keeps its exact prior paginated-only opt-in contract.
    $effectiveSelectable = $isFlushSurface
        ? ($selectable === false ? false : true)
        : (! $isLocalMode && (bool) $selectable && $isPagedMode);
    $effectiveTableKey = $isLocalMode ? null : $tableKey;
    $resolvedPageSize = $pageSize !== null && in_array((int) $pageSize, [10, 25, 50, 100], true) ? (int) $pageSize : null;
    $defaultHeight = $isLocalMode
        ? (count($initialRows) <= 8 ? 'auto' : 'clamp(14rem, 42dvh, 26rem)')
        : 'clamp(22rem, 62dvh, 46rem)';
    $resolvedHeight = is_string($height) && trim($height) !== '' ? trim($height) : $defaultHeight;
    $resolvedLocalFullListUrl = $isLocalMode && is_string($localFullListUrl) && trim($localFullListUrl) !== ''
        ? \App\Support\Grid\GridUrl::assertNullableSafe($localFullListUrl, 'localFullListUrl')
        : null;
    $resolvedLocalFullListLabel = is_string($localFullListLabel) && trim($localFullListLabel) !== ''
        ? trim($localFullListLabel)
        : null;
    $titleId = $title ? $resolvedId.'-title' : null;
    $resolvedLabel = is_string($title) && trim($title) !== ''
        ? trim($title)
        : (is_string($ariaLabel) && trim($ariaLabel) !== '' ? trim($ariaLabel) : null);
    $bulkRegionLabel = $resolvedLabel
        ? $resolvedLabel.' — '.__('table.selection.bulk_actions')
        : __('table.selection.bulk_actions');
    $shortcutsDialogId = $resolvedId.'-shortcuts';
    // Flush surface (Infor LN session): no card chrome; the card branch stays byte-identical.
    $gridSurfaceClass = $isFlushSurface
        ? 'ui-ag-grid ui-ag-grid--flush ui-data-table ui-flush-edge tw:min-w-0 tw:max-w-full tw:overflow-clip tw:bg-surface'
        : 'ui-ag-grid ui-data-table tw:min-w-0 tw:max-w-full tw:overflow-clip tw:rounded-ui-md tw:border tw:border-outline tw:bg-surface tw:shadow-ui-surface';
    $shortcutsTitleId = $resolvedId.'-shortcuts-title';

    // Command bar (Infor LN session toolbar): enabled on explicit command-bar grids and automatically
    // on Flush local detail/satellite sub-tables so every grid removes the per-row Actions column.
    $isCommandBar = (bool) $commandBar || ($isFlushSurface && $isLocalMode);
    $isInforUnified = $isFlushSurface && $isCommandBar;
    $isMainInforToolbar = $isInforUnified && ! $isLocalMode && $resolvedVariant !== 'detail';
    $hasRecordDialog = $isInforUnified && (bool) $recordDialog;
    $showLocalTitleHeading = $isFlushSurface && $isLocalMode && ! (bool) $commandBar && $titleId;
    $resolvedSearchName = in_array($searchName, ['search', 'q'], true) ? $searchName : 'search';
    $isSearchable = $isCommandBar && (bool) $searchable;
    $hasClientQuickFind = $isInforUnified && ! $isSearchable && blank($filterBarSelector);
    $resolvedInlineEditUrl = ! $isLocalMode && is_string($inlineEditUrl) && trim($inlineEditUrl) !== ''
        ? \App\Support\Grid\GridUrl::assertNullableSafe($inlineEditUrl, 'inlineEditUrl')
        : null;
    $resolvedInlineExitUrl = ! $isLocalMode && is_string($inlineExitUrl) && trim($inlineExitUrl) !== ''
        ? \App\Support\Grid\GridUrl::assertNullableSafe($inlineExitUrl, 'inlineExitUrl')
        : null;
    $hasInlineEdit = $resolvedInlineEditUrl !== null;
    $resolvedScopeChips = collect(is_array($scopeChips) ? $scopeChips : [])
        ->filter(fn ($chip) => is_array($chip)
            && is_string($chip['name'] ?? null) && preg_match('/^[a-z][a-z0-9_]{0,63}$/', $chip['name']) === 1
            && trim((string) ($chip['value'] ?? '')) !== '')
        ->map(fn ($chip) => [
            'name' => $chip['name'],
            'value' => trim((string) $chip['value']),
            'label' => (string) ($chip['label'] ?? $chip['name']),
            'valueLabel' => (string) ($chip['valueLabel'] ?? $chip['value']),
        ])
        ->values()
        ->all();
    $hasFindHost = $isCommandBar && ($isSearchable || $hasClientQuickFind || $resolvedScopeChips !== [] || isset($scope));
    $hasSearchModal = $isCommandBar && ($isSearchable || $hasClientQuickFind);
    $hasInitialSearch = $isSearchable && trim((string) $initialSearch) !== '';
    $findId = $resolvedId.'-find';
    $findInputId = $resolvedId.'-find-input';
    $searchDialogId = $resolvedId.'-search';
    $commandsLabel = $resolvedLabel
        ? __('table.toolbar.commands_label', ['title' => $resolvedLabel])
        : __('table.toolbar.commands_label_generic');
    $hasHelp = $isCommandBar && isset($help);
    $printKeyCandidate = (string) ($effectiveTableKey ?: $resolvedId);
    $printKey = preg_match(\App\Support\Grid\PrintDefaults::KEY_PATTERN, $printKeyCandidate) === 1 ? $printKeyCandidate : null;

    $gridConfig = [
        'id' => $resolvedId,
        'title' => $resolvedLabel,
        'tableKey' => $effectiveTableKey,
        'viewsEndpoint' => ! $isLocalMode && is_string($viewsEndpoint) && trim($viewsEndpoint) !== '' ? trim($viewsEndpoint) : null,
        'initialView' => ! $isLocalMode && is_array($initialView) ? $initialView : null,
        'savedViews' => ! $isLocalMode && is_array($savedViews) ? array_values($savedViews) : [],
        'canShareTeamViews' => ! $isLocalMode && (bool) $canShareTeamViews,
        'variant' => $resolvedVariant,
        'mode' => $resolvedMode,
        'dataUrl' => $isLocalMode ? '' : $dataUrl,
        'columns' => array_values(is_array($columns) ? $columns : []),
        'pageSize' => $resolvedPageSize,
        'pageSizes' => array_values(is_array($pageSizes) ? $pageSizes : [10, 25, 50, 100]),
        'selectable' => $effectiveSelectable,
        'enforceRowSelectable' => $selectable === true,
        'unpinDataColumns' => $isFlushSurface,
        'hideActionsColumn' => $isInforUnified,
        'demotePrimaryLink' => $isFlushSurface,
        'cornerFilter' => $isInforUnified && (bool) $qbe,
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
        // Deep-link QBE criteria keyed by column; the grid keeps only filterable columns and known operators.
        'initialFilters' => collect(is_array($initialFilters) ? $initialFilters : [])
            ->filter(fn ($criterion, $key) => is_string($key) && preg_match('/^[a-z][a-z0-9_]{0,63}$/', $key) === 1 && is_array($criterion))
            ->all(),
        'emptyTitle' => $emptyTitle,
        'emptyDescription' => $emptyDescription,
        'drillAction' => \App\Support\Ui\Surface::flush() && is_string($drillAction) && preg_match('/^[A-Za-z0-9_.-]{1,64}$/', $drillAction) === 1
            ? $drillAction
            : null,
        'recordDetailDrill' => $isFlushSurface
            && auth()->check()
            && ! (is_string($drillAction) && preg_match('/^[A-Za-z0-9_.-]{1,64}$/', $drillAction) === 1),
        'recordDetailUrl' => $isFlushSurface && auth()->check()
            ? route('grid-record-detail.show', ['recordJob' => 'recordjobplaceholder'])
            : null,
        'print' => $isInforUnified && auth()->check() ? [
            'key' => $printKey,
            'previewUrl' => route('print-preview.show', ['printJob' => 'printjobplaceholder']),
            'listReportUrl' => route('print-preview.list-report'),
            'defaultsUrl' => $printKey ? route('profile.print-defaults.show', ['printKey' => $printKey]) : null,
        ] : null,
        ...($hasRecordDialog ? ['recordDialog' => true] : []),
        ...($hasInlineEdit ? [
            'inlineEditUrl' => $resolvedInlineEditUrl,
            'inlineExitUrl' => $resolvedInlineExitUrl,
        ] : []),
        ...($isLocalMode ? [
            'businessTimezone' => \App\Support\BusinessTime::tz(),
            'localTotal' => $localTotal !== null ? max(count($initialRows), (int) $localTotal) : count($initialRows),
            'localTruncated' => (bool) $localTruncated,
            'localFullListUrl' => $resolvedLocalFullListUrl,
            'localFullListLabel' => $resolvedLocalFullListLabel,
        ] : []),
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
    @if($hasInlineEdit) data-grid-inline-enabled="true" @endif
    @if($effectiveTableKey) data-grid-table-key="{{ $effectiveTableKey }}" @endif
    @if($isCommandBar) data-grid-command-bar @endif
    @if($isInforUnified) data-grid-infor-unified="true" @endif
    @if($isMainInforToolbar) data-grid-infor-main="true" @endif
    data-adasi-grid-title="{{ $title ?? $ariaLabel ?? __('table.a11y.grid_region') }}"
    aria-busy="false"
    @if($titleId) aria-labelledby="{{ $titleId }}" @else aria-label="{{ $ariaLabel ?? __('table.a11y.grid_region') }}" @endif
    {{ $attributes->except('id')->class([$gridSurfaceClass]) }}
>
    @if($isCommandBar)
    <header class="ui-data-table__header ui-ag-grid__header ui-ag-grid__header--commands tw:grid tw:border-b tw:border-outline-variant">
        @if($showLocalTitleHeading)
            <div class="ui-ag-local-heading">
                <h2 id="{{ $titleId }}" class="tw:m-0 tw:text-ui-sm tw:font-bold tw:text-on-surface">{{ $title }}</h2>
                @if($description)
                    <p class="tw:m-0 tw:text-ui-xs tw:text-on-surface-variant">{{ $description }}</p>
                @endif
            </div>
        @elseif($titleId)
            <h2 id="{{ $titleId }}" class="tw:sr-only">{{ $title }}</h2>
        @endif

        <div class="ui-ag-commands" role="group" aria-label="{{ $commandsLabel }}" data-adasi-grid-commands>
            @if($isInforUnified)
                <div class="ui-ag-commands__group" data-command-group="record">
                    @if($isMainInforToolbar || $hasInlineEdit)
                        <button
                            type="button"
                            class="ui-ag-command ui-ag-command--icon ui-motion ui-focus-ring"
                            aria-label="{{ __('table.toolbar.save_exit') }}"
                            aria-disabled="true"
                            data-ui-tooltip="{{ __('table.toolbar.save_exit') }} (e)"
                            data-adasi-grid-save-exit
                        >
                            <x-ui.icon name="save-x" size="sm" aria-hidden="true" />
                        </button>
                        <button
                            type="button"
                            class="ui-ag-command ui-ag-command--icon ui-motion ui-focus-ring"
                            aria-label="{{ __('table.toolbar.save') }}"
                            aria-disabled="true"
                            data-ui-tooltip="{{ __('table.toolbar.save') }} (s / Ctrl+S)"
                            data-adasi-grid-save
                        >
                            <x-ui.icon name="save" size="sm" aria-hidden="true" />
                        </button>
                        <button
                            type="button"
                            class="ui-ag-command ui-ag-command--icon ui-motion ui-focus-ring"
                            aria-label="{{ __('table.toolbar.revert') }}"
                            aria-disabled="true"
                            data-ui-tooltip="{{ __('table.toolbar.revert') }} (z)"
                            data-adasi-grid-revert
                        >
                            <x-ui.icon name="undo-2" size="sm" aria-hidden="true" />
                        </button>
                    @endif
                    @isset($create)
                        {{ $create }}
                    @else
                        <button
                            type="button"
                            class="ui-ag-command ui-ag-command--icon ui-motion ui-focus-ring"
                            aria-label="{{ __('table.toolbar.new_record') }}"
                            aria-disabled="true"
                            data-ui-tooltip="{{ __('table.toolbar.new_record') }} (c)"
                            data-adasi-grid-create-disabled
                        >
                            <x-ui.icon name="file-plus" size="sm" aria-hidden="true" />
                        </button>
                    @endisset
                    <button
                        type="button"
                        class="ui-ag-command ui-ag-command--icon ui-motion ui-focus-ring"
                        aria-label="{{ __('table.toolbar.duplicate') }}"
                        aria-disabled="true"
                        data-ui-tooltip="{{ __('table.toolbar.duplicate') }} (d)"
                        data-adasi-grid-duplicate
                    >
                        <x-ui.icon name="copy-plus" size="sm" aria-hidden="true" />
                    </button>
                    <button
                        type="button"
                        class="ui-ag-command ui-ag-command--icon ui-motion ui-focus-ring"
                        aria-label="{{ __('table.toolbar.delete') }}"
                        aria-disabled="true"
                        data-ui-tooltip="{{ __('table.toolbar.delete') }} (Del)"
                        data-adasi-grid-delete
                    >
                        <x-ui.icon name="trash-2" size="sm" aria-hidden="true" />
                    </button>
                </div>
            @elseif($hasInlineEdit || isset($create))
                <div class="ui-ag-commands__group" data-command-group="record">
                    @if($hasInlineEdit)
                        <button type="button" class="ui-ag-command ui-ag-command--icon ui-motion ui-focus-ring" aria-label="{{ __('table.toolbar.save_exit') }}" aria-disabled="true" data-ui-tooltip="{{ __('table.toolbar.save_exit') }} (e)" data-adasi-grid-save-exit><x-ui.icon name="save-x" size="sm" aria-hidden="true" /></button>
                        <button type="button" class="ui-ag-command ui-ag-command--icon ui-motion ui-focus-ring" aria-label="{{ __('table.toolbar.save') }}" aria-disabled="true" data-ui-tooltip="{{ __('table.toolbar.save') }} (s / Ctrl+S)" data-adasi-grid-save><x-ui.icon name="save" size="sm" aria-hidden="true" /></button>
                        <button type="button" class="ui-ag-command ui-ag-command--icon ui-motion ui-focus-ring" aria-label="{{ __('table.toolbar.revert') }}" aria-disabled="true" data-ui-tooltip="{{ __('table.toolbar.revert') }} (z)" data-adasi-grid-revert><x-ui.icon name="undo-2" size="sm" aria-hidden="true" /></button>
                    @endif
                    @isset($create){{ $create }}@endisset
                </div>
            @endif

            <div class="ui-ag-commands__group" data-command-group="data">
                <button
                    type="button"
                    class="ui-ag-command ui-ag-command--icon ui-motion ui-focus-ring"
                    aria-label="{{ __('table.toolbar.refresh') }}"
                    data-ui-tooltip="{{ __('table.toolbar.refresh') }} (u)"
                    data-adasi-grid-refresh
                >
                    <x-ui.icon name="refresh-cw" size="sm" aria-hidden="true" />
                </button>

                @if(! $isLocalMode && isset($export))
                    {{ $export }}
                @elseif($isInforUnified)
                    <button
                        type="button"
                        class="ui-ag-command ui-ag-command--icon ui-motion ui-focus-ring"
                        aria-label="{{ __('table.toolbar.print') }}"
                        aria-disabled="true"
                        aria-haspopup="dialog"
                        aria-controls="{{ $resolvedId }}-print"
                        data-ui-tooltip="{{ __('table.toolbar.print') }} (p)"
                        data-adasi-grid-print-btn
                    >
                        <x-ui.icon name="printer" size="sm" aria-hidden="true" />
                    </button>
                @endif

                @isset($tools)
                    {{ $tools }}
                @endisset

                @if($isInforUnified && filled($mmtWorkspaceSelector))
                    <button
                        type="button"
                        class="ui-ag-command ui-ag-command--icon ui-motion ui-focus-ring"
                        aria-label="{{ __('table.mmt_dialog.open') }}"
                        aria-disabled="true"
                        aria-haspopup="dialog"
                        data-ui-tooltip="{{ __('table.mmt_dialog.open') }}"
                        data-adasi-grid-mmt-open
                    >
                        <x-ui.icon name="layers" size="sm" aria-hidden="true" />
                    </button>
                @endif

                @if($hasRecordDialog)
                    <button
                        type="button"
                        class="ui-ag-command ui-ag-command--icon ui-motion ui-focus-ring"
                        aria-label="{{ __('table.record_dialog.open') }}"
                        aria-disabled="true"
                        aria-haspopup="dialog"
                        aria-controls="{{ $resolvedId }}-record"
                        data-ui-tooltip="{{ __('table.record_dialog.open') }}"
                        data-adasi-grid-record-open
                    >
                        <x-ui.icon name="file-text" size="sm" aria-hidden="true" />
                    </button>
                @endif

                @if($hasSearchModal)
                    <button
                        type="button"
                        class="ui-ag-command ui-ag-command--icon ui-motion ui-focus-ring"
                        aria-label="{{ __('table.toolbar.find') }}"
                        aria-haspopup="dialog"
                        aria-controls="{{ $searchDialogId }}"
                        aria-pressed="{{ $hasInitialSearch ? 'true' : 'false' }}"
                        data-ui-tooltip="{{ __('table.toolbar.find') }} (f)"
                        data-adasi-grid-find-toggle
                    >
                        <x-ui.icon name="search" size="sm" aria-hidden="true" />
                    </button>
                @endif

                @if($hasFindHost)
                    <div
                        id="{{ $findId }}"
                        data-adasi-grid-find
                        @if($hasClientQuickFind) data-adasi-grid-local-find="true" @endif
                        hidden
                    >
                        @foreach($resolvedScopeChips as $chip)
                            <input type="hidden" name="{{ $chip['name'] }}" value="{{ $chip['value'] }}" data-adasi-grid-scope-input>
                        @endforeach
                        @isset($scope)
                            {{ $scope }}
                        @endisset
                    </div>
                @endif

                @if($isInforUnified)
                    <button
                        type="button"
                        class="ui-ag-command ui-ag-command--icon ui-motion ui-focus-ring"
                        aria-label="{{ __('table.toolbar.document_chain') }}"
                        aria-disabled="true"
                        aria-haspopup="dialog"
                        data-ui-tooltip="{{ __('table.toolbar.document_chain') }}"
                        data-adasi-grid-doc-chain
                    >
                        <x-ui.icon name="network" size="sm" aria-hidden="true" />
                    </button>
                @else
                    @if($qbe)
                        <button
                            type="button"
                            class="ui-ag-command ui-ag-command--icon ui-motion ui-focus-ring"
                            aria-pressed="{{ $qbeOpen ? 'true' : 'false' }}"
                            data-ui-tooltip="{{ __('table.toolbar.filter_row') }} (-)"
                            data-adasi-grid-qbe-toggle
                        >
                            <x-ui.icon name="list-filter" size="sm" class="ui-filter-icon-on" aria-hidden="true" :hidden="! $qbeOpen" />
                            <x-ui.icon name="list-filter-off" size="sm" class="ui-filter-icon-off" aria-hidden="true" :hidden="$qbeOpen" />
                            <span class="tw:sr-only">{{ __('table.toolbar.filter_row') }}</span>
                        </button>
                    @endif

                    <button
                        type="button"
                        class="ui-ag-command ui-ag-command--icon ui-motion ui-focus-ring"
                        aria-label="{{ __('table.toolbar.clear_filters') }}"
                        aria-disabled="true"
                        data-ui-tooltip="{{ __('table.toolbar.clear_filters') }}"
                        data-adasi-grid-clear-all
                    >
                        <x-ui.icon name="filter-x" size="sm" aria-hidden="true" />
                    </button>
                @endif
            </div>

            {{-- Infor LN First / Previous / Next / Last set. Always visible on Flush Infor grids (including local). --}}
            @if($resolvedMode !== 'infinite' && ($isInforUnified || ! $isLocalMode))
                <div class="ui-ag-commands__group" role="group" aria-label="{{ __('table.toolbar.navigate_label') }}" data-command-group="navigate" @unless($isInforUnified) hidden @endunless>
                    @foreach([
                        ['first', 'chevron-first', 'first_records', 'Home'],
                        ['previous', 'chevron-left', 'previous_records', 'PgUp'],
                        ['next', 'chevron-right', 'next_records', 'PgDn'],
                        ['last', 'chevron-last', 'last_records', 'End'],
                    ] as [$navKind, $navIcon, $navLabel, $navKey])
                        <button
                            type="button"
                            class="ui-ag-command ui-ag-command--icon ui-motion ui-focus-ring"
                            aria-label="{{ __('table.toolbar.'.$navLabel) }}"
                            aria-disabled="true"
                            data-ui-tooltip="{{ __('table.toolbar.'.$navLabel) }} ({{ $navKey }})"
                            data-adasi-grid-nav="{{ $navKind }}"
                        >
                            <x-ui.icon :name="$navIcon" size="sm" aria-hidden="true" />
                        </button>
                    @endforeach
                </div>
            @endif

            {{-- Infor LN Bookmark / Favorite (main index grids) + Text/Notes (all Flush grids). --}}
            <div class="ui-ag-commands__group" data-command-group="personal" @unless($isInforUnified) hidden @endunless>
                @if(! $isInforUnified || $isMainInforToolbar)
                    <button
                        type="button"
                        class="ui-ag-command ui-ag-command--icon ui-motion ui-focus-ring"
                        aria-pressed="false"
                        data-ui-tooltip="{{ __('table.toolbar.bookmark') }} (b)"
                        data-adasi-grid-bookmark
                        @unless($isMainInforToolbar) hidden @endunless
                    >
                        <x-ui.icon name="bookmark" size="sm" aria-hidden="true" />
                        <span class="tw:sr-only">{{ __('table.toolbar.bookmark') }}</span>
                    </button>
                    <button
                        type="button"
                        class="ui-ag-command ui-ag-command--icon ui-motion ui-focus-ring"
                        aria-pressed="false"
                        data-ui-tooltip="{{ __('table.toolbar.favorite') }}"
                        data-adasi-grid-favorite
                        @unless($isMainInforToolbar) hidden @endunless
                    >
                        <x-ui.icon name="star" size="sm" aria-hidden="true" />
                        <span class="tw:sr-only">{{ __('table.toolbar.favorite') }}</span>
                    </button>
                @endif
                @if($isInforUnified)
                    <button
                        type="button"
                        class="ui-ag-command ui-ag-command--icon ui-motion ui-focus-ring"
                        aria-label="{{ __('table.toolbar.text_notes') }}"
                        aria-disabled="true"
                        aria-haspopup="dialog"
                        data-ui-tooltip="{{ __('table.toolbar.text_notes') }} (t)"
                        data-adasi-grid-text-notes
                    >
                        <x-ui.icon name="notebook-text" size="sm" aria-hidden="true" />
                    </button>
                @endif
            </div>

            @if($effectiveTableKey || isset($references) || isset($commands) || $isInforUnified)
                <div class="ui-ag-commands__group" data-command-group="menus">
                    @if($effectiveTableKey)
                        <button
                            type="button"
                            class="ui-ag-command ui-motion ui-focus-ring dropdown-toggle"
                            data-adasi-grid-views-trigger
                            aria-expanded="false"
                        >
                            <span class="ui-ag-command__label" data-adasi-grid-views-label>{{ __('table.toolbar.views') }}</span>
                        </button>
                    @elseif($isInforUnified)
                        <x-ui.grid-command-menu :id="$resolvedId.'-views'" :label="__('table.toolbar.views')">
                            @if($qbe)
                                <x-ui.grid-command-item data-adasi-grid-qbe-toggle>
                                    <x-slot:leadingIcon>
                                        <x-ui.icon name="list-filter" size="xs" class="ui-filter-icon-on" aria-hidden="true" :hidden="! $qbeOpen" />
                                        <x-ui.icon name="list-filter-off" size="xs" class="ui-filter-icon-off" aria-hidden="true" :hidden="$qbeOpen" />
                                    </x-slot:leadingIcon>
                                    {{ __('table.toolbar.filter_row') }}
                                </x-ui.grid-command-item>
                            @endif
                            <x-ui.grid-command-item icon="filter-x" aria-disabled="true" data-adasi-grid-clear-all>{{ __('table.toolbar.clear_filters') }}</x-ui.grid-command-item>
                            <x-ui.grid-command-item icon="columns-3" data-adasi-grid-autofit>{{ __('table.toolbar.autofit_columns') }}</x-ui.grid-command-item>
                            <x-ui.grid-command-item icon="rotate-ccw" data-adasi-grid-reset-cols>{{ __('table.toolbar.reset_layout') }}</x-ui.grid-command-item>
                        </x-ui.grid-command-menu>
                    @endif

                    @if($isInforUnified)
                        <div class="tw:inline-flex" data-adasi-grid-references-host>
                            <x-ui.grid-command-menu :id="$resolvedId.'-references'" :label="__('table.toolbar.references')">
                                @isset($references){{ $references }}@endisset
                            </x-ui.grid-command-menu>
                        </div>
                    @elseif(isset($references))
                        <x-ui.grid-command-menu :id="$resolvedId.'-references'" :label="__('table.toolbar.references')">{{ $references }}</x-ui.grid-command-menu>
                    @endif

                    @if($isInforUnified)
                        <div class="tw:inline-flex" data-adasi-grid-actions-host>
                            <x-ui.grid-command-menu :id="$resolvedId.'-commands'" :label="__('table.toolbar.commands')">
                                @if(isset($commands) && trim((string) $commands) !== '')
                                    {{ $commands }}
                                    <x-ui.grid-command-item separator />
                                @endif
                                <x-ui.grid-command-item icon="list-checks" data-adasi-grid-select-all>{{ __('table.toolbar.select_all_visible') }}</x-ui.grid-command-item>
                                <x-ui.grid-command-item icon="square" data-adasi-grid-clear-selection>{{ __('table.toolbar.clear_selection') }}</x-ui.grid-command-item>
                                <x-ui.grid-command-item icon="copy" data-adasi-grid-copy-selected>{{ __('table.toolbar.copy_selected') }}</x-ui.grid-command-item>
                                <x-ui.grid-command-item icon="download" data-adasi-grid-csv-export>{{ __('table.toolbar.export_visible_csv') }}</x-ui.grid-command-item>
                            </x-ui.grid-command-menu>
                        </div>
                    @elseif(isset($commands))
                        <x-ui.grid-command-menu :id="$resolvedId.'-commands'" :label="__('table.toolbar.commands')">{{ $commands }}</x-ui.grid-command-menu>
                    @endif
                </div>
            @endif

            @if($isInforUnified && $effectiveSelectable && isset($bulkActions))
                <div
                    class="ui-ag-commands__group ui-ag-commands__bulk-inline tw:hidden"
                    role="region"
                    aria-label="{{ $bulkRegionLabel }}"
                    data-adasi-grid-bulk-bar
                    data-adasi-grid-bulk-inline
                    hidden
                >
                    {{ $bulkActions }}
                </div>
            @endif

            <div class="ui-ag-commands__group ui-ag-commands__group--end" data-command-group="help">
                @if($isInforUnified)
                    <x-ui.grid-command-menu :id="$resolvedId.'-help'" :label="__('table.toolbar.help')" icon="circle-help" icon-only align="end">
                        <x-ui.grid-command-item icon="info" data-adasi-grid-page-help>{{ __('table.toolbar.session_help') }}</x-ui.grid-command-item>
                        <x-ui.grid-command-item icon="keyboard" data-adasi-grid-shortcuts-trigger>{{ __('table.toolbar.keyboard_shortcuts') }}</x-ui.grid-command-item>
                        <x-ui.grid-command-item icon="file-text" data-adasi-grid-about>{{ __('table.toolbar.about_session') }}</x-ui.grid-command-item>
                    </x-ui.grid-command-menu>
                @else
                    <button
                        type="button"
                        class="ui-ag-command ui-ag-command--icon ui-motion ui-focus-ring"
                        aria-label="{{ __('table.toolbar.help') }}"
                        aria-haspopup="dialog"
                        data-ui-tooltip="{{ __('table.toolbar.help') }} (?)"
                        data-adasi-grid-shortcuts-trigger
                    >
                        <x-ui.icon name="circle-help" size="sm" aria-hidden="true" />
                    </button>
                @endif
                @if($effectiveTableKey || $isInforUnified)
                    <x-ui.grid-command-menu :id="$resolvedId.'-settings'" :label="__('table.toolbar.settings')" icon="settings" icon-only align="end">
                        @if($effectiveTableKey)
                            <x-ui.grid-command-item icon="sliders-horizontal" data-adasi-grid-columns-trigger>{{ __('table.toolbar.personalize_columns') }}</x-ui.grid-command-item>
                        @endif
                        @if($isInforUnified && $qbe)
                            <x-ui.grid-command-item data-adasi-grid-qbe-toggle>
                                <x-slot:leadingIcon>
                                    <x-ui.icon name="list-filter" size="xs" class="ui-filter-icon-on" aria-hidden="true" :hidden="! $qbeOpen" />
                                    <x-ui.icon name="list-filter-off" size="xs" class="ui-filter-icon-off" aria-hidden="true" :hidden="$qbeOpen" />
                                </x-slot:leadingIcon>
                                {{ __('table.toolbar.filter_row') }}
                            </x-ui.grid-command-item>
                        @endif
                        @if($isInforUnified)
                            <x-ui.grid-command-item icon="filter-x" aria-disabled="true" data-adasi-grid-clear-all>{{ __('table.toolbar.clear_filters') }}</x-ui.grid-command-item>
                            <x-ui.grid-command-item separator />
                            <x-ui.grid-command-item icon="columns-3" data-adasi-grid-autofit>{{ __('table.toolbar.autofit_columns') }}</x-ui.grid-command-item>
                            <x-ui.grid-command-item icon="rotate-ccw" data-adasi-grid-reset-cols>{{ __('table.toolbar.reset_layout') }}</x-ui.grid-command-item>
                            <x-ui.grid-command-item icon="download" data-adasi-grid-csv-export>{{ __('table.toolbar.export_visible_csv') }}</x-ui.grid-command-item>
                        @endif
                    </x-ui.grid-command-menu>
                @endif
            </div>
        </div>

        <div
            class="ui-filter-chips ui-ag-grid__scope-chips"
            data-adasi-grid-scope-chips
            @if($resolvedScopeChips === []) hidden @endif
        >
            @foreach($resolvedScopeChips as $chip)
                <span class="ui-filter-chip" data-adasi-grid-scope-chip="{{ $chip['name'] }}">
                    <span class="ui-filter-chip__key">{{ $chip['label'] }}:</span>
                    <span class="ui-filter-chip__value">{{ $chip['valueLabel'] }}</span>
                    <button
                        type="button"
                        class="ui-filter-chip__remove ui-focus-ring"
                        aria-label="{{ __('table.qbe.clear_filter', ['label' => $chip['label'].': '.$chip['valueLabel']]) }}"
                        data-adasi-grid-scope-remove="{{ $chip['name'] }}"
                    >&times;</button>
                </span>
            @endforeach
        </div>

        <div
            class="ui-filter-chips ui-ag-grid__qbe-chips tw:hidden"
            data-adasi-grid-qbe-chips
            data-active-label="{{ __('table.qbe.active_filters') }}"
            data-clear-label="{{ __('table.qbe.clear_all') }}"
            data-remove-template="{{ __('table.qbe.clear_filter', ['label' => ':label']) }}"
            hidden
        ></div>
    </header>
    @else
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
                @if($hasInlineEdit)
                    <button type="button" class="ui-button ui-motion ui-focus-ring ui-ag-grid__toolbar-btn tw:inline-flex tw:items-center tw:justify-center tw:gap-1.5 tw:rounded-ui-sm tw:border tw:border-transparent tw:bg-button-primary tw:px-2.5 tw:text-ui-xs tw:font-semibold tw:text-button-primary-foreground tw:not-disabled:not-aria-disabled:hover:bg-button-primary-hover tw:disabled:opacity-50 tw:disabled:cursor-not-allowed tw:aria-disabled:opacity-50 tw:aria-disabled:cursor-not-allowed" disabled aria-disabled="true" data-adasi-grid-save><x-ui.icon name="save" size="xs" aria-hidden="true" /><span>{{ __('table.toolbar.save') }}</span></button>
                    <button type="button" class="ui-button ui-motion ui-focus-ring ui-ag-grid__toolbar-btn tw:inline-flex tw:items-center tw:justify-center tw:gap-1.5 tw:rounded-ui-sm tw:border tw:border-outline-strong tw:bg-surface tw:px-2.5 tw:text-ui-xs tw:font-semibold tw:text-on-surface tw:not-disabled:not-aria-disabled:hover:bg-surface-container tw:disabled:opacity-50 tw:disabled:cursor-not-allowed tw:aria-disabled:opacity-50 tw:aria-disabled:cursor-not-allowed" disabled aria-disabled="true" data-adasi-grid-save-exit><x-ui.icon name="save-x" size="xs" aria-hidden="true" /><span>{{ __('table.toolbar.save_exit') }}</span></button>
                    <button type="button" class="ui-button ui-motion ui-focus-ring ui-ag-grid__toolbar-btn tw:inline-flex tw:items-center tw:justify-center tw:gap-1.5 tw:rounded-ui-sm tw:border tw:border-outline-strong tw:bg-surface tw:px-2.5 tw:text-ui-xs tw:font-semibold tw:text-on-surface tw:not-disabled:not-aria-disabled:hover:bg-surface-container tw:disabled:opacity-50 tw:disabled:cursor-not-allowed tw:aria-disabled:opacity-50 tw:aria-disabled:cursor-not-allowed" disabled aria-disabled="true" data-adasi-grid-revert><x-ui.icon name="undo-2" size="xs" aria-hidden="true" /><span>{{ __('table.toolbar.revert') }}</span></button>
                @endif
                @isset($tools)
                    {{ $tools }}
                @endisset
                @isset($toolbar)
                    {{ $toolbar }}
                @elseif(isset($actions))
                    {{ $actions }}
                @endisset

                @if($effectiveTableKey)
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
    @endif

    @if($effectiveSelectable && ! $isInforUnified)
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

    @if($hasInlineEdit)
        <div
            class="ui-ag-inline-banner tw:hidden"
            role="alert"
            aria-live="assertive"
            data-adasi-grid-inline-banner
            hidden
        ></div>
    @endif

    @php $reserveFooter = $isLocalMode || ($dataUrl !== '' && (bool) $autoLoad); @endphp
    <footer
        @if($isFlushSurface)
        class="ui-data-table__footer ui-ag-grid__footer ui-ag-statusbar {{ $reserveFooter ? '' : 'tw:hidden' }} tw:border-t tw:border-outline-variant"
        @else
        class="ui-data-table__footer ui-ag-grid__footer {{ $reserveFooter ? '' : 'tw:hidden' }} tw:border-t tw:border-outline-variant tw:bg-surface-low"
        @endif
        data-adasi-grid-footer
        @unless($reserveFooter) hidden @endunless
    >
        @if($isInforUnified)
            <div class="ui-ag-statusbar__pager" data-adasi-grid-footer-content></div>
            @if($hasInlineEdit)
                <span
                    class="ui-ag-statusbar__inline tw:hidden"
                    role="status"
                    aria-live="polite"
                    data-adasi-grid-inline-status
                    hidden
                ></span>
            @endif
            @if($effectiveSelectable)
                <div
                    class="ui-ag-statusbar__selection tw:hidden"
                    role="status"
                    aria-live="polite"
                    data-adasi-grid-status-selection
                    hidden
                >
                    <span class="ui-ag-statusbar__selection-count ui-tabular-nums" data-adasi-grid-bulk-count></span>
                    <span class="ui-ag-statusbar__selection-total ui-tabular-nums tw:hidden" data-adasi-grid-bulk-total hidden></span>
                    <button
                        type="button"
                        class="ui-ag-statusbar__selection-clear ui-focus-ring"
                        data-adasi-grid-bulk-clear
                    >
                        {{ __('table.selection.clear_selection') }}
                    </button>
                </div>
            @endif
        @elseif($hasInlineEdit)
            <span
                class="ui-ag-statusbar__inline tw:hidden"
                role="status"
                aria-live="polite"
                data-adasi-grid-inline-status
                hidden
            ></span>
        @endif
    </footer>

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
        <div class="modal-dialog">
            <div class="modal-content tw:rounded-ui-md tw:border tw:border-outline tw:bg-dialog tw:text-on-surface">
                <div class="modal-header tw:flex tw:items-center tw:justify-between tw:gap-3 tw:border-b tw:border-outline-variant tw:px-4 tw:py-3">
                    <div class="tw:min-w-0">
                        <h3 id="{{ $shortcutsTitleId }}" class="modal-title tw:m-0 tw:text-ui-base tw:font-bold tw:text-on-surface">{{ $isCommandBar ? __('table.toolbar.help') : __('table.shortcuts.title') }}</h3>
                        @unless($isCommandBar)
                            <p class="tw:m-0 tw:mt-0.5 tw:text-ui-xs tw:text-on-surface-variant">{{ __('table.shortcuts.description') }}</p>
                        @endunless
                    </div>
                    <x-ui.icon-button
                        icon="x"
                        variant="ghost"
                        size="sm"
                        :label="__('table.toolbar.close')"
                        data-ui-modal-close
                    />
                </div>
                {{-- Wide dialog: the shortcut groups sit side by side so the whole reference fits without scrolling. --}}
                <div class="modal-body tw:grid tw:content-start tw:gap-4 tw:px-4 tw:py-3">
                    @if($hasHelp)
                        <section class="ui-ag-help__about" aria-labelledby="{{ $resolvedId }}-help-about">
                            <h4 id="{{ $resolvedId }}-help-about" class="tw:m-0 tw:mb-1 tw:text-ui-sm tw:font-bold tw:text-on-surface">{{ __('table.toolbar.about_page') }}</h4>
                            <div class="tw:text-ui-sm tw:text-on-surface-variant">{{ $help }}</div>
                        </section>
                    @endif
                    <section @if($isCommandBar) aria-labelledby="{{ $resolvedId }}-help-shortcuts" @endif>
                    @if($isCommandBar)
                        <h4 id="{{ $resolvedId }}-help-shortcuts" class="tw:m-0 tw:text-ui-sm tw:font-bold tw:text-on-surface">{{ __('table.shortcuts.title') }}</h4>
                        <p class="tw:m-0 tw:mb-2 tw:text-ui-xs tw:text-on-surface-variant">{{ __('table.shortcuts.description') }}</p>
                    @endif
                    @php
                        // Infor LN shortcut reference, filtered to what this grid can actually do. A chunk that
                        // starts with "~" is a plain-text separator, every other chunk renders as <kbd>.
                        $findLabel = $isSearchable ? 'open_find' : ($isCommandBar ? null : 'focus_search');
                        $hasRecordSets = ! in_array($resolvedMode, ['infinite', 'local'], true);
                        $shortcutGroups = [
                            'group_general' => [
                                [['?'], 'open_help'],
                                [['Alt + D'], 'back_dashboard'],
                                $isCommandBar ? [['g', '~'.__('table.shortcuts.key_then'), 't'], 'focus_toolbar'] : null,
                                $qbe ? [['/'], 'focus_filter_row'] : ($findLabel ? [['/'], $findLabel] : null),
                            ],
                            'group_actions' => [
                                isset($create) ? [['c'], 'new_record'] : null,
                                [['Enter'], 'open_record'],
                                $findLabel ? [['f'], $findLabel] : null,
                                $qbe ? [['-'], 'toggle_qbe'] : null,
                                [['u'], 'refresh'],
                                isset($export) ? [['p'], 'print'] : null,
                                $isCommandBar ? [['b'], 'bookmark'] : null,
                            ],
                            'group_navigation' => [
                                $hasRecordSets ? [['j', '~/', 'k'], 'next_previous_record'] : null,
                                $hasRecordSets ? [['PgDn', '~/', 'PgUp'], 'next_previous_set'] : null,
                                $hasRecordSets ? [['Ctrl + Home', '~/', 'Ctrl + End'], 'first_last_set'] : null,
                                [['↑ ↓ ← →'], 'navigate_cells'],
                                [['Shift + Click'], 'multi_sort'],
                                $effectiveSelectable ? [['Space'], 'select_row'] : null,
                                [['Tab'], 'exit_grid'],
                            ],
                            ...($hasInlineEdit ? [
                                'group_editing' => [
                                    [['F2', '~/', 'Enter'], 'edit_cell'],
                                    [['Tab', '~/', 'Shift + Tab'], 'next_editable_cell'],
                                    [['Esc'], 'cancel_cell_edit'],
                                    [['s'], 'save'],
                                    [['e'], 'save_and_exit'],
                                    [['Ctrl + S'], 'save_shortcut'],
                                    [['z'], 'revert'],
                                ],
                            ] : []),
                        ];
                    @endphp
                    <div class="ui-ag-shortcuts-columns">
                    @foreach($shortcutGroups as $groupKey => $groupRows)
                        <div class="ui-ag-shortcuts-column">
                        <h5 class="ui-ag-shortcuts-group">{{ __('table.shortcuts.'.$groupKey) }}</h5>
                        <dl class="ui-ag-shortcuts-list">
                            @foreach(array_filter($groupRows) as [$chunks, $labelKey])
                                <div class="ui-ag-shortcuts-list__row">
                                    <dt>
                                        @foreach($chunks as $chunk)
                                            @if(str_starts_with($chunk, '~'))
                                                <span class="ui-ag-kbd-sep">{{ substr($chunk, 1) }}</span>
                                            @else
                                                <kbd class="ui-ag-kbd">{{ $chunk }}</kbd>
                                            @endif
                                        @endforeach
                                    </dt>
                                    <dd>{{ __('table.shortcuts.'.$labelKey) }}</dd>
                                </div>
                            @endforeach
                        </dl>
                        </div>
                    @endforeach
                    </div>
                    <div class="ui-ag-shortcuts-switch">
                        <x-ui.switch
                            :id="$resolvedId.'-single-key'"
                            :checked="true"
                            aria-describedby="{{ $resolvedId }}-single-key-hint"
                            data-adasi-grid-shortcuts-enabled
                        />
                        <div class="tw:min-w-0">
                            <label for="{{ $resolvedId }}-single-key" class="tw:text-ui-sm tw:font-semibold tw:text-on-surface">{{ __('table.shortcuts.single_key_toggle') }}</label>
                            <p id="{{ $resolvedId }}-single-key-hint" class="tw:m-0 tw:text-ui-xs tw:text-on-surface-variant">{{ __('table.shortcuts.single_key_hint') }}</p>
                        </div>
                    </div>
                    </section>
                </div>
            </div>
        </div>
    </dialog>

    @if($gridConfig['print'])
        <x-ui.ag-grid-print-dialog :grid-id="$resolvedId" :title="$resolvedLabel" />
    @endif

    @if($hasRecordDialog)
        <x-ui.ag-grid-record-dialog :grid-id="$resolvedId" :title="$resolvedLabel" />
    @endif

    @if($hasSearchModal)
        <x-ui.infor-search-dialog
            :id="$searchDialogId"
            :title="$resolvedLabel"
            :search-name="$isSearchable ? $resolvedSearchName : null"
            :initial-search="$isSearchable ? trim((string) $initialSearch) : ''"
            :include-grid-find-input="true"
            :placeholder="$searchPlaceholder"
            :search-label="$searchLabel"
        />
    @endif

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
        <template data-adasi-grid-icon="chevron-up"><x-ui.icon name="chevron-up" size="xs" /></template>
        <template data-adasi-grid-icon="calendar-days"><x-ui.icon name="calendar-days" size="xs" /></template>
        <template data-adasi-grid-icon="panel-right"><x-ui.icon name="panel-right" size="xs" /></template>
        <template data-adasi-grid-icon="external-link"><x-ui.icon name="external-link" size="xs" /></template>
        <template data-adasi-grid-icon="eye"><x-ui.icon name="eye" size="xs" /></template>
        <template data-adasi-grid-icon="pencil"><x-ui.icon name="pencil" size="xs" /></template>
        <template data-adasi-grid-icon="trash-2"><x-ui.icon name="trash-2" size="xs" /></template>
        <template data-adasi-grid-icon="download"><x-ui.icon name="download" size="xs" /></template>
        <template data-adasi-grid-icon="file-text"><x-ui.icon name="file-text" size="xs" /></template>
        <template data-adasi-grid-icon="check"><x-ui.icon name="check" size="xs" /></template>
        <template data-adasi-grid-icon="arrow-right"><x-ui.icon name="arrow-right" size="xs" /></template>
        <template data-adasi-grid-icon="minus"><x-ui.icon name="minus" size="xs" /></template>
        <template data-adasi-grid-icon="truck"><x-ui.icon name="truck" size="xs" /></template>
        <template data-adasi-grid-icon="clock"><x-ui.icon name="clock" size="xs" /></template>
        <template data-adasi-grid-icon="ban"><x-ui.icon name="ban" size="xs" /></template>
        <template data-adasi-grid-icon="search"><x-ui.icon name="search" size="xs" /></template>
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
        <template data-adasi-grid-icon="list-filter"><x-ui.icon name="list-filter" size="xs" /></template>
        <template data-adasi-grid-icon="list-filter-off"><x-ui.icon name="list-filter-off" size="xs" /></template>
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
        <template data-adasi-grid-icon="arrow-up-to-line"><x-ui.icon name="arrow-up-to-line" size="xs" /></template>
        <template data-adasi-grid-icon="arrow-down-to-line"><x-ui.icon name="arrow-down-to-line" size="xs" /></template>
        <template data-adasi-grid-icon="chevrons-up"><x-ui.icon name="chevrons-up" size="xs" /></template>
        <template data-adasi-grid-icon="chevrons-down"><x-ui.icon name="chevrons-down" size="xs" /></template>
        <template data-adasi-grid-icon="filter"><x-ui.icon name="filter" size="xs" /></template>
        <template data-adasi-grid-icon="filter-x"><x-ui.icon name="filter-x" size="xs" /></template>
        <template data-adasi-grid-icon="copy-plus"><x-ui.icon name="copy-plus" size="xs" /></template>
        <template data-adasi-grid-icon="network"><x-ui.icon name="network" size="xs" /></template>
        <template data-adasi-grid-icon="notebook-text"><x-ui.icon name="notebook-text" size="xs" /></template>
        <template data-adasi-grid-icon="receipt"><x-ui.icon name="receipt" size="xs" /></template>
        <template data-adasi-grid-icon="corner-up-left"><x-ui.icon name="corner-up-left" size="xs" /></template>
        <template data-adasi-grid-icon="bar-chart-2"><x-ui.icon name="bar-chart-2" size="xs" /></template>
        <template data-adasi-grid-icon="building-2"><x-ui.icon name="building-2" size="xs" /></template>
        <template data-adasi-grid-icon="arrow-right-left"><x-ui.icon name="arrow-right-left" size="xs" /></template>
        <template data-adasi-grid-icon="inline-error"><x-ui.icon name="circle-alert" size="xs" /></template>
    @endonce
</section>
@if ($resolvedVariant === 'index' && in_array($resolvedMode, ['auto', 'records'], true) && trim((string) $dataUrl) !== '' && (bool) $autoLoad && ! (is_array($initialRows) && $initialPagination))
    @pushOnce('early-modules', 'adasi-grid-first-rows')
        @vite('resources/js/grid/first-rows.js')
    @endPushOnce
@endif
