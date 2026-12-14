@php
    $tabs = [
        'items' => [
            'label' => __('purchasing.mmt.tabs.items'),
            'icon' => 'package',
        ],
        'shipments' => [
            'label' => __('purchasing.mmt.tabs.shipments'),
            'icon' => 'truck',
        ],
        'claims' => [
            'label' => __('purchasing.mmt.tabs.claims'),
            'icon' => 'alert-triangle',
        ],
    ];
@endphp

@php
    $isFlush = \App\Support\Ui\Surface::flush();
    $cardLinkClass = 'ui-focus-ring ui-motion tw:group tw:inline-flex tw:shrink-0 tw:items-center tw:gap-2 tw:rounded-ui-sm tw:border tw:border-outline-variant tw:bg-surface tw:px-3 tw:py-1.5 tw:text-ui-xs tw:font-semibold tw:text-on-surface-variant tw:no-underline tw:hover:bg-surface-container tw:aria-[current=page]:border-primary tw:aria-[current=page]:bg-primary tw:aria-[current=page]:text-primary-foreground tw:pointer-coarse:min-h-11';
@endphp

<div class="tw:flex tw:flex-wrap tw:items-center tw:justify-between tw:gap-2">
    <nav aria-label="{{ __('purchasing.mmt.satellite_title') }}" class="{{ $isFlush ? \App\Support\Ui\ServerTabNav::FLUSH_EMBEDDED_NAV : 'tw:flex tw:items-center tw:gap-2 tw:overflow-x-auto tw:pb-1' }}">
        @foreach($tabs as $key => $tab)
            @php
                $isActive = $activeTab === $key;
                $count = (int) ($counts[$key] ?? 0);
                $countText = isset($regionalFormatter)
                    ? $regionalFormatter->money((string) $count, 0)
                    : number_format($count);
                $countTone = $key === 'claims' && $count > 0
                    ? 'tw:bg-error-container tw:text-on-error-container'
                    : ($isFlush ? 'tw:bg-surface tw:text-on-surface-variant' : 'tw:bg-surface-high tw:text-on-surface');
            @endphp
            <a
                href="{{ route('purchasing.purchase-orders.satellite', ['id' => $po, 'tab' => $key]) }}"
                data-server-tab
                data-tab-name="{{ $key }}"
                @if($isActive) aria-current="page" @endif
                class="{{ \App\Support\Ui\ServerTabNav::linkClass($cardLinkClass) }}"
            >
                <x-ui.icon :name="$tab['icon']" size="sm" class="tw:shrink-0" />
                <span>{{ $tab['label'] }}</span>
                <span class="{{ \App\Support\Ui\ServerTabNav::countClass('ui-tabular-nums tw:inline-flex tw:min-w-5 tw:items-center tw:justify-center tw:rounded-full tw:px-1.5 tw:py-0.5 tw:text-ui-xs tw:font-bold tw:leading-none '.$countTone.' tw:group-aria-[current=page]:bg-primary-foreground tw:group-aria-[current=page]:text-primary') }}">{{ $countText }}</span>
            </a>
        @endforeach
    </nav>

    <x-ui.button :href="\App\Support\PurchasingNavigation::toRoute('purchasing.purchase-orders.show', $po)" variant="outline" size="sm" class="tw:shrink-0">
        <x-ui.icon name="external-link" size="xs" />
        <span>{{ __('purchasing.mmt.open_detail') }}</span>
    </x-ui.button>
</div>
