@props([
    'title' => null,
    'headingLevel' => 2,
])

{{--
    A titled group of read-only record fields (Infor LN "General" / "Control" box). Children are
    <x-ui.record-field>. Values are formatted by the caller ($regionalFormatter, @bizdt, StatusHelper).
--}}
@php
    $isFlush = \App\Support\Ui\Surface::flush();
    $tag = 'h'.max(2, min(4, (int) $headingLevel));
@endphp

<section {{ $attributes->class(['ui-record-group' => $isFlush, 'tw:min-w-0' => ! $isFlush]) }}>
    @if(filled($title))
        <{{ $tag }} @class([
            'ui-record-group__title' => $isFlush,
            'tw:m-0 tw:mb-3 tw:text-ui-base tw:font-bold tw:text-on-surface' => ! $isFlush,
        ])>{{ $title }}</{{ $tag }}>
    @endif
    <dl @class([
        'ui-record-fields' => $isFlush,
        'tw:m-0 tw:flex tw:flex-col tw:gap-2' => ! $isFlush,
    ])>
        {{ $slot }}
    </dl>
</section>
