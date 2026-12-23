{{--
    Infor LN Browse / Zoom Lookup Field (≡🔍 button inside input + Ctrl+B shortcut).

    Modes:
    - `select` (default): hidden input submits `name=value`; visible text box shows selected label/code.
    - `text`: visible text/search input directly submits `name=value` (user can type freely OR pick from Zoom modal).
    - `multi`: renders an inline Browse trigger button + summary readout; Zoom modal selects multiple rows via checkboxes.
--}}
@props([
    'entity',
    'name' => null,
    'id' => null,
    'value' => '',
    'displayValue' => null,
    'placeholder' => '',
    'mode' => 'select',
    'context' => 'all',
    'valueKey' => 'hash',
    'title' => null,
    'required' => false,
    'disabled' => false,
    'readonly' => false,
    'clearable' => true,
    'maxlength' => 120,
    'inputClass' => '',
    'ariaLabel' => null,
    'labelledBy' => null,
    'ariaDescribedby' => null,
    'exclude' => null,
    'targetSelector' => null,
    'extraTargetSelector' => null,
    'extraMetaKey' => null,
    'multiValues' => [],
    'multiLabels' => [],
    'multiple' => false,
    // Zoom endpoint when the list is not a LookupRegistry entity; must return the same payload.
    'lookupUrl' => null,
    // Extra attributes for the submitted input in select and text modes (e.g. data-filter-name).
    'valueAttributes' => [],
])

@php
    $resolvedId = $id ?: 'ui-browse-'.\Illuminate\Support\Str::lower(\Illuminate\Support\Str::random(6));
    $resolvedMode = in_array($mode, ['select', 'text', 'multi'], true) ? $mode : 'select';
    $lookupUrl = $lookupUrl ?: \App\Support\PortalPath::routePath('ui.lookups.index', ['entity' => $entity]);
    $valueBag = new \Illuminate\View\ComponentAttributeBag((array) $valueAttributes);
    $normalizedMultiValues = array_values(array_filter(array_map('strval', (array) $multiValues), static fn (string $v): bool => trim($v) !== ''));
    $normalizedMultiLabels = collect((array) $multiLabels)
        ->mapWithKeys(static fn ($lbl, $k): array => [(string) $k => (string) $lbl])
        ->all();
    $resolvedMultiLabelList = array_values(array_map(
        static fn (string $val): string => ($normalizedMultiLabels[$val] ?? '') !== '' ? $normalizedMultiLabels[$val] : $val,
        $normalizedMultiValues
    ));
    $computedMultiText = match (count($resolvedMultiLabelList)) {
        0 => '',
        1 => $resolvedMultiLabelList[0],
        default => __('table.lookup.selected_summary_more', ['first' => $resolvedMultiLabelList[0], 'count' => count($resolvedMultiLabelList) - 1]),
    };
    $computedMultiTooltip = count($resolvedMultiLabelList) > 1 ? implode(', ', $resolvedMultiLabelList) : '';
    $hasNamedMultiInput = $resolvedMode === 'multi' && filled($name);
    $hiddenMultiName = $hasNamedMultiInput
        ? (str_ends_with((string) $name, '[]') ? (string) $name : ((string) $name).'[]')
        : null;
    $shownText = $displayValue !== null
        ? (string) $displayValue
        : ($resolvedMode === 'multi' ? $computedMultiText : (string) $value);
    $browseLabel = __('table.lookup.browse_action', ['entity' => $title ?? __('table.lookup.titles.'.$entity)]);
    $clearLabel = __('table.lookup.clear_action');
    $hasValue = trim((string) $value) !== '' || ($resolvedMode === 'multi' && count($normalizedMultiValues) > 0);
@endphp

<div
    {{ $attributes->class([
        'ui-browse-field',
        'ui-browse-field--'.$resolvedMode,
        'ui-browse-field--multi-input' => $hasNamedMultiInput,
        'is-disabled' => $disabled,
    ]) }}
    data-ui-browse-field
    data-lookup-entity="{{ $entity }}"
    data-lookup-url="{{ $lookupUrl }}"
    data-lookup-mode="{{ $resolvedMode }}"
    data-lookup-context="{{ $context }}"
    data-lookup-value-key="{{ $valueKey }}"
    @if($exclude) data-lookup-exclude="{{ $exclude }}" @endif
    @if($multiple) data-lookup-multi-pick="true" @endif
    @if($title) data-lookup-title="{{ $title }}" @endif
    @if($targetSelector) data-lookup-target="{{ $targetSelector }}" @endif
    @if($extraTargetSelector) data-lookup-extra-target="{{ $extraTargetSelector }}" @endif
    @if($extraMetaKey) data-lookup-extra-meta-key="{{ $extraMetaKey }}" @endif
    @if($resolvedMode === 'multi')
        data-lookup-multi-values='@json($normalizedMultiValues)'
        data-lookup-multi-labels='@json($normalizedMultiLabels)'
        @if($hiddenMultiName) data-ui-browse-multi-name="{{ $hiddenMultiName }}" @endif
    @endif
