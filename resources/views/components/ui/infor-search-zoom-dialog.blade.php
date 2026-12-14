@php
    $zoomI18n = [
        'title' => __('table.search_zoom.title'),
        'title_generic' => __('table.search_zoom.title_generic'),
        'ok' => __('table.lookup.ok'),
        'cancel' => __('table.lookup.cancel'),
        'close' => __('table.search_zoom.close'),
        'sort_by' => __('table.lookup.sort_by'),
        'sort_asc' => __('table.lookup.sort_asc'),
        'sort_desc' => __('table.lookup.sort_desc'),
        'reset_sort' => __('table.lookup.reset_sort'),
        'refresh' => __('table.toolbar.refresh'),
        'loading' => __('table.lookup.loading'),
        'empty' => __('table.lookup.empty'),
        'error' => __('table.search_zoom.error'),
        'retry' => __('table.search_zoom.retry'),
        'records_summary' => __('table.lookup.records_summary'),
        'filter_active' => __('table.lookup.filter_active'),
        'pick_column' => __('table.lookup.pick_column'),
        'pick_record' => __('table.lookup.pick_record'),
        'select_row' => __('table.lookup.select_row'),
        'select_col' => __('table.search_zoom.select_col'),
        'all_option' => __('table.lookup.all_option'),
        'all_fields' => __('table.search_dialog.all_fields'),
        'search_chip_key' => __('table.search_dialog.active_chip_key'),
        'clear_active_search' => __('table.search_dialog.clear_active_search'),
        'clear_filters' => __('table.toolbar.clear_filters'),
        'help_text' => __('table.lookup.help_text'),
        'qbe' => __('table.qbe'),
        'calendar' => __('table.calendar'),
        'locale' => __('table.locale'),
    ];
    $jsonFlags = JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT;
@endphp

<dialog
    id="adasiSearchZoomDialog"
    class="ui-native-dialog ui-lookup-modal ui-search-zoom-dialog"
    aria-labelledby="adasiSearchZoomTitle"
    data-adasi-search-zoom-dialog
    closedby="any"
