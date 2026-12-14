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
    $matchCondition = $hasName
        ? '($event.detail?.name === '.\Illuminate\Support\Js::from($name).' || $event.detail?.id === '.\Illuminate\Support\Js::from($resolvedId).')'
        : '($event.detail?.id === '.\Illuminate\Support\Js::from($resolvedId).')';
@endphp

<div
    {{ $attributes->class(['tw:grid tw:content-start tw:gap-1.5 tw:relative tw:min-w-0']) }}
    x-data="searchableSelect({
        selectedValue: @js((string) ($resolvedValue ?? '')),
        options: @js($normalizedOptions),
        allowCustom: @js(filter_var($allowCustom, FILTER_VALIDATE_BOOLEAN)),
        clearable: @js($isClearable),
        placeholder: @js($placeholder),
        suggestionsUrl: @js($suggestionsUrl),
        remoteSearch: @js(filter_var($remote, FILTER_VALIDATE_BOOLEAN)),
        preloadOnOpen: @js(filter_var($preloadOnOpen, FILTER_VALIDATE_BOOLEAN)),
        exportFilterContext: @js(filter_var($exportFilterContext, FILTER_VALIDATE_BOOLEAN)),
        disabled: @js((bool) $disabled)
    })"
    @click.outside="close(false)"
    x-on:pointerdown.window="if (open && !$el.contains($event.target)) close(false)"
    x-on:adasi:dismiss-overlays.window="if (open) close(false)"
    @keydown.escape.stop="close(true)"
    @focusout="if ($event.relatedTarget && !$el.contains($event.relatedTarget)) close(false)"
    x-on:set-select-value.window="if ({{ $matchCondition }}) { setExternalValue($event.detail.value, Boolean($event.detail?.silent)); }"
    x-on:set-select-options.window="if ({{ $matchCondition }}) { setExternalOptions($event.detail.options, $event.detail); }"
    x-on:set-select-disabled.window="if ({{ $matchCondition }}) { isDisabled = Boolean($event.detail.disabled); if (isDisabled) close(false); }"
