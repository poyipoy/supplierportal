@extends('layouts.auth')

@section('plain-layout', true)
@section('title', '403 - '.__('menu_access.no_access_page.title').' | ADASI Supplier Portal')
@section('meta')<meta name="robots" content="noindex, nofollow">@endsection

@section('content')
<div aria-labelledby="no-menu-access-title" class="tw:text-left">
    <header class="tw:mb-5">
        <div class="tw:flex tw:items-center tw:gap-2">
            <span class="ui-status-chip ui-status-chip--warning">{{ __('common.review.error_code', ['code' => 403]) }}</span>
            <span class="tw:text-ui-xs tw:font-semibold tw:uppercase tw:tracking-wider tw:text-on-surface-variant">{{ __('common.review.forbidden') }}</span>
        </div>
        <h1 id="no-menu-access-title" class="tw:m-0 tw:mt-2 tw:text-ui-xl tw:font-bold tw:tracking-tight tw:text-on-surface">
            {{ __('menu_access.no_access_page.title') }}
        </h1>
        <p class="tw:m-0 tw:mt-1.5 tw:text-ui-sm tw:text-on-surface-variant">
            {{ __('menu_access.no_access_page.description') }}
        </p>
    </header>

    <div class="tw:mb-5 tw:rounded-ui-sm tw:border tw:border-outline-variant tw:bg-surface-container tw:p-3.5 tw:text-ui-xs tw:text-on-surface-variant">
        <div class="tw:flex tw:items-center tw:gap-2.5">
            <x-ui.icon name="shield-alert" size="sm" class="tw:shrink-0 tw:text-warning" />
            <span>{{ __('menu_access.no_access_page.help') }}</span>
        </div>
    </div>

    <div class="tw:grid tw:grid-cols-1 tw:gap-3 tw:sm:grid-cols-2">
        <a href="{{ route('profile.edit') }}"
            target="_top"
            class="ui-focus-ring ui-motion tw:flex tw:h-11 tw:w-full tw:items-center tw:justify-center tw:gap-2 tw:rounded-ui-sm tw:border tw:border-outline-strong tw:bg-transparent tw:px-4 tw:text-ui-sm tw:font-semibold tw:text-on-surface tw:no-underline tw:hover:bg-surface-container">
            <x-ui.icon name="user" size="sm" />
            <span>{{ __('navigation.profile') }}</span>
        </a>

        @if(auth()->check() && \App\Support\PortalContext::isDualScope(auth()->user()))
            <a href="{{ route('supplier-context.index') }}"
                target="_top"
                class="ui-focus-ring ui-motion tw:flex tw:h-11 tw:w-full tw:items-center tw:justify-center tw:gap-2 tw:rounded-ui-sm tw:border tw:border-outline-strong tw:bg-transparent tw:px-4 tw:text-ui-sm tw:font-semibold tw:text-on-surface tw:no-underline tw:hover:bg-surface-container">
                <x-ui.icon name="arrow-left-right" size="sm" />
                <span>{{ __('navigation.switch_portal') }}</span>
            </a>
        @endif

        <form method="POST" action="{{ route('logout') }}" class="tw:m-0 {{ (auth()->check() && \App\Support\PortalContext::isDualScope(auth()->user())) ? 'tw:sm:col-span-2' : '' }}">
            @csrf
            <button type="submit"
                class="ui-focus-ring ui-motion tw:flex tw:h-11 tw:w-full tw:items-center tw:justify-center tw:gap-2 tw:rounded-ui-sm tw:border-0 tw:bg-button-primary tw:px-4 tw:text-ui-sm tw:font-semibold tw:text-button-primary-foreground tw:hover:bg-button-primary-hover">
                <x-ui.icon name="log-out" size="sm" />
                <span>{{ __('navigation.logout') }}</span>
            </button>
        </form>
    </div>
</div>
@endsection
