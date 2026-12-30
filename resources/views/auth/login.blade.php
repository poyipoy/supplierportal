@extends('layouts.auth')

@section('title', __('auth.login.title'))
@section('shell-attributes', 'data-login-screen')

@section('content')
<header class="tw:mb-5" @guest data-auth-login-page data-session-cross-tab="{{ config('portal_session.cross_tab_logout') ? '1' : '0' }}" data-session-cleanup="{{ config('portal_session.scoped_storage_cleanup') ? '1' : '0' }}" @endguest>
    <p class="tw:m-0 tw:text-ui-xs tw:font-semibold tw:uppercase tw:tracking-wider tw:text-primary">{{ __('common.review.supplier_portal') }}</p>
    <h2 class="tw:m-0 tw:mt-1.5 tw:text-ui-xl tw:font-bold tw:tracking-tight tw:text-on-surface">{{ __('auth.login.heading') }}</h2>
    <p class="tw:m-0 tw:mt-1.5 tw:text-ui-sm tw:text-on-surface-variant">{{ __('auth.login.instructions') }}</p>
</header>

@php
    $loginFormConfig = [
        'emailServerError' => $errors->has('email'),
        'passwordServerError' => $errors->has('password'),
        'emailEmptyMsg' => __('auth.login.email_empty'),
        'passwordEmptyMsg' => __('auth.login.password_empty'),
        'serverEmailMsg' => $errors->first('email') ?? __('auth.login.email_empty'),
        'serverPasswordMsg' => $errors->first('password') ?? __('auth.login.password_empty'),
        'showPasswordLabel' => __('auth.login.show_password'),
        'hidePasswordLabel' => __('auth.login.hide_password'),
    ];
@endphp

<form
    method="POST"
    action="{{ route('login.store') }}"
    data-track-unsaved="false"
    data-no-loader
    data-login-splash-form
    novalidate
    class="tw:grid tw:gap-4"
    x-data="adasiLoginForm"
    data-alpine-config="{{ json_encode($loginFormConfig, JSON_UNESCAPED_UNICODE) }}"
    @submit="handleSubmit($event)"
