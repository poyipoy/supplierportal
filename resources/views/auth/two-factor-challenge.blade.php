@extends('layouts.auth')

@section('title', __('auth.two_factor.verification').' - ADASI Supplier Portal')

@section('content')
<header class="tw:mb-5">
    <p class="tw:m-0 tw:text-ui-xs tw:font-semibold tw:uppercase tw:tracking-wider tw:text-primary">{{ __('auth.two_factor.verification') }}</p>
    <h2 class="tw:m-0 tw:mt-1.5 tw:text-ui-xl tw:font-bold tw:tracking-tight tw:text-on-surface">{{ __('auth.two_factor.identity') }}</h2>
    <p class="tw:m-0 tw:mt-1.5 tw:text-ui-sm tw:text-on-surface-variant">{{ __('auth.two_factor.help') }}</p>
</header>

<form method="POST" action="{{ route('two-factor.challenge') }}" data-track-unsaved="false" data-no-loader data-login-splash-form class="tw:grid tw:gap-4">
    @csrf
    <div
        data-login-error-alert
        role="alert"
        hidden
        class="tw:rounded-ui-sm tw:border tw:border-error/30 tw:bg-error/10 tw:px-3.5 tw:py-2.5 tw:text-ui-sm tw:font-semibold tw:text-error"
    ></div>
    <x-ui.input name="code" id="code" type="text" :label="__('security.authentication_code')" inputmode="text" autocomplete="one-time-code" maxlength="32" class="tw:[&_input]:text-center tw:[&_input]:font-mono tw:[&_input]:text-ui-lg tw:[&_input]:tracking-[0.25em]" required autofocus />

    <x-ui.button type="submit" variant="primary" size="lg" data-login-submit-btn :aria-label="__('common.review.verify')" class="tw:w-full">
        <span class="ui-spinner" data-login-submit-spinner hidden aria-hidden="true"></span>
        <span data-login-submit-label>{{ __('common.review.verify') }}</span>
    </x-ui.button>
</form>

<p class="tw:m-0 tw:mt-4 tw:text-center tw:text-ui-xs tw:text-on-surface-variant">{{ __('auth.two_factor.expiry') }}</p>
@endsection
