@props([
    'active' => null,
])

@php
    $accountNavItems = \App\Support\Ui\AccountNavigation::items(auth()->user());
    // Flush surface: the account rail is a flat column split from the content by a rule.
    $isFlushAccount = \App\Support\Ui\Surface::flush();
@endphp

<div class="{{ $isFlushAccount ? 'ui-account-shell ui-account-shell--flush' : 'ui-account-shell tw:grid tw:grid-cols-1 tw:items-start tw:gap-5 tw:shell:grid-cols-[14rem_minmax(0,1fr)] tw:shell:gap-6' }}">
    {{-- Desktop rail --}}
    <nav
        aria-label="{{ __('navigation.account_nav.label') }}"
        class="{{ $isFlushAccount ? 'ui-account-rail' : 'ui-account-rail tw:hidden tw:overflow-hidden tw:rounded-ui-md tw:border tw:border-outline tw:bg-surface tw:shadow-ui-surface tw:shell:sticky tw:shell:block' }}"
        @unless($isFlushAccount) style="top: calc(var(--topbar-height, 56px) + 1.25rem);" @endunless
    >
        <div class="ui-account-rail__inner">
            <div class="tw:border-b tw:border-outline-variant tw:bg-surface tw:px-4 tw:py-3">
                <h2 class="tw:m-0 tw:text-ui-sm tw:font-semibold tw:text-on-surface">{{ __('navigation.account_nav.group') }}</h2>
            </div>
            <ul class="tw:m-0 tw:grid tw:list-none tw:gap-0.5 tw:p-2">
                @foreach($accountNavItems as $key => $item)
                    <li>
                        <a
                            href="{{ route($item['route']) }}"
                            class="ui-focus-ring tw:flex tw:min-h-10 tw:items-center tw:gap-2 tw:rounded-ui-sm tw:px-2 tw:py-2 tw:text-ui-sm tw:no-underline tw:transition-colors {{ $active === $key ? 'tw:bg-primary-container tw:font-semibold tw:text-primary-container-foreground' : 'tw:text-on-surface tw:hover:bg-surface-container' }}"
                            @if($active === $key) aria-current="page" @endif
                            @if($item['top_level']) data-account-top-level="true" @endif
                            @if($item['top_level'] && $active !== $key) data-ui-tooltip="{{ __('navigation.account_nav.opens_full_page') }}" @endif
                        >
                            <x-ui.icon :name="$item['icon']" size="sm" @class(['tw:shrink-0', 'tw:text-warning' => $item['attention']]) />
                            <span class="tw:min-w-0 tw:flex-1 tw:truncate">{{ $item['label'] }}</span>
                            @if($item['attention'] && $active !== $key)
                                <span class="tw:ms-auto tw:inline-flex tw:shrink-0 tw:items-center tw:gap-1 tw:rounded-ui-xs tw:bg-warning-container tw:px-1.5 tw:py-0.5 tw:text-[11px] tw:font-semibold tw:text-warning-container-foreground">
                                    <span>{{ __('navigation.account_nav.password_action_required') }}</span>
                                    @if($item['top_level'])
                                        <x-ui.icon name="arrow-up-right" size="xs" class="tw:shrink-0" />
                                    @endif
                                </span>
                            @elseif($item['top_level'] && $active !== $key)
                                <span class="ui-account-rail__cue tw:ms-auto tw:inline-flex tw:shrink-0 tw:items-center tw:gap-0.5 tw:rounded-ui-xs tw:border tw:border-outline-variant tw:bg-surface-low tw:px-1.5 tw:py-0.5 tw:text-[11px] tw:font-semibold tw:text-on-surface-variant">
                                    <span>{{ __('navigation.account_nav.full_view_short') }}</span>
                                    <x-ui.icon name="arrow-up-right" size="xs" class="tw:shrink-0" />
                                </span>
                            @endif
                        </a>
                        @if($active === $key && isset($sections))
                            <ul class="ui-account-section-nav tw:m-0 tw:mt-1 tw:grid tw:list-none tw:gap-0.5 tw:rounded-ui-sm tw:bg-surface-low tw:p-1" data-section-nav>
                                {{ $sections }}
                            </ul>
                        @endif
                    </li>
                @endforeach
            </ul>
        </div>
    </nav>

    {{-- Mobile / tablet navigation --}}
    <div class="ui-account-mobile-nav tw:shell:hidden tw:grid tw:gap-1.5">
        <nav aria-label="{{ __('navigation.account_nav.label') }}" class="{{ $isFlushAccount ? 'tw:overflow-x-auto tw:border-b tw:border-outline-variant tw:bg-surface' : 'tw:overflow-x-auto tw:rounded-ui-md tw:border tw:border-outline tw:bg-surface tw:shadow-ui-surface' }}">
            <div class="tw:flex tw:min-w-max tw:items-center tw:gap-1 tw:px-2">
                @foreach($accountNavItems as $key => $item)
                    <a
                        href="{{ route($item['route']) }}"
                        class="ui-focus-ring tw:flex tw:min-h-[2.5rem] tw:pointer-coarse:min-h-[3rem] tw:shrink-0 tw:whitespace-nowrap tw:items-center tw:gap-1.5 tw:border-0 tw:border-b-[2.5px] tw:border-solid tw:px-[0.875rem] tw:py-[0.375rem] tw:text-[0.875rem] tw:leading-tight tw:font-semibold tw:no-underline tw:transition-colors {{ $active === $key ? 'tw:border-primary tw:text-primary' : 'tw:border-transparent tw:text-on-surface-variant tw:hover:border-outline tw:hover:text-on-surface' }}"
                        @if($active === $key) aria-current="page" @endif
                        @if($item['top_level']) data-account-top-level="true" @endif
                        @if($item['top_level'] && $active !== $key) data-ui-tooltip="{{ __('navigation.account_nav.opens_full_page') }}" @endif
                    >
                        <span>{{ $item['label'] }}</span>
                        @if($item['top_level'] && $active !== $key)
                            <x-ui.icon name="arrow-up-right" size="xs" class="tw:shrink-0 tw:text-on-surface-variant" />
                            <span class="tw:sr-only"> ({{ __('navigation.account_nav.opens_full_page') }})</span>
                        @endif
                    </a>
                @endforeach
            </div>
        </nav>
        @isset($mobileSections)
            <nav aria-label="{{ __('customization.sections.nav_label') }}" class="{{ $isFlushAccount ? 'tw:overflow-x-auto tw:border-b tw:border-outline-variant tw:bg-surface-low' : 'tw:overflow-x-auto tw:rounded-ui-md tw:border tw:border-outline-variant tw:bg-surface-low' }}">
                <div class="tw:flex tw:min-w-max tw:items-center tw:gap-1 tw:px-2" data-section-nav-mobile>
                    {{ $mobileSections }}
                </div>
            </nav>
        @endisset
    </div>

    <div class="ui-account-content tw:min-w-0">
        {{ $slot }}
    </div>
</div>
