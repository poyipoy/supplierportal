@props([
    'id',
    'active' => false,
    'fill' => false,
])

{{--
    One tab panel of <x-ui.record-workspace> (top header tabs or bottom satellite tabs). The id
    matches the tab id passed to the workspace; the trigger is "{id}-tab". `fill` lets a single
    grid take the pane height (the grid uses height="var(--ui-record-grid-height, 24rem)").
--}}
@php($isFlush = \App\Support\Ui\Surface::flush())

<div
    {{ $attributes->class([
        'ui-record-ws__pane' => $isFlush,
        'ui-record-ws__pane--fill' => $isFlush && $fill,
        'tw:flex tw:flex-col tw:gap-4' => ! $isFlush,
    ]) }}
    id="{{ $id }}"
    role="tabpanel"
    aria-labelledby="{{ $id }}-tab"
    tabindex="0"
    data-record-pane
    @if($fill) data-record-fill-pane @endif
    @unless($active) hidden @endunless
>
    {{ $slot }}
</div>
