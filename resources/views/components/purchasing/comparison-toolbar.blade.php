{{--
    Price Comparison toolbar (Flush surface only): the Infor LN session command bar that replaces the page
    title. Commands sit in .ui-ag-commands groups (the same anatomy as the grid command bar); the view tabs
    follow directly below. The page name stays as an sr-only <h1> so the document keeps one heading root.

    Lives inside the server-tab fragment, so each tab swaps in its own commands; tab clicks are delegated on
    #purchasingComparisonContainer and keep working after the swap.
--}}
@props([
    'active',
    'title',
])

<div {{ $attributes->class(['ui-comparison-toolbar']) }} data-comparison-toolbar="{{ $active }}">
    <h1 class="tw:sr-only">{{ $title }}</h1>
    <x-purchasing.comparison-tabs :active="$active" class="ui-comparison-toolbar__tabs" />
    @if(trim((string) $slot) !== '')
        <div class="ui-ag-commands ui-comparison-toolbar__bar" role="group" aria-label="{{ __('table.toolbar.commands') }}">
            {{ $slot }}
        </div>
    @endif
</div>
