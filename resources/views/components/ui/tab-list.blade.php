@props([
    'label',
    'tabs',
    'active' => null,
])

{{--
    Segmented pill tab triggers for native AdasiTabs panes (data-ui-tab), styled like the
    price comparison and DRP paid bars. The selected look is keyed on aria-selected only. The plain
    "active" class keeps state compatibility and pane sync via AdasiTabs.
    $tabs: list of ['id', 'label', 'icon' => ?string, 'count' => ?int, 'tone' => 'error'|'warning'|null];
    each id names its pane (#id) and its trigger (#id-tab). The tone only shows on a non-zero count.
--}}
@php
    $active ??= $tabs[0]['id'] ?? null;
    $chipTones = [
        'error' => 'tw:bg-error-container tw:text-error-container-foreground',
        'warning' => 'tw:bg-warning-container tw:text-warning-container-foreground',
    ];
    // Flush surface: an LN underline tab strip (selected = 2.5px primary underline + bold + on-surface
    // text, so the state is not carried by colour alone). The card branch keeps the pill bar.
    $isTabStrip = \App\Support\Ui\Surface::flush();
    $tablistClass = $isTabStrip
        ? 'ui-tab-strip tw:flex tw:w-full tw:min-w-0 tw:items-end tw:gap-x-1 tw:overflow-x-auto tw:bg-surface'
        : 'tw:flex tw:w-full tw:flex-wrap tw:items-center tw:gap-1 tw:rounded-ui-md tw:border tw:border-outline tw:bg-surface-container tw:p-1 tw:sm:inline-flex tw:sm:w-auto';
    $tabClass = $isTabStrip
        ? 'tw:group ui-focus-ring ui-motion tw:inline-flex tw:min-h-[2.625rem] tw:pointer-coarse:min-h-[3.125rem] tw:shrink-0 tw:items-center tw:justify-center tw:gap-2.5 tw:whitespace-nowrap tw:rounded-none tw:border-0 tw:border-b-[2.5px] tw:border-solid tw:border-transparent tw:bg-transparent tw:px-[0.9375rem] tw:py-[0.4375rem] tw:text-[0.9375rem] tw:leading-tight tw:font-semibold tw:text-on-surface-variant tw:not-aria-selected:hover:text-on-surface tw:not-aria-selected:hover:border-outline tw:aria-selected:border-primary tw:aria-selected:font-bold tw:aria-selected:text-on-surface'
        : 'tw:group ui-focus-ring ui-motion tw:inline-flex tw:min-h-[var(--ui-control-height-sm)] tw:pointer-coarse:min-h-[var(--ui-control-height-md)] tw:grow tw:items-center tw:justify-center tw:gap-2 tw:sm:grow-0 tw:rounded-ui-sm tw:border-0 tw:bg-transparent tw:px-3.5 tw:py-1.5 tw:text-ui-xs tw:font-semibold tw:text-on-surface-variant tw:not-aria-selected:hover:bg-surface tw:not-aria-selected:hover:text-on-surface tw:aria-selected:bg-primary tw:aria-selected:text-primary-foreground';
    $selectedChipClass = $isTabStrip
        ? 'tw:group-aria-selected:bg-primary tw:group-aria-selected:text-primary-foreground'
        : 'tw:group-aria-selected:bg-primary-foreground tw:group-aria-selected:text-primary';
    $countChipSizeClass = $isTabStrip
        ? 'tw:min-w-[1.5625rem] tw:px-[0.4375rem] tw:py-[0.125rem] tw:text-[0.9375rem] tw:leading-none'
        : 'tw:px-2 tw:py-0.5 tw:text-ui-xs';
@endphp

<div {{ $attributes->class(['tw:flex tw:max-w-full', 'ui-flush-edge ui-tab-strip-host' => $isTabStrip]) }}>
    <div role="tablist" aria-label="{{ $label }}" class="{{ $tablistClass }}">
        @foreach($tabs as $tab)
            @php($selected = $tab['id'] === $active)
            <button
                type="button"
                role="tab"
                id="{{ $tab['id'] }}-tab"
                data-ui-tab
                data-ui-tab-target="#{{ $tab['id'] }}"
                aria-controls="{{ $tab['id'] }}"
                aria-selected="{{ $selected ? 'true' : 'false' }}"
                @unless($selected) tabindex="-1" @endunless
                class="{{ $tabClass }}{{ $selected ? ' active' : '' }}"
            >
                @if(! empty($tab['icon']))
                    <x-ui.icon :name="$tab['icon']" size="sm" />
                @endif
                <span>{{ $tab['label'] }}</span>
                @isset($tab['count'])
                    <span @class([
                        'tw:inline-flex tw:items-center tw:justify-center tw:rounded-full tw:font-bold ui-tabular-nums',
                        $countChipSizeClass,
                        $selectedChipClass,
                        $tab['count'] > 0 ? ($chipTones[$tab['tone'] ?? ''] ?? 'tw:bg-surface tw:text-on-surface-variant') : 'tw:bg-surface tw:text-on-surface-variant',
                    ])>{{ $tab['count'] }}</span>
                @endisset
            </button>
        @endforeach
    </div>
</div>
