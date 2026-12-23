@extends('layouts.auth')

@section('plain-layout', true)
@section('title', '405 - '.__('common.review.method_not_allowed_title').' | ADASI Supplier Portal')
@section('meta')<meta name="robots" content="noindex, nofollow">@endsection

@section('content')
<div aria-labelledby="error-title" class="tw:text-left">
    <header class="tw:mb-5">
        <div class="tw:flex tw:items-center tw:gap-2">
            <span class="ui-status-chip ui-status-chip--warning">{{ __('common.review.error_code', ['code' => 405]) }}</span>
            <span class="tw:text-ui-xs tw:font-semibold tw:uppercase tw:tracking-wider tw:text-on-surface-variant">{{ __('common.review.method_not_allowed') }}</span>
        </div>
        <h1 id="error-title" class="tw:m-0 tw:mt-2 tw:text-ui-xl tw:font-bold tw:tracking-tight tw:text-on-surface">
            {{ __('common.review.method_not_allowed_title') }}
        </h1>
        <p class="tw:m-0 tw:mt-1.5 tw:text-ui-sm tw:text-on-surface-variant">
            {{ __('common.review.method_not_allowed_description') }}
        </p>
    </header>

    <div class="tw:mb-5 tw:rounded-ui-sm tw:border tw:border-outline-variant tw:bg-surface-container tw:p-3.5 tw:text-ui-xs tw:text-on-surface-variant">
        <div class="tw:flex tw:items-center tw:gap-2.5">
            <x-ui.icon name="ban" size="sm" class="tw:shrink-0 tw:text-warning" />
            <span>{{ __('common.review.method_not_allowed_help') }}</span>
        </div>
    </div>

    <div class="tw:grid tw:grid-cols-1 tw:gap-3 tw:sm:grid-cols-2">
        <button type="button" onclick="window.history.length > 1 ? window.history.back() : window.location.assign('{{ url('/') }}')"
            class="ui-focus-ring ui-motion tw:flex tw:h-11 tw:w-full tw:items-center tw:justify-center tw:gap-2 tw:rounded-ui-sm tw:border tw:border-outline-variant tw:bg-transparent tw:px-4 tw:text-ui-sm tw:font-semibold tw:text-on-surface tw:hover:bg-surface-container">
            <x-ui.icon name="arrow-left" size="sm" />
            <span>{{ __('common.actions.back') }}</span>
        </button>

        <a href="{{ auth()->check() ? route('dashboard') : route('login') }}"
            target="_top"
            class="ui-focus-ring ui-motion tw:flex tw:h-11 tw:w-full tw:items-center tw:justify-center tw:gap-2 tw:rounded-ui-sm tw:border-0 tw:bg-button-primary tw:px-4 tw:text-ui-sm tw:font-semibold tw:text-button-primary-foreground tw:no-underline tw:hover:bg-button-primary-hover">
            <x-ui.icon name="{{ auth()->check() ? 'layout-dashboard' : 'log-in' }}" size="sm" />
            <span>{{ auth()->check() ? __('navigation.dashboard') : __('common.review.sign_in_page') }}</span>
        </a>
    </div>

    <p class="tw:m-0 tw:mt-4 tw:text-center tw:text-ui-xs tw:text-on-surface-variant">
        {{ __('common.review.method_not_allowed_support') }}
    </p>
</div>
@endsection
