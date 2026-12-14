{{--
    One item inside <x-ui.grid-command-menu>. `href` renders a navigation link, otherwise a button.
    `modal` opens an AdasiModal dialog; end the label with "…" when the item still asks for input.
    `checked` (true|false) turns the item into a menuitemcheckbox; `separator` renders a divider.
--}}
@props([
    'href' => null,
    'icon' => null,
    'modal' => null,
    'checked' => null,
    'disabled' => false,
    'separator' => false,
])

@if($separator)
    <li role="separator" class="dropdown-divider"></li>
@else
    @php
        $isCheckbox = $checked !== null;
        $classes = 'dropdown-item ui-ag-command-item';
    @endphp
    <li role="none">
        @if($href && ! $disabled)
            <a href="{{ $href }}" role="menuitem" {{ $attributes->class([$classes]) }}>
                @if($icon)
                    <x-ui.icon :name="$icon" size="xs" aria-hidden="true" />
                @endif
                <span class="ui-ag-command-item__label">{{ $slot }}</span>
                @isset($trailing)
                    <span class="ui-ag-command-item__trailing">{{ $trailing }}</span>
                @endisset
            </a>
        @else
            <button
                type="button"
                role="{{ $isCheckbox ? 'menuitemcheckbox' : 'menuitem' }}"
                @if($isCheckbox) aria-checked="{{ $checked ? 'true' : 'false' }}" @endif
                @if($modal) data-ui-modal-open="{{ $modal }}" @endif
                @if($disabled) aria-disabled="true" @endif
                {{ $attributes->class([$classes]) }}
            >
                @if($isCheckbox)
                    <x-ui.icon name="check" size="xs" class="ui-ag-command-item__check" aria-hidden="true" />
                @elseif(isset($leadingIcon))
                    {{ $leadingIcon }}
                @elseif($icon)
                    <x-ui.icon :name="$icon" size="xs" aria-hidden="true" />
                @endif
                <span class="ui-ag-command-item__label">{{ $slot }}</span>
                @isset($trailing)
                    <span class="ui-ag-command-item__trailing">{{ $trailing }}</span>
                @endisset
            </button>
        @endif
    </li>
@endif
