@props([
    'name',
    'title' => null,
    'show' => false,
    'side' => 'right',
    'position' => null,
])

@php
    $resolvedSide = $position === 'start' ? 'left' : ($position === 'end' ? 'right' : ($position ?? $side));
    $titleId = $name . '-title';
@endphp

<div
    data-ui-drawer="{{ $name }}"
    x-data="adasiDrawer"
    data-alpine-config="{{ json_encode(['name' => (string) $name, 'show' => (bool) $show]) }}"
    x-on:open-ui-drawer.window="handleOpenEvent($event)"
    x-on:close-ui-drawer.window="handleCloseEvent($event)"
    x-on:keydown.escape.window="handleEscape()"
    x-show="open"
    x-cloak
    {{ $attributes->class(['tw:fixed tw:inset-0 tw:z-drawer tw:overscroll-contain']) }}
>
    <div class="ui-scrim tw:absolute tw:inset-0" @click="closeDrawer()" aria-hidden="true"></div>
    <aside
        x-ref="panel"
        x-show="open"
        x-on:keydown.tab="trapFocus($event)"
        role="dialog"
        aria-modal="true"
        @if($title && !isset($header)) aria-labelledby="{{ $titleId }}" @elseif($title) aria-label="{{ $title }}" @endif
        tabindex="-1"
        class="tw:absolute tw:inset-y-0 tw:flex tw:w-[min(100vw,26rem)] tw:flex-col tw:bg-dialog tw:border-outline tw:shadow-ui-2 {{ $resolvedSide === 'left' ? 'tw:start-0 tw:border-e' : 'tw:end-0 tw:border-s' }}"
        x-transition:enter="tw:transition tw:duration-standard tw:ease-standard"
        x-transition:enter-start="{{ $resolvedSide === 'left' ? 'tw:-translate-x-full' : 'tw:translate-x-full' }}"
        x-transition:enter-end="tw:translate-x-0"
        x-transition:leave="tw:transition tw:duration-fast tw:ease-standard"
        x-transition:leave-start="tw:translate-x-0"
        x-transition:leave-end="{{ $resolvedSide === 'left' ? 'tw:-translate-x-full' : 'tw:translate-x-full' }}"
    >
        <header class="tw:flex tw:min-h-14 tw:items-center tw:justify-between tw:gap-3 tw:border-b tw:border-dialog-divider tw:px-4 tw:py-2 tw:md:px-5">
            @isset($header)
                {{ $header }}
            @else
                @if($title)
                    <h2 id="{{ $titleId }}" class="tw:m-0 tw:min-w-0 tw:text-ui-lg tw:font-bold tw:text-on-surface">{{ $title }}</h2>
                @endif
            @endisset
            <x-ui.icon-button icon="x" variant="ghost" size="sm" :label="__('common.panel.close')" @click="closeDrawer()" />
        </header>
        <div class="tw:min-h-0 tw:flex-1 tw:overflow-y-auto tw:overscroll-contain tw:p-4 tw:md:p-5">{{ $slot }}</div>
        @isset($footer)
            <footer class="tw:border-t tw:border-dialog-divider tw:bg-dialog-footer tw:p-4 tw:md:p-5">{{ $footer }}</footer>
        @endisset
    </aside>
</div>