>
    <div class="ui-lookup-modal__shell">
        <header class="ui-lookup-modal__header">
            <h2 id="adasiSearchZoomTitle" class="ui-lookup-modal__title" data-zoom-title>{{ __('table.search_zoom.title_generic') }}</h2>
            <button
                type="button"
                class="ui-lookup-modal__close ui-focus-ring"
                data-ui-modal-close
                data-zoom-close
                aria-label="{{ __('table.search_zoom.close') }}"
            >
                <x-ui.icon name="x" size="sm" aria-hidden="true" />
            </button>
        </header>

        <div class="ui-lookup-modal__toolbar" role="toolbar" aria-label="{{ __('table.search_zoom.commands_label') }}">
            <div class="ui-lookup-modal__toolbar-left">
                <button
                    type="button"
                    class="ui-ag-command ui-motion ui-lookup-modal__cmd--strong ui-focus-ring"
                    data-zoom-ok
                    aria-disabled="true"
                >{{ __('table.lookup.ok') }}</button>

                <button
                    type="button"
                    class="ui-ag-command ui-motion ui-focus-ring"
                    data-ui-modal-close
                    data-zoom-cancel
                >{{ __('table.lookup.cancel') }}</button>

                <div class="ui-ag-command-menu dropdown" data-ui-dropdown>
                    <button
                        id="adasiSearchZoomSortBtn"
                        type="button"
                        data-ui-dropdown-trigger
                        popovertarget="adasiSearchZoomSortMenu"
                        aria-controls="adasiSearchZoomSortMenu"
                        aria-haspopup="menu"
                        aria-expanded="false"
                        class="ui-ag-command ui-motion dropdown-toggle ui-focus-ring"
                        data-zoom-sort-trigger
                    >
                        <span>{{ __('table.lookup.sort_by') }}</span>
                    </button>
                    <ul
                        id="adasiSearchZoomSortMenu"
                        popover="auto"
                        data-ui-dropdown-menu
                        role="menu"
                        aria-labelledby="adasiSearchZoomSortBtn"
                        class="dropdown-menu ui-ag-command-menu__list"
                        data-zoom-sort-menu
                    ></ul>
                </div>
            </div>

            <div class="ui-lookup-modal__toolbar-right">
                <div class="ui-ag-command-menu dropdown" data-ui-dropdown>
                    <button
                        id="adasiSearchZoomHelpBtn"
                        type="button"
                        data-ui-dropdown-trigger
                        popovertarget="adasiSearchZoomHelpMenu"
                        aria-controls="adasiSearchZoomHelpMenu"
                        aria-haspopup="menu"
                        aria-expanded="false"
                        aria-label="{{ __('table.toolbar.help') }}"
                        data-ui-tooltip="{{ __('table.toolbar.help') }}"
                        class="ui-ag-command ui-motion ui-ag-command--icon dropdown-toggle ui-focus-ring"
                    >
                        <x-ui.icon name="circle-help" size="sm" aria-hidden="true" />
                    </button>
                    <ul
                        id="adasiSearchZoomHelpMenu"
                        popover="auto"
                        data-ui-dropdown-menu
                        role="menu"
                        aria-labelledby="adasiSearchZoomHelpBtn"
                        class="dropdown-menu dropdown-menu-end ui-ag-command-menu__list"
                    >
                        <li role="presentation">
                            <button type="button" role="menuitem" class="dropdown-item ui-ag-command-menu__item" data-zoom-refresh>
                                <x-ui.icon name="refresh-cw" size="xs" aria-hidden="true" />
                                <span>{{ __('table.toolbar.refresh') }}</span>
                            </button>
                        </li>
                        <li role="presentation">
                            <button type="button" role="menuitem" class="dropdown-item ui-ag-command-menu__item" data-zoom-help>
                                <x-ui.icon name="info" size="xs" aria-hidden="true" />
                                <span>{{ __('table.toolbar.session_help') }}</span>
                            </button>
                        </li>
                    </ul>
                </div>

                <div class="ui-ag-command-menu dropdown" data-ui-dropdown>
                    <button
                        id="adasiSearchZoomSettingsBtn"
                        type="button"
                        data-ui-dropdown-trigger
                        popovertarget="adasiSearchZoomSettingsMenu"
                        aria-controls="adasiSearchZoomSettingsMenu"
                        aria-haspopup="menu"
                        aria-expanded="false"
                        aria-label="{{ __('table.toolbar.settings') }}"
                        data-ui-tooltip="{{ __('table.toolbar.settings') }}"
                        class="ui-ag-command ui-motion ui-ag-command--icon dropdown-toggle ui-focus-ring"
                    >
                        <x-ui.icon name="settings" size="sm" aria-hidden="true" />
                    </button>
                    <ul
                        id="adasiSearchZoomSettingsMenu"
                        popover="auto"
                        data-ui-dropdown-menu
                        role="menu"
                        aria-labelledby="adasiSearchZoomSettingsBtn"
                        class="dropdown-menu dropdown-menu-end ui-ag-command-menu__list"
                    >
                        <li role="presentation">
                            <button type="button" role="menuitem" class="dropdown-item ui-ag-command-menu__item" data-zoom-toggle-filter>
                                <x-ui.icon name="filter" size="xs" aria-hidden="true" />
                                <span>{{ __('table.toolbar.filter_row') }}</span>
                            </button>
                        </li>
                        <li role="presentation">
                            <button type="button" role="menuitem" class="dropdown-item ui-ag-command-menu__item" data-zoom-clear-filters aria-disabled="true">
                                <x-ui.icon name="filter-x" size="xs" aria-hidden="true" />
                                <span>{{ __('table.toolbar.clear_filters') }}</span>
                            </button>
                        </li>
                        <li role="presentation">
                            <button type="button" role="menuitem" class="dropdown-item ui-ag-command-menu__item" data-zoom-reset-sort>
                                <x-ui.icon name="rotate-ccw" size="xs" aria-hidden="true" />
                                <span>{{ __('table.lookup.reset_sort') }}</span>
                            </button>
                        </li>
                    </ul>
                </div>
            </div>
        </div>

        <div class="ui-filter-chips ui-lookup-modal__chips" data-zoom-search-chips hidden></div>

        <div class="ui-lookup-modal__grid-wrap" data-zoom-grid-wrap>
            <button
                type="button"
                class="ui-lookup-modal__corner-filter ui-focus-ring"
                data-zoom-corner-filter
                aria-pressed="true"
                aria-label="{{ __('table.toolbar.filter_row') }}"
                data-ui-tooltip="{{ __('table.toolbar.filter_row') }}"
                data-ui-tooltip-placement="left"
            >
                <x-ui.icon name="list-filter" size="xs" class="ui-filter-icon-on" aria-hidden="true" />
                <x-ui.icon name="list-filter-off" size="xs" class="ui-filter-icon-off" hidden aria-hidden="true" />
                <span class="ui-ag-corner-filter__dot" data-zoom-corner-dot hidden></span>
            </button>

            <div class="ui-lookup-modal__table-scroll" data-zoom-scroll>
                <table class="ui-lookup-modal__table" role="grid" aria-labelledby="adasiSearchZoomTitle" data-zoom-table>
                    <colgroup data-zoom-colgroup></colgroup>
                    <thead data-zoom-thead></thead>
                    <tbody data-zoom-tbody></tbody>
                </table>
            </div>

            {{-- Infor LN 6-button vertical scrollbar matching #adasiLookupModal --}}
            <div class="ui-ag-records-scroll ui-lookup-modal__rail" data-zoom-rail>
                <button type="button" tabindex="-1" class="ui-ag-records-scroll__arrow ui-ag-records-scroll__arrow--first" data-lookup-rail-nav="first" aria-label="{{ __('table.records.first_record') }}" aria-disabled="true" data-ui-tooltip="{{ __('table.records.first_record') }}" data-ui-tooltip-placement="left">
                    <x-ui.icon name="arrow-up-to-line" size="xs" aria-hidden="true" />
                </button>
                <button type="button" tabindex="-1" class="ui-ag-records-scroll__arrow ui-ag-records-scroll__arrow--prev-page" data-lookup-rail-nav="prev-page" aria-label="{{ __('table.records.previous_records') }}" aria-disabled="true" data-ui-tooltip="{{ __('table.records.previous_records') }}" data-ui-tooltip-placement="left">
                    <x-ui.icon name="chevrons-up" size="xs" aria-hidden="true" />
                </button>
                <button type="button" tabindex="-1" class="ui-ag-records-scroll__arrow ui-ag-records-scroll__arrow--up" data-lookup-rail-nav="up" aria-label="{{ __('table.records.previous_record') }}" aria-disabled="true" data-ui-tooltip="{{ __('table.records.previous_record') }}" data-ui-tooltip-placement="left">
                    <x-ui.icon name="chevron-up" size="xs" aria-hidden="true" />
                </button>
                <div class="ui-ag-records-scroll__track" role="scrollbar" aria-orientation="vertical" aria-label="{{ __('table.records.position_label') }}" aria-valuemin="0" aria-valuemax="0" aria-valuenow="0" data-zoom-rail-track>
                    <div class="ui-ag-records-scroll__thumb" data-zoom-rail-thumb></div>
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
                <span class="ui-lookup-modal__status-cell ui-lookup-modal__filter-badge" data-zoom-filter-status hidden>{{ __('table.lookup.filter_active') }}</span>
                <span class="ui-lookup-modal__status-cell ui-lookup-modal__summary ui-tabular-nums" data-zoom-summary></span>
            </div>
            <div class="ui-lookup-modal__status-right">
                <span class="ui-lookup-modal__status-cell ui-lookup-modal__entity-tag" data-zoom-field-tag></span>
            </div>
            <span class="tw:sr-only" aria-live="polite" data-zoom-live></span>
        </footer>
    </div>

    <template data-search-zoom-pick-icon>
        <svg viewBox="0 0 12 12" width="12" height="12" fill="none" stroke="currentColor" stroke-width="1.4" stroke-linejoin="round" aria-hidden="true">
            <polygon points="8.5,2.2 3,6 8.5,9.8" />
        </svg>
    </template>
    <template data-search-zoom-check-icon>
        <x-ui.icon name="check" size="xs" aria-hidden="true" />
    </template>
    <template data-adasi-grid-icon="circle"><x-ui.icon name="circle" size="xs" /></template>
    <template data-adasi-grid-icon="info"><x-ui.icon name="info" size="xs" /></template>
    <template data-adasi-grid-icon="circle-check"><x-ui.icon name="circle-check" size="xs" /></template>
    <template data-adasi-grid-icon="triangle-alert"><x-ui.icon name="triangle-alert" size="xs" /></template>
    <template data-adasi-grid-icon="circle-x"><x-ui.icon name="circle-x" size="xs" /></template>
    <template data-adasi-grid-icon="chevron-left"><x-ui.icon name="chevron-left" size="xs" /></template>
    <template data-adasi-grid-icon="chevron-right"><x-ui.icon name="chevron-right" size="xs" /></template>
    <template data-adasi-grid-icon="chevron-down"><x-ui.icon name="chevron-down" size="xs" /></template>
    <template data-adasi-grid-icon="chevron-up"><x-ui.icon name="chevron-up" size="xs" /></template>
    <template data-adasi-grid-icon="calendar-days"><x-ui.icon name="calendar-days" size="xs" /></template>
    <template data-adasi-grid-icon="check"><x-ui.icon name="check" size="xs" /></template>
    <template data-adasi-grid-icon="minus"><x-ui.icon name="minus" size="xs" /></template>
    <template data-adasi-grid-icon="clock"><x-ui.icon name="clock" size="xs" /></template>
    <template data-adasi-grid-icon="ban"><x-ui.icon name="ban" size="xs" /></template>
    <template data-adasi-grid-icon="search"><x-ui.icon name="search" size="xs" /></template>
    <template data-adasi-grid-icon="list-filter"><x-ui.icon name="list-filter" size="xs" /></template>
    <template data-adasi-grid-icon="x"><x-ui.icon name="x" size="xs" /></template>
    <script type="application/json" data-search-zoom-i18n>{!! json_encode($zoomI18n, $jsonFlags) !!}</script>
</dialog>
