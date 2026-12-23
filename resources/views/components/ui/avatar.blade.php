@props(['name', 'src' => null, 'size' => 'md'])

@php
    $sizes = [
        'xs' => 'tw:h-6 tw:w-6 tw:text-[11px]',
        'sm' => 'tw:h-8 tw:w-8 tw:text-ui-xs',
        'md' => 'tw:h-10 tw:w-10 tw:text-ui-sm',
        'lg' => 'tw:h-12 tw:w-12 tw:text-ui-base',
        'xl' => 'tw:h-16 tw:w-16 tw:text-ui-lg',
    ];
    $initials = collect(preg_split('/\s+/', trim((string) $name)))->filter()->take(2)->map(fn ($part) => mb_strtoupper(mb_substr($part, 0, 1)))->implode('');
@endphp

<span
    data-ui-avatar
    data-ui-avatar-name="{{ $name }}"
    {{ $attributes->class(['tw:inline-flex tw:shrink-0 tw:items-center tw:justify-center tw:overflow-hidden tw:rounded-ui-full tw:border tw:border-outline-variant tw:bg-secondary-container tw:font-semibold tw:text-secondary-container-foreground', $sizes[$size] ?? $sizes['md']]) }}
>
    @if($src)
        <img src="{{ $src }}" alt="" loading="lazy" decoding="async" data-ui-avatar-img class="tw:h-full tw:w-full tw:object-cover">
    @else
        <span aria-hidden="true" data-ui-avatar-initials>{{ $initials ?: '?' }}</span>
    @endif
    <span class="tw:sr-only">{{ __('common.review.avatar_name', ['name' => $name]) }}</span>
</span>
