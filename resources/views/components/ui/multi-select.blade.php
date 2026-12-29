@props([
    'name',
    'id' => null,
    'label' => null,
    'helper' => null,
    'error' => null,
    'value' => [],
    'options' => [],
    'placeholder' => __('common.select.placeholder'),
    'disabledPlaceholder' => __('common.select.choose_po'),
    'searchPlaceholder' => __('common.select.search_number'),
    'required' => false,
    'disabled' => false,
    'emptyMessage' => __('common.select.empty'),
    'eventName' => null,
    'itemUnitLabel' => 'GR',
    'currencyPrefix' => 'Rp',
    'size' => 'md',
    'labelClass' => 'tw:text-ui-sm tw:font-semibold tw:text-on-surface',
    'clearLabel' => null,
    'selectedCountTemplate' => null,
    'maxSelection' => null,
    'dataFilterName' => null,
])

@php
    $inputBaseName = rtrim($name, '[]');
    $resolvedId = $id ?: preg_replace('/[^A-Za-z0-9_-]+/', '-', $inputBaseName);
    $validationKey = trim(preg_replace('/\[([^\]]*)\]/', '.$1', $inputBaseName), '.');
    $message = $error ?: (isset($errors) && $errors->has($validationKey) ? $errors->first($validationKey) : null);
    $resolvedClearTitle = $clearLabel ?? ($itemUnitLabel === 'GR' ? __('common.select.clear_gr') : __('common.select.clear_all'));
    $resolvedSelectedTemplate = $selectedCountTemplate ?? ($itemUnitLabel === 'GR' ? __('common.select.gr_selected') : __('common.select.items_selected'));
    
    // Normalisasi nilai awal
    $rawVal = old($validationKey, $value);
    if (!is_array($rawVal) && !($rawVal instanceof \Illuminate\Support\Collection)) {
        $rawVal = !empty($rawVal) ? [$rawVal] : [];
    }
    $resolvedValues = collect($rawVal)->map(fn ($v) => (string) $v)->values()->all();

    $helperId = $helper ? $resolvedId . '-help' : null;
    $errorId = $message ? $resolvedId . '-error' : null;
    $describedBy = collect([$helperId, $errorId])->filter()->implode(' ');

    // Normalisasi opsi awal
    $normalizedOptions = collect($options)->map(function ($item, $key) {
        if (is_array($item)) {
            $val = (string) ($item['value'] ?? $key);
            $lbl = (string) ($item['label'] ?? '');
            $desc = isset($item['description']) ? (string) $item['description'] : null;
            $sub = isset($item['sublabel']) ? (string) $item['sublabel'] : null;
            $amt = isset($item['amount']) ? (float) $item['amount'] : 0.0;
            $qty = isset($item['qty']) ? (float) $item['qty'] : null;
            $date = isset($item['date']) ? (string) $item['date'] : null;
            $dateFormatted = isset($item['dateFormatted']) ? (string) $item['dateFormatted'] : null;
            $keywords = (string) ($item['searchKeywords'] ?? ($lbl . ' ' . ($desc ?? '') . ' ' . ($sub ?? '') . ' ' . $amt));
            $dataset = is_array($item['dataset'] ?? null) ? $item['dataset'] : [];
            return [
                'value' => $val,
                'label' => $lbl,
                'description' => $desc,
                'sublabel' => $sub ?? ($date ? __('js.select.date', ['date' => $dateFormatted ?? $date]) : null),
                'amount' => $amt,
                'qty' => $qty,
                'uom' => $item['uom'] ?? null,
                'receipt_amount' => isset($item['receipt_amount']) && $item['receipt_amount'] !== null ? (float) $item['receipt_amount'] : null,
                'quantityLabel' => $item['quantityLabel'] ?? null,
                'date' => $date,
                'dateFormatted' => $dateFormatted,
                'searchKeywords' => strtolower($keywords),
                'dataset' => $dataset,
            ];
        }
        return [
            'value' => (string) $key,
            'label' => (string) $item,
            'description' => null,
            'sublabel' => null,
            'amount' => 0.0,
            'qty' => null,
            'date' => null,
            'dateFormatted' => null,
            'searchKeywords' => strtolower((string) $item),
            'dataset' => [],
        ];
    })->values()->all();
@endphp

