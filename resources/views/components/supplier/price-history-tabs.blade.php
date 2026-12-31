@props(['active'])

@php
    $views = [
        'overview' => ['route' => 'supplier.price-history.index', 'icon' => 'list', 'label' => __('supplier.copy.material_overview')],
        'historical' => ['route' => 'supplier.price-history.historical', 'icon' => 'trending-up', 'label' => __('supplier.copy.price_trends')],
    ];
@endphp

<x-ui.server-tab-nav layout="scroll" :label="__('supplier.copy.supplier_price_history_views')" {{ $attributes }}>
    @foreach($views as $key => $view)
        <a
            href="{{ route($view['route']) }}"
            @if($active === $key) aria-current="page" @endif
            class="{{ \App\Support\Ui\ServerTabNav::linkClass('ui-focus-ring ui-motion tw:inline-flex tw:min-h-[var(--ui-control-height-sm)] tw:shrink-0 tw:items-center tw:gap-1.5 tw:rounded-ui-sm tw:px-3 tw:py-1.5 tw:text-ui-xs tw:font-semibold tw:no-underline tw:text-on-surface-variant tw:not-aria-[current=page]:hover:bg-surface-container tw:not-aria-[current=page]:hover:text-on-surface tw:aria-[current=page]:bg-primary tw:aria-[current=page]:text-primary-foreground') }}"
        >
            <x-ui.icon :name="$view['icon']" size="sm" />
            <span>{{ $view['label'] }}</span>
        </a>
    @endforeach
</x-ui.server-tab-nav>