>
    @if($resolvedMode === 'select')
        <input
            type="hidden"
            @if($name) name="{{ $name }}" @endif
            id="{{ $resolvedId }}_value"
            value="{{ $value }}"
            data-ui-browse-value
            {{ $valueBag }}
            @if($disabled) disabled @endif
        >
        <input
            type="text"
            id="{{ $resolvedId }}"
            value="{{ $shownText }}"
            placeholder="{{ $placeholder }}"
            readonly
            @if($required) required @endif
            @if($disabled) disabled @endif
            @if($ariaLabel) aria-label="{{ $ariaLabel }}" @elseif($labelledBy) aria-labelledby="{{ $labelledBy }}" @endif
            @if($ariaDescribedby) aria-describedby="{{ $ariaDescribedby }}" @endif
            autocomplete="off"
            data-ui-browse-display
            class="ui-input ui-input--sm ui-browse-field__input {{ $inputClass }}"
        >
    @elseif($resolvedMode === 'text')
        <input
            type="text"
            @if($name) name="{{ $name }}" @endif
            id="{{ $resolvedId }}"
            value="{{ $value }}"
            placeholder="{{ $placeholder }}"
            maxlength="{{ (int) $maxlength }}"
            @if($required) required @endif
            @if($disabled) disabled @endif
            @if($readonly) readonly @endif
            @if($ariaLabel) aria-label="{{ $ariaLabel }}" @elseif($labelledBy) aria-labelledby="{{ $labelledBy }}" @endif
            @if($ariaDescribedby) aria-describedby="{{ $ariaDescribedby }}" @endif
            autocomplete="off"
            data-ui-browse-value
            {{ $valueBag }}
            data-ui-browse-display
            class="ui-input ui-input--sm ui-browse-field__input {{ $inputClass }}"
        >
    @elseif($hasNamedMultiInput)
        <div class="tw:hidden" data-ui-browse-hidden-bag>
            @foreach($normalizedMultiValues as $multiVal)
                <input
                    type="hidden"
                    name="{{ $hiddenMultiName }}"
                    value="{{ $multiVal }}"
                    data-ui-browse-value
                    @if($disabled) disabled @endif
                >
            @endforeach
        </div>
        <input
            type="text"
            id="{{ $resolvedId }}"
            value="{{ $shownText }}"
            placeholder="{{ $placeholder }}"
            readonly
            @if($required) required @endif
            @if($disabled) disabled @endif
            @if($ariaLabel) aria-label="{{ $ariaLabel }}" @endif
            @if($computedMultiTooltip !== '')
                title="{{ $computedMultiTooltip }}"
                data-ui-tooltip="{{ $computedMultiTooltip }}"
            @endif
            autocomplete="off"
            data-ui-browse-display
            class="ui-input ui-input--sm ui-browse-field__input {{ $inputClass }}"
        >
    @else
        <button
            type="button"
            id="{{ $resolvedId }}"
            class="ui-button ui-button--outline ui-button--sm ui-focus-ring ui-browse-field__multi-trigger {{ $inputClass }}"
            data-ui-browse-trigger
            @if($disabled) disabled @endif
            @if($ariaLabel) aria-label="{{ $ariaLabel }}" @endif
        >
            <x-ui.icon name="text-search" size="sm" aria-hidden="true" />
            <span data-ui-browse-multi-label>{{ $shownText !== '' ? $shownText : ($placeholder ?: $browseLabel) }}</span>
        </button>
    @endif

    @if($resolvedMode !== 'multi' || $hasNamedMultiInput)
        <div class="ui-browse-field__controls">
            @if($clearable && ! $disabled && ! $readonly)
                <button
                    type="button"
                    class="ui-browse-field__btn ui-browse-field__btn--clear ui-focus-ring"
                    data-ui-browse-clear
                    aria-label="{{ $clearLabel }}"
                    data-ui-tooltip="{{ $clearLabel }}"
                    @unless($hasValue) hidden @endunless
                >
                    <x-ui.icon name="x" size="xs" aria-hidden="true" />
                </button>
            @endif
            @unless($disabled)
                <button
                    type="button"
                    class="ui-browse-field__btn ui-browse-field__btn--zoom ui-focus-ring"
                    data-ui-browse-trigger
                    aria-label="{{ $browseLabel }}"
                    data-ui-tooltip="{{ $browseLabel }} (Ctrl+B)"
                >
                    <x-ui.icon name="text-search" size="xs" aria-hidden="true" />
                </button>
            @endunless
        </div>
    @endif
</div>

@pushOnce('scripts', 'adasi-lookup-modal')
    <x-ui.lookup-modal />
@endPushOnce
