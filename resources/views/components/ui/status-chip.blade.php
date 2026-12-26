@props(['tone' => 'neutral', 'size' => 'sm', 'icon' => null])

@php
    $normalizedTone = match ($tone) {
        'primary' => 'info',
        'danger' => 'error',
        default => $tone,
    };
    $tones = [
        'neutral' => ['tw:bg-surface-container tw:text-on-surface'],
        'info' => ['tw:bg-primary-container tw:text-primary-container-foreground'],
        'success' => ['tw:bg-success-container tw:text-success-container-foreground'],
        'warning' => ['tw:bg-warning-container tw:text-warning-container-foreground'],
        'error' => ['tw:bg-error-container tw:text-error-container-foreground'],
    ];
    $sizes = ['sm' => 'tw:min-h-6 tw:gap-1.5 tw:px-2 tw:text-ui-xs', 'md' => 'tw:min-h-7 tw:gap-2 tw:px-2.5 tw:text-ui-sm'];
    [$toneClasses] = $tones[$normalizedTone] ?? $tones['neutral'];
@endphp

<span {{ $attributes->class(['ui-status-chip', 'ui-status-chip--'.$normalizedTone, 'tw:inline-flex tw:max-w-full tw:items-center tw:rounded-ui-full tw:font-semibold', $toneClasses, $sizes[$size] ?? $sizes['sm']]) }}>
    @if(filled($icon))
        <x-ui.icon :name="$icon" size="xs" class="tw:shrink-0" aria-hidden="true" />
    @endif
    <span class="tw:truncate">{{ $slot }}</span>
</span>
