{{--
    Named Infor LN figure group (modeled on whinh2300m000 / tdpur8310m000).
    Holds a bold sentence-case heading, optional short ASD-STE100 description,
    optional inline header actions slot, and a semantic list of <x-ui.infor-figure-tile> items.
--}}
@props([
    'title',
    'id' => null,
    'subtitle' => null,
    'columns' => 2,
    'wideList' => false,
])

@php
    $headingId = $id ?? 'infor-group-'.\Illuminate\Support\Str::slug($title).'-'.substr(md5($title), 0, 6);
    $cols = in_array((int) $columns, [2, 3, 4, 5, 6], true) ? (int) $columns : 2;
@endphp

<section {{ $attributes->class(['ui-infor-group']) }} aria-labelledby="{{ $headingId }}">
    <div class="ui-infor-group__head">
        <div class="ui-infor-group__titles">
            <h2 class="ui-infor-group__title" id="{{ $headingId }}">{{ $title }}</h2>
            @if(filled($subtitle))
                <p class="ui-infor-group__subtitle">{{ $subtitle }}</p>
            @endif
        </div>
        @isset($actions)
            <div class="ui-infor-group__actions">{{ $actions }}</div>
        @endisset
    </div>

    <ul @class([
        'ui-infor-tiles',
        'ui-infor-tiles--'.$cols,
        'ui-infor-tiles--full' => (bool) $wideList,
    ]) role="list">
        {{ $slot }}
    </ul>
</section>
