@props([
    'sticky' => true,
])

@php
    // Flush surface: a full-width bar on the panel bottom (LN form actions), no radius or shadow.
    $isFlushBar = \App\Support\Ui\Surface::flush();
@endphp
<div {{ $attributes->class($isFlushBar ? [
    'ui-action-bar ui-flush-edge tw:flex tw:flex-col-reverse tw:sm:flex-row tw:items-stretch tw:sm:items-center tw:justify-between tw:gap-2.5 tw:sm:gap-3 tw:py-3',
    'tw:bg-surface tw:border-t tw:border-outline-variant' => ! $sticky,
    'ui-action-bar--sticky ui-action-bar--flush' => $sticky,
] : [
    'ui-action-bar tw:flex tw:flex-col-reverse tw:sm:flex-row tw:items-stretch tw:sm:items-center tw:justify-between tw:gap-2.5 tw:sm:gap-3 tw:py-3 tw:px-4 tw:md:px-6 tw:bg-surface',
    'tw:border-t tw:border-outline-variant' => ! $sticky,
    'ui-action-bar--sticky tw:sticky tw:bottom-3 tw:z-20 tw:rounded-ui-md tw:border tw:border-outline' => $sticky,
]) }} style="padding-bottom: max(0.75rem, env(safe-area-inset-bottom, 0px));">
    <div class="ui-action-bar__left tw:flex tw:items-center tw:gap-2.5 tw:flex-wrap tw:w-full tw:sm:w-auto">
        @isset($left)
            {{ $left }}
        @endisset
    </div>

    <div class="ui-action-bar__right tw:flex tw:items-center tw:gap-2.5 tw:flex-wrap tw:w-full tw:sm:w-auto tw:justify-end tw:ms-auto">
        @isset($right)
            {{ $right }}
        @else
            {{ $slot }}
        @endisset
    </div>
</div>
