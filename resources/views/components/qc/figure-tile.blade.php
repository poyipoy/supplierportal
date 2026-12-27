{{--
    One figure of the QC dashboard, after the tiles of the Infor LN role dashboards: the value, what it
    counts and, when `href` is set, the icon that says the tile opens the list behind the number.
    A tile without `href` is a plain figure. `primary` marks the one tile to start with.
--}}
@props([
    'value',
    'label',
    'detail' => null,
    'href' => null,
    'wide' => false,
    'primary' => false,
])

@php
    $tileClass = 'ui-qc-tile'.($primary ? ' ui-qc-tile--primary' : '').($href ? ' ui-focus-ring ui-motion' : '');
@endphp

<li @class(['ui-qc-tiles__item', 'ui-qc-tiles__item--wide' => $wide])>
    <{{ $href ? 'a' : 'div' }} class="{{ $tileClass }}"@if($href) href="{{ $href }}" data-infor-figure-tile @endif>
        <span class="ui-qc-tile__value ui-tabular-nums">{{ $value }}</span>
        <span class="ui-qc-tile__label">{{ $label }}</span>
        @if(filled($detail))
            <span class="ui-qc-tile__detail">{{ $detail }}</span>
        @endif
        @if($href)
            <x-ui.icon name="external-link" size="sm" class="ui-qc-tile__open" aria-hidden="true" />
        @endif
    </{{ $href ? 'a' : 'div' }}>
</li>
