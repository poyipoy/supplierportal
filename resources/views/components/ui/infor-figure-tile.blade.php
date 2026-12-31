{{--
    Infor LN role dashboard figure tile (generalized from whinh2300m000 / qc/figure-tile):
    value top-left (tabular-nums), concise sentence-case label below, optional detail note,
    and external-link affordance when `href` opens a destination list.
    Use `modalTarget` for a native <button> modal trigger; omit both for a plain display figure.
    Use `primary` on at most one tile per group to mark the immediate first task.
    Use `tone` only for a value that needs attention: `error` or `warning` colours the figure.
--}}
@props([
    'value' => '',
    'label',
    'detail' => null,
    'href' => null,
    'modalTarget' => null,
    'wide' => false,
    'primary' => false,
    'tone' => 'neutral',
    'xTextValue' => null,
    'xTextDetail' => null,
    'tileClass' => '',
    'itemClass' => '',
])

@php
    $allowedTones = ['neutral', 'warning', 'error'];
    $resolvedTone = in_array((string) $tone, $allowedTones, true) ? (string) $tone : 'neutral';
    $isLink = is_string($href) && trim($href) !== '';
    $isButton = ! $isLink && is_string($modalTarget) && trim($modalTarget) !== '';
    $isInteractive = $isLink || $isButton;

    $classes = trim(implode(' ', array_filter([
        'ui-infor-tile',
        $primary ? 'ui-infor-tile--primary' : null,
        ! $primary && $resolvedTone !== 'neutral' ? 'ui-infor-tile--'.$resolvedTone : null,
        $isInteractive ? 'ui-focus-ring ui-motion' : null,
        $tileClass,
    ])));
@endphp

<li @class(['ui-infor-tiles__item', 'ui-infor-tiles__item--wide' => (bool) $wide, $itemClass])>
    @if($isLink)
        <a
            href="{{ $href }}"
            class="{{ $classes }}"
            data-infor-figure-tile
            {{ $attributes }}
        >
            <span class="ui-infor-tile__value ui-tabular-nums" @if($xTextValue) x-text="{{ $xTextValue }}" @endif>{{ $value }}</span>
            <span class="ui-infor-tile__label">{{ $label }}</span>
            @if(filled($detail) || filled($xTextDetail))
                <span class="ui-infor-tile__detail" @if($xTextDetail) x-text="{{ $xTextDetail }}" @endif>{{ $detail }}</span>
            @endif
            <x-ui.icon name="external-link" size="sm" class="ui-infor-tile__open" aria-hidden="true" />
        </a>
    @elseif($isButton)
        <button
            type="button"
            class="{{ $classes }}"
            data-ui-modal-open="{{ $modalTarget }}"
            data-infor-figure-tile
            {{ $attributes }}
        >
            <span class="ui-infor-tile__value ui-tabular-nums" @if($xTextValue) x-text="{{ $xTextValue }}" @endif>{{ $value }}</span>
            <span class="ui-infor-tile__label">{{ $label }}</span>
            @if(filled($detail) || filled($xTextDetail))
                <span class="ui-infor-tile__detail" @if($xTextDetail) x-text="{{ $xTextDetail }}" @endif>{{ $detail }}</span>
            @endif
            <x-ui.icon name="square-pen" size="sm" class="ui-infor-tile__open" aria-hidden="true" />
        </button>
    @else
        <div class="{{ $classes }}" {{ $attributes }}>
            <span class="ui-infor-tile__value ui-tabular-nums" @if($xTextValue) x-text="{{ $xTextValue }}" @endif>{{ $value }}</span>
            <span class="ui-infor-tile__label">{{ $label }}</span>
            @if(filled($detail) || filled($xTextDetail))
                <span class="ui-infor-tile__detail" @if($xTextDetail) x-text="{{ $xTextDetail }}" @endif>{{ $detail }}</span>
            @endif
        </div>
    @endif
</li>
