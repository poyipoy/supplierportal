@props([
    'id',
    'title' => null,
])

{{--
    Infor LN chart dialog: an enlarged view of a page chart. Commands Close / Modify Chart /
    Refresh Chart, First / Previous / Next / Last record, chart type list, centered title and
    subtitle, legend below the plot. The page registers a provider in
    window.AdasiChartDialogProviders[id]; behaviour lives in resources/js/chart-dialog.js.
    Open it with a trigger carrying data-ui-modal-open="#{id}".
--}}
@php
    $titleId = $id.'-heading';
    $resolvedHeading = is_string($title) && trim($title) !== '' ? trim($title) : __('charts.dialog.heading');
    $typeId = $id.'-type';
    $navButtons = [
        'first' => ['icon' => 'chevrons-up', 'label' => __('table.records.first_record')],
        'previous' => ['icon' => 'chevron-up', 'label' => __('table.records.previous_record')],
        'next' => ['icon' => 'chevron-down', 'label' => __('table.records.next_record')],
        'last' => ['icon' => 'chevrons-down', 'label' => __('table.records.last_record')],
    ];
@endphp

<dialog
    id="{{ $id }}"
    class="ui-native-dialog ui-chart-dialog"
    aria-labelledby="{{ $titleId }}"
    closedby="any"
    data-adasi-chart-dialog
>
    <div class="modal-dialog modal-xl">
        <div class="modal-content tw:rounded-ui-md tw:border tw:border-outline tw:bg-dialog tw:text-on-surface">
            <div class="modal-header tw:flex tw:items-center tw:justify-between tw:gap-3 tw:border-b tw:border-outline-variant tw:bg-surface-container tw:px-4 tw:py-3">
                <h2 id="{{ $titleId }}" class="modal-title tw:m-0 tw:text-ui-base tw:font-bold tw:text-on-surface">{{ $resolvedHeading }}</h2>
                <x-ui.icon-button icon="x" variant="ghost" size="sm" :label="__('charts.dialog.close')" data-ui-modal-close />
            </div>

            <div class="ui-chart-dialog__commands">
                <div role="toolbar" aria-label="{{ __('charts.dialog.commands') }}" class="ui-chart-dialog__group">
                    <button type="button" class="ui-ag-command ui-motion ui-focus-ring" data-ui-modal-close>
                        <span class="ui-ag-command__label tw:font-bold">{{ __('charts.dialog.close') }}</span>
                    </button>
                    <button type="button" class="ui-ag-command ui-motion ui-focus-ring" aria-expanded="false" aria-controls="{{ $id }}-modify" data-chart-dialog-modify hidden>
                        <x-ui.icon name="sliders-horizontal" size="sm" aria-hidden="true" />
                        <span class="ui-ag-command__label">{{ __('charts.dialog.modify') }}</span>
                    </button>
                    <button
                        type="button"
                        class="ui-ag-command ui-motion ui-focus-ring"
                        aria-disabled="false"
                        data-chart-dialog-refresh
                        data-busy-label="{{ __('charts.dialog.refreshing') }}"
                        data-done-label="{{ __('charts.dialog.refreshed') }}"
                        data-failed-label="{{ __('charts.load_failed') }}"
                        hidden
                    >
                        <x-ui.icon name="refresh-cw" size="sm" aria-hidden="true" />
                        <span class="ui-ag-command__label">{{ __('charts.dialog.refresh') }}</span>
                    </button>
                </div>

                <div role="group" aria-label="{{ __('table.records.position_label') }}" class="ui-chart-dialog__group">
                    @foreach($navButtons as $where => $button)
                        <button
                            type="button"
                            class="ui-ag-command ui-ag-command--icon ui-motion ui-focus-ring"
                            aria-label="{{ $button['label'] }}"
                            data-ui-tooltip="{{ $button['label'] }}"
                            aria-disabled="true"
                            data-chart-dialog-nav="{{ $where }}"
                        >
                            <x-ui.icon :name="$button['icon']" size="sm" aria-hidden="true" />
                        </button>
                    @endforeach
                    <span class="ui-chart-dialog__position ui-tabular-nums" data-chart-dialog-position data-template="{{ __('charts.dialog.position', ['current' => ':current', 'total' => ':total']) }}"></span>
                </div>

                <div class="ui-chart-dialog__group ui-chart-dialog__type">
                    <label for="{{ $typeId }}" class="ui-chart-dialog__type-label">{{ __('charts.dialog.type') }}</label>
                    <select id="{{ $typeId }}" class="ui-select ui-select--sm ui-chart-dialog__select" data-chart-dialog-type>
                        <option value="bar">{{ __('charts.dialog.type_bar') }}</option>
                        <option value="barH">{{ __('charts.dialog.type_bar_horizontal') }}</option>
                        <option value="line">{{ __('charts.dialog.type_line') }}</option>
                    </select>
                </div>
            </div>

            <div id="{{ $id }}-modify" class="ui-chart-dialog__modify" role="group" aria-label="{{ __('charts.dialog.axis') }}" data-chart-dialog-modify-panel hidden>
                <span class="ui-chart-dialog__type-label" aria-hidden="true">{{ __('charts.dialog.axis') }}</span>
                <div class="ui-chart-dialog__choices" data-chart-dialog-axes></div>
            </div>

            <div class="modal-body ui-chart-dialog__body">
                <div class="ui-chart-dialog__caption">
                    <p class="ui-chart-dialog__title" data-chart-dialog-title></p>
                    <p class="ui-chart-dialog__subtitle" data-chart-dialog-subtitle hidden></p>
                </div>
                <div data-chart-dialog-plot>
                    <x-ui.chart
                        :id="$id.'-canvas'"
                        :label="$resolvedHeading"
                        plot-class="ui-chart-dialog__plot"
                        :summary-sr-only="true"
                    />
                </div>
                <p class="ui-chart-dialog__empty" data-chart-dialog-empty hidden>{{ __('charts.js.summary_empty') }}</p>
                <p class="tw:sr-only" aria-live="polite" data-chart-dialog-status></p>
            </div>
        </div>
    </div>
</dialog>
