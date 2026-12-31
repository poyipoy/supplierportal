@props([
    'gridId',
    'title' => null,
])

{{--
    Infor LN "Print ..." session for <x-ui.ag-grid> (Flush / Infor Unified only). Device + Options tabs,
    Print... / Preview / Close commands, help and Personalization (Save / Clear / Get Defaults).
    Behaviour: resources/js/grid/adasi-ag-print.js. Sort By options are filled from the grid columns.
--}}
@php
    $dialogId = $gridId.'-print';
    $titleId = $dialogId.'-title';
    $summaryId = $dialogId.'-summary';
    $helpId = $dialogId.'-help';
    $resolvedTitle = is_string($title) && trim($title) !== ''
        ? __('table.print_dialog.title', ['title' => trim($title)])
        : __('table.print_dialog.title_generic');
    $fieldClass = 'ui-select ui-motion tw:cursor-pointer tw:min-h-[var(--ui-control-height-sm)] tw:w-full tw:rounded-ui-sm tw:border tw:border-outline-strong tw:bg-surface tw:px-2 tw:py-1 tw:text-ui-sm tw:text-on-surface tw:focus:border-primary tw:focus:ring-2 tw:focus:ring-primary tw:disabled:cursor-not-allowed tw:disabled:opacity-50';
    $labelClass = 'tw:text-ui-sm tw:text-on-surface tw:justify-self-end tw:text-right';
@endphp

<dialog
    id="{{ $dialogId }}"
    class="ui-native-dialog ui-ag-print-dialog"
    aria-labelledby="{{ $titleId }}"
    aria-describedby="{{ $summaryId }}"
    data-adasi-grid-print-dialog
    data-print-title="{{ is_string($title) ? trim($title) : '' }}"
