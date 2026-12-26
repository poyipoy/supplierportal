@props([
    'name' => null,
    'id' => null,
    'label' => null,
    'helper' => null,
    'error' => null,
    'value' => null,
    'options' => [],
    'placeholder' => __('common.select.placeholder'),
    'searchPlaceholder' => __('common.select.search'),
    'required' => false,
    'disabled' => false,
    'emptyMessage' => __('common.select.empty'),
    'showSublabelOnTrigger' => true,
    'allowCustom' => false,
    'clearable' => true,
    'customOptionLabel' => null,
    'suggestionsUrl' => null,
    'remote' => false,
    'preloadOnOpen' => false,
    'exportFilterContext' => false,
    'maxlength' => 100,
    'size' => 'md',
    'dataFilterName' => null,
    'helperId' => null,
    'labelledBy' => null,
    'labelClass' => 'tw:text-ui-sm tw:font-semibold tw:text-on-surface',
    'selectAttributes' => [],
])

@php
    $showSub = filter_var($showSublabelOnTrigger, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) ?? true;
    $isClearable = filter_var($clearable, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) ?? true;
    $hasName = $name !== null && $name !== '';
    $resolvedId = $id ?: ($hasName ? preg_replace('/[^A-Za-z0-9_-]+/', '-', $name) : 'searchable-select-'.\Illuminate\Support\Str::random(6));
    $validationKey = $hasName ? trim(preg_replace('/\[([^\]]*)\]/', '.$1', $name), '.') : '';
    $message = $error ?: ($validationKey !== '' && isset($errors) && $errors->has($validationKey) ? $errors->first($validationKey) : null);
    $resolvedValue = $validationKey !== '' ? old($validationKey, $value) : $value;
    $resolvedHelperId = $helper ? ($helperId ?: $resolvedId . '-help') : null;
    $errorId = $message ? $resolvedId . '-error' : null;
    $describedBy = collect([$resolvedHelperId, $errorId])->filter()->implode(' ');

    $normalizedOptions = collect($options)->map(function ($item, $key) {
        if (is_array($item)) {
            $val = (string) ($item['value'] ?? $key);
            $lbl = (string) ($item['label'] ?? '');
            $sub = isset($item['sublabel']) ? (string) $item['sublabel'] : null;
            $badge = isset($item['badge']) ? (string) $item['badge'] : null;
            $badgeTone = isset($item['badgeTone']) ? (string) $item['badgeTone'] : 'neutral';
            $keywords = (string) ($item['searchKeywords'] ?? ($lbl . ' ' . ($sub ?? '') . ' ' . ($badge ?? '')));
            $dataset = is_array($item['dataset'] ?? null) ? $item['dataset'] : [];
            return [
                'value' => $val,
                'label' => $lbl,
                'sublabel' => $sub,
                'badge' => $badge,
                'badgeTone' => $badgeTone,
                'searchKeywords' => strtolower($keywords),
                'dataset' => $dataset,
            ];
        }
        return [
            'value' => (string) $key,
            'label' => (string) $item,
            'sublabel' => null,
            'badge' => null,
            'badgeTone' => 'neutral',
            'searchKeywords' => strtolower((string) $item),
            'dataset' => [],
        ];
    })->values()->all();

    $hasEmptyOption = collect($normalizedOptions)->contains(fn ($opt) => $opt['value'] === '');
    $asyncDescribedBy = trim(($describedBy ? $describedBy.' ' : '').$resolvedId.'-async-error');
@endphp

<div
    {{ $attributes->class(['tw:grid tw:content-start tw:gap-1.5 tw:relative tw:min-w-0']) }}
    x-data="searchableSelect"
    @click.outside="close(false)"
    x-on:pointerdown.window="handleWindowPointerDown($event)"
    x-on:adasi:dismiss-overlays.window="handleWindowDismiss()"
    @keydown.escape.stop="close(true)"
    @focusout="handleFocusOut($event)"
    x-on:set-select-value.window="handleSetValueEvent($event)"
    x-on:set-select-options.window="handleSetOptionsEvent($event)"
    x-on:set-select-disabled.window="handleSetDisabledEvent($event)"
