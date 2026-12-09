{{--
    Export menu (⬇▾) for the <x-ui.ag-grid command-bar> `export` slot.
    Pair it with <x-export.advanced-modal triggers="external" ...> rendered OUTSIDE the grid section;
    both resolve each other through `data-export-for="<exportKey>"`.
--}}
@props(['exportKey', 'id' => null])

@php
    $uid = 'advanced-export-'.str_replace('.', '-', $exportKey);
    $menuId = $id ?: $uid.'-menu';
@endphp

<x-ui.grid-command-menu :id="$menuId" :label="__('table.toolbar.export')" icon="download" icon-only data-export-menu-for="{{ $exportKey }}">
    <x-ui.grid-command-item icon="download" data-export-quick data-export-for="{{ $exportKey }}">{{ __('table.toolbar.quick_export') }}</x-ui.grid-command-item>
    <x-ui.grid-command-item icon="file-spreadsheet" :modal="'#'.$uid" data-export-open data-export-for="{{ $exportKey }}">{{ __('table.toolbar.advanced_export') }}</x-ui.grid-command-item>
</x-ui.grid-command-menu>
