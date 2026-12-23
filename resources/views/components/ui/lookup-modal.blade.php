{{--
    Shared Infor LN Browse / Zoom Session Modal (`tccom4512m000` parity).
    Opened via native `<dialog>.showModal()` by `resources/js/lookup-modal.js`.
    Strictly pure DOM rendering (zero innerHTML).
--}}
@php
    $lookupI18n = [
        'ok' => __('table.lookup.ok'),
        'ok_count' => __('table.lookup.ok_count'),
        'cancel' => __('table.lookup.cancel'),
        'clear_selection' => __('table.lookup.clear_selection'),
        'selected_summary_more' => __('table.lookup.selected_summary_more'),
        'selection_cleared' => __('table.lookup.selection_cleared'),
        'range_selected' => __('table.lookup.range_selected'),
        'sort_by' => __('table.lookup.sort_by'),
        'sort_asc' => __('table.lookup.sort_asc'),
        'sort_desc' => __('table.lookup.sort_desc'),
        'reset_sort' => __('table.lookup.reset_sort'),
        'search' => __('table.lookup.search'),
        'search_placeholder' => __('table.lookup.search_placeholder'),
        'refresh' => __('table.toolbar.refresh'),
        'loading' => __('table.lookup.loading'),
        'empty' => __('table.lookup.empty'),
        'error' => __('table.lookup.error'),
        'rate_limited' => __('table.lookup.rate_limited'),
        'records_summary' => __('table.lookup.records_summary'),
        'selected_count' => __('table.selection.selected_count'),
        'filter_active' => __('table.lookup.filter_active'),
        'pick_column' => __('table.lookup.pick_column'),
        'pick_record' => __('table.lookup.pick_record'),
        'toggle_filter_row' => __('table.toolbar.filter_row'),
        'clear_filters' => __('table.toolbar.clear_filters'),
        'search_chip_key' => __('table.search_dialog.active_chip_key'),
        'clear_active_search' => __('table.search_dialog.clear_active_search'),
        'help_text' => __('table.lookup.help_text'),
        'select_row' => __('table.lookup.select_row'),
        'select_all' => __('table.lookup.select_all'),
        'all_option' => __('table.lookup.all_option'),
        'scopes' => [
            'all' => __('table.lookup.scope_all'),
            'local' => __('table.lookup.scope_local'),
            'import' => __('table.lookup.scope_import'),
            'unlinked' => __('table.lookup.scope_unlinked'),
        ],
        'records' => [
            'first_record' => __('table.records.first_record'),
            'previous_records' => __('table.records.previous_records'),
            'previous_record' => __('table.records.previous_record'),
            'next_record' => __('table.records.next_record'),
            'next_records' => __('table.records.next_records'),
            'last_record' => __('table.records.last_record'),
        ],
        'qbe' => __('table.qbe'),
        'calendar' => __('table.calendar'),
        'locale' => __('table.locale'),
    ];
@endphp

<dialog
    id="adasiLookupModal"
    class="ui-native-dialog ui-lookup-modal"
    aria-labelledby="adasiLookupModalTitle"
    data-ui-lookup-modal
    closedby="any"
