{{--
    Text or icon menu in the <x-ui.ag-grid command-bar> header (Views, References, Actions, Export, Settings).
    AdasiDropdown pattern: Popover API trigger + role="menu" list; items come from <x-ui.grid-command-item>.
    Icon-only triggers carry their name in aria-label and an AdasiTooltip (hover and focus).
--}}
@props([
    'id' => null,
    'label',
    'icon' => null,
    'iconOnly' => false,
    'align' => 'start',
])

@php
    $menuId = $id ?: 'ui-grid-menu-'.\Illuminate\Support\Str::lower(\Illuminate\Support\Str::random(8));
    $triggerId = $menuId.'-trigger';
    $isIconOnly = (bool) $iconOnly && $icon;
@endphp

<div class="ui-ag-command-menu dropdown" data-adasi-grid-command-menu>
    <button
        id="{{ $triggerId }}"
        type="button"
        @class([
            'ui-ag-command ui-motion ui-focus-ring dropdown-toggle',
            'ui-ag-command--icon' => $isIconOnly,
        ])
        data-ui-dropdown-trigger
        popovertarget="{{ $menuId }}"
        aria-controls="{{ $menuId }}"
        aria-haspopup="menu"
        aria-expanded="false"
        @if($isIconOnly) aria-label="{{ $label }}" data-ui-tooltip="{{ $label }}" @endif
        {{ $attributes }}
    >
        @if($icon)
            <x-ui.icon :name="$icon" size="sm" aria-hidden="true" />
        @endif
        @unless($isIconOnly)
            <span class="ui-ag-command__label">{{ $label }}</span>
        @endunless
    </button>
    <ul
        id="{{ $menuId }}"
        popover="auto"
        data-ui-dropdown-menu
        role="menu"
        aria-labelledby="{{ $triggerId }}"
        @class(['dropdown-menu ui-ag-command-menu__list', 'dropdown-menu-end' => $align === 'end'])
    >
        {{ $slot }}
    </ul>
</div>