>
    @if($label)
        {{-- The native select is visually hidden; clicking the label moves focus to the combobox trigger. --}}
        <label id="{{ $resolvedId }}-label" for="{{ $resolvedId }}" class="{{ $labelClass }}" @mousedown.prevent @click.prevent="$refs.triggerButton?.focus()">
            {{ $label }}
            @if($required)<span class="tw:text-error" aria-hidden="true">*</span><span class="tw:sr-only"> {{ __('common.required') }}</span>@endif
        </label>
    @endif

    {{-- Native Hidden Select for Form Submission and Validation --}}
    <select id="{{ $resolvedId }}" @if($hasName) name="{{ $name }}" @endif x-ref="nativeSelect" @if($dataFilterName) data-filter-name="{{ $dataFilterName }}" @endif @foreach($selectAttributes as $attrKey => $attrVal) @if($attrVal === true) {{ $attrKey }} @elseif($attrVal !== false && $attrVal !== null) {{ $attrKey }}="{{ $attrVal }}" @endif @endforeach @required($required) :disabled="isDisabled" @if($describedBy) aria-describedby="{{ $describedBy }}" @endif @if($message) aria-invalid="true" @endif x-on:invalid.capture="openPopover()" x-on:focus="if (!open) $refs.triggerButton?.focus()" tabindex="-1" style="position: absolute; width: 1px; height: 1px; padding: 0; margin: -1px; overflow: hidden; clip: rect(0, 0, 0, 0); border: 0;">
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
            :aria-describedby="hasAsyncError ? @js(trim(($describedBy ? $describedBy.' ' : '').$resolvedId.'-async-error')) : (@js($describedBy) || null)"
            :aria-invalid="({{ $message ? 'true' : 'false' }} || hasAsyncError) ? 'true' : null"
            @pointerdown="onTriggerPointerDown($event)"
            @click="onTriggerClick()"
            @keydown.arrow-down.prevent="open ? navigate(1) : openPopover()"
            @keydown.arrow-up.prevent="open ? navigate(-1) : openPopover()"
            @keydown.enter.prevent="toggle()"
            :disabled="isDisabled"
            role="combobox"
            aria-haspopup="listbox"
            :aria-expanded="open"
            :aria-controls="'{{ $resolvedId }}-listbox'"
            :data-ui-tooltip="selectedOption?.label || ''"
            data-ui-tooltip-when="overflow"
            class="ui-searchable-select__trigger ui-motion tw:cursor-pointer tw:flex {{ $size === 'sm' ? 'tw:min-h-[var(--ui-control-height-sm)] tw:px-2.5 tw:py-1' : 'tw:min-h-[var(--ui-control-height-md)] tw:px-3 tw:py-2' }} tw:w-full tw:min-w-0 tw:items-center tw:justify-between tw:gap-2 tw:rounded-ui-sm tw:border tw:bg-surface tw:text-start tw:text-ui-sm tw:text-on-surface tw:shadow-none ui-focus-ring tw:hover:border-primary tw:hover:bg-surface-container-low tw:disabled:cursor-not-allowed tw:disabled:bg-surface-container tw:disabled:opacity-75"
            :class="{
                'tw:border-error': {{ $message ? 'true' : 'false' }} || hasAsyncError,
                'tw:border-outline-strong': !({{ $message ? 'true' : 'false' }} || hasAsyncError) && !open,
                'tw:border-primary tw:ring-2 tw:ring-primary/20': open
            }"
        >
            <div class="tw:flex-1 tw:min-w-0 tw:truncate" :class="clearable && selectedValue !== '' && selectedOption && !isDisabled ? 'tw:pe-8' : ''">
                <template x-if="selectedOption">
                    @if($showSub)
                        <div class="tw:flex tw:flex-col tw:gap-0.5 tw:min-w-0">
                            <span class="ui-tabular-nums tw:truncate" :class="selectedValue === '' ? 'tw:font-normal tw:text-on-surface-variant' : 'tw:font-semibold tw:text-on-surface'" data-ui-tooltip-measure x-text="selectedOption.label"></span>
                            <template x-if="selectedOption.sublabel">
                                <span class="tw:text-ui-xs tw:text-on-surface-variant tw:truncate" x-text="selectedOption.sublabel"></span>
                            </template>
                        </div>
                    @else
                        <span class="ui-tabular-nums tw:truncate tw:block" :class="selectedValue === '' ? 'tw:font-normal tw:text-on-surface-variant' : 'tw:font-semibold tw:text-on-surface'" data-ui-tooltip-measure x-text="selectedOption.label"></span>
                    @endif
                </template>
                <template x-if="!selectedOption">
                    <span class="tw:text-on-surface-variant" x-text="placeholderText">{{ $placeholder }}</span>
                </template>
            </div>

            <x-ui.icon
                name="chevron-down"
                size="sm"
                class="tw:shrink-0 tw:text-on-surface-variant ui-motion"
                x-bind:class="{ 'tw:rotate-180': open }"
            />
        </button>

        <template x-if="clearable && selectedValue !== '' && selectedOption && !isDisabled">
            <button
                type="button"
                @click.stop="clear(); $nextTick(() => $refs.triggerButton?.focus())"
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
                    :aria-activedescendant="highlightedIndex >= 0 ? (showCustomOption && highlightedIndex === filteredOptions.length ? '{{ $resolvedId }}-opt-custom' : '{{ $resolvedId }}-opt-' + highlightedIndex) : null"
                    @keydown.arrow-down.prevent="navigate(1)"
                    @keydown.arrow-up.prevent="navigate(-1)"
                    @keydown.enter="if ($event.isComposing || $event.keyCode === 229) return; $event.preventDefault(); selectHighlighted($event)"
                    @keydown.tab="close(false)"
                    maxlength="{{ $maxlength }}"
                    placeholder="{{ $searchPlaceholder }}"
                    autocomplete="off"
                    class="ui-input ui-input--sm ui-motion"
                    style="padding-left: 2.25rem !important; padding-right: 2.25rem !important; font-size: 0.8125rem; width: 100%; position: relative; z-index: 1;"
                >
                <button
                    type="button"
                    x-show="search.length > 0"
                    @mousedown.prevent
                    @click="search = ''; $refs.searchInput.focus()"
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
                    :id="'{{ $resolvedId }}-opt-' + idx"
                    @mousedown.prevent
                    @click="select(opt)"
                    @mouseenter="highlightedIndex = idx"
                    role="option"
                    tabindex="-1"
                    :aria-selected="String(opt.value) === String(selectedValue)"
                    class="tw:flex tw:items-start tw:justify-between tw:gap-2 tw:px-2.5 tw:py-2 tw:rounded-ui-sm tw:cursor-pointer ui-motion"
                    :class="{
                        'tw:bg-primary-container tw:text-on-primary-container': String(opt.value) === String(selectedValue) && idx !== highlightedIndex,
                        'tw:bg-primary-container tw:text-on-primary-container tw:ring-1 tw:ring-primary': String(opt.value) === String(selectedValue) && idx === highlightedIndex,
                        'tw:bg-surface-container-high tw:text-on-surface': String(opt.value) !== String(selectedValue) && idx === highlightedIndex,
                        'tw:hover:bg-surface-container-high': String(opt.value) !== String(selectedValue) && idx !== highlightedIndex
                    }"
                >
                    <div class="tw:flex tw:flex-col tw:gap-0.5 tw:min-w-0 tw:flex-1">
                        <div class="tw:flex tw:flex-wrap tw:items-center tw:gap-x-2 tw:gap-y-1 tw:min-w-0">
                            <span class="ui-tabular-nums tw:min-w-0 tw:max-w-full tw:text-ui-sm tw:font-semibold tw:break-words" :class="String(opt.value) === String(selectedValue) ? 'tw:text-on-primary-container' : 'tw:text-on-surface'" style="overflow-wrap: anywhere;" x-text="opt.label"></span>
                            <template x-if="opt.badge">
                                <span
                                    class="tw:shrink-0 tw:inline-flex tw:items-center tw:px-1.5 tw:py-0.5 tw:rounded-full tw:text-ui-xs tw:font-bold tw:uppercase tw:tracking-wider"
                                    :class="{
                                        'tw:bg-success-container tw:text-on-success-container': opt.badgeTone === 'success' || opt.badge === 'OPEN',
                                        'tw:bg-warning-container tw:text-on-warning-container': opt.badgeTone === 'warning',
                                        'tw:bg-error-container tw:text-on-error-container': opt.badgeTone === 'error',
                                        'tw:bg-surface-container tw:text-on-surface-variant': opt.badgeTone === 'neutral'
                                    }"
                                    x-text="opt.badge"
                                ></span>
                            </template>
                        </div>
                        <template x-if="opt.sublabel">
                            <span class="ui-tabular-nums tw:min-w-0 tw:text-ui-xs tw:text-on-surface-variant tw:break-words" style="overflow-wrap: anywhere;" x-text="opt.sublabel"></span>
                        </template>
                    </div>

                    <div class="tw:shrink-0 tw:mt-0.5" x-show="String(opt.value) === String(selectedValue)">
                        <x-ui.icon name="check" size="sm" class="tw:text-on-primary-container" />
                    </div>
                </div>
            </template>

            {{-- Creatable Custom Option --}}
            <template x-if="showCustomOption">
                <div
                    id="{{ $resolvedId }}-opt-custom"
                    @mousedown.prevent
                    @click="selectCustom(search.trim())"
                    @mouseenter="highlightedIndex = filteredOptions.length"
                    role="option"
                    tabindex="-1"
                    class="tw:flex tw:items-center tw:gap-2 tw:p-2.5 tw:rounded-ui-sm tw:cursor-pointer tw:border tw:border-dashed tw:border-primary/40 tw:bg-primary/5 tw:hover:bg-primary/10 ui-motion"
                    :class="{ 'tw:ring-1 tw:ring-primary tw:bg-primary/10': highlightedIndex === filteredOptions.length }"
                >
                    <x-ui.icon name="plus-circle" size="sm" class="tw:text-primary tw:shrink-0" />
                    <div class="tw:min-w-0 tw:flex-1 tw:text-ui-xs tw:break-words" style="overflow-wrap: anywhere;">
                        <span class="tw:text-on-surface-variant">{{ $customOptionLabel ?: __('common.select.use_custom') }}: </span>
                        <span class="ui-tabular-nums tw:font-bold tw:text-primary" x-text="search.trim()"></span>
                    </div>
                </div>
            </template>

            {{-- Loading State --}}
            <div
                x-show="loadingSuggestions && filteredOptions.length === 0"
                x-cloak
                class="tw:py-4 tw:px-3 tw:text-center tw:text-on-surface-variant"
            >
                <p class="tw:text-ui-xs tw:m-0">{{ __('common.select.loading') }}</p>
            </div>

            {{-- Empty State --}}
            <div
                x-show="!loadingSuggestions && filteredOptions.length === 0 && !showCustomOption"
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
