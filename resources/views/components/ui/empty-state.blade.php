@props([
    'icon' => 'inbox',
    'title' => __('common.states.empty'),
    'description' => null,
    'actionUrl' => null,
    'actionText' => null,
    'actionIcon' => 'plus',
    'compact' => false,
    'headingLevel' => 'h3',
])

@php
    $headingTag = in_array($headingLevel, ['h2', 'h3', 'h4'], true) ? $headingLevel : 'h3';
@endphp

<div {{ $attributes->class([
    'tw:flex tw:flex-col tw:items-center tw:justify-center tw:px-4 tw:text-center',
    'tw:py-4' => $compact,
    'tw:py-8' => ! $compact,
]) }}>
    <x-ui.icon :name="$icon" :size="$compact ? 'md' : 'lg'" class="tw:text-on-surface-variant" />
    <{{ $headingTag }} @class([
        'tw:m-0 tw:font-semibold tw:text-on-surface',
        'tw:mt-2 tw:text-ui-sm' => $compact,
        'tw:mt-3 tw:text-ui-base' => ! $compact,
    ])>{{ $title }}</{{ $headingTag }}>
    @if($description)<p class="tw:m-0 tw:mt-1 tw:max-w-md tw:text-ui-sm tw:text-on-surface-variant">{{ $description }}</p>@endif
    @if($actionUrl && $actionText)
        <x-ui.button :href="$actionUrl" size="sm" class="tw:mt-5">
            <x-slot:leading><x-ui.icon :name="$actionIcon" size="sm" /></x-slot:leading>
            {{ $actionText }}
        </x-ui.button>
    @endif
    {{ $slot }}
</div>
