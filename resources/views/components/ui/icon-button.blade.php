@props([
    'icon',
    'label',
    'href' => null,
    'variant' => 'ghost',
    'size' => 'md',
    'disabled' => false,
    'type' => 'button',
])

@php
    $variants = [
        'ghost' => 'tw:border-transparent tw:bg-transparent tw:text-on-surface-variant tw:not-disabled:not-aria-disabled:hover:bg-surface-container tw:not-disabled:not-aria-disabled:hover:text-on-surface tw:not-disabled:not-aria-disabled:active:bg-surface-high',
        'outline' => 'tw:border-outline-strong tw:bg-surface tw:text-on-surface tw:not-disabled:not-aria-disabled:hover:bg-surface-container tw:not-disabled:not-aria-disabled:hover:text-on-surface tw:not-disabled:not-aria-disabled:active:bg-surface-high',
        'outline-primary' => 'tw:border-primary-text tw:bg-surface tw:text-primary-text tw:not-disabled:not-aria-disabled:hover:bg-primary-container tw:not-disabled:not-aria-disabled:hover:text-primary-container-foreground tw:not-disabled:not-aria-disabled:active:bg-primary-container tw:not-disabled:not-aria-disabled:active:brightness-95',
        'secondary' => 'tw:border-outline-strong tw:bg-secondary-container tw:text-secondary-container-foreground tw:not-disabled:not-aria-disabled:hover:bg-surface-high tw:not-disabled:not-aria-disabled:active:bg-surface-container-highest',
        'secondary-outline' => 'tw:border-outline-strong tw:bg-surface tw:text-on-surface tw:not-disabled:not-aria-disabled:hover:bg-surface-container tw:not-disabled:not-aria-disabled:hover:text-on-surface tw:not-disabled:not-aria-disabled:active:bg-surface-high',
        'primary' => 'tw:border-transparent tw:bg-button-primary tw:text-button-primary-foreground tw:not-disabled:not-aria-disabled:hover:bg-button-primary-hover tw:not-disabled:not-aria-disabled:active:brightness-95',
        'danger' => 'tw:border-transparent tw:bg-button-danger tw:text-button-danger-foreground tw:not-disabled:not-aria-disabled:hover:bg-button-danger-hover tw:not-disabled:not-aria-disabled:active:brightness-95',
        'warning-outline' => 'tw:border-warning-container-foreground tw:bg-surface tw:text-warning-container-foreground tw:not-disabled:not-aria-disabled:hover:bg-warning-container tw:not-disabled:not-aria-disabled:active:bg-warning-container tw:not-disabled:not-aria-disabled:active:brightness-95',
        'success-outline' => 'tw:border-success-container-foreground tw:bg-surface tw:text-success-container-foreground tw:not-disabled:not-aria-disabled:hover:bg-success-container tw:not-disabled:not-aria-disabled:active:bg-success-container tw:not-disabled:not-aria-disabled:active:brightness-95',
        'danger-outline' => 'tw:border-error tw:bg-surface tw:text-error tw:not-disabled:not-aria-disabled:hover:bg-error-container tw:not-disabled:not-aria-disabled:hover:text-error-container-foreground tw:not-disabled:not-aria-disabled:active:bg-error-container tw:not-disabled:not-aria-disabled:active:brightness-95',
    ];

    $sizes = [
        'xs' => 'tw:h-7 tw:w-7',
        'sm' => 'tw:h-8 tw:w-8',
        'md' => 'tw:h-9 tw:w-9',
        'lg' => 'tw:h-11 tw:w-11',
    ];

    $resolvedVariant = array_key_exists($variant, $variants) ? $variant : 'ghost';
    $isDisabledLink = (bool) $disabled || $attributes->get('aria-disabled') === 'true';
    $hasTitle = filled($attributes->get('title'));
    $hasDisabledHint = filled($attributes->get('aria-describedby'))
        || $hasTitle
        || filled($attributes->get('data-ui-tooltip'));
    $tooltipDefaults = $hasTitle ? [] : ['data-ui-tooltip' => $label];
    $classes = implode(' ', [
        'ui-icon-button ui-motion ui-focus-ring tw:relative tw:inline-flex tw:shrink-0 tw:items-center tw:justify-center tw:rounded-ui-sm tw:border tw:no-underline tw:disabled:cursor-not-allowed tw:disabled:opacity-50 tw:aria-disabled:cursor-not-allowed tw:aria-disabled:opacity-50',
        $variants[$resolvedVariant],
        $sizes[$size] ?? $sizes['md'],
    ]);
    $linkAttributes = $isDisabledLink ? $attributes->except(['aria-disabled']) : $attributes;
@endphp

@if($href)
    <a
        data-ui-icon-variant="{{ $resolvedVariant }}"
        @if(!$isDisabledLink) href="{{ $href }}" @endif
        @if(!$attributes->has('aria-label')) aria-label="{{ $label }}" @endif
        @if($isDisabledLink)
            @if(!$attributes->has('role')) role="link" @endif
            aria-disabled="true"
            @if(!$attributes->has('tabindex')) tabindex="{{ $hasDisabledHint ? '0' : '-1' }}" @endif
        @endif
        {{ $linkAttributes->merge($tooltipDefaults)->class([$classes]) }}
    >
        @isset($visual)
            {{ $visual }}
        @else
            <x-ui.icon :name="$icon" :size="in_array($size, ['xs', 'sm'], true) ? $size : 'md'" />
        @endisset
        @isset($badge){{ $badge }}@endisset
        <span class="tw:sr-only">{{ $label }}</span>
    </a>
@else
    <button
        type="{{ $type }}"
        data-ui-icon-variant="{{ $resolvedVariant }}"
        @if(!$attributes->has('aria-label')) aria-label="{{ $label }}" @endif
        @disabled($disabled)
        {{ $attributes->merge($tooltipDefaults)->class([$classes]) }}
    >
        @isset($visual)
            {{ $visual }}
        @else
            <x-ui.icon :name="$icon" :size="in_array($size, ['xs', 'sm'], true) ? $size : 'md'" />
        @endisset
        @isset($badge){{ $badge }}@endisset
        <span class="tw:sr-only">{{ $label }}</span>
    </button>
@endif