>
    <script type="application/json" data-alpine-config>{!! json_encode([
        'name' => $hasName ? $name : '',
        'id' => $resolvedId,
        'describedBy' => $describedBy,
        'asyncDescribedBy' => $asyncDescribedBy,
        'serverInvalid' => (bool) $message,
        'selectedValue' => (string) ($resolvedValue ?? ''),
        'options' => $normalizedOptions,
        'allowCustom' => (bool) filter_var($allowCustom, FILTER_VALIDATE_BOOLEAN),
        'clearable' => (bool) $isClearable,
        'placeholder' => $placeholder,
        'suggestionsUrl' => $suggestionsUrl,
        'remoteSearch' => (bool) filter_var($remote, FILTER_VALIDATE_BOOLEAN),
        'preloadOnOpen' => (bool) filter_var($preloadOnOpen, FILTER_VALIDATE_BOOLEAN),
        'exportFilterContext' => (bool) filter_var($exportFilterContext, FILTER_VALIDATE_BOOLEAN),
        'disabled' => (bool) $disabled,
    ], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_THROW_ON_ERROR) !!}</script>
    @if($label)
        {{-- The native select is visually hidden; clicking the label moves focus to the combobox trigger. --}}
        <label id="{{ $resolvedId }}-label" for="{{ $resolvedId }}" class="{{ $labelClass }}" @mousedown.prevent @click.prevent="focusTrigger()">
            {{ $label }}
            @if($required)<span class="tw:text-error" aria-hidden="true">*</span><span class="tw:sr-only"> {{ __('common.required') }}</span>@endif
        </label>
    @endif

    {{-- Native Hidden Select for Form Submission and Validation --}}
    <select id="{{ $resolvedId }}" @if($hasName) name="{{ $name }}" @endif x-ref="nativeSelect" @if($dataFilterName) data-filter-name="{{ $dataFilterName }}" @endif @foreach($selectAttributes as $attrKey => $attrVal) @if($attrVal === true) {{ $attrKey }} @elseif($attrVal !== false && $attrVal !== null) {{ $attrKey }}="{{ $attrVal }}" @endif @endforeach @required($required) :disabled="isDisabled" @if($describedBy) aria-describedby="{{ $describedBy }}" @endif @if($message) aria-invalid="true" @endif x-on:invalid.capture="openPopover()" x-on:focus="handleNativeFocus()" tabindex="-1" style="position: absolute; width: 1px; height: 1px; padding: 0; margin: -1px; overflow: hidden; clip: rect(0, 0, 0, 0); border: 0;">
        @if(!$hasEmptyOption)
            <option value="">{{ $placeholder }}</option>
        @endif
        @foreach($normalizedOptions as $opt)
            <option value="{{ $opt['value'] }}" @selected((string) ($resolvedValue ?? '') === (string) $opt['value'])@foreach($opt['dataset'] ?? [] as $dataKey => $dataVal) data-{{ \Illuminate\Support\Str::kebab($dataKey) }}="{{ $dataVal }}"@endforeach>{{ $opt['label'] }}</option>
        @endforeach
    </select>

    {{-- Trigger Button + Popover Anchor --}}
    <div class="tw:relative tw:min-w-0">
    <div class="tw:relative tw:flex tw:items-center tw:min-w-0">
        <button
            type="button"
            id="{{ $resolvedId }}-trigger"
            x-ref="triggerButton"
            @if($label) aria-labelledby="{{ $resolvedId }}-label {{ $resolvedId }}-trigger" @elseif($labelledBy) aria-labelledby="{{ $labelledBy }}" @endif
            :aria-describedby="triggerDescribedByAttr"
            :aria-invalid="triggerInvalidAttr"
            @pointerdown="onTriggerPointerDown($event)"
            @click="onTriggerClick()"
            @keydown.arrow-down.prevent="handleTriggerDown()"
            @keydown.arrow-up.prevent="handleTriggerUp()"
            @keydown.enter.prevent="toggle()"
            :disabled="isDisabled"
            role="combobox"
            aria-haspopup="listbox"
            :aria-expanded="open"
            :aria-controls="listboxId"
            :data-ui-tooltip="triggerTooltipText"
            data-ui-tooltip-when="overflow"
            class="ui-searchable-select__trigger ui-motion tw:cursor-pointer tw:flex {{ $size === 'sm' ? 'tw:min-h-[var(--ui-control-height-sm)] tw:px-2.5 tw:py-1' : 'tw:min-h-[var(--ui-control-height-md)] tw:px-3 tw:py-2' }} tw:w-full tw:min-w-0 tw:items-center tw:justify-between tw:gap-2 tw:rounded-ui-sm tw:border tw:bg-surface tw:text-start tw:text-ui-sm tw:text-on-surface tw:shadow-none ui-focus-ring tw:hover:border-primary tw:hover:bg-surface-container-low tw:disabled:cursor-not-allowed tw:disabled:bg-surface-container tw:disabled:opacity-75"
            :class="triggerBorderClass"
        >
            <div class="tw:flex-1 tw:min-w-0 tw:truncate" :class="triggerInnerPadClass">
                <template x-if="selectedOption">
                    @if($showSub)
                        <div class="tw:flex tw:flex-col tw:gap-0.5 tw:min-w-0">
                            <span class="ui-tabular-nums tw:truncate" :class="selectedLabelClass" data-ui-tooltip-measure x-text="selectedOption.label"></span>
                            <template x-if="selectedOption.sublabel">
                                <span class="tw:text-ui-xs tw:text-on-surface-variant tw:truncate" x-text="selectedOption.sublabel"></span>
                            </template>
                        </div>
                    @else
                        <span class="ui-tabular-nums tw:truncate tw:block" :class="selectedLabelClass" data-ui-tooltip-measure x-text="selectedOption.label"></span>
                    @endif
                </template>
                <template x-if="noSelectedOption">
                    <span class="tw:text-on-surface-variant" x-text="placeholderText">{{ $placeholder }}</span>
                </template>
            </div>

            <x-ui.icon
                name="chevron-down"
                size="sm"
                class="tw:shrink-0 tw:text-on-surface-variant ui-motion"
                x-bind:class="chevronClass"
            />
        </button>

        <template x-if="shouldShowClear">
            <button
                type="button"
                @click.stop="clearAndFocusTrigger()"
                class="tw:absolute tw:end-8 tw:z-10 tw:inline-flex tw:size-6 tw:items-center tw:justify-center tw:rounded-full tw:border-0 tw:bg-transparent tw:p-0 tw:text-on-surface-variant tw:hover:text-error tw:hover:bg-surface-container tw:cursor-pointer ui-motion ui-focus-ring"
                title="{{ __('common.select.clear') }}"
                aria-label="{{ __('common.select.clear') }}"
            >
                <x-ui.icon name="x" size="sm" class="tw:w-3.5 tw:h-3.5" />
            </button>
        </template>
    </div>

    {{-- Dropdown Menu Popover --}}
    <div
        id="{{ $resolvedId }}-popover"
        x-ref="popover"
        popover="auto"
        data-adasi-searchable-select-popover
        @toggle="handlePopoverToggle($event)"
        @keydown.escape.prevent.stop="close(true)"
        class="ui-searchable-select__popover tw:z-dropdown tw:rounded-ui-md tw:border tw:border-outline tw:bg-surface tw:shadow-ui-2 tw:overflow-hidden"
    >
        {{-- Search Input in Popover --}}
        <div class="tw:shrink-0 tw:p-1.5 tw:border-b tw:border-outline-variant tw:bg-surface-container-low">
            <label for="{{ $resolvedId }}-search" class="tw:sr-only">{{ $searchPlaceholder }}</label>
            <div style="position: relative; display: flex; align-items: center; width: 100%;">
                <span aria-hidden="true" style="position: absolute; left: 10px; top: 50%; transform: translateY(-50%); width: 16px; height: 16px; pointer-events: none; display: flex; align-items: center; justify-content: center; z-index: 2;" class="tw:text-on-surface-variant">
                    <x-ui.icon name="search" size="sm" class="tw:w-4 tw:h-4" />
                </span>
                <input
                    id="{{ $resolvedId }}-search"
                    type="text"
                    x-ref="searchInput"
                    x-model="search"
                    data-ignore-dirty="true"
                    aria-autocomplete="list"
                    aria-controls="{{ $resolvedId }}-listbox"
                    :aria-activedescendant="searchActivedescendantAttr"
                    @keydown.arrow-down.prevent="navigate(1)"
                    @keydown.arrow-up.prevent="navigate(-1)"
                    @keydown.enter="handleSearchEnter($event)"
                    @keydown.tab="close(false)"
                    maxlength="{{ $maxlength }}"
                    placeholder="{{ $searchPlaceholder }}"
                    autocomplete="off"
                    class="ui-input ui-input--sm ui-motion"
                    style="padding-left: 2.25rem !important; padding-right: 2.25rem !important; font-size: 0.8125rem; width: 100%; position: relative; z-index: 1;"
                >
                <button
                    type="button"
                    x-show="hasSearchText"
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

        {{-- Options List --}}
        <div
            id="{{ $resolvedId }}-listbox"
            x-ref="optionsList"
            role="listbox"
            class="tw:flex-1 tw:min-h-0 tw:max-h-60 tw:overflow-y-auto tw:overscroll-contain tw:p-1 tw:space-y-0.5"
        >
            <template x-for="(opt, idx) in filteredOptions" :key="opt.value">
                <div
                    :id="optionId(idx)"
                    @mousedown.prevent
                    @click="select(opt)"
                    @mouseenter="highlightIndex(idx)"
                    role="option"
                    tabindex="-1"
                    :aria-selected="isOptionSelected(opt)"
                    class="tw:flex tw:items-start tw:justify-between tw:gap-2 tw:px-2.5 tw:py-2 tw:rounded-ui-sm tw:cursor-pointer ui-motion"
                    :class="optionRowClass(idx, opt)"
                >
                    <div class="tw:flex tw:flex-col tw:gap-0.5 tw:min-w-0 tw:flex-1">
                        <div class="tw:flex tw:flex-wrap tw:items-center tw:gap-x-2 tw:gap-y-1 tw:min-w-0">
                            <span class="ui-tabular-nums tw:min-w-0 tw:max-w-full tw:text-ui-sm tw:font-semibold tw:break-words" :class="optionLabelClass(opt)" style="overflow-wrap: anywhere;" x-text="opt.label"></span>
                            <template x-if="opt.badge">
                                <span
                                    class="tw:shrink-0 tw:inline-flex tw:items-center tw:px-1.5 tw:py-0.5 tw:rounded-full tw:text-ui-xs tw:font-bold tw:uppercase tw:tracking-wider"
                                    :class="optionBadgeClass(opt)"
                                    x-text="opt.badge"
                                ></span>
                            </template>
                        </div>
                        <template x-if="opt.sublabel">
                            <span class="ui-tabular-nums tw:min-w-0 tw:text-ui-xs tw:text-on-surface-variant tw:break-words" style="overflow-wrap: anywhere;" x-text="opt.sublabel"></span>
                        </template>
                    </div>

                    <div class="tw:shrink-0 tw:mt-0.5" x-show="isOptionSelected(opt)">
                        <x-ui.icon name="check" size="sm" class="tw:text-on-primary-container" />
                    </div>
                </div>
            </template>

            {{-- Creatable Custom Option --}}
            <template x-if="showCustomOption">
                <div
                    id="{{ $resolvedId }}-opt-custom"
                    @mousedown.prevent
                    @click="selectCustomFromSearch()"
                    @mouseenter="highlightCustom()"
                    role="option"
                    tabindex="-1"
                    class="tw:flex tw:items-center tw:gap-2 tw:p-2.5 tw:rounded-ui-sm tw:cursor-pointer tw:border tw:border-dashed tw:border-primary/40 tw:bg-primary/5 tw:hover:bg-primary/10 ui-motion"
                    :class="customOptionClass"
                >
                    <x-ui.icon name="plus-circle" size="sm" class="tw:text-primary tw:shrink-0" />
                    <div class="tw:min-w-0 tw:flex-1 tw:text-ui-xs tw:break-words" style="overflow-wrap: anywhere;">
                        <span class="tw:text-on-surface-variant">{{ $customOptionLabel ?: __('common.select.use_custom') }}: </span>
                        <span class="ui-tabular-nums tw:font-bold tw:text-primary" x-text="trimmedSearch"></span>
                    </div>
                </div>
            </template>

            {{-- Loading State --}}
            <div
                x-show="showLoadingState"
                x-cloak
                class="tw:py-4 tw:px-3 tw:text-center tw:text-on-surface-variant"
            >
                <p class="tw:text-ui-xs tw:m-0">{{ __('common.select.loading') }}</p>
            </div>

            {{-- Empty State --}}
            <div
                x-show="showEmptyState"
                x-cloak
                role="status"
                aria-live="polite"
                class="tw:py-6 tw:px-3 tw:text-center tw:text-on-surface-variant"
            >
                <x-ui.icon name="search-x" size="md" class="tw:mx-auto tw:mb-1 tw:opacity-50" />
                <p class="tw:text-ui-xs tw:m-0">{{ $emptyMessage }}</p>
            </div>
        </div>
    </div>
    </div>

    @if($helper)<p id="{{ $resolvedHelperId }}" class="tw:m-0 tw:text-ui-xs tw:text-on-surface-variant">{{ $helper }}</p>@endif
    @if($message)
        <p id="{{ $errorId }}" class="tw:m-0 tw:flex tw:items-start tw:gap-1.5 tw:text-ui-xs tw:font-semibold tw:text-error" role="alert">
            <x-ui.icon name="circle-alert" size="sm" class="tw:mt-0.5" /><span>{{ $message }}</span>
        </p>
    @endif
</div>
