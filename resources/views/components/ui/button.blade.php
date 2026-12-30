@props([
    'variant' => 'primary',
    'size' => 'md',
    'type' => 'button',
    'href' => null,
    'loading' => false,
    'disabled' => false,
    'iconOnly' => false,
    'label' => null,
])

@php
    $variants = [
        'primary' => 'tw:border-transparent tw:bg-button-primary tw:text-button-primary-foreground tw:not-disabled:not-aria-disabled:hover:bg-button-primary-hover tw:not-disabled:not-aria-disabled:active:brightness-95',
        'secondary' => 'tw:border-outline-strong tw:bg-secondary-container tw:text-secondary-container-foreground tw:not-disabled:not-aria-disabled:hover:bg-surface-high tw:not-disabled:not-aria-disabled:active:bg-surface-container-highest',
        'outline' => 'tw:border-outline-strong tw:bg-surface tw:text-on-surface tw:not-disabled:not-aria-disabled:hover:bg-surface-container tw:not-disabled:not-aria-disabled:active:bg-surface-high',
        'outline-primary' => 'tw:border-primary-text tw:bg-surface tw:text-primary-text tw:not-disabled:not-aria-disabled:hover:bg-primary-container tw:not-disabled:not-aria-disabled:hover:text-primary-container-foreground tw:not-disabled:not-aria-disabled:active:bg-primary-container tw:not-disabled:not-aria-disabled:active:brightness-95',
        'danger-outline' => 'tw:border-error tw:bg-surface tw:text-error tw:not-disabled:not-aria-disabled:hover:bg-error-container tw:not-disabled:not-aria-disabled:hover:text-error-container-foreground tw:not-disabled:not-aria-disabled:active:bg-error-container tw:not-disabled:not-aria-disabled:active:brightness-95',
        'ghost' => 'tw:border-transparent tw:bg-transparent tw:text-on-surface-variant tw:not-disabled:not-aria-disabled:hover:bg-surface-container tw:not-disabled:not-aria-disabled:hover:text-on-surface tw:not-disabled:not-aria-disabled:active:bg-surface-high',
        'danger' => 'tw:border-transparent tw:bg-button-danger tw:text-button-danger-foreground tw:not-disabled:not-aria-disabled:hover:bg-button-danger-hover tw:not-disabled:not-aria-disabled:active:brightness-95',
        'success' => 'tw:border-transparent tw:bg-button-success tw:text-button-success-foreground tw:not-disabled:not-aria-disabled:hover:bg-button-success-hover tw:not-disabled:not-aria-disabled:active:brightness-95',
        'warning' => 'tw:border-transparent tw:bg-button-warning tw:text-button-warning-foreground tw:not-disabled:not-aria-disabled:hover:bg-button-warning-hover tw:not-disabled:not-aria-disabled:active:brightness-95',
    ];

    $sizes = [
        'sm' => 'tw:min-h-[var(--ui-control-height-sm)] tw:gap-1.5 tw:px-2.5 tw:py-1 tw:text-ui-xs',
        'md' => 'tw:min-h-[var(--ui-control-height-md)] tw:gap-2 tw:px-3.5 tw:py-1.5 tw:text-ui-sm',
        'lg' => 'tw:min-h-[var(--ui-control-height-lg)] tw:gap-2 tw:px-4 tw:py-2 tw:text-ui-sm',
    ];

    $resolvedVariant = array_key_exists($variant, $variants) ? $variant : 'primary';
    $isDisabled = (bool) $disabled || (bool) $loading;
    $isDisabledLink = $isDisabled || $attributes->get('aria-disabled') === 'true';
    $hasDisabledHint = filled($attributes->get('aria-describedby'))
        || filled($attributes->get('title'))
        || filled($attributes->get('data-ui-tooltip'));
    $classes = implode(' ', [
        'ui-button ui-button--' . $resolvedVariant . ' ui-motion ui-focus-ring tw:inline-flex tw:items-center tw:justify-center tw:whitespace-nowrap tw:rounded-ui-sm tw:border tw:font-semibold tw:no-underline tw:disabled:cursor-not-allowed tw:disabled:opacity-50 tw:aria-disabled:cursor-not-allowed tw:aria-disabled:opacity-50',
        $variants[$resolvedVariant],
        $sizes[$size] ?? $sizes['md'],
        $iconOnly ? 'tw:aspect-square tw:px-0' : '',
    ]);
    $linkAttributes = $attributes->except(array_values(array_filter([
        $isDisabledLink ? 'aria-disabled' : null,
        $loading ? 'aria-busy' : null,
    ])));
    $buttonAttributes = $loading ? $attributes->except(['aria-busy']) : $attributes;
@endphp

@if($href)
    <a
        @if(!$isDisabledLink) href="{{ $href }}" @endif
        @if($isDisabledLink)
            @if(!$attributes->has('role')) role="link" @endif
            aria-disabled="true"
            @if(!$attributes->has('tabindex')) tabindex="{{ $hasDisabledHint ? '0' : '-1' }}" @endif
        @endif
        @if($loading) aria-busy="true" @endif
        @if($iconOnly && $label && !$attributes->has('aria-label')) aria-label="{{ $label }}" @endif
        {{ $linkAttributes->class([$classes]) }}
    >
        @if($loading)
            <span class="ui-spinner" aria-hidden="true"></span>
            <span class="tw:sr-only">{{ __('common.states.processing') }}</span>
        @elseif(isset($leading))
            <span class="tw:inline-flex tw:shrink-0 tw:items-center" aria-hidden="true">{{ $leading }}</span>
        @endif

        @if(!$iconOnly)
            <span class="tw:inline-flex tw:items-center tw:gap-1.5">{{ $slot }}</span>
        @else
            {{ $slot }}
            @if($label)<span class="tw:sr-only">{{ $label }}</span>@endif
        @endif

        @if(!$loading && isset($trailing))
            <span class="tw:inline-flex tw:shrink-0 tw:items-center" aria-hidden="true">{{ $trailing }}</span>
        @endif
    </a>
@else
    <button
        type="{{ $type }}"
        @disabled($isDisabled)
        @if($loading) aria-busy="true" @endif
        @if($iconOnly && $label && !$attributes->has('aria-label')) aria-label="{{ $label }}" @endif
        {{ $buttonAttributes->class([$classes]) }}
    >
        @if($loading)
            <span class="ui-spinner" aria-hidden="true"></span>
            <span class="tw:sr-only">{{ __('common.states.processing') }}</span>
        @elseif(isset($leading))
            <span class="tw:inline-flex tw:shrink-0 tw:items-center" aria-hidden="true">{{ $leading }}</span>
        @endif

        @if(!$iconOnly)
            <span class="tw:inline-flex tw:items-center tw:gap-1.5">{{ $slot }}</span>
        @else
            {{ $slot }}
            @if($label)<span class="tw:sr-only">{{ $label }}</span>@endif
        @endif

        @if(!$loading && isset($trailing))
            <span class="tw:inline-flex tw:shrink-0 tw:items-center" aria-hidden="true">{{ $trailing }}</span>
        @endif
    </button>
@endif