>
    <div class="modal-dialog">
        <form method="dialog" class="modal-content tw:rounded-ui-md tw:border tw:border-outline tw:bg-dialog tw:text-on-surface" data-print-form novalidate>
            <div class="modal-header tw:flex tw:items-center tw:justify-between tw:gap-3 tw:border-b tw:border-outline-variant tw:bg-surface-container tw:px-4 tw:py-3">
                <h3 id="{{ $titleId }}" class="modal-title tw:m-0 tw:text-ui-base tw:font-bold tw:text-on-surface">{{ $resolvedTitle }}</h3>
                <x-ui.icon-button icon="x" variant="ghost" size="sm" :label="__('table.print_dialog.close')" data-ui-modal-close />
            </div>

            <div class="ui-ag-print-dialog__commands tw:flex tw:items-center tw:justify-between tw:gap-2 tw:border-b tw:border-outline-variant tw:px-3 tw:py-1.5">
                <div role="toolbar" aria-label="{{ __('table.print_dialog.commands_label') }}" class="tw:flex tw:flex-wrap tw:items-center tw:gap-1">
                    <button type="button" class="ui-ag-command ui-motion ui-focus-ring" data-print-action="print">
                        <span class="ui-ag-command__label tw:font-bold">{{ __('table.print_dialog.print') }}</span>
                    </button>
                    <button type="button" class="ui-ag-command ui-motion ui-focus-ring" data-print-action="preview">
                        <span class="ui-ag-command__label tw:font-bold">{{ __('table.print_dialog.preview') }}</span>
                    </button>
                    <button type="button" class="ui-ag-command ui-motion ui-focus-ring" data-ui-modal-close>
                        <span class="ui-ag-command__label tw:font-bold">{{ __('table.print_dialog.close') }}</span>
                    </button>
                </div>
                <div class="tw:flex tw:items-center tw:gap-1">
                    <button
                        type="button"
                        class="ui-ag-command ui-ag-command--icon ui-motion ui-focus-ring"
                        aria-label="{{ __('table.print_dialog.help') }}"
                        aria-expanded="false"
                        aria-controls="{{ $helpId }}"
                        data-ui-tooltip="{{ __('table.print_dialog.help') }}"
                        data-print-help-toggle
                    >
                        <x-ui.icon name="circle-help" size="sm" aria-hidden="true" />
                    </button>
                    <x-ui.grid-command-menu :id="$dialogId.'-personalization'" :label="__('table.print_dialog.personalization')" icon="settings" icon-only align="end">
                        <x-ui.grid-command-item icon="save" data-print-defaults="save">{{ __('table.print_dialog.save_defaults') }}</x-ui.grid-command-item>
                        <x-ui.grid-command-item icon="rotate-ccw" data-print-defaults="clear">{{ __('table.print_dialog.clear_defaults') }}</x-ui.grid-command-item>
                        <x-ui.grid-command-item icon="download" data-print-defaults="get">{{ __('table.print_dialog.get_defaults') }}</x-ui.grid-command-item>
                    </x-ui.grid-command-menu>
                </div>
            </div>

            <p id="{{ $helpId }}" class="tw:m-0 tw:border-b tw:border-outline-variant tw:bg-surface-container tw:px-4 tw:py-2 tw:text-ui-xs tw:text-on-surface-variant" data-print-help hidden>{{ __('table.print_dialog.help_text') }}</p>

            <div class="modal-body tw:grid tw:content-start tw:gap-3 tw:px-4 tw:pt-2 tw:pb-4">
                <x-ui.tab-list
                    :label="__('table.print_dialog.tabs_label')"
                    :tabs="[
                        ['id' => $dialogId.'-device', 'label' => __('table.print_dialog.tab_device')],
                        ['id' => $dialogId.'-options', 'label' => __('table.print_dialog.tab_options')],
                    ]"
                />

                <div id="{{ $dialogId }}-device" role="tabpanel" aria-labelledby="{{ $dialogId }}-device-tab" tabindex="0" class="active">
                    <div class="ui-ag-print-dialog__fields tw:grid tw:grid-cols-[minmax(6rem,max-content)_minmax(0,22rem)] tw:items-center tw:gap-x-3 tw:gap-y-2">
                        <label for="{{ $dialogId }}-device-name" class="{{ $labelClass }}">
                            {{ __('table.print_dialog.device_name') }}<span class="tw:text-error" aria-hidden="true">*</span><span class="tw:sr-only"> {{ __('common.required') }}</span>
                        </label>
                        <select id="{{ $dialogId }}-device-name" class="{{ $fieldClass }}" required data-print-field="device">
                            <option value="preview">{{ __('table.print_dialog.device_preview') }}</option>
                            <option value="download">{{ __('table.print_dialog.device_download') }}</option>
                        </select>

                        <span class="{{ $labelClass }}">{{ __('table.print_dialog.status') }}</span>
                        <output class="tw:text-ui-sm" data-print-device-status>{{ __('table.print_dialog.status_ready') }}</output>

                        <span class="{{ $labelClass }}">{{ __('table.print_dialog.type') }}</span>
                        <output class="tw:text-ui-sm">{{ __('table.print_dialog.type_pdf') }}</output>

                        <span class="{{ $labelClass }}">{{ __('table.print_dialog.where') }}</span>
                        <output class="tw:text-ui-sm" data-print-device-where
                            data-preview="{{ __('table.print_dialog.where_preview') }}"
                            data-download="{{ __('table.print_dialog.where_download') }}">{{ __('table.print_dialog.where_preview') }}</output>

                        <span class="{{ $labelClass }}">{{ __('table.print_dialog.comment') }}</span>
                        <output class="tw:text-ui-sm" data-print-device-comment
                            data-preview="{{ __('table.print_dialog.comment_preview') }}"
                            data-download="{{ __('table.print_dialog.comment_download') }}">{{ __('table.print_dialog.comment_preview') }}</output>
                    </div>
                </div>

                <div id="{{ $dialogId }}-options" role="tabpanel" aria-labelledby="{{ $dialogId }}-options-tab" tabindex="0" hidden>
                    <h4 class="tw:m-0 tw:mb-2 tw:text-ui-sm tw:font-bold tw:text-on-surface">{{ __('table.print_dialog.options') }}</h4>

                    <fieldset class="tw:m-0 tw:mb-2 tw:flex tw:flex-wrap tw:items-center tw:gap-x-4 tw:gap-y-1 tw:border-0 tw:p-0" data-print-as-group>
                        <legend class="tw:float-left tw:mr-3 tw:p-0 tw:text-ui-sm tw:text-on-surface">{{ __('table.print_dialog.print_as') }}</legend>
                        <label class="tw:inline-flex tw:items-center tw:gap-1.5 tw:text-ui-sm">
                            <input type="radio" name="{{ $dialogId }}-print-as" value="document" class="tw:h-4 tw:w-4 tw:accent-primary" data-print-field="print_as">
                            {{ __('table.print_dialog.print_as_document') }}
                        </label>
                        <label class="tw:inline-flex tw:items-center tw:gap-1.5 tw:text-ui-sm">
                            <input type="radio" name="{{ $dialogId }}-print-as" value="list" class="tw:h-4 tw:w-4 tw:accent-primary" data-print-field="print_as" checked>
                            {{ __('table.print_dialog.print_as_list') }}
                        </label>
                    </fieldset>
                    <p class="tw:m-0 tw:mb-2 tw:text-ui-xs tw:text-on-surface-variant" role="note" data-print-as-note
                        data-partial="{{ __('table.print_dialog.documents_partial') }}"
                        data-fixed="{{ __('table.print_dialog.documents_fixed') }}" hidden></p>

                    <div class="tw:grid tw:grid-cols-[repeat(auto-fit,minmax(15rem,1fr))] tw:gap-x-6 tw:gap-y-2" data-print-list-options>
                        <div class="tw:flex tw:flex-col tw:gap-2">
                            <label class="tw:inline-flex tw:items-center tw:gap-2 tw:text-ui-sm">
                                <input type="checkbox" class="tw:h-4 tw:w-4 tw:accent-primary" data-print-field="lines" checked>
                                {{ __('table.print_dialog.lines') }}
                            </label>
                            <label class="tw:inline-flex tw:items-center tw:gap-2 tw:text-ui-sm">
                                <input type="checkbox" class="tw:h-4 tw:w-4 tw:accent-primary" aria-controls="{{ $dialogId }}-header-text-field" aria-expanded="false" data-print-field="header_text">
                                {{ __('table.print_dialog.header_text') }}
                            </label>
                        </div>
                        <div class="ui-ag-print-dialog__fields tw:grid tw:grid-cols-[minmax(6rem,max-content)_minmax(0,16rem)] tw:items-center tw:gap-x-3 tw:gap-y-2">
                            <label for="{{ $dialogId }}-sort-by" class="{{ $labelClass }}">{{ __('table.print_dialog.sort_by') }}</label>
                            <select id="{{ $dialogId }}-sort-by" class="{{ $fieldClass }}" data-print-field="sort_by">
                                <option value="">{{ __('table.print_dialog.sort_grid_order') }}</option>
                            </select>
                            <label for="{{ $dialogId }}-sort-direction" class="{{ $labelClass }}">{{ __('table.print_dialog.sort_direction') }}</label>
                            <select id="{{ $dialogId }}-sort-direction" class="{{ $fieldClass }}" data-print-field="sort_direction">
                                <option value="asc">{{ __('table.print_dialog.ascending') }}</option>
                                <option value="desc">{{ __('table.print_dialog.descending') }}</option>
                            </select>
                            <label for="{{ $dialogId }}-columns" class="{{ $labelClass }}">{{ __('table.print_dialog.columns') }}</label>
                            <select id="{{ $dialogId }}-columns" class="{{ $fieldClass }}" data-print-field="columns">
                                <option value="visible">{{ __('table.print_dialog.columns_visible') }}</option>
                                <option value="all">{{ __('table.print_dialog.columns_all') }}</option>
                            </select>
                            <label for="{{ $dialogId }}-paper" class="{{ $labelClass }}">{{ __('table.print_dialog.paper') }}</label>
                            <select id="{{ $dialogId }}-paper" class="{{ $fieldClass }}" data-print-field="paper">
                                <option value="a4">{{ __('table.print_dialog.paper_a4') }}</option>
                                <option value="letter">{{ __('table.print_dialog.paper_letter') }}</option>
                            </select>
                            <label for="{{ $dialogId }}-orientation" class="{{ $labelClass }}">{{ __('table.print_dialog.orientation') }}</label>
                            <select id="{{ $dialogId }}-orientation" class="{{ $fieldClass }}" data-print-field="orientation">
                                <option value="portrait">{{ __('table.print_dialog.portrait') }}</option>
                                <option value="landscape">{{ __('table.print_dialog.landscape') }}</option>
                            </select>
                        </div>
                        <div id="{{ $dialogId }}-header-text-field" class="tw:col-span-full tw:grid tw:gap-1.5" data-print-header-text-field hidden>
                            <label for="{{ $dialogId }}-header-text" class="tw:text-ui-sm tw:font-semibold tw:text-on-surface">{{ __('table.print_dialog.header_text_label') }}</label>
                            <textarea id="{{ $dialogId }}-header-text" rows="3" maxlength="2000" aria-describedby="{{ $dialogId }}-header-text-hint"
                                class="tw:w-full tw:rounded-ui-sm tw:border tw:border-outline-strong tw:bg-surface tw:px-2 tw:py-1 tw:text-ui-sm tw:text-on-surface tw:focus:border-primary tw:focus:ring-2 tw:focus:ring-primary"
                                data-print-header-text></textarea>
                            <p id="{{ $dialogId }}-header-text-hint" class="tw:m-0 tw:text-ui-xs tw:text-on-surface-variant">{{ __('table.print_dialog.header_text_hint') }}</p>
                        </div>
                    </div>
                </div>
            </div>

            <div class="tw:flex tw:flex-wrap tw:items-center tw:justify-between tw:gap-2 tw:border-t tw:border-outline-variant tw:px-4 tw:py-2 tw:text-ui-xs tw:text-on-surface-variant">
                <span id="{{ $summaryId }}" class="ui-tabular-nums" data-print-summary></span>
                <span role="status" aria-live="polite" data-print-status></span>
            </div>
        </form>
    </div>
</dialog>
