@props([
    'count' => 2,
])

{{--
    Infor LN header columns ("General" | "Control" | "Text"): groups of <x-ui.record-fields>
    side by side. Collapses to fewer columns when the pane is narrow (container query).
--}}
@php
    $isFlush = \App\Support\Ui\Surface::flush();
    $resolvedCount = in_array((int) $count, [1, 2, 3], true) ? (int) $count : 2;
@endphp

<div
    {{ $attributes->class([
        'ui-record-columns' => $isFlush,
        'ui-record-columns--'.$resolvedCount => $isFlush,
        'tw:grid tw:grid-cols-1 tw:gap-x-8 tw:gap-y-5' => ! $isFlush,
        'tw:lg:grid-cols-2' => ! $isFlush && $resolvedCount === 2,
        'tw:lg:grid-cols-3' => ! $isFlush && $resolvedCount === 3,
    ]) }}
>
    {{ $slot }}
</div>
