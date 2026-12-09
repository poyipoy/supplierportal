{{--
    Direct labelled command in the <x-ui.ag-grid command-bar> header.
    `create` = the single "+ New" command (outline, the only bordered control in the bar).
    Without `create` it is a borderless text command (Workbench pages, max. two per grid).
    `modal` opens an AdasiModal dialog; end the label with "…" when it still asks for input.
--}}
@props([
    'label' => null,
    'icon' => null,
    'href' => null,
    'modal' => null,
    'create' => false,
    'disabled' => false,
])

@php
    $resolvedLabel = $label ?? __('table.toolbar.new');
    $resolvedIcon = $icon ?? ($create ? 'plus' : null);
    $classes = 'ui-ag-command ui-motion ui-focus-ring'.($create ? ' ui-ag-command--create' : '');
@endphp

@if($href && ! $disabled)
    <a href="{{ $href }}" {{ $attributes->class([$classes]) }} @if($create) data-adasi-grid-create @endif>
        @if($resolvedIcon)
            <x-ui.icon :name="$resolvedIcon" size="sm" aria-hidden="true" />
        @endif
        <span class="ui-ag-command__label">{{ $resolvedLabel }}</span>
    </a>
@else
    <button
        type="button"
        @if($modal) data-ui-modal-open="{{ $modal }}" @endif
        @if($disabled) aria-disabled="true" @endif
        @if($create) data-adasi-grid-create @endif
        {{ $attributes->class([$classes]) }}
    >
        @if($resolvedIcon)
            <x-ui.icon :name="$resolvedIcon" size="sm" aria-hidden="true" />
        @endif
        <span class="ui-ag-command__label">{{ $resolvedLabel }}</span>
    </button>
@endif