>
    <div class="ui-lookup-modal__shell">
        <header class="ui-lookup-modal__header">
            <h2 id="adasiLookupModalTitle" class="ui-lookup-modal__title" data-lookup-title-el>{{ __('table.lookup.default_title') }}</h2>
            <button
                type="button"
                class="ui-lookup-modal__close ui-focus-ring"
                data-lookup-close
                aria-label="{{ __('table.lookup.cancel') }}"
            >
                <x-ui.icon name="x" size="sm" aria-hidden="true" />
            </button>
        </header>

        <div class="ui-lookup-modal__toolbar" role="toolbar" aria-label="{{ __('table.lookup.toolbar_label') }}">
            <div class="ui-lookup-modal__toolbar-left">
                <button
                    type="button"
                    class="ui-ag-command ui-motion ui-lookup-modal__cmd--strong ui-focus-ring"
                    data-lookup-ok
                    aria-disabled="true"
                >{{ __('table.lookup.ok') }}</button>

                <button
                    type="button"
                    class="ui-ag-command ui-motion ui-focus-ring"
                    data-lookup-cancel
                >{{ __('table.lookup.cancel') }}</button>

                <button
                    type="button"
                    class="ui-ag-command ui-motion ui-focus-ring"
                    data-lookup-clear-selection
                    aria-disabled="true"
                    hidden
                >{{ __('table.lookup.clear_selection') }}</button>

                <div class="ui-ag-command-menu dropdown" data-ui-dropdown>
                    <button
                        id="adasiLookupSortBtn"
                        type="button"
                        data-ui-dropdown-trigger
                        popovertarget="adasiLookupSortMenu"
                        aria-controls="adasiLookupSortMenu"
                        aria-haspopup="menu"
                        aria-expanded="false"
                        class="ui-ag-command ui-motion dropdown-toggle ui-focus-ring"
                        data-lookup-sort-trigger
                    >
                        <span>{{ __('table.lookup.sort_by') }}</span>
                    </button>
                    <ul
                        id="adasiLookupSortMenu"
                        popover="auto"
                        data-ui-dropdown-menu
                        role="menu"
                        aria-labelledby="adasiLookupSortBtn"
                        class="dropdown-menu ui-ag-command-menu__list"
                        data-lookup-sort-menu
                    ></ul>
                </div>

                <button
                    type="button"
                    class="ui-ag-command ui-motion ui-focus-ring"
                    data-lookup-search-toggle
                    aria-haspopup="dialog"
                    aria-controls="adasiLookupSearchDialog"
                    aria-pressed="false"
                >{{ __('table.lookup.search') }}</button>

                <button
                    type="button"
                    class="ui-ag-command ui-motion ui-focus-ring"
                    data-lookup-open
                    aria-disabled="true"
                >{{ __('table.lookup.open') }}</button>

                <button
                    type="button"
                    class="ui-ag-command ui-motion ui-focus-ring"
                    data-lookup-new
                    aria-disabled="true"
                >{{ __('table.lookup.new') }}</button>

                <button
                    type="button"
                    class="ui-ag-command ui-motion ui-focus-ring"
                    data-lookup-duplicate
                    aria-disabled="true"
                >{{ __('table.lookup.duplicate') }}</button>

                <button
                    type="button"
                    class="ui-ag-command ui-motion ui-focus-ring"
                    data-lookup-print
                    aria-disabled="true"
                >{{ __('table.lookup.print') }}</button>
            </div>

            <div class="ui-lookup-modal__toolbar-right">
                <div class="ui-ag-command-menu dropdown" data-ui-dropdown>
                    <button
                        id="adasiLookupHelpBtn"
                        type="button"
                        data-ui-dropdown-trigger
                        popovertarget="adasiLookupHelpMenu"
                        aria-controls="adasiLookupHelpMenu"
                        aria-haspopup="menu"
                        aria-expanded="false"
                        aria-label="{{ __('table.toolbar.help') }}"
                        data-ui-tooltip="{{ __('table.toolbar.help') }}"
                        class="ui-ag-command ui-motion ui-ag-command--icon dropdown-toggle ui-focus-ring"
                    >
                        <x-ui.icon name="circle-help" size="sm" aria-hidden="true" />
                    </button>
                    <ul
                        id="adasiLookupHelpMenu"
                        popover="auto"
                        data-ui-dropdown-menu
                        role="menu"
                        aria-labelledby="adasiLookupHelpBtn"
                        class="dropdown-menu dropdown-menu-end ui-ag-command-menu__list"
                    >
                        <li role="presentation">
                            <button type="button" role="menuitem" class="dropdown-item ui-ag-command-menu__item" data-lookup-refresh>
                                <x-ui.icon name="refresh-cw" size="xs" aria-hidden="true" />
                                <span>{{ __('table.toolbar.refresh') }}</span>
                            </button>
                        </li>
                        <li role="presentation">
                            <button type="button" role="menuitem" class="dropdown-item ui-ag-command-menu__item" data-lookup-help>
                                <x-ui.icon name="info" size="xs" aria-hidden="true" />
                                <span>{{ __('table.toolbar.session_help') }}</span>
                            </button>
                        </li>
                    </ul>
                </div>

                <div class="ui-ag-command-menu dropdown" data-ui-dropdown>
                    <button
                        id="adasiLookupSettingsBtn"
                        type="button"
                        data-ui-dropdown-trigger
                        popovertarget="adasiLookupSettingsMenu"
                        aria-controls="adasiLookupSettingsMenu"
                        aria-haspopup="menu"
                        aria-expanded="false"
                        aria-label="{{ __('table.toolbar.settings') }}"
                        data-ui-tooltip="{{ __('table.toolbar.settings') }}"
                        class="ui-ag-command ui-motion ui-ag-command--icon dropdown-toggle ui-focus-ring"
                    >
                        <x-ui.icon name="settings" size="sm" aria-hidden="true" />
                    </button>
                    <ul
                        id="adasiLookupSettingsMenu"
                        popover="auto"
                        data-ui-dropdown-menu
                        role="menu"
                        aria-labelledby="adasiLookupSettingsBtn"
                        class="dropdown-menu dropdown-menu-end ui-ag-command-menu__list"
                    >
                        <li role="presentation">
                            <button type="button" role="menuitem" class="dropdown-item ui-ag-command-menu__item" data-lookup-toggle-filter>
                                <x-ui.icon name="filter" size="xs" aria-hidden="true" />
                                <span>{{ __('table.toolbar.filter_row') }}</span>
                            </button>
                        </li>
                        <li role="presentation">
                            <button type="button" role="menuitem" class="dropdown-item ui-ag-command-menu__item" data-lookup-clear-filters aria-disabled="true">
                                <x-ui.icon name="filter-x" size="xs" aria-hidden="true" />
                                <span>{{ __('table.toolbar.clear_filters') }}</span>
                            </button>
                        </li>
                        <li role="presentation">
                            <button type="button" role="menuitem" class="dropdown-item ui-ag-command-menu__item" data-lookup-reset-sort>
                                <x-ui.icon name="rotate-ccw" size="xs" aria-hidden="true" />
                                <span>{{ __('table.lookup.reset_sort') }}</span>
                            </button>
                        </li>
                        <li role="presentation">
                            <button type="button" role="menuitem" class="dropdown-item ui-ag-command-menu__item" data-lookup-export-csv>
                                <x-ui.icon name="download" size="xs" aria-hidden="true" />
                                <span>{{ __('table.toolbar.export_visible_csv') }}</span>
                            </button>
                        </li>
                    </ul>
                </div>
            </div>
        </div>

        <div class="ui-lookup-modal__context-bar" data-lookup-context-bar hidden></div>
        <div class="ui-filter-chips ui-lookup-modal__chips" data-lookup-search-chips hidden></div>

        <div class="ui-lookup-modal__grid-wrap" data-lookup-grid-wrap>
            <button
                type="button"
                class="ui-lookup-modal__corner-filter ui-focus-ring"
                data-lookup-corner-filter
                aria-pressed="true"
                aria-label="{{ __('table.toolbar.filter_row') }}"
                data-ui-tooltip="{{ __('table.toolbar.filter_row') }}"
                data-ui-tooltip-placement="left"
            >
                <x-ui.icon name="list-filter" size="xs" class="ui-filter-icon-on" aria-hidden="true" />
                <x-ui.icon name="list-filter-off" size="xs" class="ui-filter-icon-off" hidden aria-hidden="true" />
                <span class="ui-ag-corner-filter__dot" data-lookup-corner-dot hidden></span>
            </button>

            <div class="ui-lookup-modal__table-scroll" data-lookup-table-scroll>
                <table class="ui-lookup-modal__table" role="grid" aria-label="{{ __('table.lookup.default_title') }}" data-lookup-table>
                    <colgroup data-lookup-colgroup></colgroup>
                    <thead data-lookup-thead></thead>
                    <tbody data-lookup-tbody></tbody>
                </table>
            </div>

            {{-- Infor LN 6-button vertical scrollbar --}}
            <div class="ui-ag-records-scroll ui-lookup-modal__rail" data-lookup-rail>
                <button type="button" tabindex="-1" class="ui-ag-records-scroll__arrow ui-ag-records-scroll__arrow--first" data-lookup-rail-nav="first" aria-label="{{ __('table.records.first_record') }}" aria-disabled="true" data-ui-tooltip="{{ __('table.records.first_record') }}" data-ui-tooltip-placement="left">
                    <x-ui.icon name="arrow-up-to-line" size="xs" aria-hidden="true" />
                </button>
                <button type="button" tabindex="-1" class="ui-ag-records-scroll__arrow ui-ag-records-scroll__arrow--prev-page" data-lookup-rail-nav="prev-page" aria-label="{{ __('table.records.previous_records') }}" aria-disabled="true" data-ui-tooltip="{{ __('table.records.previous_records') }}" data-ui-tooltip-placement="left">
                    <x-ui.icon name="chevrons-up" size="xs" aria-hidden="true" />
                </button>
                <button type="button" tabindex="-1" class="ui-ag-records-scroll__arrow ui-ag-records-scroll__arrow--up" data-lookup-rail-nav="up" aria-label="{{ __('table.records.previous_record') }}" aria-disabled="true" data-ui-tooltip="{{ __('table.records.previous_record') }}" data-ui-tooltip-placement="left">
                    <x-ui.icon name="chevron-up" size="xs" aria-hidden="true" />
                </button>
                <div class="ui-ag-records-scroll__track" role="scrollbar" aria-orientation="vertical" aria-label="{{ __('table.records.position_label') }}" aria-valuemin="0" aria-valuemax="0" aria-valuenow="0" data-lookup-rail-track>
                    <div class="ui-ag-records-scroll__thumb" data-lookup-rail-thumb></div>
                </div>
                <button type="button" tabindex="-1" class="ui-ag-records-scroll__arrow ui-ag-records-scroll__arrow--down" data-lookup-rail-nav="down" aria-label="{{ __('table.records.next_record') }}" aria-disabled="true" data-ui-tooltip="{{ __('table.records.next_record') }}" data-ui-tooltip-placement="left">
                    <x-ui.icon name="chevron-down" size="xs" aria-hidden="true" />
                </button>
                <button type="button" tabindex="-1" class="ui-ag-records-scroll__arrow ui-ag-records-scroll__arrow--next-page" data-lookup-rail-nav="next-page" aria-label="{{ __('table.records.next_records') }}" aria-disabled="true" data-ui-tooltip="{{ __('table.records.next_records') }}" data-ui-tooltip-placement="left">
                    <x-ui.icon name="chevrons-down" size="xs" aria-hidden="true" />
                </button>
                <button type="button" tabindex="-1" class="ui-ag-records-scroll__arrow ui-ag-records-scroll__arrow--last" data-lookup-rail-nav="last" aria-label="{{ __('table.records.last_record') }}" aria-disabled="true" data-ui-tooltip="{{ __('table.records.last_record') }}" data-ui-tooltip-placement="left">
                    <x-ui.icon name="arrow-down-to-line" size="xs" aria-hidden="true" />
                </button>
            </div>
        </div>

        <footer class="ui-lookup-modal__statusbar">
            <div class="ui-lookup-modal__status-left">
                <span class="ui-lookup-modal__status-cell ui-lookup-modal__filter-badge" data-lookup-filter-status hidden>{{ __('table.lookup.filter_active') }}</span>
                <span class="ui-lookup-modal__status-cell ui-lookup-modal__summary ui-tabular-nums" data-lookup-summary></span>
            </div>
            <div class="ui-lookup-modal__status-right">
                <span class="ui-lookup-modal__status-cell ui-lookup-modal__entity-tag" data-lookup-entity-tag></span>
                <span class="ui-lookup-modal__status-cell ui-lookup-modal__scope-tag" data-lookup-scope-tag></span>
            </div>
            <span class="tw:sr-only" aria-live="polite" data-lookup-live></span>
        </footer>
    </div>

    <template data-lookup-pick-icon>
        <svg viewBox="0 0 12 12" width="12" height="12" fill="none" stroke="currentColor" stroke-width="1.4" stroke-linejoin="round" aria-hidden="true">
            <polygon points="8.5,2.2 3,6 8.5,9.8" />
        </svg>
    </template>
    <template data-lookup-check-icon>
        <x-ui.icon name="check" size="xs" aria-hidden="true" />
    </template>
    <template data-adasi-grid-icon="list-filter"><x-ui.icon name="list-filter" size="xs" /></template>
    <template data-adasi-grid-icon="chevron-down"><x-ui.icon name="chevron-down" size="xs" /></template>
    <template data-adasi-grid-icon="calendar-days"><x-ui.icon name="calendar-days" size="xs" /></template>
    <template data-adasi-grid-icon="check"><x-ui.icon name="check" size="xs" /></template>
    <template data-adasi-grid-icon="x"><x-ui.icon name="x" size="xs" /></template>

    <script type="application/json" data-lookup-i18n>@json($lookupI18n)</script>

    <x-ui.infor-search-dialog
        id="adasiLookupSearchDialog"
        :title="__('table.lookup.default_title')"
        :i18n="__('table.search_dialog')"
    />
</dialog>
