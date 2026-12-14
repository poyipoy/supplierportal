@props([
    'id',
    'title' => null,
    'searchName' => null,
    'initialSearch' => '',
    'includeGridFindInput' => false,
    'placeholder' => null,
    'searchLabel' => null,
    'i18n' => null,
])

@php
    $cleanTitle = is_string($title) ? trim($title) : '';
    $resolvedTitle = $cleanTitle !== ''
        ? __('table.search_dialog.title', ['title' => $cleanTitle])
        : __('table.search_dialog.title_generic');
    $resolvedSearchLabel = is_string($searchLabel) && trim($searchLabel) !== ''
        ? trim($searchLabel)
        : __('table.toolbar.search_label');
    $titleId = $id.'-title';
    $legendId = $id.'-by-legend';
    $fieldLabelId = $id.'-field-label';
    $textId = $id.'-text';
    $selectId = $id.'-select';
    $dateId = $id.'-date';
    $exactId = $id.'-exact';
    $hintId = $id.'-exact-hint';
    $cleanInitialSearch = trim((string) $initialSearch);
    $resolvedPlaceholder = is_string($placeholder) && trim($placeholder) !== ''
        ? trim($placeholder)
        : __('table.toolbar.search_placeholder');
    $dialogI18n = is_array($i18n) ? $i18n : __('table.search_dialog');
    $jsonFlags = JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT;
@endphp

<dialog
    id="{{ $id }}"
    class="ui-native-dialog ui-infor-dialog ui-search-dialog"
    aria-labelledby="{{ $titleId }}"
    closedby="any"
    data-adasi-search-dialog
    data-search-title-base="{{ $cleanTitle }}"
    data-search-global-label="{{ $resolvedSearchLabel }}"
>
    <div class="modal-dialog">
        <div class="modal-content tw:rounded-ui-md tw:border tw:border-outline tw:bg-dialog tw:text-on-surface">
            <div class="modal-header tw:flex tw:items-center tw:justify-between tw:gap-3">
                <h3 id="{{ $titleId }}" class="modal-title tw:m-0 tw:text-ui-base tw:font-bold tw:text-on-surface" data-search-title>{{ $resolvedTitle }}</h3>
                <x-ui.icon-button icon="x" variant="ghost" size="sm" :label="__('table.search_dialog.close')" data-ui-modal-close />
            </div>

            <div class="ui-infor-dialog__commands" role="toolbar" aria-label="{{ __('table.search_dialog.commands_label') }}">
                <div class="ui-infor-dialog__commands-group">
                    <button type="button" class="ui-ag-command ui-motion ui-focus-ring ui-search-dialog__ok" data-search-ok>
                        <span class="ui-ag-command__label tw:font-bold">{{ __('table.search_dialog.ok') }}</span>
                    </button>
                    <button type="button" class="ui-ag-command ui-motion ui-focus-ring" data-ui-modal-close data-search-cancel>
                        <span class="ui-ag-command__label tw:font-bold">{{ __('table.search_dialog.cancel') }}</span>
                    </button>
                    <button type="button" class="ui-ag-command ui-motion ui-focus-ring" data-search-clear>
                        <span class="ui-ag-command__label tw:font-bold">{{ __('table.search_dialog.clear_fields') }}</span>
                    </button>
                </div>
            </div>

            <div class="modal-body ui-search-dialog__body">
                <fieldset class="ui-search-dialog__fieldset" aria-labelledby="{{ $legendId }}">
                    <legend id="{{ $legendId }}" class="ui-search-dialog__heading">{{ __('table.search_dialog.search_by') }}</legend>
                    <div class="ui-search-dialog__radios" data-search-by-list></div>
                </fieldset>

                <div class="ui-search-dialog__criteria">
                    <label id="{{ $fieldLabelId }}" for="{{ $textId }}" class="ui-search-dialog__field-label" data-search-field-label>{{ __('table.search_dialog.all_fields') }}</label>
                    <div class="ui-search-dialog__control-host" data-search-control-host>
                        <div class="ui-browse-field ui-search-dialog__zoom-field" data-search-zoom-wrap>
                            <input
                                id="{{ $textId }}"
                                type="{{ $includeGridFindInput ? 'search' : 'text' }}"
                                @if($includeGridFindInput && is_string($searchName) && $searchName !== '') name="{{ $searchName }}" @endif
                                value="{{ $cleanInitialSearch }}"
                                class="ui-input ui-input--sm ui-focus-ring ui-search-dialog__input ui-search-dialog__zoom-input"
                                placeholder="{{ $resolvedPlaceholder }}"
                                aria-label="{{ $resolvedSearchLabel }}"
                                maxlength="200"
                                autocomplete="off"
                                autocorrect="off"
                                autocapitalize="none"
                                spellcheck="false"
                                autofocus
                                @if($includeGridFindInput) data-adasi-grid-find-input @endif
                                data-search-text-input
                            >
                            <div class="ui-browse-field__controls">
                                <button
                                    type="button"
                                    class="ui-browse-field__btn ui-browse-field__btn--zoom ui-focus-ring"
                                    data-search-zoom-btn
                                    aria-label="{{ __('table.search_dialog.zoom_button') }}"
                                    title="{{ __('table.search_dialog.zoom_button') }}"
                                    hidden
                                    disabled
                                >
                                    <x-ui.icon name="text-search" size="xs" aria-hidden="true" />
                                </button>
                            </div>
                        </div>
                        <select
                            id="{{ $selectId }}"
                            class="ui-select ui-select--sm ui-focus-ring ui-search-dialog__select"
                            data-search-select-input
                            hidden
                            disabled
                        ></select>
                        <div class="ui-search-dialog__date-wrap" data-search-date-wrap hidden>
                            <x-ui.date-picker size="sm" :id="$dateId" :name="$id.'_date'" />
                        </div>
                    </div>

                    <div class="ui-search-dialog__exact-wrap">
                        <label class="ui-search-dialog__exact-label" for="{{ $exactId }}">
                            <input
                                id="{{ $exactId }}"
                                type="checkbox"
                                class="ui-check"
                                data-search-exact
                            >
                            <span>{{ __('table.search_dialog.exact_match') }}</span>
                        </label>
                        <p id="{{ $hintId }}" class="ui-search-dialog__hint" data-search-exact-hint>
                            {{ __('table.search_dialog.exact_match_all_hint') }}
                        </p>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <script type="application/json" data-search-i18n>{!! json_encode($dialogI18n, $jsonFlags) !!}</script>
</dialog>
@pushOnce('scripts', 'adasi-search-zoom-dialog')
<x-ui.infor-search-zoom-dialog />
@endPushOnce