<div
    {{ $attributes->only('class')->class(['tw:grid tw:gap-1.5 tw:relative tw:min-w-0']) }}
    data-unit-label="{{ $itemUnitLabel }}"
    data-currency-prefix="{{ $currencyPrefix }}"
    data-max-selection="{{ $maxSelection ?? '' }}"
    x-data="adasiMultiSelect"
    @if($eventName)
        x-on:{{ $eventName }}.window="handleCustomOptionsEvent($event)"
    @endif
    x-on:set-multi-options.window="handleSetOptionsEvent($event)"
    x-on:set-multi-value.window="handleSetValueEvent($event)"
    @click.outside="close(false)"
    x-on:pointerdown.window="handleWindowPointerDown($event)"
    x-on:adasi:dismiss-overlays.window="handleWindowDismiss()"
    @keydown.escape.stop="close(true)"
    @focusout="handleFocusOut($event)"
>
    <script type="application/json" data-alpine-config>{!! json_encode([
        'id' => $resolvedId,
        'selectedValues' => $resolvedValues,
        // The dataset is already on the native <option>; the script treats a missing field as null.
        'options' => array_map(static fn (array $option): array => array_filter(
            \Illuminate\Support\Arr::except($option, 'dataset'),
            static fn ($field): bool => $field !== null,
        ), $normalizedOptions),
        'disabled' => (bool) $disabled,
        'hasError' => (bool) $message,
        'placeholder' => $placeholder,
        'disabledPlaceholder' => $disabledPlaceholder,
        'describedBy' => $describedBy,
        'selectedStateText' => __('common.select.selected_state'),
        'selectedCountTemplate' => $resolvedSelectedTemplate,
        'selectedWord' => __('common.select.selected'),
        'ofWord' => __('common.select.of'),
        'eventName' => $eventName ?? '',
    ], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_THROW_ON_ERROR) !!}</script>
    @if($label)
        <label id="{{ $resolvedId }}-label" for="{{ $resolvedId }}" class="{{ $labelClass }}" @mousedown.prevent @click.prevent="focusTrigger()">
            {{ $label }}
            @if($required)<span class="tw:text-error" aria-hidden="true">*</span><span class="tw:sr-only"> {{ __('common.required') }}</span>@endif
        </label>
    @endif

    {{-- Native hidden multi-select for robust Laravel Form Submission & Validation --}}
    <select
        id="{{ $resolvedId }}"
        name="{{ $name }}"
        multiple
        x-ref="nativeMultiSelect"
        @if($dataFilterName) data-filter-name="{{ $dataFilterName }}" @endif
        @required($required)
        x-bind:disabled="isDisabled"
        @if($describedBy) aria-describedby="{{ $describedBy }}" @endif
        @if($message) aria-invalid="true" @endif
        x-on:invalid.prevent="handleNativeInvalid()"
        x-on:focus="handleNativeFocus()"
        tabindex="-1"
        style="position: absolute; width: 1px; height: 1px; padding: 0; margin: -1px; overflow: hidden; clip: rect(0, 0, 0, 0); border: 0;"
    >
        @foreach($normalizedOptions as $opt)
            <option value="{{ $opt['value'] }}" @foreach($opt['dataset'] ?? [] as $dataKey => $dataVal) data-{{ \Illuminate\Support\Str::kebab($dataKey) }}="{{ $dataVal }}" @endforeach @selected(in_array((string)$opt['value'], $resolvedValues, true))>{{ $opt['label'] }}</option>
        @endforeach
    </select>

    {{-- Trigger Button --}}
    <div class="tw:relative tw:flex tw:items-center tw:min-w-0">
        <button
            type="button"
            id="{{ $resolvedId }}-trigger"
            x-ref="triggerButton"
            @if($label) aria-labelledby="{{ $resolvedId }}-label {{ $resolvedId }}-trigger" @endif
            :aria-describedby="describedByAttr"
            :aria-invalid="invalidAttr"
            @click="toggle()"
            @keydown.arrow-down.prevent="handleTriggerDown()"
            @keydown.enter.prevent="toggle()"
            @keydown.space.prevent="toggle()"
            x-bind:disabled="isDisabled"
            role="combobox"
            aria-haspopup="listbox"
            :aria-expanded="open"
            aria-controls="{{ $resolvedId }}-listbox"
            class="ui-motion tw:cursor-pointer tw:flex {{ $size === 'sm' ? 'tw:min-h-[var(--ui-control-height-sm)] tw:px-2.5 tw:py-1' : 'tw:min-h-[var(--ui-control-height-md)] tw:px-3 tw:py-2' }} tw:w-full tw:min-w-0 tw:items-center tw:justify-between tw:gap-2 tw:rounded-ui-sm tw:border tw:bg-surface tw:text-start tw:text-ui-sm tw:text-on-surface tw:shadow-none ui-focus-ring tw:hover:border-primary tw:hover:bg-surface-container-low tw:disabled:cursor-not-allowed tw:disabled:bg-surface-container tw:disabled:opacity-60"
            :class="triggerClass"
        >
            <div class="tw:flex-1 tw:min-w-0" :class="triggerInnerClass">
                <template x-if="summaryHasCount">
                    <div class="tw:flex tw:min-w-0 tw:flex-wrap tw:items-center tw:gap-x-2 tw:gap-y-0.5">
                        <span
                            class="ui-tabular-nums tw:inline-flex tw:shrink-0 tw:items-center tw:px-2 tw:py-0.5 tw:rounded-full tw:text-ui-xs tw:font-bold tw:bg-primary/10 tw:text-primary"
                            x-text="summaryBadgeText"
                        ></span>
                        <span class="ui-tabular-nums tw:min-w-0 tw:max-w-full tw:font-semibold tw:text-on-surface tw:break-words" style="overflow-wrap: anywhere;" x-text="summaryText"></span>
                        <template x-if="summaryHasTotal">
                            <span class="ui-tabular-nums tw:min-w-0 tw:max-w-full tw:font-semibold tw:text-primary tw:break-words" style="overflow-wrap: anywhere;" x-text="summaryTotalText"></span>
                        </template>
                    </div>
                </template>
                <template x-if="summaryIsEmpty">
                    <span class="tw:block tw:truncate tw:text-on-surface-variant" x-text="summaryText"></span>
                </template>
            </div>

            <x-ui.icon
                name="chevron-down"
                size="sm"
                class="tw:shrink-0 tw:text-on-surface-variant ui-motion"
                x-bind:class="chevronClass"
            />
        </button>

        <template x-if="showClearButton">
            <button
                type="button"
                @click.stop="clearAllAndFocusTrigger()"
                class="tw:absolute tw:end-8 tw:z-10 tw:inline-flex tw:size-6 tw:items-center tw:justify-center tw:rounded-full tw:border-0 tw:bg-transparent tw:p-0 tw:text-on-surface-variant tw:hover:text-error tw:hover:bg-surface-container tw:cursor-pointer ui-motion ui-focus-ring"
                title="{{ $resolvedClearTitle }}"
                aria-label="{{ __('common.select.clear_all') }}"
            >
                <x-ui.icon name="x" size="sm" class="tw:w-3.5 tw:h-3.5" />
            </button>
        </template>
    </div>

    {{-- Dropdown Menu Popover --}}
    <div
        id="{{ $resolvedId }}-popover"
        x-ref="popover"
        x-show="open"
        x-cloak
        x-transition:enter="ui-motion tw:transition tw:ease-out tw:duration-150"
        x-transition:enter-start="tw:opacity-0 tw:translate-y-1"
        x-transition:enter-end="tw:opacity-100 tw:translate-y-0"
        x-transition:leave="ui-motion tw:transition tw:ease-in tw:duration-100"
        x-transition:leave-start="tw:opacity-100 tw:translate-y-0"
        x-transition:leave-end="tw:opacity-0 tw:translate-y-1"
        class="tw:absolute tw:top-full tw:left-0 tw:right-0 tw:mt-1.5 tw:z-dropdown tw:rounded-ui-md tw:border tw:border-outline tw:bg-surface tw:shadow-ui-2 tw:overflow-hidden"
        style="background-color: var(--ui-menu-bg); z-index: calc(var(--ui-z-modal) + 10);"
    >
        <span class="tw:sr-only" role="status" aria-live="polite" x-text="statusAnnouncement"></span>

        {{-- Search Input in Popover --}}
        <div class="tw:p-1.5 tw:border-b tw:border-outline-variant tw:bg-surface-container-low">
            <label for="{{ $resolvedId }}-search" class="tw:sr-only">{{ $searchPlaceholder }}</label>
            <div style="position: relative; display: flex; align-items: center; width: 100%;">
                <span style="position: absolute; left: 10px; top: 50%; transform: translateY(-50%); width: 16px; height: 16px; pointer-events: none; display: flex; align-items: center; justify-content: center; z-index: 2;" class="tw:text-on-surface-variant" aria-hidden="true">
                    <x-ui.icon name="search" size="sm" class="tw:w-4 tw:h-4" />
                </span>
                <input
                    id="{{ $resolvedId }}-search"
                    type="text"
                    x-ref="searchInput"
                    x-model="search"
                    data-ignore-dirty="true"
                    aria-controls="{{ $resolvedId }}-listbox"
                    :aria-activedescendant="activedescendantAttr"
                    @keydown.arrow-down.prevent="navigate(1)"
                    @keydown.arrow-up.prevent="navigate(-1)"
                    @keydown.home.prevent="navigateHome()"
                    @keydown.end.prevent="navigateEnd()"
                    @keydown.enter.prevent="toggleHighlighted()"
                    placeholder="{{ $searchPlaceholder }}"
                    autocomplete="off"
                    class="ui-input ui-input--sm ui-motion"
                    style="padding-left: 2.25rem !important; padding-right: 2.25rem !important; font-size: 0.8125rem; width: 100%; position: relative; z-index: 1;"
                >
                <button
                    type="button"
                    x-show="hasSearch"
                    @mousedown.prevent
                    @click="clearSearchAndFocus()"
                    style="position: absolute; right: 8px; top: 50%; transform: translateY(-50%); width: 24px; height: 24px; display: flex; align-items: center; justify-content: center; background: transparent; border: 0; padding: 0; cursor: pointer; z-index: 2;"
                    class="tw:text-on-surface-variant tw:hover:text-on-surface tw:hover:bg-surface-container tw:rounded-full ui-motion ui-focus-ring"
                    aria-label="{{ __('common.select.clear_search') }}"
                >
                    <x-ui.icon name="x" size="sm" class="tw:w-3.5 tw:h-3.5" />
                </button>
            </div>
        </div>

        {{-- Header Shortcut Actions --}}
        <div class="tw:flex tw:flex-wrap tw:items-center tw:justify-between tw:gap-2 tw:px-3 tw:py-2 tw:bg-surface-container-low tw:border-b tw:border-outline-variant/40 tw:text-ui-xs">
            <span class="tw:text-on-surface-variant">
                {{ __('common.select.selected') }} <strong class="ui-tabular-nums tw:text-on-surface" x-text="selectedCount"></strong> {{ __('common.select.of') }} <span class="ui-tabular-nums" x-text="optionsCount"></span>
            </span>
            <div class="tw:flex tw:items-center tw:gap-1.5">
                <button
                    type="button"
                    @mousedown.prevent
                    @click="selectAll()"
                    class="tw:min-h-6 tw:px-1.5 tw:inline-flex tw:items-center tw:rounded-ui-xs tw:text-primary tw:hover:underline tw:font-semibold tw:bg-transparent tw:border-0 tw:cursor-pointer ui-focus-ring"
                >
                    {{ __('common.actions.all') }}
                </button>
                <span class="tw:text-on-surface-variant" aria-hidden="true">·</span>
                <button
                    type="button"
                    @mousedown.prevent
                    @click="clearAll()"
                    class="tw:min-h-6 tw:px-1.5 tw:inline-flex tw:items-center tw:rounded-ui-xs tw:text-on-surface-variant tw:hover:text-error tw:hover:underline tw:font-semibold tw:bg-transparent tw:border-0 tw:cursor-pointer ui-focus-ring"
                >
                    {{ __('common.actions.cancel') }}
                </button>
            </div>
        </div>

        {{-- Options List with Checkboxes --}}
        <div
            id="{{ $resolvedId }}-listbox"
            x-ref="optionsList"
            role="listbox"
            aria-multiselectable="true"
            @if($label) aria-labelledby="{{ $resolvedId }}-label" @endif
            class="tw:max-h-60 tw:overflow-y-auto tw:p-1 tw:space-y-0.5"
        >
            <template x-for="(opt, idx) in filteredOptions" :key="opt.value">
                <div
                    :id="optionId(idx)"
                    :data-option-index="idx"
                    @mousedown.prevent
                    @click="toggleOption(opt)"
                    @mouseenter="highlightOption(idx)"
                    role="option"
                    tabindex="-1"
                    :aria-selected="isSelected(opt.value)"
                    class="tw:flex tw:items-start tw:gap-3 tw:px-2.5 tw:py-2 tw:rounded-ui-sm tw:cursor-pointer ui-motion"
                    :class="optionClass(idx, opt)"
                >
                    {{-- Custom Checkbox UI --}}
                    <div
                        class="tw:mt-0.5 tw:w-4 tw:h-4 tw:rounded-ui-xs tw:border tw:flex tw:items-center tw:justify-center tw:shrink-0 ui-motion"
                        :class="optionCheckboxClass(opt)"
                        aria-hidden="true"
                    >
                        <template x-if="isSelected(opt.value)">
                            <x-ui.icon name="check" size="xs" class="tw:w-3 tw:h-3 tw:stroke-[3]" />
                        </template>
                    </div>

                    <div class="tw:flex-1 tw:min-w-0 tw:grid tw:gap-1">
                        <div class="tw:flex tw:flex-wrap tw:items-baseline tw:justify-between tw:gap-x-3 tw:gap-y-0.5 tw:min-w-0">
                            <span class="ui-tabular-nums tw:min-w-0 tw:max-w-full tw:text-ui-sm tw:font-semibold tw:text-on-surface tw:break-words" style="overflow-wrap: anywhere;" x-text="opt.label"></span>
                            <template x-if="optionHasAmount(opt)">
                                <span class="ui-tabular-nums tw:ms-auto tw:max-w-full tw:text-end tw:text-ui-sm tw:font-semibold tw:text-primary tw:break-words" style="overflow-wrap: anywhere;" x-text="optionAmountFormatted(opt)"></span>
                            </template>
                        </div>

                        <template x-if="opt.description">
                            <p class="tw:m-0 tw:text-ui-xs tw:text-on-surface-variant tw:line-clamp-2 tw:break-words" style="overflow-wrap: anywhere;" :title="opt.description">
                                <span class="tw:font-semibold tw:text-on-surface">{{ __('common.fields.description') }}</span>
                                <span x-text="optionDescriptionText(opt)"></span>
                            </p>
                        </template>

                        <template x-if="optionHasSecondaryMeta(opt)">
                            <div class="tw:flex tw:flex-wrap tw:items-baseline tw:gap-x-4 tw:gap-y-0.5 tw:text-ui-xs tw:text-on-surface-variant tw:min-w-0">
                                <template x-if="optionHasQty(opt)">
                                    <span class="tw:inline-flex tw:flex-wrap tw:items-baseline tw:gap-x-1 tw:min-w-0">
                                        <span>{{ __('common.fields.qty') }}:</span>
                                        <strong class="ui-tabular-nums tw:font-semibold tw:text-on-surface tw:break-words" style="overflow-wrap: anywhere;" x-text="opt.quantityLabel"></strong>
                                        <span class="tw:text-on-surface" x-text="optionUomText(opt)"></span>
                                    </span>
                                </template>
                                <template x-if="opt.sublabel">
                                    <span class="ui-tabular-nums tw:min-w-0 tw:break-words" style="overflow-wrap: anywhere;" x-text="opt.sublabel"></span>
                                </template>
                            </div>
                        </template>
                    </div>
                </div>
            </template>

            {{-- Empty State --}}
            <div
                x-show="isEmptyResults"
                x-cloak
                class="tw:py-6 tw:px-3 tw:text-center tw:text-on-surface-variant"
            >
                <x-ui.icon name="search-x" size="md" class="tw:mx-auto tw:mb-1 tw:opacity-50" />
                <p class="tw:text-ui-xs tw:m-0">{{ $emptyMessage }}</p>
            </div>
        </div>

        {{-- Footer with Total Nominal & Done Button --}}
        <div class="tw:flex tw:flex-wrap tw:items-center tw:justify-between tw:gap-2 tw:p-2.5 tw:bg-surface-container-low tw:border-t tw:border-outline-variant">
            <div class="tw:min-w-0 tw:flex-1 tw:text-ui-xs tw:text-on-surface">
                <template x-if="hasTotalAmount">
                    <div class="tw:flex tw:flex-wrap tw:items-baseline tw:gap-x-1">
                        <span class="tw:text-on-surface-variant">{{ __('common.fields.total') }}</span>
                        <strong class="ui-tabular-nums tw:min-w-0 tw:text-primary tw:break-words" style="overflow-wrap: anywhere;" x-text="totalAmountFormatted"></strong>
                    </div>
                </template>
                <template x-if="noTotalAmount">
                    <span class="ui-tabular-nums tw:text-on-surface-variant" x-text="selectedFooterText"></span>
                </template>
            </div>
            <x-ui.button
                type="button"
                variant="primary"
                size="sm"
                @click="close(true)"
                class="tw:shrink-0"
            >
                <x-ui.icon name="check" size="sm" class="tw:me-1" /> {{ __('common.review.done') }}
            </x-ui.button>
        </div>
    </div>

    @if($helper)<p id="{{ $helperId }}" class="tw:m-0 tw:text-ui-xs tw:text-on-surface-variant">{{ $helper }}</p>@endif
    @if($message)
        <p id="{{ $errorId }}" class="tw:m-0 tw:flex tw:items-start tw:gap-1.5 tw:text-ui-xs tw:font-semibold tw:text-error" role="alert">
            <x-ui.icon name="circle-alert" size="sm" class="tw:mt-0.5" /><span>{{ $message }}</span>
        </p>
    @endif
</div>