>
    @csrf

    <div
        id="adasi-login-error-alert"
        data-login-error-alert
        role="alert"
        hidden
        class="tw:rounded-ui-sm tw:border tw:border-error/30 tw:bg-error/10 tw:px-3.5 tw:py-2.5 tw:text-ui-sm tw:font-semibold tw:text-error"
    ></div>

    <div class="tw:grid tw:gap-1.5">
        <label for="email" class="tw:text-ui-sm tw:font-semibold tw:text-on-surface">{{ __('auth.login.email') }}</label>
        <div class="tw:relative">
            <div class="tw:absolute tw:inset-y-0 tw:start-0 tw:flex tw:items-center tw:pl-3 tw:pointer-events-none tw:text-on-surface-variant">
                <x-ui.icon name="mail" />
            </div>
            <input
                id="email"
                type="email"
                name="email"
                x-ref="email"
                class="ui-motion tw:h-11 tw:w-full tw:rounded-ui-sm tw:border tw:bg-surface tw:pl-10 tw:pr-3 tw:text-ui-sm tw:text-on-surface tw:hover:border-outline-strong tw:focus:border-primary tw:focus:ring-2 tw:focus:ring-primary {{ (isset($errors) && $errors->has('email')) ? 'tw:border-error' : 'tw:border-outline-strong' }}"
                :class="emailInputClass"
                placeholder="{{ __('common.fields.email') }}"
                value="{{ old('email') }}"
                autocomplete="username"
                spellcheck="false"
                enterkeyhint="next"
                required
                autofocus
                @input="onEmailInput($event)"
                data-error="email-error"
                :aria-invalid="emailInvalidAttr"
                :aria-describedby="emailDescribedBy"
            >
        </div>
        <p
            id="email-error"
            class="tw:m-0 tw:text-ui-xs tw:font-semibold tw:text-error"
            :role="emailRoleAttr"
            x-show="hasEmailError"
            {{ $errors->has('email') ? '' : 'x-cloak style="display: none;"' }}
        >
            <span x-text="emailErrorMessage">
                {{ $errors->first('email') ?? __('auth.login.email_empty') }}
            </span>
        </p>
    </div>

    <div class="tw:grid tw:gap-1.5">
        <div class="tw:flex tw:items-center tw:justify-between tw:gap-3">
            <label for="password" class="tw:text-ui-sm tw:font-semibold tw:text-on-surface">{{ __('auth.login.password') }}</label>
            <a href="{{ route('password.request') }}" class="ui-focus-ring tw:rounded-ui-xs tw:text-ui-xs tw:font-semibold tw:text-primary tw:no-underline tw:hover:underline">{{ __('auth.login.reset') }}</a>
        </div>
        <div class="tw:relative">
            <div class="tw:absolute tw:inset-y-0 tw:start-0 tw:flex tw:items-center tw:pl-3 tw:pointer-events-none tw:text-on-surface-variant">
                <x-ui.icon name="lock" />
            </div>
            <input
                id="password"
                type="password"
                :type="inputType"
                name="password"
                x-ref="password"
                class="ui-motion tw:h-11 tw:w-full tw:rounded-ui-sm tw:border tw:bg-surface tw:pl-10 tw:pr-11 tw:text-ui-sm tw:text-on-surface tw:hover:border-outline-strong tw:focus:border-primary tw:focus:ring-2 tw:focus:ring-primary {{ (isset($errors) && $errors->has('password')) ? 'tw:border-error' : 'tw:border-outline-strong' }}"
                :class="passwordInputClass"
                placeholder="{{ __('auth.login.password') }}"
                autocomplete="current-password"
                enterkeyhint="done"
                maxlength="255"
                required
                @input="onPasswordInput($event)"
                data-error="password-error"
                :aria-invalid="passwordInvalidAttr"
                :aria-describedby="passwordDescribedBy"
            >
            <button type="button" disabled :disabled="false" aria-pressed="false" :aria-pressed="pressedState" aria-label="{{ __('auth.login.show_password') }}" class="ui-focus-ring tw:absolute tw:inset-y-0 tw:end-0.5 tw:my-auto tw:inline-flex tw:h-9 tw:w-9 tw:items-center tw:justify-center tw:rounded-ui-full tw:border-0 tw:bg-transparent tw:text-on-surface-variant tw:hover:bg-surface-container" @click="togglePassword()" :aria-label="toggleLabel">
                <x-ui.icon name="eye-off" x-show="visible" />
                <x-ui.icon name="eye" x-show="isHidden" />
            </button>
        </div>
        <p
            id="password-error"
            class="tw:m-0 tw:text-ui-xs tw:font-semibold tw:text-error"
            :role="passwordRoleAttr"
            x-show="hasPasswordError"
            {{ $errors->has('password') ? '' : 'x-cloak style="display: none;"' }}
        >
            <span x-text="passwordErrorMessage">
                {{ $errors->first('password') ?? __('auth.login.password_empty') }}
            </span>
        </p>
    </div>

    <label class="tw:flex tw:items-center tw:gap-2 tw:text-ui-sm tw:cursor-pointer" for="remember">
        <input type="checkbox" name="remember" value="1" class="ui-check tw:mt-0" id="remember" {{ old('remember') ? 'checked' : '' }}>
        <span class="tw:font-semibold tw:text-on-surface">{{ __('auth.login.remember_device') }}</span>
    </label>

    {{-- Decoy for form-filling bots, hidden from people, keyboards, screen readers and password managers. --}}
    <div class="tw:sr-only" aria-hidden="true">
        <label for="login-topic">{{ __('auth.login.leave_empty') }}</label>
        <input id="login-topic" type="text" name="{{ \App\Http\Requests\Auth\LoginRequest::HONEYPOT_FIELD }}" tabindex="-1" autocomplete="off" data-lpignore="true" data-1p-ignore data-bwignore data-form-type="other">
    </div>

    @if (isset($turnstileRequired) && $turnstileRequired && isset($turnstileSiteKey) && $turnstileSiteKey)
        <div>
            <div class="cf-turnstile" data-sitekey="{{ $turnstileSiteKey }}"></div>
            @error('cf-turnstile-response')<p class="tw:m-0 tw:mt-1 tw:text-ui-xs tw:font-semibold tw:text-error" role="alert">{{ $message }}</p>@enderror
        </div>
    @endif

    <x-ui.button type="submit" variant="primary" size="lg" data-login-submit-btn :aria-label="__('auth.login.sign_in')" class="tw:mt-1 tw:w-full">
        <span class="ui-spinner" data-login-submit-spinner hidden aria-hidden="true"></span>
        <span data-login-submit-label>{{ __('auth.login.sign_in') }}</span>
    </x-ui.button>
</form>

@if ($registrationAllowed ?? false)
<div class="auth-registration-actions">
    <a href="{{ route('supplier.register') }}" class="auth-next-step ui-focus-ring">
        <span class="auth-next-step__icon"><x-ui.icon name="user-plus" size="sm" /></span>
        <span class="auth-next-step__text">
            <span class="auth-next-step__label">{{ __('auth.login.new_supplier') }}</span>
            <span class="auth-next-step__hint">{{ __('common.review.register_company') }}</span>
        </span>
        <x-ui.icon name="chevron-right" size="sm" class="auth-next-step__chevron" />
    </a>
    <a href="{{ route('supplier.registration.access-form') }}" class="auth-next-step ui-focus-ring">
        <span class="auth-next-step__icon"><x-ui.icon name="search" size="sm" /></span>
        <span class="auth-next-step__text">
            <span class="auth-next-step__label">{{ __('auth.login.already_applied') }}</span>
            <span class="auth-next-step__hint">{{ __('auth.login.registration_status') }}</span>
        </span>
        <x-ui.icon name="chevron-right" size="sm" class="auth-next-step__chevron" />
    </a>
</div>
@endif
@endsection

@section('scripts')
@if (isset($turnstileRequired) && $turnstileRequired && isset($turnstileSiteKey) && $turnstileSiteKey)
<script src="https://challenges.cloudflare.com/turnstile/v0/api.js" async defer></script>
@endif
@endsection
