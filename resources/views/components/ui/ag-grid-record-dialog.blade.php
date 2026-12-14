@props([
    'gridId',
    'title' => null,
])

{{--
    Infor LN record zoom for <x-ui.ag-grid record-dialog> (Flush / Infor Unified only): one row of the
    grid as a label / value form, with First / Previous / Next / Last over the displayed rows (a server
    grid only holds a window of its result; the hint says when more records lie outside it) and
    Open Detail Page when the row has a drill action. Values are the grid's own formatted cell text,
    so nothing is fetched. Behaviour: resources/js/grid/adasi-ag-record-dialog.js.
--}}
@php
    $dialogId = $gridId.'-record';
    $titleId = $dialogId.'-title';
    $contextId = $dialogId.'-context';
    $resolvedTitle = is_string($title) && trim($title) !== '' ? trim($title) : __('table.record_dialog.title');
    $navButtons = [
        'first' => ['icon' => 'chevrons-up', 'label' => __('table.records.first_record')],
        'previous' => ['icon' => 'chevron-up', 'label' => __('table.records.previous_record')],
        'next' => ['icon' => 'chevron-down', 'label' => __('table.records.next_record')],
        'last' => ['icon' => 'chevrons-down', 'label' => __('table.records.last_record')],
    ];
@endphp

<dialog
    id="{{ $dialogId }}"
    class="ui-native-dialog ui-ag-record-dialog"
    aria-labelledby="{{ $titleId }}"
    aria-describedby="{{ $contextId }}"
    closedby="any"
    data-adasi-grid-record-dialog
>
    <div class="modal-dialog">
        <div class="modal-content tw:rounded-ui-md tw:border tw:border-outline tw:bg-dialog tw:text-on-surface">
            <div class="modal-header tw:flex tw:items-center tw:justify-between tw:gap-3 tw:border-b tw:border-outline-variant tw:bg-surface-container tw:px-4 tw:py-3">
                <h2 id="{{ $titleId }}" class="modal-title tw:m-0 tw:min-w-0 tw:truncate tw:text-ui-base tw:font-bold tw:text-on-surface">{{ $resolvedTitle }}</h2>
                <x-ui.icon-button icon="x" variant="ghost" size="sm" :label="__('table.mmt_dialog.close')" data-ui-modal-close />
            </div>

            <div class="ui-ag-record-dialog__commands">
                <div role="toolbar" aria-label="{{ __('table.record_dialog.toolbar_label') }}" class="ui-ag-record-dialog__group">
                    <button type="button" class="ui-ag-command ui-motion ui-focus-ring" data-ui-modal-close>
                        <span class="ui-ag-command__label tw:font-bold">{{ __('table.mmt_dialog.close') }}</span>
                    </button>
                    <button type="button" class="ui-ag-command ui-motion ui-focus-ring" aria-disabled="true" data-record-dialog-detail hidden>
                        <x-ui.icon name="external-link" size="sm" aria-hidden="true" />
                        <span class="ui-ag-command__label">{{ __('table.mmt_dialog.open_detail') }}</span>
                    </button>
                </div>

                <div role="group" aria-label="{{ __('table.records.position_label') }}" class="ui-ag-record-dialog__group">
                    @foreach($navButtons as $where => $button)
                        <button
                            type="button"
                            class="ui-ag-command ui-ag-command--icon ui-motion ui-focus-ring"
                            aria-label="{{ $button['label'] }}"
                            data-ui-tooltip="{{ $button['label'] }}"
                            aria-disabled="true"
                            data-record-dialog-nav="{{ $where }}"
                        >
                            <x-ui.icon :name="$button['icon']" size="sm" aria-hidden="true" />
                        </button>
                    @endforeach
                    <span class="ui-ag-record-dialog__position ui-tabular-nums" data-record-dialog-position data-template="{{ __('table.record_dialog.position', ['current' => ':current', 'total' => ':total']) }}"></span>
                </div>
            </div>

            <div class="modal-body ui-ag-record-dialog__body">
                <p id="{{ $contextId }}" class="ui-ag-record-dialog__context" data-record-dialog-context></p>
                <dl class="ui-ag-record-dialog__fields" aria-label="{{ __('table.record_dialog.fields_label') }}" data-record-dialog-fields></dl>
                <p class="ui-ag-record-dialog__empty" data-record-dialog-empty hidden>{{ __('table.record_dialog.empty') }}</p>
                <p class="ui-ag-record-dialog__hint" data-record-dialog-window-hint hidden>{{ __('table.record_dialog.window_end') }}</p>
                <p class="tw:sr-only" aria-live="polite" data-record-dialog-status></p>
            </div>
        </div>
    </div>
</dialog>
