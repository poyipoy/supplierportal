@props(['active'])

@php
    $shouldEmbedLinks = \App\Support\WorkspaceShell::enabled()
        && auth()->check()
        && \App\Support\WorkspaceShell::originatedFromEmbed(request());
    $tabs = [
        'inter-supplier' => [
            'label' => __('purchasing.copy.inter_supplier'),
            'icon' => 'users',
            'route' => 'purchasing.comparison.inter-supplier',
        ],
        'historical' => [
            'label' => __('purchasing.copy.historical'),
            'icon' => 'chart-no-axes-combined',
            'route' => 'purchasing.comparison.historical',
        ],
        'vs-best' => [
            'label' => __('purchasing.copy.vs_best_price'),
            'icon' => 'trophy',
            'route' => 'purchasing.comparison.vs-best',
        ],
    ];
@endphp

@php
    // Flush surface: the same LN underline strip as x-ui.server-tab-nav; server-tabs.js then only moves
    // aria-current inside [data-tab-strip]. The card branch keeps the pill bar and its JS class swap.
    $isComparisonStrip = \App\Support\Ui\Surface::flush();
@endphp
<nav {{ $attributes->class([$isComparisonStrip ? \App\Support\Ui\ServerTabNav::FLUSH_NAV : 'tw:flex tw:gap-2 tw:overflow-x-auto tw:rounded-ui-md tw:border tw:border-outline tw:bg-surface-container tw:p-2 tw:shadow-none']) }} aria-label="{{ __('purchasing.copy.price_comparison_views') }}" @if($isComparisonStrip) data-tab-strip @endif>
    @foreach($tabs as $key => $tab)
        @php
            $tabHref = \App\Support\PurchasingNavigation::comparisonTabUrl($tab['route'], request()->query());
            if ($shouldEmbedLinks) {
                $tabHref = \App\Support\WorkspaceShell::appendEmbedParam($tabHref);
            }
        @endphp
        <a
            href="{{ $tabHref }}"
            @if($active === $key) aria-current="page" @endif
            @class($isComparisonStrip ? [\App\Support\Ui\ServerTabNav::FLUSH_LINK] : [
                'ui-focus-ring ui-motion tw:inline-flex tw:min-h-[var(--ui-control-height-sm)] tw:shrink-0 tw:items-center tw:gap-2 tw:rounded-ui-sm tw:px-3 tw:py-2 tw:text-ui-sm tw:font-semibold tw:no-underline',
                'tw:bg-primary tw:text-primary-foreground' => $active === $key,
                'tw:text-on-surface-variant tw:hover:bg-surface tw:hover:text-on-surface' => $active !== $key,
            ])
            data-server-tab
            data-tab-name="{{ $key }}"
        >
            <x-ui.icon :name="$tab['icon']" />
            <span>{{ $tab['label'] }}</span>
        </a>
    @endforeach
</nav>
