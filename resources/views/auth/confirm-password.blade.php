@extends('layouts.auth')

@section('title', __('auth.confirm.title'))

@section('content')
<header class="tw:mb-5">
    <p class="tw:m-0 tw:text-ui-xs tw:font-semibold tw:uppercase tw:tracking-wider tw:text-primary">{{ __('auth.confirm.protected') }}</p>
    <h2 class="tw:m-0 tw:mt-1.5 tw:text-ui-xl tw:font-bold tw:tracking-tight tw:text-on-surface">{{ __('auth.confirm.heading') }}</h2>
    <p class="tw:m-0 tw:mt-1.5 tw:text-ui-sm tw:text-on-surface-variant">{{ __('auth.confirm.help') }}</p>
</header>

<form method="POST" action="{{ route('password.confirm') }}" data-track-unsaved="false" class="tw:grid tw:gap-4" novalidate>
    @csrf

    <div x-data="adasiPasswordToggle" data-alpine-config="{{ json_encode(['showLabel' => __('auth.login.show_password'), 'hideLabel' => __('auth.login.hide_password')], JSON_UNESCAPED_UNICODE) }}" class="tw:grid tw:gap-1.5">
        <label for="password" class="tw:text-ui-sm tw:font-semibold tw:text-on-surface">{{ __('security.current_password') }}</label>
        <div class="tw:relative">
            <div class="tw:absolute tw:inset-y-0 tw:start-0 tw:flex tw:items-center tw:pl-3 tw:pointer-events-none tw:text-on-surface-variant">
                <x-ui.icon name="lock" />
            </div>
            <input
                id="password"
                type="password"
                :type="inputType"
                name="password"
                class="ui-motion tw:h-11 tw:w-full tw:rounded-ui-sm tw:border tw:bg-surface tw:pl-10 tw:pr-11 tw:text-ui-sm tw:text-on-surface tw:hover:border-outline-strong tw:focus:border-primary tw:focus:ring-2 tw:focus:ring-primary {{ $errors->has('password') ? 'tw:border-error' : 'tw:border-outline-strong' }}"
                placeholder="{{ __('auth.confirm.enter') }}"
                autocomplete="current-password"
                maxlength="255"
                required
                autofocus
            >
            <button type="button" class="ui-focus-ring tw:absolute tw:inset-y-0 tw:end-0.5 tw:my-auto tw:inline-flex tw:h-9 tw:w-9 tw:items-center tw:justify-center tw:rounded-ui-full tw:border-0 tw:bg-transparent tw:text-on-surface-variant tw:hover:bg-surface-container" @click="toggle()" :aria-label="toggleLabel" :aria-pressed="pressedState" aria-label="{{ __('auth.login.show_password') }}">
                <x-ui.icon name="eye-off" x-show="visible" />
                <x-ui.icon name="eye" x-show="isHidden" />
            </button>
        </div>
        @error('password')<p class="tw:m-0 tw:text-ui-xs tw:font-semibold tw:text-error" role="alert">{{ $message }}</p>@enderror
    </div>

    <button type="submit" class="ui-focus-ring ui-motion tw:flex tw:h-11 tw:w-full tw:items-center tw:justify-center tw:gap-2 tw:rounded-ui-sm tw:border-0 tw:bg-button-primary tw:text-ui-sm tw:font-semibold tw:text-button-primary-foreground tw:hover:bg-button-primary-hover tw:active:brightness-95">
        {{ __('auth.confirm.action') }}
    </button>
</form>
@endsection
